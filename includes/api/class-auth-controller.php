<?php
/**
 * Auth REST API controller.
 *
 * Powers the Login block's quick-login (and, in v1.4.0 A.3, quick-register)
 * via REST instead of admin-ajax. Replaces `wp_ajax_nopriv_jetonomy_quick_login`
 * shipped on `Jetonomy\Blocks` — see Phase A of v1.4.0.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Jetonomy\API\REST_Auth;

class Auth_Controller extends Base_Controller {

	protected $rest_base = 'auth';

	public function register_routes() {
		// One door per site: when a host (BuddyNext) owns sign-in and sign-up, its routes serve every client and
		// Jetonomy's account routes do not exist, as with app-connect below. Standalone, or with a host that leaves
		// auth alone, they register as before, so the native-app sign-in keeps working.
		if ( ! \Jetonomy\host_owns( 'auth' ) ) {
			$this->register_account_routes();
		}
		$this->register_session_routes();
	}

	/**
	 * Login, register, lost-password, verify-email and resend-verification: the routes a host that owns auth replaces.
	 */
	private function register_account_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/login',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'login' ),
					'permission_callback' => REST_Auth::auth_public_write(),
					// A member paused for deletion signs in to reach Cancel deletion.
					'allow_paused'        => true,
					'args'                => array(
						// The login and password, by these names (the site's login block) or by the shared app
						// login's (`user` or `username`, `password`); checked for empty in the handler.
						'user_login'         => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'user_password'      => array(
							'required' => false,
							'type'     => 'string',
						),
						'user'               => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'username'           => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'password'           => array(
							'required' => false,
							'type'     => 'string',
						),
						'remember'           => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// Where the site's own form sends a two-factor member back to after the login page.
						'redirect_to'        => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'esc_url_raw',
						),
						'captcha_token'      => array(
							'required' => false,
							'type'     => 'string',
							'default'  => '',
						),
						// Native-app credential mint (App Auth standard J2):
						// when true, a successful sign-in also returns a WP
						// core Application Password for the app to keep.
						'issue_app_password' => array(
							'required' => false,
							'type'     => 'boolean',
							'default'  => false,
						),
						'device_name'        => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'app_id'             => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/register',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'register_user' ),
					'permission_callback' => REST_Auth::auth_public_write(),
					'args'                => array(
						'username'      => array(
							'required' => true,
							'type'     => 'string',
						),
						'email'         => array(
							'required'          => true,
							'type'              => 'string',
							'format'            => 'email',
							'sanitize_callback' => 'sanitize_email',
						),
						'password'      => array(
							'required' => true,
							'type'     => 'string',
						),
						'captcha_token' => array(
							'required' => false,
							'type'     => 'string',
							'default'  => '',
						),
						// Honeypot — must be empty. Bots that auto-fill every
						// field will populate this; real users never see it
						// (rendered with display:none + autocomplete=off in
						// the Login block markup).
						'website'       => array(
							'required' => false,
							'type'     => 'string',
							'default'  => '',
						),
						// Page-loaded timestamp (Unix seconds). Real users
						// take seconds to fill the form; bots submit instantly.
						// Reject anything < 2s or > 1h since the page rendered.
						'loaded_at'     => array(
							'required' => false,
							'type'     => 'integer',
							'default'  => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lost-password',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'lost_password' ),
					'permission_callback' => REST_Auth::auth_public_write(),
					'args'                => array(
						'user_login'    => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'captcha_token' => array(
							'required' => false,
							'type'     => 'string',
							'default'  => '',
						),
					),
				),
			)
		);

		// Verify email — visitor clicks the link in the welcome email
		// and lands on this GET endpoint. We consume the token, mark the
		// account verified, drop the auth cookie, and redirect into the
		// community surface. GET (not POST) so the email link works as a
		// plain href without JS.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/verify-email',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'verify_email' ),
					'permission_callback' => '__return_true',
					// Opened from an email: nothing is required or typed here, so a cut or mistyped link reaches
					// verify_email() and gets its page, not core's JSON refusal. The handler checks both.
					'args'                => array(
						'user_id' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'absint',
						),
						'token'   => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// Resend verification — visitor lost the email, asks for another.
		// Always returns a generic success so the response can't be used
		// to probe which emails have pending accounts.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/resend-verification',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resend_verification' ),
					'permission_callback' => REST_Auth::auth_public_write(),
					'args'                => array(
						'user_login' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * App-connect mint and the nonce refresh: they serve a signed-in session, so they stay whoever owns sign-in.
	 */
	private function register_session_routes(): void {
		// Connect-app bridge mint (Wbcom App Auth standard, phase J3). Only
		// registered when BuddyNext is ABSENT: one door per site — with BN
		// active, BN's bridge and BN's mint endpoint serve every app
		// (Jetonomy joins its scheme allowlist at boot), and this surface
		// must not exist as a second one.
		if ( ! class_exists( '\\BuddyNext\\App\\AppConnectService' ) ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/app-connect',
				array(
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'app_connect' ),
						'permission_callback' => REST_Auth::auth_mutation( 'read' ),
						// A member paused for deletion signs in to the app to reach Cancel deletion.
						'allow_paused'        => true,
						'args'                => array(
							'scheme'       => array(
								'required'          => true,
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_text_field',
							),
							'bridge_token' => array(
								'required'          => true,
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_text_field',
							),
							'app_name'     => array(
								'required'          => false,
								'type'              => 'string',
								'default'           => '',
								'sanitize_callback' => 'sanitize_text_field',
							),
							'app_id'       => array(
								'required'          => false,
								'type'              => 'string',
								'default'           => '',
								'sanitize_callback' => 'sanitize_text_field',
							),
							'state'        => array(
								'required'          => false,
								'type'              => 'string',
								'default'           => '',
								'sanitize_callback' => 'sanitize_text_field',
							),
						),
					),
				)
			);
		}

		// Fresh wp_rest nonce for the current session (1.5.0). The client
		// fetch wrapper (assets/js/jetonomy-rest.js) retries 403
		// rest_cookie_invalid_nonce responses against this route — until now
		// the route didn't exist, so the retry silently 404'd and stale
		// nonces on cached pages ate mutations. Same model as core's
		// admin-ajax `rest-nonce` refresh: the nonce is tied to the caller's
		// existing session cookie, so handing it back to the session owner
		// grants nothing new.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/nonce',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_nonce' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * GET /jetonomy/v1/auth/nonce — fresh wp_rest nonce for this session.
	 *
	 * Chicken-and-egg subtlety: this request itself carries no (valid)
	 * nonce, so core's rest_cookie_check_errors() has already downgraded
	 * the request to user 0 — minting here would produce an ANONYMOUS
	 * nonce that can never verify against the caller's logged-in cookie.
	 * Re-validate the auth cookie directly (the same trust basis core's
	 * own admin-ajax `rest-nonce` refresh uses: cookie alone, no nonce)
	 * and mint for that user. Safe: the response is only a nonce usable
	 * by the same session, and an origin WordPress does not allow is refused:
	 * core's REST CORS headers would let any origin read the answer.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_nonce() {
		// Our own pages send no Origin on this GET. JSONP is read without one.
		if ( ( '' !== get_http_origin() && ! is_allowed_http_origin() ) || isset( $_GET['_jsonp'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this route hands out the nonce.
			return new WP_Error( 'jetonomy_forbidden_origin', __( 'You do not have permission to perform this action.', 'jetonomy' ), array( 'status' => 403 ) );
		}
		if ( ! is_user_logged_in() ) {
			$cookie_user = wp_validate_auth_cookie( '', 'logged_in' );
			if ( $cookie_user ) {
				wp_set_current_user( $cookie_user );
			}
		}

		$response = rest_ensure_response( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
		// A nonce response must never come from a page/CDN cache.
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate' );
		return $response;
	}

	/**
	 * Another plugin's refusal of an account it holds (waiting for approval, say), shown only once the password is right.
	 *
	 * Plugins refuse through wp_authenticate_user, which WordPress runs BEFORE it checks the password. Only codes a
	 * plugin declares on jetonomy_login_held_account_codes pass through: an undeclared refusal (a lockout, a throttle,
	 * an IP block) keeps the generic answer, or checking the password here would let a locked-out guesser tell right
	 * from wrong. A declared refusal on a wrong password also keeps it, so no one learns which accounts exist or wait.
	 *
	 * @param WP_Error $error    What wp_signon() returned.
	 * @param string   $login    Username or email as typed.
	 * @param string   $password Password as typed.
	 * @return WP_Error|null 403 with that refusal's own code and message, or null for the generic answer.
	 */
	private static function refusal_after_right_password( WP_Error $error, string $login, string $password ): ?WP_Error {
		$code = (string) $error->get_error_code();
		/**
		 * Error codes of account holds whose message a member may see once their password is proven right.
		 *
		 * @since 2.2.2
		 *
		 * @param string[] $codes Default none.
		 */
		$held = (array) apply_filters( 'jetonomy_login_held_account_codes', array() );
		if ( '' === $code || ! in_array( $code, array_map( 'strval', $held ), true ) ) {
			return null;
		}
		$account = get_user_by( 'login', $login ) ?: ( is_email( $login ) ? get_user_by( 'email', $login ) : false );
		if ( ! $account || ! wp_check_password( $password, $account->user_pass, $account->ID ) ) {
			return null;
		}
		$message = trim( wp_strip_all_tags( (string) $error->get_error_message( $code ) ) );
		return new WP_Error(
			$code,
			'' !== $message ? $message : __( 'This account cannot sign in right now.', 'jetonomy' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The one answer for a wrong login or password, a blank one, or one core would rewrite.
	 *
	 * @return WP_Error
	 */
	private static function invalid_credentials(): WP_Error {
		return new WP_Error(
			'jetonomy_invalid_credentials',
			__( 'Incorrect username or password.', 'jetonomy' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Transient key of an app sign-in failure bucket (`ip:...` or `typed:...`).
	 *
	 * @param string $bucket Bucket name.
	 * @return string
	 */
	private static function failure_key( string $bucket ): string {
		return 'jt_app_fail_' . md5( wp_salt() . $bucket );
	}

	/**
	 * Has this bucket used up its failed sign-ins in 15 minutes (30 for an `ip:` bucket, 5 for `typed:`; window fixed from the first)?
	 *
	 * @param string $bucket Bucket name.
	 * @return bool
	 */
	private static function is_locked_out( string $bucket ): bool {
		$data = get_transient( self::failure_key( $bucket ) );
		$max  = str_starts_with( $bucket, 'ip:' ) ? 30 : 5;
		return is_array( $data ) && (int) ( $data['count'] ?? 0 ) >= $max && ( time() - (int) ( $data['start'] ?? 0 ) ) < 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Count one rejected credential against a bucket.
	 *
	 * @param string $bucket Bucket name.
	 * @return void
	 */
	private static function record_failure( string $bucket ): void {
		$key   = self::failure_key( $bucket );
		$data  = get_transient( $key );
		$start = is_array( $data ) ? (int) ( $data['start'] ?? 0 ) : 0;
		if ( ! is_array( $data ) || ( time() - $start ) >= 15 * MINUTE_IN_SECONDS ) {
			$data  = array( 'count' => 0 );
			$start = time();
		}
		$data['start'] = $start;
		++$data['count'];
		// ponytail: read-modify-write on a transient, so concurrent bursts all pass without a persistent object cache; upgrade is an atomic counter.
		set_transient( $key, $data, max( 1, 15 * MINUTE_IN_SECONDS - ( time() - $start ) ) );
	}

	/**
	 * Does a second-factor plugin on this site want a step after the password for this member?
	 *
	 * Asked of every member, whoever owns the bridge: each plugin's second step runs after the password check, so
	 * wp_authenticate() succeeds for them. Every plugin is asked through callables inside try/catch, and a plugin
	 * that throws counts as yes. For any plugin not listed here, use `jetonomy_app_password_requires_interactive`
	 * or turn the app's password sign-in off.
	 *
	 * @param \WP_User $user The member who passed the password check.
	 * @param bool     $site True on the site's own form, which asks BuddyNext only whether the member has enrolled:
	 *                       BuddyNext's own login lets a member whose role requires two-step in to enrol.
	 * @return bool
	 */
	private static function has_second_factor( \WP_User $user, bool $site = false ): bool {
		$id   = (int) $user->ID;
		$asks = array(
			static function () use ( $id, $user, $site ): bool {
				if ( ! class_exists( '\\BuddyNext\\Auth\\TwoFactorService' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_enabled' ) ) || ! is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_required_for' ) ) ) {
					return true;
				}
				return (bool) call_user_func( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_enabled' ), $id ) || ( ! $site && (bool) call_user_func( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_required_for' ), $user ) );
			},
			// A plugin whose class is here but whose expected method is not callable is a version we cannot ask: count it as yes.
			static function () use ( $id ): bool {
				if ( ! class_exists( 'Two_Factor_Core' ) ) {
					return false;
				}
				return ! is_callable( array( 'Two_Factor_Core', 'is_user_using_two_factor' ) ) || (bool) call_user_func( array( 'Two_Factor_Core', 'is_user_using_two_factor' ), $id );
			},
			static function () use ( $user ): bool {
				if ( ! class_exists( '\\WordfenceLS\\Controller_Users' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\WordfenceLS\\Controller_Users', 'shared' ) ) ) {
					return true;
				}
				$wf = call_user_func( array( '\\WordfenceLS\\Controller_Users', 'shared' ) );
				if ( ! is_callable( array( $wf, 'has_2fa_active' ) ) || ! is_callable( array( $wf, 'requires_2fa' ) ) ) {
					return true;
				}
				return (bool) $wf->has_2fa_active( $user ) || (bool) $wf->requires_2fa( $user );
			},
			static function () use ( $id ): bool {
				if ( ! class_exists( '\\WP2FA\\Admin\\Helpers\\User_Helper' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_user_using_two_factor' ) ) || ! is_callable( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_enforced' ) ) ) {
					return true;
				}
				return (bool) call_user_func( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_user_using_two_factor' ), $id )
					|| (bool) call_user_func( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_enforced' ), $id, true );
			},
			static function () use ( $id ): bool {
				if ( ! class_exists( 'ITSEC_Two_Factor' ) || ! is_callable( array( 'ITSEC_Two_Factor', 'get_instance' ) ) ) {
					return false;
				}
				$solid = call_user_func( array( 'ITSEC_Two_Factor', 'get_instance' ) );
				return ( is_callable( array( $solid, 'is_user_using_two_factor' ) ) && (bool) $solid->is_user_using_two_factor( $id ) )
					|| ( is_callable( array( $solid, 'user_requires_two_factor' ) ) && (bool) $solid->user_requires_two_factor( $id ) );
			},
			static function () use ( $id ): bool {
				$simba = $GLOBALS['simba_two_factor_authentication'] ?? null;
				return is_object( $simba ) && is_callable( array( $simba, 'is_activated_for_user' ) ) && (bool) $simba->is_activated_for_user( $id )
					&& ( ( is_callable( array( $simba, 'is_activated_by_user' ) ) && (bool) $simba->is_activated_by_user( $id ) )
						|| ( is_callable( array( $simba, 'is_required_for_user' ) ) && (bool) $simba->is_required_for_user( $id ) ) );
			},
			static function () use ( $user ): bool {
				// Looked up by name: Shield is optional and its function is not known to static analysis.
				$getter = 'shield_security_get_plugin';
				if ( ! function_exists( $getter ) ) {
					return false;
				}
				// @phpstan-ignore-next-line -- Shield is optional; its function and component tree are not typed for us.
				$shield = $getter();
				return (bool) $shield->getController()->comps->mfa->isSubjectToLoginIntent( $user );
			},
			// miniOrange and Loginizer are site-wide: their step applies to every member.
			static fn(): bool => defined( 'MO2F_VERSION' ) && ( 1 === (int) get_site_option( 'mo2f_activate_plugin', 1 ) || 1 === (int) get_site_option( 'mo2f_allow_user_optin' ) ),
			static function (): bool {
				if ( ! defined( 'LOGINIZER_VERSION' ) ) {
					return false;
				}
				$conf = (array) get_option( 'loginizer_2fa', array() );
				foreach ( array( '2fa_app', '2fa_email', '2fa_email_force', '2fa_passkey', 'question' ) as $key ) {
					if ( ! empty( $conf[ $key ] ) ) {
						return true;
					}
				}
				return false;
			},
		);

		foreach ( $asks as $ask ) {
			try {
				if ( $ask() ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Must this member sign in on the website instead of with the app's password form?
	 *
	 * Two Factor, Wordfence Login Security, WP 2FA and BuddyNext run their second step AFTER the password check, so
	 * wp_signon() succeeds for those members. Fails closed: administrators and editors always sign in on the
	 * website, and so does every member of a site where another plugin owns sign-in and cannot be asked.
	 *
	 * @param \WP_User $user The member who passed the password check.
	 * @return bool
	 */
	private static function requires_interactive( \WP_User $user ): bool {
		$owner = \Jetonomy\Integrations\App_Connect::bridge_info()['owner'];
		// Fails closed where another plugin owns sign-in and cannot be asked: ours, or BuddyNext when its second factor can be asked.
		$owner_ok = 'jetonomy' === $owner || ( 'buddynext' === $owner && is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_enabled' ) ) );
		$needs    = user_can( $user, 'manage_options' ) || user_can( $user, 'edit_others_posts' ) || ! $owner_ok || self::has_second_factor( $user );

		/**
		 * Filter whether a member must sign in on the website instead of the app's password form.
		 *
		 * @since 2.2.3
		 *
		 * @param bool     $needs Whether the member has a second factor or must use the website.
		 * @param \WP_User $user  The member.
		 */
		return (bool) apply_filters( 'jetonomy_app_password_requires_interactive', $needs, $user );
	}

	/**
	 * POST /jetonomy/v1/auth/login — authenticate via wp_signon().
	 *
	 * Public endpoint. Rate-limited per IP. Returns a generic 401 on bad
	 * credentials so failures do not leak which half of the credential
	 * pair was wrong. wp_signon() sets the auth cookie internally before
	 * returning; the client just needs to reload to pick up the session.
	 *
	 * @param WP_REST_Request $request Body: user_login, user_password, remember?
	 * @return WP_REST_Response|WP_Error
	 */
	public function login( WP_REST_Request $request ) {
		// An app sign-in on a site the app is off for is refused before any sign-in happens.
		if ( (bool) $request->get_param( 'issue_app_password' ) && ! \Jetonomy\app_enabled() ) {
			return \Jetonomy\app_disabled_error();
		}

		// The site's own names first, then the shared app login's (kit LoginScreen sends user, username, password).
		$user_login    = trim( (string) ( $request->get_param( 'user_login' ) ?: $request->get_param( 'user' ) ?: $request->get_param( 'username' ) ) );
		$user_password = (string) ( $request->get_param( 'user_password' ) ?: $request->get_param( 'password' ) );
		$remember      = (bool) $request->get_param( 'remember' );
		$is_app        = (bool) $request->get_param( 'issue_app_password' );

		// A blank login or password (a password of "0" counts, as in wp-login.php) never reaches core: it would fall
		// through to cookie auth. The app gets the uniform answer; the site's own form keeps its message.
		if ( empty( $user_login ) || empty( trim( $user_password ) ) ) {
			if ( $is_app ) {
				return self::invalid_credentials();
			}
			return new WP_Error(
				'jetonomy_missing_credentials',
				__( 'Enter your username and password.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// The app's password form behaves like wp-login.php: a login core would rewrite (entities, octets, padding)
		// or one over 100 characters gets the uniform answer, so the lockout below is keyed on exactly what core tries.
		if ( $is_app && ( strlen( $user_login ) > 100 || trim( sanitize_user( $user_login ) ) !== $user_login ) ) {
			return self::invalid_credentials();
		}

		// Both branches: failures lock the IP (30 in 15 minutes) and the login as typed (5), and only those answer
		// 429. A success never adds to either and clears the typed bucket only, so one member signing in cannot wipe
		// the counter of an attacker on the same address, and a shared network is never locked out by its members.
		$buckets = array( 'ip:' . ( \Jetonomy\client_ip() ?: 'unknown' ), 'typed:' . strtolower( $user_login ) );
		foreach ( $buckets as $bucket ) {
			if ( self::is_locked_out( $bucket ) ) {
				return new WP_Error(
					'jetonomy_rate_limited',
					__( 'Too many attempts. Please wait a few minutes and try again.', 'jetonomy' ),
					array( 'status' => 429 )
				);
			}
		}

		// CAPTCHA gate (parity with register/lost-password). Anonymous user_id 0;
		// verify_or_skip returns null when no adapter is configured.
		$token          = (string) $request->get_param( 'captcha_token' );
		$remote_ip      = \Jetonomy\client_ip();
		$captcha_result = \Jetonomy\Captcha\Captcha_Manager::verify_or_skip( 0, $token, $remote_ip );
		if ( false === $captcha_result ) {
			return new WP_Error(
				'jetonomy_captcha_failed',
				__( 'CAPTCHA verification failed. Please try again.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// The password field takes the account password only, as wp-login.php does. On a REST request core would also
		// accept an application password here, so a revocable app credential could open a web session and mint a
		// fresh credential that outlives its own revoke.
		add_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
		// Core's cookie check would answer for a request that carries a valid auth cookie; this route authenticates
		// what was typed and nothing else.
		$cookie_prio = has_filter( 'authenticate', 'wp_authenticate_cookie' );
		if ( false !== $cookie_prio ) {
			remove_filter( 'authenticate', 'wp_authenticate_cookie', $cookie_prio );
		}
		try {
			// Neither branch signs in here: the app is stateless (its credential is the Application Password), and the
			// site's own form only gets its session once a second factor has been ruled out below. wp_signon() would
			// queue valid auth cookies first, so a member whose second factor runs after the password check would
			// hold a full session on the password alone.
			if ( ! $is_app ) {
				// What wp_signon() fires first, by reference: login limiters and CAPTCHA plugins hook it.
				do_action_ref_array( 'wp_authenticate', array( &$user_login, &$user_password ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
			}
			$user = wp_authenticate( $user_login, $user_password );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
			if ( false !== $cookie_prio ) {
				add_filter( 'authenticate', 'wp_authenticate_cookie', $cookie_prio, 3 );
			}
		}

		if ( is_wp_error( $user ) ) {
			// Preserve Jetonomy-specific authenticate-filter errors so the
			// visitor sees the actual reason (banned account, pending email
			// verification). All other WP errors collapse to a generic
			// "incorrect credentials" message to prevent username probing.
			$err_code = $user->get_error_code();
			if ( in_array( $err_code, array( 'jetonomy_user_banned', 'jetonomy_pending_verification' ), true ) ) {
				return new WP_Error(
					$err_code,
					$user->get_error_message(),
					array( 'status' => 403 )
				);
			}
			$refusal = self::refusal_after_right_password( $user, $user_login, $user_password );
			if ( $refusal ) {
				return $refusal;
			}
			foreach ( $buckets as $bucket ) {
				self::record_failure( $bucket );
			}
			return self::invalid_credentials();
		}

		// A password is one factor. A member with a second one signs in on the website's own login, where it runs; a
		// session or credential here would walk them past it. The password was right, so this is not a failed
		// attempt. The app also sends staff and unknown sign-in owners to the website; the site's form lets staff in.
		if ( $is_app && self::requires_interactive( $user ) ) {
			return new WP_Error(
				'jetonomy_second_factor',
				__( 'This site needs another step to sign you in. Use the website to sign in instead.', 'jetonomy' ),
				array( 'status' => 409 )
			);
		}
		// The site's own form is already on the website: it sends the member to the standard login page, where the
		// second-factor plugin runs, and back to the page they were on.
		if ( ! $is_app && self::has_second_factor( $user, true ) ) {
			return new WP_Error(
				'jetonomy_second_factor',
				__( 'Your account needs one more sign-in step. Continue on the login page to finish.', 'jetonomy' ),
				array(
					'status'    => 409,
					'login_url' => wp_login_url( wp_validate_redirect( (string) $request->get_param( 'redirect_to' ), '' ) ),
				)
			);
		}

		if ( ! $is_app ) {
			// What wp_signon() does after a successful wp_authenticate(), the secure-cookie filter included.
			$credentials = array(
				'user_login'    => $user_login,
				'user_password' => $user_password,
				'remember'      => $remember,
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
			wp_set_auth_cookie( $user->ID, $remember, (bool) apply_filters( 'secure_signon_cookie', is_ssl(), $credentials ) );
			// Clear `user_activation_key` after a successful login, as wp_signon() does.
			if ( ! empty( $user->user_activation_key ) ) {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->users, array( 'user_activation_key' => '' ), array( 'ID' => $user->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$user->user_activation_key = '';
			}
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		}

		$payload = array(
			'success' => true,
			'message' => __( 'Signed in. Reloading…', 'jetonomy' ),
		);

		// Native-app path (Wbcom App Auth standard, docs/standards/app-auth.md):
		// the app sends the member's WordPress password ONCE, receives a WP
		// core Application Password, and authenticates every later request
		// with HTTP Basic — no cookie jar, no nonce. Minting sits AFTER the
		// full wp_signon() above, so the rate limit, CAPTCHA, ban and
		// pending-verification gates all fail closed by construction.
		if ( $is_app ) {
			$minted = $this->mint_app_password(
				(int) $user->ID,
				(string) $request->get_param( 'device_name' ),
				(string) $request->get_param( 'app_id' )
			);
			if ( is_wp_error( $minted ) ) {
				return $minted;
			}
			$payload['app_password'] = $minted;
		}
		// Not the IP bucket: signing in to one's own account must not reset a run against others.
		delete_transient( self::failure_key( $buckets[1] ) );

		$response = rest_ensure_response( $payload );
		if ( isset( $payload['app_password'] ) ) {
			// A response carrying a live credential must never be cached.
			$response->header( 'Cache-Control', 'no-store' );
		}

		return $response;
	}

	/**
	 * POST /jetonomy/v1/auth/app-connect — the bridge's mint step.
	 *
	 * Runs only for a member signed in IN THIS BROWSER (REST_Auth mutation
	 * gate: cookie + wp_rest nonce) holding a live one-time bridge token from
	 * a freshly rendered approve screen. The response carries the deep link;
	 * the approve screen navigates to it client-side — deliberately never a
	 * server 302, because a Location header holding a credential lands in
	 * proxy and access logs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function app_connect( WP_REST_Request $request ) {
		if ( ! \Jetonomy\app_enabled() ) {
			return \Jetonomy\app_disabled_error();
		}

		$user_id = get_current_user_id();

		$scheme = (string) $request->get_param( 'scheme' );
		if ( ! \Jetonomy\Integrations\App_Connect::allowed_scheme( $scheme ) ) {
			return new WP_Error(
				'jetonomy_app_bad_scheme',
				__( 'This connection request came from an app this site does not recognise.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		if ( ! \Jetonomy\Integrations\App_Connect::consume_bridge_token( (string) $request->get_param( 'bridge_token' ), $user_id ) ) {
			return new WP_Error(
				'jetonomy_app_bridge_expired',
				__( 'This connection screen has expired. Go back to the app and try connecting again.', 'jetonomy' ),
				array( 'status' => 410 )
			);
		}

		// A member connects a handful of devices, ever. Anything past a small
		// hourly cap is a runaway retry loop or abuse, and every excess mint
		// is a live credential that then exists.
		$cap_key = 'jt_app_connect_' . $user_id;
		$hits    = (int) get_transient( $cap_key );
		if ( $hits >= 5 ) {
			return new WP_Error(
				'jetonomy_rate_limited',
				__( 'Too many connection attempts. Please wait a while and try again.', 'jetonomy' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $cap_key, $hits + 1, HOUR_IN_SECONDS );

		$minted = $this->mint_app_password(
			$user_id,
			(string) $request->get_param( 'app_name' ),
			(string) $request->get_param( 'app_id' )
		);
		if ( is_wp_error( $minted ) ) {
			return $minted;
		}

		// The state nonce is the APP's, echoed verbatim: it proves to the app
		// that this redirect answers a flow the app itself started.
		$response = rest_ensure_response(
			array(
				'site_url'   => home_url(),
				'user_login' => $minted['username'],
				'uuid'       => $minted['uuid'],
				'deep_link'  => \Jetonomy\Integrations\App_Connect::deep_link(
					$scheme,
					$minted['username'],
					$minted['password'],
					(string) $request->get_param( 'state' )
				),
			)
		);
		// A response carrying a live credential must never be cached anywhere.
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Mint a WP Application Password for a member (the native-app credential).
	 *
	 * The plaintext is returned ONCE; the app stores it and sends
	 * `Authorization: Basic base64(login:password)` from then on. Mirrors the
	 * BuddyNext reference implementation (App Auth standard):
	 *
	 * A RECONNECT replaces the device's credential rather than stacking a new
	 * row beside the old one — core's class does not dedupe, so left alone
	 * every reconnect of the same device appends another live credential.
	 * Matching is by the app's stable per-install app_id when it sent one,
	 * else by label; the stale credential dies the moment its replacement is
	 * born, which is also the right outcome for a lost or reset device.
	 *
	 * @param int    $user_id User to mint for.
	 * @param string $name    Device / app label (defaults to a generic Jetonomy label).
	 * @param string $app_id  The app's stable per-install UUID; matching rows are replaced on reconnect.
	 * @return array{password:string,uuid:string,name:string,username:string}|\WP_Error
	 */
	private function mint_app_password( int $user_id, string $name = '', string $app_id = '' ) {
		if ( ! class_exists( '\WP_Application_Passwords' ) || ! wp_is_application_passwords_available_for_user( $user_id ) ) {
			return new WP_Error(
				'jetonomy_app_passwords_unavailable',
				__( 'Application passwords are not available on this site.', 'jetonomy' ),
				array( 'status' => 403 )
			);
		}

		$name  = sanitize_text_field( $name );
		$label = '' !== $name ? $name : __( 'Jetonomy app', 'jetonomy' );

		$args   = array( 'name' => $label );
		$app_id = sanitize_text_field( $app_id );
		if ( '' !== $app_id && wp_is_uuid( $app_id ) ) {
			$args['app_id'] = $app_id;
		}

		// A reconnect replaces the install's old credential instead of stacking a new one beside it.
		\Jetonomy\Integrations\App_Connect::retire_app_passwords( $user_id, $args['app_id'] ?? '', isset( $args['app_id'] ) ? '' : $label );

		$created = \WP_Application_Passwords::create_new_application_password( $user_id, $args );
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$account = get_userdata( $user_id );

		return array(
			'password' => (string) $created[0],
			'uuid'     => (string) $created[1]['uuid'],
			'name'     => (string) $created[1]['name'],
			'username' => $account ? $account->user_login : '',
		);
	}

	/**
	 * POST /jetonomy/v1/auth/register — create a new user account.
	 *
	 * Public endpoint. Honours the WP `users_can_register` option as a hard
	 * gate. Calls `Captcha_Manager::verify_or_skip()` so a configured CAPTCHA
	 * provider actually runs (the legacy `ajax_quick_register` had the
	 * adapter loaded but never invoked it — silent gap closed in A.3).
	 *
	 * On success the new account is auto-signed-in (parity with the legacy
	 * handler) so the page reload after submit lands the user in the
	 * community already authenticated.
	 *
	 * @param WP_REST_Request $request Body: username, email, password,
	 *                                 captcha_token? (only required when a
	 *                                 CAPTCHA adapter is configured).
	 * @return WP_REST_Response|WP_Error
	 */
	public function register_user( WP_REST_Request $request ) {
		if ( ! (bool) get_option( 'users_can_register' ) ) {
			return new WP_Error(
				'jetonomy_registration_disabled',
				__( 'Registration is disabled on this site.', 'jetonomy' ),
				array( 'status' => 403 )
			);
		}

		if ( ! self::check_rate_limit( 'register' ) ) {
			return new WP_Error(
				'jetonomy_rate_limited',
				__( 'Too many attempts. Please wait a minute and try again.', 'jetonomy' ),
				array( 'status' => 429 )
			);
		}

		$username = sanitize_user( (string) $request->get_param( 'username' ), true );
		$email    = (string) $request->get_param( 'email' );
		$password = (string) $request->get_param( 'password' );
		$token    = (string) $request->get_param( 'captcha_token' );

		// Anti-spam layer 1 — honeypot.
		// Real users never see the "website" field (display:none in the block
		// markup). Auto-filling form-spam bots populate every input they see,
		// so a non-empty value is a near-certain bot signal.
		$honeypot = (string) $request->get_param( 'website' );
		if ( '' !== trim( $honeypot ) ) {
			// Same generic error so the bot can't tell which field tripped it.
			return new WP_Error(
				'jetonomy_invalid_signup',
				__( 'Could not create the account. Please try again.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// Anti-spam layer 2 — time-on-form gate.
		// Real visitors take more than 2 seconds to fill out 3 fields. If
		// loaded_at is unset (older Login block markup) we skip the check.
		$loaded_at = (int) $request->get_param( 'loaded_at' );
		if ( $loaded_at > 0 ) {
			$elapsed = time() - $loaded_at;
			if ( $elapsed < 2 || $elapsed > HOUR_IN_SECONDS ) {
				return new WP_Error(
					'jetonomy_invalid_signup',
					__( 'Could not create the account. Please try again.', 'jetonomy' ),
					array( 'status' => 400 )
				);
			}
		}

		// Anti-spam layer 3 — disposable email blocklist.
		// Sites that need stricter enforcement should turn on email
		// verification (which forces a real, reachable inbox). The list is
		// filterable so admins can extend or override.
		if ( self::is_disposable_email( $email ) ) {
			return new WP_Error(
				'jetonomy_disposable_email',
				__( 'Please use a permanent email address. Disposable mailboxes are not accepted.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $username || '' === $email || '' === $password ) {
			return new WP_Error(
				'jetonomy_missing_fields',
				__( 'All fields are required.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}
		if ( ! validate_username( $username ) || username_exists( $username ) ) {
			return new WP_Error(
				'jetonomy_username_unavailable',
				__( 'That username is unavailable.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}
		if ( ! is_email( $email ) || email_exists( $email ) ) {
			return new WP_Error(
				'jetonomy_email_unavailable',
				__( 'That email is unavailable.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}
		if ( strlen( $password ) < 8 ) {
			return new WP_Error(
				'jetonomy_password_too_short',
				__( 'Password must be at least 8 characters.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// CAPTCHA — closes the silent gap from the legacy handler. verify_or_skip
		// returns null when the feature is disabled OR the caller is trusted; we
		// treat null + true as pass, false as reject.
		$remote_ip      = \Jetonomy\client_ip();
		$captcha_result = \Jetonomy\Captcha\Captcha_Manager::verify_or_skip( 0, $token, $remote_ip );
		if ( false === $captcha_result ) {
			return new WP_Error(
				'jetonomy_captcha_failed',
				__( 'CAPTCHA verification failed. Please try again.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// The same hand-off core's register_new_user() gives every sign-up: anti-spam, domain allow-lists and terms
		// plugins refuse a registration through `registration_errors`. wp_create_user() alone skips it.
		$refusals = new WP_Error();
		/** This action is documented in wp-login.php */
		do_action( 'register_post', $username, $email, $refusals ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		/** This filter is documented in wp-login.php */
		$refusals = apply_filters( 'registration_errors', $refusals, $username, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		if ( is_wp_error( $refusals ) && $refusals->has_errors() ) {
			return new WP_Error(
				'jetonomy_registration_refused',
				wp_strip_all_tags( $refusals->get_error_message() ),
				array( 'status' => 400 )
			);
		}

		$user_id = wp_create_user( $username, $password, $email );
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error(
				'jetonomy_create_user_failed',
				$user_id->get_error_message(),
				array( 'status' => 400 )
			);
		}

		$jt_settings = get_option( 'jetonomy_settings', array() );
		$require_ev  = ! empty( $jt_settings['require_email_verification'] );

		if ( $require_ev ) {
			// Issue a one-time verification token. Stored as a hash so a
			// readable copy of usermeta can't be replayed against the verify
			// endpoint. Plain token only travels in the email link.
			$token      = wp_generate_password( 40, false );
			$token_hash = wp_hash_password( $token );
			$expires_at = time() + DAY_IN_SECONDS;

			update_user_meta( (int) $user_id, '_jetonomy_pending_verification', 1 );
			update_user_meta( (int) $user_id, '_jetonomy_verification_token_hash', $token_hash );
			update_user_meta( (int) $user_id, '_jetonomy_verification_token_expires', $expires_at );
			update_user_meta( (int) $user_id, '_jetonomy_verification_sent_at', time() );
			\Jetonomy\Cron::arm_due_jobs(); // Arms the reminder for when it is owed.

			\Jetonomy\Notifications\Notifier::send_verification_email( (int) $user_id, $token );

			// Intentionally do NOT fire `jetonomy_user_registered` here — that
			// hook ships the branded welcome email which would arrive before
			// the visitor confirms their email and read as if the account is
			// already live. The verify-email handler fires the action once
			// the account is actually usable.
			/**
			 * Fires after a registration that still needs email verification.
			 *
			 * @since 1.4.0
			 *
			 * @param int $user_id New user ID.
			 */
			do_action( 'jetonomy_user_pending_verification', (int) $user_id );

			$masked = $this->mask_email( $email );
			return rest_ensure_response(
				array(
					'success'               => true,
					'requires_verification' => true,
					/* translators: %s: masked email address (e.g. j***@example.com) */
					'message'               => sprintf( __( 'Account created. Check %s for a confirmation link to finish signing up.', 'jetonomy' ), $masked ),
				)
			);
		}

		// Default flow — no verification required, sign the user in immediately.
		// Notifier owns branded welcome + admin emails via this hook; we
		// intentionally do NOT call wp_send_new_user_notifications() to avoid
		// duplicate sends (parity with the legacy handler comment).
		/**
		 * Fires once a new account is usable: right after registration, or after email verification when that is required.
		 *
		 * @since 1.3.5
		 *
		 * @param int $user_id New user ID.
		 */
		do_action( 'jetonomy_user_registered', (int) $user_id );

		$refusal = self::sign_in_new_member( (int) $user_id );
		if ( '' !== $refusal ) {
			// Created but held (approval, a ban): nobody is signed in, and the page must not reload as if they were.
			return rest_ensure_response(
				array(
					'success'   => true,
					'signed_in' => false,
					'message'   => $refusal,
				)
			);
		}

		return rest_ensure_response(
			array(
				'success'   => true,
				'signed_in' => true,
				'message'   => __( 'Account created. Reloading…', 'jetonomy' ),
			)
		);
	}

	/**
	 * Sign in a member who just registered or confirmed their email, unless a sign-in gate holds them.
	 *
	 * A cookie set directly skips the gates a password sign-in passes: Jetonomy's ban check and core's
	 * wp_authenticate_user filter, where other plugins hold an account (BuddyNext's admin approval).
	 *
	 * @param int $user_id New member.
	 * @return string Why they are not signed in, as plain text; '' when they are.
	 */
	private static function sign_in_new_member( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return __( 'Your account was created. You can log in once it is ready.', 'jetonomy' );
		}
		$checked = \Jetonomy\Jetonomy::instance()->reject_banned_login( $user );
		if ( ! is_wp_error( $checked ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			$checked = apply_filters( 'wp_authenticate_user', $user, '' );
		}
		if ( is_wp_error( $checked ) ) {
			return wp_strip_all_tags( $checked->get_error_message() );
		}
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, false, is_ssl() );
		return '';
	}

	/**
	 * GET /jetonomy/v1/auth/verify-email — consume a verification token.
	 *
	 * Visitor lands here from the email link. On success we mark the account
	 * verified, set the auth cookie, and 302-redirect to the community home
	 * so the visitor sees a fully-rendered forum and not a JSON blob. Every
	 * other outcome ends on a page too (verification_page()).
	 *
	 * @param WP_REST_Request $request
	 * @return void Redirects or prints a page, then ends the request.
	 */
	public function verify_email( WP_REST_Request $request ) {
		$user_id = absint( $request->get_param( 'user_id' ) );
		$token   = (string) $request->get_param( 'token' );

		if ( ! $user_id || '' === $token ) {
			$this->verification_page( __( 'This confirmation link is missing details. Try the link from your email again.', 'jetonomy' ) );
		}

		$pending = (bool) get_user_meta( $user_id, '_jetonomy_pending_verification', true );
		if ( ! $pending ) {
			$this->verification_page( __( 'This account is already confirmed. You can log in directly.', 'jetonomy' ) );
		}

		$stored_hash = (string) get_user_meta( $user_id, '_jetonomy_verification_token_hash', true );
		$expires_at  = (int) get_user_meta( $user_id, '_jetonomy_verification_token_expires', true );

		if ( '' === $stored_hash || ! wp_check_password( $token, $stored_hash ) ) {
			$this->verification_page( __( 'This confirmation link is invalid. Request a new one from the sign-in page.', 'jetonomy' ) );
		}
		if ( $expires_at > 0 && time() > $expires_at ) {
			$this->verification_page( __( 'This confirmation link has expired. Request a new one from the sign-in page.', 'jetonomy' ) );
		}

		// Token good — flip the user to verified.
		delete_user_meta( $user_id, '_jetonomy_pending_verification' );
		delete_user_meta( $user_id, '_jetonomy_verification_token_hash' );
		delete_user_meta( $user_id, '_jetonomy_verification_token_expires' );
		delete_user_meta( $user_id, '_jetonomy_verification_sent_at' );
		update_user_meta( $user_id, '_jetonomy_verified_at', time() );

		/**
		 * Fires after a user confirms their email address.
		 *
		 * @since 1.4.0
		 *
		 * @param int $user_id User ID.
		 */
		do_action( 'jetonomy_email_verified', $user_id );

		// Now that the account is actually usable, fire the standard
		// registered hook so Notifier sends the branded welcome email.
		do_action( 'jetonomy_user_registered', $user_id );

		// Confirmed, but approval (or a ban) may still hold the account: nobody is signed in, and the reason is shown.
		$refusal = self::sign_in_new_member( $user_id );
		if ( '' !== $refusal ) {
			$this->verification_page(
				__( 'Your email is confirmed.', 'jetonomy' ) . ' ' . $refusal,
				200,
				__( 'Email confirmed', 'jetonomy' )
			);
		}

		$redirect = \Jetonomy\base_url() . '/?verified=1';
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * POST /jetonomy/v1/auth/resend-verification — issue a fresh token email.
	 *
	 * Always returns the same generic success regardless of whether the
	 * account exists or is in pending state — same account-enumeration
	 * policy as lost-password.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function resend_verification( WP_REST_Request $request ) {
		if ( ! self::check_rate_limit( 'resend_verification', 3, 5 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error(
				'jetonomy_rate_limited',
				__( 'Too many attempts. Please wait a few minutes and try again.', 'jetonomy' ),
				array( 'status' => 429 )
			);
		}

		$generic = rest_ensure_response(
			array(
				'success' => true,
				'message' => __( 'If an account is waiting on confirmation for that email, a new link is on its way.', 'jetonomy' ),
			)
		);

		$login = (string) $request->get_param( 'user_login' );
		if ( '' === $login ) {
			return $generic;
		}

		// A second ask for the same identifier inside a minute sends nothing, so
		// say so instead of repeating "on its way". Keyed on what was typed, not
		// on the account, so the answer is the same whether or not it exists.
		$cooldown_key = 'jt_resend_' . md5( strtolower( trim( $login ) ) );
		$asked_at     = (int) get_transient( $cooldown_key );
		$wait         = $asked_at ? MINUTE_IN_SECONDS - ( time() - $asked_at ) : 0;
		if ( $wait > 0 ) {
			return new WP_Error(
				'jetonomy_resend_cooldown',
				/* translators: %d: seconds to wait. */
				sprintf( _n( 'A link was just sent. Please wait %d second before asking for another.', 'A link was just sent. Please wait %d seconds before asking for another.', $wait, 'jetonomy' ), $wait ),
				array(
					'status'      => 429,
					'retry_after' => $wait,
				)
			);
		}
		set_transient( $cooldown_key, time(), MINUTE_IN_SECONDS );

		$user = get_user_by( 'login', $login );
		if ( ! $user && is_email( $login ) ) {
			$user = get_user_by( 'email', $login );
		}
		if ( ! $user ) {
			return $generic;
		}

		$pending = (bool) get_user_meta( $user->ID, '_jetonomy_pending_verification', true );
		if ( ! $pending ) {
			return $generic;
		}

		// Local cooldown: don't send more than one email per 60 seconds for
		// the same account, even within the IP rate-limit window.
		$last_sent = (int) get_user_meta( $user->ID, '_jetonomy_verification_sent_at', true );
		if ( $last_sent > 0 && ( time() - $last_sent ) < MINUTE_IN_SECONDS ) {
			return $generic;
		}

		$token      = wp_generate_password( 40, false );
		$token_hash = wp_hash_password( $token );
		$expires_at = time() + DAY_IN_SECONDS;

		update_user_meta( $user->ID, '_jetonomy_verification_token_hash', $token_hash );
		update_user_meta( $user->ID, '_jetonomy_verification_token_expires', $expires_at );
		update_user_meta( $user->ID, '_jetonomy_verification_sent_at', time() );

		\Jetonomy\Notifications\Notifier::send_verification_email( (int) $user->ID, $token );

		return $generic;
	}

	/**
	 * Answer the email link with a page: a person opens it in a browser, so it must never show raw JSON.
	 *
	 * Core's wp_die() prints a themed page with a link back, and still answers JSON to a client that asks for it.
	 *
	 * @param string $message Plain-text sentence for the person.
	 * @param int    $status  HTTP status.
	 * @param string $title   Page title.
	 * @return void Ends the request.
	 */
	private function verification_page( string $message, int $status = 400, string $title = '' ): void {
		wp_die(
			esc_html( $message ),
			esc_html( '' !== $title ? $title : __( 'Confirmation link', 'jetonomy' ) ),
			array(
				'response'  => $status,
				'code'      => 200 === $status ? 'jetonomy_sign_in_held' : 'jetonomy_verification_failed',
				'link_url'  => esc_url( \Jetonomy\base_url() . '/' ),
				'link_text' => esc_html__( 'Go to the community', 'jetonomy' ),
			)
		);
	}

	/**
	 * Build a human-readable masked version of an email — local part keeps
	 * the first letter, the rest becomes "***@" and the domain is shown.
	 *
	 * @param string $email
	 * @return string
	 */
	private function mask_email( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return $email;
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at );
		$first  = substr( $local, 0, 1 );
		return $first . '***' . $domain;
	}

	/**
	 * Built-in disposable-email blocklist. Covers the high-traffic
	 * temp-mailbox providers that drive most signup spam. Site owners
	 * who need a fuller list can add to it via the
	 * `jetonomy_disposable_email_domains` filter.
	 *
	 * @param string $email
	 * @return bool
	 */
	private static function is_disposable_email( string $email ): bool {
		$at = strrpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return false;
		}
		$domain = strtolower( substr( $email, $at + 1 ) );

		$blocked = array(
			'10minutemail.com',
			'10minutemail.net',
			'20minutemail.com',
			'30minutemail.com',
			'guerrillamail.com',
			'guerrillamail.net',
			'guerrillamail.org',
			'guerrillamail.biz',
			'sharklasers.com',
			'mailinator.com',
			'mailinator.net',
			'mailinator.org',
			'maildrop.cc',
			'getairmail.com',
			'tempmail.com',
			'temp-mail.org',
			'temp-mail.io',
			'tempmailo.com',
			'temporary-mail.net',
			'throwawaymail.com',
			'throwaway.email',
			'yopmail.com',
			'yopmail.net',
			'yopmail.org',
			'discard.email',
			'discardmail.com',
			'fakeinbox.com',
			'trashmail.com',
			'trashmail.de',
			'trashmail.net',
			'spam4.me',
			'mohmal.com',
			'mohmal.in',
			'getnada.com',
			'inboxbear.com',
			'mytemp.email',
			'tempinbox.com',
			'1secmail.com',
			'1secmail.net',
			'1secmail.org',
			'dropmail.me',
			'mintemail.com',
		);

		/**
		 * Filter the list of disposable email domains rejected on register.
		 *
		 * @param string[] $blocked Lowercased domains.
		 */
		$blocked = (array) apply_filters( 'jetonomy_disposable_email_domains', $blocked );

		return in_array( $domain, $blocked, true );
	}

	/**
	 * POST /jetonomy/v1/auth/lost-password — request a password-reset email.
	 *
	 * Public endpoint. Wraps WP core's `retrieve_password()` so the entry
	 * point lives inside Jetonomy's surface (Login block) instead of bouncing
	 * the user to the unstyled `/wp-login.php?action=lostpassword` form. The
	 * actual reset step (clicking the email link → setting a new password)
	 * stays on WP core's `wp-login.php?action=rp` flow because that is
	 * one-time-token plumbing WP already owns.
	 *
	 * Always returns the same generic success message regardless of whether
	 * the account exists. This matches WP core's account-enumeration policy
	 * and prevents probes that flip "Forgot password" into a username-checker.
	 *
	 * Rate-limited to 3 attempts / 5 minutes per IP — tighter than login
	 * (5 / minute) because the per-attempt cost is higher (sending email)
	 * and the legitimate use rate is much lower (a real human asks for a
	 * reset once or twice, never six times in a row).
	 *
	 * @param WP_REST_Request $request Body: user_login, captcha_token?
	 * @return WP_REST_Response|WP_Error
	 */
	public function lost_password( WP_REST_Request $request ) {
		if ( ! self::check_rate_limit( 'lost_password', 3, 5 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error(
				'jetonomy_rate_limited',
				__( 'Too many attempts. Please wait a few minutes and try again.', 'jetonomy' ),
				array( 'status' => 429 )
			);
		}

		$user_login = (string) $request->get_param( 'user_login' );
		$token      = (string) $request->get_param( 'captcha_token' );

		if ( '' === $user_login ) {
			// 400 here is fine because empty isn't a real account anyway —
			// no enumeration leak.
			return new WP_Error(
				'jetonomy_missing_user_login',
				__( 'Enter your username or email.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// CAPTCHA gate (parity with register). Anonymous user_id 0; verify_or_skip
		// returns null when no adapter is configured.
		$remote_ip      = \Jetonomy\client_ip();
		$captcha_result = \Jetonomy\Captcha\Captcha_Manager::verify_or_skip( 0, $token, $remote_ip );
		if ( false === $captcha_result ) {
			return new WP_Error(
				'jetonomy_captcha_failed',
				__( 'CAPTCHA verification failed. Please try again.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		// retrieve_password() returns true on success, WP_Error on failure
		// (invalid user / mailer error / no password reset allowed). We
		// intentionally swallow the WP_Error and respond with the same
		// generic success either way to keep account existence private.
		// `retrieve_password()` lives in wp-login.php which isn't loaded on
		// REST requests; require it explicitly.
		if ( ! function_exists( 'retrieve_password' ) ) {
			require_once ABSPATH . 'wp-login.php';
		}
		retrieve_password( $user_login );

		return rest_ensure_response(
			array(
				'success' => true,
				'message' => __( "If an account matches, a reset link is on its way to that account's email.", 'jetonomy' ),
			)
		);
	}

	// check_rate_limit() lives on Base_Controller (promoted 1.7.1 so
	// Users_Controller's delete-account route can share the same per-IP
	// throttle without a duplicate copy). Inherited here unchanged — every
	// call site below (`self::check_rate_limit( 'login' )` etc.) still
	// resolves correctly via the class hierarchy.
}
