<?php
/**
 * Messages never offers a button that only refuses, and says what a new member still has to do.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use Jetonomy\DB\Schema;
use Jetonomy\Models\UserProfile;
use Jetonomy_Pro\Extensions\Private_Messaging\Admin_Page;
use Jetonomy_Pro\Extensions\Private_Messaging\Extension;
use WP_UnitTestCase;

class MessagingNoDeadButtonsTest extends WP_UnitTestCase {

	private int $member;
	private \WP_User $other;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		$ext = new Extension();
		$ext->activate();
		$ext->boot();
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other  = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		UserProfile::find_or_create( $this->member );
		wp_set_current_user( $this->member );
	}

	private function url(): string {
		return (string) apply_filters( 'jetonomy_member_message_url', 'https://example.test/messages/?to=x', $this->other );
	}

	public function test_new_member_gets_no_message_button_until_level_one(): void {
		$this->assertSame( '', $this->url() );
		UserProfile::update_profile( $this->member, array( 'trust_level' => 1 ) );
		$this->assertNotSame( '', $this->url() );
	}

	public function test_new_member_keeps_the_button_for_a_thread_they_already_have(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'jt_pro_conversations', array( 'type' => 'direct' ) );
		$id = (int) $wpdb->insert_id;
		foreach ( array( $this->member, $this->other->ID ) as $uid ) {
			$wpdb->insert( $wpdb->prefix . 'jt_pro_conversation_participants', array( 'conversation_id' => $id, 'user_id' => $uid ) );
		}
		$this->assertNotSame( '', $this->url() );
	}

	public function test_refusal_names_the_sites_own_numbers(): void {
		$settings = (array) get_option( 'jetonomy_settings', array() );
		$settings['trust_thresholds'][1] = array( 'posts' => 7, 'days_active' => 1, 'reputation' => 0, 'replies_received' => 0 );
		update_option( 'jetonomy_settings', $settings );
		$this->assertSame( 'You can start conversations after 7 posts and 1 active day.', Extension::trust_required_error()->get_error_message() );
	}

	public function test_permissions_table_names_the_gate_on_level_one_only(): void {
		$this->assertContains( 'Start private conversations', apply_filters( 'jetonomy_trust_level_unlocks', array(), 1 ) );
		$this->assertSame( array(), apply_filters( 'jetonomy_trust_level_unlocks', array(), 2 ) );
	}

	public function test_owner_list_names_a_deleted_member_in_a_direct_conversation(): void {
		$names = new \ReflectionMethod( Admin_Page::class, 'participant_names' );
		$this->assertSame( array( 'Anna', 'Deleted account' ), $names->invoke( null, (object) array( 'type' => 'direct', 'participants' => 'Anna' ) ) );
		$this->assertSame( array( 'Anna', 'Ben' ), $names->invoke( null, (object) array( 'type' => 'direct', 'participants' => "Anna\nBen" ) ) );
		$this->assertSame( array( 'Anna' ), $names->invoke( null, (object) array( 'type' => 'group', 'participants' => 'Anna' ) ) );
	}

	public function test_ai_provider_panels_only_where_something_was_saved(): void {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			$this->markTestSkipped( 'WordPress has no AI Client here.' );
		}
		$shows = new \ReflectionMethod( \Jetonomy_Pro\Extensions\AI\Extension::class, 'shows_saved_providers' );
		$set   = static fn( array $p ) => update_option( 'jetonomy_pro_ai_settings', array( 'providers' => $p ) );
		delete_option( 'jetonomy_pro_ai_settings' );
		$this->assertFalse( $shows->invoke( null ) );
		$set( array( 'openai' => array( 'enabled' => false, 'api_key' => '' ), 'ollama' => array( 'enabled' => false, 'base_url' => 'http://localhost:11434' ) ) );
		$this->assertFalse( $shows->invoke( null ), 'The default Ollama address alone is not a choice.' );
		$set( array( 'openai' => array( 'enabled' => false, 'api_key' => 'stored' ) ) );
		$this->assertTrue( $shows->invoke( null ), 'A turned-off saved key still has its panel.' );
		$set( array( 'ollama' => array( 'enabled' => true, 'base_url' => 'http://localhost:11434' ) ) );
		$this->assertTrue( $shows->invoke( null ) );
	}
}
