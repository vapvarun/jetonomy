<?php
/**
 * Proof of the request (Account Deletion Standard, owner 2026-12-29): the "I don't know my password" email link
 * starts the wait only when opened signed in as that member.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Privacy;

class AccountDeletionConfirmNeedsMemberTest extends WP_UnitTestCase {

	private int $member;
	private int $request;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->request = (int) wp_create_user_request(
			get_userdata( $this->member )->user_email,
			'remove_personal_data',
			array(
				Privacy::APP_DELETE_FLAG  => true,
				Privacy::REQUEST_USER_KEY => $this->member,
			)
		);
	}

	private function open_link_as( int $user_id ): void {
		wp_set_current_user( $user_id );
		do_action( 'user_request_action_confirmed', $this->request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
	}

	private function assert_refused_and_untouched(): void {
		$this->assertSame( 'request-pending', get_post_status( $this->request ), 'the link must still work after sign-in' );
		$this->assertFalse( Privacy::is_paused( $this->member ) );
	}

	public function test_signed_out_link_shows_sign_in_and_does_not_start_the_wait(): void {
		$this->expectException( \WPDieException::class );
		try {
			$this->open_link_as( 0 );
		} finally {
			$this->assert_refused_and_untouched();
		}
	}

	public function test_signed_in_as_someone_else_does_not_start_the_wait(): void {
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->expectException( \WPDieException::class );
		try {
			$this->open_link_as( $other );
		} finally {
			$this->assert_refused_and_untouched();
		}
	}

	public function test_signed_in_as_the_member_starts_the_wait(): void {
		$this->open_link_as( $this->member );
		$this->assertTrue( Privacy::is_paused( $this->member ) );
		$this->assertSame( 'request-confirmed', get_post_status( $this->request ) );
	}
}
