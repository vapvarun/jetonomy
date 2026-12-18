<?php
/**
 * Users REST API controller.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Jetonomy\API\REST_Auth;
use Jetonomy\Models\Post;
use Jetonomy\Models\UserProfile;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\Restriction;
use Jetonomy\Trust\Trust_Levels;
use function Jetonomy\table;

class Users_Controller extends Base_Controller {

	protected $rest_base = 'users';

	/**
	 * Register all REST routes for users.
	 */
	public function register_routes() {
		$ns = $this->namespace;

		// Current-user routes.
		register_rest_route(
			$ns,
			'/users/me',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_current_user' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_current_user' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
					'args'                => $this->get_update_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_account' ),
					// Apple 5.1.1(v) / GDPR Art. 17: an app supporting account
					// creation must let a member delete their account from
					// inside the app — including a banned or never-verified
					// one (neither carve-out exists in either requirement).
					// allow_banned / allow_unverified skip those two gates
					// while every other auth_mutation() check (login, cookie
					// nonce) still applies.
					'permission_callback' => REST_Auth::auth_mutation(
						'read',
						array(
							'allow_banned'     => true,
							'allow_unverified' => true,
						)
					),
					'args'                => $this->get_delete_account_args(),
				),
			)
		);

		// Public profile by ID.
		register_rest_route(
			$ns,
			'/users/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
			)
		);

		// Public profile by login (username). WordPress usernames may hold
		// @ and spaces, so match any segment; get_by_login() sanitizes it.
		register_rest_route(
			$ns,
			'/users/by-login/(?P<login>[^/]+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_by_login' ),
				'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
			)
		);

		// Posts by user.
		register_rest_route(
			$ns,
			'/users/(?P<id>\d+)/posts',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_user_posts' ),
				'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
				'args'                => $this->get_collection_params(),
			)
		);

		// 1.4.0 C.7 — mention autocomplete: GET /users/suggest?q=&space_id=
		register_rest_route(
			$ns,
			'/users/suggest',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'q'        => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					// No absint: core sanitizes before it validates, so -1 became space 1.
					'space_id' => array(
						'type'     => 'integer',
						'required' => false,
						'default'  => 0,
						'minimum'  => 0,
					),
				),
			)
		);

		// Members directory (moderator-only) — powers the app's Members management
		// surface. WP_User_Query-backed, searchable, paginated, with each member's
		// most-severe active restriction joined in so a moderator sees who is
		// banned/silenced. A collection GET on /users (the single-user routes above
		// are /users/{id}, /users/me, etc.), so no route conflict.
		register_rest_route(
			$ns,
			'/users',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_members' ),
				'permission_callback' => array( $this, 'require_moderate' ),
				'args'                => array(
					'search' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'  => array( 'type' => 'integer' ),
					'offset' => array( 'type' => 'integer' ),
				),
			)
		);
	}

	/**
	 * Permission callback for the moderator members directory: requires
	 * jetonomy_moderate (admins hold it). Mirrors the moderation controller's gate.
	 */
	public function require_moderate(): bool|WP_Error {
		$user_id = $this->require_auth(); // Guests are told to sign in (401), members refused (403).
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		return current_user_can( 'jetonomy_moderate' ) ? true : $this->permission_error();
	}

	/**
	 * GET /users — moderator members directory.
	 *
	 * Paginated WP_User_Query with optional `search` (login / display name /
	 * email). Each row carries the trust/reputation profile fields plus the
	 * member's most-severe active restriction (batch-joined, no N+1) so the app's
	 * Members screen can badge banned/silenced members and offer moderation.
	 */
	public function list_members( WP_REST_Request $request ): WP_REST_Response {
		$pagination = $this->get_pagination( $request );
		$search     = trim( (string) $request->get_param( 'search' ) );

		$args = array(
			'number'  => $pagination['limit'],
			'offset'  => $pagination['offset'],
			'orderby' => 'display_name',
			'order'   => 'ASC',
			'fields'  => array( 'ID', 'display_name', 'user_login' ),
		);
		if ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'display_name', 'user_email' );
		}

		$query = new \WP_User_Query( $args );
		$users = $query->get_results();
		$total = (int) $query->get_total();

		$ids = array_map( static fn( $u ) => (int) $u->ID, $users );
		UserProfile::prime( $ids );
		$restrictions = Restriction::active_map_for_users( $ids );

		$items = array();
		foreach ( $users as $user ) {
			$uid     = (int) $user->ID;
			$profile = UserProfile::find_by_user( $uid );
			$rtype   = $restrictions[ $uid ] ?? null;

			$items[] = array(
				'id'           => $uid,
				'display_name' => \Jetonomy\user_display_name( $user ),
				'user_login'   => $user->user_login,
				'avatar_url'   => \Jetonomy\Avatar::display_url( $uid, 64 ),
				'trust_level'  => $profile ? (int) $profile->trust_level : 0,
				'reputation'   => $profile ? (int) $profile->reputation : 0,
				// Most-severe active restriction, or null. is_banned is the strong
				// (global) case the app badges most prominently.
				'restriction'  => $rtype,
				'is_banned'    => 'global_ban' === $rtype,
				// Server-authoritative ban eligibility: viewer must moderate;
				// staff and self are never bannable. Stops the app offering Ban
				// on an admin (ban button shown for administrators).
				'can_ban'      => get_current_user_id() > 0
					&& current_user_can( 'jetonomy_moderate' )
					&& $uid !== get_current_user_id()
					&& ! user_can( $uid, 'manage_options' )
					&& ! user_can( $uid, 'jetonomy_moderate' ),
			);
		}

		return $this->paginated_response(
			$items,
			array(
				'total'  => $total,
				'offset' => $pagination['offset'],
			)
		);
	}

	/**
	 * GET /users/suggest — typeahead matches by login or display name.
	 *
	 * Permission: logged-in user. When `space_id` is supplied, suggestions
	 * are restricted to space members so a member can only @mention people
	 * who can actually see the post — keeps mentions inside private spaces
	 * from leaking into outside searches.
	 *
	 * Returns: top 10 matches as { id, login, display_name, avatar_url }.
	 */
	public function suggest( WP_REST_Request $request ): WP_REST_Response {
		$q        = trim( (string) $request->get_param( 'q' ) );
		$space_id = (int) $request->get_param( 'space_id' );
		// Two-letter minimum keeps the page light AND keeps the result set
		// useful for the typeahead. Empty / one-character searches return
		// empty so the dropdown doesn't flash on every keypress.
		if ( strlen( $q ) < 2 ) {
			return new WP_REST_Response( array(), 200 );
		}

		// Exclude blocked users in the query itself, not after the LIMIT — a
		// post-fetch filter would trim the capped set of 10 down to fewer and the
		// typeahead would show a short, uneven list. Loaded once here.
		$blocked_ids = \Jetonomy\Models\BlockedUser::blocked_ids( get_current_user_id() );

		$users = array();
		if ( $space_id > 0 ) {
			// Membership scoping via a JOIN inside WP_User_Query.
			// Fetching EVERY member id unbounded would materialize them all into PHP and feed them
			// back as one large IN, and a LIMIT there would depend on physical row order.
			// WP_User_Query has no join param, so hook the GLOBAL pre_user_query filter and remove it
			// in the same call so it cannot leak into any other user query.
			//
			// search_columns must match the global branch below — without it
			// WP_User_Query's default set includes user_email, which lets a
			// space member fish for other members' email addresses by typing
			// an address prefix and seeing it resolve.
			global $wpdb;
			$members_tbl = table( 'space_members' );
			$join_member = static function ( $query ) use ( $wpdb, $members_tbl, $space_id ): void {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$query->query_from .= $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					" INNER JOIN {$members_tbl} jt_sm ON jt_sm.user_id = {$wpdb->users}.ID AND jt_sm.space_id = %d",
					$space_id
				);
			};
			add_action( 'pre_user_query', $join_member );
			$users = get_users(
				array(
					'exclude'        => $blocked_ids,
					'search'         => '*' . $q . '*',
					'search_columns' => array( 'user_nicename', 'user_login', 'display_name' ),
					'number'         => 10,
					'orderby'        => 'display_name',
				)
			);
			remove_action( 'pre_user_query', $join_member );
		} else {
			// Don't search user_email — that lets a logged-in member
			// fish for other members' email addresses by typing the
			// address prefix and seeing them resolve. Login + display
			// name covers every legitimate mention case.
			$users = get_users(
				array(
					'search'         => '*' . $q . '*',
					'search_columns' => array( 'user_nicename', 'user_login', 'display_name' ),
					'exclude'        => $blocked_ids,
					'number'         => 10,
					'orderby'        => 'display_name',
				)
			);
		}

		$out = array();
		foreach ( $users as $u ) {
			$out[] = array(
				'id'           => (int) $u->ID,
				// The handle is user_nicename - the string the mention parser
				// resolves, and the field the whole Wbcom family agrees on.
				// Offering user_login here let the typeahead insert a mention
				// the server could not resolve whenever the two differ (a login
				// of `john.smith` has the nicename `john-smith`).
				'handle'       => \Jetonomy\user_handle( $u ),
				// Kept for third-party consumers that already read it, but the
				// handle too: user_login is an email on email-as-username sites.
				'login'        => \Jetonomy\user_handle( $u ),
				// RAW on purpose: the mention picker renders name and handle as
				// two separate fields (composer.js jt-mention-name /
				// jt-mention-login), so applying the "both" mode here would
				// print the handle twice.
				'display_name' => $u->display_name,
				'avatar_url'   => \Jetonomy\Avatar::display_url( $u->ID, 48 ),
			);
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * GET /users/me — Return the authenticated user's full profile.
	 */
	public function get_current_user( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$wp_user = get_userdata( $user_id );
		if ( ! $wp_user ) {
			return $this->not_found( 'User' );
		}

		$profile      = UserProfile::find_or_create( $user_id );
		$trust_level  = (int) ( $profile->trust_level ?? 0 );
		$spaces_count = SpaceMember::count_user_spaces( $user_id );

		$response = new WP_REST_Response(
			array_merge(
				$this->prepare_profile( $profile ),
				array(
					'user_login'               => $wp_user->user_login,
					'email'                    => $wp_user->user_email,
					'display_name'             => \Jetonomy\user_display_name( $wp_user ),
					// The names PATCH display_name accepts, so a client can offer a picker.
					'display_name_choices'     => array_values( \Jetonomy\display_name_choices( $wp_user ) ),
					'trust_level_name'         => Trust_Levels::name( $trust_level ),
					'trust_level_label'        => Trust_Levels::label( $trust_level ),
					'spaces_joined_count'      => $spaces_count,
					'settings'                 => UserProfile::get_settings( $user_id ),
					'email_opt_out'            => (bool) get_user_meta( $user_id, 'jetonomy_email_opt_out', true ),
					// The rows the member's notification settings offer (website and app alike), with their current
					// values; PATCH notification_preferences saves them. Empty when a host (BuddyNext) owns the choices.
					'notification_preferences' => \Jetonomy\host_owns( 'notification_prefs' ) ? array() : \Jetonomy\member_notification_prefs( $user_id ),
					'show_online'              => ! UserProfile::hides_online( $user_id ),
					// What this member may actually do. A headless client cannot
					// call user_can(), so without this the app has no way to know
					// an administrator IS an administrator — every moderation and
					// admin surface stays hidden even from the site owner. The
					// server remains the real gate (each admin route still checks
					// the cap); this only tells the client what to render.
					'is_admin'                 => user_can( $user_id, 'manage_options' ),
					'capabilities'             => \Jetonomy\Permissions\Capabilities::map_for_user( $user_id ),
					// Same gate POST /spaces enforces (admin-saved creation roles), so clients render the control from the answer.
					'can_create_spaces'        => \Jetonomy\Permissions\Capabilities::can_create_space_frontend( (int) $user_id ),
				)
			),
			200
		);
		// Client-tier only: app screen mounts re-fetch /users/me
		// constantly; a short private cache absorbs the churn without a
		// server-side payload cache stacking over the row caches.
		$response->header( 'Cache-Control', 'private, max-age=30' );
		return $response;
	}

	/**
	 * GET /users/{id} — Return a public profile (no sensitive data).
	 */
	public function get_item( $request ) {
		$id = absint( $request->get_param( 'id' ) );

		$wp_user = get_userdata( $id );
		if ( ! $wp_user ) {
			return $this->not_found( 'User' );
		}

		$profile     = UserProfile::find_public( $id ); // Counts exclude anonymous items.
		$trust_level = (int) ( $profile->trust_level ?? 0 );

		$data = array(
			'id'                => $id,
			'display_name'      => \Jetonomy\user_display_name( $wp_user ),
			'trust_level'       => $trust_level,
			'trust_level_name'  => Trust_Levels::name( $trust_level ),
			'trust_level_label' => Trust_Levels::label( $trust_level ),
			'reputation'        => (int) ( $profile->reputation ?? 0 ),
			'post_count'        => (int) ( $profile->post_count ?? 0 ),
			'reply_count'       => (int) ( $profile->reply_count ?? 0 ),
			'bio'               => $profile->bio ?? null,
			// avatar_url = the raw stored upload (null when none) for the edit flow;
			// avatar_display = the resolved render value ('' => client shows initials).
			'avatar_url'        => $profile->avatar_url ?? null,
			'avatar_display'    => ( $profile->avatar_url ?? '' ) ?: \Jetonomy\Avatar::display_url( $id, 96 ),
			'created_at'        => $wp_user->user_registered ?? null,
			'last_seen_at'      => UserProfile::last_seen_for_viewer( $id, $profile->last_seen_at ?? null ),
			// Has the CURRENT viewer blocked this profile? Backs the app's
			// Block/Unblock button. blocked_ids() is memoized per-request, so
			// this is never a fresh query. Always false for guests.
			'is_blocked'        => in_array( $id, \Jetonomy\Models\BlockedUser::blocked_ids( get_current_user_id() ), true ),

			/*
			 * Additive (1.9.4): is this member currently restricted, and how?
			 *
			 * The members LIST already carried this ("most-severe active
			 * restriction", see list_members) so that list could badge banned and
			 * silenced members. The single-user payload did not, so the profile
			 * screen had no way to know - and the app drew its Ban control
			 * identically before and after a ban landed, giving the moderator no
			 * feedback that their action had taken and inviting them to press it
			 * again.
			 *
			 * null when unrestricted. Same server-owned-rule, server-published-flag
			 * pattern as can_block_author and can_downvote.
			 */
			'restriction'       => $this->restriction_for_viewer( $id ),
			// Server-authoritative ban eligibility (viewer must moderate; staff
			// and self are never bannable) so the profile screen hides Ban on an
			// admin (ban button shown for administrators).
			'can_ban'           => get_current_user_id() > 0
				&& current_user_can( 'jetonomy_moderate' )
				&& $id !== get_current_user_id()
				&& ! user_can( $id, 'manage_options' )
				&& ! user_can( $id, 'jetonomy_moderate' ),
		);

		/**
		 * Filter the REST response data for a single user.
		 *
		 * @param array    $data    Prepared response data.
		 * @param \WP_User $wp_user WordPress user object.
		 * @param mixed    $request WP_REST_Request or null.
		 */
		$data = apply_filters( 'jetonomy_rest_prepare_user', $data, $wp_user, $request );

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * GET /users/by-login/{login} — Return a public profile by username.
	 */
	public function get_by_login( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// REST path segments arrive still URL-encoded (@ as %40, space as %20),
		// and sanitize_user() strips octets, so decode before sanitizing. The
		// header hover card passes the /u/{nicename} slug, which differs from
		// the login for usernames like name@example.com, so fall back to it.
		$raw     = (string) $request->get_param( 'login' );
		$wp_user = \Jetonomy\profile_user( $raw );
		if ( ! $wp_user ) {
			return $this->not_found( 'User' );
		}

		$id          = (int) $wp_user->ID;
		$profile     = UserProfile::find_public( $id ); // Counts exclude anonymous items.
		$trust_level = (int) ( $profile->trust_level ?? 0 );

		$data = array(
			'id'                => $id,
			'display_name'      => \Jetonomy\user_display_name( $wp_user ),
			'trust_level'       => $trust_level,
			'trust_level_name'  => Trust_Levels::name( $trust_level ),
			'trust_level_label' => Trust_Levels::label( $trust_level ),
			'reputation'        => (int) ( $profile->reputation ?? 0 ),
			'post_count'        => (int) ( $profile->post_count ?? 0 ),
			'reply_count'       => (int) ( $profile->reply_count ?? 0 ),
			'bio'               => $profile->bio ?? null,
			'avatar_url'        => $profile->avatar_url ?? null,
			'avatar_display'    => ( $profile->avatar_url ?? '' ) ?: \Jetonomy\Avatar::display_url( $id, 96 ),
			'created_at'        => $wp_user->user_registered ?? null,
			'last_seen_at'      => UserProfile::last_seen_for_viewer( $id, $profile->last_seen_at ?? null ),
			'is_blocked'        => in_array( $id, \Jetonomy\Models\BlockedUser::blocked_ids( get_current_user_id() ), true ),

			/*
			 * Additive (1.9.4): is this member currently restricted, and how?
			 *
			 * The members LIST already carried this ("most-severe active
			 * restriction", see list_members) so that list could badge banned and
			 * silenced members. The single-user payload did not, so the profile
			 * screen had no way to know - and the app drew its Ban control
			 * identically before and after a ban landed, giving the moderator no
			 * feedback that their action had taken and inviting them to press it
			 * again.
			 *
			 * null when unrestricted. Same server-owned-rule, server-published-flag
			 * pattern as can_block_author and can_downvote.
			 */
			'restriction'       => $this->restriction_for_viewer( $id ),
			// Server-authoritative ban eligibility (viewer must moderate; staff
			// and self are never bannable) so the profile screen hides Ban on an
			// admin (ban button shown for administrators).
			'can_ban'           => get_current_user_id() > 0
				&& current_user_can( 'jetonomy_moderate' )
				&& $id !== get_current_user_id()
				&& ! user_can( $id, 'manage_options' )
				&& ! user_can( $id, 'jetonomy_moderate' ),
		);

		/** This filter is documented in includes/api/class-users-controller.php */
		$data = apply_filters( 'jetonomy_rest_prepare_user', $data, $wp_user, $request );

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * PATCH /users/me — Update the authenticated user's profile.
	 */
	public function update_current_user( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Name parts are checked together with display_name before anything is
		// written, so a refused display name leaves the whole profile untouched
		// instead of saving half the form.
		$name_parts = array();
		foreach ( array( 'first_name', 'last_name', 'nickname' ) as $meta_key ) {
			if ( null !== $request->get_param( $meta_key ) ) {
				$name_parts[ $meta_key ] = sanitize_text_field( (string) $request->get_param( $meta_key ) );
			}
		}

		// display_name must be one the member already owns: any string would let a member
		// publish as "Administrator", take another member's exact name, and override the
		// value the owner picked in wp-admin - site-wide, not just in the forum. It is
		// checked against the name parts in this request, so setting a first name and
		// selecting "First Last" in one save works.
		$display_name = sanitize_text_field( (string) $request->get_param( 'display_name' ) );
		if ( '' !== $display_name ) {
			$wp_user_now = get_userdata( $user_id );
			$allowed     = $wp_user_now ? \Jetonomy\display_name_choices( $wp_user_now, $name_parts ) : array();
			if ( ! in_array( $display_name, $allowed, true ) ) {
				return new WP_Error(
					'jetonomy_invalid_display_name',
					__( 'Choose a display name from your own name fields.', 'jetonomy' ),
					array(
						'status'  => 400,
						'allowed' => $allowed,
					)
				);
			}
		}

		$profile_data = array();

		if ( null !== $request->get_param( 'bio' ) ) {
			$profile_data['bio'] = sanitize_textarea_field( (string) $request->get_param( 'bio' ) );
		}

		if ( null !== $request->get_param( 'avatar_url' ) ) {
			$avatar_url = \Jetonomy\http_url( (string) $request->get_param( 'avatar_url' ) );
			if ( null === $avatar_url ) {
				return \Jetonomy\invalid_url_error( 'avatar_url' );
			}
			$current = UserProfile::find_by_user( $user_id );
			if ( ! \Jetonomy\Permissions\Capabilities::can_set_image( $avatar_url, (string) ( $current->avatar_url ?? '' ), $user_id ) ) {
				return new WP_Error( 'jetonomy_forbidden', __( 'You do not have permission to upload a profile picture.', 'jetonomy' ), array( 'status' => 403 ) );
			}
			$profile_data['avatar_url'] = $avatar_url;
		}

		// Handle notification_preferences — merge into existing settings JSON.
		if ( null !== $request->get_param( 'notification_preferences' ) ) {
			$notif_input = $request->get_param( 'notification_preferences' );
			if ( is_array( $notif_input ) ) {
				$existing     = UserProfile::find_by_user( $user_id );
				$cur_settings = $existing ? json_decode( $existing->settings ?? '{}', true ) : array();
				if ( ! is_array( $cur_settings ) ) {
					$cur_settings = array(); }

				// Every notifiable type, from the one list the admin screens use, or a
				// toggle is silently dropped on save. Types sent are merged over the
				// stored map: a partial PATCH, or an unsubscribe link's email-off, survives.
				$valid_types = array_merge( array_keys( \Jetonomy\Admin\Admin::email_types() ), array( 'message' ) );
				$prefs       = is_array( $cur_settings['notifications'] ?? null ) ? $cur_settings['notifications'] : array();
				foreach ( $notif_input as $type => $channels ) {
					if ( ! in_array( $type, $valid_types, true ) || ! is_array( $channels ) ) {
						continue;
					}
					foreach ( array( 'web', 'email' ) as $channel ) {
						if ( array_key_exists( $channel, $channels ) ) {
							$prefs[ $type ][ $channel ] = ! empty( $channels[ $channel ] );
						}
					}
				}
				$cur_settings['notifications'] = $prefs;
				$profile_data['settings']      = wp_json_encode( $cur_settings );
			}
		}

		// Master email opt-out (global kill-switch the verification reminder
		// and future digests honour). Stored as user meta, not in the
		// settings JSON, because the reminder reads get_user_meta directly.
		if ( null !== $request->get_param( 'email_opt_out' ) ) {
			if ( $request->get_param( 'email_opt_out' ) ) {
				update_user_meta( $user_id, 'jetonomy_email_opt_out', 1 );
			} else {
				delete_user_meta( $user_id, 'jetonomy_email_opt_out' );
			}
		}

		// "Show when I'm online". Stored as the hide flag so the default (no key) means visible. Only on sites without
		// BuddyNext, which owns presence settings; flushing the cached verdict makes the change show at once.
		if ( null !== $request->get_param( 'show_online' ) && UserProfile::online_choice_available() ) {
			if ( $request->get_param( 'show_online' ) ) {
				delete_user_meta( $user_id, 'jetonomy_hide_online' );
			} else {
				update_user_meta( $user_id, 'jetonomy_hide_online', 1 );
			}
			\Jetonomy\Cache::delete( 'online_' . $user_id );
		}

		foreach ( $name_parts as $meta_key => $value ) {
			update_user_meta( $user_id, $meta_key, $value );
		}
		if ( '' !== $display_name ) {
			wp_update_user(
				array(
					'ID'           => $user_id,
					'display_name' => $display_name,
				)
			);
		}

		if ( ! empty( $profile_data ) ) {
			$profile_data['updated_at'] = \Jetonomy\now();
			UserProfile::update_profile( $user_id, $profile_data );
		}

		// Always update last_seen.
		UserProfile::update_last_seen( $user_id );

		$wp_user = get_userdata( $user_id );
		$profile = UserProfile::find_or_create( $user_id );

		return new WP_REST_Response(
			array_merge(
				$this->prepare_profile( $profile ),
				array(
					'email'             => $wp_user->user_email,
					'display_name'      => \Jetonomy\user_display_name( $wp_user ),
					'trust_level_name'  => Trust_Levels::name( (int) ( $profile->trust_level ?? 0 ) ),
					'trust_level_label' => Trust_Levels::label( (int) ( $profile->trust_level ?? 0 ) ),
					'settings'          => UserProfile::get_settings( $user_id ),
					'email_opt_out'     => (bool) get_user_meta( $user_id, 'jetonomy_email_opt_out', true ),
					'show_online'       => ! UserProfile::hides_online( $user_id ),
				)
			),
			200
		);
	}

	/**
	 * DELETE /users/me — Permanently delete the authenticated user's account.
	 *
	 * Apple Guideline 5.1.1(v) / GDPR Art. 17. Body:
	 *   { password?: string, confirm: "DELETE", delete_content?: bool }
	 *
	 * Content policy defaults to ANONYMIZE, not hard-delete. This is already
	 * the plugin's shipped, tested contract — Privacy::erase_data() (GDPR
	 * eraser) and Privacy::on_user_delete() (this route, via wp_delete_user())
	 * both reassign authored posts/replies/revisions to the author_id = 0
	 * tombstone rather than deleting the rows. A hard-deleting account-delete
	 * route would contradict the plugin's own eraser, and hard-delete also
	 * destroys OTHER members' data: deleting a member's topic deletes the
	 * thread N other members replied in, orphaning their replies and
	 * drifting the denormalized counters. Apple's requirement is to delete
	 * the ACCOUNT, not the content; GDPR Art. 17 covers personal data, and
	 * pseudonymized (author_id = 0) content satisfies it — Art. 17(3)
	 * additionally permits retention for freedom of expression. `delete_content:
	 * true` is an explicit, non-default opt-in for a member who wants their
	 * own posts/replies actually removed too.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_account( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Refuse admins outright — deleting the last administrator from a
		// phone is a foot-gun with no upside. Site owners manage their own
		// account from wp-admin's Users screen.
		if ( current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'jetonomy_admin_must_use_wp_admin',
				__( 'Site administrators can\'t delete their account from the app. Use the WordPress admin Users screen instead.', 'jetonomy' ),
				array( 'status' => 403 )
			);
		}

		if ( ! self::check_rate_limit( 'delete_account', 5, HOUR_IN_SECONDS ) ) {
			return new WP_Error(
				'jetonomy_rate_limited',
				__( 'Too many attempts. Please wait a while and try again.', 'jetonomy' ),
				array( 'status' => 429 )
			);
		}

		$wp_user = get_userdata( $user_id );
		if ( ! $wp_user ) {
			return $this->not_found( 'User' );
		}

		// "Type DELETE to confirm" is the only guard available to accounts
		// with no usable password (SSO / social login) and is always required.
		$confirm = (string) $request->get_param( 'confirm' );
		if ( ! hash_equals( 'DELETE', $confirm ) ) {
			return new WP_Error(
				'jetonomy_confirm_required',
				__( 'Type DELETE to confirm you want to permanently delete your account.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// SSO / social-login accounts are commonly provisioned with no usable
		// WP password — an empty user_pass is the detectable signal. Those
		// accounts rely on the confirm check above only; every other account
		// must additionally prove the current password.
		$has_password = '' !== (string) $wp_user->user_pass;
		if ( $has_password ) {
			$password = (string) $request->get_param( 'password' );
			if ( '' === $password || ! wp_check_password( $password, $wp_user->user_pass, $user_id ) ) {
				return new WP_Error(
					'jetonomy_bad_password',
					__( 'That password is incorrect.', 'jetonomy' ),
					array( 'status' => 403 )
				);
			}
		}

		$delete_content = (bool) $request->get_param( 'delete_content' );

		if ( $delete_content ) {
			$this->hard_delete_authored_content( $user_id );
		}

		// Preserve uploaded media by default. wp_delete_user( $uid, null )
		// would otherwise hard-delete every 'attachment' post this user
		// owns (core default: delete_with_user = true for attachments) even
		// though their (anonymized, surviving) replies still reference those
		// images. Captured before the delete call, reassigned afterward.
		$attachment_ids = array();
		if ( ! $delete_content ) {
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
			add_filter( 'post_types_to_delete_with_user', array( $this, 'exclude_attachments_from_user_delete' ) );
		}

		$deleted = $this->delete_wp_account( $user_id );

		if ( ! $delete_content ) {
			remove_filter( 'post_types_to_delete_with_user', array( $this, 'exclude_attachments_from_user_delete' ) );
			$this->reassign_attachments_to_tombstone( $attachment_ids );
		}

		if ( ! $deleted ) {
			return new WP_Error(
				'jetonomy_delete_account_failed',
				__( "We couldn't delete your account. Please try again or contact support.", 'jetonomy' ),
				array( 'status' => 500 )
			);
		}

		// End the session — the account (and any cookie tied to it) is gone.
		wp_clear_auth_cookie();

		return new WP_REST_Response(
			array(
				'deleted'        => true,
				'user_id'        => $user_id,
				'content_policy' => $delete_content ? 'deleted' : 'anonymized',
			),
			200
		);
	}

	/**
	 * Hard-delete every post/reply this user authored — the `delete_content:
	 * true` opt-in only. Routed through the SAME REST endpoints a member uses
	 * to delete their own content one at a time (DELETE /posts/{id},
	 * DELETE /replies/{id}) via an internal rest_do_request(), rather than
	 * calling Post::delete() / Reply::delete() directly. Those controllers
	 * are the only place that both decrements space/user counters
	 * (Post::update()/Reply::update() detect the publish→trash transition)
	 * AND fires jetonomy_after_delete_post / jetonomy_after_delete_reply,
	 * which the Pro attachments extension listens to for its own cleanup —
	 * calling the bare model delete() would silently skip both.
	 */
	private function hard_delete_authored_content( int $user_id ): void {
		// Scale note: this loop is synchronous inside the account-deletion
		// request, one rest_do_request() per authored row. Fine for a typical
		// member; a heavy contributor with thousands of posts could push the
		// request close to PHP's execution-time limit. delete_content is an
		// explicit, non-default opt-in — acceptable for v1. If this becomes a
		// real-world timeout, move it to a background job (Action Scheduler)
		// per the plugin's background-jobs standard rather than inlining a
		// batch/cursor here.
		foreach ( \Jetonomy\Models\Post::ids_by_author( $user_id ) as $post_id ) {
			rest_do_request( new WP_REST_Request( 'DELETE', '/jetonomy/v1/posts/' . $post_id ) );
		}

		foreach ( \Jetonomy\Models\Reply::ids_by_author( $user_id ) as $reply_id ) {
			rest_do_request( new WP_REST_Request( 'DELETE', '/jetonomy/v1/replies/' . $reply_id ) );
		}
	}

	/**
	 * Delete (or, on multisite, remove-from-site) the WP account itself.
	 *
	 * Single-site: wp_delete_user(). Multisite: defaults to
	 * remove_user_from_blog() for JUST this site — wp_delete_user() would
	 * remove the account from the ENTIRE network, which is almost never what
	 * a single community site owner wants or is authorized to decide for a
	 * shared network account. A network that genuinely owns its users (one
	 * community = one network) can opt into the network-wide delete via the
	 * `jetonomy_delete_account_network_wide` filter.
	 *
	 * Both remove_user_from_blog() and wpmu_delete_user() are hooked to
	 * Jetonomy's Privacy::on_user_delete() (both free and Pro — see
	 * class-privacy.php), so table cleanup happens automatically regardless
	 * of which path runs.
	 *
	 * @param int $user_id
	 * @return bool
	 */
	private function delete_wp_account( int $user_id ): bool {
		if ( is_multisite() ) {
			/**
			 * Whether account deletion should remove the member from the
			 * ENTIRE multisite network rather than just the current site.
			 * Default false: a shared network account is not this site's to
			 * fully delete. Flip to true only when this community owns the
			 * whole network (one community = one network).
			 *
			 * @since 1.7.1
			 * @param bool $network_wide Default false.
			 * @param int  $user_id      Account being deleted.
			 */
			$network_wide = (bool) apply_filters( 'jetonomy_delete_account_network_wide', false, $user_id );

			if ( $network_wide ) {
				if ( ! function_exists( 'wpmu_delete_user' ) ) {
					require_once ABSPATH . 'wp-admin/includes/ms.php';
				}
				return (bool) wpmu_delete_user( $user_id );
			}

			$result = remove_user_from_blog( $user_id, get_current_blog_id() );
			return ! is_wp_error( $result );
		}

		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		return (bool) wp_delete_user( $user_id );
	}

	/**
	 * `post_types_to_delete_with_user` filter callback — strips 'attachment'
	 * so wp_delete_user()/wpmu_delete_user() leave the leaver's uploaded
	 * media in place. Public: WP's call_user_func() invokes filter callbacks
	 * from outside the class, which fails on private/protected methods.
	 */
	public function exclude_attachments_from_user_delete( array $post_types ): array {
		return array_values( array_diff( $post_types, array( 'attachment' ) ) );
	}

	/**
	 * Reassign the leaver's preserved attachments to the author_id = 0
	 * tombstone (same convention as ANON_TABLES) so their surviving,
	 * anonymized posts/replies keep working images instead of pointing at a
	 * deleted account.
	 *
	 * @param int[] $attachment_ids
	 */
	private function reassign_attachments_to_tombstone( array $attachment_ids ): void {
		if ( empty( $attachment_ids ) ) {
			return;
		}

		global $wpdb;
		$ids          = array_map( 'absint', $attachment_ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = 0 WHERE ID IN ({$placeholders})", ...$ids ) );

		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
	}

	/**
	 * Args for DELETE /users/me.
	 */
	private function get_delete_account_args(): array {
		return array(
			'password'       => array(
				'type'     => 'string',
				'required' => false,
			),
			'confirm'        => array(
				'type'     => 'string',
				'required' => true,
			),
			'delete_content' => array(
				'type'     => 'boolean',
				'required' => false,
				'default'  => false,
			),
		);
	}

	/**
	 * GET /users/{id}/posts — Paginated list of posts by a user.
	 */
	public function get_user_posts( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = absint( $request->get_param( 'id' ) );

		if ( ! get_userdata( $id ) ) {
			return $this->not_found( 'User' );
		}

		$pagination = $this->get_pagination( $request );
		$limit      = (int) $pagination['limit'];
		$offset     = (int) $pagination['offset'];

		// Post::list_by_author() applies the viewer's space access, the per-post
		// is_private gate and their blocks. is_anonymous = 0 is an anonymity
		// guard: an anonymous post must never surface on the real author's
		// public profile stream, even to the author themselves - that would
		// deanonymize it by correlation.
		$posts = \Jetonomy\Models\Post::list_by_author( $id, $limit, $offset );
		$total = \Jetonomy\Models\Post::count_by_author( $id );

		// Match the feed's batch author enrichment (base controller) so profile post
		// cards render the author avatar/name instead of a blank "?" row — the same
		// prepared shape /feed returns.
		$posts = $this->enrich_with_author( $posts, 'author_id' );
		// Batch viewer state too — prepare_post() otherwise runs 2 point
		// queries per row for the bookmark/vote flags.
		$posts = $this->enrich_viewer_state( $posts );
		$items = array_map( array( $this, 'prepare_post' ), $posts );

		return $this->paginated_response(
			$items,
			array(
				'total'  => $total,
				'offset' => $offset,
			)
		);
	}

	/**
	 * Format a UserProfile row for API output.
	 */
	private function prepare_profile( ?object $profile ): array {
		$data = array(
			'id'             => (int) ( $profile->user_id ?? 0 ),
			'user_id'        => (int) ( $profile->user_id ?? 0 ),
			'reputation'     => (int) ( $profile->reputation ?? 0 ),
			'post_count'     => (int) ( $profile->post_count ?? 0 ),
			'reply_count'    => (int) ( $profile->reply_count ?? 0 ),
			'trust_level'    => (int) ( $profile->trust_level ?? 0 ),
			'bio'            => $profile->bio ?? null,
			'avatar_url'     => $profile->avatar_url ?? null,
			'avatar_display' => ( $profile->avatar_url ?? '' ) ?: \Jetonomy\Avatar::display_url( (int) ( $profile->user_id ?? 0 ), 96 ),
			'last_seen_at'   => UserProfile::last_seen_for_viewer( (int) ( $profile->user_id ?? 0 ), $profile->last_seen_at ?? null ),
			'created_at'     => $profile->created_at ?? null,
			'updated_at'     => $profile->updated_at ?? null,
		);

		/**
		 * Filter the user profile REST response. Extensions (e.g. custom-fields)
		 * use this to append per-user payload (custom field values, badges, etc.).
		 *
		 * @since 1.4.1
		 * @param array $data    Prepared profile response data.
		 * @param array $context { object_type: 'user', object_id: int }
		 */
		$data = apply_filters(
			'jetonomy_profile_response',
			$data,
			array(
				'object_type' => 'user',
				'object_id'   => (int) ( $profile->user_id ?? 0 ),
			)
		);

		return $data;
	}


	/**
	 * Args for PATCH /users/me.
	 */
	private function get_update_args(): array {
		return array(
			'display_name'  => array(
				'type'     => 'string',
				'required' => false,
			),
			'first_name'    => array(
				'type'     => 'string',
				'required' => false,
			),
			'last_name'     => array(
				'type'     => 'string',
				'required' => false,
			),
			'nickname'      => array(
				'type'     => 'string',
				'required' => false,
			),
			'bio'           => array(
				'type'     => 'string',
				'required' => false,
			),
			'avatar_url'    => array(
				'type'     => 'string',
				'required' => false,
				// No 'format' => 'uri': WordPress would esc_url_raw() it first, turning
				// javascript:/data: into '' (= clear). The handler validates the raw input.
			),
			'email_opt_out' => array(
				'type'     => 'boolean',
				'required' => false,
			),
			'show_online'   => array(
				'type'     => 'boolean',
				'required' => false,
			),
		);
	}

	/**
	 * A member's active restriction, for staff and for the member themself.
	 *
	 * Silences and bans are moderation records. Anyone else, guests included,
	 * gets null, as if the member were unrestricted.
	 *
	 * @param int $id Member.
	 * @return string|null Restriction type, or null.
	 */
	private function restriction_for_viewer( int $id ): ?string {
		$viewer = get_current_user_id();
		if ( ! $viewer || ( $viewer !== $id && ! current_user_can( 'jetonomy_moderate' ) ) ) {
			return null;
		}
		return \Jetonomy\Models\Restriction::active_map_for_users( array( $id ) )[ $id ] ?? null;
	}
}
