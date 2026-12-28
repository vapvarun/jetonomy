<?php
/**
 * Privacy and data export handler.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

class Privacy {

	/** Cursor job that erases one departing member's community data a bounded slice at a time. Args: user id, blog id, page. */
	public const ERASE_HOOK = 'jetonomy_erase_user';

	/** Marks an erasure request a member started with "Delete my account"; only these finish on their own. */
	public const APP_DELETE_FLAG = 'jetonomy_delete_account';

	/** Job that finishes a confirmed "Delete my account", a slice at a time. Args: request id, eraser number, page. */
	public const FINISH_HOOK = 'jetonomy_finish_account_deletion';

	/** Seconds one slice of FINISH_HOOK works before it queues the next. */
	private const FINISH_SECONDS = 20;

	/** Pages per eraser before the job gives up: only stops an eraser that never says it is done. */
	private const FINISH_PAGE_CAP = 10000;

	public function __construct() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_erasers' ) );
		add_action( 'delete_user', array( $this, 'queue_user_erase' ) );

		// Multisite: `wp_delete_user()` removes the account from the ENTIRE network, but a site admin removes a member from
		// ONE site with `remove_user_from_blog()`, and a network admin's "delete" runs `wpmu_delete_user()` - which itself
		// calls `remove_user_from_blog()` once per site the user belongs to, each inside switch_to_blog(). Neither fires
		// `delete_user`, so all three are hooked. Jetonomy's tables are per site, so each site queues its own erase and
		// the job carries the blog id (a job queued inside switch_to_blog() may run on another site's request). A user
		// who stays on other sites keeps their data there. The hooks pass more arguments; only the user id is read, and
		// the current blog is the one being left.
		add_action( 'remove_user_from_blog', array( $this, 'queue_user_erase' ) );
		add_action( 'wpmu_delete_user', array( $this, 'queue_user_erase' ) );
		add_action( self::ERASE_HOOK, array( $this, 'run_erase_job' ), 10, 3 );

		// The core Delete Users screen says what happens to community data before the admin confirms.
		add_action( 'delete_user_form', array( $this, 'render_delete_screen_note' ), 10, 2 );

		// Remediation for accounts deleted BEFORE the above listeners existed. Those hooks only help users deleted from
		// now on; every account removed while the gap was open left its rows behind, and they are still in the
		// database. Privacy_Backfill finds those orphans and fires this action per id, routing them into the very same
		// erase body a live deletion runs (inline here: the CLI sweep has no request to protect) - so the cleanup can
		// never drift from the fix.
		add_action( 'jetonomy_purge_orphan_user', array( $this, 'on_user_delete' ) );

		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );

		// "Delete my account" (DELETE /users/me) files WordPress's own erasure request; when the member confirms it from
		// the email, it finishes here, after core's own handler (priority 10) has marked it confirmed (owner, 2026-12-20).
		add_action( 'user_request_action_confirmed', array( $this, 'finish_account_deletion' ), 20 );
		add_action( self::FINISH_HOOK, array( $this, 'run_finish_job' ), 10, 3 );
	}

	/**
	 * File (or reuse) the WordPress erasure request for a member deleting their own account, and email the link.
	 *
	 * A request the member already confirmed is queued to finish, without a second email: they have just proved who
	 * they are again.
	 *
	 * @param \WP_User $user The member.
	 * @return array{status:string,request_id:int}|\WP_Error status is request-pending (link sent), request-confirmed (being deleted) or request-completed.
	 */
	public static function request_account_deletion( \WP_User $user ) {
		$email      = (string) $user->user_email;
		$found      = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => $email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		$request_id = (int) ( $found[0] ?? 0 );

		if ( ! $request_id ) {
			$request_id = wp_create_user_request( $email, 'remove_personal_data', array( self::APP_DELETE_FLAG => true ) );
			if ( is_wp_error( $request_id ) ) {
				return $request_id;
			}
		} else {
			// A request the site owner filed for this member becomes one that finishes on its own too.
			$request = wp_get_user_request( $request_id );
			$data    = $request ? (array) $request->request_data : array();
			if ( empty( $data[ self::APP_DELETE_FLAG ] ) ) {
				$data[ self::APP_DELETE_FLAG ] = true;
				wp_update_post(
					array(
						'ID'           => $request_id,
						'post_content' => wp_json_encode( $data ),
					)
				);
			}
			if ( 'request-confirmed' === get_post_status( $request_id ) ) {
				self::finish_account_deletion( $request_id );
				return array(
					'status'     => (string) get_post_status( $request_id ),
					'request_id' => $request_id,
				);
			}
		}

		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return array(
			'status'     => 'request-pending',
			'request_id' => (int) $request_id,
		);
	}

	/**
	 * When the member confirms a "Delete my account" request, queue the job that erases their data and deletes the
	 * account. A member with thousands of topics takes longer than a page request may run.
	 *
	 * Apple requires deletion started in an app to complete, so it does not wait for the site owner. An erasure
	 * request filed any other way is left to the owner, as before.
	 *
	 * @param int $request_id The user_request post.
	 */
	public static function finish_account_deletion( $request_id ): void {
		$request_id = (int) $request_id;
		if ( self::member_to_delete( $request_id ) && ! Queue::async_once( self::FINISH_HOOK, array( $request_id, 0, 1 ) ) ) {
			self::finish_now( $request_id, 0, 1, INF ); // No scheduler accepts the job.
		}
	}

	/**
	 * One slice of a confirmed account deletion; queues the next one where it stopped.
	 *
	 * @since 2.2.2
	 *
	 * @param int $request_id The user_request post.
	 * @param int $eraser     Number of the eraser to continue with, in the order the filter gives them.
	 * @param int $page       1-based page of that eraser.
	 */
	public function run_finish_job( $request_id, $eraser = 0, $page = 1 ): void {
		$next = self::finish_now( (int) $request_id, (int) $eraser, max( 1, (int) $page ), Queue::now() + self::FINISH_SECONDS );
		if ( $next && ! Queue::async( self::FINISH_HOOK, $next ) ) {
			self::log_unfinished( (int) $request_id, 'the next slice could not be queued' );
		}
	}

	/**
	 * Run WordPress's erasers from a given point, then delete the account.
	 *
	 * If an eraser throws or never ends, the request stays confirmed and the owner finishes it from Tools > Erase
	 * Personal Data; the log says why.
	 *
	 * @param int   $request_id The user_request post.
	 * @param int   $eraser     Eraser to start with.
	 * @param int   $page       Page to start with.
	 * @param float $deadline   Queue::now() after which to stop.
	 * @return array{0:int,1:int,2:int}|null Arguments of the next slice, null when there is nothing left to queue.
	 */
	private static function finish_now( int $request_id, int $eraser, int $page, float $deadline ): ?array {
		$user = self::member_to_delete( $request_id );
		if ( ! $user ) {
			// A later slice lost the member, for example because another plugin's eraser changed their email.
			if ( ( $eraser > 0 || $page > 1 ) && 'request-confirmed' === get_post_status( $request_id ) ) {
				self::log_unfinished( $request_id, 'no member has its email address any more' );
			}
			return null;
		}

		$erasers = array_values( (array) apply_filters( 'wp_privacy_personal_data_erasers', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
		$count   = count( $erasers );
		for ( ; $eraser < $count; $eraser++, $page = 1 ) {
			if ( ! is_array( $erasers[ $eraser ] ) || ! is_callable( $erasers[ $eraser ]['callback'] ?? null ) ) {
				continue;
			}
			do {
				if ( Queue::now() >= $deadline ) {
					return array( $request_id, $eraser, $page );
				}
				if ( $page > self::FINISH_PAGE_CAP ) {
					self::log_unfinished( $request_id, "eraser {$eraser} did not finish" );
					return null;
				}
				try {
					$result = call_user_func( $erasers[ $eraser ]['callback'], $user->user_email, $page );
				} catch ( \Throwable $e ) {
					self::log_unfinished( $request_id, "eraser {$eraser} failed: " . $e->getMessage() );
					return null;
				}
				++$page;
			} while ( is_array( $result ) && empty( $result['done'] ) );
		}

		if ( ! self::delete_account( (int) $user->ID ) ) {
			self::log_unfinished( $request_id, 'WordPress did not delete the account' );
			return null;
		}
		if ( ! function_exists( '_wp_privacy_completed_request' ) ) {
			require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
		}
		_wp_privacy_completed_request( $request_id );
		return null;
	}

	/**
	 * The member a confirmed "Delete my account" request is about, or null when it must not finish on its own.
	 *
	 * @param int $request_id The user_request post.
	 */
	private static function member_to_delete( int $request_id ): ?\WP_User {
		$request = wp_get_user_request( $request_id );
		if ( ! $request || 'remove_personal_data' !== $request->action_name || 'request-confirmed' !== $request->status || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return null;
		}
		$user = get_user_by( 'email', $request->email );
		return $user && ! user_can( $user, 'manage_options' ) ? $user : null;
	}

	/**
	 * Say in the log that a member's account still exists, and where the owner finishes it.
	 *
	 * @param int    $request_id The user_request post.
	 * @param string $why        What stopped it.
	 */
	private static function log_unfinished( int $request_id, string $why ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( "[Jetonomy] Delete my account: request {$request_id} is not finished, {$why}. Finish it in Tools > Erase Personal Data." );
	}

	/**
	 * Delete a member's account and keep their uploaded media, reassigned to the "Deleted account" tombstone.
	 *
	 * Their community content is handled by the erase job the delete hooks queue. On multisite the member is removed
	 * from this site only, unless `jetonomy_delete_account_network_wide` says this community owns the network.
	 *
	 * @param int $user_id Member.
	 * @return bool Whether the account is gone.
	 */
	public static function delete_account( int $user_id ): bool {
		// Kept: wp_delete_user() would hard-delete every attachment the member owns, though their surviving,
		// anonymized posts still show those images.
		$attachment_ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'author'                 => $user_id,
				'post_status'            => 'any',
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$keep_media     = static fn( array $types ): array => array_values( array_diff( $types, array( 'attachment' ) ) );
		add_filter( 'post_types_to_delete_with_user', $keep_media );

		if ( is_multisite() ) {
			/**
			 * Whether account deletion should remove the member from the ENTIRE multisite network rather than just
			 * the current site. Default false: a shared network account is not this site's to fully delete.
			 *
			 * @since 1.7.1
			 * @param bool $network_wide Default false.
			 * @param int  $user_id      Account being deleted.
			 */
			if ( (bool) apply_filters( 'jetonomy_delete_account_network_wide', false, $user_id ) ) {
				if ( ! function_exists( 'wpmu_delete_user' ) ) {
					require_once ABSPATH . 'wp-admin/includes/ms.php';
				}
				$deleted = (bool) wpmu_delete_user( $user_id );
			} else {
				$deleted = ! is_wp_error( remove_user_from_blog( $user_id, get_current_blog_id() ) );
			}
		} else {
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			$deleted = (bool) wp_delete_user( $user_id );
		}
		remove_filter( 'post_types_to_delete_with_user', $keep_media );

		if ( $deleted && $attachment_ids ) {
			global $wpdb;
			$ids          = array_map( 'absint', $attachment_ids );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = 0 WHERE ID IN ({$placeholders})", ...$ids ) );
			foreach ( $ids as $id ) {
				clean_post_cache( $id );
			}
		}
		return $deleted;
	}

	/**
	 * Suggested text for Settings > Privacy > Policy Guide, so a site owner
	 * declaring cookies has the plugin's own answer instead of guessing.
	 */
	public function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p class="privacy-policy-tutorial">' . esc_html( sprintf( /* translators: %s: the singular Topic label, lowercase. */ __( 'Jetonomy sets no cookies on community pages. It counts %s views with the storage described below.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ) ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'jetonomy' ) . '</strong> '
			. esc_html( sprintf( /* translators: 1: the singular Topic label, lowercase. */ __( 'When you open a discussion %1$s in our community, your browser notes the %1$s ID in session storage, which is cleared when you close the tab, so reloading the %1$s does not count as a new view. To stop a view from being counted twice, our server also keeps a one-way hash of your IP address and the %1$s ID for 30 minutes. Neither is used for tracking or advertising.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ) )
			. '</p><p>'
			. esc_html( sprintf( /* translators: 1: the plural Topic label, lowercase, 2: the plural Reply label, lowercase. */ __( 'If you have an account, the %1$s, %2$s, votes, reactions, follows and profile details you add to the community are stored with your account. You can request an export or erasure of this data.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ) )
			. '</p>';
		wp_add_privacy_policy_content( 'Jetonomy', wp_kses_post( $content ) );
	}

	/**
	 * Hand every space owned by a departing user to the site admin.
	 *
	 * Without this, deleting a member's WP account strands their space: `spaces` is
	 * anonymized (author_id -> 0) while `space_members` is purged, and space privilege
	 * comes from `space_members.role`, not `spaces.author_id`. If the departing owner was
	 * the only space admin, the space keeps running but nobody can manage it.
	 *
	 * The successor is deliberately simple (decision, Varun 2026-08-17): the
	 * lowest-id site administrator. On the overwhelming majority of installs the
	 * site admin created the spaces anyway, and a precedence chain through space
	 * admins then moderators buys complexity nobody asked for.
	 *
	 * The space is ARCHIVED rather than deleted or hidden. Deleting would
	 * destroy other members' topics and replies over one person's departure,
	 * which contradicts the plugin's own account-deletion policy. Hidden was
	 * rejected because `Space::validate_visibility_join_policy()` requires a
	 * hidden space to be `invite`-only, silently changing who can join. Archiving
	 * parks the space for the new owner to decide on, touching neither
	 * visibility nor membership.
	 *
	 * Reached from delete_user, remove_user_from_blog and wpmu_delete_user, and
	 * from `jetonomy_purge_orphan_user`, so spaces stranded before this existed
	 * are repaired by the backfill through the same body.
	 *
	 * @param int $user_id The departing user.
	 */
	private function transfer_spaces_to_site_admin( int $user_id ): void {
		global $wpdb;

		$spaces_table = table( 'spaces' );
		$space_ids    = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$spaces_table} WHERE author_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		if ( ! $space_ids ) {
			return;
		}

		foreach ( $space_ids as $space_id ) {
			$space_id = (int) $space_id;

			// A space is only STRANDED if the leaver was its last admin. If
			// another space admin survives, the space is still fully manageable
			// by them and nothing needs rescuing - archiving it would take a
			// healthy space read-only for its whole membership because one
			// unrelated member closed their account.
			// Hand over attribution, leave the space running.
			// Same successor rule the explicit delete flow uses, so the two
			// cannot disagree about who inherits a space. Only step 1 of it
			// here: whether a space admin survives decides archive vs keep,
			// and a site administrator who is also a space admin is exactly
			// such a survivor.
			$heir = \Jetonomy\Models\Space::surviving_admin( $space_id, $user_id );

			if ( $heir ) {
				// NOT archived: another admin is still running this space, so
				// nothing is stranded and it keeps working.
				self::hand_over_or_assign( $space_id, $heir, false );
				continue;
			}

			// Genuinely stranded: no admin remains. Fall back to the site admin
			// and park the space, so an owner decides what happens to it rather
			// than it quietly running with nobody able to manage it.
			$successor = \Jetonomy\Models\Space::fallback_owner( $user_id, $space_id );
			if ( ! $successor ) {
				// No other administrator exists at all. Leave author_id alone
				// rather than point it at nobody - a wrong owner is worse than a
				// stale one, and the backfill retries once an admin exists.
				continue;
			}

			// Archived, because nobody is left running it - an owner should
			// decide what happens to it rather than it quietly continuing with
			// no one able to manage it. hand_over() writes BOTH author_id and
			// the admin row; attribution without the row leaves it unmanageable.
			self::hand_over_or_assign( $space_id, $successor, true );
		}
	}

	/**
	 * Hand a leaver's space over; if the hand-over is refused, still record the
	 * new owner.
	 *
	 * The hand-over adds the successor as a space admin first, and a join veto (a
	 * seat limit, a membership rule) makes it give up before changing the
	 * owner. The leaver's id is about to be cleared, so giving up would leave
	 * the space with no owner at all; the successor is a surviving space admin
	 * or a site administrator, who can manage it either way.
	 *
	 * @param int  $space_id  Space ID.
	 * @param int  $successor New owner.
	 * @param bool $archive   Archive the space (nobody is left running it).
	 */
	private static function hand_over_or_assign( int $space_id, int $successor, bool $archive ): void {
		$handed = \Jetonomy\Models\Space::hand_over( $space_id, $successor, $archive );
		// A plugin that owns the space's status (BuddyNext, for a forum linked to a Space) can refuse the archive. The
		// archive is only a safeguard: the space must still end up with a manager, so hand it over without it.
		if ( $archive && is_wp_error( $handed ) && 'jetonomy_transfer_noop' !== $handed->get_error_code() ) {
			$handed = \Jetonomy\Models\Space::hand_over( $space_id, $successor, false );
		}
		if ( is_wp_error( $handed ) && 'jetonomy_transfer_noop' !== $handed->get_error_code() ) {
			// The owner and the archive are written separately, so a refused archive cannot block the owner.
			\Jetonomy\Models\Space::update( $space_id, array( 'author_id' => $successor ) );
			if ( $archive ) {
				\Jetonomy\Models\Space::update( $space_id, array( 'status' => 'archived' ) );
			}
		}
	}

	/**
	 * Every (table, column) free can leave a user id in, derived from the same
	 * constants the erase and delete paths use.
	 *
	 * Derived, never hand-listed: a hand-written copy of these tables is how
	 * `ai_log` came to be missing from the purge in the first place — one list
	 * grew, its twin didn't. {@see Privacy_Backfill} scans whatever the live
	 * purge lists say, so a table added below is swept with no edit anywhere
	 * else.
	 *
	 * @return array<int,array{table:string,column:string,where:string}>
	 */
	public static function orphan_columns(): array {
		$columns = array();

		foreach ( self::ANON_TABLES as $t ) {
			$columns[] = array(
				'table'  => table( $t ),
				'column' => 'author_id',
				'where'  => '',
			);
		}
		foreach ( self::PURGE_TABLES as [ $t, $col ] ) {
			$columns[] = array(
				'table'  => table( $t ),
				'column' => $col,
				'where'  => '',
			);
		}
		foreach ( self::NULLIFY_TABLES as [ $t, $col ] ) {
			$columns[] = array(
				'table'  => table( $t ),
				'column' => $col,
				'where'  => '',
			);
		}

		// blocked_users carries a SECOND user axis: PURGE_TABLES covers the
		// leaver's own block list (blocker_id), while on_user_delete() also
		// clears other members' blocks pointing AT them (blocked_id). Both are
		// orphanable, so both are scanned.
		$columns[] = array(
			'table'  => table( 'blocked_users' ),
			'column' => 'blocked_id',
			'where'  => '',
		);

		return $columns;
	}

	public function register_exporters( array $exporters ): array {
		$exporters['jetonomy-profile'] = array(
			'exporter_friendly_name' => __( 'Jetonomy Profile', 'jetonomy' ),
			'callback'               => array( $this, 'export_profile' ),
		);
		$exporters['jetonomy-posts']   = array(
			'exporter_friendly_name' => __( 'Jetonomy Posts', 'jetonomy' ),
			'callback'               => array( $this, 'export_posts' ),
		);
		$exporters['jetonomy-replies'] = array(
			'exporter_friendly_name' => sprintf( /* translators: %s: the plural Reply label. */ __( 'Jetonomy %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true ) ),
			'callback'               => array( $this, 'export_replies' ),
		);
		// Personal data that is erased is exported too (GDPR export completeness).
		// All paginated via the shared export_table() helper.
		$exporters['jetonomy-bookmarks']     = array(
			'exporter_friendly_name' => __( 'Jetonomy Bookmarks', 'jetonomy' ),
			'callback'               => array( $this, 'export_bookmarks' ),
		);
		$exporters['jetonomy-votes']         = array(
			'exporter_friendly_name' => __( 'Jetonomy Votes', 'jetonomy' ),
			'callback'               => array( $this, 'export_votes' ),
		);
		$exporters['jetonomy-subscriptions'] = array(
			'exporter_friendly_name' => __( 'Jetonomy Subscriptions', 'jetonomy' ),
			'callback'               => array( $this, 'export_subscriptions' ),
		);
		$exporters['jetonomy-notifications'] = array(
			'exporter_friendly_name' => __( 'Jetonomy Notifications', 'jetonomy' ),
			'callback'               => array( $this, 'export_notifications' ),
		);
		$exporters['jetonomy-activity']      = array(
			'exporter_friendly_name' => __( 'Jetonomy Activity Log', 'jetonomy' ),
			'callback'               => array( $this, 'export_activity' ),
		);
		$exporters['jetonomy-blocks']        = array(
			'exporter_friendly_name' => __( 'Jetonomy Blocked Users', 'jetonomy' ),
			'callback'               => array( $this, 'export_blocks' ),
		);
		return $exporters;
	}

	/**
	 * Shared paginated exporter. WP re-invokes with an incrementing $page until
	 * done=true, so a heavy user exports in bounded chunks (no giant query).
	 *
	 * @param string                $email     Subject email.
	 * @param int                   $page      1-based page.
	 * @param string                $group_id  WP exporter group id.
	 * @param string                $label     Group label.
	 * @param string                $table_key Model table key.
	 * @param string                $user_col  User-id column on the table.
	 * @param array<string, string> $fields    column => human label.
	 * @return array{data: array, done: bool}
	 */
	private function export_table( string $email, int $page, string $group_id, string $label, string $table_key, string $user_col, array $fields, string $key_col = 'id' ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		global $wpdb;
		$limit    = 100;
		$offset   = jetonomy_page_offset( $page, $limit );
		$key_col  = sanitize_key( $key_col );
		$user_col = sanitize_key( $user_col );
		// $key_col drives pagination + the item id ('id' for most tables; some
		// like jt_bookmarks have a composite PK and no single id column).
		$cols = implode( ', ', array_unique( array_map( 'sanitize_key', array_merge( array( $key_col ), array_keys( $fields ) ) ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ' . $cols . ' FROM ' . table( $table_key ) . ' WHERE ' . $user_col . ' = %d ORDER BY ' . $key_col . ' ASC LIMIT %d OFFSET %d',
				$user->ID,
				$limit,
				$offset
			)
		);

		$data = array();
		foreach ( (array) $rows as $row ) {
			$items = array();
			foreach ( $fields as $col => $lbl ) {
				$items[] = array(
					'name'  => $lbl,
					'value' => (string) ( $row->$col ?? '' ),
				);
			}
			$data[] = array(
				'group_id'    => $group_id,
				'group_label' => $label,
				'item_id'     => $group_id . '-' . (string) ( $row->$key_col ?? '' ),
				'data'        => $items,
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < $limit,
		);
	}

	public function export_bookmarks( string $email, int $page = 1 ): array {
		return $this->export_table(
			$email,
			$page,
			'jetonomy-bookmarks',
			__( 'Jetonomy Bookmarks', 'jetonomy' ),
			'bookmarks',
			'user_id',
			array(
				'post_id'    => __( 'Post ID', 'jetonomy' ),
				'created_at' => __( 'Bookmarked At', 'jetonomy' ),
			),
			'post_id'
		);
	}

	public function export_votes( string $email, int $page = 1 ): array {
		return $this->export_table(
			$email,
			$page,
			'jetonomy-votes',
			__( 'Jetonomy Votes', 'jetonomy' ),
			'votes',
			'user_id',
			array(
				'object_id'  => __( 'On (object ID)', 'jetonomy' ),
				'value'      => __( 'Vote', 'jetonomy' ),
				'created_at' => __( 'Voted At', 'jetonomy' ),
			)
		);
	}

	public function export_subscriptions( string $email, int $page = 1 ): array {
		return $this->export_table(
			$email,
			$page,
			'jetonomy-subscriptions',
			__( 'Jetonomy Subscriptions', 'jetonomy' ),
			'subscriptions',
			'user_id',
			array(
				'object_id'  => __( 'Subscribed To (object ID)', 'jetonomy' ),
				'created_at' => __( 'Since', 'jetonomy' ),
			)
		);
	}

	public function export_notifications( string $email, int $page = 1 ): array {
		return $this->export_table(
			$email,
			$page,
			'jetonomy-notifications',
			__( 'Jetonomy Notifications', 'jetonomy' ),
			'notifications',
			'user_id',
			array(
				'type'       => __( 'Type', 'jetonomy' ),
				'message'    => __( 'Message', 'jetonomy' ),
				'created_at' => __( 'Received', 'jetonomy' ),
			)
		);
	}

	public function export_activity( string $email, int $page = 1 ): array {
		return $this->export_table(
			$email,
			$page,
			'jetonomy-activity',
			__( 'Jetonomy Activity Log', 'jetonomy' ),
			'activity_log',
			'user_id',
			array(
				'action'      => __( 'Action', 'jetonomy' ),
				'object_type' => __( 'Object Type', 'jetonomy' ),
				'object_id'   => __( 'Object ID', 'jetonomy' ),
				'created_at'  => __( 'At', 'jetonomy' ),
			)
		);
	}

	public function export_blocks( string $email, int $page = 1 ): array {
		return $this->export_table(
			$email,
			$page,
			'jetonomy-blocks',
			__( 'Jetonomy Blocked Users', 'jetonomy' ),
			'blocked_users',
			'blocker_id',
			array(
				'blocked_id' => __( 'Blocked User ID', 'jetonomy' ),
				'created_at' => __( 'Blocked At', 'jetonomy' ),
			),
			'blocked_id'
		);
	}

	public function register_erasers( array $erasers ): array {
		$erasers['jetonomy'] = array(
			'eraser_friendly_name' => __( 'Jetonomy Data', 'jetonomy' ),
			'callback'             => array( $this, 'erase_data' ),
		);
		return $erasers;
	}

	public function export_profile( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		global $wpdb;
		$profile = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . table( 'user_profiles' ) . ' WHERE user_id = %d',
				$user->ID
			)
		);

		$data = array();
		if ( $profile ) {
			$data[] = array(
				'group_id'    => 'jetonomy-profile',
				'group_label' => __( 'Jetonomy Profile', 'jetonomy' ),
				'item_id'     => 'profile-' . $user->ID,
				'data'        => array(
					array(
						'name'  => __( 'Display Name', 'jetonomy' ),
						// Read WP's canonical display_name from wp_users (the
						// authoritative source) rather than the jt_user_profiles
						// copy, which can be stale.
						'value' => (string) $user->display_name,
					),
					array(
						'name'  => __( 'Bio', 'jetonomy' ),
						// The bio lives in the WordPress profile description since 2.0.2.
						'value' => \Jetonomy\plain_text( (string) get_user_meta( (int) $user->ID, 'description', true ) ),
					),
					array(
						'name'  => __( 'Trust Level', 'jetonomy' ),
						'value' => (string) $profile->trust_level,
					),
					array(
						'name'  => __( 'Reputation', 'jetonomy' ),
						'value' => (string) $profile->reputation,
					),
					array(
						'name'  => __( 'Post Count', 'jetonomy' ),
						'value' => (string) $profile->post_count,
					),
					array(
						'name'  => sprintf( /* translators: %s: the singular Reply label. */ __( '%s Count', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
						'value' => (string) $profile->reply_count,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	public function export_posts( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		global $wpdb;
		$limit  = 100;
		$offset = jetonomy_page_offset( $page, $limit );

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, title, content, created_at FROM ' . table( 'posts' ) . ' WHERE author_id = %d ORDER BY id LIMIT %d OFFSET %d',
				$user->ID,
				$limit,
				$offset
			)
		);

		$data = array();
		foreach ( $posts as $post ) {
			$data[] = array(
				'group_id'    => 'jetonomy-posts',
				'group_label' => __( 'Jetonomy Posts', 'jetonomy' ),
				'item_id'     => 'post-' . $post->id,
				'data'        => array(
					array(
						'name'  => __( 'Title', 'jetonomy' ),
						'value' => $post->title,
					),
					array(
						'name'  => __( 'Content', 'jetonomy' ),
						'value' => $post->content,
					),
					array(
						'name'  => __( 'Date', 'jetonomy' ),
						'value' => $post->created_at,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $posts ) < $limit,
		);
	}

	public function export_replies( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		global $wpdb;
		$limit  = 100;
		$offset = jetonomy_page_offset( $page, $limit );

		$replies = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, content, created_at FROM ' . table( 'replies' ) . ' WHERE author_id = %d ORDER BY id LIMIT %d OFFSET %d',
				$user->ID,
				$limit,
				$offset
			)
		);

		$data = array();
		foreach ( $replies as $reply ) {
			$data[] = array(
				'group_id'    => 'jetonomy-replies',
				'group_label' => sprintf( /* translators: %s: the plural Reply label. */ __( 'Jetonomy %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true ) ),
				'item_id'     => 'reply-' . $reply->id,
				'data'        => array(
					array(
						'name'  => __( 'Content', 'jetonomy' ),
						'value' => $reply->content,
					),
					array(
						'name'  => __( 'Date', 'jetonomy' ),
						'value' => $reply->created_at,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $replies ) < $limit,
		);
	}

	/** Authored tables anonymized (author_id -> 0) on both erase + user delete. */
	private const ANON_TABLES = array( 'posts', 'replies', 'revisions', 'spaces' );

	/**
	 * Personal-data tables purged on both the GDPR erase and the WP user-delete
	 * path — a single [ table, user_column ] list so the two can never drift.
	 */
	private const PURGE_TABLES = array(
		array( 'user_profiles', 'user_id' ),
		array( 'notifications', 'user_id' ),
		array( 'subscriptions', 'user_id' ),
		array( 'read_status', 'user_id' ),
		array( 'space_members', 'user_id' ),
		array( 'votes', 'user_id' ),
		array( 'activity_log', 'user_id' ),
		array( 'restrictions', 'user_id' ),
		array( 'flags', 'reporter_id' ),
		array( 'join_requests', 'user_id' ),
		array( 'bookmarks', 'user_id' ),
		array( 'blocked_users', 'blocker_id' ),
	);

	/**
	 * Stale creator/actor-pointer columns nullified (set to 0) on BOTH the
	 * GDPR erase and the WP user-delete path — one list so the two can never
	 * drift, same precedent as ANON_TABLES / PURGE_TABLES. These columns
	 * record "who did this TO something" rather than authorship, so they
	 * were left as orphans by both paths until 1.7.1: a deleted member
	 * stayed wired into OTHER members' rows forever. Worst case —
	 * jt_notifications.actor_id — kept the leaver as the visible actor on
	 * other members' notifications indefinitely.
	 */
	private const NULLIFY_TABLES = array(
		array( 'posts', 'last_reply_by' ),
		array( 'posts', 'edited_by' ),
		array( 'replies', 'edited_by' ),
		array( 'notifications', 'actor_id' ),
		array( 'restrictions', 'issued_by' ),
		array( 'flags', 'resolved_by' ),
		array( 'join_requests', 'reviewed_by' ),
		array( 'invite_links', 'created_by' ),
	);

	public function erase_data( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'items_removed'  => 0,
				'items_retained' => 0,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$uid = $user->ID;
		if ( 1 === $page ) {
			// Spaces go to their successor first, the same rule as account
			// deletion, or the erase strands them with no admin.
			$this->transfer_spaces_to_site_admin( $uid );
		}

		$pass    = $this->erase_pass( $uid, $page, false );
		$removed = $pass['removed'];

		// Drained once a full pass touched nothing.
		$done = ( 0 === $pass['work'] );
		if ( $done ) {
			$this->finish_erase( $uid, false );
		}
		$deleted = $done && self::deletes_content( $uid );

		return array(
			'items_removed'  => $removed,
			'items_retained' => 0,
			'messages'       => $done ? array( sprintf( $deleted ? /* translators: 1: the plural Topic label, 2: the plural Reply label, lowercase. */ __( 'Jetonomy: %1$s and %2$s deleted. Personal data deleted.', 'jetonomy' ) : /* translators: 1: the plural Topic label, 2: the plural Reply label, lowercase. */ __( 'Jetonomy: %1$s and %2$s anonymized. Personal data deleted.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ) ) : array(),
			'done'           => $done,
		);
	}

	/**
	 * Erase the member's topics and replies instead of anonymising them: the owner's choice (Settings > General), and
	 * always for a member who asked to delete their own account (owner, 2026-12-28: Apple 5.1.1(v) expects a member's
	 * content to go with the account they delete). With no member, only the owner's choice.
	 *
	 * @param int $uid The member being erased, or 0.
	 */
	private static function deletes_content( int $uid = 0 ): bool {
		return ! empty( get_option( 'jetonomy_settings', array() )['erase_content_on_delete'] ) || ( $uid > 0 && self::asked_to_delete_account( $uid ) );
	}

	/**
	 * True while the member has a confirmed "Delete my account" request (filed by request_account_deletion()). Only a
	 * confirmed one: the email link is the member's consent, and a pending request must not change what another delete
	 * path does to their content.
	 *
	 * @param int $uid The member.
	 */
	private static function asked_to_delete_account( int $uid ): bool {
		$user = get_userdata( $uid );
		if ( ! $user || '' === (string) $user->user_email ) {
			return false;
		}
		$confirmed = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $user->user_email,
				'post_status'    => array( 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		);
		foreach ( $confirmed as $request_id ) {
			$request = wp_get_user_request( (int) $request_id );
			if ( $request && 'remove_personal_data' === $request->action_name && 'request-confirmed' === $request->status && ! empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Anonymize up to $limit authored rows in one table; returns rows affected. */
	private function batch_anonymize_author( string $table_key, int $uid, int $limit ): int {
		global $wpdb;
		// Topic rows are object-cached (Post::find); without the bust a persistent cache keeps showing the old author.
		$post_ids = 'posts' === $table_key ? Models\Post::ids_by_author( $uid, $limit, true ) : array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$n = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . table( $table_key ) . ' SET author_id = 0 WHERE author_id = %d ORDER BY id LIMIT %d',
				$uid,
				$limit
			)
		);
		array_map( array( Models\Post::class, 'bust_cache' ), $post_ids );
		return $n;
	}

	/** Delete up to $limit of a user's rows from one table; returns rows deleted. */
	private function batch_delete( string $table_key, string $user_col, int $uid, int $limit ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . table( $table_key ) . " WHERE {$user_col} = %d LIMIT %d",
				$uid,
				$limit
			)
		);
	}

	/** Nullify (set to 0) up to $limit rows in one table/column; returns rows affected. */
	private function batch_nullify( string $table_key, string $col, int $uid, int $limit ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . table( $table_key ) . " SET {$col} = 0 WHERE {$col} = %d LIMIT %d",
				$uid,
				$limit
			)
		);
	}

	/** Distinct (object_type, object_id) rows a user voted on. */
	private function collect_vote_objects( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT DISTINCT object_type, object_id FROM ' . table( 'votes' ) . ' WHERE user_id = %d', $user_id )
		);
	}

	/** Space ids a user is a member of. */
	private function collect_member_spaces( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare( 'SELECT space_id FROM ' . table( 'space_members' ) . ' WHERE user_id = %d', $user_id )
			)
		);
	}

	/**
	 * Recompute vote_score (posts + replies) and member_count (spaces) for the
	 * rows a user's now-deleted votes / memberships touched. Set-based, bounded
	 * to the captured ids — no per-row loop.
	 *
	 * @param object[] $vote_objects Rows from collect_vote_objects().
	 * @param int[]    $space_ids    Space ids from collect_member_spaces().
	 */
	private function recompute_counters_after_purge( array $vote_objects, array $space_ids ): void {
		global $wpdb;

		$post_ids  = array();
		$reply_ids = array();
		foreach ( $vote_objects as $vo ) {
			if ( 'reply' === ( $vo->object_type ?? 'post' ) ) {
				$reply_ids[] = (int) $vo->object_id;
			} else {
				$post_ids[] = (int) $vo->object_id;
			}
		}
		$this->recompute_vote_score( table( 'posts' ), 'post', $post_ids );
		$this->recompute_vote_score( table( 'replies' ), 'reply', $reply_ids );

		$space_ids = array_values( array_unique( array_filter( array_map( 'intval', $space_ids ) ) ) );
		if ( $space_ids ) {
			$sp = table( 'spaces' );
			$sm = table( 'space_members' );
			$in = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "UPDATE {$sp} SET member_count = ( SELECT COUNT(*) FROM {$sm} sm WHERE sm.space_id = {$sp}.id ) WHERE id IN ({$in})", $space_ids ) );

			// A set-based UPDATE cannot name the rows it touched, so it busts no
			// cache on its own (Caching Standard §4d) — and member_count is served
			// from space:{id}. This path is member-triggered (GDPR erase / user
			// delete), so a stale count would be visible on any persistent-cache
			// site. We DO know the ids, so bust each. (Row change only, id key.)
			foreach ( $space_ids as $sid ) {
				\Jetonomy\Models\Space::bust_cache( (int) $sid );
				// The purge also deleted this user's space_members rows. If they
				// held admin/moderator, the "Managed by" sidebar card served the
				// deleted user from priv_members_{sid} for up to its TTL
				\Jetonomy\Models\SpaceMember::bust_privileged_cache( (int) $sid );
			}
		}
	}

	/** Recompute vote_score for a set of post/reply ids from the surviving votes. */
	private function recompute_vote_score( string $target_table, string $object_type, array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return;
		}
		global $wpdb;
		$in = implode( ',', $ids );
		$vt = table( 'votes' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$target_table} t SET t.vote_score = ( SELECT COALESCE(SUM(v.value),0) FROM {$vt} v WHERE v.object_type = %s AND v.object_id = t.id ) WHERE t.id IN ({$in})",
				$object_type
			)
		);
	}

	/**
	 * One bounded slice of a member's erase, shared by the GDPR eraser and the account-delete job so the two never drift.
	 *
	 * Page 1 captures the vote and membership targets for the counter recompute (a durable option: a transient can be
	 * evicted under memory pressure and silently skip the recompute); each page then anonymizes authored content,
	 * deletes personal rows and nullifies actor pointers, at most `jetonomy_erase_batch_size` rows per table.
	 * `$account_deleted` also runs the extension slice (`jetonomy_erase_user_pass`): Free never names a Pro table.
	 *
	 * @param int  $uid             The member.
	 * @param int  $page            1-based page; 1 captures the recompute state.
	 * @param bool $account_deleted True from the account-delete job, false from the GDPR eraser.
	 * @return array{work:int,removed:int} Rows touched, and rows deleted; work 0 means drained.
	 */
	private function erase_pass( int $uid, int $page, bool $account_deleted ): array {
		/**
		 * Filters the number of rows the personal-data eraser removes per request.
		 *
		 * @since 1.6.0
		 *
		 * @param int $batch_size Rows per batch. Default 1000.
		 * @return int Rows per batch.
		 */
		$batch   = max( 1, (int) apply_filters( 'jetonomy_erase_batch_size', 1000 ) );
		$work    = 0;
		$removed = 0;

		if ( 1 === $page ) {
			update_option(
				'jetonomy_erase_' . $uid,
				array(
					'votes'  => $this->collect_vote_objects( $uid ),
					'spaces' => $this->collect_member_spaces( $uid ),
				),
				false
			);
		}

		// The owner's opt-in (Settings > General): delete the topics and replies instead of keeping them anonymised.
		// Through the models, so counters, dependents and jetonomy_after_delete_* run; bounded like every other table.
		// A topic goes with the replies under it (the existing topic-delete rule), then the member's remaining replies.
		$deleting = self::deletes_content( $uid );
		if ( $deleting ) {
			foreach ( Models\Post::ids_by_author( $uid, $batch, true ) as $id ) {
				$gone     = true === Models\Post::delete( $id ) ? 1 : 0;
				$work    += $gone;
				$removed += $gone;
			}
			foreach ( Models\Reply::ids_by_author( $uid, $batch, true ) as $id ) {
				$gone     = true === Models\Reply::delete( $id ) ? 1 : 0;
				$work    += $gone;
				$removed += $gone;
			}
		}

		// Anonymize authored content (kept: threads and the denormalized counters stay intact), bounded per table.
		foreach ( self::ANON_TABLES as $authored ) {
			if ( $deleting && in_array( $authored, array( 'posts', 'replies' ), true ) ) {
				continue; // Deleted above: anonymising first would strand the rest as "Deleted account" rows no later slice finds.
			}
			if ( 'spaces' === $authored ) {
				continue; // Ownership is handed over, never blanked: any still owned found no successor.
			}
			$work += $this->batch_anonymize_author( $authored, $uid, $batch );
		}
		// The files on that content follow it: kept, uploader cleared.
		$work += Models\Attachment::anonymize_uploader( $uid, $batch );

		// Delete personal data, bounded per table (shared list - see PURGE_TABLES).
		foreach ( self::PURGE_TABLES as [ $table_key, $user_col ] ) {
			$n        = $this->batch_delete( $table_key, $user_col, $uid, $batch );
			$work    += $n;
			$removed += $n;
		}

		// blocked_users also has a `blocked_id` axis: other members' blocks pointing AT this account.
		if ( $account_deleted ) {
			$n        = $this->batch_delete( 'blocked_users', 'blocked_id', $uid, $batch );
			$work    += $n;
			$removed += $n;
		}

		// Nullify stale creator/actor pointers (shared list - see NULLIFY_TABLES). Updates, not deletions.
		foreach ( self::NULLIFY_TABLES as [ $table_key, $col ] ) {
			$work += $this->batch_nullify( $table_key, $col, $uid, $batch );
		}

		if ( $account_deleted ) {
			/**
			 * Filter the rows an extension erased for a departing member in this slice.
			 *
			 * Free names none of Pro's tables: Jetonomy Pro and any add-on holding member data erase a bounded slice
			 * (at most `$batch` rows per table) and add the rows they touched to `$work`. The job repeats until a whole
			 * slice touches nothing, so a member with a million reactions is erased over many short runs, not one request.
			 * Page 1 is the place to capture anything a final recompute needs; `jetonomy_user_erased` fires once at the end.
			 *
			 * @since 2.2.0
			 *
			 * @param int $work  Rows touched so far in this slice.
			 * @param int $uid   The departing member.
			 * @param int $batch Row cap per table for this slice.
			 * @param int $page  1-based slice number.
			 */
			$work = (int) apply_filters( 'jetonomy_erase_user_pass', $work, $uid, $batch, $page );
		}

		return array(
			'work'    => $work,
			'removed' => $removed,
		);
	}

	/**
	 * Close an erase: recompute the counters the deleted votes and memberships touched, once, from the page-1 capture.
	 *
	 * @param int  $uid             The member.
	 * @param bool $account_deleted Whether the account is going away (also clears the cached user row and tells extensions).
	 */
	private function finish_erase( int $uid, bool $account_deleted ): void {
		$state_key = 'jetonomy_erase_' . $uid;
		$state     = get_option( $state_key );
		if ( is_array( $state ) ) {
			$this->recompute_counters_after_purge( (array) ( $state['votes'] ?? array() ), (array) ( $state['spaces'] ?? array() ) );
		}
		delete_option( $state_key );

		if ( $account_deleted ) {
			// Base_Controller::batch_load_users() caches the wp_users row for 300s under this key.
			Cache::delete( "user:{$uid}" );

			/**
			 * Fires once after a departing member's community data was erased on this site.
			 *
			 * @since 2.2.0
			 *
			 * @param int $uid The member (the account may already be gone).
			 */
			do_action( 'jetonomy_user_erased', $uid );
		}
	}

	/**
	 * Hook target for delete_user, remove_user_from_blog and wpmu_delete_user: hand the erase to a cursor job.
	 *
	 * Spaces the member owned change hands now (bounded by spaces owned, and they must have an owner the moment the
	 * account goes). Everything else is a Queue job keyed on the user id and blog id, one slice per run, so a member with
	 * a hundred thousand rows never holds a request. Queued once per user and site even when core fires two of the hooks
	 * for one removal. If no scheduler accepts the job the erase runs here, as it did before the job existed.
	 *
	 * @param int $user_id The departing user.
	 */
	public function queue_user_erase( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$this->transfer_spaces_to_site_admin( $user_id );

		// Must happen before core runs on: wp_delete_user() fires `delete_user` first and then deletes the member's
		// media-library posts, so a file still shown on a kept topic has to lose its uploader NOW, not in the job.
		$guard = 200;
		while ( $guard-- > 0 && Models\Attachment::anonymize_uploader( $user_id, 500 ) > 0 ) {
			continue;
		}

		$args = array( $user_id, get_current_blog_id(), 1 );
		if ( Queue::async_once( self::ERASE_HOOK, $args ) ) {
			return;
		}
		$this->purge_now( $user_id );
	}

	/**
	 * Run one slice of a departing member's erase and queue the next while rows remain.
	 *
	 * @param int $user_id The departing user.
	 * @param int $blog_id Site the member left (a job queued inside switch_to_blog() may run on another site's request).
	 * @param int $page    1-based slice number.
	 */
	public function run_erase_job( int $user_id, int $blog_id = 0, int $page = 1 ): void {
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		try {
			$pass = $this->erase_pass( $user_id, max( 1, $page ), true );
			if ( $pass['work'] > 0 ) {
				// A copy of this slice that is running now does not block the next one (Queue::at() unique rule).
				Queue::async( self::ERASE_HOOK, array( $user_id, get_current_blog_id(), max( 1, $page ) + 1 ) );
			} else {
				$this->finish_erase( $user_id, true );
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The whole erase in this request: every slice, then the close. For the CLI orphan sweep and for a site where no
	 * scheduler accepts the job.
	 *
	 * @param int $user_id The departing user.
	 */
	private function purge_now( int $user_id ): void {
		// A hundred thousand rows at a thousand a slice is a hundred slices; the cap only stops a runaway loop.
		for ( $page = 1; $page <= 10000; $page++ ) {
			if ( 0 === $this->erase_pass( $user_id, $page, true )['work'] ) {
				break;
			}
		}
		$this->finish_erase( $user_id, true );
	}

	/**
	 * Erase a departing member's community data now, in this request (Privacy_Backfill's per-orphan action).
	 *
	 * @param int $user_id The user.
	 */
	public function on_user_delete( int $user_id ): void {
		$this->transfer_spaces_to_site_admin( $user_id );
		$this->purge_now( $user_id );
	}

	/**
	 * Tell the admin, on core's Delete Users screen, what happens to community data.
	 *
	 * @param \WP_User   $current_user The admin.
	 * @param int[]|null $user_ids     The users being deleted.
	 */
	public function render_delete_screen_note( $current_user, $user_ids = null ): void {
		unset( $current_user, $user_ids );
		?>
		<div class="jetonomy-delete-note">
			<p><strong><?php esc_html_e( 'Jetonomy community data', 'jetonomy' ); ?></strong></p>
			<p>
				<?php
				$keep = ! self::deletes_content();
				echo esc_html(
					sprintf(
						/* translators: 1: plural Topic label, lowercase. 2: plural Reply label, lowercase. 3: plural Space label, lowercase. 4: singular Topic label, lowercase. */
						$keep ? __( 'Their %1$s and %2$s stay and show as "Deleted account". Votes, follows, bookmarks, notifications, memberships and profile are erased in the background, so a large account may take a few minutes. A %3$s they own passes to another admin and is archived if nobody is left to run it.', 'jetonomy' ) : __( 'Their %1$s and %2$s are deleted, with the %2$s under a deleted %4$s, and so are their votes, follows, bookmarks, notifications, memberships and profile, in the background, so a large account may take a few minutes. A %3$s they own passes to another admin and is archived if nobody is left to run it.', 'jetonomy' ),
						\Jetonomy\jetonomy_label( 'topic', true, true ),
						\Jetonomy\jetonomy_label( 'reply', true, true ),
						\Jetonomy\space_label( false, true ),
						\Jetonomy\jetonomy_label( 'topic', false, true )
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}
