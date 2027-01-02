<?php
/**
 * Notification model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;

class Notification extends Model {

	protected static function table_name(): string {
		return 'notifications';
	}

	/**
	 * Notices that say "Someone": the recipient is never told who it was.
	 */
	public const SOMEONE_TYPES = array( 'vote_on_post', 'reaction' );

	/**
	 * The member a notice may show, 0 when it must not name one.
	 *
	 * `actor_id` stays on the row for the block and ban rules; every surface that shows a notice reads this.
	 *
	 * @param object $row Notification row (actor_id, actor_anonymous, type).
	 * @return int
	 */
	public static function shown_actor( object $row ): int {
		return ! empty( $row->actor_anonymous ) || in_array( (string) ( $row->type ?? '' ), self::SOMEONE_TYPES, true ) ? 0 : (int) ( $row->actor_id ?? 0 );
	}

	/**
	 * Create a new notification.
	 *
	 * Automatically sets is_read to 0 and created_at if absent.
	 *
	 * @param array $data Column data (user_id, type, object_type, object_id, actor_id, etc.).
	 * @return int Inserted row ID.
	 */
	public static function create( array $data ): int {
		/**
		 * Filter whether ANY Jetonomy notification should be created at all.
		 *
		 * Global veto, not a per-type preference (preferences live in the
		 * notifier's own gates). Mirrors BuddyNext's
		 * buddynext_notification_should_send: buddynext-importer flips this
		 * to false for the duration of a migration run so imported forum
		 * content never fans out a notification per row. The same filter is
		 * honoured by Notifier::should_email(), so one veto silences rows
		 * and emails together.
		 *
		 * @since 1.9.0
		 *
		 * @param bool $should_send Whether to create the notification.
		 */
		if ( ! apply_filters( 'jetonomy_notification_should_send', true ) ) {
			return 0;
		}

		$data = array_merge(
			array(
				'is_read'    => 0,
				'created_at' => now(),
			),
			$data
		);

		$id = static::insert( $data );

		if ( $id > 0 && ! empty( $data['user_id'] ) ) {
			self::bust_user_cache( (int) $data['user_id'] );
		}

		return $id;
	}

	/**
	 * List notifications for a user, newest first.
	 *
	 * @param int $user_id
	 * @param int $limit
	 * @param int $offset
	 * @return object[]
	 */
	public static function list_for_user( int $user_id, int $limit = 20, int $offset = 0 ): array {
		[ $visible_sql, $visible_params ] = self::visibility_sql( $user_id );

		// Message_Composer: `message` is rebuilt in the reader's language (the stored text is only the fallback).
		return \Jetonomy\Notifications\Message_Composer::apply(
			static::db()->get_results(
				static::db()->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name + fixed fragment from visibility_sql(); values bound below.
					'SELECT n.* FROM ' . static::table() . ' n WHERE n.user_id = %d' . $visible_sql . ' ORDER BY n.created_at DESC, n.id DESC LIMIT %d OFFSET %d',
					array_merge( array( $user_id ), $visible_params, array( $limit, $offset ) )
				)
			) ?: array()
		);
	}

	/**
	 * Mark a single notification as read.
	 *
	 * @param int $id Notification row ID.
	 * @return bool True on success.
	 */
	public static function mark_read( int $id ): bool {
		// Load first: the row id alone can't name whose counters to bust.
		$row    = static::find( $id );
		$result = static::update( $id, array( 'is_read' => 1 ) );
		if ( $row && ! empty( $row->user_id ) ) {
			self::bust_user_cache( (int) $row->user_id );
		}
		return $result;
	}

	/**
	 * Mark all unread notifications for a user as read.
	 *
	 * @param int $user_id
	 */
	public static function mark_all_read( int $user_id ): void {
		static::db()->update(
			static::table(),
			array( 'is_read' => 1 ),
			array(
				'user_id' => $user_id,
				'is_read' => 0,
			)
		);
		self::bust_user_cache( $user_id );
	}

	/**
	 * Return the count of unread notifications for a user.
	 *
	 * @param int $user_id
	 * @return int
	 */
	public static function unread_count( int $user_id ): int {
		// Cached 60s: the highest-QPS query in the plugin —
		// the header bell reads it on EVERY page view for every logged-in
		// user. Busted by every named write path via bust_user_cache();
		// the cron bulk mark-read/prune, space purge and privacy erase have
		// no per-user loop and are TTL-BOUNDED (≤60s stale badge) — do not
		// claim they bust.
		$cached = \Jetonomy\Cache::get( "notif:unread:{$user_id}" );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// Same visibility rules as every list/count path (visibility_sql()) or
		// the header badge disagrees with what the notifications list shows.
		[ $visible_sql, $visible_params ] = self::visibility_sql( $user_id );
		$table                            = static::table();

		$count = (int) static::db()->get_var(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT COUNT(*) FROM {$table} n WHERE n.user_id = %d AND n.is_read = 0{$visible_sql}",
				array_merge( array( $user_id ), $visible_params )
			)
		);

		\Jetonomy\Cache::set( "notif:unread:{$user_id}", $count, 60 );
		return $count;
	}

	/**
	 * Bust the cached notification counters for one user.
	 *
	 * The single bust point for notif:unread:{id} + notif:counts:{id} —
	 * called from create(), mark_read(), mark_all_read(), delete_for_user(),
	 * mark_read_for_user(), and BlockedUser::bust_cache() (the counts apply
	 * the block exclusion, so blocking changes them).
	 *
	 * @param int $user_id Recipient whose counters changed.
	 */
	public static function bust_user_cache( int $user_id ): void {
		\Jetonomy\Cache::delete_many(
			array(
				"notif:unread:{$user_id}",
				"notif:counts:{$user_id}",
			)
		);
	}

	/**
	 * Return the total notification count for a user (read + unread).
	 * Paired with list_for_user() for pagination totals.
	 *
	 * Accepts the same filter slugs as list_for_user_with_targets() so the
	 * paginator and the filter-tab badges agree on the visible row count.
	 *
	 * @param int    $user_id User whose notifications to count.
	 * @param string $filter  One of: all|unread|mentions|replies|votes|badges.
	 * @param string $since   UTC MySQL datetime: only rows created at or after it ('' = all).
	 * @return int
	 */
	public static function count_for_user( int $user_id, string $filter = 'all', string $since = '' ): int {
		[ $where, $params ] = self::filter_where( $filter, $since );

		// Must mirror list_for_user_with_targets() exactly or pagination
		// totals disagree with the visible list.
		[ $visible_sql, $visible_params ] = self::visibility_sql( $user_id );
		$where                           .= $visible_sql;
		$params                           = array_merge( $params, $visible_params );

		$sql = 'SELECT COUNT(*) FROM ' . static::table() . ' n WHERE n.user_id = %d' . $where;

		return (int) static::db()->get_var(
			static::db()->prepare( $sql, array_merge( array( $user_id ), $params ) )
		);
	}

	/**
	 * Return a single page of notifications enriched with deep-link target
	 * data (post slug, space slug, parent reply id) so callers can build URLs
	 * without firing one query per row.
	 *
	 * The result includes every row's notification columns plus four extra
	 * fields: `post_slug`, `space_slug`, `reply_id`, and `reply_post_slug` —
	 * whichever apply for the row's object_type. Unmatched fields are null.
	 *
	 * Two LEFT JOIN chains run side-by-side: one for 'post' object_type, one
	 * for 'reply' object_type. The user_read_created index drives the WHERE
	 * + ORDER BY, and the joined tables are looked up by primary key.
	 *
	 * @param int    $user_id User whose notifications to return.
	 * @param int    $limit   Page size.
	 * @param int    $offset  Page offset.
	 * @param string $filter  One of: all|unread|mentions|replies|votes|badges.
	 * @param string $since   UTC MySQL datetime: only rows created at or after it ('' = all).
	 * @return object[] Enriched notification rows, newest first.
	 */
	public static function list_for_user_with_targets( int $user_id, int $limit = 20, int $offset = 0, string $filter = 'all', string $since = '' ): array {
		global $wpdb;

		$notifs  = static::table();
		$posts   = \Jetonomy\table( 'posts' );
		$spaces  = \Jetonomy\table( 'spaces' );
		$replies = \Jetonomy\table( 'replies' );

		[ $where, $params ] = self::filter_where( $filter, $since );

		// Blocked / banned actors and dead targets. Must match count_for_user().
		[ $visible_sql, $visible_params ] = self::visibility_sql( $user_id );
		$where                           .= $visible_sql;
		$params                           = array_merge( $params, $visible_params );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names interpolated; user data passed via $wpdb->prepare placeholders.
		$sql = "SELECT n.*,
				p.slug  AS post_slug,
				sp.slug AS space_slug,
				r.id    AS reply_id,
				rp.slug AS reply_post_slug,
				rsp.slug AS reply_space_slug
			FROM {$notifs} n
			LEFT JOIN {$posts}   p   ON ( n.object_type = 'post'  AND n.object_id = p.id )
			LEFT JOIN {$spaces}  sp  ON ( n.object_type = 'post'  AND sp.id = p.space_id )
			LEFT JOIN {$replies} r   ON ( n.object_type = 'reply' AND n.object_id = r.id )
			LEFT JOIN {$posts}   rp  ON ( n.object_type = 'reply' AND rp.id = r.post_id )
			LEFT JOIN {$spaces}  rsp ON ( n.object_type = 'reply' AND rsp.id = rp.space_id )
			WHERE n.user_id = %d{$where}
			ORDER BY n.created_at DESC, n.id DESC
			LIMIT %d OFFSET %d";

		$prepared = $wpdb->prepare( $sql, array_merge( array( $user_id ), $params, array( $limit, $offset ) ) );
		$rows     = $wpdb->get_results( $prepared );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Message_Composer: `message` is rebuilt in the reader's language (the stored text is only the fallback).
		return \Jetonomy\Notifications\Message_Composer::apply( $rows ?: array() );
	}

	/**
	 * Remove the notifications an actor caused about one object, for everyone
	 * who received them (e.g. the "new join request" notices sent to a space's
	 * staff, once the member withdraws that request).
	 *
	 * @param string $type        Notification type.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param int    $actor_id    The member whose action caused them.
	 * @return int Rows removed.
	 */
	public static function delete_caused_by( string $type, string $object_type, int $object_id, int $actor_id ): int {
		$recipients = array_map(
			'intval',
			static::db()->get_col(
				static::db()->prepare(
					'SELECT DISTINCT user_id FROM ' . static::table() . ' WHERE type = %s AND object_type = %s AND object_id = %d AND actor_id = %d',
					$type,
					$object_type,
					$object_id,
					$actor_id
				)
			)
		);
		$removed    = (int) static::db()->query(
			static::db()->prepare(
				'DELETE FROM ' . static::table() . ' WHERE type = %s AND object_type = %s AND object_id = %d AND actor_id = %d',
				$type,
				$object_type,
				$object_id,
				$actor_id
			)
		);
		foreach ( $recipients as $recipient ) {
			self::bust_user_cache( $recipient );
		}
		return $removed;
	}

	/**
	 * Delete a set of notifications belonging to a specific user.
	 *
	 * Ownership is enforced in the WHERE clause so even a forged ID list
	 * cannot remove another user's rows. Returns the number of rows actually
	 * deleted so the caller can report success vs. silent miss.
	 *
	 * @param int   $user_id User whose rows are being deleted.
	 * @param int[] $ids     Notification IDs to delete.
	 * @return int Number of rows deleted.
	 */
	public static function delete_for_user( int $user_id, array $ids ): int {
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = 'DELETE FROM ' . static::table() . ' WHERE user_id = %d AND id IN (' . $placeholders . ')';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders generated above; values passed via prepare.
		$deleted = (int) static::db()->query(
			static::db()->prepare( $sql, array_merge( array( $user_id ), $ids ) )
		);
		self::bust_user_cache( $user_id );
		return $deleted;
	}

	/**
	 * Mark a set of notifications read for a specific user.
	 *
	 * Ownership enforced in the WHERE clause. Idempotent — already-read rows
	 * are no-ops.
	 *
	 * @param int   $user_id User whose rows to update.
	 * @param int[] $ids     Notification IDs to mark read.
	 * @return int Number of rows updated.
	 */
	public static function mark_read_for_user( int $user_id, array $ids ): int {
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = 'UPDATE ' . static::table() . ' SET is_read = 1 WHERE user_id = %d AND is_read = 0 AND id IN (' . $placeholders . ')';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders generated above; values passed via prepare.
		$updated = (int) static::db()->query(
			static::db()->prepare( $sql, array_merge( array( $user_id ), $ids ) )
		);
		self::bust_user_cache( $user_id );
		return $updated;
	}

	/**
	 * Mark one member's notifications about one object as read, here and in
	 * the host community's bell.
	 *
	 * Opening a conversation (or anything else a notification points at) is
	 * the read: nothing else ever cleared these rows, so a DM stayed unread in
	 * Jetonomy's bell and the host's.
	 *
	 * @param int    $user_id     The member who read it.
	 * @param string $object_type Notification object_type ('message', 'post', ...).
	 * @param int    $object_id   Object id.
	 * @return int Rows marked read in Jetonomy's own table.
	 */
	public static function mark_read_for_object( int $user_id, string $object_type, int $object_id ): int {
		if ( $user_id <= 0 || $object_id <= 0 || '' === $object_type ) {
			return 0;
		}

		$updated = (int) static::db()->update(
			static::table(),
			array( 'is_read' => 1 ),
			array(
				'user_id'     => $user_id,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'is_read'     => 0,
			)
		);
		if ( $updated > 0 ) {
			self::bust_user_cache( $user_id );
		}

		/**
		 * One member has read everything about an object.
		 *
		 * Part of the community notification contract: a host (BuddyNext)
		 * marks that member's own bell rows for the object read. Unlike
		 * jetonomy_community_notification_removed, which deletes the rows of
		 * every recipient, this touches one member only, so reading a group
		 * conversation leaves the other members' notifications alone. Fires
		 * even when Jetonomy had no unread row: the host's may still be unread.
		 *
		 * @since 2.0.1
		 *
		 * @param string $object_type Object type, as in the notification payload.
		 * @param int    $object_id   Object id.
		 * @param int    $user_id     The member who read it.
		 */
		do_action( 'jetonomy_community_notification_read', $object_type, $object_id, $user_id );

		return $updated;
	}

	/**
	 * Return all filter-tab counts for a user in a single query.
	 *
	 * Used by the notifications page header to render badges next to each
	 * tab without firing one count query per filter. The SUM(CASE …) pattern
	 * lets the database walk the user's row set just once.
	 *
	 * Keys match the filter slugs accepted by list_for_user_with_targets() /
	 * count_for_user(): `all`, `unread`, `mentions`, `replies`, `votes`,
	 * `badges`.
	 *
	 * @param int $user_id User whose counts to fetch.
	 * @return array<string,int>
	 */
	public static function counts_by_filter( int $user_id ): array {
		// Cached 60s alongside notif:unread — this single-pass
		// SUM(CASE) walks the user's ENTIRE notification history per render.
		// Same bust point (bust_user_cache), same TTL-bounded exceptions.
		$cached = \Jetonomy\Cache::get( "notif:counts:{$user_id}" );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// The filter-tab badges — same visibility rules as the list/unread
		// counts so a badge never advertises a row the list will not show.
		[ $visible_sql, $visible_params ] = self::visibility_sql( $user_id );
		$table                            = static::table();

		$row = static::db()->get_row(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT
					COUNT(*)                                                              AS c_all,
					SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END)                          AS c_unread,
					SUM(CASE WHEN type = %s THEN 1 ELSE 0 END)                            AS c_mentions,
					SUM(CASE WHEN type IN (%s, %s) THEN 1 ELSE 0 END)                     AS c_replies,
					SUM(CASE WHEN type = %s THEN 1 ELSE 0 END)                            AS c_votes,
					SUM(CASE WHEN type = %s THEN 1 ELSE 0 END)                            AS c_badges
				FROM {$table} n
				WHERE n.user_id = %d{$visible_sql}",
				array_merge(
					array( 'mention', 'reply_to_post', 'reply_to_reply', 'vote_on_post', 'badge_earned', $user_id ),
					$visible_params
				)
			)
		);

		$counts = $row ? array(
			'all'      => (int) $row->c_all,
			'unread'   => (int) $row->c_unread,
			'mentions' => (int) $row->c_mentions,
			'replies'  => (int) $row->c_replies,
			'votes'    => (int) $row->c_votes,
			'badges'   => (int) $row->c_badges,
		) : array(
			'all'      => 0,
			'unread'   => 0,
			'mentions' => 0,
			'replies'  => 0,
			'votes'    => 0,
			'badges'   => 0,
		);

		\Jetonomy\Cache::set( "notif:counts:{$user_id}", $counts, 60 );
		return $counts;
	}

	/**
	 * Notification types that stay visible even when their target is no
	 * longer published. Their whole message IS the status change ("your post
	 * was removed by a moderator", "your report was reviewed", "new flag to
	 * review"), so hiding them once the target left `publish` would swallow
	 * the only word the recipient gets.
	 */
	public const TARGET_STATUS_EXEMPT_TYPES = array( 'moderation', 'flag_resolved' );

	/**
	 * The one WHERE fragment every notification read path applies, so the
	 * bell, the filter-tab badges, the paginated list, and the app/REST/CLI
	 * surfaces can never disagree on what a recipient is shown.
	 *
	 * A row is hidden when:
	 * - its actor is someone the viewer blocked, unless the actor is anonymous
	 *   (BlockedUser::exclusion_sql);
	 * - its actor is under an active site-wide ban (global_ban, unexpired) -
	 *   served by jt_restrictions.user_type_space (user_id, type, ...);
	 * - it points at a post or reply that is no longer publish (trash, spam,
	 *   pending, draft), or a reply whose parent post is not - so a tap never
	 *   lands on a 403 dead end. Primary-key lookups only. Written as "no
	 *   non-publish target" rather than "a publish target exists" on purpose:
	 *   hard deletes already remove their notifications (Post/Reply::delete(),
	 *   space purge), and a row whose target id resolves to nothing is left
	 *   to the renderer rather than silently dropped.
	 *
	 * Rows are not deleted: unbanning the actor or restoring the content brings
	 * them back. The cached unread/tab counters are TTL-bounded (60s) against
	 * a ban or a trash, the same as the other no-per-user-loop writes noted in
	 * unread_count().
	 *
	 * Requires the notifications table to be aliased `n`. targets_visible() is
	 * its PHP twin for a host that keeps its own copy of the rows - change both
	 * together (NotificationVisibilityParityTest enforces it).
	 *
	 * @param int $user_id Recipient (viewer).
	 * @return array{0:string,1:array<int,mixed>} { fragment with leading " AND", placeholder values }
	 */
	private static function visibility_sql( int $user_id ): array {
		$restrictions = \Jetonomy\table( 'restrictions' );
		$posts        = \Jetonomy\table( 'posts' );
		$replies      = \Jetonomy\table( 'replies' );
		$exempt       = "'" . implode( "','", self::TARGET_STATUS_EXEMPT_TYPES ) . "'";
		$spaces       = \Jetonomy\table( 'spaces' );

		// The target's space must still be readable by the viewer: a member
		// removed from a private space kept seeing its topic titles here and in
		// the host bell, and the link landed on a 403.
		// A member's own rows: readable_with_rules_sql(), as follows and
		// bookmarks use, so a member a rule admits (no roster row) still sees
		// notifications from that space. Fails closed.
		[ $read_p, $read_p_params ] = Space::readable_with_rules_sql( $user_id, 'nvs' );
		[ $read_r, $read_r_params ] = Space::readable_with_rules_sql( $user_id, 'nvrs' );

		$sql = " AND NOT EXISTS ( SELECT 1 FROM {$restrictions} nvr WHERE nvr.user_id = n.actor_id AND nvr.type = 'global_ban' AND ( nvr.expires_at IS NULL OR nvr.expires_at > %s ) )"
			. " AND ( n.type IN ({$exempt})"
			. " OR ( n.object_type = 'post' AND NOT EXISTS ( SELECT 1 FROM {$posts} nvp WHERE nvp.id = n.object_id AND ( nvp.status <> 'publish' OR NOT EXISTS ( SELECT 1 FROM {$spaces} nvs WHERE nvs.id = nvp.space_id AND {$read_p} ) ) ) )"
			. " OR ( n.object_type = 'reply' AND NOT EXISTS ( SELECT 1 FROM {$replies} nvy INNER JOIN {$posts} nvyp ON nvyp.id = nvy.post_id WHERE nvy.id = n.object_id AND ( nvy.status <> 'publish' OR nvyp.status <> 'publish' OR NOT EXISTS ( SELECT 1 FROM {$spaces} nvrs WHERE nvrs.id = nvyp.space_id AND {$read_r} ) ) ) )"
			. " OR n.object_type NOT IN ('post','reply') )";

		$params = array_merge( array( now() ), $read_p_params, $read_r_params );

		// Carry the block fragment's own params: past INLINE_CAP it switches to
		// a `blocker_id = %d` subquery, whose params a per-method copy would drop.
		[ $block_sql, $block_params ] = BlockedUser::exclusion_sql( $user_id, 'n', 'actor_id' );
		if ( '' !== $block_sql ) {
			$sql   .= ' AND ' . $block_sql;
			$params = array_merge( $params, $block_params );
		}

		return array( $sql, $params );
	}

	/**
	 * The PHP twin of visibility_sql(): which of these notification targets a
	 * viewer may see, by the same rule, for a host plugin that holds its own
	 * copy of the rows (the BuddyNext bell). SQL cannot be called from PHP, so
	 * the rule is written twice; NotificationVisibilityParityTest runs both over
	 * one fixture set and fails if they ever disagree.
	 *
	 * @param int                                                                                                                     $viewer_id Recipient viewing their list.
	 * @param array<int|string,array{type?:string,object_type?:string,object_id?:int,actor_id?:int,actor_anonymous?:bool,item?:bool}> $targets   Rows on this page, any keys. `item` marks ONE event inside a grouped host row rather than a whole notification.
	 * @return array<int|string,bool> Same keys, true = visible.
	 */
	public static function targets_visible( int $viewer_id, array $targets ): array {
		$visible = array_fill_keys( array_keys( $targets ), true );
		if ( empty( $targets ) ) {
			return $visible;
		}

		global $wpdb;

		// Actors under an active site-wide ban: one query for the page.
		$actor_ids = array_values( array_unique( array_filter( array_map( static fn( $t ) => (int) ( $t['actor_id'] ?? 0 ), $targets ) ) ) );
		$banned    = array();
		if ( ! empty( $actor_ids ) ) {
			$in = implode( ',', array_fill( 0, count( $actor_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted prefixed table, %d placeholders.
			$banned = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM ' . \Jetonomy\table( 'restrictions' ) . " WHERE type = 'global_ban' AND ( expires_at IS NULL OR expires_at > %s ) AND user_id IN ({$in})", array_merge( array( now() ), $actor_ids ) ) ) );
		}
		$blocked = BlockedUser::blocked_ids( $viewer_id );

		$post_keys  = array();
		$reply_keys = array();
		foreach ( $targets as $key => $t ) {
			$actor = (int) ( $t['actor_id'] ?? 0 );
			if ( $actor > 0 && ( in_array( $actor, $banned, true ) || ( empty( $t['actor_anonymous'] ) && in_array( $actor, $blocked, true ) ) ) ) {
				$visible[ $key ] = false;
				continue;
			}
			$id = (int) ( $t['object_id'] ?? 0 );
			if ( $id <= 0 || in_array( (string) ( $t['type'] ?? '' ), self::TARGET_STATUS_EXEMPT_TYPES, true ) ) {
				continue;
			}
			switch ( (string) ( $t['object_type'] ?? '' ) ) {
				case 'post':
					$post_keys[ $key ] = $id;
					break;
				case 'reply':
					$reply_keys[ $key ] = $id;
					break;
			}
		}

		// Dead targets: one query per table for the page. A target that resolves
		// to nothing stays visible, exactly as visibility_sql() leaves it.
		$dead_posts = array();
		if ( ! empty( $post_keys ) ) {
			$ids = array_values( array_unique( $post_keys ) );
			$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted prefixed table, %d placeholders.
			[ $read, $read_params ] = Space::readable_with_rules_sql( $viewer_id, 's' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted prefixed tables, %d placeholders, $read from readable_with_rules_sql().
			$dead_posts = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT p.id FROM ' . \Jetonomy\table( 'posts' ) . " p WHERE p.id IN ({$in}) AND ( p.status <> 'publish' OR NOT EXISTS ( SELECT 1 FROM " . \Jetonomy\table( 'spaces' ) . " s WHERE s.id = p.space_id AND {$read} ) )", ...array_merge( $ids, $read_params ) ) ) );
		}
		$dead_replies = array();
		$live_replies = array();
		if ( ! empty( $reply_keys ) ) {
			$ids = array_values( array_unique( $reply_keys ) );
			$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted prefixed table, %d placeholders.
			[ $read, $read_params ] = Space::readable_with_rules_sql( $viewer_id, 's' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted prefixed tables, %d placeholders, $read from readable_with_rules_sql().
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.id, ( r.status <> \'publish\' OR p.status <> \'publish\' OR NOT EXISTS ( SELECT 1 FROM ' . \Jetonomy\table( 'spaces' ) . " s WHERE s.id = p.space_id AND {$read} ) ) AS dead FROM " . \Jetonomy\table( 'replies' ) . ' r INNER JOIN ' . \Jetonomy\table( 'posts' ) . " p ON p.id = r.post_id WHERE r.id IN ({$in})", ...array_merge( $read_params, $ids ) ) );
			foreach ( $rows as $row ) {
				$live_replies[] = (int) $row->id;
				if ( (int) $row->dead ) {
					$dead_replies[] = (int) $row->id;
				}
			}
		}

		foreach ( $post_keys as $key => $id ) {
			if ( in_array( $id, $dead_posts, true ) ) {
				$visible[ $key ] = false;
			}
		}
		foreach ( $reply_keys as $key => $id ) {
			// A missing target stays visible for a whole notification (the removal
			// signal deletes the row), but an ITEM of a grouped host row has no row
			// of its own to delete: a purged reply must drop out of the count.
			$gone = ! empty( $targets[ $key ]['item'] ) && ! in_array( $id, $live_replies, true );
			if ( $gone || in_array( $id, $dead_replies, true ) ) {
				$visible[ $key ] = false;
			}
		}

		return $visible;
	}

	/**
	 * Resolve a filter slug into a WHERE-fragment + placeholder values.
	 *
	 * Used by count_for_user() and list_for_user_with_targets() so the two
	 * stay in lockstep when new filter buckets are added.
	 *
	 * Filter slugs:
	 * - `all`      — no filter.
	 * - `unread`   — is_read = 0.
	 * - `mentions` — type = 'mention'.
	 * - `replies`  — type IN ('reply_to_post', 'reply_to_reply').
	 * - `votes`    — type = 'vote_on_post'.
	 * - `badges`   — type = 'badge_earned'.
	 *
	 * Unknown slugs collapse to `all` so a malformed query string never
	 * 500s the request — it just shows everything.
	 *
	 * @param string $filter Filter slug.
	 * @param string $since  UTC MySQL datetime: only rows created at or after it ('' = no bound). The app's delta fetch.
	 * @return array{0:string,1:array<int,mixed>} { WHERE fragment with leading space, placeholder values }
	 */
	private static function filter_where( string $filter, string $since = '' ): array {
		[ $where, $params ] = self::filter_type_where( $filter );
		if ( '' !== $since ) {
			$where   .= ' AND n.created_at >= %s'; // Inclusive: created_at is whole seconds, and the client upserts by id.
			$params[] = $since;
		}
		return array( $where, $params );
	}

	/**
	 * The filter tab's WHERE fragment.
	 *
	 * @param string $filter Filter slug.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private static function filter_type_where( string $filter ): array {
		switch ( $filter ) {
			case 'unread':
				return array( ' AND n.is_read = 0', array() );

			case 'mentions':
				return array( ' AND n.type = %s', array( 'mention' ) );

			case 'replies':
				return array( ' AND n.type IN (%s, %s)', array( 'reply_to_post', 'reply_to_reply' ) );

			case 'votes':
				return array( ' AND n.type = %s', array( 'vote_on_post' ) );

			case 'badges':
				return array( ' AND n.type = %s', array( 'badge_earned' ) );

			default:
				return array( '', array() );
		}
	}

	/**
	 * A member's newest notification of a type about one object since a moment,
	 * so repeated events can update it instead of stacking new rows.
	 *
	 * @param int    $user_id     Recipient.
	 * @param string $type        Notification type.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @param string $since       UTC MySQL datetime (exclusive).
	 * @return object|null Row with id, message.
	 */
	public static function find_recent_for_object( int $user_id, string $type, string $object_type, int $object_id, string $since ): ?object {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT id, message FROM ' . static::table() . ' WHERE user_id = %d AND type = %s AND object_type = %s AND object_id = %d AND created_at > %s ORDER BY created_at DESC LIMIT 1',
				$user_id,
				$type,
				$object_type,
				$object_id,
				$since
			)
		);
		return $row ?: null;
	}

	/**
	 * Notifications that carry the same push as an anchor row (same type, target and text: one fan-out), in the id range
	 * [$anchor_id, $max_id], after the cursor $after, oldest first. Recipients who blocked the actor are left out, the
	 * same rule emit_notification_created() applies, each row against its own actor. Pro's web-push walks these in a
	 * cursor job instead of carrying member ids in its job arguments. The match is the text and target only, as Pro
	 * groups a push (identical text from two actors is one push), and the last row stands in as the anchor when the
	 * first was deleted before the job ran, so one member clearing a notification never drops everyone's push.
	 * Only each member's first row of the push is returned, so a member with two identical rows is sent one push even
	 * when a run splits between them.
	 *
	 * @param int $anchor_id First notification of the push.
	 * @param int $max_id    Last notification id the push may include.
	 * @param int $after     Cursor: last notification id already handled (0 = start).
	 * @param int $limit     Rows to return.
	 * @return object[] Rows with id, user_id, actor_id, actor_anonymous, type, object_type, object_id, message (in the recipient's language).
	 */
	public static function same_push_after( int $anchor_id, int $max_id, int $after, int $limit ): array {
		$t = static::table();
		$b = \Jetonomy\table( 'blocked_users' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$sql = "SELECT n.id, n.user_id, n.actor_id, n.actor_anonymous, n.type, n.object_type, n.object_id, n.message FROM {$t} a INNER JOIN {$t} n ON n.type = a.type AND n.object_type = a.object_type AND n.object_id = a.object_id AND n.message = a.message LEFT JOIN {$b} bl ON n.actor_id > 0 AND n.actor_anonymous = 0 AND bl.blocker_id = n.user_id AND bl.blocked_id = n.actor_id WHERE a.id = ( SELECT MIN(x.id) FROM {$t} x WHERE x.id IN ( %d, %d ) ) AND n.id BETWEEN %d AND %d AND n.id > %d AND bl.blocker_id IS NULL AND NOT EXISTS ( SELECT 1 FROM {$t} d WHERE d.user_id = n.user_id AND d.id >= %d AND d.id < n.id AND d.type = n.type AND d.object_type = n.object_type AND d.object_id = n.object_id AND d.message = n.message ) ORDER BY n.id ASC LIMIT %d";
		// Rows are grouped by the STORED message above (one push per distinct sentence); each is then rebuilt in its own recipient's language.
		return \Jetonomy\Notifications\Message_Composer::apply( (array) static::db()->get_results( static::db()->prepare( $sql, $anchor_id, $max_id, $anchor_id, $max_id, $after, $anchor_id, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Mark up to $limit unread notifications older than a moment as read.
	 *
	 * @param string $cutoff UTC MySQL datetime.
	 * @param int    $limit  Max rows per call.
	 * @return int Rows changed.
	 */
	public static function mark_read_before( string $cutoff, int $limit ): int {
		return (int) static::db()->query(
			static::db()->prepare( 'UPDATE ' . static::table() . ' SET is_read = 1 WHERE is_read = 0 AND created_at < %s LIMIT %d', $cutoff, $limit )
		);
	}
}
