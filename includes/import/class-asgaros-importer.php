<?php
/**
 * Asgaros Forum importer.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Import;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Space;
use Jetonomy\Models\Post as JtPost;
use Jetonomy\Models\Reply as JtReply;
use Jetonomy\Models\UserProfile;
use function Jetonomy\now;

class Asgaros_Importer extends Importer {

	public function get_source_name(): string {
		return 'Asgaros Forum';
	}

	protected function map_source(): string {
		return 'asgaros';
	}

	public function is_source_available(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'forum_forums' )
		);
	}

	/**
	 * Asgaros Forum itself loaded? The import works either way - see Importer::is_source_active().
	 */
	public function is_source_active(): bool {
		return class_exists( 'AsgarosForum', false );
	}

	public function get_source_stats(): array {
		global $wpdb;
		$p = $wpdb->prefix;
		return array(
			// gate-ok: source table names from $wpdb->prefix and an int board id, no member value.
			'forums' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}forum_forums" ),
			// gate-ok: source table names from $wpdb->prefix and an int board id, no member value.
			'topics' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}forum_topics" ),
			// gate-ok: source table names from $wpdb->prefix and an int board id, no member value.
			'posts'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}forum_posts" ),
		);
	}

	/**
	 * Exactly the rows the batches report as processed, so progress ends at
	 * 100%: forums, topics, the posts that become replies (each topic's first
	 * post is its body, not a reply), and the profiles phase's authors.
	 */
	public function get_total_count(): int {
		global $wpdb;
		$p = $wpdb->prefix;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// gate-ok: source table names from $wpdb->prefix and an int board id, no member value.
		$first   = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT parent_id) FROM {$p}forum_posts" );
		$authors = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM (
			     SELECT author_id FROM {$p}forum_topics WHERE author_id > 0
			     UNION
			     SELECT author_id FROM {$p}forum_posts WHERE author_id > 0
			 ) authors"
		);
		// phpcs:enable

		return array_sum( $this->get_source_stats() ) - $first + $authors;
	}

	/**
	 * Import one batch of one phase.
	 *
	 * Phases page through the source tables the way the bbPress importer does, so a
	 * forum with real content never hits max_execution_time in one request; each batch
	 * loads the parents it needs from jt_import_map (load_mapped()) and the caller keeps
	 * a resume point.
	 *
	 * Phase order: forums -> topics -> replies -> profiles -> complete.
	 *
	 * FORUMS ARE DELIBERATELY NOT PAGED. A child forum can only be created once its
	 * parent exists, so the set has to be dependency-sorted as a whole (see
	 * sort_rows_parents_first()). Paging it would need a parent-before-child ordering
	 * that survives across batches, and Asgaros forum counts are bounded — they are
	 * the board's categories/forums, tens of rows, not the content. The volume lives
	 * in topics and posts, and those page.
	 *
	 * @param string $phase      Current phase.
	 * @param int    $offset     Row offset within the phase.
	 * @param int    $batch_size Rows to process this call.
	 * @return array{phase:string, offset:int, done:bool, processed:int}
	 */
	public function run_batch( string $phase, int $offset, int $batch_size ): array {
		$batch_size = max( 1, $batch_size );

		// Registering one Asgaros upload costs ~0.9s (wp_generate_attachment_metadata
		// regenerating every thumbnail), so an image-heavy forum blows past
		// max_execution_time at the default 500-row batch. The row loops below stop at
		// a row boundary once this budget is spent, exactly like the wpForo importer —
		// without it a batch dies mid-loop, the id_map never persists, and the retried
		// offset re-creates the pre-timeout topics as DUPLICATES.
		$this->start_budget();

		switch ( $phase ) {
			case 'forums':
				$this->import_forums();

				return array(
					'phase'     => 'topics',
					'offset'    => 0,
					'done'      => false,
					'processed' => $this->imported + $this->already,
				);

			case 'topics':
				$r = $this->import_topics_batch( $offset, $batch_size );

				// Ran out of time mid-page: resume at the exact row we stopped on.
				if ( $r['processed'] < $r['fetched'] ) {
					return array(
						'phase'     => 'topics',
						'offset'    => $offset + $r['processed'],
						'done'      => false,
						'processed' => $r['processed'],
					);
				}

				$has_more = $r['fetched'] >= $batch_size;
				return array(
					'phase'     => $has_more ? 'topics' : 'replies',
					'offset'    => $has_more ? $offset + $r['processed'] : 0,
					'done'      => false,
					'processed' => $r['processed'],
				);

			case 'replies':
				$r = $this->import_replies_batch( $offset, $batch_size );

				if ( $r['processed'] < $r['fetched'] ) {
					return array(
						'phase'     => 'replies',
						'offset'    => $offset + $r['processed'],
						'done'      => false,
						'processed' => $r['processed'],
					);
				}

				$has_more = $r['fetched'] >= $batch_size;
				return array(
					'phase'     => $has_more ? 'replies' : 'profiles',
					'offset'    => $has_more ? $offset + $r['processed'] : 0,
					'done'      => false,
					'processed' => $r['processed'],
				);

			case 'profiles':
				$processed = $this->create_profiles_batch( $offset, $batch_size );

				if ( $processed >= $batch_size ) {
					return array(
						'phase'     => 'profiles',
						'offset'    => $offset + $batch_size,
						'done'      => false,
						'processed' => $processed,
					);
				}

				// Last phase — the counters are denormalized, so recount once at the
				// very end rather than after every batch.
				$this->recount();

				return array(
					'phase'     => 'complete',
					'offset'    => 0,
					'done'      => true,
					'processed' => $processed,
				);

			default:
				return array(
					'phase'     => 'complete',
					'offset'    => 0,
					'done'      => true,
					'processed' => 0,
				);
		}
	}

	public function run( array $options = array() ): array {
		$this->import_forums();
		$this->import_topics();
		$this->import_replies();
		$this->create_profiles();
		$this->recount();

		return $this->results();
	}

	/**
	 * Map an Asgaros forum's access to a Jetonomy [visibility, join_policy].
	 *
	 * Asgaros stores per-forum read access in its usergroups addon tables, NOT
	 * on the `forum_forums` row, so it cannot be reliably derived here. The
	 * default is the historical public/open; site owners that ran restricted
	 * Asgaros forums must remap via the `jetonomy_import_space_visibility`
	 * filter (which also fires for the wpForo importer). Routing through the
	 * filter — rather than a hardcoded literal — is what stops the previous
	 * SILENT downgrade: the access decision is now an explicit, overridable hook.
	 *
	 * @param object $forum Source Asgaros forum row.
	 * @return array{visibility:string,join_policy:string}
	 */
	private static function map_access( object $forum ): array {
		$access = apply_filters(
			'jetonomy_import_space_visibility',
			array(
				'visibility'  => 'public',
				'join_policy' => 'open',
			),
			'asgaros',
			$forum
		);

		// Validate against the schema enums so a stray filter return can never
		// persist an invalid visibility/join_policy.
		return array(
			'visibility'  => in_array( $access['visibility'] ?? '', array( 'public', 'private', 'hidden' ), true ) ? $access['visibility'] : 'public',
			'join_policy' => in_array( $access['join_policy'] ?? '', array( 'open', 'approval', 'invite' ), true ) ? $access['join_policy'] : 'open',
		);
	}

	private function import_forums(): void {
		global $wpdb;
		$p = $wpdb->prefix;

		$forums = $wpdb->get_results(
			"SELECT * FROM {$p}forum_forums ORDER BY sort ASC, id ASC"
		);

		$ordered = $this->sort_rows_parents_first( (array) $forums, 'id', 'parent_forum' );

		$fingerprints = array();
		foreach ( $ordered as $forum ) {
			$fingerprints[ (int) $forum->id ] = array( 'slug' => self::forum_slug( $forum ) );
		}
		$existing = $this->find_imported( 'space', $fingerprints );
		$cat_id   = 0;

		foreach ( $ordered as $forum ) {
			// Imported by an earlier run: map it so new topics under it import,
			// and do not create it again: re-creating it would hit the unique slug key and
			// strand every new topic in the forum.
			if ( isset( $existing[ (int) $forum->id ] ) ) {
				$this->map_id( 'forum', (int) $forum->id, $existing[ (int) $forum->id ] );
				++$this->already;
				continue;
			}

			$parent_space_id = 0;
			if ( (int) $forum->parent_forum > 0 ) {
				$mapped = $this->get_mapped_id( 'forum', (int) $forum->parent_forum );
				if ( $mapped ) {
					$parent_space_id = $mapped;
				}
			}

			$cat_id   = $cat_id ?: $this->import_category( 'default', 'imported-asgaros', array( 'name' => __( 'Imported from Asgaros', 'jetonomy' ) ) );
			$access   = self::map_access( $forum );
			$space_id = Space::create(
				array(
					'category_id' => $cat_id,
					'parent_id'   => $parent_space_id,
					'author_id'   => 1,
					'type'        => 'forum',
					'title'       => self::plain_text( $forum->name ),
					// Identity lives in jt_import_map, so a name that matches one
					// of the owner's own spaces imports beside it as "<slug>-1".
					'slug'        => self::clean_slug( self::forum_slug( $forum ) ) ?: 'forum-' . $forum->id,
					'description' => self::plain_text( $forum->description ?? '' ),
					'visibility'  => $access['visibility'],
					'join_policy' => $access['join_policy'],
					'sort_order'  => (int) ( $forum->sort ?? 0 ),
				)
			);

			if ( $space_id && ! is_wp_error( $space_id ) ) {
				$this->map_id( 'forum', (int) $forum->id, $space_id );
				$this->remember( 'space', (int) $forum->id, (int) $space_id );
				++$this->imported;
			} else {
				$this->log_error( 'forum', $forum->id, sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Failed to create %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) ) );
				++$this->skipped;
			}
		}
	}

	/**
	 * The slug an Asgaros forum imports under - and the one every import before
	 * 2.0.1 wrote verbatim, which is what legacy recognition matches on.
	 *
	 * @param object $forum Asgaros forum row.
	 * @return string
	 */
	private static function forum_slug( object $forum ): string {
		return sanitize_title( $forum->name ) ?: 'forum-' . $forum->id;
	}

	/**
	 * Import one page of topics.
	 *
	 * Returns both the rows FETCHED and the rows CONSUMED. They are equal for a
	 * full page, but the budget can stop import_topic_rows() early, in which case
	 * consumed < fetched and the caller resumes at offset + consumed rather than
	 * skipping the untouched tail. "Consumed" counts skipped rows too, so a page
	 * of all-skipped topics still advances instead of stalling the phase.
	 *
	 * @param int $offset Row offset.
	 * @param int $limit  Page size.
	 * @return array{fetched:int, processed:int}
	 */
	private function import_topics_batch( int $offset, int $limit ): array {
		global $wpdb;
		$p = $wpdb->prefix;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$topics = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM {$p}forum_topics ORDER BY id ASC LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		$fetched   = count( (array) $topics );
		$processed = $this->import_topic_rows( (array) $topics );

		return array(
			'fetched'   => $fetched,
			'processed' => $processed,
		);
	}

	/**
	 * Import one page of replies. Returns fetched + consumed (see import_topics_batch).
	 *
	 * @param int $offset Row offset.
	 * @param int $limit  Page size.
	 * @return array{fetched:int, processed:int}
	 */
	private function import_replies_batch( int $offset, int $limit ): array {
		global $wpdb;
		$p = $wpdb->prefix;

		// Every post EXCEPT the first in each topic — the first became the topic body.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT p.* FROM {$p}forum_posts p
				 INNER JOIN (
				     SELECT parent_id AS topic_id, MIN(id) AS first_id
				     FROM {$p}forum_posts
				     GROUP BY parent_id
				 ) f ON p.parent_id = f.topic_id
				 WHERE p.id != f.first_id
				 ORDER BY p.id ASC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		$fetched   = count( (array) $posts );
		$processed = $this->import_reply_rows( (array) $posts );

		return array(
			'fetched'   => $fetched,
			'processed' => $processed,
		);
	}

	/**
	 * Ensure profiles for one page of authors. Returns rows consumed.
	 *
	 * @param int $offset Row offset.
	 * @param int $limit  Page size.
	 * @return int Rows consumed.
	 */
	private function create_profiles_batch( int $offset, int $limit ): int {
		global $wpdb;
		$p = $wpdb->prefix;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT author_id FROM (
				     SELECT DISTINCT author_id FROM {$p}forum_topics WHERE author_id > 0
				     UNION
				     SELECT DISTINCT author_id FROM {$p}forum_posts WHERE author_id > 0
				 ) authors
				 ORDER BY author_id ASC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		foreach ( $ids as $uid ) {
			$this->ensure_profile( (int) $uid );
		}

		return count( (array) $ids );
	}

	private function import_topics(): void {
		global $wpdb;
		$p = $wpdb->prefix;

		$topics = $wpdb->get_results(
			"SELECT * FROM {$p}forum_topics ORDER BY id ASC"
		);

		$this->import_topic_rows( (array) $topics );
	}

	/**
	 * Carry an Asgaros post's uploads onto the imported object.
	 *
	 * Verified against a real Asgaros Forum install by reading its own upload code
	 * (includes/forum-uploads.php), not by assuming:
	 *
	 *   - The file list lives in `forum_posts.uploads`, a longtext column holding a
	 *     SERIALIZED array of bare file names (`$links[] = $name;`). No media table,
	 *     no body markup.
	 *   - The file itself sits at `uploads/{folder}/{SOURCE post id}/{name}` — the
	 *     source post id is part of the path, so it has to be read before we throw
	 *     the old id away.
	 *   - It is written with move_uploaded_file() and never touches
	 *     wp_insert_attachment(), so unlike bbPress the file is NOT in the media
	 *     library. It has to be registered, which is exactly what ensure_media_id()
	 *     does (and that also gets the file out of harm's way if Asgaros is removed).
	 *
	 * The folder is filterable in Asgaros (asgarosforum_filter_upload_folder), so we
	 * ask for the same value rather than hardcoding it and silently missing every
	 * file on a site that changed it.
	 *
	 * @param string $object_type    'post' or 'reply'.
	 * @param int    $object_id      Imported Jetonomy post/reply id.
	 * @param int    $source_post_id Asgaros post id (part of the file path).
	 * @param mixed  $uploads        Raw `uploads` column value.
	 * @return int Files linked.
	 */
	private function migrate_asgaros_uploads( string $object_type, int $object_id, int $source_post_id, $uploads ): int {
		if ( ! $object_id || ! $source_post_id || empty( $uploads ) ) {
			return 0;
		}

		$files = maybe_unserialize( $uploads );
		if ( ! is_array( $files ) || ! $files ) {
			return 0;
		}

		$base = wp_get_upload_dir()['baseurl'] . '/' . $this->asgaros_upload_folder() . '/' . $source_post_id . '/';

		$linked = 0;
		$sort   = 0;

		foreach ( $files as $name ) {
			$name = (string) $name;
			if ( '' === $name ) {
				continue;
			}

			$media_id = $this->ensure_media_id( 0, $base . rawurlencode( $name ), $name );
			if ( ! $media_id ) {
				$this->log_error( 'attachment', $base . $name, __( 'Could not recover the file', 'jetonomy' ) );
				continue;
			}

			if ( $this->link_attachment( $object_type, $object_id, $media_id, $sort ) ) {
				++$linked;
				++$sort;
			}
		}

		return $linked;
	}

	/**
	 * Asgaros' uploads folder under uploads/. Filterable on their side, so we read
	 * the same value instead of hardcoding 'asgarosforum'.
	 */
	private function asgaros_upload_folder(): string {
		// Asgaros' own filter, deliberately. We are asking THEIR plugin where it put
		// the files; prefixing this with jetonomy_ would just be us talking to
		// ourselves and would miss every file on a site that changed the folder.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$folder = apply_filters( 'asgarosforum_filter_upload_folder', 'asgarosforum' );

		return trim( (string) $folder, '/' ) ?: 'asgarosforum';
	}

	/**
	 * Create Jetonomy posts from a set of Asgaros topic rows.
	 *
	 * Shared by the batched and the single-shot paths so the two can never drift.
	 *
	 * @param object[] $topics Asgaros topic rows.
	 * @return int Rows CONSUMED (including skipped ones). Stops early at a row
	 *             boundary once the time budget is spent (batched path only —
	 *             the single-shot run() never starts a budget, so it consumes all).
	 */
	private function import_topic_rows( array $topics ): int {
		global $wpdb;
		$p = $wpdb->prefix;

		if ( empty( $topics ) ) {
			return 0;
		}

		$consumed = 0;
		$total    = count( $topics );

		$topic_ids    = wp_list_pluck( $topics, 'id' );
		$placeholders = implode( ',', array_fill( 0, count( $topic_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$first_posts_raw = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT fp.* FROM {$p}forum_posts fp
				 INNER JOIN (
				     SELECT parent_id, MIN(id) AS first_id
				     FROM {$p}forum_posts
				     WHERE parent_id IN ({$placeholders})
				     GROUP BY parent_id
				 ) f ON fp.id = f.first_id",
				...$topic_ids
			)
		);
		$first_posts_map = array();
		foreach ( $first_posts_raw as $fp ) {
			$first_posts_map[ (int) $fp->parent_id ] = $fp;
		}

		// This page's forums, from memory or from jt_import_map (see load_mapped()).
		$forum_ids = array_unique( array_map( 'intval', array_column( $topics, 'parent_id' ) ) );
		$this->load_mapped( 'forum', 'space', array_combine( $forum_ids, $forum_ids ) );

		// One "already imported?" lookup for the whole page (see find_imported()).
		$fingerprints = array();
		foreach ( $topics as $topic ) {
			$space_id = $this->get_mapped_id( 'forum', (int) $topic->parent_id );
			if ( $space_id ) {
				$fingerprints[ (int) $topic->id ] = array(
					'parent'  => $space_id,
					'author'  => (int) ( $topic->author_id ?? 1 ),
					'created' => (string) ( $first_posts_map[ (int) $topic->id ]->date ?? '' ),
				);
			}
		}
		$existing = $this->find_imported( 'post', $fingerprints );

		foreach ( $topics as $topic ) {
			// Counted before any `continue` so a skipped row still advances the
			// offset — otherwise a page of all-skipped topics would stall the phase.
			++$consumed;

			$space_id = $this->get_mapped_id( 'forum', (int) $topic->parent_id );
			if ( ! $space_id ) {
				$this->skip_orphan( 'topic' );
				continue;
			}

			// Imported by an earlier run: map it so its new replies resolve.
			if ( isset( $existing[ (int) $topic->id ] ) ) {
				$this->map_id( 'topic', (int) $topic->id, $existing[ (int) $topic->id ] );
				++$this->already;
				continue;
			}

			$first_post = $first_posts_map[ (int) $topic->id ] ?? null;
			$content    = (string) ( $first_post ? $first_post->text : '' );

			// Register any inline image into the media library so it survives the
			// old forum's upload folder being deleted. This does NOT rewrite the
			// inline URL in the body (old-domain URLs are punted to wp search-replace,
			// see register_body_media()) — it only gets the file into Media.
			$this->register_body_media( $content, $this->asgaros_upload_folder() );

			$status = ( isset( $topic->approved ) && 1 === (int) $topic->approved ) ? 'publish' : 'pending';

			$post_id = JtPost::create(
				array(
					'space_id'      => $space_id,
					'author_id'     => (int) ( $topic->author_id ?? 1 ),
					'type'          => \Jetonomy\compose_post_type( 'forum' ),
					'title'         => self::plain_text( $topic->name ),
					'slug'          => self::clean_slug( $topic->name ) ?: 'topic-' . $topic->id,
					'content'       => wp_kses_post( $content ),
					'content_plain' => \jetonomy_content_to_plain( $content ),
					'status'        => $status,
					'is_sticky'     => (int) ( $topic->sticky ?? 0 ),
					'is_closed'     => (int) ( $topic->closed ?? 0 ),
					'created_at'    => $first_post->date ?? now(),
				)
			);

			if ( is_wp_error( $post_id ) ) {
				$this->log_error( 'topic', $topic->id, $post_id->get_error_message() );
				++$this->skipped;
				continue;
			}

			if ( $post_id ) {
				$this->map_id( 'topic', (int) $topic->id, $post_id );
				$this->remember( 'post', (int) $topic->id, (int) $post_id );

				if ( $first_post ) {
					// The upload list. (Inline images were adopted before create.)
					$this->migrate_asgaros_uploads(
						'post',
						(int) $post_id,
						(int) $first_post->id,
						$first_post->uploads ?? ''
					);
				}

				++$this->imported;
			} else {
				$this->log_error( 'topic', $topic->id, __( 'Failed to create post', 'jetonomy' ) );
				++$this->skipped;
			}

			// Out of time, but not out of rows: stop at this boundary. The caller
			// resumes at exactly $consumed, so nothing is lost or done twice.
			if ( $consumed < $total && $this->budget_spent() ) {
				break;
			}
		}

		return $consumed;
	}

	private function import_replies(): void {
		global $wpdb;
		$p = $wpdb->prefix;

		$posts = $wpdb->get_results(
			"SELECT p.* FROM {$p}forum_posts p
			 INNER JOIN (
			     SELECT parent_id AS topic_id, MIN(id) AS first_id
			     FROM {$p}forum_posts
			     GROUP BY parent_id
			 ) f ON p.parent_id = f.topic_id
			 WHERE p.id != f.first_id
			 ORDER BY p.id ASC"
		);

		$this->import_reply_rows( (array) $posts );
	}

	/**
	 * Create Jetonomy replies from a set of Asgaros post rows.
	 *
	 * Shared by the batched and the single-shot paths so the two cannot drift.
	 *
	 * @param object[] $posts Asgaros post rows (excluding each topic's first post).
	 * @return int Rows CONSUMED (including skipped ones). Stops early once the time
	 *             budget is spent (batched path only).
	 */
	private function import_reply_rows( array $posts ): int {
		$consumed = 0;
		$total    = count( $posts );

		// This page's topics, from memory or from jt_import_map (see load_mapped()).
		$topic_ids = array_unique( array_map( 'intval', array_column( $posts, 'parent_id' ) ) );
		$this->load_mapped( 'topic', 'post', array_combine( $topic_ids, $topic_ids ) );

		$fingerprints = array();
		foreach ( $posts as $asgaros_post ) {
			$post_id = $this->get_mapped_id( 'topic', (int) $asgaros_post->parent_id );
			if ( $post_id ) {
				$fingerprints[ (int) $asgaros_post->id ] = array(
					'parent'  => $post_id,
					'author'  => (int) ( $asgaros_post->author_id ?? 1 ),
					'created' => (string) ( $asgaros_post->date ?? '' ),
				);
			}
		}
		$existing = $this->find_imported( 'reply', $fingerprints );

		foreach ( $posts as $asgaros_post ) {
			// Counted before any `continue` (see import_topic_rows()).
			++$consumed;

			$post_id = $this->get_mapped_id( 'topic', (int) $asgaros_post->parent_id );
			if ( ! $post_id ) {
				$this->skip_orphan( 'reply' );
				continue;
			}

			if ( isset( $existing[ (int) $asgaros_post->id ] ) ) {
				++$this->already;
				continue;
			}

			$text = (string) $asgaros_post->text;
			$this->register_body_media( $text, $this->asgaros_upload_folder() );

			$reply_id = JtReply::create(
				array(
					'post_id'       => $post_id,
					'parent_id'     => null,
					'author_id'     => (int) ( $asgaros_post->author_id ?? 1 ),
					'content'       => wp_kses_post( $text ),
					'content_plain' => \jetonomy_content_to_plain( $text ),
					// Map the SOURCE approval, exactly as the topic import above
					// does with its `approved` column. Hard-coding 'publish'
					// pushed every unapproved Asgaros reply live on import -
					// content a moderator had deliberately held back became
					// public the moment the owner migrated. Asgaros omits the
					// column on older schemas, so a missing value is treated as
					// approved rather than burying a whole forum in the queue.
					'status'        => ( ! isset( $asgaros_post->approved ) || 1 === (int) $asgaros_post->approved ) ? 'publish' : 'pending',
					'created_at'    => $asgaros_post->date ?? now(),
				)
			);

			if ( is_wp_error( $reply_id ) ) {
				$this->log_error( 'reply', $asgaros_post->id, $reply_id->get_error_message() );
				++$this->skipped;
				continue;
			}

			if ( $reply_id ) {
				$this->remember( 'reply', (int) $asgaros_post->id, (int) $reply_id );

				$this->migrate_asgaros_uploads(
					'reply',
					(int) $reply_id,
					(int) $asgaros_post->id,
					$asgaros_post->uploads ?? ''
				);

				++$this->imported;
			} else {
				$this->log_error( 'reply', $asgaros_post->id, sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Failed to create %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ) );
				++$this->skipped;
			}

			if ( $consumed < $total && $this->budget_spent() ) {
				break;
			}
		}

		return $consumed;
	}

	private function create_profiles(): void {
		global $wpdb;
		$p = $wpdb->prefix;

		$ids = $wpdb->get_col(
			"SELECT DISTINCT author_id FROM {$p}forum_topics WHERE author_id > 0
			 UNION
			 SELECT DISTINCT author_id FROM {$p}forum_posts WHERE author_id > 0"
		);

		foreach ( $ids as $uid ) {
			$this->ensure_profile( (int) $uid );
		}
	}

	private function recount(): void {
		global $wpdb;
		$pt = \Jetonomy\table( 'posts' );
		$rt = \Jetonomy\table( 'replies' );
		$st = \Jetonomy\table( 'spaces' );

		// gate-ok: table identifiers only, no member value.
		$wpdb->query( "UPDATE {$pt} p SET p.reply_count    = (SELECT COUNT(*)   FROM {$rt} r WHERE r.post_id  = p.id AND r.status = 'publish')" );
		// gate-ok: table identifiers only, no member value.
		$wpdb->query( "UPDATE {$st} s SET s.post_count     = (SELECT COUNT(*)   FROM {$pt} p WHERE p.space_id = s.id AND p.status = 'publish')" );
		// gate-ok: table identifiers only, no member value.
		$wpdb->query( "UPDATE {$pt} p SET p.last_reply_at  = (SELECT MAX(r.created_at) FROM {$rt} r WHERE r.post_id = p.id AND r.status = 'publish')" );

		// spaces.post_count above backs space:{id}; a set-based UPDATE names no ids
		// (Caching Standard §4d). This is a one-shot import, so flush the group.
		\Jetonomy\Cache::flush();
	}
}
