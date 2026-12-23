<?php
/**
 * get-settings and update-settings go through the settings screen's own door
 * (Settings::read / Settings::write): old and new values, dry_run stores
 * nothing, a refused value changes nothing, a masked secret keeps the real one.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;

class SettingsAbilitiesTest extends WP_UnitTestCase {

	private function ability( string $name ): \WP_Ability {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability;
	}

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			'jetonomy_settings',
			array(
				'terms_url'          => 'https://example.com/terms',
				'captcha_secret_key' => 'real-secret-123',
			)
		);
	}

	public function test_update_answers_old_and_new_and_saves(): void {
		$result = $this->ability( 'jetonomy/update-settings' )->execute( array( 'settings' => array( 'terms_url' => 'https://example.com/rules' ) ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'https://example.com/terms', $result['previous']['terms_url'] );
		$this->assertSame( 'https://example.com/rules', $result['settings']['terms_url'] );
		$this->assertFalse( $result['dry_run'] );
		$this->assertSame( 'https://example.com/rules', get_option( 'jetonomy_settings' )['terms_url'] );
		$this->assertSame( 'https://example.com/rules', $this->ability( 'jetonomy/get-settings' )->execute( array( 'keys' => array( 'terms_url' ) ) )['settings']['terms_url'] );
	}

	public function test_dry_run_stores_nothing(): void {
		$before = get_option( 'jetonomy_settings' );
		$result = $this->ability( 'jetonomy/update-settings' )->execute(
			array(
				'settings' => array( 'terms_url' => 'https://example.com/rules' ),
				'dry_run'  => true,
			)
		);
		$this->assertSame( 'https://example.com/rules', $result['settings']['terms_url'] );
		$this->assertTrue( $result['dry_run'] );
		$this->assertSame( $before, get_option( 'jetonomy_settings' ) );
	}

	public function test_wrong_values_change_nothing(): void {
		$before = get_option( 'jetonomy_settings' );
		$update = $this->ability( 'jetonomy/update-settings' );
		$this->assertWPError( $update->execute( array( 'settings' => array( 'not_a_setting' => 1 ) ) ) );
		$this->assertWPError( $update->execute( array( 'settings' => array( 'default_space_type' => 'not-a-type' ) ) ) );
		$this->assertWPError( $update->execute( array( 'settings' => array() ) ) );

		$refused = $update->execute( array( 'settings' => array( 'terms_url' => 'javascript:alert(1)' ) ) );
		$this->assertNotEmpty( is_wp_error( $refused ) ? array( 1 ) : $refused['notices'], 'the sanitizer says it refused the address' );
		$this->assertSame( $before, get_option( 'jetonomy_settings' ) );
	}

	public function test_secret_reads_masked_and_masked_send_keeps_it(): void {
		$read = $this->ability( 'jetonomy/get-settings' )->execute( array( 'keys' => array( 'captcha_secret_key' ) ) );
		$this->assertSame( '********', $read['settings']['captcha_secret_key'] );

		$this->ability( 'jetonomy/update-settings' )->execute(
			array(
				'settings' => array(
					'captcha_secret_key' => '********',
					'terms_url'          => 'https://example.com/rules',
				),
			)
		);
		$this->assertSame( 'real-secret-123', get_option( 'jetonomy_settings' )['captcha_secret_key'] );
	}

	public function test_dry_run_of_a_new_base_slug_touches_no_other_option(): void {
		$flush = 'jetonomy_permalinks_flushed_' . JETONOMY_VERSION;
		update_option( $flush, '1' );
		delete_option( 'jetonomy_old_base_slug' );
		$update = $this->ability( 'jetonomy/update-settings' );

		$update->execute(
			array(
				'settings' => array( 'base_slug' => 'talk' ),
				'dry_run'  => true,
			)
		);
		$this->assertSame( '1', get_option( $flush ), 'dry run keeps the flush key' );
		$this->assertFalse( get_option( 'jetonomy_old_base_slug' ), 'dry run records no redirect' );

		$update->execute( array( 'settings' => array( 'base_slug' => 'talk' ) ) );
		$this->assertFalse( get_option( $flush ), 'a real save asks for a rewrite flush' );
		$this->assertNotEmpty( get_option( 'jetonomy_old_base_slug' ), 'a real save keeps the old links working' );
	}

	public function test_a_new_secret_or_outside_service_needs_confirm_and_the_dry_run_says_so(): void {
		$update = $this->ability( 'jetonomy/update-settings' );
		$change = array( 'captcha_secret_key' => 'new-secret-456' );

		$dry = $update->execute(
			array(
				'settings' => $change,
				'dry_run'  => true,
			)
		);
		$this->assertSame( array( 'captcha_secret_key' ), $dry['needs_confirm'] );

		$refused = $update->execute( array( 'settings' => $change ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'jetonomy_confirm_required', $refused->get_error_code() );
		$this->assertSame( 'real-secret-123', get_option( 'jetonomy_settings' )['captcha_secret_key'], 'nothing saved without confirm' );

		$update->execute(
			array(
				'settings' => $change,
				'confirm'  => true,
			)
		);
		$this->assertSame( 'new-secret-456', get_option( 'jetonomy_settings' )['captcha_secret_key'] );

		$this->assertWPError( $update->execute( array( 'settings' => array( 'erase_content_on_delete' => true ) ) ), 'deleting later needs confirm' );
		$this->assertWPError( $update->execute( array( 'settings' => array( 'activity_log_retention_days' => 1 ) ) ), 'a shorter activity log prunes older rows' );
		$this->assertSame( array(), $update->execute( array( 'settings' => array( 'terms_url' => 'https://example.com/rules' ) ) )['needs_confirm'], 'an ordinary change needs none' );
	}

	public function test_an_empty_secret_asked_for_by_name_is_removed(): void {
		$this->ability( 'jetonomy/update-settings' )->execute(
			array(
				'settings' => array( 'captcha_secret_key' => '' ),
				'confirm'  => true,
			)
		);
		$this->assertSame( '', (string) ( get_option( 'jetonomy_settings' )['captcha_secret_key'] ?? '' ) );
		$read = $this->ability( 'jetonomy/get-settings' )->execute( array( 'keys' => array( 'captcha_secret_key' ) ) );
		$this->assertSame( '', $read['settings']['captcha_secret_key'], 'reads as empty, not masked' );
	}
}
