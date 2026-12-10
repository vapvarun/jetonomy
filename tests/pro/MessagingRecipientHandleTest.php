<?php
/**
 * P2(b): the DM recipient typeahead never matches on, or returns, a member's login (an email on email-as-username sites).
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use WP_REST_Request;

class MessagingRecipientHandleTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
	}

	private function search( string $q ): array {
		$req = new WP_REST_Request( 'GET', '/jetonomy/v1/messaging/recipient-suggestions' );
		$req->set_param( 'q', $q );
		$res = ( new \Jetonomy_Pro\Extensions\Private_Messaging\Extension() )->rest_recipient_suggestions( $req );
		return (array) rest_ensure_response( $res )->get_data();
	}

	public function test_search_by_email_login_finds_nothing_and_results_carry_the_handle(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$email = 'dm' . wp_rand( 1000, 9999 ) . '@example.test';
		$id    = wp_insert_user(
			array(
				'user_login'   => $email,
				'user_pass'    => wp_generate_password(),
				'display_name' => 'Dana Quill',
			)
		);
		wp_set_current_user( $admin );

		$this->assertSame( array(), $this->search( $email ), 'typing an address must not resolve a member' );

		$rows = $this->search( 'Dana Quill' );
		$this->assertCount( 1, $rows );
		$this->assertSame( get_userdata( $id )->user_nicename, $rows[0]['user_login'] );
		$this->assertStringNotContainsString( 'example.test', (string) wp_json_encode( $rows ) );
	}
}
