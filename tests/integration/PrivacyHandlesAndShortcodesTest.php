<?php
/**
 * P2 (a)(b)(c): no email on the wire, no hidden space through a shortcode, no email-derived handle.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\DB\Schema;
use Jetonomy\Handles;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;
use WP_UnitTestCase;

class PrivacyHandlesAndShortcodesTest extends WP_UnitTestCase {

	private int $cat;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		$this->cat = (int) Category::create(
			array(
				'name' => 'Priv',
				'slug' => 'priv-' . uniqid(),
			)
		);
	}

	private function space( string $visibility ): array {
		$id = (int) Space::create(
			array(
				'title'       => ucfirst( $visibility ) . ' room ' . uniqid(),
				'category_id' => $this->cat,
				'type'        => 'forum',
				'visibility'  => $visibility,
			),
			0
		);
		return array( $id, Space::find( $id )->slug );
	}

	/** A member whose login (and so core's default nicename) is an email. */
	private function email_member(): \WP_User {
		$email = 'kim' . wp_rand( 1000, 9999 ) . '@example.test';
		$id    = wp_insert_user(
			array(
				'user_login' => $email,
				'user_pass'  => wp_generate_password(),
				'user_email' => $email,
			)
		);
		$this->assertIsInt( $id );
		return get_userdata( $id );
	}

	public function test_new_email_login_gets_a_non_email_handle(): void {
		$user = $this->email_member();

		$this->assertStringNotContainsString( 'example', $user->user_nicename );
		$this->assertStringNotContainsString( 'kim', $user->user_nicename );
		$this->assertStringStartsWith( 'member-', $user->user_nicename );
		$this->assertStringNotContainsString( 'kim', \Jetonomy\community_profile_url( $user->ID ) );
		$this->assertSame( $user->user_nicename, $user->display_name, 'the email is not the shown name either' );
	}

	/** @covers-existing */
	public function test_a_nicename_the_caller_chose_and_non_email_logins_are_left_alone(): void {
		$chosen = wp_insert_user(
			array(
				'user_login'    => 'chosen' . wp_rand( 1000, 9999 ) . '@example.test',
				'user_nicename' => 'my-pick',
				'user_pass'     => wp_generate_password(),
			)
		);
		$this->assertSame( 'my-pick', get_userdata( $chosen )->user_nicename );

		$plain = self::factory()->user->create( array( 'user_login' => 'plainjane' ) );
		$this->assertSame( 'plainjane', get_userdata( $plain )->user_nicename );
	}

	/** @covers-existing */
	public function test_an_update_never_rewrites_the_nicename(): void {
		$user = $this->email_member();
		global $wpdb;
		$old = sanitize_title( $user->user_login );
		$wpdb->update( $wpdb->users, array( 'user_nicename' => $old ), array( 'ID' => $user->ID ) );
		clean_user_cache( $user->ID );

		wp_update_user(
			array(
				'ID'           => $user->ID,
				'display_name' => 'Kim',
			)
		);

		$this->assertSame( $old, get_userdata( $user->ID )->user_nicename );
	}

	public function test_repair_dry_run_changes_nothing_and_repair_fixes_only_login_derived_handles(): void {
		global $wpdb;
		$leaky = $this->email_member();
		$wpdb->update( $wpdb->users, array( 'user_nicename' => sanitize_title( $leaky->user_login ) ), array( 'ID' => $leaky->ID ) );
		$kept = wp_insert_user(
			array(
				'user_login'    => 'kept' . wp_rand( 1000, 9999 ) . '@example.test',
				'user_nicename' => 'owner-chose-this',
				'user_pass'     => wp_generate_password(),
			)
		);
		clean_user_cache( $leaky->ID );

		$dry = Handles::repair_slice( 0, false );
		$this->assertContains( (int) $leaky->ID, array_column( $dry['changed'], 'id' ) );
		$this->assertNotContains( (int) $kept, array_column( $dry['changed'], 'id' ) );
		$this->assertSame( sanitize_title( $leaky->user_login ), get_userdata( $leaky->ID )->user_nicename, 'dry run writes nothing' );

		Handles::run_batch( 0 );

		$this->assertStringStartsWith( 'member-', get_userdata( $leaky->ID )->user_nicename );
		$this->assertSame( 'owner-chose-this', get_userdata( $kept )->user_nicename );
	}

	public function test_profile_user_never_resolves_an_email_as_a_login(): void {
		$user = self::factory()->user->create_and_get( array( 'user_login' => 'plain' . wp_rand( 1000, 9999 ) ) );
		$this->assertSame( $user->ID, \Jetonomy\profile_user( $user->user_login )->ID, 'a pre-2.0.2 login link still resolves' );

		global $wpdb;
		$email = 'probe' . wp_rand( 1000, 9999 ) . '@example.test';
		$id    = self::factory()->user->create( array( 'user_login' => $email ) );
		$wpdb->update( $wpdb->users, array( 'user_nicename' => 'someone-else' ), array( 'ID' => $id ) );
		clean_user_cache( $id );

		$this->assertNull( \Jetonomy\profile_user( rawurlencode( $email ) ) );
		$this->assertNull( \Jetonomy\profile_user( $email ) );
	}

	public function test_leaderboard_and_blocked_list_and_message_link_carry_the_handle_not_the_login(): void {
		global $wpdb;
		$user = $this->email_member();
		UserProfile::find_or_create( $user->ID );
		$wpdb->update( $wpdb->prefix . 'jt_user_profiles', array( 'reputation' => 99 ), array( 'user_id' => $user->ID ) );
		\Jetonomy\Cache::flush();

		wp_set_current_user( 0 );
		$res  = rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1/leaderboards' ) );
		$json = (string) wp_json_encode( $res->get_data() );
		$this->assertStringContainsString( $user->user_nicename, $json );
		$this->assertStringNotContainsString( $user->user_login, $json );

		$viewer = self::factory()->user->create();
		\Jetonomy\Models\BlockedUser::block( $viewer, $user->ID );
		wp_set_current_user( $viewer );
		$res = rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1/users/me/blocks' ) );
		$this->assertStringNotContainsString( $user->user_login, (string) wp_json_encode( $res->get_data() ) );

		add_filter( 'jetonomy_template_map', static fn( $m ) => $m + array( 'messages' => 'x' ) );
		$this->assertStringNotContainsString( rawurlencode( $user->user_login ), \Jetonomy\member_message_url( $user ) );
	}

	public function test_space_members_shortcode_hides_hidden_and_private_rosters_from_outsiders(): void {
		list( $hidden_id, $hidden ) = $this->space( 'hidden' );
		list( $private_id, $priv )  = $this->space( 'private' );
		list( , $public )           = $this->space( 'public' );
		$member                     = self::factory()->user->create( array( 'display_name' => 'Zed Roster' ) );
		foreach ( array( $hidden_id, $private_id ) as $sid ) {
			SpaceMember::add( $sid, $member, 'member' );
		}
		\Jetonomy\Cache::flush();

		wp_set_current_user( 0 );
		$this->assertStringNotContainsString( 'Zed Roster', do_shortcode( "[jetonomy_space_members space_id=\"{$hidden}\"]" ) );
		$this->assertStringNotContainsString( 'Zed Roster', do_shortcode( "[jetonomy_space_members space_id=\"{$priv}\"]" ) );
		$this->assertStringNotContainsString( 'jt-shortcode-members', do_shortcode( "[jetonomy_space_members space_id=\"{$hidden}\"]" ) );
		$this->assertStringNotContainsString( $hidden, do_shortcode( "[jetonomy_recent_posts space_id=\"{$hidden}\"]" ) . do_shortcode( '[jetonomy_spaces]' ) );

		wp_set_current_user( $member );
		$this->assertStringContainsString( 'Zed Roster', do_shortcode( "[jetonomy_space_members space_id=\"{$hidden}\"]" ), 'a member still sees their own roster' );
		$this->assertStringNotContainsString( 'no space matching', do_shortcode( "[jetonomy_space_members space_id=\"{$public}\"]" ) );
	}
}
