<?php
/**
 * Admin-screen jobs as abilities: bulk changes count first and need confirm, email templates keep what the
 * owner typed, and get-settings explains one section.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Tag;
use Jetonomy\Settings;
use WP_UnitTestCase;

class JobAbilitiesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not loaded.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function run_ability( string $name, array $input = array() ) {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	public function test_a_bulk_delete_counts_first_and_needs_confirm_to_change_anything(): void {
		$ids = array(
			Tag::find_or_create( 'Seed swaps' ),
			Tag::find_or_create( 'Cold frames' ),
			999999, // Missing: never counted.
		);

		$this->assertSame(
			array(
				'changed' => 2,
				'dry_run' => true,
			),
			$this->run_ability( 'jetonomy/bulk-delete-tags', array( 'ids' => $ids, 'dry_run' => true ) )
		);

		$refused = $this->run_ability( 'jetonomy/bulk-delete-tags', array( 'ids' => $ids ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'jetonomy_confirm_required', $refused->get_error_code() );
		$this->assertSame( 2, $refused->get_error_data()['would_change'] );
		$this->assertNotNull( Tag::find( $ids[0] ), 'Nothing deleted without confirm.' );

		$done = $this->run_ability( 'jetonomy/bulk-delete-tags', array( 'ids' => $ids, 'confirm' => true ) );
		$this->assertSame( 2, $done['changed'] );
		$this->assertNull( Tag::find( $ids[0] ) );
	}

	public function test_an_email_template_edit_keeps_the_field_left_out_and_reset_answers_what_it_removed(): void {
		$this->run_ability(
			'jetonomy/update-email-template',
			array(
				'type'    => 'mention',
				'subject' => 'You were mentioned on {site} <script>x</script>',
			)
		);
		$edit = $this->run_ability(
			'jetonomy/update-email-template',
			array(
				'type' => 'mention',
				'body' => '<p>Someone needs you.</p><script>alert(1)</script>',
			)
		);
		$this->assertSame( 'You were mentioned on {site}', $edit['previous']['subject'] );
		$this->assertSame( 'You were mentioned on {site}', $edit['item']['subject'], 'The subject left out stays.' );
		// Older WordPress versions keep the script's text and drops only its tags.
		$this->assertStringStartsWith( '<p>Someone needs you.</p>', $edit['item']['body'], 'The screen\'s HTML rules apply.' );
		$this->assertStringNotContainsStringIgnoringCase( '<script', $edit['item']['body'] );

		$this->assertWPError( $this->run_ability( 'jetonomy/reset-email-template', array( 'type' => 'mention' ) ) );
		$reset = $this->run_ability( 'jetonomy/reset-email-template', array( 'type' => 'mention', 'confirm' => true ) );
		$this->assertSame( 'You were mentioned on {site}', $reset['previous']['subject'] );
		$this->assertArrayNotHasKey( 'mention', (array) get_option( 'jetonomy_email_templates', array() ) );
	}

	public function test_changing_only_the_subject_leaves_the_body_on_the_shipped_default(): void {
		$this->run_ability( 'jetonomy/update-email-template', array( 'type' => 'badge_earned', 'subject' => 'A new badge on {site}' ) );

		$stored = (array) get_option( 'jetonomy_email_templates', array() );
		$this->assertSame( '', $stored['badge_earned']['body'], 'The default body is not copied into the owner\'s text.' );

		$shown = $this->run_ability( 'jetonomy/get-email-template', array( 'type' => 'badge_earned' ) );
		$this->assertSame( 'A new badge on {site}', $shown['subject'] );
		$this->assertSame( $shown['default']['body'], $shown['body'], 'A blank stored body reads as the default it sends.' );
		$this->assertNotSame( '', $shown['body'] );
	}

	public function test_get_settings_explains_one_section_and_every_setting_has_a_label(): void {
		$this->assertSame( array(), array_values( array_diff( array_keys( Settings::schema() ), array_keys( \Jetonomy\Abilities::setting_labels() ) ) ) );

		$plain = $this->run_ability( 'jetonomy/get-settings' );
		$this->assertArrayNotHasKey( 'details', $plain, 'Short by default.' );

		$email = $this->run_ability( 'jetonomy/get-settings', array( 'section' => 'general' ) );
		$this->assertSame( array_keys( $email['settings'] ), array_keys( $email['details'] ) );
		$this->assertSame( 'Default space type', $email['details']['default_space_type']['label'] );
		$this->assertContains( 'forum', $email['details']['default_space_type']['choices'] );
		$this->assertTrue( $email['details']['remove_data_on_uninstall']['confirm'] );
	}
}
