<?php
/**
 * Attachment link model — maps WP media items to posts/replies with ordering,
 * plus a batch primer so rendering N reply cards issues zero per-row queries.
 *
 * The LINK lives in free: "this post has files on it" is forum content, not a paid
 * feature, and a site that drops Pro (licence lapsed, downgrade) must still show its
 * attachments - after an import the original markup is gone from the post body, so
 * the link table is the only record. Pro keeps what is genuinely Pro: the upload
 * composer, the size/type limits, and the richer previews. Pro's Model extends this
 * one, so both plugins read the same table.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

class Attachment {

	/** @var array<string,array<int,object[]>> Primed cache keyed [type][object_id]. */
	protected static array $cache = array();

	protected static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'jt_attachments';
	}

	/**
	 * One page of attached files for the admin list, newest first, with where each is attached.
	 *
	 * Filters: space_id (the topic's, or a reply's topic's, space), mimes (list of exact mime types), search (file name).
	 * Returns up to $limit rows from $offset; the caller asks for one more than it shows to know whether a next page
	 * exists, so no COUNT runs over the whole table. Ordered by the primary key, so page one is an index read.
	 *
	 * @param array{space_id?:int,mimes?:string[],search?:string} $filters Filters.
	 * @param int                                                 $limit   Rows wanted.
	 * @param int                                                 $offset  Rows to skip.
	 * @return object[] Rows: link_id, attachment_id, object_type, object_id, created_at, file_title, mime, space_id, topic_id, topic_title.
	 */
	public static function admin_page( array $filters, int $limit, int $offset ): array {
		global $wpdb;
		$db     = $wpdb;
		$p      = $db->prefix;
		$where  = array();
		$args   = array();
		$space  = (int) ( $filters['space_id'] ?? 0 );
		$mimes  = array_values( array_filter( (array) ( $filters['mimes'] ?? array() ), 'is_string' ) );
		$search = trim( (string) ( $filters['search'] ?? '' ) );
		if ( $space > 0 ) {
			$where[] = '(p1.space_id = %d OR p2.space_id = %d)';
			$args[]  = $space;
			$args[]  = $space;
		}
		if ( $mimes ) {
			$where[] = 'f.post_mime_type IN (' . implode( ',', array_fill( 0, count( $mimes ), '%s' ) ) . ')';
			$args    = array_merge( $args, $mimes );
		}
		if ( '' !== $search ) {
			$where[] = 'f.post_title LIKE %s';
			$args[]  = '%' . $db->esc_like( $search ) . '%';
		}
		$args[] = max( 1, $limit );
		$args[] = max( 0, $offset );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return $db->get_results(
			$db->prepare(
				// STRAIGHT_JOIN keeps the attachments table first: it is walked newest-first by its primary key and each file is
				// looked up by ID, instead of the optimizer scanning wp_posts for a mime or name filter on a big site.
				"SELECT STRAIGHT_JOIN a.id AS link_id, a.attachment_id, a.object_type, a.object_id, a.created_at,
					f.post_title AS file_title, f.post_mime_type AS mime,
					COALESCE(p1.space_id, p2.space_id) AS space_id, COALESCE(p1.id, p2.id) AS topic_id, COALESCE(p1.title, p2.title) AS topic_title
				 FROM {$p}jt_attachments a
				 INNER JOIN {$db->posts} f ON f.ID = a.attachment_id
				 LEFT JOIN {$p}jt_posts p1 ON a.object_type = 'post' AND p1.id = a.object_id
				 LEFT JOIN {$p}jt_replies r ON a.object_type = 'reply' AND r.id = a.object_id
				 LEFT JOIN {$p}jt_posts p2 ON p2.id = r.post_id"
				. ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' )
				. ' ORDER BY a.id DESC LIMIT %d OFFSET %d',
				$args
			)
		) ?: array();
		// phpcs:enable
	}

	/**
	 * Attach a media item to a post or reply.
	 *
	 * Idempotent: the same file linked to the same object twice is a no-op, so a
	 * resumed or re-run import cannot double-attach a customer's file. Backed by a
	 * UNIQUE KEY on (object_type, object_id, attachment_id) as well as this guard.
	 */
	public static function link( string $object_type, int $object_id, int $attachment_id, int $sort = 0 ): int {
		global $wpdb;
		$table       = static::table();
		$object_type = 'reply' === $object_type ? 'reply' : 'post';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE object_type = %s AND object_id = %d AND attachment_id = %d LIMIT 1",
				$object_type,
				$object_id,
				$attachment_id
			)
		);
		if ( $existing ) {
			return $existing;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			static::table(),
			array(
				'object_type'   => $object_type,
				'object_id'     => $object_id,
				'attachment_id' => $attachment_id,
				'sort'          => $sort,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%d', '%s' )
		);
		unset( static::$cache[ $object_type ][ $object_id ] );

		return (int) $wpdb->insert_id;
	}

	public static function find( int $link_id ): ?object {
		foreach ( static::$cache as $objects ) { // Rows a list already loaded this request.
			foreach ( $objects as $links ) {
				foreach ( $links as $link ) {
					if ( (int) $link->id === $link_id ) {
						return $link;
					}
				}
			}
		}

		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $link_id ) );

		return $row ?: null;
	}

	public static function unlink( int $link_id ): bool {
		global $wpdb;
		$row = static::find( $link_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = (bool) $wpdb->delete( static::table(), array( 'id' => $link_id ), array( '%d' ) );
		if ( $row ) {
			unset( static::$cache[ $row->object_type ][ (int) $row->object_id ] );
		}

		return $ok;
	}

	public static function unlink_all( string $object_type, int $object_id ): int {
		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = %d", $object_type, $object_id ) );
		unset( static::$cache[ $object_type ][ $object_id ] );

		return $n;
	}

	public static function count_for( string $object_type, int $object_id ): int {
		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE object_type = %s AND object_id = %d",
				$object_type,
				$object_id
			)
		);
	}

	public static function get_for( string $object_type, int $object_id ): array {
		if ( isset( static::$cache[ $object_type ][ $object_id ] ) ) {
			return static::$cache[ $object_type ][ $object_id ];
		}

		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY sort ASC, id ASC",
				$object_type,
				$object_id
			)
		);

		static::$cache[ $object_type ][ $object_id ] = $rows ?: array();

		return static::$cache[ $object_type ][ $object_id ];
	}

	public static function owner_of( int $link_id ): int {
		$row = static::find( $link_id );

		return $row ? (int) get_post_field( 'post_author', (int) $row->attachment_id ) : 0;
	}

	/**
	 * Batch-load attachments for many objects of one type in ONE query, seeding the
	 * per-object cache so a later get_for() never re-queries. A page of N rows costs
	 * one query, not N.
	 *
	 * @param string $object_type 'post'|'reply'.
	 * @param int[]  $object_ids  Object ids.
	 * @return array<int,object[]> Keyed by object_id.
	 */
	public static function get_for_many( string $object_type, array $object_ids ): array {
		$object_type = 'reply' === $object_type ? 'reply' : 'post';
		$object_ids  = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( empty( $object_ids ) ) {
			return array();
		}

		global $wpdb;
		$table        = static::table();
		$placeholders = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above, values bound via prepare().
		$sql = "SELECT * FROM {$table} WHERE object_type = %s AND object_id IN ({$placeholders}) ORDER BY sort ASC, id ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $object_type ), $object_ids ) ) );

		$grouped = array();
		foreach ( $object_ids as $oid ) {
			$grouped[ $oid ] = array();
		}
		foreach ( (array) $rows as $r ) {
			$grouped[ (int) $r->object_id ][] = $r;
		}
		foreach ( $grouped as $oid => $links ) {
			static::$cache[ $object_type ][ $oid ] = $links;
		}

		return $grouped;
	}

	/**
	 * Posts whose RENDERED replies were already primed by the view this
	 * request (see prime_rendered_replies). Lets prime_for_post() skip its
	 * whole-thread work when the scoped prime has it covered.
	 *
	 * @var array<int, true>
	 */
	protected static array $view_primed = array();

	/**
	 * Prime exactly the reply ids a view is about to render.
	 *
	 * The single-post view knows the paged tree it renders (incl. the
	 * off-page accepted-answer card), so it primes THAT set instead of every
	 * reply on the post — prime_for_post()'s whole-thread scope scaled with
	 * thread size, which is exactly what the paged get_threaded() stopped
	 * doing. get_for_many() seeds empties, so rendered replies without
	 * attachments never re-query either.
	 *
	 * @param int   $post_id   Parent post id.
	 * @param int[] $reply_ids Reply ids the view will render.
	 */
	public static function prime_rendered_replies( int $post_id, array $reply_ids ): void {
		$reply_ids = array_values( array_unique( array_filter( array_map( 'intval', $reply_ids ) ) ) );
		if ( ! empty( $reply_ids ) ) {
			static::get_for_many( 'reply', $reply_ids );
		}
		static::$view_primed[ $post_id ] = true;
	}

	/**
	 * Prime every reply on a post in ONE query, so rendering N reply cards issues
	 * zero per-row attachment queries.
	 *
	 * Skipped when prime_rendered_replies() already covered this post — the
	 * hook-driven callers (free jetonomy_after_post_content, Pro
	 * jetonomy_before_replies) fire after the view's scoped prime, and
	 * re-running the whole-thread query would undo that scoped bound. The
	 * whole-post path stays for direct callers and free/pro version skew.
	 */
	public static function prime_for_post( int $post_id ): void {
		if ( isset( static::$view_primed[ $post_id ] ) ) {
			return;
		}
		global $wpdb;
		$table         = static::table();
		$replies_table = $wpdb->prefix . 'jt_replies';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.* FROM {$table} a
				 INNER JOIN {$replies_table} r ON r.id = a.object_id
				 WHERE a.object_type = %s AND r.post_id = %d
				 ORDER BY a.sort ASC, a.id ASC",
				'reply',
				$post_id
			)
		);

		$grouped = array();
		foreach ( (array) $rows as $r ) {
			$grouped[ (int) $r->object_id ][] = $r;
		}

		// Seed every reply on the post (empty where none) so get_for() never
		// re-queries a reply that simply has no attachments.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$replies_table} WHERE post_id = %d", $post_id ) ) as $rid ) {
			static::$cache['reply'][ (int) $rid ] = $grouped[ (int) $rid ] ?? array();
		}
	}

	/**
	 * Hydrate a link row into the canonical attachment shape.
	 *
	 * ONE shape, used by the frontend renderer AND the REST payload, so the web and
	 * the app can never drift. The keys are exactly the ones the app already consumes
	 * (they were Pro's) — `id` is the MEDIA id and `link_id` the row id, which reads
	 * backwards but is the established contract and not worth breaking clients over.
	 *
	 * Pro enriches this per item through `jetonomy_rest_attachment_data` (it swaps in
	 * its own download URL for non-images), so a Pro site's payload is unchanged.
	 *
	 * @return array{id:int,link_id:int,url:string,thumb:string,mime:string,name:string,size:int,type:string,ext:string,is_image:bool}|null
	 */
	public static function hydrate( object $row ): ?array {
		$attachment_id = (int) $row->attachment_id;
		$url           = (string) wp_get_attachment_url( $attachment_id );
		if ( '' === $url ) {
			return null; // Media item deleted from under us — render nothing, not a broken card.
		}

		$file = (string) get_attached_file( $attachment_id );
		$mime = (string) get_post_mime_type( $attachment_id );

		if ( 0 === strpos( $mime, 'image/' ) ) {
			$type = 'image';
		} elseif ( 'application/pdf' === $mime ) {
			$type = 'pdf';
		} else {
			$type = 'file';
		}

		return array(
			'id'       => $attachment_id,
			'link_id'  => (int) $row->id,
			'url'      => $url,
			'thumb'    => (string) ( wp_get_attachment_image_url( $attachment_id, 'image' === $type ? 'medium' : 'thumbnail' ) ?: '' ),
			'mime'     => $mime,
			// Real filename WITH extension, so a card can show "sample.pdf" and derive
			// its own type badge.
			'name'     => $file ? basename( $file ) : (string) get_the_title( $attachment_id ),
			'size'     => ( $file && file_exists( $file ) ) ? (int) filesize( $file ) : 0,
			'type'     => $type,
			'ext'      => strtoupper( (string) pathinfo( $file ?: (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ),
			'is_image' => 'image' === $type,
		);
	}

	/**
	 * The attachments on an object, hydrated, for a REST payload.
	 *
	 * @return array[]
	 */
	public static function payload_for( string $object_type, int $object_id ): array {
		$out = array();

		foreach ( static::get_for( $object_type, $object_id ) as $row ) {
			$data = static::hydrate( $row );
			if ( null === $data ) {
				continue;
			}

			/**
			 * Filter one attachment's REST/render data.
			 *
			 * Pro uses this to swap in its gated download URL for non-images and to
			 * add PDF page counts, without free needing to know anything about it.
			 *
			 * @param array  $data        Canonical attachment data.
			 * @param string $object_type 'post'|'reply'.
			 * @param int    $object_id   Object id.
			 */
			$out[] = (array) apply_filters( 'jetonomy_rest_attachment_data', $data, $object_type, $object_id );
		}

		return $out;
	}

	/**
	 * Link rows pointing at one media item, across every post and reply.
	 *
	 * @param int $attachment_id WP attachment id.
	 * @return int
	 */
	public static function count_links_to( int $attachment_id ): int {
		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $attachment_id ) );
	}

	/**
	 * Link rows of one media item, across every post and reply.
	 *
	 * @since 2.2.3
	 * @param int $attachment_id WP attachment id.
	 * @return object[]
	 */
	public static function links_to( int $attachment_id ): array {
		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE attachment_id = %d", $attachment_id ) );
	}

	/**
	 * Clear the uploader (post_author -> 0) on media linked to forum content.
	 *
	 * The privacy eraser and account deletion anonymise topics and replies
	 * (author_id -> 0, rows kept); the files on them follow the same rule: the
	 * file stays with its post, the link to the person goes. Only linked media,
	 * since the rest of the member's library is WordPress's to handle. Bounded
	 * so the paged eraser can drain it.
	 *
	 * @param int $user_id Member being erased.
	 * @param int $limit   Max media items this call.
	 * @return int Media items changed.
	 */
	public static function anonymize_uploader( int $user_id, int $limit ): int {
		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d AND post_type = 'attachment' AND ID IN ( SELECT attachment_id FROM {$table} ) LIMIT %d", $user_id, $limit ) );
		$ids = array_map( 'intval', (array) $ids );
		if ( ! $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the ids are intval'd above and bound here.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = 0 WHERE ID IN ({$in})", $ids ) );
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
		return count( $ids );
	}

	/** Meta naming the member whose deletion owns an upload taken off their account before core deleted it. */
	public const ERASE_OF = '_jetonomy_erase_of';

	/**
	 * A member's own community uploads (uploaded through Jetonomy, META_ORIGIN = upload): still on their account, and
	 * with $set_aside also those set aside for their deletion. Merely flagged or imported media is not theirs to
	 * delete: it goes with the account's other site content. Each half is its own indexed select (post_author, and
	 * the ERASE_OF meta_key); one OR across both would scan every attachment.
	 *
	 * @param int  $user_id   Member.
	 * @param int  $limit     Max ids.
	 * @param bool $set_aside Include uploads set aside for the member's deletion.
	 * @return int[]
	 */
	private static function own_upload_ids( int $user_id, int $limit, bool $set_aside ): array {
		global $wpdb;
		$own = "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = 'upload' WHERE p.post_author = %d AND p.post_type = 'attachment' LIMIT %d";
		if ( ! $set_aside ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$ids = $wpdb->get_col( $wpdb->prepare( $own, \Jetonomy\Media_Library::META_ORIGIN, $user_id, $limit ) );
			return array_map( 'intval', (array) $ids );
		}
		$aside = "SELECT e.post_id FROM {$wpdb->postmeta} e INNER JOIN {$wpdb->postmeta} o ON o.post_id = e.post_id AND o.meta_key = %s AND o.meta_value = 'upload' WHERE e.meta_key = %s AND e.meta_value = %s LIMIT %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT * FROM ( {$own} ) a UNION SELECT * FROM ( {$aside} ) b LIMIT %d", \Jetonomy\Media_Library::META_ORIGIN, $user_id, $limit, \Jetonomy\Media_Library::META_ORIGIN, self::ERASE_OF, (string) $user_id, $limit, $limit ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Take a member's own uploads off their account before core deletes it (core would delete them, or hand them to
	 * the reassign user): uploader cleared and, when their content is deleted, the member's id kept in ERASE_OF for
	 * their delete job. When their content is kept the files stay with it, owned by nobody. Bounded; only uploads
	 * still on the account are selected, so repeated calls drain them all.
	 *
	 * @param int  $user_id Member being deleted.
	 * @param int  $limit   Max media items this call.
	 * @param bool $for_job Mark them for the member's delete job (content deleted), or just clear the uploader (kept).
	 * @return int Media items taken off the account.
	 */
	public static function set_aside_uploads( int $user_id, int $limit, bool $for_job = true ): int {
		global $wpdb;
		$ids = self::own_upload_ids( $user_id, $limit, false );
		if ( ! $ids ) {
			return 0;
		}
		if ( $for_job ) {
			foreach ( $ids as $id ) {
				update_post_meta( $id, self::ERASE_OF, (string) $user_id );
			}
		}
		$in = implode( ',', $ids ); // intval'd ids.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_author = 0 WHERE ID IN ({$in})" );
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
		return count( $ids );
	}

	/**
	 * Delete a member's own community uploads, file and all, once their content is gone. A file still used by
	 * surviving content (Media_Library::is_referenced(), including its filter) is kept with no uploader. Bounded so
	 * the paged job drains it; every item handled counts, deleted or kept.
	 *
	 * @param int $user_id Member being deleted.
	 * @param int $limit   Max media items this call.
	 * @return int Media items handled.
	 */
	public static function delete_uploads_by( int $user_id, int $limit ): int {
		global $wpdb;
		$done = 0;
		foreach ( self::own_upload_ids( $user_id, $limit, true ) as $id ) {
			if ( ! \Jetonomy\Media_Library::is_referenced( $id ) && wp_delete_attachment( $id, true ) ) {
				++$done;
				continue;
			}
			delete_post_meta( $id, self::ERASE_OF );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->posts, array( 'post_author' => 0 ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			++$done;
		}
		return $done;
	}

	/**
	 * Delete link rows whose WP attachment no longer exists (a media-library
	 * delete that bypassed the cascade). Deletes no files.
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_dangling_links(): int {
		global $wpdb;
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( "DELETE a FROM {$table} a LEFT JOIN {$wpdb->posts} p ON p.ID = a.attachment_id WHERE p.ID IS NULL" );
	}
}
