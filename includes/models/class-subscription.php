<?php
/**
 * Subscription model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;
use function Jetonomy\table;

class Subscription extends Model {

	protected static function table_name(): string {
		return 'subscriptions';
	}

	/**
	 * Subscribe a user to an object. Silently ignores duplicate entries.
	 *
	 * @param int    $user_id
	 * @param string $object_type
	 * @param int    $object_id
	 * @param string $via         Stored in notify_via for back-compat only ('web'|'email'|'both').
	 *                            Delivery never reads it - the member's notification
	 *                            preferences decide (see attach_delivery()).
	 * @return int Inserted row ID (0 if the row already existed due to INSERT IGNORE).
	 */
	public static function subscribe( int $user_id, string $object_type, int $object_id, string $via = 'both' ): int {
		$tbl = static::table();
		static::db()->query(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"INSERT IGNORE INTO {$tbl} (user_id, object_type, object_id, notify_via, created_at) VALUES (%d, %s, %d, %s, %s)",
				$user_id,
				$object_type,
				$object_id,
				$via,
				now()
			)
		);

		$inserted = (int) static::db()->insert_id;

		// A row left as 'none' by unfollowing your own topic comes back as a follow.
		if ( 0 === $inserted ) {
			static::db()->query(
				static::db()->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"UPDATE {$tbl} SET notify_via = %s, created_at = %s WHERE user_id = %d AND object_type = %s AND object_id = %d AND notify_via = 'none'",
					$via,
					now(),
					$user_id,
					$object_type,
					$object_id
				)
			);
		}

		// A toggle mid-request must be visible to the next is_subscribed()
		// in the same process.
		self::reset_memo();

		return $inserted;
	}

	/**
	 * Subscribe a user to many objects of one type with one INSERT IGNORE. Rows that exist are left as they are.
	 * Used by the follow-all-spaces job, one bounded slice at a time.
	 *
	 * @param int    $user_id     Follower.
	 * @param string $object_type 'space' or 'post'.
	 * @param int[]  $object_ids  Target ids (keep each call to a few hundred).
	 * @param string $via         Stored in notify_via for back-compat only (see subscribe()).
	 * @return int Rows inserted.
	 */
	public static function subscribe_many( int $user_id, string $object_type, array $object_ids, string $via = 'both' ): int {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( ! $object_ids ) {
			return 0;
		}
		$tbl    = static::table();
		$now    = now();
		$rows   = array();
		$values = array();
		foreach ( $object_ids as $object_id ) {
			$rows[]   = '(%d, %s, %d, %s, %s)';
			$values[] = $user_id;
			$values[] = $object_type;
			$values[] = $object_id;
			$values[] = $via;
			$values[] = $now;
		}
		static::db()->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder group per row, values spread below.
			static::db()->prepare( "INSERT IGNORE INTO {$tbl} (user_id, object_type, object_id, notify_via, created_at) VALUES " . implode( ', ', $rows ), ...$values )
		);
		$inserted = (int) static::db()->rows_affected;
		self::reset_memo();
		return $inserted;
	}

	/**
	 * List a user's subscriptions, newest first, paginated.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return array<int,object>
	 */
	public static function list_for_user( int $user_id, int $limit = 50, int $offset = 0 ): array {
		[ $read_sql, $read_vals ] = self::target_readable_sql( $user_id );
		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $read_sql's %d values are spread via $read_vals.
				'SELECT sub.* FROM ' . self::table() . " sub WHERE sub.user_id = %d AND sub.notify_via <> 'none'{$read_sql} ORDER BY sub.created_at DESC, sub.id DESC LIMIT %d OFFSET %d",
				...array_merge( array( $user_id ), $read_vals, array( $limit, $offset ) )
			)
		) ?: array();
	}

	/**
	 * WHERE fragment keeping only follows the member may still read: the space
	 * row exists and its content is open to them, or the topic row exists and
	 * Post::readable_sql() passes. A trashed or spam topic in a readable space
	 * is KEPT, so attach_targets() marks it gone and the member can unfollow it;
	 * a target they lost access to is dropped, so its title never leaks.
	 * Rows whose target was hard-deleted are never listed or counted, so the
	 * list and its pages agree.
	 *
	 * @param int $user_id Follower.
	 * @return array{0:string,1:array} SQL starting with ' AND', and its params.
	 */
	private static function target_readable_sql( int $user_id ): array {
		[ $space_sql, $space_vals ] = Space::readable_with_rules_sql( $user_id, 's' );
		[ $post_sql, $post_vals ]   = Post::readable_sql( $user_id, 'p', 's' );
		[ $cat_sql, $cat_vals ]     = Category::viewer_visibility_sql( $user_id, 'c' );
		$spaces                     = table( 'spaces' );
		$posts                      = table( 'posts' );
		$cats                       = table( 'categories' );
		// A category follow is listed only while the member can still see the category (concealed ones are dropped).
		return array(
			" AND ( ( sub.object_type = 'space' AND EXISTS ( SELECT 1 FROM {$spaces} s WHERE s.id = sub.object_id AND {$space_sql} ) )"
				. " OR ( sub.object_type = 'post' AND EXISTS ( SELECT 1 FROM {$posts} p JOIN {$spaces} s ON s.id = p.space_id WHERE p.id = sub.object_id AND {$post_sql} ) )"
				. " OR ( sub.object_type = 'category' AND EXISTS ( SELECT 1 FROM {$cats} c WHERE c.id = sub.object_id AND {$cat_sql} ) ) )",
			array_merge( $space_vals, $post_vals, $cat_vals ),
		);
	}

	/**
	 * Total subscriptions for a user (for pagination).
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function count_for_user( int $user_id ): int {
		[ $read_sql, $read_vals ] = self::target_readable_sql( $user_id );
		return (int) static::db()->get_var(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- see list_for_user().
				'SELECT COUNT(*) FROM ' . self::table() . " sub WHERE sub.user_id = %d AND sub.notify_via <> 'none'{$read_sql}",
				...array_merge( array( $user_id ), $read_vals )
			)
		);
	}

	/**
	 * Resolve target title/slug/exists onto subscription item arrays.
	 *
	 * Single source shared by the REST controller and the My Subscriptions
	 * template (moved here from the controller so the two surfaces can never
	 * drift). Two IN() batch queries - no per-row N+1.
	 *
	 * Post branch excludes the statuses that mean "gone". DELETE /posts/{id}
	 * is a SOFT delete (the REST controller sets status=trash; Post::delete()
	 * itself is a HARD delete), so `exists` alone only ever caught
	 * hard-deleted rows. Excluding rather than allow-listing `publish` on
	 * purpose: a pending/draft post is not gone - its author is subscribed to
	 * their own post while it waits on moderation.
	 *
	 * Space branch: the column is `title`, not `name` - jt_spaces has never
	 * had a `name` (the wrong column makes every space subscription
	 * render as "Space no longer available").
	 *
	 * @param array<int,array<string,mixed>> $items Items with object_type + object_id.
	 * @return array<int,array<string,mixed>> Items with title, slug, exists added.
	 */
	public static function attach_targets( array $items ): array {
		$post_ids  = array();
		$space_ids = array();
		$cat_ids   = array();
		foreach ( $items as $item ) {
			if ( 'post' === ( $item['object_type'] ?? '' ) ) {
				$post_ids[] = (int) $item['object_id'];
			} elseif ( 'space' === ( $item['object_type'] ?? '' ) ) {
				$space_ids[] = (int) $item['object_id'];
			} elseif ( 'category' === ( $item['object_type'] ?? '' ) ) {
				$cat_ids[] = (int) $item['object_id'];
			}
		}

		global $wpdb;
		$titles = array();

		if ( $post_ids ) {
			$posts_tbl = table( 'posts' );
			$ph        = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$spaces_tbl_j = table( 'spaces' );
			$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT p.id, p.title, p.slug, s.slug AS space_slug FROM {$posts_tbl} p LEFT JOIN {$spaces_tbl_j} s ON s.id = p.space_id WHERE p.id IN ({$ph}) AND p.status NOT IN ('trash','spam')", ...$post_ids ) ) ?: array();
			foreach ( $rows as $row ) {
				$titles[ 'post:' . (int) $row->id ] = array(
					'title'      => $row->title ?? '',
					'slug'       => $row->slug ?? '',
					'space_slug' => $row->space_slug ?? '',
				);
			}
		}

		if ( $space_ids ) {
			$spaces_tbl = table( 'spaces' );
			$ph         = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, slug FROM {$spaces_tbl} WHERE id IN ({$ph})", ...$space_ids ) ) ?: array();
			foreach ( $rows as $row ) {
				$titles[ 'space:' . (int) $row->id ] = array(
					'title' => $row->title ?? '',
					'slug'  => $row->slug ?? '',
				);
			}
		}

		if ( $cat_ids ) {
			$cats_tbl = table( 'categories' );
			$ph       = implode( ',', array_fill( 0, count( $cat_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, slug FROM {$cats_tbl} WHERE id IN ({$ph})", ...$cat_ids ) ) ?: array();
			foreach ( $rows as $row ) {
				$titles[ 'category:' . (int) $row->id ] = array(
					'title' => $row->name ?? '',
					'slug'  => $row->slug ?? '',
				);
			}
		}

		foreach ( $items as &$item ) {
			$key            = ( $item['object_type'] ?? '' ) . ':' . (int) ( $item['object_id'] ?? 0 );
			$target         = $titles[ $key ] ?? null;
			$item['title']  = $target['title'] ?? '';
			$item['slug']   = $target['slug'] ?? '';
			$item['exists'] = null !== $target;
			if ( isset( $target['space_slug'] ) ) {
				$item['space_slug'] = $target['space_slug'];
			}
		}
		unset( $item );

		return $items;
	}

	/**
	 * Notification type a follow of each object type delivers
	 * (see Notifier::fanout_post_subscribers / fanout_reply_subscribers).
	 */
	const NOTIFICATION_TYPES = array(
		'space'    => 'new_post_in_sub',
		'post'     => 'reply_to_post',
		// A category follow delivers the followed-space notice for each space inside it.
		'category' => 'new_post_in_sub',
	);

	/**
	 * Set each item's `via` to the channel(s) the member will ACTUALLY be
	 * notified on for it: 'both' | 'web' | 'email' | 'none'.
	 *
	 * Single source for the My Subscriptions badge and GET /subscriptions.
	 * It does not echo jt_subscriptions.notify_via: that value is written once at follow
	 * time (always 'both') and the notifier never reads it, so a member who turned email
	 * off, or whose site defaults email off for followed spaces, would be told "Web +
	 * Email" while no mail is sent.
	 *
	 * Batched: every item belongs to one user and there are only two
	 * notification types, so the preference read happens once per type
	 * (profile + option are cached), never per row.
	 *
	 * @param array<int,array<string,mixed>> $items   Items with object_type.
	 * @param int                            $user_id Subscriber.
	 * @return array<int,array<string,mixed>>
	 */
	public static function attach_delivery( array $items, int $user_id ): array {
		$by_type = array();
		foreach ( $items as &$item ) {
			$type = self::NOTIFICATION_TYPES[ $item['object_type'] ?? '' ] ?? '';
			if ( '' === $type ) {
				continue;
			}
			if ( ! isset( $by_type[ $type ] ) ) {
				// A followed topic's replies reach a follower as the reply_in_followed email.
				$by_type[ $type ] = \Jetonomy\Notifications\Notifier::delivery_channel( $user_id, $type, null, null, 'reply_to_post' === $type ? 'reply_in_followed' : '' );
			}
			$item['via'] = $by_type[ $type ];
		}
		unset( $item );

		return $items;
	}

	/**
	 * Unsubscribe a user from an object.
	 *
	 * @param int    $user_id
	 * @param string $object_type
	 * @param int    $object_id
	 * @return bool True if a row was deleted.
	 */
	public static function unsubscribe( int $user_id, string $object_type, int $object_id ): bool {
		// A topic's author is followed automatically and is also told of replies as its author, so
		// their Unfollow is kept as a 'none' row; deleting it would look like a topic that never had
		// a follow (imported topics) and they would keep being notified. Everyone else's row is deleted.
		if ( 'post' === $object_type ) {
			$post = Post::find( $object_id );
			if ( $post && (int) $post->author_id === $user_id ) {
				$result = false !== static::db()->update(
					static::table(),
					array( 'notify_via' => 'none' ),
					array(
						'user_id'     => $user_id,
						'object_type' => $object_type,
						'object_id'   => $object_id,
					)
				);
				self::reset_memo();
				return $result;
			}
		}

		$result = false !== static::db()->delete(
			static::table(),
			array(
				'user_id'     => $user_id,
				'object_type' => $object_type,
				'object_id'   => $object_id,
			)
		);
		self::reset_memo();
		return $result;
	}

	/**
	 * Whether a member explicitly unfollowed a topic they wrote (see unsubscribe()).
	 * False for a topic with no row at all, such as an imported one.
	 *
	 * @param int $user_id Member.
	 * @param int $post_id Topic.
	 */
	public static function has_unfollowed_own_topic( int $user_id, int $post_id ): bool {
		return null !== static::db()->get_var(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT id FROM ' . static::table() . " WHERE user_id = %d AND object_type = 'post' AND object_id = %d AND notify_via = 'none' LIMIT 1",
				$user_id,
				$post_id
			)
		);
	}

	/**
	 * Per-request memo for is_subscribed(), filled per-row on miss and in
	 * bulk by warm_viewer_subscriptions(). Cleared on subscribe/unsubscribe
	 * and via Cache::flush() so a toggle mid-request reads fresh.
	 *
	 * @var array<string, bool>
	 */
	private static array $memo = array();

	/**
	 * Whether the memo reset is registered with Cache::flush().
	 *
	 * @var bool
	 */
	private static bool $memo_registered = false;

	/**
	 * Empty the subscription memo. Called from subscribe()/unsubscribe().
	 */
	public static function reset_memo(): void {
		self::$memo = array();
	}

	/**
	 * Bulk-fill the is_subscribed() memo for one viewer over a set of
	 * objects. One IN-query, negatives included, so a list
	 * serializer's per-row is_subscribed() calls cost zero further queries.
	 *
	 * @param int    $user_id     Viewer.
	 * @param string $object_type 'space' or 'post'.
	 * @param int[]  $object_ids  Object ids about to be serialized.
	 */
	public static function warm_viewer_subscriptions( int $user_id, string $object_type, array $object_ids ): void {
		self::register_memo_reset();

		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( $user_id <= 0 || empty( $object_ids ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );
		$sql          = 'SELECT object_id FROM ' . static::table() . " WHERE user_id = %d AND notify_via <> 'none' AND object_type = %s AND object_id IN ({$placeholders})";
		$args         = array_merge( array( $user_id, $object_type ), $object_ids );
		// A space also counts as followed through its category: UNION the derived ids so the page stays ONE query.
		if ( 'space' === $object_type ) {
			$sql .= ' UNION ' . self::via_category_sql() . " AND s.id IN ({$placeholders})";
			$args = array_merge( $args, array( $user_id ), $object_ids );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is literals, the trusted table names and %d/%s placeholders.
		$subscribed = static::db()->get_col( static::db()->prepare( $sql, ...$args ) ) ?: array();

		$hit = array_fill_keys( array_map( 'intval', $subscribed ), true );
		foreach ( $object_ids as $oid ) {
			self::$memo[ "{$user_id}|{$object_type}|{$oid}" ] = isset( $hit[ $oid ] );
		}
	}

	/**
	 * Register the memo reset with the shared registry once.
	 */
	private static function register_memo_reset(): void {
		if ( ! self::$memo_registered ) {
			self::$memo_registered = true;
			\Jetonomy\Cache::register_memo_reset(
				static function (): void {
					self::$memo = array();
				}
			);
		}
	}

	/**
	 * Check whether a user is subscribed to an object.
	 *
	 * Memoized per request — see $memo.
	 *
	 * @param int    $user_id
	 * @param string $object_type
	 * @param int    $object_id
	 * @return bool
	 */
	public static function is_subscribed( int $user_id, string $object_type, int $object_id ): bool {
		self::register_memo_reset();

		$key = "{$user_id}|{$object_type}|{$object_id}";
		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}

		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT id FROM ' . static::table() . " WHERE user_id = %d AND notify_via <> 'none' AND object_type = %s AND object_id = %d LIMIT 1",
				$user_id,
				$object_type,
				$object_id
			)
		);

		if ( null === $row && 'space' === $object_type ) {
			$row = static::db()->get_var( static::db()->prepare( self::via_category_sql() . ' AND s.id = %d LIMIT 1', $user_id, $object_id ) );
		}

		self::$memo[ $key ] = null !== $row;
		return self::$memo[ $key ];
	}

	/**
	 * Count subscribers of an object without materialising the list.
	 *
	 * Lets the notifier decide whether to fan out inline (small sets) or defer
	 * to the background queue (large sets). Uses the object_lookup index.
	 *
	 * @param string $object_type
	 * @param int    $object_id
	 * @return int
	 */
	public static function count_subscribers( string $object_type, int $object_id ): int {
		[ $where, $args ] = self::subscriber_where( $object_type, $object_id );
		return (int) static::db()->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is built from literals and %d/%s placeholders.
			static::db()->prepare( 'SELECT COUNT(DISTINCT user_id) FROM ' . static::table() . " WHERE notify_via <> 'none' AND {$where}", ...$args )
		);
	}

	/**
	 * User ids subscribed to an object, in user_id order.
	 *
	 * With $limit > 0 it returns one batch after $after_user_id, so a fan-out
	 * to thousands of subscribers can walk them in bounded steps (index
	 * object_user covers the WHERE and the ORDER BY).
	 *
	 * For a space this is the single follower source: members subscribed to the
	 * space plus members subscribed to its category (or its parent category),
	 * each once. A category follow is one row, so a 2000-space category costs
	 * the same here as an empty one.
	 *
	 * @param string $object_type   'space', 'post' or 'category'.
	 * @param int    $object_id     Object id.
	 * @param int    $after_user_id Return only ids above this one.
	 * @param int    $limit         Batch size; 0 returns every subscriber.
	 * @return int[]
	 */
	public static function get_subscribers( string $object_type, int $object_id, int $after_user_id = 0, int $limit = 0 ): array {
		[ $where, $args ] = self::subscriber_where( $object_type, $object_id );
		$sql              = 'SELECT DISTINCT user_id FROM ' . static::table() . " WHERE notify_via <> 'none' AND user_id > %d AND {$where} ORDER BY user_id ASC";
		$args             = array_merge( array( $after_user_id ), $args );
		if ( $limit > 0 ) {
			$sql   .= ' LIMIT %d';
			$args[] = $limit;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is built from literals and the trusted table name.
		return array_map( 'intval', static::db()->get_col( static::db()->prepare( $sql, ...$args ) ) ?: array() );
	}

	/**
	 * Space ids a member follows, directly or through a followed category.
	 * For digests and exports; unbounded by design (one member's follows), so
	 * do not use it per page view.
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	public static function followed_space_ids( int $user_id ): array {
		$direct = static::db()->get_col(
			static::db()->prepare( 'SELECT object_id FROM ' . static::table() . " WHERE user_id = %d AND notify_via <> 'none' AND object_type = 'space'", $user_id )
		) ?: array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal SQL from via_category_sql().
		$via = static::db()->get_col( static::db()->prepare( self::via_category_sql(), $user_id ) ) ?: array();
		return array_values( array_unique( array_map( 'intval', array_merge( $direct, $via ) ) ) );
	}

	/**
	 * WHERE fragment (and params) for the members following one object.
	 * A space is followed directly or through its category / parent category.
	 *
	 * @param string $object_type 'space', 'post' or 'category'.
	 * @param int    $object_id   Object id.
	 * @return array{0:string,1:array}
	 */
	private static function subscriber_where( string $object_type, int $object_id ): array {
		$cats = 'space' === $object_type ? self::category_chain( $object_id ) : array();
		if ( ! $cats ) {
			return array( 'object_type = %s AND object_id = %d', array( $object_type, $object_id ) );
		}
		$ph = implode( ',', array_fill( 0, count( $cats ), '%d' ) );
		return array(
			"( ( object_type = 'space' AND object_id = %d ) OR ( object_type = 'category' AND object_id IN ({$ph}) ) )",
			array_merge( array( $object_id ), $cats ),
		);
	}

	/**
	 * The category a space sits in plus that category's parent (categories nest two levels).
	 *
	 * @param int $space_id Space.
	 * @return int[] Empty for an uncategorised space.
	 */
	private static function category_chain( int $space_id ): array {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT s.category_id, c.parent_id FROM ' . table( 'spaces' ) . ' s LEFT JOIN ' . table( 'categories' ) . ' c ON c.id = s.category_id WHERE s.id = %d',
				$space_id
			)
		);
		return $row ? array_values( array_filter( array( (int) $row->category_id, (int) $row->parent_id ) ) ) : array();
	}

	/**
	 * SELECT of the space ids a member (first %d) follows through a category follow,
	 * ending in a WHERE so callers can append " AND s.id ...". No per-space rows exist.
	 */
	private static function via_category_sql(): string {
		return 'SELECT s.id FROM ' . table( 'spaces' ) . ' s LEFT JOIN ' . table( 'categories' ) . ' c ON c.id = s.category_id'
			. ' INNER JOIN ' . static::table() . " sub ON sub.object_type = 'category' AND sub.notify_via <> 'none' AND ( sub.object_id = s.category_id OR sub.object_id = c.parent_id )"
			. ' WHERE sub.user_id = %d';
	}

	/**
	 * Published topics a member follows, most recently followed first.
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Max rows (1 to 20).
	 * @return object[] Rows with id, title, slug, space_id.
	 */
	public static function list_followed_posts( int $user_id, int $limit = 5 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$posts = \Jetonomy\table( 'posts' );
		$rows  = static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT p.id, p.title, p.slug, p.space_id FROM ' . static::table() . " s
				 INNER JOIN {$posts} p ON s.object_id = p.id
				 WHERE s.user_id = %d AND s.notify_via <> 'none' AND s.object_type = 'post' AND p.status = 'publish'
				 ORDER BY s.created_at DESC
				 LIMIT %d",
				$user_id,
				max( 1, min( 20, $limit ) )
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A member's subscription row for one object.
	 *
	 * @param int    $user_id     Member.
	 * @param string $object_type 'space' or 'post'.
	 * @param int    $object_id   Object id.
	 * @return object|null
	 */
	public static function find_for( int $user_id, string $object_type, int $object_id ): ?object {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . " WHERE user_id = %d AND notify_via <> 'none' AND object_type = %s AND object_id = %d",
				$user_id,
				$object_type,
				$object_id
			)
		);
		return $row ?: null;
	}
}
