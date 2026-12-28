<?php
/**
 * The proof behind "Delete my account" (Account Deletion Standard, "Proof of the request", owner 2026-12-29): the
 * account password starts the wait at once; "I don't know my password" emails the core link instead; both are
 * limited per member, password tries before the check. No "type DELETE".
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\Privacy;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class DeleteAccountProofTest extends WP_UnitTestCase {

	/** @var array<int, array{to:string,subject:string,message:string}> */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $pre, $atts ) {
				$this->mails[] = array(
					'to'      => (string) ( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : $atts['to'] ),
					'subject' => (string) $atts['subject'],
					'message' => (string) $atts['message'],
				);
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function member(): int {
		return self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_pass'  => 'right-horse-battery',
				'user_email' => 'member' . wp_rand() . '@example.test',
			)
		);
	}

	/** @return array{0:int,1:array} */
	private function ask( int $uid, array $body ): array {
		wp_set_current_user( $uid );
		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/account/delete' );
		$request->set_body_params( $body );
		$response = rest_get_server()->dispatch( $request );
		return array( $response->get_status(), (array) $response->get_data() );
	}

	public function test_the_password_starts_the_wait_at_once_with_one_cancel_email(): void {
		$uid               = $this->member();
		[ $status, $data ] = $this->ask( $uid, array( 'password' => 'right-horse-battery' ) );

		$this->assertSame( 200, $status, wp_json_encode( $data ) );
		$this->assertSame( 'scheduled', $data['status'] );
		$this->assertTrue( Privacy::is_paused( $uid ) );
		$this->assertSame( 'request-confirmed', get_post_status( (int) $data['request_id'] ) );

		$to_member = array_values( array_filter( $this->mails, static fn( $m ) => str_contains( $m['to'], get_userdata( $uid )->user_email ) ) );
		$this->assertCount( 1, $to_member, 'one email to the member: the date and Cancel' );
		$this->assertStringContainsString( '#account-deletion', $to_member[0]['message'], 'with a Cancel link' );
	}

	public function test_a_wrong_password_changes_nothing(): void {
		$uid               = $this->member();
		[ $status, $data ] = $this->ask( $uid, array( 'password' => 'wrong' ) );

		$this->assertSame( 403, $status );
		$this->assertSame( 'jetonomy_bad_password', $data['code'] );
		$this->assertFalse( Privacy::is_paused( $uid ) );
		$this->assertSame( 'none', Privacy::deletion_status( $uid )['status'] );
	}

	public function test_i_do_not_know_my_password_emails_the_link_and_opening_it_starts_the_wait(): void {
		$uid               = $this->member();
		[ $status, $data ] = $this->ask( $uid, array( 'method' => 'email' ) );

		$this->assertSame( 200, $status, wp_json_encode( $data ) );
		$this->assertSame( 'pending', $data['status'] );
		$this->assertFalse( Privacy::is_paused( $uid ), 'nothing starts before the link is opened' );
		$this->assertNotEmpty( $this->mails, 'the confirmation link is emailed' );

		do_action( 'user_request_action_confirmed', (int) $data['request_id'] );
		$this->assertTrue( Privacy::is_paused( $uid ) );
	}

	public function test_password_tries_and_link_requests_are_limited_per_member_each_on_its_own(): void {
		$uid = $this->member();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 403, $this->ask( $uid, array( 'password' => 'wrong' ) )[0] );
		}
		$this->assertSame( 429, $this->ask( $uid, array( 'password' => 'right-horse-battery' ) )[0], 'counted before the check: even the right password waits' );
		$this->assertFalse( Privacy::is_paused( $uid ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 200, $this->ask( $uid, array( 'method' => 'email' ) )[0], 'link requests have their own limit' );
		}
		$this->assertSame( 429, $this->ask( $uid, array( 'method' => 'email' ) )[0] );
	}

	/**
	 * A request confirmed some other way (the site owner's own, for another purpose) is never a member's proof: without
	 * the password it goes back to waiting for the member's own emailed link.
	 */
	public function test_the_email_path_never_adopts_a_request_confirmed_some_other_way(): void {
		$uid   = $this->member();
		$owner = wp_create_user_request( get_userdata( $uid )->user_email, 'remove_personal_data' );
		$this->assertIsInt( $owner );
		_wp_privacy_account_request_confirmed( $owner );
		$this->assertSame( 'request-confirmed', get_post_status( $owner ) );

		[ $status, $data ] = $this->ask( $uid, array( 'method' => 'email' ) );
		$this->assertSame( 200, $status, wp_json_encode( $data ) );
		$this->assertFalse( Privacy::is_paused( $uid ), 'no password and no link opened: nothing starts' );
		$this->assertSame( 'pending', $data['status'] );
		$this->assertSame( 'request-pending', get_post_status( $owner ) );
	}
}
