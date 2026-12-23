<?php
/**
 * The Reply by Email mailbox password through get-settings and update-settings.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;

class MailboxPasswordAbilityTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** The mailbox password: masked on read, confirm to change, empty keeps it, and the server moves only with it. */
	public function test_mailbox_password_follows_the_key_rules(): void {
		if ( ! function_exists( 'wp_get_ability' ) || ! class_exists( '\\Jetonomy_Pro\\Ability_Settings' ) ) {
			$this->markTestSkipped( 'Needs Jetonomy Pro and the Abilities API (WordPress 6.9).' );
		}
		update_option( 'jetonomy_pro_extensions', array( 'reply-by-email' ) );
		if ( ! isset( \Jetonomy_Pro::instance()->get_extensions()['reply-by-email'] ) ) {
			$this->markTestSkipped( 'The reply-by-email extension is not loaded.' );
		}
		self::register_again(); // The input schema is built at registration: register again with the extension on.
		update_option( 'jetonomy_pro_reply_by_email', array( 'method' => 'imap', 'imap_host' => 'mail.example.com', 'imap_user' => 'inbox', 'imap_pass' => 'old-pass' ) );
		$key    = 'reply_by_email' . \Jetonomy\Settings_Groups::SEP . 'imap_pass';
		$host   = 'reply_by_email' . \Jetonomy\Settings_Groups::SEP . 'imap_host';
		$read   = wp_get_ability( 'jetonomy/get-settings' )->execute( array() );
		$this->assertStringNotContainsString( 'old-pass', wp_json_encode( $read ) );
		$update = wp_get_ability( 'jetonomy/update-settings' );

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
