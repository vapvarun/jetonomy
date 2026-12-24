<?php
/**
 * User profile model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;
use Jetonomy\Cache;

class UserProfile extends Model {

	/**
	 * Seconds is_online() caches its verdict. Presence tolerates this staleness
	 * by design, so the key is never busted — it ages out (Caching Standard §4b).
	 */
	private const ONLINE_TTL = 60;

	/** Seconds since last activity a member still counts as online (the dot). */
	public const ONLINE_WINDOW = 300;

	protected static function table_name(): string {
		return 'user_profiles';
	}

	/**
	 * Find an existing profile or create one with defaults.
	 *
	 * @param int $user_id
	 * @return object
	 */
	public static function find_or_create( int $user_id ): object {
		$existing = static::find_by_user( $user_id );

		if ( $existing ) {
			return $existing;
		}

		$now = now();
		static::db()->insert(
			static::table(),
			array(
				'user_id'    => $user_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);

		// Bust the cache so find_by_user() hits the DB and returns the newly-inserted row.
		Cache::delete( "profile:{$user_id}" );

		return static::find_by_user( $user_id );
	}

	/**
	 * Find a profile by user ID, with 2-minute object-cache.
	 *
	 * @param int $user_id
	 * @return object|null
	 */
	public static function find_by_user( int $user_id ): ?object {
		$row = Cache::remember_object(
			"profile:{$user_id}",
			function () use ( $user_id ) {
				$row = static::db()->get_row(
					static::db()->prepare(
						'SELECT * FROM ' . static::table() . ' WHERE user_id = %d',
						$user_id
					)
				);
				return $row ?: null;
			},
			120
		);
		if ( $row ) {
			// One bio per person: WordPress's own Biographical Info, read after
			// the cache so a wp-admin profile edit shows at once (WP caches meta).
			// Decoded here, never in the cached row, so it is decoded exactly once.
			$row      = clone $row;
			$row->bio = \Jetonomy\plain_text( (string) get_user_meta( $user_id, 'description', true ) );
		}
		return $row;
	}

	/**
	 * Warm find_by_user()'s cache for many users in ONE query.
	 *
	 * Although find_by_user() caches per user, nothing ever filled that cache ahead of
	 * a loop — so a page rendering N distinct people paid N misses. It hid well:
	 * the miss is inside get_avatar_url() -> pre_get_avatar_data -> Avatar, three
	 * layers from the loop that causes it, and it only shows COLD. Warm, in a
	 * process that has already seen those users, the same code measures clean —
	 * which is exactly how a "batch-loaded, no N+1" claim survived review twice
	 *
	 * Seeds the same key find_by_user() reads, so callers need no new code path:
	 * prime once, then call it normally and it answers from cache.
	 *
	 * Absent users are cached as null too — otherwise a user with no profile row
	 * misses on every lookup and re-queries forever, which is the same bug with
	 * extra steps.
	 *
	 * @param int[] $user_ids
	 */
	public static function prime( array $user_ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( $id ) => $id > 0 ) ) );
		if ( ! $ids ) {
			return;
		}

		// Only fetch what is not already cached — priming twice must not re-query.
		$missing = array();
		foreach ( $ids as $id ) {
			if ( false === Cache::get( "profile:{$id}" ) ) {
				$missing[] = $id;
			}
		}
		if ( ! $missing ) {
			return;
		}

		update_meta_cache( 'user', $missing ); // Bios come from user meta: one query, not one per member.
		$ph = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = static::db()->get_results(
			static::db()->prepare( 'SELECT * FROM ' . static::table() . " WHERE user_id IN ({$ph})", ...$missing )
		) ?: array();

		$found = array();
		foreach ( $rows as $row ) {
			$found[ (int) $row->user_id ] = $row;
			Cache::set( "profile:{$row->user_id}", $row, 120 );
		}
		foreach ( $missing as $id ) {
			if ( ! isset( $found[ $id ] ) ) {
				Cache::set( "profile:{$id}", null, 120 );
			}
		}
	}

	/**
	 * Update profile fields for a user and invalidate the cache.
	 *
	 * @param int   $user_id
	 * @param array $data Column data to update.
	 * @return bool
	 */
	public static function update_profile( int $user_id, array $data ): bool {
		// The bio is WordPress's Biographical Info (user meta), not a column here.
		$result = true;
		if ( array_key_exists( 'bio', $data ) ) {
			// Typed text in; wp_slash() because update_user_meta() strips one level of backslashes.
			update_user_meta( $user_id, 'description', wp_slash( \Jetonomy\plain_text_to_save( (string) $data['bio'] ) ) );
			unset( $data['bio'] );
		}
		// Bust AFTER the write. Busting first is a re-prime race: a concurrent
		// find_by_user() between the delete and the update re-caches the old row.
		if ( $data ) {
			$result = false !== static::db()->update(
				static::table(),
				$data,
				array( 'user_id' => $user_id )
			);
		}
		Cache::delete( "profile:{$user_id}" );
		// trust_level feeds the permission trust gates — clear the verdict
		// memo so a promotion applies within the same request.
		if ( array_key_exists( 'trust_level', $data ) ) {
			\Jetonomy\Permissions\Permission_Engine::reset_memo();
		}
		return $result;
	}

	/**
	 * Apply a raw reputation delta to a user profile and invalidate the cache.
	 *
	 * @internal
	 *
	 * This is the low-level persistence primitive. It does NOT fire the
	 * `jetonomy_reputation_changed` action and does NOT consult POINTS_MAP.
	 *
	 * Public callers MUST NOT invoke this directly. Use one of:
	 *   - {@see \Jetonomy\Trust\Reputation::award()}        for known POINTS_MAP actions
	 *   - {@see \Jetonomy\Trust\Reputation::revoke()}       to reverse a previous award
	 *   - {@see \Jetonomy\Trust\Reputation::award_custom()} for dynamic deltas
	 *
	 * Remains `public static` only so the `Reputation` facade (different namespace)
	 * can call it; treat as package-private.
	 *
	 * @param int $user_id WP user ID.
	 * @param int $delta   Amount to add (use negative value to subtract).
	 */
	public static function _apply_reputation_delta( int $user_id, int $delta ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Underscore marks this as package-private; renaming would break the Reputation facade.
		static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET reputation = reputation + %d WHERE user_id = %d',
				$delta,
				$user_id
			)
		);
		// Bust AFTER the write (re-prime race — see update_profile()).
		Cache::delete( "profile:{$user_id}" );
	}

	/**
	 * Adjust the post_count for a user profile.
	 *
	 * Pass a negative value to decrement. Uses GREATEST() to prevent
	 * the counter from going below zero.
	 *
	 * @param int $user_id User ID.
	 * @param int $by      Amount to adjust (default +1).
	 */
	public static function increment_post_count( int $user_id, int $by = 1 ): void {
		static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET post_count = GREATEST(post_count + %d, 0) WHERE user_id = %d',
				$by,
				$user_id
			)
		);
		Cache::delete( "profile:{$user_id}" );
	}

	/**
	 * Adjust the reply_count for a user profile.
	 *
	 * Pass a negative value to decrement. Uses GREATEST() to prevent
	 * the counter from going below zero.
	 *
	 * @param int $user_id User ID.
	 * @param int $by      Amount to adjust (default +1).
	 */
	public static function increment_reply_count( int $user_id, int $by = 1 ): void {
		static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET reply_count = GREATEST(reply_count + %d, 0) WHERE user_id = %d',
				$by,
				$user_id
			)
		);
		Cache::delete( "profile:{$user_id}" );
	}

	/**
	 * Profile rows with the topic and reply counts members are allowed to see.
	 *
	 * The stored post_count / reply_count include anonymous items on purpose:
	 * trust levels, badges and spam checks read them and anonymous work is real
	 * activity. Any count SHOWN next to a name must not, or "3 topics" beside a
	 * stream of 2 tells everyone the member wrote the anonymous one. Every
	 * display surface (profile header, REST users, leaderboard, profile card,
	 * BuddyPress stats, abilities) routes through here, so none can leak.
	 *
	 * Two grouped queries for the whole set (KEY author_created), no N+1.
	 *
	 * @param object[] $rows Rows carrying user_id, post_count and reply_count.
	 * @return object[] Same order and keys; changed rows are clones.
	 */
	public static function with_public_counts( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row->user_id ) ) {
				$ids[] = (int) $row->user_id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		if ( ! $ids ) {
			return $rows;
		}

		$in      = implode( ',', $ids ); // Integers only, cast above.
		$posts   = \Jetonomy\table( 'posts' );
		$replies = \Jetonomy\table( 'replies' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$anon_posts = static::db()->get_results(
			"SELECT author_id, COUNT(*) AS n FROM {$posts} WHERE author_id IN ({$in}) AND status = 'publish' AND is_anonymous = 1 GROUP BY author_id",
			OBJECT_K
		);
		// Same scope as the stored reply_count (Recount): published replies in published topics.
		$anon_replies = static::db()->get_results(
			"SELECT r.author_id, COUNT(*) AS n FROM {$replies} r INNER JOIN {$posts} p ON p.id = r.post_id WHERE r.author_id IN ({$in}) AND r.status = 'publish' AND p.status = 'publish' AND r.is_anonymous = 1 GROUP BY r.author_id",
			OBJECT_K
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $anon_posts && ! $anon_replies ) {
			return $rows;
		}

		foreach ( $rows as $key => $row ) {
			$uid = (int) ( $row->user_id ?? 0 );
			$dp  = isset( $anon_posts[ $uid ] ) ? (int) $anon_posts[ $uid ]->n : 0;
			$dr  = isset( $anon_replies[ $uid ] ) ? (int) $anon_replies[ $uid ]->n : 0;
			if ( $dp || $dr ) {
				$row              = clone $row;
				$row->post_count  = max( 0, (int) ( $row->post_count ?? 0 ) - $dp );
				$row->reply_count = max( 0, (int) ( $row->reply_count ?? 0 ) - $dr );
				$rows[ $key ]     = $row;
			}
		}
		return $rows;
	}

	/**
	 * One member's profile with showable counts (see with_public_counts()).
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	public static function find_public( int $user_id ): ?object {
		$row = static::find_by_user( $user_id );
		return $row ? static::with_public_counts( array( $row ) )[0] : null;
	}

	/**
	 * Update the last_seen_at timestamp for a user.
	 *
	 * Uses a transient to rate-limit updates to once per minute,
	 * avoiding excessive DB writes on every page load.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function update_last_seen( int $user_id ): void {
		$key = 'jetonomy_seen_' . $user_id;
		if ( get_transient( $key ) ) {
			return; // Already updated within last minute.
		}

		// A bare UPDATE hits nothing for a member who has only ever READ the
		// community, so lurkers never got a profile row: is_online() stayed
		// false forever and the "profile is created on first visit" promise
		// in the Users-screen copy was a lie. Throttled by the transient above, so this costs one
		// SELECT per user per minute at most.
		static::find_or_create( $user_id );

		static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET last_seen_at = %s WHERE user_id = %d',
				now(),
				$user_id
			)
		);

		// Bust the profile row cache so profile READERS see the fresh
		// last_seen_at. Note this does NOT refresh is_online() — that reads
		// its own online_{id} key first and short-circuits; its ≤60s lag is
		// intentional (see the ONLINE_TTL note below).
		Cache::delete( "profile:{$user_id}" );

		set_transient( $key, 1, MINUTE_IN_SECONDS );
	}

	/**
	 * A member's last_seen_at as the current viewer may see it.
	 *
	 * The member and site staff get the exact time. Everyone else learns only
	 * what the online dot shows: "online now" (the current time, so clients
	 * that draw the dot from this field keep working) or nothing.
	 *
	 * @param int         $user_id   Member the value belongs to (0 = masked or anonymous author).
	 * @param string|null $last_seen Stored UTC last_seen_at.
	 * @return string|null UTC 'Y-m-d H:i:s', or null.
	 */
	public static function last_seen_for_viewer( int $user_id, ?string $last_seen ): ?string {
		if ( $user_id <= 0 || empty( $last_seen ) ) {
			return null;
		}
		if ( get_current_user_id() === $user_id || current_user_can( 'jetonomy_moderate' ) || current_user_can( 'manage_options' ) ) {
			return $last_seen;
		}
		// Everyone else learns only what the dot shows, so one rule (is_online) decides: a member who hides their status
		// reveals nothing here, and BuddyNext's presence decides when it is active.
		return self::is_online( $user_id ) ? \Jetonomy\now() : null;
	}

	/**
	 * Whether a member chose not to appear online ("Show when I'm online" off).
	 *
	 * One usermeta key, like the email pause switch. Honoured on every site, with BuddyNext or without: a member who
	 * hid their status before BuddyNext was switched on stays hidden.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function hides_online( int $user_id ): bool {
		return $user_id > 0 && (bool) get_user_meta( $user_id, 'jetonomy_hide_online', true );
	}

	/**
	 * Whether this site lets members choose to hide their status. Off when BuddyNext is active: it owns presence and
	 * its settings, so Jetonomy shows no second toggle (an existing hidden choice is still honoured).
	 *
	 * @return bool
	 */
	public static function online_choice_available(): bool {
		return ! did_action( 'buddynext_loaded' );
	}

	/**
	 * Check if a user is currently online (active within last 5 minutes).
	 *
	 * Result is cached in the object cache for 60 seconds to avoid
	 * N+1 queries when rendering reply lists.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public static function is_online( int $user_id ): bool {
		// BuddyNext owns presence when active: its service decides who is online and who may see it, including a
		// member who hid their status (still shown to themselves and to staff, as on BuddyNext's own pages). It reads
		// jetonomy_hide_online too, so it is asked before the opt-out check below.
		if ( ! self::online_choice_available() && class_exists( '\\BuddyNext\\Realtime\\PresenceService' ) ) {
			return \BuddyNext\Realtime\PresenceService::visible_to_viewer( get_current_user_id() )
				&& \BuddyNext\Realtime\PresenceService::is_online( $user_id );
		}

		// Without BuddyNext: never a dot for a member who opted out.
		if ( self::hides_online( $user_id ) ) {
			return false;
		}

		// A member who hides their own status also stops seeing other members' (they cannot see what they do not share).
		if ( get_current_user_id() !== $user_id && self::hides_online( get_current_user_id() ) ) {
			return false;
		}

		$key    = 'online_' . $user_id;
		$cached = Cache::get( $key );

		if ( false !== $cached ) {
			return (bool) $cached;
		}

		// Presence tolerates up to ONLINE_TTL of staleness by design (Caching
		// Standard §4b) — update_last_seen() does not bust this key; it ages out.
		$profile = static::find_by_user( $user_id );
		if ( ! $profile || empty( $profile->last_seen_at ) ) {
			Cache::set( $key, 0, self::ONLINE_TTL );
			return false;
		}

		$online = ( strtotime( $profile->last_seen_at ) > ( time() - self::ONLINE_WINDOW ) );
		Cache::set( $key, (int) $online, self::ONLINE_TTL );

		return $online;
	}

	/**
	 * The next page of site user ids, by keyset on the users primary key (never a deep OFFSET), for broadcasts to every
	 * member.
	 *
	 * @param int $after Last user id already handled (0 to start).
	 * @param int $limit Page size.
	 * @return int[] User ids, ascending.
	 */
	public static function site_user_ids_after( int $after, int $limit ): array {
		$db = static::db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', $db->get_col( $db->prepare( "SELECT ID FROM {$db->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d", $after, max( 1, $limit ) ) ) ?: array() );
	}

	/**
	 * Return the decoded settings array for a user profile.
	 *
	 * @param int $user_id
	 * @return array Settings key/value pairs, or empty array if none.
	 */
	public static function get_settings( int $user_id ): array {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT settings FROM ' . static::table() . ' WHERE user_id = %d',
				$user_id
			)
		);

		if ( ! $row || empty( $row->settings ) ) {
			return array();
		}

		$decoded = json_decode( $row->settings, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Who counts as a community member: a profile whose WP user still exists
	 * and who is not banned site-wide. One definition for every "N members"
	 * figure (the home pulse, "Your rank #N of M") and the base of the
	 * leaderboard population, so the numbers never disagree.
	 *
	 * @return string SQL condition on this table's user_id (no leading WHERE).
	 */
	protected static function member_sql(): string {
		global $wpdb;
		return "EXISTS (SELECT 1 FROM {$wpdb->users} u WHERE u.ID = user_id)" . Restriction::not_banned_sql( 'user_id', 0 );
	}

	/**
	 * Number of community members (see member_sql()).
	 *
	 * @return int
	 */
	public static function count_members(): int {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) static::db()->get_var( 'SELECT COUNT(*) FROM ' . static::table() . ' WHERE ' . static::member_sql() );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Who may hold a leaderboard position, as a WHERE clause on this table.
	 *
	 * One population for the page, the total, the rank and the REST route, on
	 * the all-time board and on the week and month boards alike.
	 *
	 * @return string SQL fragment beginning with ' WHERE '.
	 */
	protected static function leaderboard_where(): string {
		/*
		 * A profile whose WP user is gone is not a member, and must not occupy a rank:
		 * the view cannot render it (no user to name or link), so dropping it after its
		 * position was spent would leave a hole (... 17, 18, 20) and shift every member
		 * below it.
		 *
		 * Excluded here rather than in the view because this helper is the one
		 * chokepoint the page query, the total and rank_for_user() all share.
		 * Filtering in the view would fix the visible gap while leaving the
		 * count and the rank computed from a different population — the exact
		 * disagreement this file already warns about above, where per-viewer
		 * filtering is refused because rank gaps leak.
		 *
		 * EXISTS over IN: a semi-join against the users PK, so this stays an
		 * index lookup per row instead of materialising the user table.
		 */
		$is_member = static::member_sql();

		/*
		 * A rank is earned. Reputation 0 is the "has not participated yet"
		 * default every new profile starts at, and a negative score is a
		 * penalty - neither may hold a position, or a fresh sign-up fills a
		 * visible slot ahead of nobody and "Your rank #30" greets someone who
		 * has never posted. Defined here, beside the member rule, for the same
		 * reason: the page, the total and rank_for_user() must agree on one
		 * population. Every other ranked surface (Top Members widget,
		 * [jetonomy_leaderboard], the block and classic widget that render it,
		 * GET /leaderboards) reads list_for_leaderboard(), so none can drift.
		 */
		// A member banned site-wide holds no rank either: member_sql() leaves
		// them out (one anti-join on the restrictions (user_id, type) index).
		return " WHERE {$is_member} AND reputation > 0";
	}

	/**
	 * Points each ranked member earned in the last 7 or 30 days, best first (same tie order as the all-time board).
	 *
	 * Read from the dated reputation_changed rows of the activity log, points taken back included. One range scan on
	 * the log's created index, cached 5 minutes like the REST board, and shared by the list, the total and the ranks.
	 *
	 * shortcut: the activity log keeps 90 days by default; an owner who keeps fewer than 30 gets a shorter month board.
	 *
	 * @param string $period 'week' or 'month'.
	 * @return array<int,int> Points keyed by user id.
	 */
	private static function points_earned( string $period ): array {
		return (array) \Jetonomy\Cache::remember(
			"lb:earned:{$period}",
			static function () use ( $period ): array {
				$log = \Jetonomy\table( 'activity_log' );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = static::db()->get_results(
					static::db()->prepare(
						"SELECT user_id, earned FROM ( SELECT user_id AS uid, SUM( CAST( SUBSTRING_INDEX( SUBSTRING_INDEX( metadata, '\"delta\":', -1 ), ',', 1 ) AS SIGNED ) ) AS earned
							FROM {$log} WHERE action = 'reputation_changed' AND created_at > %s GROUP BY user_id HAVING earned > 0 ) e
							INNER JOIN " . static::table() . ' ON user_id = uid' . static::leaderboard_where() . ' ORDER BY earned DESC, user_id DESC',
						gmdate( 'Y-m-d H:i:s', time() - ( 'week' === $period ? WEEK_IN_SECONDS : 30 * DAY_IN_SECONDS ) )
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return array_map( 'intval', array_column( $rows ?: array(), 'earned', 'user_id' ) );
			},
			300
		);
	}

	/**
	 * Count profiles eligible for the leaderboard in a given period.
	 *
	 * Single source of truth for the leaderboard total, used to compute accurate
	 * pagination on both the server-rendered view and the REST response; a
	 * `count( $rows ) >= $per_page` heuristic shows a phantom "Load More" when the
	 * total is an exact multiple of the page size.
	 *
	 * @param string $period One of 'week', 'month', or 'all'.
	 * @return int Total profile count for the period.
	 */
	public static function count_for_leaderboard( string $period = 'all' ): int {
		if ( 'all' !== $period ) {
			return count( self::points_earned( $period ) );
		}
		$where = static::leaderboard_where();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) static::db()->get_var( 'SELECT COUNT(*) FROM ' . static::table() . $where );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Fetch one ranked page of leaderboard profiles.
	 *
	 * Shared by the server-rendered leaderboard view and the REST controller
	 * so both render an identical, identically-ordered page.
	 *
	 * @param string $period   One of 'week', 'month', or 'all'.
	 * @param int    $limit    Page size.
	 * @param int    $offset   Row offset.
	 * @param string $order_by ORDER BY clause. Trusted: callers pass a fixed
	 *                         literal or a value already vetted via the
	 *                         `jetonomy_users_query_args` filter. Defaults to
	 *                         'reputation DESC, user_id DESC'. The user_id half is
	 *                         load-bearing, not cosmetic: under LIMIT/OFFSET,
	 *                         MySQL may return tied rows in a different order for
	 *                         each page, so without it a member tied on
	 *                         reputation could appear on both pages of the board
	 *                         or on neither. Both halves DESC so the
	 *                         reputation_user (reputation, user_id) index serves
	 *                         the sort as a backward scan: a mixed ASC/DESC order
	 *                         filesorts the whole table on every page view
	 *                         (14 ms vs 0.25 ms at 20k profiles). Tied members
	 *                         share one competition rank either way.
	 * @return object[] Profile rows for the page (empty array when none). On the week and month boards `reputation`
	 *                  holds the points earned in that period, the number the row is ranked by.
	 */
	public static function list_for_leaderboard( string $period = 'all', int $limit = 20, int $offset = 0, string $order_by = 'reputation DESC, user_id DESC' ): array {
		// Deliberately NOT block-filtered — a ranking, not a content feed.
		// Per-viewer filtering would re-rank the board and leak "you blocked
		// someone" via rank gaps.
		$where  = static::leaderboard_where();
		$earned = 'all' === $period ? array() : self::points_earned( $period );
		if ( 'all' !== $period ) {
			$ids = array_keys( $earned );
			if ( 'reputation DESC, user_id DESC' === $order_by ) {
				$ids      = array_slice( $ids, $offset, $limit ); // Already in this order.
				$order_by = 'FIELD( user_id, ' . implode( ',', $ids ) . ' )';
				$offset   = 0;
			}
			if ( ! $ids ) {
				return array();
			}
			$where = ' WHERE user_id IN ( ' . implode( ',', $ids ) . ' )';
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = static::db()->get_results(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . $where . ' ORDER BY ' . $order_by . ' LIMIT %d OFFSET %d',
				$limit,
				$offset
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $earned ? (array) $rows : array() as $row ) {
			$row->reputation = $earned[ (int) $row->user_id ];
		}
		return $rows ? static::with_public_counts( $rows ) : array();
	}

	/**
	 * Competition ranks for one PAGE of leaderboard rows.
	 *
	 * The single definition of "what number goes beside this member", so the
	 * server-rendered board, this REST endpoint and anything added later cannot
	 * disagree. They already had: the web view derived shared 1224 ranks while
	 * the REST controller numbered rows positionally with its own `$rank++`, so
	 * the mobile app contradicted the "Your rank #N" badge the same member saw
	 * on the web.
	 *
	 * Ties share a rank and the next distinct reputation resumes at its ordinal
	 * position - 10, 10, 12 - which is correct 1224 ranking, not a gap. The
	 * FIRST row is seeded from rank_for_user() rather than from $offset, because
	 * a tie can straddle a page boundary: the top row of page 2 may share the
	 * rank of the last row of page 1, and only a real rank query knows that.
	 *
	 * @param object[] $leaders Rows from list_for_leaderboard(), in order.
	 * @param string   $period  Period the board was built for.
	 * @param int      $offset  Offset the page was fetched with.
	 * @return array<int, int> Rank per row, keyed by the row's position in $leaders.
	 */
	public static function competition_ranks( array $leaders, string $period, int $offset ): array {
		$ranks    = array();
		$prev_rep = null;
		$rank     = 0;

		foreach ( array_values( $leaders ) as $i => $leader ) {
			$rep = (int) ( $leader->reputation ?? 0 );

			if ( null === $prev_rep ) {
				$rank = self::rank_for_user( (int) ( $leader->user_id ?? 0 ), $period );
			} elseif ( $rep < $prev_rep ) {
				$rank = $offset + $i + 1;
			}

			$prev_rep    = $rep;
			$ranks[ $i ] = $rank;
		}

		return $ranks;
	}

	/**
	 * Competition rank of one user on the leaderboard for a period.
	 *
	 * Two scalar queries (the user's reputation, then a COUNT of profiles ahead
	 * of them) on the all-time board, the shared points list on the others.
	 * Ties share a rank (standard "1224" competition ranking). Returns 0 when
	 * the user has no profile or earned nothing in the period (i.e. unranked).
	 *
	 * @param int    $user_id User to rank.
	 * @param string $period  One of 'week', 'month', or 'all'.
	 * @return int Rank (1-based), or 0 if the user is not on this board.
	 */
	public static function rank_for_user( int $user_id, string $period = 'all' ): int {
		if ( $user_id < 1 ) {
			return 0;
		}
		if ( 'all' !== $period ) {
			$earned = self::points_earned( $period );
			$mine   = $earned[ $user_id ] ?? 0;
			return $mine ? 1 + count( array_filter( $earned, static fn( int $points ): bool => $points > $mine ) ) : 0;
		}
		$where = static::leaderboard_where();
		$table = static::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rep = static::db()->get_var(
			static::db()->prepare(
				'SELECT reputation FROM ' . $table . $where . ' AND user_id = %d',
				$user_id
			)
		);
		if ( null === $rep ) {
			return 0;
		}
		$ahead = (int) static::db()->get_var(
			static::db()->prepare(
				'SELECT COUNT(*) FROM ' . $table . $where . ' AND reputation > %d',
				(int) $rep
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $ahead + 1;
	}


	/**
	 * Sortable columns of the wp-admin Users screen, each an indexed column of
	 * this table: reputation (reputation_user), last seen (seen_reputation) and
	 * joined as account order (the primary key; user ids grow with registration,
	 * and wp_users.user_registered carries no index).
	 */
	public const ADMIN_SORTS = array(
		'reputation' => 'p.reputation',
		'last_seen'  => 'p.last_seen_at',
		'joined'     => 'p.user_id',
	);

	/**
	 * The wp-admin Users screen: profiles joined to their account, by
	 * reputation, filtered by trust level and a login/name/email search.
	 *
	 * @param string $trust  Trust level, or '' for any.
	 * @param string $search Text to match.
	 * @param int    $limit   Max rows.
	 * @param int    $offset  Offset.
	 * @param string $orderby One of the ADMIN_SORTS keys; anything else falls back to reputation.
	 * @param string $order   ASC or DESC.
	 * @return object[] Profile rows plus user_login, wp_display_name, user_email, user_registered.
	 */
	public static function list_for_admin( string $trust, string $search, int $limit, int $offset, string $orderby = 'reputation', string $order = 'DESC' ): array {
		global $wpdb;
		[ $where, $args ] = self::admin_where( $trust, $search );
		$column           = self::ADMIN_SORTS[ $orderby ] ?? self::ADMIN_SORTS['reputation'];
		$dir              = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		// user_id breaks ties so paging never repeats or skips a row.
		$order_sql = 'p.user_id' === $column ? "p.user_id {$dir}" : "{$column} {$dir}, p.user_id {$dir}";
		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT p.*, u.user_login, u.display_name as wp_display_name, u.user_email, u.user_registered FROM ' . static::table() . " p
				 INNER JOIN {$wpdb->users} u ON u.ID = p.user_id
				 WHERE {$where}
				 ORDER BY {$order_sql}
				 LIMIT %d OFFSET %d",
				...array_merge( $args, array( $limit, $offset ) )
			)
		) ?: array();
	}

	/**
	 * How many profiles list_for_admin() pages through.
	 *
	 * @param string $trust  Trust level, or ''.
	 * @param string $search Text to match.
	 * @return int
	 */
	public static function count_for_admin( string $trust, string $search ): int {
		global $wpdb;
		[ $where, $args ] = self::admin_where( $trust, $search );
		$sql              = 'SELECT COUNT(*) FROM ' . static::table() . " p INNER JOIN {$wpdb->users} u ON u.ID = p.user_id WHERE {$where}";
		return (int) ( $args ? static::db()->get_var( static::db()->prepare( $sql, ...$args ) ) : static::db()->get_var( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only when $args.
	}

	/**
	 * WHERE for the wp-admin Users screen.
	 *
	 * @param string $trust  Trust level, or ''.
	 * @param string $search Text to match.
	 * @return array{0:string,1:array}
	 */
	private static function admin_where( string $trust, string $search ): array {
		$where = array( '1=1' );
		$args  = array();
		if ( '' !== $trust && is_numeric( $trust ) ) {
			$where[] = 'p.trust_level = %d';
			$args[]  = absint( $trust );
		}
		if ( '' !== $search ) {
			$like    = '%' . static::db()->esc_like( $search ) . '%';
			$where[] = '(u.user_login LIKE %s OR u.display_name LIKE %s OR u.user_email LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/**
	 * One keyset slice of profiles still eligible for automatic promotion
	 * (trust level below 4), by user id.
	 *
	 * With $next (the thresholds of levels 1-3) only members whose topic and reply count, reputation and account age
	 * reach the level above their own are returned: nobody else can be promoted, so the sweep skips them. Replies
	 * received is still checked by the caller.
	 *
	 * @param int              $after Return rows with user_id greater than this.
	 * @param int              $limit Slice size.
	 * @param array<int,array> $next  Level => thresholds (posts, days_active, reputation); empty = every row below 4.
	 * @return object[] Rows with user_id, post_count, reply_count, reputation, trust_level, created_at.
	 */
	public static function list_for_trust_batch( int $after, int $limit, array $next = array() ): array {
		$where = 'trust_level < 4';
		$args  = array();
		if ( $next ) {
			$any = array();
			for ( $level = 0; $level < 3; $level++ ) {
				$req    = (array) ( $next[ $level + 1 ] ?? array() );
				$clause = 'trust_level = %d AND post_count + reply_count >= %d AND reputation >= %d';
				array_push( $args, $level, (int) ( $req['posts'] ?? 0 ), (int) ( $req['reputation'] ?? 0 ) );
				$days = (int) ( $req['days_active'] ?? 0 );
				if ( $days > 0 ) {
					$clause .= ' AND created_at <= %s';
					$args[]  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
				}
				$any[] = "( {$clause} )";
			}
			$where = '( ' . implode( ' OR ', $any ) . ' )';
		}
		array_push( $args, $after, $limit );
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT user_id, post_count, reply_count, reputation, trust_level, created_at FROM ' . static::table() . " WHERE {$where} AND user_id > %d ORDER BY user_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds placeholders only.
				...$args
			)
		) ?: array();
	}

	/**
	 * Profiles whose avatar URL contains a text fragment (e.g. an upload's file path).
	 *
	 * @param string $fragment Literal text, LIKE-escaped here.
	 * @return int
	 */
	public static function count_avatar_containing( string $fragment ): int {
		return (int) static::db()->get_var(
			static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . ' WHERE avatar_url LIKE %s', '%' . static::db()->esc_like( $fragment ) . '%' )
		);
	}

	/**
	 * Profile rows for a set of users, read straight from the table (no cache).
	 *
	 * @param int[] $user_ids User ids (non-empty).
	 * @return object[]
	 */
	public static function list_by_user_ids( array $user_ids ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return static::db()->get_results( static::db()->prepare( 'SELECT * FROM ' . static::table() . " WHERE user_id IN ({$placeholders})", ...$user_ids ) ) ?: array();
	}

	/**
	 * Profiles created at or before a moment that have not had the
	 * verification reminder yet, oldest first.
	 *
	 * @param string $cutoff UTC MySQL datetime.
	 * @param int    $limit  Batch size.
	 * @return object[] Rows with user_id, created_at.
	 */
	public static function list_awaiting_verification_reminder( string $cutoff, int $limit ): array {
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT user_id, created_at
				 FROM ' . static::table() . '
				 WHERE verification_reminder_sent_at IS NULL
				   AND created_at <= %s
				 ORDER BY created_at ASC
				 LIMIT %d',
				$cutoff,
				$limit
			)
		) ?: array();
	}

	/**
	 * Stamp the verification reminder as handled for a user, so the reminder
	 * sweep skips them from now on.
	 *
	 * @param int $user_id WP user id.
	 * @return bool
	 */
	public static function mark_verification_reminder_sent( int $user_id ): bool {
		return self::update_profile( $user_id, array( 'verification_reminder_sent_at' => current_time( 'mysql', true ) ) );
	}
}
