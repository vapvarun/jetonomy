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
		$this->assertStringContainsString( 'jetonomy_cancel_deletion=1', $to_member[0]['message'], 'with a Cancel link' );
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

		wp_set_current_user( $uid ); // The emailed link counts only when opened signed in as the member.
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
		$this->assertSame( 409, $status, wp_json_encode( $data ) );
		$this->assertSame( 'jetonomy_delete_use_password', $data['code'] ?? '' );
		$this->assertFalse( Privacy::is_paused( $uid ), 'no password and no link opened: nothing starts' );
		$this->assertSame( 'request-confirmed', get_post_status( $owner ), "the owner's request is left as it was" );
		$this->assertNotEmpty( get_post_meta( $owner, '_wp_user_request_confirmed_timestamp', true ) );
		$this->assertEmpty( wp_get_user_request( $owner )->request_data, 'and not marked as the member\'s' );
	}

	/**
	 * A request the site owner filed, adopted by the member's password, goes back to the owner as it was on Cancel:
	 * never deleted. Only requests the plugin filed are deleted.
	 */
	public function test_cancel_gives_an_adopted_owner_request_back(): void {
		foreach ( array( 'pending', 'confirmed' ) as $how ) {
			$uid   = $this->member();
			$owner = wp_create_user_request( get_userdata( $uid )->user_email, 'remove_personal_data', array( 'note' => 'owner' ) );
			if ( 'confirmed' === $how ) {
				_wp_privacy_account_request_confirmed( $owner );
			}
			[ $status, $data ] = $this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
			$this->assertSame( 200, $status, wp_json_encode( $data ) );
			$this->assertTrue( Privacy::is_paused( $uid ) );
			$this->assertSame( $owner, (int) $data['request_id'], 'the owner request is reused' );

			wp_set_current_user( $uid );
			$this->assertTrue( Privacy::cancel_account_deletion( $uid ) );
			$this->assertFalse( Privacy::is_paused( $uid ) );
			$back = wp_get_user_request( $owner );
			$this->assertNotFalse( $back, "$how: the owner's request is not deleted" );
			$this->assertSame( 'request-' . $how, $back->status, "$how: back to its own status" );
			$this->assertSame( array( 'note' => 'owner' ), (array) $back->request_data, "$how: without the member's marks" );
			$this->assertSame( 'pending' === $how, empty( get_post_meta( $owner, '_wp_user_request_confirmed_timestamp', true ) ) );
		}

		// The plugin's own request is deleted on Cancel.
		$uid = $this->member();
		[ , $data ] = $this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
		$this->assertTrue( Privacy::cancel_account_deletion( $uid ) );
		$this->assertNull( get_post( (int) $data['request_id'] ) );
	}

	/** While the emailed link waits, the password still starts the wait (Edit Profile and the app offer both). */
	public function test_the_password_starts_the_wait_while_a_link_is_pending(): void {
		$uid = $this->member();
		[ , $data ] = $this->ask( $uid, array( 'method' => 'email' ) );
		$this->assertSame( 'pending', $data['status'] );
		[ $status, $data ] = $this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
		$this->assertSame( 200, $status, wp_json_encode( $data ) );
		$this->assertSame( 'scheduled', $data['status'] );
		$this->assertTrue( Privacy::is_paused( $uid ) );
	}

	/** Cancel, from any door (they all go through cancel_account_deletion()), sends one email saying so. */
	public function test_cancel_sends_one_email_with_the_change_password_line(): void {
		$uid = $this->member();
		$this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
		$this->mails = array();
		$this->assertTrue( Privacy::cancel_account_deletion( $uid ) );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( get_userdata( $uid )->user_email, $this->mails[0]['to'] );
		$this->assertStringContainsString( 'cancelled', $this->mails[0]['subject'] );
		$this->assertStringContainsString( "If this wasn't you, change your password: " . wp_lostpassword_url(), $this->mails[0]['message'] );
	}

	/** A paused member's app signs out by revoking its application password through core: never refused. */
	public function test_a_paused_member_can_revoke_their_app_password(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$uid = $this->member();
		[ , $app ] = \WP_Application_Passwords::create_new_application_password( $uid, array( 'name' => 'phone' ) );
		$this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
		$this->assertTrue( Privacy::is_paused( $uid ) );

		wp_set_current_user( $uid );
		$r = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/wp/v2/users/me/application-passwords/' . $app['uuid'] ) );
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $r->get_data() ) );
		$this->assertNull( \WP_Application_Passwords::get_user_application_password( $uid, $app['uuid'] ) );
	}

	/** Erase Personal Data pressed during the wait does not delete early: done, with the date. */
	public function test_erase_personal_data_waits_for_a_members_own_deletion(): void {
		global $wpdb;
		$uid = $this->member();
		$this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
		$wpdb->insert( \Jetonomy\table( 'notifications' ), array( 'user_id' => $uid, 'type' => 'qa', 'created_at' => '2026-12-29 00:00:00' ) );

		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['jetonomy']['callback'];
		$out    = call_user_func( $eraser, get_userdata( $uid )->user_email, 1 );
		$this->assertTrue( $out['done'] );
		$this->assertSame( 0, $out['items_removed'] );
		$this->assertStringContainsString( wp_date( 'Y', Privacy::delete_after( $uid ) ), implode( ' ', $out['messages'] ) );
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \Jetonomy\table( 'notifications' ) . ' WHERE user_id = %d', $uid ) ) );
	}

	/** A request the owner completed during the wait still ends in deleting the account, never in unpausing it. */
	public function test_the_job_deletes_the_account_when_the_owner_completed_the_request_early(): void {
		add_filter( 'jetonomy_account_delete_wait', '__return_zero' );
		$uid = $this->member();
		[ , $data ] = $this->ask( $uid, array( 'password' => 'right-horse-battery' ) );
		$this->assertTrue( Privacy::is_paused( $uid ) );
		require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
		_wp_privacy_completed_request( (int) $data['request_id'] );

		for ( $i = 0; $i < 20 && get_userdata( $uid ); $i++ ) {
			do_action( Privacy::ERASE_HOOK, $uid, get_current_blog_id() );
		}
		clean_user_cache( $uid );
		$this->assertFalse( get_userdata( $uid ), 'the account is deleted, not handed back without its content' );
	}
}
