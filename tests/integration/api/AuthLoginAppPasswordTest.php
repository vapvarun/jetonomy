<?php
namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\API\Auth_Controller;

/**
 * issue_app_password on POST /jetonomy/v1/auth/login — the native-app path.
 *
 * Wbcom App Auth standard (docs/standards/app-auth.md, phase J2 of the
 * rollout plan): a member signs into the Jetonomy app with their WordPress
 * password ONCE, receives a WP core Application Password, and authenticates
 * everything after over HTTP Basic. The properties pinned here are the
 * standard's: mint only after full sign-on success (wrong password mints
 * NOTHING), reconnect REPLACES the device row instead of stacking live
 * credentials, no-store on the credential response, and byte-for-byte
 * back-compat for the web login that does not send the parameter.
 */
class AuthLoginAppPasswordTest extends WP_UnitTestCase {

	private WP_REST_Server $server;

	private string $route = '/jetonomy/v1/auth/login';

	private const APP_ID = '7c3c8a10-9d2e-4f6b-8a1c-2e5d7b9f0a34';

	public function set_up(): void {
		parent::set_up();
		// These tests cover how a credential is issued; the app-on gate itself is AppLicenceGateTest.
		add_filter( 'jetonomy_app_enabled', '__return_true' );

		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server(); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
		do_action( 'rest_api_init' );
		( new Auth_Controller() )->register_routes();

		delete_transient( 'jt_auth_login_' . md5( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );

		// Core gates Application Passwords on HTTPS (or a 'local' environment
		// type) and the harness is plain-HTTP 'production'. Real deployments
		// are HTTPS; make the harness match so these tests exercise the mint,
		// not core's transport gate.
		add_filter( 'wp_is_application_passwords_available', '__return_true' );

		// wp_authenticate_application_password() refuses to even LOOK at the
		// credential outside an API request (it returns its first argument
		// untouched), and PHPUnit is not serving REST. Flip core's own
		// is-api-request filter so the authenticate round trip below tests
		// the credential, not the request context.
		add_filter( 'application_password_is_api_request', '__return_true' );
	}

	public function tear_down(): void {
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		remove_filter( 'application_password_is_api_request', '__return_true' );
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_filter( 'jetonomy_app_enabled', '__return_true' );
		parent::tear_down();
	}

	private function login( array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $this->route );
		$request->set_body_params( $body );
		return $this->server->dispatch( $request );
	}

	private function member( string $login ): int {
		return (int) self::factory()->user->create(
			[
				'user_login' => $login,
				'user_pass'  => 'correct-password',
				'role'       => 'subscriber',
			]
		);
	}

	/**
	 * The full loop: right password + issue_app_password mints a credential
	 * that actually AUTHENTICATES over Basic, and the response is no-store.
	 */
	public function test_mints_a_working_credential(): void {
		$user_id = $this->member( 'jt_app_member' );

		$response = $this->login(
			[
				'user_login'         => 'jt_app_member',
				'user_password'      => 'correct-password',
				'issue_app_password' => true,
				'device_name'        => 'Jetonomy on iPhone',
				'app_id'             => self::APP_ID,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );

		$minted = $data['app_password'];
		$this->assertSame( 'jt_app_member', $minted['username'] );
		$this->assertSame( 'Jetonomy on iPhone', $minted['name'] );
		$this->assertNotEmpty( $minted['password'] );
		$this->assertNotEmpty( $minted['uuid'] );

		$headers = $response->get_headers();
		$this->assertSame( 'no-store', $headers['Cache-Control'], 'a live credential must never be cacheable' );

		// The credential authenticates: core's own validator accepts it for
		// this member. wp_authenticate_application_password is what Basic
		// auth resolves through on a real request.
		$rows = \WP_Application_Passwords::get_user_application_passwords( $user_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( self::APP_ID, $rows[0]['app_id'], 'the per-install app_id must be stored on the row' );

		$check = wp_authenticate_application_password( null, 'jt_app_member', (string) $minted['password'] );
		$this->assertInstanceOf( \WP_User::class, $check, 'the minted password must authenticate' );
		$this->assertSame( $user_id, $check->ID );
	}

	/**
	 * Wrong password mints NOTHING — the mint sits strictly behind
	 * wp_signon(), so every authenticate-chain gate (ban, pending
	 * verification, rate limit) fails closed with it.
	 */
	public function test_wrong_password_mints_nothing(): void {
		$user_id = $this->member( 'jt_app_member_2' );

		$response = $this->login(
			[
				'user_login'         => 'jt_app_member_2',
				'user_password'      => 'wrong-password',
				'issue_app_password' => true,
				'app_id'             => self::APP_ID,
			]
		);

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame(
			[],
			\WP_Application_Passwords::get_user_application_passwords( $user_id ),
			'a failed login must never leave a credential behind'
		);
	}

	/**
	 * Reconnecting the same device REPLACES its credential row (matched by
	 * the stable app_id) instead of stacking live credentials.
	 */
	public function test_reconnect_replaces_the_device_row(): void {
		$user_id = $this->member( 'jt_app_member_3' );
		$body    = [
			'user_login'         => 'jt_app_member_3',
			'user_password'      => 'correct-password',
			'issue_app_password' => true,
			'device_name'        => 'Jetonomy on iPhone',
			'app_id'             => self::APP_ID,
		];

		$first = $this->login( $body )->get_data()['app_password'];
		$this->login( $body );
		$this->login( $body );

		$rows = \WP_Application_Passwords::get_user_application_passwords( $user_id );
		$this->assertCount( 1, $rows, 'three connects of one device must leave exactly one credential row' );
		$this->assertNotSame( $first['uuid'], $rows[0]['uuid'], 'the surviving row is the newest mint' );
	}

	/**
	 * The web login is byte-for-byte unchanged when the parameter is absent —
	 * no app_password key, no cache-control header, same message.
	 */
	public function test_web_login_response_is_unchanged(): void {
		$this->member( 'jt_app_member_4' );

		$response = $this->login(
			[
				'user_login'    => 'jt_app_member_4',
				'user_password' => 'correct-password',
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertArrayNotHasKey( 'app_password', $data );
		$this->assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
	}

	/**
	 * A malformed app_id is dropped rather than stored: the row simply
	 * carries no app_id, and matching falls back to the label.
	 */
	public function test_malformed_app_id_is_not_stored(): void {
		$user_id = $this->member( 'jt_app_member_5' );

		$this->login(
			[
				'user_login'         => 'jt_app_member_5',
				'user_password'      => 'correct-password',
				'issue_app_password' => true,
				'app_id'             => 'not-a-uuid',
			]
		);

		$rows = \WP_Application_Passwords::get_user_application_passwords( $user_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( '', (string) $rows[0]['app_id'] );
	}

	/**
	 * Administrators and editors always sign in on the website: the password form never mints for them, no web
	 * session is left behind, and the web login (no issue_app_password) is unchanged for them.
	 */
	public function test_staff_are_sent_to_the_website_and_leave_no_session(): void {
		$editor = (int) self::factory()->user->create(
			[
				'user_login' => 'jt_app_editor',
				'user_pass'  => 'correct-password',
				'role'       => 'editor',
			]
		);

		$response = $this->login(
			[
				'user_login'         => 'jt_app_editor',
				'user_password'      => 'correct-password',
				'issue_app_password' => true,
			]
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'jetonomy_second_factor', $response->as_error()->get_error_code() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $editor ), 'nothing is minted' );
		$this->assertCount( 0, \WP_Session_Tokens::get_instance( $editor )->get_all(), 'no web session token is left behind' );

		$web = $this->login(
			[
				'user_login'    => 'jt_app_editor',
				'user_password' => 'correct-password',
			]
		);
		$this->assertSame( 200, $web->get_status(), 'the web login is unchanged' );
	}

	/** A member with a second factor from another plugin, and the filter that declares one. */
	public function test_a_second_factor_refuses_the_mint(): void {
		$user_id = $this->member( 'jt_app_2fa' );
		add_filter( 'jetonomy_app_password_requires_interactive', '__return_true' );

		$response = $this->login(
			[
				'user_login'         => 'jt_app_2fa',
				'user_password'      => 'correct-password',
				'issue_app_password' => true,
			]
		);
		remove_filter( 'jetonomy_app_password_requires_interactive', '__return_true' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user_id ) );
		$this->assertCount( 0, \WP_Session_Tokens::get_instance( $user_id )->get_all() );
	}

	/** Another plugin owns sign-in and cannot be asked: fail closed. The own bridge still mints. */
	public function test_another_owner_of_sign_in_sends_members_to_the_website(): void {
		$user_id = $this->member( 'jt_app_owner' );
		$owner   = static fn( $info ) => array_merge( (array) $info, [ 'owner' => 'some-other-plugin' ] );
		add_filter( 'jetonomy_app_connect_bridge', $owner );

		$response = $this->login(
			[
				'user_login'         => 'jt_app_owner',
				'user_password'      => 'correct-password',
				'issue_app_password' => true,
			]
		);
		remove_filter( 'jetonomy_app_connect_bridge', $owner );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user_id ) );
	}

	private function app_login( string $login, string $password, string $ip ): \WP_REST_Response {
		$_SERVER['REMOTE_ADDR'] = $ip;
		return $this->login(
			[
				'user_login'         => $login,
				'user_password'      => $password,
				'issue_app_password' => true,
			]
		);
	}

	/** A blank login or password never reaches wp_authenticate(); core would fall through to cookie auth. */
	public function test_blank_input_gets_the_uniform_401_before_wp_authenticate(): void {
		$this->member( 'jt_app_blank' );
		$reached = 0;
		$spy     = static function ( $user ) use ( &$reached ) {
			++$reached;
			return $user;
		};
		add_filter( 'authenticate', $spy, 1 );

		foreach ( [ [ '', 'correct-password' ], [ 'jt_app_blank', '' ], [ 'jt_app_blank', '   ' ], [ 'jt_app_blank', '0' ] ] as $n => $pair ) {
			delete_transient( 'jt_auth_login_' . md5( '198.51.100.' . $n ) );
			$response = $this->app_login( $pair[0], $pair[1], '198.51.100.' . $n );
			$this->assertSame( 401, $response->get_status(), (string) $n );
			$this->assertSame( 'jetonomy_invalid_credentials', $response->as_error()->get_error_code() );
		}
		remove_filter( 'authenticate', $spy, 1 );

		$this->assertSame( 0, $reached, 'wp_authenticate() never ran for blank input' );
	}

	/** The app path authenticates without signing in: no session, and Two Factor style wp_login steps do not run. */
	public function test_the_app_path_does_not_fire_wp_login(): void {
		$this->member( 'jt_app_nologin' );
		$fired = 0;
		$spy   = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wp_login', $spy );
		$this->app_login( 'jt_app_nologin', 'correct-password', '198.51.100.40' );
		remove_action( 'wp_login', $spy );

		$this->assertSame( 0, $fired );
	}

	/** Five failures lock the login as typed and the IP; only those answer 429. */
	public function test_the_typed_login_locks_after_five_failures(): void {
		$user_id = $this->member( 'jt_app_lock' );
		foreach ( range( 1, 5 ) as $n ) {
			$this->assertSame( 401, $this->app_login( 'jt_app_lock', 'wrong-' . $n, '203.0.113.' . $n )->get_status() );
		}

		$locked = $this->app_login( 'jt_app_lock', 'correct-password', '203.0.113.99' );
		$this->assertSame( 429, $locked->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user_id ) );
	}

	/** A login core would rewrite, or over 100 characters, never reaches the account, even with the right password. */
	public function test_a_login_core_would_rewrite_never_reaches_the_account(): void {
		$user_id = (int) self::factory()->user->create(
			[
				'user_login' => 'jtrewrite',
				'user_email' => 'jtrewrite@example.org',
				'user_pass'  => 'correct-password',
			]
		);

		foreach ( [ 'jtrewrite@example.org&amp;', 'jtrewrite@example.org&nbsp;', 'jtrewrite%4&a;11', str_repeat( 'a', 101 ) ] as $n => $login ) {
			$response = $this->app_login( $login, 'correct-password', '192.0.2.' . $n );
			$this->assertSame( 401, $response->get_status(), $login );
		}
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $user_id ) );
	}

	/** A mint that fails is an error, not a 200 without a credential. */
	public function test_a_failed_mint_is_an_error(): void {
		$this->member( 'jt_app_nomint' );
		add_filter( 'wp_is_application_passwords_available_for_user', '__return_false' );
		$response = $this->app_login( 'jt_app_nomint', 'correct-password', '198.51.100.50' );
		remove_filter( 'wp_is_application_passwords_available_for_user', '__return_false' );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertArrayNotHasKey( 'success', (array) $response->get_data() );
	}

	/** @covers-existing */
	public function test_a_minted_credential_is_never_cacheable(): void {
		$this->member( 'jt_app_cache' );
		$response = $this->app_login( 'jt_app_cache', 'correct-password', '198.51.100.51' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	/** BuddyNext's second factor is asked even when Jetonomy owns the bridge. */
	public function test_a_buddynext_second_factor_sends_the_member_to_the_website(): void {
		if ( ! class_exists( '\\BuddyNext\\Auth\\TwoFactorService', false ) ) {
			eval( 'namespace BuddyNext\\Auth; final class TwoFactorService { public static array $enabled = array(); public static bool $required = false; public static function is_enabled( int $id ): bool { return in_array( $id, self::$enabled, true ); } public static function is_required_for( $user ): bool { return self::$required; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stub of an optional plugin.
		}
		$with    = $this->member( 'jt_app_bn2fa' );
		$without = $this->member( 'jt_app_bnplain' );
		\BuddyNext\Auth\TwoFactorService::$enabled = array( $with );

		$blocked = $this->app_login( 'jt_app_bn2fa', 'correct-password', '198.51.100.60' );
		$plain   = $this->app_login( 'jt_app_bnplain', 'correct-password', '198.51.100.61' );
		\BuddyNext\Auth\TwoFactorService::$enabled = array();

		$this->assertSame( 409, $blocked->get_status() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $with ) );
		$this->assertSame( 200, $plain->get_status(), 'a member without the factor still signs in' );
		$this->assertCount( 1, \WP_Application_Passwords::get_user_application_passwords( $without ) );
	}
}
