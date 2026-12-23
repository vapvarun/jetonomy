<?php
/**
 * A plugin that holds an account (approval queues, for example) refuses through wp_authenticate_user, which WordPress
 * runs before it checks the password. The sign-in box shows that plugin's reason only once the password is proven
 * right; otherwise it answers like any bad sign-in, so a stranger cannot learn which accounts exist or wait.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration\API;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;
use Jetonomy\API\Auth_Controller;

class AuthLoginRefusalTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $waiting;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		( new Auth_Controller() )->register_routes();
		delete_transient( 'jt_auth_login_' . md5( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );

		$this->waiting = self::factory()->user->create(
			array(
				'user_login' => 'jt_waiting',
				'user_email' => 'waiting@example.test',
				'user_pass'  => 'right-password',
			)
		);
		// The shape of an approval plugin's refusal: before the password check, with markup in the message. It declares
		// its code; a lockout plugin refusing the same way does not.
		add_filter(
			'wp_authenticate_user',
			function ( $user ) {
				if ( $user instanceof \WP_User && (int) $user->ID === $this->waiting ) {
					return new WP_Error( 'acme_awaiting_approval', '<strong>Error:</strong> Your account is awaiting administrator approval.' );
				}
				if ( $user instanceof \WP_User && 'jt_locked' === $user->user_login ) {
					return new WP_Error( 'too_many_retries', 'Too many failed attempts. Try again in 20 minutes.' );
				}
				return $user;
			}
		);
		add_filter( 'jetonomy_login_held_account_codes', static fn( array $codes ): array => array_merge( $codes, array( 'acme_awaiting_approval' ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_authenticate_user' );
		remove_all_filters( 'jetonomy_login_held_account_codes' );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function sign_in( string $login, string $password ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/auth/login' );
		$request->set_body_params(
			array(
				'user_login'    => $login,
				'user_password' => $password,
			)
		);
		return $this->server->dispatch( $request );
	}

	public function test_the_right_password_shows_the_refusing_plugins_own_reason(): void {
		foreach ( array( 'jt_waiting', 'waiting@example.test' ) as $login ) {
			$res = $this->sign_in( $login, 'right-password' );
			$this->assertSame( 403, $res->get_status(), $login );
			$this->assertSame( 'acme_awaiting_approval', $res->get_data()['code'], $login );
			$this->assertSame( 'Error: Your account is awaiting administrator approval.', $res->get_data()['message'], $login );
		}
		$this->assertSame( 0, get_current_user_id(), 'a held account was signed in' );
	}

	/** @covers-existing A wrong password keeps the generic answer. */
	public function test_a_wrong_password_does_not_tell_a_stranger_the_account_waits(): void {
		$res = $this->sign_in( 'jt_waiting', 'guess' );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'jetonomy_invalid_credentials', $res->get_data()['code'] );
	}

	/** @covers-existing A lockout keeps the generic answer. */
	public function test_an_undeclared_refusal_such_as_a_lockout_answers_the_same_for_any_password(): void {
		self::factory()->user->create( array( 'user_login' => 'jt_locked', 'user_pass' => 'right-password' ) );
		$right = $this->sign_in( 'jt_locked', 'right-password' );
		$wrong = $this->sign_in( 'jt_locked', 'guess' );
		$this->assertSame( 401, $right->get_status(), 'a locked-out guesser can tell the right password' );
		$this->assertSame( $wrong->get_status(), $right->get_status() );
		$this->assertSame( $wrong->get_data(), $right->get_data() );
	}

	/**
	 * @covers-existing An unknown account and a plain bad password keep the generic answer.
	 */
	public function test_unknown_users_and_core_errors_keep_the_generic_answer(): void {
		$res = $this->sign_in( 'nobody_here', 'right-password' );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( 'jetonomy_invalid_credentials', $res->get_data()['code'] );

		self::factory()->user->create( array( 'user_login' => 'jt_plain', 'user_pass' => 'pw-one' ) );
		$this->assertSame( 'jetonomy_invalid_credentials', $this->sign_in( 'jt_plain', 'pw-two' )->get_data()['code'] );
		$this->assertSame( 200, $this->sign_in( 'jt_plain', 'pw-one' )->get_status() );
	}
}
