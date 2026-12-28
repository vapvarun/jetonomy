<?php
/**
 * The delete-account request limit counts each member, not the network: members behind one office or mobile
 * network must not use up each other's attempts.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;

class DeleteAccountLimitTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9'; // One shared address for both members.
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function ask( int $user_id ): int {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'DELETE', '/jetonomy/v1/users/me' );
		$request->set_body_params( array( 'confirm' => 'nope' ) ); // Refused after the limiter: every try counts.
		return rest_get_server()->dispatch( $request )->get_status();
	}

	public function test_one_members_tries_do_not_block_another_on_the_same_network(): void {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertNotSame( 429, $this->ask( $first ) );
		}
		$this->assertSame( 429, $this->ask( $first ), 'The member who used up the tries is limited.' );
		$this->assertNotSame( 429, $this->ask( $second ), 'Another member on the same network is not.' );
	}
}
