<?php
/**
 * Pro's staff reads refuse a moderator the private community holds back.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Permissions\Permission_Engine;

/**
 * Pro staff routes go through rest_permission(), which shares Jetonomy's held-back check.
 */
class HeldModeratorStaffRoutesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_require_login_for_content' );
		remove_all_filters( 'jetonomy_content_can_access' );
		Permission_Engine::reset_memo();
		parent::tear_down();
	}

	public function test_held_back_moderator_cannot_list_moderation_rules(): void {
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		$moderation = new \Jetonomy_Pro\Extensions\Advanced_Moderation\Extension();
		$moderation->activate();
		$moderation->boot();
		global $wp_rest_server;
		$server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		add_filter( 'jetonomy_require_login_for_content', '__return_true' );
		$moderator = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $moderator )->add_cap( 'jetonomy_moderate' );
		wp_set_current_user( $moderator );
		$this->assertSame( 200, $server->dispatch( new WP_REST_Request( 'GET', '/jetonomy/v1/moderation/rules' ) )->get_status(), 'Control: a moderator the site lets in.' );

		add_filter( 'jetonomy_content_can_access', static fn( $allowed, $user_id ) => $moderator === $user_id ? false : $allowed, 10, 2 );
		Permission_Engine::reset_memo();
		$response = $server->dispatch( new WP_REST_Request( 'GET', '/jetonomy/v1/moderation/rules' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'jetonomy_community_forbidden', $response->as_error()->get_error_code() );
	}
}
