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
			eval( 'namespace BuddyNext\Auth; final class TwoFactorService { public static array $enabled = array(); public static function is_enabled( int $id ): bool { return in_array( $id, self::$enabled, true ); } public static function is_required_for( $user ): bool { return false; } }' );
		}
		// phpcs:enable Squiz.PHP.Eval.Discouraged
	}

	public function set_up(): void {
		parent::set_up();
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
		unset( $GLOBALS['simba_two_factor_authentication'], $_COOKIE[ AUTH_COOKIE ] );
		remove_filter( 'jetonomy_app_enabled', '__return_true' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function login( string $login, string $password, bool $app, string $ip ): \WP_REST_Response {
		$_SERVER['REMOTE_ADDR'] = $ip;
		$request                = new WP_REST_Request( 'POST', '/jetonomy/v1/auth/login' );
		$request->set_body_params(
			[
				'user_login'         => $login,
				'user_password'      => $password,
				'issue_app_password' => $app,
			]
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

	/** A valid auth cookie on the request never stands in for the typed login, on either branch. */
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
}
