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
		$this->assertWPError( $refused, 'the sanitizer refused the address' );
		$this->assertSame( $before, get_option( 'jetonomy_settings' ) );
	}

	/** QA's calls: each answers 400 and saves nothing, a good value sent beside a bad one included. */
	public function test_one_wrong_value_refuses_the_whole_change(): void {
		$update = $this->ability( 'jetonomy/update-settings' );
		$this->assertIsArray( $update->execute( array( 'settings' => array( 'frontend_space_creation_roles' => array( 'administrator', 'editor' ), 'posts_per_page' => 20, 'email_from_name' => 'Community', 'email_from_email' => 'team@example.com', 'custom_css' => '.a{}' ) ) ) );
		$before = get_option( 'jetonomy_settings' );
		$calls  = array(
			array( 'frontend_space_creation_roles' => array( 'autor' ) ),
			array( 'layout_density' => 'zz' ),
			array( 'terms_url' => 'zz', 'posts_per_page' => 25 ),
			array( 'email_from_name' => 'Community', 'email_from_email' => 'zz', 'posts_per_page' => 25 ),
			array( 'email_from_name' => 'Community', 'email_logo_url' => 'zz', 'posts_per_page' => 25 ),
			array( 'seo_default_og_image' => 'zz', 'posts_per_page' => 25 ),
			array( 'custom_css' => '</style><script>x</script>', 'posts_per_page' => 25 ),
			array( 'rate_limits' => array( 'posts' => 3, 'nonsense' => 1 ), 'posts_per_page' => 25 ),
		);
		foreach ( $calls as $settings ) {
			foreach ( array( false, true ) as $dry ) {
				$result = $update->execute( array( 'settings' => $settings, 'dry_run' => $dry, 'confirm' => true ) );
				$label  = wp_json_encode( $settings ) . ( $dry ? ' (dry run)' : '' );
				$this->assertWPError( $result, $label );
				// Core's own input check answers ability_invalid_input, which its REST run route sends as 400.
				$this->assertSame( 400, 'ability_invalid_input' === $result->get_error_code() ? 400 : ( $result->get_error_data()['status'] ?? 0 ), $label );
			}
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'jetonomy_settings', 'options' );
			$this->assertSame( $before, get_option( 'jetonomy_settings' ), wp_json_encode( $settings ) . ' saved something' );
		}
		$this->assertSame( array( 'administrator', 'editor' ), $before['frontend_space_creation_roles'] );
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

	/** Valid CSS is saved as typed (trimmed); only a real tag refuses it. */
	public function test_custom_css_refuses_only_tags(): void {
		$update = $this->ability( 'jetonomy/update-settings' );
		foreach ( array( "a{color:red}\n", ' a{color:red}', '@media (width <= 600px){a{color:red}}', 'ul > li{margin:0}' ) as $css ) {
			$r = $update->execute( array( 'settings' => array( 'custom_css' => $css ) ) );
			$this->assertIsArray( $r, $css );
			$this->assertSame( trim( $css ), get_option( 'jetonomy_settings' )['custom_css'] );
		}
		foreach ( array( '<b>x</b>', '</style><script>x</script>' ) as $css ) {
			$this->assertWPError( $update->execute( array( 'settings' => array( 'custom_css' => $css ) ) ), $css );
			$this->assertSame( 'ul > li{margin:0}', get_option( 'jetonomy_settings' )['custom_css'] );
		}
	}

	/** The mailbox password: masked on read, confirm to change, empty keeps it, and the server moves only with it. */
	public function test_mailbox_password_follows_the_key_rules(): void {
		if ( ! class_exists( '\\Jetonomy_Pro\\Ability_Settings' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro not loaded.' );
		}
		update_option( 'jetonomy_pro_extensions', array( 'reply-by-email' ) );
		if ( ! isset( \Jetonomy_Pro::instance()->get_extensions()['reply-by-email'] ) ) {
			$this->markTestSkipped( 'The reply-by-email extension is not loaded.' );
		}
		self::register_again(); // The input schema is built at registration: register again with the extension on.
		update_option( 'jetonomy_pro_reply_by_email', array( 'method' => 'imap', 'imap_host' => 'mail.example.com', 'imap_user' => 'inbox', 'imap_pass' => 'old-pass' ) );
		$key    = 'reply_by_email' . \Jetonomy\Settings_Groups::SEP . 'imap_pass';
		$host   = 'reply_by_email' . \Jetonomy\Settings_Groups::SEP . 'imap_host';
		$read   = $this->ability( 'jetonomy/get-settings' )->execute( array() );
		$this->assertStringNotContainsString( 'old-pass', wp_json_encode( $read ) );
		$update = $this->ability( 'jetonomy/update-settings' );

		$this->assertWPError( $update->execute( array( 'settings' => array( $key => 'new-pass' ) ) ), 'needs confirm' );
		$this->assertWPError( $update->execute( array( 'settings' => array( $host => 'evil.example.com' ), 'confirm' => true ) ), 'server moves only with a new password' );
		$this->assertIsArray( $update->execute( array( 'settings' => array( $key => \Jetonomy\Settings::MASK ), 'confirm' => true ) ) );
		$this->assertSame( 'old-pass', get_option( 'jetonomy_pro_reply_by_email' )['imap_pass'], 'the mask keeps it' );
		$this->assertIsArray( $update->execute( array( 'settings' => array( $key => '' ), 'confirm' => true ) ) );
		$this->assertSame( 'old-pass', get_option( 'jetonomy_pro_reply_by_email' )['imap_pass'], 'empty keeps it, as the tab does' );
		$r = $update->execute( array( 'settings' => array( $key => 'new-pass', $host => 'mail2.example.com' ), 'confirm' => true ) );
		$this->assertIsArray( $r, wp_json_encode( $r ) );
		$this->assertSame( 'new-pass', get_option( 'jetonomy_pro_reply_by_email' )['imap_pass'] );
		$this->assertStringNotContainsString( 'new-pass', wp_json_encode( $r ) );
		delete_option( 'jetonomy_pro_extensions' );
		self::register_again();
	}

	/** Register Jetonomy's abilities again, so their schemas follow the extensions on now. */
	private static function register_again(): void {
		foreach ( wp_get_abilities() as $ability ) {
			if ( 0 === strpos( $ability->get_name(), 'jetonomy/' ) ) {
				wp_unregister_ability( $ability->get_name() );
			}
		}
		$GLOBALS['wp_current_filter'][] = 'wp_abilities_api_init';
		( new \Jetonomy\Abilities() )->register_abilities();
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}
