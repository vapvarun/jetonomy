<?php
/**
 * Integration test: GET /jetonomy/v1/app/config (1.6.0 mobile API).
 *
 * The mobile app reads this BEFORE login to theme its splash / sign-in
 * screens and to hide UI for extensions the site hasn't enabled. It must be
 * publicly readable, always expose the documented keys, and honour the
 * jetonomy_app_config override filter.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;

class AppConfigTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private string $route = '/jetonomy/v1/app/config';

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_filters( 'jetonomy_app_config' );
		parent::tear_down();
	}

	public function test_serves_app_config_publicly_with_a_features_block(): void {
		wp_set_current_user( 0 );

		$res  = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) );
		$data = $res->get_data();

		$this->assertSame( 200, $res->get_status() );
		foreach ( array( 'accent_color', 'logo_url', 'login_bg_url', 'terms_url', 'privacy_url', 'pro_active', 'features', 'attachments' ) as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		foreach ( array( 'messaging', 'reactions', 'polls', 'badges', 'custom_fields', 'web_push', 'native_push', 'anonymous', 'attachments', 'blocking' ) as $flag ) {
			$this->assertArrayHasKey( $flag, $data['features'] );
		}
		// blocking is a FREE capability with no admin toggle — always true.
		$this->assertTrue( $data['features']['blocking'] );
	}

	/**
	 * With no Jetonomy logo the app shows the WordPress Site Icon (Customizer >
	 * Site Identity); a logo set in Jetonomy still wins.
	 */
	public function test_logo_falls_back_to_the_site_icon(): void {
		add_filter( 'get_site_icon_url', static fn() => 'https://example.test/icon-192.png' );

		$data = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data();
		$this->assertSame( 'https://example.test/icon-192.png', $data['logo_url'] );

		update_option( 'jetonomy_settings', array( 'logo_url' => 'https://example.test/logo.png' ) );
		$data = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data();
		delete_option( 'jetonomy_settings' );
		remove_all_filters( 'get_site_icon_url' );
		$this->assertSame( 'https://example.test/logo.png', $data['logo_url'] );
	}

	/**
	 * The branding block carries the site icon, the light logo (core Custom Logo) and the
	 * theme's dark logo: Reign's setting, then the filter for any other theme.
	 */
	public function test_branding_sends_site_icon_and_light_and_dark_logos(): void {
		$logo_id = self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$dark_id = self::factory()->attachment->create_object( 'logo-dark.png', 0, array( 'post_mime_type' => 'image/png' ) );
		add_filter( 'get_site_icon_url', static fn() => 'https://example.test/icon-512.png' );
		set_theme_mod( 'custom_logo', $logo_id );

		$branding = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data()['branding'];
		$this->assertSame( 'https://example.test/icon-512.png', $branding['site_icon_url'] );
		$this->assertSame( wp_get_attachment_url( $logo_id ), $branding['logo_light_url'] );
		$this->assertSame( '', $branding['logo_dark_url'] );

		set_theme_mod( 'reign_dark_mode_logo', $dark_id );
		$branding = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data()['branding'];
		$this->assertSame( wp_get_attachment_url( $dark_id ), $branding['logo_dark_url'] );

		add_filter( 'jetonomy_app_dark_logo_url', static fn() => 'https://example.test/other-theme-dark.png' );
		$branding = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data()['branding'];
		remove_all_filters( 'jetonomy_app_dark_logo_url' );
		remove_all_filters( 'get_site_icon_url' );
		remove_theme_mods();
		$this->assertSame( 'https://example.test/other-theme-dark.png', $branding['logo_dark_url'] );
	}

	/**
	 * The owner's own Jetonomy logo is the app's light logo, and no dark logo is sent, so dark mode shows
	 * the same tile instead of the theme's logos.
	 */
	public function test_owners_own_logo_is_the_light_logo_with_no_dark_logo(): void {
		set_theme_mod( 'custom_logo', self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) ) );
		set_theme_mod( 'reign_dark_mode_logo', 'https://example.test/reign-dark.png' );
		update_option( 'jetonomy_settings', array( 'logo_url' => 'https://example.test/own-logo.png' ) );

		$branding = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data()['branding'];
		delete_option( 'jetonomy_settings' );
		remove_theme_mods();
		$this->assertSame( 'https://example.test/own-logo.png', $branding['logo_url'] );
		$this->assertSame( 'https://example.test/own-logo.png', $branding['logo_light_url'] );
		$this->assertSame( '', $branding['logo_dark_url'] );
	}

	/**
	 * 1.7.1: terms_url/privacy_url always come back as strings ('' when
	 * unconfigured) so the app's EULA screen can do a simple truthiness
	 * check without null-guarding.
	 */
	/**
	 * app_name is the name the owner set, '' when none: the untouched "Community" that the settings page used to
	 * pre-fill counts as none. The Site Title travels as branding.site_name; a General save without a title stores ''.
	 */
	public function test_app_name_is_empty_until_the_owner_names_the_community(): void {
		update_option( 'blogname', 'Harbour Site' );
		$name = function (): array {
			$data = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data();
			return array( $data['app_name'], $data['branding']['app_name'], $data['branding']['site_name'] ?? null );
		};

		delete_option( 'jetonomy_settings' );
		$this->assertSame( array( '', '', 'Harbour Site' ), $name(), 'Nothing saved: no app name.' );

		update_option( 'jetonomy_settings', array( 'community_title' => 'Community' ) );
		$this->assertSame( array( '', '', 'Harbour Site' ), $name(), 'The old pre-filled default is not a name.' );
		$this->assertSame( 'Community', \Jetonomy\community_title(), 'The website still shows Community.' );

		update_option( 'jetonomy_settings', array( 'community_title' => 'Harbour Club' ) );
		$this->assertSame( array( 'Harbour Club', 'Harbour Club', 'Harbour Site' ), $name() );

		$this->assertSame( '', \Jetonomy\Settings::sanitize( array( 'base_slug' => 'community' ) )['community_title'], 'A save without the field stores no word.' );
		delete_option( 'jetonomy_settings' );
	}

	public function test_terms_and_privacy_url_default_to_empty_string(): void {
		update_option( 'jetonomy_settings', array() );

		$res  = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) );
		$data = $res->get_data();

		$this->assertSame( '', $data['terms_url'] );
		$this->assertSame( '', $data['privacy_url'] );
	}

	/**
	 * terms_url has no core fallback; privacy_url falls back to WordPress'
	 * own Privacy Policy page when the admin hasn't set one explicitly.
	 */
	public function test_terms_url_configured_and_privacy_url_falls_back_to_core(): void {
		update_option( 'jetonomy_settings', array( 'terms_url' => 'https://example.com/terms/' ) );

		$privacy_page_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		update_option( 'wp_page_for_privacy_policy', $privacy_page_id );

		$res  = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) );
		$data = $res->get_data();

		$this->assertSame( 'https://example.com/terms/', $data['terms_url'] );
		$this->assertSame( get_privacy_policy_url(), $data['privacy_url'] );
		$this->assertNotSame( '', $data['privacy_url'] );
	}

	/**
	 * The abuse contact is the owner's own setting, written through the settings door: empty by
	 * default (the app hides "Report abuse"), never the admin's address, and a typo keeps the stored one.
	 */
	public function test_abuse_contact_is_the_owners_setting_and_never_the_admin_email(): void {
		update_option( 'admin_email', 'owner@example.com' );
		update_option( 'jetonomy_settings', array() );
		$this->assertSame( '', $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data()['legal']['abuse_contact'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		\Jetonomy\Settings::write( array( 'abuse_contact_email' => ' abuse@example.com ' ), 'rest' );
		\Jetonomy\Settings::write( array( 'abuse_contact_email' => 'not an address' ), 'rest' );
		$this->assertSame( 'abuse@example.com', get_option( 'jetonomy_settings' )['abuse_contact_email'], 'A typo keeps the stored address.' );
		$this->assertSame( 'abuse@example.com', $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) )->get_data()['legal']['abuse_contact'] );
	}

	/**
	 * An explicit privacy_url setting always wins over the core fallback.
	 */
	public function test_privacy_url_setting_overrides_core_fallback(): void {
		update_option( 'jetonomy_settings', array( 'privacy_url' => 'https://example.com/privacy/' ) );

		$privacy_page_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		update_option( 'wp_page_for_privacy_policy', $privacy_page_id );

		$res  = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) );
		$data = $res->get_data();

		$this->assertSame( 'https://example.com/privacy/', $data['privacy_url'] );
	}

	/**
	 * attachments/anonymous are ordinary extension IDs; absent from the
	 * enabled-extensions option, so both default to false in free/no-Pro.
	 * The attachments{} object is ALWAYS one consistent shape.
	 */
	public function test_attachments_object_present_and_disabled_by_default(): void {
		$res  = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) );
		$data = $res->get_data();

		$this->assertFalse( $data['features']['attachments'] );
		$this->assertFalse( $data['features']['anonymous'] );
		$this->assertArrayHasKey( 'attachments', $data );
	}

	public function test_filter_can_override_accent_color(): void {
		add_filter(
			'jetonomy_app_config',
			static function ( $d ) {
				$d['accent_color'] = '#000000';
				return $d;
			}
		);

		$res = $this->server->dispatch( new WP_REST_Request( 'GET', $this->route ) );
		$this->assertSame( '#000000', $res->get_data()['accent_color'] );
	}
}
