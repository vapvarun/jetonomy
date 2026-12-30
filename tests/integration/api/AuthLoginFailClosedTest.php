<?php
namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\API\Auth_Controller;

/**
 * A second-factor plugin whose class is present but whose expected method is not counts as yes.
 *
 * A class cannot be undefined, so each case runs in its own process.
 */
class AuthLoginFailClosedTest extends WP_UnitTestCase {

	private function app_login_status(): int {
		add_filter( 'jetonomy_app_enabled', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
		do_action( 'rest_api_init' );
		( new Auth_Controller() )->register_routes();

		$user    = get_userdata( (int) self::factory()->user->create( [ 'role' => 'subscriber', 'user_pass' => 'correct-password' ] ) );
		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/auth/login' );
		$request->set_body_params(
			[
				'user_login'         => $user->user_login,
				'user_password'      => 'correct-password',
				'issue_app_password' => true,
			]
		);
		$_SERVER['REMOTE_ADDR'] = '198.51.100.77';

		return $wp_rest_server->dispatch( $request )->get_status();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_two_factor_class_without_its_method_fails_closed(): void {
		eval( 'final class Two_Factor_Core {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stub of an optional plugin, missing the method.
		$this->assertSame( 409, $this->app_login_status() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wordfence_object_without_requires_2fa_fails_closed(): void {
		eval( 'namespace WordfenceLS; final class Controller_Users { public static function shared(): self { return new self(); } public function has_2fa_active( $u ): bool { return false; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stub, missing requires_2fa.
		$this->assertSame( 409, $this->app_login_status() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_buddynext_class_without_its_methods_fails_closed(): void {
		eval( 'namespace BuddyNext\Auth; final class TwoFactorService {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stub, missing is_enabled.
		$this->assertSame( 409, $this->app_login_status() );
	}
}
