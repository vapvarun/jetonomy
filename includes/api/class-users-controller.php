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
					'allow_paused'        => true,
				),
			)
		);

		// The member's own deletion (Account Deletion Standard): status, start (same as DELETE /users/me), cancel.
		register_rest_route(
			$this->namespace,
			'/account/delete',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_account_deletion' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'delete_account' ),
					'permission_callback' => REST_Auth::auth_mutation(
						'read',
						array(
							'allow_banned'     => true,
							'allow_unverified' => true,
						)
					),
					'args'                => $this->get_delete_account_args(),
					'allow_paused'        => true,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/account/delete/cancel',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_account_deletion' ),
				'allow_paused'        => true,
				'permission_callback' => REST_Auth::auth_mutation(
					'read',
					array(
						'allow_banned'     => true,
						'allow_unverified' => true,
					)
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
				'permission_callback' => array( REST_Auth::class, 'member_read' ),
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
		if ( ! current_user_can( 'jetonomy_moderate' ) ) {
			return $this->permission_error();
		}
		return REST_Auth::community_forbidden( $user_id ) ?? true;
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
		// Members paused for deletion are not offered either (2.2.3); both branches below share this exclude list.
		$blocked_ids = array_values( array_unique( array_merge( \Jetonomy\Models\BlockedUser::blocked_ids( get_current_user_id() ), \Jetonomy\Privacy::hidden_author_ids( get_current_user_id() ) ) ) );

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
					// The parts those choices are built from, so a client can show and edit them (PATCH takes all three):
					// without them a member who picks another name cannot rebuild the old one in the app.
					'first_name'               => (string) get_user_meta( $user_id, 'first_name', true ),
					'last_name'                => (string) get_user_meta( $user_id, 'last_name', true ),
					'nickname'                 => (string) get_user_meta( $user_id, 'nickname', true ),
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
		return $this->etag_response( $request, $response );
	}

	/**
	 * GET /users/{id} — Return a public profile (no sensitive data).
	 */
	public function get_item( $request ) {
		$id = absint( $request->get_param( 'id' ) );

		$wp_user = get_userdata( $id );
		if ( ! $wp_user || in_array( $id, \Jetonomy\Privacy::hidden_author_ids( get_current_user_id() ), true ) ) {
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
			// WordPress stores "A & B" as "A &amp; B", and a form or app sends it back as typed: compare as text, save the allowed name.
			$match = array_search( \Jetonomy\plain_text( $display_name ), array_map( '\Jetonomy\plain_text', $allowed ), true );
			if ( false === $match ) {
				return new WP_Error(
					'jetonomy_invalid_display_name',
					__( 'Choose a display name from your own name fields.', 'jetonomy' ),
					array(
						'status'  => 400,
						'allowed' => $allowed,
					)
				);
			}
			$display_name = $allowed[ $match ];
		}

		$profile_data = array();

		if ( null !== $request->get_param( 'bio' ) ) {
			// Cleaned once, where it is stored (UserProfile::update_profile()).
			$profile_data['bio'] = (string) $request->get_param( 'bio' );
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
	 * POST /account/delete (and DELETE /users/me, kept for app builds before 2.2.3) — "Delete my account".
	 *
	 * Apple Guideline 5.1.1(v) / GDPR Art. 17. Body: { password } or { method: "email" } (a `confirm` from older apps is
	 * ignored). A correct password files the core remove_personal_data request confirmed and pauses the account for the
	 * wait at once; "email" sends the core confirmation link instead, and opening it starts the wait. Both are limited
	 * per member. After the wait (default 7 days, Cancel deletion restores it) Jetonomy's delete job removes everything
	 * they posted and the account (Account Deletion Standard, owner 2026-12-29). There is no choice on screen.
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

		$wp_user = get_userdata( $user_id );
		if ( ! $wp_user ) {
			return $this->not_found( 'User' );
		}

		// "I don't know my password" (social sign-in, or forgotten): email the confirmation link; opening it starts the
		// wait. Its own per-user limit, so link requests can't use up password tries or the other way round.
		$by_email = 'email' === $request->get_param( 'method' );
		if ( ! self::check_rate_limit( $by_email ? 'delete_account_email' : 'delete_account', $by_email ? 3 : 5, HOUR_IN_SECONDS, 'user:' . $user_id ) ) {
			return new WP_Error(
				'jetonomy_rate_limited',
				__( 'Too many attempts. Please wait a while and try again.', 'jetonomy' ),
				array( 'status' => 429 )
			);
		}

		// The password stops someone holding an unlocked phone or a copied app session. Counted above, before the check.
		if ( ! $by_email ) {
			$password = (string) $request->get_param( 'password' );
			if ( '' === (string) $wp_user->user_pass ) {
				return new WP_Error(
					'jetonomy_bad_password',
					__( 'Your account has no password. Choose "I don\'t know my password" and we\'ll email you a link to confirm.', 'jetonomy' ),
					array( 'status' => 403 )
				);
			}
			if ( '' === $password || ! wp_check_password( $password, $wp_user->user_pass, $user_id ) ) {
				return new WP_Error(
					'jetonomy_bad_password',
					__( 'That password is incorrect. If you don\'t know it, choose "I don\'t know my password".', 'jetonomy' ),
					array( 'status' => 403 )
				);
			}
		}

		// WordPress's own erasure request, confirmed now (password) or by the emailed link. The account is then paused
		// for the wait and deleted with everything they posted (Privacy::start_wait). Nothing is deleted by this call.
		$filed = \Jetonomy\Privacy::request_account_deletion( $wp_user, ! $by_email );
		if ( is_wp_error( $filed ) && 'jetonomy_delete_use_password' === $filed->get_error_code() ) {
			return $filed;
		}
		if ( is_wp_error( $filed ) ) {
			// The request is kept when only the email failed, so trying again resends it.
			$mail = 'privacy_email_error' === $filed->get_error_code();
			return new WP_Error(
				$mail ? 'jetonomy_delete_account_email_failed' : 'jetonomy_delete_account_failed',
				$mail
					? __( "We couldn't send the confirmation email. Please try again in a moment, or contact the site owner.", 'jetonomy' )
					: __( "We couldn't start deleting your account. Please try again or contact the site owner.", 'jetonomy' ),
				array( 'status' => 500 )
			);
		}
		return new WP_REST_Response( $this->deletion_payload( $filed ), 200 );
	}

	/**
	 * GET /account/delete — where the signed-in member's own deletion stands, for the app's Settings.
	 */
	public function get_account_deletion(): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$response = new WP_REST_Response( $this->deletion_payload( \Jetonomy\Privacy::deletion_status( $user_id ) ), 200 );
		$response->header( 'Cache-Control', 'private, no-cache' );
		return $response;
	}

	/**
	 * POST /account/delete/cancel — Cancel deletion: unpauses the account and withdraws the request, before the
	 * deleting starts.
	 */
	public function cancel_account_deletion(): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$done = \Jetonomy\Privacy::cancel_account_deletion( $user_id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$data            = $this->deletion_payload( \Jetonomy\Privacy::deletion_status( $user_id ) );
		$data['message'] = __( 'Deletion cancelled. Your account is back to normal.', 'jetonomy' );
		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * The member-facing shape of Privacy::deletion_status(), with the site's own words.
	 *
	 * @param array{status:string,request_id:int,delete_after:int,can_cancel:bool} $state Status.
	 */
	private function deletion_payload( array $state ): array {
		$after   = (int) $state['delete_after'];
		$message = '';
		if ( 'pending' === $state['status'] ) {
			$message = __( 'We sent a confirmation link to your email address. Open it to confirm. Nothing is deleted until then.', 'jetonomy' ) . ' ' . \Jetonomy\Privacy::wait_notice( 0 );
		} elseif ( 'scheduled' === $state['status'] ) {
			$message = \Jetonomy\Privacy::wait_notice( $after );
		} elseif ( 'deleting' === $state['status'] ) {
			$message = __( 'Your account and everything you posted are being deleted. This can take a few minutes.', 'jetonomy' );
		}
		return array(
			'status'             => $state['status'],
			'requested'          => 'none' !== $state['status'],
			'deleted'            => false,
			'request_id'         => (int) $state['request_id'],
			'delete_after'       => $after ? gmdate( 'Y-m-d\TH:i:s\Z', $after ) : null,
			'delete_after_label' => $after ? \Jetonomy\date_label( gmdate( 'Y-m-d H:i:s', $after ) ) : '',
			'can_cancel'         => (bool) $state['can_cancel'],
			'message'            => $message,
		);
	}

	/**
	 * Args for DELETE /users/me.
	 */
	private function get_delete_account_args(): array {
		return array(
			'password' => array(
				'type'     => 'string',
				'required' => false,
			),
			'method'   => array(
				'type'     => 'string',
				'enum'     => array( 'password', 'email' ),
				'required' => false,
			),
		);
	}

	/**
	 * GET /users/{id}/posts — Paginated list of posts by a user.
	 */
	public function get_user_posts( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = absint( $request->get_param( 'id' ) );

		if ( ! get_userdata( $id ) || in_array( $id, \Jetonomy\Privacy::hidden_author_ids( get_current_user_id() ), true ) ) {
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
		$profile = $profile ? UserProfile::with_public_counts( array( $profile ) )[0] : null;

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
