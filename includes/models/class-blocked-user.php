<?php
/**
 * Blocked-user model.
 *
 * The user-blocking safety primitive (Apple Guideline 1.2 — UGC apps must let a
 * member block an abusive member). Ships in FREE.
 *
 * exclusion_sql() / blocked_ids() are wired into the read surfaces — search,
 * sidebar, user profile, the users and posts controllers, Reply::list_by_user,
 * and (via free's block state) Pro DM delivery — so a blocked member's content
 * is filtered out of the blocker's view and DMs are refused in both directions.
 *
 * @package Jetonomy
 * @since   1.7.1
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use function Jetonomy\now;

class BlockedUser extends Model {

	/**
	 * Above this many blocked IDs, exclusion_sql() switches from an inlined
	 * `NOT IN (1,2,3)` list to a `NOT IN (SELECT ...)` semi-join so the SQL
	 * text itself stays bounded no matter how many users someone has blocked.
	 */
	private const INLINE_CAP = 500;

	/**
	 * Per-request memo of blocked_ids() results, keyed by viewer_id.
	 *
	 * Guarantees "once per request" even without a persistent object cache —
	 * a single page render can call exclusion_sql() (and therefore
	 * blocked_ids()) 8+ times across feed/search/notifications enrichment.
	 *
	 * @var array<int,int[]>
	 */
	private static array $memo = array();

	/**
	 * Whether the per-request memo reset has been registered.
	 *
	 * @var bool
	 */
	private static bool $memo_registered = false;

	protected static function table_name(): string {
		return 'blocked_users';
	}

	/**
	 * Block a user.
	 *
	 * @param int $blocker_id The user doing the blocking.
	 * @param int $blocked_id The user being blocked.
	 * @return true|WP_Error True on success (including "already blocked").
	 */
	public static function block( int $blocker_id, int $blocked_id ): bool|WP_Error {
		$blocker_id = absint( $blocker_id );
		$blocked_id = absint( $blocked_id );

		if ( $blocker_id === $blocked_id ) {
			return new WP_Error(
				'jetonomy_cannot_block_self',
				__( 'You cannot block yourself.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		if ( ! get_userdata( $blocked_id ) ) {
			return new WP_Error(
				'jetonomy_not_found',
				__( 'User not found.', 'jetonomy' ),
				array( 'status' => 404 )
			);
		}

		// Moderators must stay reachable — otherwise a member self-removes
		// from moderation surfaces (flag responses, moderator replies) by
		// blocking the moderator handling their case.
		if ( user_can( $blocked_id, 'manage_options' ) || user_can( $blocked_id, 'jetonomy_moderate' ) ) {
			return new WP_Error(
				'jetonomy_cannot_block_moderator',
				__( 'You cannot block a moderator.', 'jetonomy' ),
				array( 'status' => 403 )
			);
		}

		$inserted = static::db()->query(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- static::table() is a trusted prefixed table name, not user input.
				'INSERT IGNORE INTO ' . static::table() . ' (blocker_id, blocked_id, created_at) VALUES (%d, %d, %s)',
				$blocker_id,
				$blocked_id,
				now()
			)
		);

		self::bust_cache( $blocker_id );

		// Already blocked, or a parallel request stored the block first: it is a success, but nothing happened here, so
		// the hook (which the request that stored the row fires) does not fire again.
		if ( 1 !== $inserted ) {
			return true;
		}

		/**
		 * Fires after a user blocks another user.
		 *
		 * @since 1.7.1
		 * @param int $blocker_id The user doing the blocking.
		 * @param int $blocked_id The user being blocked.
		 */
		do_action( 'jetonomy_user_blocked', $blocker_id, $blocked_id );

		return true;
	}

	/**
	 * Unblock a user.
	 *
	 * @param int $blocker_id The user removing the block.
	 * @param int $blocked_id The user being unblocked.
	 */
	public static function unblock( int $blocker_id, int $blocked_id ): bool {
		$blocker_id = absint( $blocker_id );
		$blocked_id = absint( $blocked_id );

		$removed = static::db()->delete(
			static::table(),
			array(
				'blocker_id' => $blocker_id,
				'blocked_id' => $blocked_id,
			)
		);
		$deleted = false !== $removed;

		self::bust_cache( $blocker_id );

		// Nothing to unblock (never blocked, or a parallel request already did): not an event.
		if ( ! $removed ) {
			return $deleted;
		}

		/**
		 * Fires after a user unblocks another user.
		 *
		 * @since 1.7.1
		 * @param int $blocker_id The user removing the block.
		 * @param int $blocked_id The user being unblocked.
		 */
		do_action( 'jetonomy_user_unblocked', $blocker_id, $blocked_id );

		return $deleted;
	}

	/**
	 * One-way check: has $blocker_id blocked $blocked_id?
	 */
	public static function is_blocked( int $blocker_id, int $blocked_id ): bool {
		// Through blocked_ids() so jetonomy_blocked_user_ids (e.g. BuddyNext blocks) counts here too.
		return in_array( $blocked_id, self::blocked_ids( $blocker_id ), true );
	}

	/**
	 * Mark + scrub a content row authored by a user the viewer has blocked.
	 *
	 * THE tombstone. Sets `is_blocked_author` on the row and empties the named
	 * authored-text fields SERVER-SIDE, so blocked text never reaches the
	 * client and no surface depends on a client honouring a flag to hide it.
	 *
	 * Rows are tombstoned, never dropped: the caller's row count stays stable
	 * per viewer (pagination / `has_more` don't shift), a reply keeps its node
	 * so innocent child replies aren't orphaned, and a deep link resolves to a
	 * real "you blocked this user" state instead of a lying 404.
	 *
	 * `author_id` is deliberately left intact — templates need it to render the
	 * Unblock affordance, and avatar/permission checks would error on a null
	 * author.
	 *
	 * Anonymous rows are left alone: the notice would tell the blocker who wrote them.
	 *
	 * Callers pass their own authored-text field list because the shapes differ
	 * (a reply has no title). Everything else about the treatment is identical,
	 * which is why it lives here once rather than per model.
	 *
	 * @since 1.8.0
	 * @param object   $row         Content row, mutated in place.
	 * @param int[]    $blocked_ids Viewer's blocked author ids.
	 * @param string[] $fields      Authored-text fields to empty when blocked.
	 */
	public static function apply_tombstone( object $row, array $blocked_ids, array $fields ): void {
		$row->is_blocked_author = empty( $row->is_anonymous ) && in_array( (int) ( $row->author_id ?? 0 ), $blocked_ids, true );

		if ( ! $row->is_blocked_author ) {
			return;
		}

		foreach ( $fields as $field ) {
			if ( property_exists( $row, $field ) ) {
				$row->$field = '';
			}
		}
	}

	/**
	 * EITHER-direction check — the DM gate predicate ONLY.
	 *
	 * Deliberately distinct from {@see self::is_blocked()}. Blocking is
	 * one-way for read-surface filtering (only the blocker stops seeing the
	 * blocked user's content), but a DM conversation is a two-party channel —
	 * if either side has blocked the other, new messages must not go through.
	 */
	public static function is_blocked_between( int $a, int $b ): bool {
		return self::is_blocked( $a, $b ) || self::is_blocked( $b, $a );
	}

	/**
	 * The user IDs $viewer_id has blocked. THE primitive every read-surface
	 * exclusion is built on.
	 *
	 * Loaded once per request (self::$memo) and cached for 5 minutes
	 * (Cache::remember — correctly caches an empty array, so "no blocks", the
	 * ~99% case, is a cache HIT rather than a repeated miss).
	 *
	 * @param int $viewer_id Viewer user ID. <= 0 (guest) short-circuits to [].
	 * @return int[]
	 */
	public static function blocked_ids( int $viewer_id ): array {
		if ( $viewer_id <= 0 ) {
			return array();
		}

		/*
		 * Register the reset on first read.
		 *
		 * This memo is keyed by VIEWER ID and was never wired into
		 * Cache::reset_memos(), which made it a cross-test leak: PHPUnit runs
		 * every test in one process while rolling the DB back, InnoDB reuses
		 * auto-increment ids, so a block list memoised for user 5 in one test
		 * was inherited by an unrelated user 5 in the next. Blocked ids feed
		 * content visibility and permission checks, so the damage showed up as
		 * permission failures in tests that never mentioned blocking - and
		 * which test failed depended on which ids happened to collide, so the
		 * failing NAME moved between runs.
		 *
		 * In production a request and a process are the same thing and this
		 * changes nothing.
		 */
		if ( ! self::$memo_registered ) {
			self::$memo_registered = true;
			\Jetonomy\Cache::register_memo_reset(
				static function (): void {
					self::$memo = array();
				}
			);
		}

		if ( isset( self::$memo[ $viewer_id ] ) ) {
			return self::$memo[ $viewer_id ];
		}

		$ids = \Jetonomy\Cache::remember(
			"blocks:{$viewer_id}",
			function () use ( $viewer_id ) {
				$rows = static::db()->get_col(
					static::db()->prepare(
						'SELECT blocked_id FROM ' . static::table() . ' WHERE blocker_id = %d',
						$viewer_id
					)
				);
				return array_map( 'absint', $rows ?: array() );
			},
			300
		);

		/**
		 * Filter the set of user IDs blocked by $viewer_id.
		 *
		 * Lets Pro / 3rd-party code widen the exclusion set (e.g. a Pro
		 * "mute" feature) without touching this model.
		 *
		 * @since 1.7.1
		 * @param int[] $ids       Blocked user IDs.
		 * @param int   $viewer_id Viewer user ID.
		 */
		$ids = (array) apply_filters( 'jetonomy_blocked_user_ids', $ids, $viewer_id );
		$ids = array_values( array_unique( array_map( 'absint', $ids ) ) );

		self::$memo[ $viewer_id ] = $ids;

		return $ids;
	}

	/**
	 * Paginated list of users $blocker_id has blocked.
	 *
	 * Returns raw rows (blocked_id, created_at) — callers batch-enrich user
	 * display data (e.g. Base_Controller::batch_load_users()) rather than
	 * resolving it here, so this model stays REST-shape-agnostic.
	 *
	 * @return object[]
	 */
	public static function list_by_blocker( int $blocker_id, int $limit = 20, int $offset = 0 ): array {
		return static::db()->get_results(
			static::db()->prepare(
				// Tiebreaker is blocked_id, NOT id: this table has a composite
				// primary key (blocker_id, blocked_id) and no id column at all.
				'SELECT blocked_id, created_at FROM ' . static::table() . ' WHERE blocker_id = %d ORDER BY created_at DESC, blocked_id DESC LIMIT %d OFFSET %d',
				$blocker_id,
				$limit,
				$offset
			)
		) ?: array();
	}

	public static function count_by_blocker( int $blocker_id ): int {
		return (int) static::db()->get_var(
			static::db()->prepare(
				'SELECT COUNT(*) FROM ' . static::table() . ' WHERE blocker_id = %d',
				$blocker_id
			)
		);
	}

	/**
	 * Build a `NOT IN (...)` exclusion fragment for a read-surface query.
	 *
	 * Mirrors the proven contract of Space::content_visibility_sql() and
	 * Read_Visibility::post_clause(): [ sql, params ], and returns
	 * `['', []]` when there's nothing to filter so every call site's
	 * `if ( '' !== $sql )` guard is a total no-op for guests and the ~99% of
	 * viewers with no blocks — zero added JOINs/WHEREs/params.
	 *
	 * The ids are INLINED with an EMPTY $params array by design: call sites
	 * (e.g. Search_Controller::search_posts()) splat several ordered
	 * fragments' params into one prepare() call, so a non-empty $params here
	 * would have to land in the exact right ordinal slot across ~15 call
	 * sites — one misordered array_merge is a silent wrong-data bug no test
	 * catches. The ids come from absint() on a bigint-unsigned PK column, so
	 * inlining them is injection-safe.
	 *
	 * @param int|null $viewer_id Viewer ID. Null = current user; pass 0 to force guest.
	 * @param string   $alias     Table alias without trailing dot (e.g. 'p'); '' if unaliased.
	 * @param string   $column    Column holding the author/user ID to exclude on.
	 * @return array{0:string,1:array} [SQL fragment, bind values]
	 */
	public static function exclusion_sql( ?int $viewer_id, string $alias = '', string $column = 'author_id' ): array {
		$viewer_id = $viewer_id ?? get_current_user_id();
		$col       = ( '' !== $alias ? $alias . '.' : '' ) . $column;

		// Members whose account is paused for deletion are hidden from everyone but themselves and site admins (2.2.3),
		// guests included, through this same fragment so every list that hides blocked authors hides them too.
		$paused_sql = \Jetonomy\Privacy::hidden_sql( $col, max( 0, $viewer_id ) );

		$ids = $viewer_id > 0 ? self::blocked_ids( $viewer_id ) : array();
		if ( empty( $ids ) ) {
			return array( $paused_sql, array() );
		}
		$and = '' !== $paused_sql ? $paused_sql . ' AND ' : '';
		// An anonymous topic, reply or notice stays: leaving it out would tell the blocker who wrote it.
		$flag = array(
			'author_id' => 'is_anonymous',
			'actor_id'  => 'actor_anonymous',
		)[ $column ] ?? '';
		$anon = '' !== $flag ? ' OR ' . ( '' !== $alias ? $alias . '.' : '' ) . $flag . ' = 1' : '';

		if ( count( $ids ) > self::INLINE_CAP ) {
			return array(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $col is built from a fixed alias/column, not user input; the %d placeholder still carries $viewer_id.
				$and . "({$col} NOT IN (SELECT blocked_id FROM " . static::table() . " WHERE blocker_id = %d){$anon})",
				array( $viewer_id ),
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are absint()'d bigint-unsigned PK values from blocked_ids(); inlining (instead of %d placeholders) keeps $params empty so this fragment never shifts the ordinal position of a caller's own prepare() params.
		return array( $and . "({$col} NOT IN (" . implode( ',', $ids ) . "){$anon})", array() );
	}

	/**
	 * Clear the per-request memo + persistent cache for a blocker.
	 *
	 * Blocking is one-way, so only the blocker's own cache entry ever
	 * changes — exactly one key per mutation.
	 */
	private static function bust_cache( int $blocker_id ): void {
		\Jetonomy\Cache::delete( "blocks:{$blocker_id}" );
		unset( self::$memo[ $blocker_id ] );
		// The notification counters apply the block exclusion on actor_id,
		// so a block/unblock changes them for the blocker.
		Notification::bust_user_cache( $blocker_id );
	}
}
