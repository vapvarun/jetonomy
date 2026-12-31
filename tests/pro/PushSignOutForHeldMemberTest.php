<?php
/**
 * Sign-out removes the phone even for a member the private community holds back.
 *
 * The app unregisters the device at sign-out and then drops its password, so a refused
 * DELETE leaves a signed-out phone receiving pushes. Registering stays closed to them.
 * Card 10629396575.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use Jetonomy\DB\Schema;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class PushSignOutForHeldMemberTest extends WP_UnitTestCase {

	private int $member;
	private WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		add_filter( 'jetonomy_app_enabled', '__return_true', 20 );
		Schema::create_tables();
		$ext = new \Jetonomy_Pro\Extensions\Web_Push\Extension();
		$ext->activate();
		$ext->boot();
		update_option( 'jetonomy_pro_web_push', array( 'enabled' => true ) );
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$member       = $this->member;
		add_filter( 'jetonomy_require_login_for_content', '__return_true' );
		add_filter( 'jetonomy_content_can_access', static fn( $allowed, $user_id ) => $member === $user_id ? false : $allowed, 10, 2 );
		wp_set_current_user( $this->member );
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_require_login_for_content' );
		remove_all_filters( 'jetonomy_content_can_access' );
		remove_filter( 'jetonomy_app_enabled', '__return_true', 20 );
		parent::tear_down();
	}

	private function call( string $method, string $route, array $params ): int {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		$request->set_query_params( $params );
		return $this->server->dispatch( $request )->get_status();
	}

	public function test_held_member_can_remove_their_device_but_not_add_one(): void {
		$token = 'ExponentPushToken[held-member-phone]';
		$this->assertNotSame( 403, $this->call( 'DELETE', '/jetonomy/v1/push/register-device', array( 'expo_push_token' => $token ) ) );
		$this->assertNotSame( 403, $this->call( 'DELETE', '/jetonomy/v1/push/subscribe', array( 'endpoint' => 'https://push.example.com/held' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/jetonomy/v1/push/register-device', array( 'expo_push_token' => $token, 'platform' => 'ios' ) ) );
	}

	public function test_paused_member_can_remove_their_device_but_not_add_one(): void {
		remove_all_filters( 'jetonomy_content_can_access' );
		add_filter( 'pre_wp_mail', '__return_true' );
		$filed = \Jetonomy\Privacy::request_account_deletion( get_userdata( $this->member ) );
		wp_set_current_user( $this->member ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		$this->assertTrue( \Jetonomy\Privacy::is_paused( $this->member ) );
		wp_set_current_user( $this->member );
		$token = 'ExponentPushToken[paused-member-phone]';
		$this->assertNotSame( 403, $this->call( 'DELETE', '/jetonomy/v1/push/register-device', array( 'expo_push_token' => $token ) ) );
		$this->assertNotSame( 403, $this->call( 'DELETE', '/jetonomy/v1/push/subscribe', array( 'endpoint' => 'https://push.example.com/paused' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/jetonomy/v1/push/register-device', array( 'expo_push_token' => $token, 'platform' => 'ios' ) ) );
	}

	public function test_unverified_member_can_remove_their_device(): void {
		remove_all_filters( 'jetonomy_content_can_access' );
		update_user_meta( $this->member, '_jetonomy_pending_verification', 1 );
		$this->assertNotSame( 403, $this->call( 'DELETE', '/jetonomy/v1/push/register-device', array( 'expo_push_token' => 'ExponentPushToken[x]' ) ) );
	}
}
