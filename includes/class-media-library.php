<?php
/**
 * Community media library hygiene.
 *
 * Member uploads go through the standard WordPress media library on purpose —
 * that is what keeps third-party S3/R2 offload and image-compression plugins
 * working transparently. The downside on a busy community is that wp-admin →
 * Media floods with member images mixed into the site owner's own media.
 *
 * This class tags every Jetonomy upload and hides community uploads from the
 * admin Media Library by default, with an opt-in "Show community uploads"
 * filter on the list screen. Files are never moved or stored differently, so
 * offload plugins keep working.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

use WP_Query;

class Media_Library {

	/** Marks an attachment as a Jetonomy community upload. */
	const META_FLAG = '_jetonomy_media';

	/** Stores the space a community upload was made in (0 when unknown). */
	const META_SPACE = '_jetonomy_space_id';

	/** Skip-marker set on non-community attachments during backfill. */
	const META_CHECKED = '_jetonomy_media_checked';

	/**
	 * PROVENANCE. Set only when Jetonomy itself created the upload.
	 *
	 * META_FLAG cannot be used to decide whether we may DELETE a file, because the
	 * backfill also applies it to media we did not create: it infers "community upload"
	 * from the author lacking `upload_files`, true of every subscriber-authored attachment
	 * on the site, including another forum plugin's (wpForo inserts its attachments authored
	 * by the posting member). Pro's GC would force-delete any flagged, unlinked attachment
	 * over 24h old, file included, so enabling attachments mid-migration could destroy the
	 * very files the import existed to rescue.
	 *
	 * Ownership is RECORDED at write time rather than guessed after the fact. Only uploads
	 * carrying this meta are ever GC-eligible. A capability check is a fine heuristic for
	 * HIDING a file from the owner's media grid; it is not one for deleting it.
	 */
	const META_ORIGIN = '_jetonomy_media_origin';

	/** Request flag that reveals community uploads in the admin list screen. */
	const SHOW_PARAM = 'jetonomy_show_community';

	/** One-shot option: backfill complete. */
	const OPT_BACKFILLED = 'jetonomy_media_backfilled';

	/** Attachments classified per admin request during backfill. */
	const BACKFILL_BATCH = 100;

	/**
	 * Register admin-side hooks. Self-gates to wp-admin so the front-end and
	 * REST stack never pay for it.
	 */
	public function register(): void {
		// Core's /wp/v2/media treats a parentless attachment as public, and every
		// community upload is parentless, so any visitor could list and read the
		// files members post - including those in private spaces. These run only
		// on /wp/v2/media requests.
		add_filter( 'rest_attachment_query', array( $this, 'hide_community_media_from_rest_list' ) );
		add_filter( 'rest_prepare_attachment', array( $this, 'hide_community_media_from_rest_item' ), 10, 2 );
		// Before core's redirect_canonical() (10).
		add_action( 'template_redirect', array( $this, 'hide_community_media_page' ), 1 );
		add_filter( 'oembed_request_post_id', array( $this, 'hide_community_media_from_oembed' ) );
		add_filter( 'xmlrpc_prepare_media_item', array( $this, 'hide_community_media_from_xmlrpc' ), 10, 2 );

		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_grid_query' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'hide_community_media_from_js' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'filter_list_query' ) );
		add_action( 'restrict_manage_posts', array( $this, 'render_list_filter' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_grid_filter' ) );
		add_action( 'admin_init', array( $this, 'maybe_backfill' ) );
		// Dedicated, paginated Community Media admin view (priority 20 so the
		// parent Jetonomy menu is already registered).
		add_action( 'admin_menu', array( $this, 'register_admin_page' ), 20 );
	}

	/**
	 * Leave community uploads out of GET /wp/v2/media for anyone who cannot edit
	 * other people's media. Members reach a file only through the topic that embeds it.
	 *
	 * @param array $args WP_Query arguments for the attachment collection.
	 * @return array
	 */
	public function hide_community_media_from_rest_list( array $args ): array {
		if ( current_user_can( 'edit_others_posts' ) ) {
			return $args;
		}
		$meta_query         = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$meta_query[]       = array(
			'key'     => self::META_FLAG,
			'compare' => 'NOT EXISTS',
		);
		$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return $args;
	}

	/**
	 * Answer GET /wp/v2/media/{id} for a community upload as "not found" to
	 * anyone who cannot edit that file.
	 *
	 * @param \WP_REST_Response $response Prepared attachment.
	 * @param \WP_Post          $post     Attachment.
	 * @return \WP_REST_Response
	 */
	public function hide_community_media_from_rest_item( $response, $post ) {
		if ( ! self::is_hidden( (int) $post->ID ) ) {
			return $response;
		}
		return new \WP_REST_Response(
			array(
				'code'    => 'rest_post_invalid_id',
				'message' => __( 'Invalid post ID.', 'jetonomy' ),
				'data'    => array( 'status' => 404 ),
			),
			404
		);
	}

	/**
	 * Whether this is a community upload the viewer may not edit: they get "not found" for it.
	 *
	 * @param int $attachment_id Post id, any type.
	 */
	private static function is_hidden( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id )
			&& get_post_meta( $attachment_id, self::META_FLAG, true )
			&& ! current_user_can( 'edit_post', $attachment_id );
	}

	/**
	 * Answer a community upload's attachment page as "not found", like the REST item above.
	 *
	 * @since 2.2.3
	 */
	public function hide_community_media_page(): void {
		$object = get_queried_object();
		if ( ! $object instanceof \WP_Post || ! self::is_hidden( (int) $object->ID ) ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		$wp_query->post  = null; // set_404() keeps the loaded file for the theme's loop.
		$wp_query->posts = array();
		status_header( 404 );
		nocache_headers();
		remove_action( 'template_redirect', 'redirect_canonical' ); // On a 404 it looks the id up again and redirects.
	}

	/**
	 * Leave community uploads out of core's oEmbed answers.
	 *
	 * @since 2.2.3
	 * @param int $post_id Post id core found for the URL.
	 * @return int 0 when the viewer may not see it.
	 */
	public function hide_community_media_from_oembed( $post_id ): int {
		return self::is_hidden( (int) $post_id ) ? 0 : (int) $post_id;
	}

	/**
	 * Same rule for the media window (admin-ajax list and single file).
	 *
	 * @since 2.2.3
	 * @param array    $response Prepared attachment.
	 * @param \WP_Post $post     Attachment.
	 * @return array Empty when hidden: core then leaves the file out.
	 */
	public function hide_community_media_from_js( $response, $post ): array {
		return self::is_hidden( (int) $post->ID ) ? array() : (array) $response;
	}

	/**
	 * Same rule for XML-RPC (wp.getMediaLibrary, wp.getMediaItem).
	 *
	 * @since 2.2.3
	 * @param array    $item Prepared media item.
	 * @param \WP_Post $post Attachment.
	 * @return array Empty when hidden.
	 */
	public function hide_community_media_from_xmlrpc( $item, $post ): array {
		return self::is_hidden( (int) $post->ID ) ? array() : (array) $item;
	}

	/**
	 * Bounded query for community uploads — the single source of truth for the
	 * Community Media admin view and the REST list endpoint. Always paginated;
	 * never an unbounded SELECT.
	 *
	 * @param array $args page, per_page, author, space_id, search, orderby, order.
	 * @return array{items: \WP_Post[], total: int, total_pages: int, page: int, per_page: int}
	 */
	public static function query( array $args = array() ): array {
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 24 ) ) );
		// WP_Query multiplies (paged - 1) * per_page itself: cap the page so that
		// product stays an int (a huge ?page= becomes an empty page, not a warning).
		$page       = min( $page, intdiv( JETONOMY_MAX_OFFSET, $per_page ) + 1 );
		$orderby_in = (string) ( $args['orderby'] ?? 'date' );
		$orderby    = in_array( $orderby_in, array( 'date', 'title' ), true ) ? $orderby_in : 'date';
		$order      = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';

		$meta_query = array(
			array(
				'key'     => self::META_FLAG,
				'compare' => 'EXISTS',
			),
		);
		if ( ! empty( $args['space_id'] ) ) {
			$meta_query[] = array(
				'key'   => self::META_SPACE,
				'value' => (int) $args['space_id'],
			);
		}

		$q_args = array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => $per_page,
			'paged'                  => $page,
			'orderby'                => $orderby,
			'order'                  => $order,
			'update_post_term_cache' => false,
			'meta_query'             => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- scoping to community uploads is the feature.
		);
		if ( isset( $args['author'] ) && 0 !== (int) $args['author'] ) {
			$q_args['author'] = (int) $args['author'];
		}
		if ( ! empty( $args['search'] ) ) {
			$q_args['s'] = sanitize_text_field( (string) $args['search'] );
		}

		$query = new \WP_Query( $q_args );

		return array(
			'items'       => $query->posts,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Register the Community Media submenu under the Jetonomy menu.
	 */
	public function register_admin_page(): void {
		add_submenu_page(
			'jetonomy',
			__( 'Community Media', 'jetonomy' ),
			__( 'Community Media', 'jetonomy' ),
			'jetonomy_manage_settings',
			'jetonomy-community-media',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Render the Community Media admin page (paginated grid + space/member
	 * filters + recency sort).
	 */
	public function render_admin_page(): void {
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters, no state change.
		$jt_page   = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
		$jt_member = isset( $_GET['jt_member'] ) ? sanitize_text_field( wp_unslash( $_GET['jt_member'] ) ) : '';
		$jt_space  = isset( $_GET['jt_space'] ) ? (int) $_GET['jt_space'] : 0;
		$jt_sort   = ( 'oldest' === ( $_GET['jt_sort'] ?? '' ) ) ? 'oldest' : 'recent';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Resolve a member search to an author id; -1 forces an empty result so
		// "no such member" reads as zero uploads rather than all uploads.
		$author_id = 0;
		if ( '' !== $jt_member ) {
			$jt_user   = get_user_by( 'login', $jt_member );
			$jt_user   = $jt_user ? $jt_user : get_user_by( 'email', $jt_member );
			$author_id = $jt_user ? (int) $jt_user->ID : -1;
		}

		$jt_result = self::query(
			array(
				'page'     => $jt_page,
				'per_page' => 24,
				'author'   => $author_id,
				'space_id' => $jt_space,
				'order'    => 'oldest' === $jt_sort ? 'ASC' : 'DESC',
			)
		);

		$jt_spaces = \Jetonomy\Models\Space::list_all( 'active', 200, 0 );

		include JETONOMY_DIR . 'includes/admin/views/community-media.php';
	}

	/**
	 * Tag an attachment as a Jetonomy community upload.
	 *
	 * Called from the REST media controller at upload time. Static + safe to
	 * call outside admin (no admin-only dependencies).
	 *
	 * @param int $attachment_id The new attachment ID.
	 * @param int $space_id      Optional originating space ID.
	 */
	public static function tag_upload( int $attachment_id, int $space_id = 0 ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}
		update_post_meta( $attachment_id, self::META_FLAG, 1 );
		// WE created this file, so we are allowed to reclaim it if it is never used.
		// Nothing else may set this — see META_ORIGIN.
		update_post_meta( $attachment_id, self::META_ORIGIN, 'upload' );
		if ( $space_id > 0 ) {
			update_post_meta( $attachment_id, self::META_SPACE, $space_id );
		}
	}

	/**
	 * May this attachment be garbage-collected?
	 *
	 * Only files Jetonomy itself uploaded. Anything we merely *recognised* — another
	 * forum plugin's media, a member's older upload, anything the backfill flagged —
	 * is someone else's file, and an unused file is not a good enough reason to delete
	 * someone else's data.
	 */
	public static function is_ours( int $attachment_id ): bool {
		return 'upload' === (string) get_post_meta( $attachment_id, self::META_ORIGIN, true );
	}

	/**
	 * Option holding the first sweep's dry-run report.
	 *
	 * Its presence is also the "we have reported once" marker, which is what
	 * makes the first run report-only. See cleanup_abandoned_uploads().
	 */
	private const OPT_CLEANUP_REPORT = 'jetonomy_media_cleanup_report';

	/**
	 * Is this attachment referenced by anything a member can still see?
	 *
	 * THE reason this method exists. The first version of the sweep treated
	 * "has no row in jt_attachments" as "abandoned". That was wrong in the
	 * worst possible way: the ONLY free caller of Attachment::link() is the
	 * bbPress/wpForo importer, so an ordinary composer upload never gets a
	 * link row at all. The sweep therefore deleted images that were inline in
	 * published replies, member avatars and space covers - the exact
	 * destroy-live-content failure the META_ORIGIN docblock above was written
	 * about, reintroduced by a different route.
	 *
	 * So absence of a link row proves nothing. Every place an upload can be
	 * referenced has to be checked, and anything we cannot positively clear is
	 * treated as in use. Deleting a file we merely failed to find is
	 * unrecoverable; keeping one we could have deleted costs disk.
	 *
	 * @param int $attachment_id Candidate attachment.
	 * @return bool True when referenced (or when we cannot be sure).
	 */
	public static function is_referenced( int $attachment_id ): bool {
		$url  = (string) wp_get_attachment_url( $attachment_id );
		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

		// No resolvable URL means we cannot search for references. Fail safe.
		if ( '' === $url && '' === $file ) {
			return true;
		}

		// Match on the file's own path fragment (e.g. 2026/09/shot.png) rather
		// than the full URL: an offload plugin (S3/R2) rewrites the host, so a
		// full-URL match would miss and the file would look unused.
		$needle = '' !== $file ? $file : wp_basename( $url );

		// 1. A link row, when the importer wrote one.
		// 2. Inline in a post or a reply body - how the composer actually uses
		// an upload, and what the data-loss report was about.
		// 3. A member's avatar.
		// 4. A space or category cover or icon.
		if ( \Jetonomy\Models\Attachment::count_links_to( $attachment_id ) > 0
			|| \Jetonomy\Models\Post::count_content_containing( $needle ) > 0
			|| \Jetonomy\Models\Reply::count_content_containing( $needle ) > 0
			|| \Jetonomy\Models\UserProfile::count_avatar_containing( $needle ) > 0
			|| \Jetonomy\Models\Space::count_images_containing( $needle ) > 0
			|| \Jetonomy\Models\Category::count_images_containing( $needle ) > 0
		) {
			return true;
		}

		// 5. Anything the core plugin does not know about. A consumer that
		// stores an upload somewhere else (Pro, a site's own code) vetoes
		// the delete here rather than losing the file.
		/**
		 * Filter whether a community upload is still referenced.
		 *
		 * Return true to keep the file. Default false only means "core found no
		 * reference"; it is not a claim that nothing uses it.
		 *
		 * @since 2.0.0
		 *
		 * @param bool   $referenced    Whether a reference was found.
		 * @param int    $attachment_id The attachment.
		 * @param string $needle        The path fragment searched for.
		 */
		return (bool) apply_filters( 'jetonomy_media_is_referenced', false, $attachment_id, $needle );
	}

	/**
	 * Action-callback adapter for the scheduled sweep.
	 *
	 * The sweep itself returns a report, which tests and any future CLI
	 * command want; a do_action() callback must return nothing. This keeps
	 * both honest instead of throwing the report away.
	 *
	 * @return void
	 */
	public static function run_scheduled_cleanup(): void {
		self::cleanup_abandoned_uploads();
	}

	/**
	 * Delete community uploads that were never attached to anything.
	 *
	 * A member who uploads a file in the composer and then abandons the draft
	 * leaves an attachment with no link row and nothing referencing it. This
	 * sweep removes those. It lived only in Pro's attachments extension while
	 * the endpoint that CREATES these rows is in free
	 * (Media_Controller -> tag_upload), so a free-only site, or a Pro site with
	 * the extension off, accumulated them forever.
	 *
	 * THE SCOPE RULE, and it is not negotiable: only attachments carrying
	 * META_ORIGIN - ownership recorded by us, at upload time - are eligible.
	 * Never META_FLAG. That flag is also applied by the backfill, which infers
	 * "community upload" from the author lacking `upload_files`, and that is
	 * true of every subscriber-authored attachment on the site INCLUDING
	 * another forum plugin's. An earlier version of this sweep was scoped that
	 * way and force-deleted wpForo's files mid-migration, destroying the very
	 * content the import existed to rescue. See the META_ORIGIN docblock above.
	 *
	 * THE FIRST RUN DELETES NOTHING. A site upgrading into this may have
	 * months of accumulated uploads, and the first thing a new cleanup does
	 * should not be an unannounced bulk delete. The first sweep records what it
	 * would have removed; the next one acts. That costs one day and buys the
	 * owner a chance to look.
	 *
	 * @return array{reported:int,deleted:int} What this run did.
	 */
	public static function cleanup_abandoned_uploads(): array {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		// Link rows whose WP attachment is gone - belt and braces against a
		// manual media-library deletion bypassing the cascade. Safe on the
		// first run too: this removes only dangling rows in our own table, it
		// deletes no files, so it is not subject to the report-first rule.
		\Jetonomy\Models\Attachment::delete_dangling_links();

		/*
		 * CANDIDATES, not victims. This selects uploads of ours past the grace
		 * window; whether each one is actually unused is decided per row by
		 * is_referenced() below.
		 *
		 * There is no LEFT JOIN on the link table: it would encode "no link row = abandoned",
		 * and the only free caller of Attachment::link() is the importer, so every ordinary
		 * composer upload would look abandoned and in-use images would be deleted.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$candidates = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s
				 WHERE p.post_type = 'attachment' AND p.post_date_gmt < %s",
				self::META_ORIGIN,
				'upload',
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$stale = array();
		foreach ( array_map( 'intval', (array) $candidates ) as $candidate_id ) {
			if ( self::is_referenced( $candidate_id ) ) {
				continue;
			}
			$stale[] = $candidate_id;
		}

		$report = get_option( self::OPT_CLEANUP_REPORT );
		if ( ! is_array( $report ) ) {
			// First ever sweep on this site: look, record, delete nothing.
			update_option(
				self::OPT_CLEANUP_REPORT,
				array(
					'first_seen_at' => gmdate( 'Y-m-d H:i:s' ),
					'would_delete'  => count( $stale ),
				),
				false
			);

			/**
			 * Fires after the first, report-only media sweep.
			 *
			 * @since 2.0.0
			 *
			 * @param int   $count Attachments that WOULD have been deleted.
			 * @param int[] $ids   Their attachment ids.
			 */
			do_action( 'jetonomy_media_cleanup_reported', count( $stale ), $stale );

			return array(
				'reported' => count( $stale ),
				'deleted'  => 0,
			);
		}

		$deleted = 0;
		foreach ( $stale as $attachment_id ) {
			// Belt and braces, re-checked immediately before the irreversible
			// call: ours, and still unreferenced. The reference check is
			// repeated because the first pass may have run minutes ago on a
			// large site and a member may have used the file since.
			if ( ! self::is_ours( $attachment_id ) || self::is_referenced( $attachment_id ) ) {
				continue;
			}

			wp_delete_attachment( $attachment_id, true );
			++$deleted;
		}

		/**
		 * Fires after a media sweep deletes abandoned uploads.
		 *
		 * @since 2.0.0
		 *
		 * @param int $deleted Attachments removed.
		 */
		do_action( 'jetonomy_media_cleanup_ran', $deleted );

		return array(
			'reported' => 0,
			'deleted'  => $deleted,
		);
	}

	/**
	 * Whether the owner has opted to see community uploads on this request.
	 */
	private function show_community(): bool {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return false;
		}
		// Read-only view toggle; nonce not required. The list-view dropdown
		// submits via GET (takes precedence); the grid-view dropdown persists a
		// cookie (admin-ajax query-attachments requests carry no GET params).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET[ self::SHOW_PARAM ] ) ) {
			return '1' === $_GET[ self::SHOW_PARAM ];
		}
		if ( isset( $_COOKIE[ self::SHOW_PARAM ] ) ) {
			return '1' === $_COOKIE[ self::SHOW_PARAM ];
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return false;
	}

	/**
	 * Media modal + grid (admin-ajax `query-attachments`). Excludes community
	 * uploads unless explicitly opted in.
	 *
	 * @param array $args WP_Query args.
	 * @return array
	 */
	public function filter_grid_query( $args ) {
		if ( $this->show_community() ) {
			return $args;
		}
		$args['meta_query'] = $this->merge_exclude( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the exclude is the feature.
		return $args;
	}

	/**
	 * Media list screen (upload.php?mode=list). Excludes community uploads
	 * unless opted in via the filter dropdown.
	 *
	 * @param WP_Query $query The query.
	 */
	public function filter_list_query( $query ): void {
		if ( ! is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() ) {
			return;
		}
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id || $this->show_community() ) {
			return;
		}
		$query->set( 'meta_query', $this->merge_exclude( (array) $query->get( 'meta_query' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the exclude is the feature.
	}

	/**
	 * Append a "not a community upload" clause to an existing meta_query.
	 *
	 * @param array $existing Existing meta_query.
	 * @return array
	 */
	private function merge_exclude( array $existing ): array {
		$clause = array(
			'key'     => self::META_FLAG,
			'compare' => 'NOT EXISTS',
		);
		if ( empty( $existing ) ) {
			return array( $clause );
		}
		return array(
			'relation' => 'AND',
			$existing,
			$clause,
		);
	}

	/**
	 * Render the "Hide / Show community uploads" dropdown on the media list
	 * screen toolbar.
	 *
	 * @param string $post_type Current screen post type.
	 */
	public function render_list_filter( $post_type ): void {
		if ( 'attachment' !== $post_type || ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		$show = $this->show_community();
		?>
		<label class="screen-reader-text" for="jetonomy-community-media"><?php esc_html_e( 'Community uploads', 'jetonomy' ); ?></label>
		<select name="<?php echo esc_attr( self::SHOW_PARAM ); ?>" id="jetonomy-community-media">
			<option value="0" <?php selected( $show, false ); ?>><?php esc_html_e( 'Hide community uploads', 'jetonomy' ); ?></option>
			<option value="1" <?php selected( $show, true ); ?>><?php esc_html_e( 'Show community uploads', 'jetonomy' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Enqueue the grid-view community-uploads filter.
	 *
	 * `restrict_manage_posts` (render_list_filter) only fires on the list screen,
	 * so the JS grid view needs its own toolbar dropdown. The script injects the
	 * dropdown and persists the choice in a cookie that show_community() reads.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_grid_filter( $hook ): void {
		if ( 'upload.php' !== $hook || ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		// Grid is the default; only the list view already has the dropdown.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen-mode toggle.
		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'grid';
		if ( 'list' === $mode ) {
			return;
		}
		wp_enqueue_script(
			'jetonomy-media-grid',
			JETONOMY_URL . 'assets/js/admin-media-grid.js',
			array( 'wp-i18n' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-media-grid' );
	}

	/**
	 * One-shot, idempotent, bounded backfill of pre-existing uploads.
	 *
	 * Signal: an attachment whose author cannot `upload_files` could only have
	 * entered the library through Jetonomy's REST endpoint (which allows
	 * jetonomy_create_posts/replies without upload_files). Those are tagged as
	 * community uploads; everything else gets a skip-marker so it is not
	 * re-examined. Conservative by design — it never tags an admin/editor's own
	 * media. Processes BACKFILL_BATCH attachments per admin request to stay
	 * big-site-safe; completes over successive page loads.
	 */
	public function maybe_backfill(): void {
		if ( get_option( self::OPT_BACKFILLED ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$batch = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => self::BACKFILL_BATCH,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded one-shot maintenance.
					'relation' => 'AND',
					array(
						'key'     => self::META_FLAG,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => self::META_CHECKED,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		if ( empty( $batch ) ) {
			update_option( self::OPT_BACKFILLED, 1, false );
			return;
		}

		foreach ( $batch as $attachment_id ) {
			$author_id = (int) get_post_field( 'post_author', $attachment_id );
			if ( $author_id > 0 && ! user_can( $author_id, 'upload_files' ) ) {
				update_post_meta( $attachment_id, self::META_FLAG, 1 );
			} else {
				update_post_meta( $attachment_id, self::META_CHECKED, 1 );
			}
		}
	}
}
