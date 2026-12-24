<?php
/**
 * PATCH /users/me refuses a display name before it writes anything, so a
 * rejected save does not leave the profile half updated.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;

class ProfileSaveAtomicTest extends WP_UnitTestCase {

	private WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function patch( array $body ) {
		$request = new WP_REST_Request( 'PATCH', '/jetonomy/v1/users/me' );
		$request->set_body_params( $body );
		return $this->server->dispatch( $request );
	}

	public function test_refused_display_name_saves_nothing(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Bob', 'first_name' => 'Bob', 'nickname' => 'bob' ) );
		wp_set_current_user( $user_id );

		$res = $this->patch(
			array(
				'nickname'      => 'admin',
				'first_name'    => 'Robert',
				'display_name'  => 'admin',
				'email_opt_out' => 1,
			)
		);

		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'bob', get_user_meta( $user_id, 'nickname', true ), 'nickname untouched' );
		$this->assertSame( 'Bob', get_user_meta( $user_id, 'first_name', true ), 'first name untouched' );
		$this->assertEmpty( get_user_meta( $user_id, 'jetonomy_email_opt_out', true ), 'opt-out untouched' );
	}

	/**
	 * @covers-existing Saving new name parts with a matching display name already worked.
	 */
	public function test_new_name_parts_and_matching_display_name_save_together(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'bob', 'first_name' => '', 'last_name' => '' ) );
		wp_set_current_user( $user_id );

		$res = $this->patch(
			array(
				'first_name'   => 'Robert',
				'last_name'    => 'Lee',
				'display_name' => 'Robert Lee',
			)
		);

		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'Robert Lee', get_userdata( $user_id )->display_name );
		$this->assertSame( 'Lee', get_user_meta( $user_id, 'last_name', true ) );
	}

	public function test_get_me_returns_the_name_parts_a_member_can_rebuild_a_name_from(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Jordan Ellis', 'first_name' => '', 'last_name' => '', 'nickname' => 'alice' ) );
		wp_set_current_user( $user_id );

		$this->assertSame( 200, $this->patch( array( 'display_name' => 'alice' ) )->get_status() );
		$me = $this->server->dispatch( new WP_REST_Request( 'GET', '/jetonomy/v1/users/me' ) )->get_data();
		$this->assertNotContains( 'Jordan Ellis', $me['display_name_choices'], 'the old name is gone from the list' );
		$this->assertSame( array( '', '', 'alice' ), array( $me['first_name'], $me['last_name'], $me['nickname'] ) );

		// The way back: the parts the app now shows, saved with the name in one request.
		$res = $this->patch( array( 'first_name' => 'Jordan', 'last_name' => 'Ellis', 'display_name' => 'Jordan Ellis' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'Jordan Ellis', get_userdata( $user_id )->display_name );
	}

	/** @covers-existing The negative case: another member never saw these fields, before or after. */
	public function test_another_members_profile_never_carries_their_name_parts(): void {
		$other = self::factory()->user->create( array( 'first_name' => 'Secret', 'last_name' => 'Surname', 'nickname' => 'sneaky' ) );
		wp_set_current_user( self::factory()->user->create() );

		$data = $this->server->dispatch( new WP_REST_Request( 'GET', "/jetonomy/v1/users/{$other}" ) )->get_data();
		$this->assertIsArray( $data );
		foreach ( array( 'first_name', 'last_name', 'nickname' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $data, "{$key} is the member's own data" );
		}
	}

	/** WordPress stores "Smith & Sons" as "Smith &amp; Sons"; the website's form and the app send it back as typed. */
	public function test_a_name_with_an_ampersand_can_be_kept_and_picked(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Smith &amp; Sons', 'first_name' => '', 'last_name' => '' ) );
		wp_set_current_user( $user_id );
		kses_init_filters();

		foreach ( array( 'Smith & Sons', 'Smith &amp; Sons', 'Smith & Sons' ) as $sent ) {
			$this->assertSame( 200, $this->patch( array( 'display_name' => $sent, 'bio' => 'Hi' ) )->get_status(), $sent );
			$this->assertSame( 'Smith &amp; Sons', get_userdata( $user_id )->display_name, 'stored once encoded' );
		}
		$this->assertSame( 400, $this->patch( array( 'display_name' => 'Smith & Sons Ltd' ) )->get_status(), 'any other name is still refused' );
	}

	public function test_a_reserved_name_written_as_code_is_refused(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Bob' ) );
		wp_set_current_user( $user_id );

		foreach ( array( 'Administrator', '&#65;dministrator' ) as $sent ) {
			$this->assertSame( 400, $this->patch( array( 'nickname' => '&#65;dministrator', 'display_name' => $sent ) )->get_status(), $sent );
		}
		$this->assertSame( 'Bob', get_userdata( $user_id )->display_name );
	}
}
