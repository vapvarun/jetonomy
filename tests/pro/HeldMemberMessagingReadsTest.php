<?php
/**
 * Pro's message reads refuse a member the private community holds back.
 *
 * They checked only is_user_logged_in(), so a held member read their
 * conversations, messages, unread count and recipient suggestions.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Permissions\Permission_Engine;

class HeldMemberMessagingReadsTest extends WP_UnitTestCase {

	private const READS = array(
		'/jetonomy/v1/conversations',
		'/jetonomy/v1/conversations/unread-count',
		'/jetonomy/v1/messaging/recipient-suggestions',
	);

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_require_login_for_content' );
		remove_all_filters( 'jetonomy_content_can_access' );
		Permission_Engine::reset_memo();
		parent::tear_down();
	}

	public function test_held_back_member_cannot_read_messages(): void {
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		$messaging = new \Jetonomy_Pro\Extensions\Private_Messaging\Extension();
		$messaging->activate();
		$messaging->boot();
		global $wp_rest_server;
		$server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $member )->add_cap( 'jetonomy_moderate' ); // Passes the messaging trust bar.
		wp_set_current_user( $member );
		$get = static function ( string $route ) use ( $server ) {
			$request = new WP_REST_Request( 'GET', $route );
			$request->set_param( 'q', 'ali' );
			return $server->dispatch( $request );
		};
		foreach ( self::READS as $route ) {
			$this->assertSame( 200, $get( $route )->get_status(), 'Control: ' . $route );
		}

		add_filter( 'jetonomy_require_login_for_content', '__return_true' );
		add_filter( 'jetonomy_content_can_access', '__return_false' );
		Permission_Engine::reset_memo();
		foreach ( array_merge( self::READS, array( '/jetonomy/v1/conversations/1', '/jetonomy/v1/conversations/1/messages' ) ) as $route ) {
			$response = $get( $route );
			$this->assertSame( 403, $response->get_status(), $route );
			$this->assertSame( 'jetonomy_community_forbidden', $response->as_error()->get_error_code(), $route );
		}
	}
}
