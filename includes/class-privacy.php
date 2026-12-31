<?php
/**
 * Privacy and data export handler.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

class Privacy {

	/** Cursor job that deletes or erases one member's community data, a page per run. Args: user id, blog id. */
	public const ERASE_HOOK = 'jetonomy_erase_user';

	/** Marks an erasure request a member filed with "Delete my account"; only these wait, then finish on their own. */
	public const APP_DELETE_FLAG = 'jetonomy_delete_account';

	/** Per-site user option: UTC time the paused account starts being deleted. Set while the account is paused. */
	public const PAUSE_OPTION = 'jetonomy_delete_after';

	/** Request data key holding the member's user id, so the request is matched by id, not by an email that can change. */
	public const REQUEST_USER_KEY = 'jetonomy_user_id';

	/** On a request the site owner filed and the member adopted: its status before, restored on Cancel. */
	private const ADOPTED_KEY = 'jetonomy_adopted_from';

	/** 2.2.2's finish job. A copy still queued on an updated site starts the wait instead. */
	private const LEGACY_FINISH_HOOK = 'jetonomy_finish_account_deletion';

	/** Tries per page before the job stops and logs; a killed or failed page runs again after 5, 10, then 20 minutes. */
	private const STEP_TRIES = 3;

	/** Seconds before the first retry of a page; doubles per try. Longer than any page takes, so a retry never overlaps. */
	private const RETRY_AFTER = 300;

	/**
	 * Per-request memo of paused member ids; null until read.
	 *
	 * @var int[]|null
	 */
	private static ?array $paused_memo = null;

	/**
	 * Users wpmu_delete_user() is deleting in this request: it removes them from each site after its own hook.
	 *
	 * @var array<int,true>
	 */
	private static array $network_deletes = array();

	public function __construct() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_erasers' ) );

		// Any account removed, by anyone (wp-admin, WP-CLI, another plugin, our own self-delete): queue the job that
		// clears what Jetonomy stored for that user id. `delete_user` fires before core deletes the member's posts, which
		// is when a kept file must lose its uploader. Multisite: a site admin removes a member from ONE site with
		// `remove_user_from_blog()`, and a network delete runs `wpmu_delete_user()`, which calls `remove_user_from_blog()`
		// per site inside switch_to_blog(); neither fires `delete_user`, so all three are hooked. Jetonomy's tables are
		// per site, so each site queues its own job with its blog id.
		add_action( 'delete_user', array( $this, 'queue_user_erase' ) );
		add_action( 'remove_user_from_blog', array( $this, 'queue_user_erase' ) );
		add_action( 'wpmu_delete_user', array( $this, 'queue_user_erase' ) );
		add_action( self::ERASE_HOOK, array( $this, 'run_erase_job' ), 10, 3 );

		// The core Delete Users screen says what happens to community data before the admin confirms.
		add_action( 'delete_user_form', array( $this, 'render_delete_screen_note' ), 10, 2 );

		// Remediation for accounts deleted BEFORE the above listeners existed: Privacy_Backfill fires this per orphan id,
		// into the same erase body a live deletion runs (inline: the CLI sweep has no request to protect).
		add_action( 'jetonomy_purge_orphan_user', array( $this, 'on_user_delete' ) );

		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );

		// "Delete my account": the member confirms from the core email, after core's own handler (priority 10) marked
		// the request confirmed. The account is paused for the wait, then the erase job deletes it (owner, 2026-12-28).
		// Proof of the request: the email link counts only when opened signed in as that member (priority 5, before core's 10).
		add_action( 'user_request_action_confirmed', array( __CLASS__, 'confirm_needs_member' ), 5 );
		add_action( 'user_request_action_confirmed', array( __CLASS__, 'start_wait' ), 20 );
		add_action( 'profile_update', array( __CLASS__, 'drop_pending_on_email_change' ), 10, 2 );
		add_action( self::LEGACY_FINISH_HOOK, array( __CLASS__, 'start_wait' ) );
		add_filter( 'user_request_action_email_content', array( __CLASS__, 'request_email_note' ), 10, 2 );
		add_filter( 'user_request_action_confirmed_message', array( __CLASS__, 'confirmed_message' ), 10, 2 );

		// The emailed Cancel link. Before 5, where a companion plugin may send Jetonomy's profile pages to its own.
		add_action( 'template_redirect', array( __CLASS__, 'cancel_page' ), 1 );

		// A paused member changes nothing in the community until they cancel.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'refuse_paused_writes' ), 10, 3 );
	}

	/**
	 * File (or reuse) the WordPress erasure request for a member deleting their own account (Account Deletion
	 * Standard, "Proof of the request", owner 2026-12-29). With $confirmed (the caller checked the member's password)
	 * the request is confirmed now, the way the email link confirms it, and the wait starts at once (start_wait()).
	 * Without it ("I don't know my password") core emails the confirmation link and opening it starts the wait.
	 *
	 * A request the member already confirmed is not emailed again: the account is already paused (or is paused now, for
	 * a request the site owner filed earlier).
	 *
	 * @param \WP_User $user      The member.
	 * @param bool     $confirmed The caller checked the member's password.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool}|\WP_Error status is none, pending, scheduled or deleting.
	 */
	public static function request_account_deletion( \WP_User $user, bool $confirmed = false ) {
		$request_id = self::open_request_id( $user );
		$open       = $request_id ? wp_get_user_request( $request_id ) : null;
		if ( $open && 'request-pending' === $open->status && strtolower( (string) $open->email ) !== strtolower( (string) $user->user_email ) ) {
			// An unconfirmed request for an address the member no longer uses: its link went there. File a new one.
			wp_delete_post( $request_id, true );
			$request_id = 0;
		}

		if ( ! $request_id ) {
			$request_id = wp_create_user_request(
				(string) $user->user_email,
				'remove_personal_data',
				array(
					self::APP_DELETE_FLAG  => true,
					self::REQUEST_USER_KEY => (int) $user->ID,
				)
			);
			if ( is_wp_error( $request_id ) ) {
				return $request_id;
			}
		} else {
			// A request the site owner filed for this member (or one from 2.2.2, with no user id) becomes the member's
			// own. open_request_id() never returns a request that names another member.
			$request = wp_get_user_request( $request_id );
			$data    = $request ? (array) $request->request_data : array();
			$ours    = ! empty( $data[ self::APP_DELETE_FLAG ] ) && ! empty( $data[ self::REQUEST_USER_KEY ] );
			$done    = 'request-confirmed' === get_post_status( $request_id );
			if ( $done && ! $ours && ! $confirmed ) {
				// Confirmed some other way (the site owner's own request): that proves nothing about this member, and the
				// owner's request is left as it is. (Core keeps one request per address, so no second one can be filed.)
				return new \WP_Error(
					'jetonomy_delete_use_password',
					__( 'Use your password, or ask the site admin to delete your account.', 'jetonomy' ),
					array( 'status' => 409 )
				);
			}
			if ( ! $ours ) {
				// Remember how the owner filed it, so the member's Cancel gives it back as it was (cancel_account_deletion()).
				if ( empty( $data[ self::APP_DELETE_FLAG ] ) ) {
					$data[ self::ADOPTED_KEY ] = (string) get_post_status( $request_id );
				}
				$data[ self::APP_DELETE_FLAG ]  = true;
				$data[ self::REQUEST_USER_KEY ] = (int) $user->ID;
				wp_update_post(
					array(
						'ID'           => $request_id,
						'post_content' => wp_json_encode( $data ),
					)
				);
			}
			if ( $done ) {
				// The member's own request, confirmed before (or confirmed by the password just checked).
				self::start_wait( $request_id );
				return self::deletion_status( (int) $user->ID );
			}
		}

		if ( $confirmed ) {
			// Core marks the request confirmed (Tools > Erase Personal Data shows it) and tells the site owner, as the
			// email link would; start_wait() then pauses the account.
			do_action( 'user_request_action_confirmed', $request_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
			return self::deletion_status( (int) $user->ID );
		}

		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return self::deletion_status( (int) $user->ID );
	}

	/**
	 * Where a member's own deletion stands, for the app's Settings.
	 *
	 * @param int $user_id The member.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool} status: none, pending (email not
	 *     confirmed yet), scheduled (paused, deleting starts at delete_after, UTC) or deleting (started; no way back).
	 */
	public static function deletion_status( int $user_id ): array {
		$user       = get_userdata( $user_id );
		$stored     = (int) ( ( (array) get_option( self::erase_key( $user_id ), array() ) )['request'] ?? 0 );
		$request_id = $stored && self::member_to_delete( $stored, $user_id ) ? $stored : ( $user ? self::open_request_id( $user, true ) : 0 );
		$after      = self::delete_after( $user_id );
		$status     = 'none';
		if ( $after ) {
			$status = time() < $after ? 'scheduled' : 'deleting';
		} elseif ( $request_id && 'request-pending' === get_post_status( $request_id ) ) {
			$status = 'pending';
		}
		return array(
			'status'       => $status,
			'request_id'   => $request_id,
			'delete_after' => $after,
			'can_cancel'   => in_array( $status, array( 'pending', 'scheduled' ), true ),
		);
	}

	/**
	 * Cancel a member's own deletion before it starts: unpause, stop the job, withdraw the request. Nothing was deleted
	 * during the wait, so the community is as it was.
	 *
	 * @param int $user_id The member.
	 * @return true|\WP_Error 409 once deleting has started, or when there is nothing to cancel.
	 */
	public static function cancel_account_deletion( int $user_id ) {
		$state = self::deletion_status( $user_id );
		if ( ! $state['can_cancel'] ) {
			return new \WP_Error(
				'jetonomy_delete_not_cancellable',
				'deleting' === $state['status'] ? __( 'Your account is already being deleted, so it can no longer be cancelled.', 'jetonomy' ) : __( 'There is no account deletion to cancel.', 'jetonomy' ),
				array( 'status' => 409 )
			);
		}
		$args = array( $user_id, get_current_blog_id() );
		Queue::cancel( self::ERASE_HOOK, $args );
		$erase = get_option( self::erase_key( $user_id ) );
		if ( is_array( $erase ) && ! empty( $erase['request'] ) ) {
			delete_option( self::erase_key( $user_id ) );
		}
		self::unpause( $user_id );
		$request = $state['request_id'] ? wp_get_user_request( $state['request_id'] ) : null;
		if ( $request && isset( $request->request_data[ self::ADOPTED_KEY ] ) ) {
			// The site owner filed it: give it back as it was, without the member's own deletion on it.
			$data  = (array) $request->request_data;
			$prior = (string) $data[ self::ADOPTED_KEY ];
			if ( 'request-confirmed' !== $prior ) {
				delete_post_meta( (int) $request->ID, '_wp_user_request_confirmed_timestamp' );
			}
			wp_update_post(
				array(
					'ID'           => (int) $request->ID,
					'post_content' => wp_json_encode( array_diff_key( $data, array_flip( array( self::APP_DELETE_FLAG, self::REQUEST_USER_KEY, self::ADOPTED_KEY ) ) ) ),
					'post_status'  => $prior,
				)
			);
		} elseif ( $request ) {
			wp_delete_post( (int) $request->ID, true );
		}

		// One email, whichever door the Cancel came through (app, Edit Profile, the emailed link, wp-admin).
		$user = get_userdata( $user_id );
		if ( $user && '' !== (string) $user->user_email ) {
			wp_mail(
				(string) $user->user_email,
				sprintf(
					/* translators: %s: site name. */
					__( '[%s] Your account deletion was cancelled', 'jetonomy' ),
					wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) // decode-ok: plain-text email subject.
				),
				__( 'Your account deletion was cancelled and your account is back to normal.', 'jetonomy' ) . "\n\n" . sprintf(
					/* translators: %s: link to set a new password. */
					__( "If this wasn't you, change your password: %s", 'jetonomy' ),
					wp_lostpassword_url()
				)
			);
		}

		/**
		 * Fires when a member cancels their own account deletion; the account is no longer paused.
		 *
		 * @since 2.2.3
		 *
		 * @param int $user_id The member.
		 */
		do_action( 'jetonomy_account_delete_cancelled', $user_id );
		return true;
	}

	/** Query var, and nonce, of the page the "will be deleted" email links to. */
	private const CANCEL_PAGE = 'jetonomy_cancel_deletion';

	/**
	 * The page behind the emailed Cancel link: the date and one button, for the signed-in member. Opening it changes
	 * nothing (mail scanners open links); only the button cancels. A page of its own, so it works whichever plugin
	 * shows the member's profile.
	 */
	public static function cancel_page(): void {
		if ( ! isset( $_GET[ self::CANCEL_PAGE ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opens a page; the button below is checked.
			return;
		}
		$url     = add_query_arg( self::CANCEL_PAGE, '1', home_url( '/' ) );
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			wp_safe_redirect( wp_login_url( $url ) );
			exit;
		}
		$title = __( 'Cancel deletion', 'jetonomy' );
		$home  = '<p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to the site', 'jetonomy' ) . '</a></p>';
		if ( isset( $_POST['_wpnonce'] ) ) {
			check_admin_referer( self::CANCEL_PAGE );
			$done = self::cancel_account_deletion( $user_id );
			$text = is_wp_error( $done ) ? $done->get_error_message() : __( 'Your account deletion was cancelled and your account is back to normal.', 'jetonomy' );
			wp_die( '<p>' . esc_html( $text ) . '</p>' . $home, esc_html( $title ), array( 'response' => is_wp_error( $done ) ? 409 : 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		$state = self::deletion_status( $user_id );
		if ( ! $state['can_cancel'] ) {
			$text = 'deleting' === $state['status'] ? __( 'Your account is already being deleted, so it can no longer be cancelled.', 'jetonomy' ) : __( 'There is no account deletion to cancel.', 'jetonomy' );
			wp_die( '<p>' . esc_html( $text ) . '</p>' . $home, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		/* translators: %s: date. */
		$text = $state['delete_after'] ? sprintf( __( 'Your account will be deleted on %s. Until then it is paused. Cancel the deletion and everything is as it was.', 'jetonomy' ), self::date( (int) $state['delete_after'] ) ) : self::wait_notice( 0 );
		wp_die(
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here; wp_nonce_field() is core's own field.
			'<p>' . esc_html( $text ) . '</p><form method="post" action="' . esc_url( $url ) . '">' . wp_nonce_field( self::CANCEL_PAGE, '_wpnonce', true, false ) . '<p><button type="submit" class="button button-primary button-large">' . esc_html( $title ) . '</button></p></form>',
			esc_html( $title ),
			array( 'response' => 200 )
		);
	}

	/**
	 * The email link starts the wait only when opened signed in as the member who asked. Signed out, or signed in as
	 * someone else, it shows "Sign in to confirm" and stops before core marks the request confirmed, so the same link
	 * still works after sign-in. The password path fires this action while signed in as the member, so it passes.
	 *
	 * @param int $request_id The user_request post.
	 */
	public static function confirm_needs_member( $request_id ): void {
		$request = wp_get_user_request( (int) $request_id );
		if ( ! $request || 'request-pending' !== $request->status || 'remove_personal_data' !== $request->action_name || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( ! $user_id ) {
			$owner   = get_user_by( 'email', $request->email );
			$user_id = $owner ? (int) $owner->ID : 0;
		}
		if ( ! $user_id || get_current_user_id() === $user_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core checked the key before this action fired.
		$key  = isset( $_GET['confirm_key'] ) ? sanitize_text_field( wp_unslash( $_GET['confirm_key'] ) ) : '';
		$back = add_query_arg(
			array(
				'action'      => 'confirmaction',
				'request_id'  => (int) $request_id,
				'confirm_key' => $key,
			),
			wp_login_url()
		);
		wp_die(
			'<p>' . esc_html__( 'Sign in to the account that asked to be deleted, and this link opens again. Nothing changes until then.', 'jetonomy' ) . '</p>'
			. '<p><a class="button button-primary button-large" href="' . esc_url( wp_login_url( $back ) ) . '">' . esc_html__( 'Sign in', 'jetonomy' ) . '</a></p>',
			esc_html__( 'Sign in to confirm', 'jetonomy' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * When the member confirms a "Delete my account" request, pause the account and queue the erase job for the end of
	 * the wait (filter `jetonomy_account_delete_wait`, seconds, default 7 days). An erasure request filed any other way,
	 * and any administrator, is left to the site owner.
	 *
	 * @param int $request_id The user_request post.
	 */
	public static function start_wait( $request_id ): void {
		$request_id = (int) $request_id;
		// At confirmation the request's email must still be the member's own: the link went to that address.
		$user = self::member_to_delete( $request_id, 0, true );
		if ( ! $user || self::is_paused( (int) $user->ID ) ) {
			return;
		}
		$user_id = (int) $user->ID;

		/**
		 * Seconds between the member confirming "Delete my account" and the start of the deleting. The account is
		 * paused and can be restored with Cancel deletion during this time.
		 *
		 * @since 2.2.3
		 *
		 * @param int $wait    Seconds. Default one week.
		 * @param int $user_id The member.
		 */
		$after = time() + max( 0, (int) apply_filters( 'jetonomy_account_delete_wait', WEEK_IN_SECONDS, $user_id ) );
		update_user_option( $user_id, self::PAUSE_OPTION, $after );
		Cache::reset_memos();
		Cache::delete( "user:{$user_id}" );
		SEO\Sitemap_Emitter::flush(); // Their topics leave the sitemap while paused.

		update_option(
			self::erase_key( $user_id ),
			array(
				'request' => $request_id,
				'delete'  => true,
				'page'    => 1,
				'tries'   => 0,
			),
			false
		);
		if ( ! Queue::at( $after, self::ERASE_HOOK, array( $user_id, get_current_blog_id() ), true ) ) {
			self::log_unfinished( $user_id, 'the delete job could not be queued' );
		}

		wp_mail(
			(string) $user->user_email,
			sprintf(
				/* translators: 1: site name, 2: date. */
				__( '[%1$s] Your account will be deleted on %2$s', 'jetonomy' ),
				wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), // decode-ok: plain-text email subject.
				self::date( $after )
			),
			self::wait_notice( $after ) . "\n\n" . sprintf(
				/* translators: %s: link to the member's Edit Profile page. */
				__( 'Didn\'t ask for this, or changed your mind? Cancel deletion here: %s', 'jetonomy' ),
				add_query_arg( self::CANCEL_PAGE, '1', home_url( '/' ) )
			)
		);

		/**
		 * Fires when a member's account is paused for deletion.
		 *
		 * @since 2.2.3
		 *
		 * @param int $user_id The member.
		 * @param int $after   UTC time the deleting starts.
		 */
		do_action( 'jetonomy_account_delete_paused', $user_id, $after );
	}

	/**
	 * UTC time a member's paused account starts being deleted; 0 when it is not paused.
	 *
	 * @param int $user_id The member.
	 */
	public static function delete_after( int $user_id ): int {
		return $user_id > 0 ? (int) get_user_option( self::PAUSE_OPTION, $user_id ) : 0;
	}

	/**
	 * Whether a member's account is paused for deletion: they change nothing, and others don't see their content.
	 *
	 * @param int $user_id The member.
	 */
	public static function is_paused( int $user_id ): bool {
		return self::delete_after( $user_id ) > 0; // The member's own meta (cached with their user row), not the site-wide list.
	}

	/**
	 * Authors whose content the viewer must not see: every paused member but the viewer; none for a site admin, who
	 * moderates. Read by BlockedUser::exclusion_sql() (lists) and Permission_Engine (single views).
	 *
	 * @param int $viewer_id Viewer, 0 for a guest.
	 * @return int[]
	 */
	public static function hidden_author_ids( int $viewer_id ): array {
		if ( $viewer_id > 0 && user_can( $viewer_id, 'manage_options' ) ) {
			return array(); // Checked first: a site admin's screens cost no paused-ids read.
		}
		$ids = self::paused_ids();
		if ( ! $ids ) {
			return array();
		}
		return array_values( array_diff( $ids, array( $viewer_id ) ) );
	}

	/**
	 * SQL that leaves out the authors hidden_author_ids() hides from the viewer, or '' when nobody is hidden. Ids are
	 * inlined (ints), so the fragment never shifts a caller's prepare() params.
	 *
	 * @param string $col       Column holding the user id, alias included (e.g. 'p.author_id').
	 * @param int    $viewer_id Viewer, 0 for a guest (and for lists that must be the same for every viewer).
	 */
	public static function hidden_sql( string $col, int $viewer_id ): string {
		$ids = array_map( 'absint', self::hidden_author_ids( $viewer_id ) );
		return $ids ? "{$col} NOT IN (" . implode( ',', $ids ) . ')' : '';
	}

	/**
	 * The usermeta key of PAUSE_OPTION on this site (a user option carries the site's table prefix).
	 */
	public static function pause_meta_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::PAUSE_OPTION;
	}

	/**
	 * How many members on this site are paused for deletion (the wp-admin Users view count).
	 */
	public static function paused_count(): int {
		return count( self::paused_ids() );
	}

	/**
	 * Paused member ids on this site: one indexed meta_key read per request.
	 *
	 * @return int[]
	 */
	private static function paused_ids(): array {
		if ( null === self::$paused_memo ) {
			global $wpdb;
			if ( ! self::$memo_registered ) {
				self::$memo_registered = true;
				Cache::register_memo_reset(
					static function (): void {
						self::$paused_memo = null;
					}
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids               = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", self::pause_meta_key() ) );
			self::$paused_memo = array_map( 'intval', (array) $ids );
		}
		return self::$paused_memo;
	}

	/**
	 * Set once the paused-ids memo reset is registered with Cache.
	 *
	 * @var bool|null
	 */
	private static ?bool $memo_registered = null;

	/**
	 * The refusal a paused member gets for any change: one wording for REST, forms and every other write path.
	 */
	public static function paused_error(): \WP_Error {
		return new \WP_Error(
			'jetonomy_account_paused',
			__( 'Your account is waiting to be deleted, so it can\'t post or change anything. Cancel the deletion in Settings to use it again.', 'jetonomy' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Clear a member's pause and every per-request memo that read it.
	 *
	 * @param int $user_id The member.
	 */
	private static function unpause( int $user_id ): void {
		delete_user_option( $user_id, self::PAUSE_OPTION );
		Cache::reset_memos();
		Cache::delete( "user:{$user_id}" );
		SEO\Sitemap_Emitter::flush();
	}

	/**
	 * The one REST gate for paused members: refuse every Jetonomy (and Jetonomy Pro) REST write from a paused member,
	 * before any permission callback runs. A route a paused member must still reach (their own
	 * deletion and its Cancel, sign-in, sign-out) says so with `allow_paused` in its endpoint args; no path is matched.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Matched endpoint.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function refuse_paused_writes( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request || ! empty( $handler['allow_paused'] ) || in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $response;
		}
		// WordPress matches routes case-insensitively, so the namespace test does too.
		if ( 0 !== strpos( strtolower( '/' . ltrim( $request->get_route(), '/' ) ), '/jetonomy' ) ) {
			return $response;
		}
		return self::is_paused( get_current_user_id() ) ? self::paused_error() : $response;
	}

	/**
	 * The core confirmation email of a "Delete my account" request says what confirming does.
	 *
	 * @param string $content    Email text with core's placeholders.
	 * @param array  $email_data Core's email data; `request` is the WP_User_Request.
	 */
	public static function request_email_note( $content, $email_data ): string {
		$request = $email_data['request'] ?? null;
		if ( ! $request instanceof \WP_User_Request || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return (string) $content;
		}
		return str_replace( '###CONFIRM_URL###', "###CONFIRM_URL###\n\n" . self::wait_notice( 0 ), (string) $content );
	}

	/**
	 * The page the confirmation link opens says when the account will be deleted, and how to cancel.
	 *
	 * @param string $message    Core's message (HTML).
	 * @param int    $request_id The request.
	 */
	public static function confirmed_message( $message, $request_id ): string {
		$user  = self::member_to_delete( (int) $request_id );
		$after = $user ? self::delete_after( (int) $user->ID ) : 0;
		return $after ? '<p class="message">' . esc_html( self::wait_notice( $after ) ) . '</p>' : (string) $message;
	}

	/**
	 * The words for the wait, shared by the email, the confirmation page and /app/config.
	 *
	 * @param int $after UTC time the deleting starts; 0 before the member confirmed.
	 */
	public static function wait_notice( int $after ): string {
		$topics  = \Jetonomy\jetonomy_label( 'topic', true, true );
		$replies = \Jetonomy\jetonomy_label( 'reply', true, true );
		if ( $after ) {
			/* translators: 1: date, 2: plural Topic label, lowercase, 3: plural Reply label, lowercase. */
			return sprintf( __( 'Your account will be deleted on %1$s, with everything you posted: your %2$s, %3$s, votes and files. Private messages you sent stay in the other person\'s conversation, from a deleted account, without the photos and files you sent in them. Until then it is paused: you can\'t post, and others can\'t see your profile or posts. You can cancel any time before that date.', 'jetonomy' ), self::date( $after ), $topics, $replies );
		}
		$days = max( 1, (int) round( (int) apply_filters( 'jetonomy_account_delete_wait', WEEK_IN_SECONDS, 0 ) / DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- documented in start_wait().
		/* translators: 1: number of days, 2: plural Topic label, lowercase, 3: plural Reply label, lowercase. */
		return sprintf( _n( 'After you confirm, your account is paused and deleted %1$d day later, with everything you posted: your %2$s, %3$s, votes and files. Private messages you sent stay in the other person\'s conversation, from a deleted account, without the photos and files you sent in them. You can cancel any time before then.', 'After you confirm, your account is paused and deleted %1$d days later, with everything you posted: your %2$s, %3$s, votes and files. Private messages you sent stay in the other person\'s conversation, from a deleted account, without the photos and files you sent in them. You can cancel any time before then.', $days, 'jetonomy' ), $days, $topics, $replies );
	}

	/**
	 * A date in the site's time zone, through the one formatter.
	 *
	 * @param int $timestamp UTC timestamp.
	 */
	private static function date( int $timestamp ): string {
		return \Jetonomy\date_label( gmdate( 'Y-m-d H:i:s', $timestamp ) );
	}

	/**
	 * The member's open erasure request (pending or confirmed): first one that names them by user id (found even after
	 * an email change), then one for their current email that names nobody (filed by the site owner, or by 2.2.2).
	 * A request naming another member is never returned, so it is never rewritten for this one.
	 *
	 * @param \WP_User $user         The member.
	 * @param bool     $flagged_only Only one the member filed with "Delete my account".
	 * @return int Request id, or 0.
	 */
	private static function open_request_id( \WP_User $user, bool $flagged_only = false ): int {
		global $wpdb;
		$uid = (int) $user->ID;
		// Request data is stored as JSON in post_content; user_request posts are few, so the LIKE is a short scan. The id
		// is matched whole (followed by , or }), so member 12 never collects 120's or 1234's requests into the LIMIT.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$own   = $uid ? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'user_request' AND post_name = 'remove_personal_data' AND post_status IN ('request-pending','request-confirmed') AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID DESC LIMIT 10", '%' . $wpdb->esc_like( '"' . self::REQUEST_USER_KEY . '":' . $uid . ',' ) . '%', '%' . $wpdb->esc_like( '"' . self::REQUEST_USER_KEY . '":' . $uid . '}' ) . '%' ) ) : array();
		$email = '' !== (string) $user->user_email ? get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $user->user_email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		) : array();
		foreach ( array_merge( (array) $own, (array) $email ) as $id ) {
			$request = wp_get_user_request( (int) $id );
			if ( ! $request || ( $flagged_only && empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) ) {
				continue;
			}
			$named = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
			if ( $named === $uid || ( ! $named && strtolower( (string) $request->email ) === strtolower( (string) $user->user_email ) ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * When a member's email changes, drop their unconfirmed "Delete my account" requests: the confirmation link went
	 * to the old address. A confirmed one stays (the wait has started; it is matched by user id).
	 *
	 * @param int      $user_id  The member.
	 * @param \WP_User $old_data The user before the change.
	 */
	public static function drop_pending_on_email_change( $user_id, $old_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old_data instanceof \WP_User || strtolower( (string) $old_data->user_email ) === strtolower( (string) $user->user_email ) ) {
			return;
		}
		$old             = clone $user;
		$old->user_email = $old_data->user_email;
		for ( $i = 0; $i < 10; $i++ ) {
			$request_id = self::open_request_id( $old, true );
			if ( ! $request_id || 'request-pending' !== get_post_status( $request_id ) ) {
				return;
			}
			wp_delete_post( $request_id, true );
		}
	}

	/**
	 * The member a confirmed "Delete my account" request is about, or null when it must not finish on its own (not
	 * confirmed, filed by the site owner, no such member, or an administrator).
	 *
	 * @param int  $request_id  The user_request post.
	 * @param int  $expect_user When set, null unless the request is this member's.
	 * @param bool $same_email  At confirmation: null unless the request's email is still the member's own. After the
	 *                          wait has started the request is matched by user id alone.
	 * @param bool $or_completed The erase job: a request the site owner completed during the wait still counts.
	 */
	private static function member_to_delete( int $request_id, int $expect_user = 0, bool $same_email = false, bool $or_completed = false ): ?\WP_User {
		$request = wp_get_user_request( $request_id );
		$states  = $or_completed ? array( 'request-confirmed', 'request-completed' ) : array( 'request-confirmed' );
		if ( ! $request || 'remove_personal_data' !== $request->action_name || ! in_array( $request->status, $states, true ) || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return null;
		}
		// Matched by the stored user id; an email can change or be reused. Requests filed by 2.2.2 carry no id.
		$stored = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		$user   = $stored ? get_userdata( $stored ) : get_user_by( 'email', $request->email );
		if ( ! $user || ( $expect_user && (int) $user->ID !== $expect_user ) ) {
			return null;
		}
		if ( $same_email && strtolower( (string) $user->user_email ) !== strtolower( (string) $request->email ) ) {
			return null;
		}
		return user_can( $user, 'manage_options' ) ? null : $user;
	}

	/**
	 * Say in the log that a member's deletion stopped, and where the owner finishes it.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 */
	private static function log_unfinished( int $user_id, string $why ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( "[Jetonomy] Deleting the data of user {$user_id} stopped: {$why}. To finish it, " . ( get_userdata( $user_id ) ? 'delete the user in Users.' : 'run: wp jetonomy privacy purge-orphans' ) );
	}

	/**
	 * The last step of a member's own deletion: their data is gone, so delete the account on this site (never an
	 * administrator) and complete the request.
	 *
	 * The member stays paused (listed under Users > Deletion pending) until the account is gone: on failure it is
	 * logged and false comes back.
	 *
	 * @param int $request_id The user_request post.
	 * @param int $user_id    The member.
	 * @return bool True once the account is gone and the request completed.
	 */
	private static function finish_self_delete( int $request_id, int $user_id ): bool {
		if ( get_userdata( $user_id ) ) {
			if ( user_can( $user_id, 'manage_options' ) ) {
				self::log_unfinished( $user_id, 'an administrator is never deleted this way' );
				return false;
			}
			// Their site content (posts, pages, products an editor, author or shop manager wrote) goes to the first site
			// administrator, the same owner of last resort a space falls back to; never deleted with the account.
			$heir = Models\Space::fallback_owner( $user_id );
			if ( ! $heir ) {
				self::log_unfinished( $user_id, 'there is no site administrator to keep their site content' );
				return false;
			}
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			// Single site: the account goes. Multisite: the member leaves this site only.
			if ( ! wp_delete_user( $user_id, $heir ) ) {
				self::log_unfinished( $user_id, 'WordPress did not delete the account' );
				return false;
			}
			self::unpause( $user_id ); // On multisite the account stays on the network; its pause here goes.
		}
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			if ( ! function_exists( '_wp_privacy_completed_request' ) ) {
				require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
			}
			_wp_privacy_completed_request( $request_id );
		}
		return true;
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
	/** Notices whose text names nobody: they stay when their actor leaves. Any other text may carry the actor's name. */
	private const NAMELESS_NOTICES = array( 'moderation', 'join_request_result', 'idea_status_changed', 'accepted_answer', 'flag_resolved', 'badge_earned', 'vote_on_post', 'reaction' );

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
		if ( self::is_paused( $uid ) ) {
			// The member's own deletion is waiting (they can still cancel): their data goes with the account on that
			// date, not early because the site owner pressed Erase Personal Data.
			return array(
				'items_removed'  => 0,
				'items_retained' => 0,
				'messages'       => array(
					sprintf(
						/* translators: %s: date. */
						__( 'Jetonomy: the person asked to delete their own account; this data is deleted with it on %s.', 'jetonomy' ),
						self::date( self::delete_after( $uid ) )
					),
				),
				'done'           => true,
			);
		}
		if ( 1 === $page ) {
			// Spaces go to their successor first, the same rule as account
			// deletion, or the erase strands them with no admin.
			$this->transfer_spaces_to_site_admin( $uid );
		}

		$deleted = self::deletes_content( $uid );
		/** This filter is documented in erase_pass(). */
		$pass    = $this->erase_pass( $uid, $page, false, $deleted, max( 1, (int) apply_filters( 'jetonomy_erase_batch_size', 1000 ) ), self::GDPR_PREFIX );
		$removed = $pass['removed'];

		// Drained once a full pass touched nothing.
		$done = ( 0 === $pass['work'] );
		if ( $done ) {
			$this->finish_erase( $uid, false, self::GDPR_PREFIX );
		}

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
	 * @param int  $uid      The member being erased, or 0.
	 * @param bool $deleting True when the account itself is being deleted now (see asked_to_delete_account()).
	 */
	private static function deletes_content( int $uid = 0, bool $deleting = false ): bool {
		return ! empty( get_option( 'jetonomy_settings', array() )['erase_content_on_delete'] ) || ( $uid > 0 && self::asked_to_delete_account( $uid, $deleting ) );
	}

	/**
	 * True while the member has a confirmed "Delete my account" request (filed by request_account_deletion()). Only a
	 * confirmed one: the email link is the member's consent, and a pending request must not change what another delete
	 * path does to their content.
	 *
	 * While the account is being deleted, any confirmed erasure request for the member's address counts, whichever
	 * plugin filed it: another plugin's "Delete my account" ends in a plain wp_delete_user() with a reassign, and that
	 * is still the member's own deletion (owner, 2026-12-29). An admin delete with no such request follows the setting.
	 *
	 * @param int  $uid        The member.
	 * @param bool $any_plugin Count a confirmed request without Jetonomy's own flag (account deletion only).
	 */
	public static function asked_to_delete_account( int $uid, bool $any_plugin = false ): bool {
		$stored = (int) ( ( (array) get_option( self::erase_key( $uid ), array() ) )['request'] ?? 0 );
		if ( $stored && self::member_to_delete( $stored, $uid ) ) {
			return true;
		}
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
			if ( $any_plugin && self::request_of_member( (int) $request_id, $user ) ) {
				return true;
			}
			if ( self::member_to_delete( (int) $request_id, $uid ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when a confirmed erasure request, whichever plugin filed it, is this member's own: filed for their current
	 * address and, when it names a user id, naming them. Never for an administrator. Matched like open_request_id().
	 *
	 * @param int      $request_id The request.
	 * @param \WP_User $user       The member.
	 */
	private static function request_of_member( int $request_id, \WP_User $user ): bool {
		$request = wp_get_user_request( $request_id );
		if ( ! $request || 'remove_personal_data' !== $request->action_name || 'request-confirmed' !== $request->status ) {
			return false;
		}
		$named = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( ( $named && $named !== (int) $user->ID ) || strtolower( (string) $request->email ) !== strtolower( (string) $user->user_email ) ) {
			return false;
		}
		return ! user_can( $user, 'manage_options' );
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

	/** Delete up to $limit notices this member caused, except NAMELESS_NOTICES; returns rows affected. */
	private function delete_named_notices( int $uid, int $limit ): int {
		global $wpdb;
		$types = implode( ',', array_fill( 0, count( self::NAMELESS_NOTICES ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . table( 'notifications' ) . " WHERE actor_id = %d AND type NOT IN ({$types}) LIMIT %d", array( $uid, ...self::NAMELESS_NOTICES, $limit ) ) );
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
	 * @param bool $deleting        Delete the member's topics and replies instead of anonymising them.
	 * @param int  $batch           Row cap per table. The GDPR eraser reads `jetonomy_erase_batch_size` (since 1.6.0,
	 *                              default 1000); the delete job reads `jetonomy_account_delete_batch` (default 100).
	 * @return array{work:int,removed:int} Rows touched, and rows deleted; work 0 means drained.
	 */
	private function erase_pass( int $uid, int $page, bool $account_deleted, bool $deleting, int $batch, string $prefix = self::JOB_PREFIX ): array {
		$work    = 0;
		$removed = 0;

		// Captured once per erase, so a page that runs again after a failure does not capture what is already gone.
		$state_key = self::erase_key( $uid, $prefix );
		$state     = get_option( $state_key );
		$state     = is_array( $state ) ? $state : array();
		if ( 1 === $page && ! isset( $state['votes'] ) ) {
			$state['votes']  = $this->collect_vote_objects( $uid );
			$state['spaces'] = $this->collect_member_spaces( $uid );
			update_option( $state_key, $state, false );
		}

		// The owner's opt-in (Settings > General): delete the topics and replies instead of keeping them anonymised.
		// Through the models, so counters, dependents and jetonomy_after_delete_* run; bounded like every other table.
		// A topic goes with the replies under it (the existing topic-delete rule), then the member's remaining replies.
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
		// The files on kept content follow it: kept, uploader cleared. Deleted content's files: below, once it is gone.
		if ( ! $deleting ) {
			$work += Models\Attachment::anonymize_uploader( $uid, $batch ) + Models\Attachment::set_aside_uploads( $uid, $batch, false );
		}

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

		// Notices the member caused in other people's lists carry their name in the text ("Mia replied to ..."), which
		// clearing the actor alone would leave.
		$notices  = $this->delete_named_notices( $uid, $batch );
		$work    += $notices;
		$removed += $notices;

		// Nullify stale creator/actor pointers (shared list - see NULLIFY_TABLES). Updates, not deletions.
		foreach ( self::NULLIFY_TABLES as [ $table_key, $col ] ) {
			if ( 'notifications' === $table_key && $notices >= $batch ) {
				continue; // More named notices may be left: they need the actor id to be found by the next slice.
			}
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

		// The member's own uploads, once everything that could show them is gone: deleted with their file, or kept with
		// no uploader where surviving content still uses them. Before wp_delete_user() hands their site content over.
		if ( $deleting && 0 === $work ) {
			// Each upload costs up to six LIKE scans of content (Media_Library::is_referenced()), so far fewer per page.
			$n        = Models\Attachment::delete_uploads_by( $uid, min( $batch, 10 ) );
			$work    += $n;
			$removed += $n;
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
	private function finish_erase( int $uid, bool $account_deleted, string $prefix = self::JOB_PREFIX ): void {
		$state_key = self::erase_key( $uid, $prefix );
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
	 * Option holding one member's erase: the delete job's place (page, tries, own-deletion request, delete or anonymise)
	 * and the page-1 capture the closing recompute needs. Per site, keyed by the stored user id.
	 *
	 * @param int    $uid    The member.
	 * @param string $prefix JOB_PREFIX (the delete job) or GDPR_PREFIX (the core eraser).
	 */
	private static function erase_key( int $uid, string $prefix = self::JOB_PREFIX ): string {
		return $prefix . $uid;
	}

	/** Option prefix of the delete job's state. */
	private const JOB_PREFIX = 'jetonomy_erase_';

	/** Option prefix of Tools > Erase Personal Data's own progress, so the two never overwrite each other. */
	private const GDPR_PREFIX = 'jetonomy_gdpr_erase_';

	/**
	 * Whether Jetonomy holds anything for this user id, so a member with nothing to clear queues no job. Authored and
	 * personal rows only (indexed user columns); a stale pointer alone (edited_by and the like) is left to the backfill.
	 *
	 * @param int $uid The member.
	 */
	private static function has_data( int $uid ): bool {
		global $wpdb;
		$checks = array_merge(
			array_map( static fn( string $t ): array => array( $t, 'author_id' ), array_diff( self::ANON_TABLES, array( 'spaces' ) ) ),
			self::PURGE_TABLES,
			array( array( 'blocked_users', 'blocked_id' ) )
		);
		foreach ( $checks as [ $table_key, $col ] ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . table( $table_key ) . " WHERE {$col} = %d LIMIT 1", $uid ) ) ) {
				return true;
			}
		}
		/**
		 * Whether an extension holds data for this user id, so the delete job is queued for it. Jetonomy Pro answers
		 * for its own tables; return true when yours has rows the `jetonomy_erase_user_pass` slice would clear.
		 *
		 * @since 2.2.3
		 *
		 * @param bool $has Default false (Free found nothing).
		 * @param int  $uid The member.
		 */
		return (bool) apply_filters( 'jetonomy_member_has_data', false, $uid );
	}

	/**
	 * Hook target for delete_user, remove_user_from_blog and wpmu_delete_user: whoever removes the account (wp-admin,
	 * WP-CLI, another plugin, our own self-delete), queue the job that clears what Jetonomy stored for that user id.
	 *
	 * Spaces the member owned change hands now (they must have an owner the moment the account goes). Files on content
	 * that stays lose their uploader now too: core deletes the member's media right after this hook. Everything else is
	 * the delete job, one page per run. Nothing is queued for a member with nothing here, and a member whose own deletion
	 * is waiting keeps that one job, brought forward to now. If no scheduler accepts the job the erase runs here.
	 *
	 * @param int $user_id The departing user.
	 */
	public function queue_user_erase( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$this->transfer_spaces_to_site_admin( $user_id );

		// Only a real account delete counts another plugin's confirmed request: not a plain removal from one site.
		// wpmu_delete_user() fires its hook before removing the user from each site, so the id is recorded there.
		if ( doing_action( 'wpmu_delete_user' ) ) {
			self::$network_deletes[ $user_id ] = true;
		}
		$deleting = doing_action( 'delete_user' ) || isset( self::$network_deletes[ $user_id ] );

		$key   = self::erase_key( $user_id );
		$state = get_option( $key );
		$state = is_array( $state ) ? $state : array();
		// A new deletion keeps the request, the delete choice and the page-1 capture of one already waiting, but starts
		// counting pages and failures afresh: an exhausted job must not make this one stop at once.
		$state = array_merge(
			array(
				'request' => 0,
				'delete'  => self::deletes_content( $user_id, $deleting ),
			),
			$state,
			array(
				'page'  => 1,
				'tries' => 0,
			)
		);

		// Core deletes (or reassigns) the member's posts right after this hook, attachments included. Kept content keeps
		// its files with no uploader; when content is deleted, the member's own uploads are set aside for their job.
		$guard = 200;
		$aside = 0;
		while ( $guard-- > 0 ) {
			// Kept content: linked media and the member's own uploads (inline in their posts) stay, with no uploader.
			$n = $state['delete'] ? Models\Attachment::set_aside_uploads( $user_id, 500 ) : Models\Attachment::anonymize_uploader( $user_id, 500 ) + Models\Attachment::set_aside_uploads( $user_id, 500, false );
			if ( ! $n ) {
				break;
			}
			$aside += $state['delete'] ? $n : 0;
		}

		$args = array( $user_id, get_current_blog_id() );
		if ( ! $aside && empty( $state['request'] ) && ! isset( $state['votes'] ) && ! self::has_data( $user_id ) ) {
			return;
		}
		update_option( $key, $state, false );
		Queue::cancel( self::ERASE_HOOK, $args );
		if ( ! Queue::at( time(), self::ERASE_HOOK, $args, true ) ) {
			$this->purge_now( $user_id );
		}
	}

	/**
	 * One page of a member's delete job; queues the next page when it ends, so a member never has more than one job
	 * waiting. Before the page it queues a retry of itself (5, 10, then 20 minutes out) that a finished page cancels:
	 * a page that fails or is killed runs again from the stored place, and after three tries the job stops and logs.
	 *
	 * For a member's own deletion the job first checks the account is still paused (Cancel deletes the pause and the
	 * job) and the wait is over; its last page deletes the account and completes the request.
	 *
	 * @param int $user_id The member (the account may already be gone).
	 * @param int $blog_id Site the data is on (a job queued inside switch_to_blog() may run on another site's request).
	 * @param int $legacy_page Page argument of a job queued by 2.2.2 or earlier; the place is now stored.
	 */
	public function run_erase_job( int $user_id, int $blog_id = 0, int $legacy_page = 1 ): void {
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		try {
			$this->run_erase_step( $user_id, $legacy_page );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The body of run_erase_job(), on the right site.
	 *
	 * @param int $user_id     The member.
	 * @param int $legacy_page Page of a 2.2.2 job with no stored place.
	 */
	private function run_erase_step( int $user_id, int $legacy_page ): void {
		$key   = self::erase_key( $user_id );
		$args  = array( $user_id, get_current_blog_id() );
		$state = get_option( $key );
		if ( ! is_array( $state ) || ! isset( $state['page'] ) ) {
			$state = array_merge(
				is_array( $state ) ? $state : array(),
				array(
					'request' => 0,
					'delete'  => self::deletes_content( $user_id ),
					'page'    => max( 1, $legacy_page ),
					'tries'   => 0,
				)
			);
		}
		$request_id = (int) $state['request'];

		// Removed from this site of a network and added back before the job ran: they keep their data.
		if ( ! $request_id && is_multisite() && is_user_member_of_blog( $user_id ) ) {
			delete_option( $key );
			return;
		}

		if ( $request_id && get_userdata( $user_id ) ) {
			$after = self::delete_after( $user_id );
			if ( ! $after ) {
				delete_option( $key ); // Cancelled.
				return;
			}
			// Completed (the site owner pressed Erase Personal Data during the wait, so other plugins' data may already be
			// gone) still ends in deleting the account: never back to a member with their content erased.
			if ( ! self::member_to_delete( $request_id, $user_id, false, true ) ) {
				// Withdrawn, or no longer this member's own request: nothing is deleted, and the
				// account must not stay paused with no job to end it.
				delete_option( $key );
				self::unpause( $user_id );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( "[Jetonomy] The account deletion of user {$user_id} was dropped: request {$request_id} is no longer their confirmed Delete my account request. The account is unpaused and nothing was deleted." );
				return;
			}
			if ( time() < $after ) {
				Queue::at( $after, self::ERASE_HOOK, $args, true );
				return;
			}
		}

		if ( (int) $state['tries'] >= self::STEP_TRIES ) {
			self::log_unfinished( $user_id, sprintf( 'page %d failed %d times', (int) $state['page'], (int) $state['tries'] ) );
			return;
		}
		++$state['tries'];
		update_option( $key, $state, false );
		Queue::at( time() + self::RETRY_AFTER * ( 2 ** ( (int) $state['tries'] - 1 ) ), self::ERASE_HOOK, $args, true );

		/**
		 * Rows per table one page of the delete job clears.
		 *
		 * @since 2.2.3
		 *
		 * @param int $batch Rows. Default 100.
		 */
		$batch = max( 1, (int) apply_filters( 'jetonomy_account_delete_batch', 100 ) );
		$pass  = $this->erase_pass( $user_id, (int) $state['page'], true, (bool) $state['delete'], $batch );

		if ( $pass['work'] > 0 ) {
			Queue::cancel( self::ERASE_HOOK, $args ); // This page finished: drop its retry.
			$state          = (array) get_option( $key, array() ) + $state;
			$state['page']  = (int) $state['page'] + 1;
			$state['tries'] = 0;
			update_option( $key, $state, false );

			/**
			 * Seconds between two pages of the delete job, so it shares Action Scheduler with the rest of the site.
			 *
			 * @since 2.2.3
			 *
			 * @param int $gap Seconds. Default 5.
			 */
			Queue::at( time() + max( 0, (int) apply_filters( 'jetonomy_account_delete_gap', 5 ) ), self::ERASE_HOOK, $args, true );
			return;
		}

		// A member's own deletion ends with the account. Until it is gone the job state, the pause and the retry stay,
		// so a step killed inside wp_delete_user() runs again; a refusal is logged and needs no retry.
		if ( $request_id && ! self::finish_self_delete( $request_id, $user_id ) ) {
			Queue::cancel( self::ERASE_HOOK, $args );
			return;
		}
		Queue::cancel( self::ERASE_HOOK, $args ); // The retry, and the job core's delete_user queued for the same erase.
		$this->finish_erase( $user_id, true );
	}

	/**
	 * The whole erase in this request: every slice, then the close. For the CLI orphan sweep and for a site where no
	 * scheduler accepts the job.
	 *
	 * @param int $user_id The departing user.
	 */
	private function purge_now( int $user_id ): void {
		$state  = get_option( self::erase_key( $user_id ) );
		$delete = is_array( $state ) && isset( $state['delete'] ) ? (bool) $state['delete'] : self::deletes_content( $user_id );
		/** This filter is documented in run_erase_step(). */
		$batch = max( 1, (int) apply_filters( 'jetonomy_account_delete_batch', 100 ) );
		// A hundred thousand rows at a hundred a slice is a thousand slices; the cap only stops a runaway loop.
		for ( $page = 1; $page <= 100000; $page++ ) {
			if ( 0 === $this->erase_pass( $user_id, $page, true, $delete, $batch )['work'] ) {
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
		unset( $current_user );
		$user_ids = array_map( 'intval', (array) $user_ids );
		$asked    = array_filter( $user_ids, static fn( int $id ): bool => self::asked_to_delete_account( $id, true ) ); // The same question the delete asks.
		$keep     = ! self::deletes_content() && ( ! $user_ids || count( $asked ) < count( $user_ids ) );
		?>
		<div class="jetonomy-delete-note">
			<p><strong><?php esc_html_e( 'Jetonomy community data', 'jetonomy' ); ?></strong></p>
			<p>
				<?php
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
			<?php if ( $keep && $asked ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: member names. 2: plural Topic label, lowercase. 3: plural Reply label, lowercase. */
							__( 'Asked to delete their own account, so their %2$s and %3$s are deleted too: %1$s.', 'jetonomy' ),
							implode( ', ', array_map( '\Jetonomy\user_display_name', $asked ) ),
							\Jetonomy\jetonomy_label( 'topic', true, true ),
							\Jetonomy\jetonomy_label( 'reply', true, true )
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
