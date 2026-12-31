<?php
namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\API\Auth_Controller;

/**
 * The one second-factor check behind POST /auth/login with issue_app_password, the cookie stand-in, and the
 * throttle on the site's own (cookie) branch.
 */
class AuthLoginSecondFactorTest extends WP_UnitTestCase {

	private WP_REST_Server $server;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// phpcs:disable Squiz.PHP.Eval.Discouraged -- stubs of optional third-party plugins, with a static switch each.
		if ( ! class_exists( '\WordfenceLS\Controller_Users', false ) ) {
			eval( 'namespace WordfenceLS; final class Controller_Users { public static bool $active = false; public static bool $requires = false; public static function shared(): self { return new self(); } public function has_2fa_active( $u ): bool { return self::$active; } public function requires_2fa( $u ): bool { return self::$requires; } }' );
		}
		if ( ! class_exists( '\WP2FA\Admin\Helpers\User_Helper', false ) ) {
			eval( 'namespace WP2FA\Admin\Helpers; final class User_Helper { public static bool $using = false; public static bool $enforced = false; public static function is_user_using_two_factor( $id ): bool { return self::$using; } public static function is_enforced( $id, $x = false ): bool { return self::$enforced; } }' );
		}
		if ( ! class_exists( 'ITSEC_Two_Factor', false ) ) {
			eval( 'final class ITSEC_Two_Factor { public static bool $requires = false; public static function get_instance(): self { return new self(); } public function is_user_using_two_factor( $id ): bool { return false; } public function user_requires_two_factor( $id ): bool { return self::$requires; } }' );
		}
		if ( ! class_exists( 'Two_Factor_Core', false ) ) {
			eval( 'final class Two_Factor_Core { public static bool $throw = false; public static function is_user_using_two_factor( $id ): bool { if ( self::$throw ) { throw new \RuntimeException( "boom" ); } return false; } }' );
		}
		if ( ! class_exists( '\BuddyNext\Auth\TwoFactorService', false ) ) {
			eval( 'namespace BuddyNext\Auth; final class TwoFactorService { public static array $enabled = array(); public static bool $required = false; public static function is_enabled( int $id ): bool { return in_array( $id, self::$enabled, true ); } public static function is_required_for( $user ): bool { return self::$required; } }' );
		}
		// phpcs:enable Squiz.PHP.Eval.Discouraged
	}

	private int $cookies_before = 0;

	public function set_up(): void {
		parent::set_up();
		$this->cookies_before = did_action( 'set_auth_cookie' );
		add_filter( 'jetonomy_app_enabled', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );

		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server(); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
		do_action( 'rest_api_init' );
		( new Auth_Controller() )->register_routes();
	}

	public function tear_down(): void {
		\WordfenceLS\Controller_Users::$active           = false;
		\WordfenceLS\Controller_Users::$requires         = false;
		\WP2FA\Admin\Helpers\User_Helper::$using         = false;
		\WP2FA\Admin\Helpers\User_Helper::$enforced      = false;
		\ITSEC_Two_Factor::$requires                     = false;
		\Two_Factor_Core::$throw                         = false;
		\BuddyNext\Auth\TwoFactorService::$enabled       = array();
		\BuddyNext\Auth\TwoFactorService::$required      = false;
		unset( $GLOBALS['simba_two_factor_authentication'], $_COOKIE[ AUTH_COOKIE ] );
		remove_filter( 'jetonomy_app_enabled', '__return_true' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function login( string $login, string $password, bool $app, string $ip, array $extra = [] ): \WP_REST_Response {
		$_SERVER['REMOTE_ADDR'] = $ip;
		$request                = new WP_REST_Request( 'POST', '/jetonomy/v1/auth/login' );
		$request->set_body_params(
			[
				'user_login'         => $login,
				'user_password'      => $password,
				'issue_app_password' => $app,
			] + $extra
		);
		return $this->server->dispatch( $request );
	}

	private function member(): \WP_User {
		return get_userdata( (int) self::factory()->user->create( [ 'role' => 'subscriber', 'user_pass' => 'correct-password' ] ) );
	}

	/** @return array<string, array{0: callable}> */
	public static function second_factors(): array {
		return [
			'wordfence role'     => [ static function (): void {
				\WordfenceLS\Controller_Users::$requires = true;
			} ],
			'wp2fa enforced'     => [ static function (): void {
				\WP2FA\Admin\Helpers\User_Helper::$enforced = true;
			} ],
			'solid required'     => [ static function (): void {
				\ITSEC_Two_Factor::$requires = true;
			} ],
			'aios'               => [ static function (): void {
				$GLOBALS['simba_two_factor_authentication'] = new class() {
					public function is_activated_for_user( $id ): bool {
						return true;
					}
					public function is_activated_by_user( $id ): bool {
						return false;
					}
					public function is_required_for_user( $id ): bool {
						return true;
					}
				};
			} ],
			'plugin that throws' => [ static function (): void {
				\Two_Factor_Core::$throw = true;
			} ],
		];
	}

	/** @dataProvider second_factors */
	public function test_a_second_factor_sends_the_member_to_the_website( callable $setup ): void {
		$user = $this->member();
		$setup();

		$response = $this->login( $user->user_login, 'correct-password', true, '198.51.100.1' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	/** Our own bridge, BuddyNext's second factor enabled for the member: still the website. */
	public function test_buddynext_is_asked_when_jetonomy_owns_the_bridge(): void {
		$user = $this->member();
		\BuddyNext\Auth\TwoFactorService::$enabled = [ $user->ID ];

		$this->assertSame( 409, $this->login( $user->user_login, 'correct-password', true, '198.51.100.2' )->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	/**
	 * A valid auth cookie on the request never stands in for the typed login, on either branch.
	 *
	 * @covers-existing
	 */
	public function test_an_auth_cookie_never_stands_in_for_the_login(): void {
		$user                   = $this->member();
		$_COOKIE[ AUTH_COOKIE ] = wp_generate_auth_cookie( $user->ID, time() + HOUR_IN_SECONDS, 'auth' );

		foreach ( [ true, false ] as $n => $app ) {
			foreach ( [ [ '0', '0' ], [ $user->user_login, '0' ] ] as $m => $pair ) {
				$response = $this->login( $pair[0], $pair[1], $app, '192.0.2.' . ( 10 + $n * 5 + $m ) );
				$this->assertContains( $response->get_status(), [ 400, 401 ], implode( '/', $pair ) );
			}
		}
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );
	}

	/** The site's own (cookie) branch has the same typed-login lockout, and a success clears it. */
	public function test_the_cookie_branch_locks_the_typed_login_and_clears_on_success(): void {
		$user = $this->member();
		foreach ( range( 1, 5 ) as $n ) {
			$this->assertSame( 401, $this->login( $user->user_login, 'wrong-' . $n, false, '203.0.113.' . $n )->get_status() );
		}

		$this->assertSame( 429, $this->login( $user->user_login, 'correct-password', false, '203.0.113.50' )->get_status() );

		// Another login from another IP is not locked, and a success there clears nothing of ours.
		$other = $this->member();
		$this->assertSame( 200, $this->login( $other->user_login, 'correct-password', false, '203.0.113.60' )->get_status() );
	}

	/** A success never counts: 25 correct sign-ins from one address all succeed, on both branches. */
	public function test_correct_sign_ins_never_count_against_the_ip(): void {
		$user = $this->member();
		foreach ( [ true, false ] as $app ) {
			foreach ( range( 1, 25 ) as $n ) {
				$this->assertSame( 200, $this->login( $user->user_login, 'correct-password', $app, '198.51.100.200' )->get_status(), ( $app ? 'app ' : 'web ' ) . $n );
			}
		}
	}

	/** The IP counts failures only: 30 failures (different logins) lock the 31st. */
	public function test_thirty_failures_from_one_ip_lock_the_thirty_first(): void {
		$statuses = [];
		foreach ( range( 1, 31 ) as $n ) {
			$statuses[] = $this->login( 'ghost' . $n, 'wrong', 0 === $n % 2, '198.51.100.201' )->get_status();
		}

		$this->assertSame( 401, $statuses[29] );
		$this->assertSame( 429, $statuses[30] );
	}

	/** A two-factor member on the site's own (cookie) branch gets no session: the password alone is not enough. */
	public function test_the_cookie_branch_gives_a_two_factor_member_no_session(): void {
		$user                                      = $this->member();
		\BuddyNext\Auth\TwoFactorService::$enabled = [ $user->ID ];

		$response = $this->login( $user->user_login, 'correct-password', false, '198.51.100.30' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Session_Tokens::get_instance( $user->ID )->get_all(), 'no session token' );
		$this->assertSame( 0, did_action( 'set_auth_cookie' ) - $this->cookies_before, 'no auth cookie queued' );
	}

	/**
	 * Without a second factor the cookie branch still signs in, and a padded login is trimmed first.
	 *
	 * @covers-existing
	 */
	public function test_the_cookie_branch_still_signs_in_and_trims_the_login(): void {
		$user = $this->member();

		$response = $this->login( '  ' . $user->user_login . '  ', 'correct-password', false, '198.51.100.31' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, \WP_Session_Tokens::get_instance( $user->ID )->get_all() );
	}

	/** app-config's auth.password is true only while the route would accept the password. */
	public function test_app_config_offers_the_password_form_only_when_the_route_accepts_it(): void {
		$on = \Jetonomy\Integrations\App_Connect::auth_block()['password'];
		remove_filter( 'jetonomy_app_enabled', '__return_true' );
		$off = \Jetonomy\Integrations\App_Connect::auth_block()['password'];
		add_filter( 'jetonomy_app_enabled', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
		$no_https = \Jetonomy\Integrations\App_Connect::auth_block()['password'];
		remove_filter( 'wp_is_application_passwords_available', '__return_false', 99 );

		$this->assertTrue( $on );
		$this->assertFalse( $off, 'app off' );
		$this->assertFalse( $no_https, 'no https' );
	}

	/** A success mid-run does not reset the IP (29 wrong, 1 right, 1 wrong: the next try is 429), and it clears the typed login. */
	public function test_a_success_mid_run_does_not_reset_the_ip_and_clears_the_typed_login(): void {
		$user = $this->member();
		foreach ( range( 1, 29 ) as $n ) {
			$this->login( 'ghost' . $n, 'wrong', 0 === $n % 2, '198.51.100.220' );
		}
		$this->assertSame( 200, $this->login( $user->user_login, 'correct-password', true, '198.51.100.220' )->get_status() );
		$this->assertSame( 401, $this->login( 'ghost30', 'wrong', true, '198.51.100.220' )->get_status() );
		$this->assertSame( 429, $this->login( 'ghost31', 'wrong', true, '198.51.100.220' )->get_status() );

		$other = $this->member();
		foreach ( range( 1, 4 ) as $n ) {
			$this->login( $other->user_login, 'wrong' . $n, false, '198.51.100.' . ( 230 + $n ) );
		}
		$this->assertSame( 200, $this->login( $other->user_login, 'correct-password', false, '198.51.100.240' )->get_status() );
		foreach ( range( 1, 4 ) as $n ) {
			$this->assertSame( 401, $this->login( $other->user_login, 'wrong' . $n, false, '198.51.100.' . ( 240 + $n ) )->get_status(), 'cleared: ' . $n );
		}
	}

	/**
	 * A forwarded header is read only from a declared proxy, rightmost entry first, and must be a valid IP.
	 *
	 * @covers-existing
	 */
	public function test_client_ip_ignores_a_spoofed_forwarded_header(): void {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.7';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 198.51.100.9';
		$this->assertSame( '203.0.113.7', \Jetonomy\client_ip(), 'no declared proxy: the header is ignored' );

		add_filter( 'jetonomy_trusted_proxies', static fn() => [ '203.0.113.7' ] );
		$this->assertSame( '198.51.100.9', \Jetonomy\client_ip(), 'declared proxy: the rightmost entry, never the first' );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, not-an-ip';
		$this->assertSame( '203.0.113.7', \Jetonomy\client_ip(), 'an invalid entry is never used' );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		remove_all_filters( 'jetonomy_trusted_proxies' );
	}

	/**
	 * The site's own branch fires core's wp_authenticate action (limiters and CAPTCHA plugins hook it) and clears the reset key.
	 *
	 * @covers-existing
	 */
	public function test_the_cookie_branch_fires_wp_authenticate_and_clears_the_activation_key(): void {
		$user = $this->member();
		global $wpdb;
		$wpdb->update( $wpdb->users, [ 'user_activation_key' => 'time:hash' ], [ 'ID' => $user->ID ] );
		clean_user_cache( $user->ID );

		$fired = 0;
		$spy   = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wp_authenticate', $spy );
		$status = $this->login( $user->user_login, 'correct-password', false, '198.51.100.90' )->get_status();
		remove_action( 'wp_authenticate', $spy );

		$this->assertSame( 200, $status );
		$this->assertSame( 1, $fired );
		$this->assertSame( '', (string) $wpdb->get_var( $wpdb->prepare( "SELECT user_activation_key FROM {$wpdb->users} WHERE ID = %d", $user->ID ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** A request authenticated by an Application Password never sends auth cookies, even past a later filter. */
	public function test_an_application_password_request_never_sends_auth_cookies(): void {
		$user = $this->member();
		remove_all_filters( 'send_auth_cookies' );
		add_filter( 'send_auth_cookies', '__return_true', 99999 );
		$this->assertTrue( apply_filters( 'send_auth_cookies', true, 0, 0, $user->ID, 'auth', '' ) );

		do_action( 'application_password_did_authenticate', $user, [] );

		$this->assertFalse( apply_filters( 'send_auth_cookies', true, 0, 0, $user->ID, 'auth', '' ) );
	}

	/** A token or sign-in step that adds and removes its own cookie stop must not take the app-password guard off. */
	public function test_a_temporary_stop_elsewhere_does_not_lift_the_app_password_guard(): void {
		$user = $this->member();
		remove_all_filters( 'send_auth_cookies' );
		wp_set_current_user( $user->ID );
		do_action( 'application_password_did_authenticate', $user, [] );

		add_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );
		remove_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );

		$seen = [];
		add_action(
			'set_logged_in_cookie',
			static function ( $cookie, $expire, $expiration, $user_id, $scheme, $token ) use ( &$seen ) {
				$seen[] = apply_filters( 'send_auth_cookies', true, $expire, $expiration, $user_id, $scheme, $token );
			},
			10,
			6
		);

		wp_update_user( [ 'ID' => $user->ID, 'user_pass' => 'another-new-password-321!' ] );

		$this->assertNotEmpty( $seen, 'core re-issued the cookie on the password change' );
		$this->assertSame( array_fill( 0, count( $seen ), false ), $seen, 'and the guard still stopped it' );
	}

	/** The site's own form sends a two-factor member to the standard login page and back to their page; never off-site. */
	public function test_the_cookie_branch_links_a_two_factor_member_to_the_login_page(): void {
		$user                                      = $this->member();
		\BuddyNext\Auth\TwoFactorService::$enabled = [ $user->ID ];
		$page                                      = home_url( '/forums/' );

		$response = $this->login( $user->user_login, 'correct-password', false, '198.51.100.32', [ 'redirect_to' => $page ] );
		$data     = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'jetonomy_second_factor', $data['code'] );
		$this->assertSame( wp_login_url( $page ), $data['data']['login_url'] );
		$this->assertStringNotContainsString( 'Use the website', $data['message'], 'the site form has its own message' );

		$offsite = $this->login( $user->user_login, 'correct-password', false, '198.51.100.33', [ 'redirect_to' => 'https://evil.example/x' ] )->get_data();
		$this->assertSame( wp_login_url(), $offsite['data']['login_url'], 'an off-site redirect_to is dropped' );

		// The app branch has no login page to link: it keeps its own answer, without the URL.
		$app = $this->login( $user->user_login, 'correct-password', true, '198.51.100.34' )->get_data();
		$this->assertArrayNotHasKey( 'login_url', (array) $app['data'] );
	}

	/** BuddyNext lets a member whose role requires two-step but who has not enrolled in to enrol: so does the site form; the app does not. */
	public function test_buddynext_role_rule_without_enrolment_blocks_the_app_only(): void {
		$user                                       = $this->member();
		\BuddyNext\Auth\TwoFactorService::$required = true;

		$this->assertSame( 200, $this->login( $user->user_login, 'correct-password', false, '198.51.100.35' )->get_status(), 'site form' );
		$this->assertSame( 409, $this->login( $user->user_login, 'correct-password', true, '198.51.100.36' )->get_status(), 'app' );
	}

	/**
	 * The site form applies core's secure_signon_cookie filter, as wp_signon() does.
	 *
	 * @covers-existing
	 */
	public function test_the_cookie_branch_applies_secure_signon_cookie(): void {
		$user    = $this->member();
		$schemes = [];
		$spy     = static function ( $cookie, $expire, $expiration, $user_id, $scheme ) use ( &$schemes ) {
			$schemes[] = $scheme;
		};
		add_action( 'set_auth_cookie', $spy, 10, 5 );

		$this->login( $user->user_login, 'correct-password', false, '198.51.100.37' );
		add_filter( 'secure_signon_cookie', '__return_true' );
		$this->login( $user->user_login, 'correct-password', false, '198.51.100.38' );
		remove_filter( 'secure_signon_cookie', '__return_true' );
		remove_action( 'set_auth_cookie', $spy, 10 );

		$this->assertSame( [ 'auth', 'secure_auth' ], $schemes );
	}
}
