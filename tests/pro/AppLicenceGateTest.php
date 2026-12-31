<?php
/**
 * The mobile app needs Jetonomy Pro with a valid licence.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;

/**
 * Owner, 2026-12-20: the app is on only while Pro is active and its licence is valid. Pro's features keep working
 * without a licence; the app is the separate layer. Every app-credential door reads \Jetonomy\app_enabled().
 *
 * Owner, 2026-12-30: a 'valid' record stays on for 7 days past its saved date while the store is asked again.
 */
class AppLicenceGateTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( \Jetonomy_Pro::class ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not loaded.' );
		}
		if ( defined( 'JETONOMY_PRO_LICENSE_BYPASS' ) && JETONOMY_PRO_LICENSE_BYPASS ) {
			$this->markTestSkipped( 'Licence bypass is on.' );
		}
	}

	public function tear_down(): void {
		delete_option( 'jetonomy-pro_license' );
		parent::tear_down();
	}

	private function licence( string $state, string $expires ): void {
		update_option( 'jetonomy-pro_license', (object) array( 'license' => $state, 'expires' => $expires ) );
	}

	private function config_says(): bool {
		$data = rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1/app/config' ) )->get_data();
		return true === ( $data['app_enabled'] ?? null );
	}

	public function test_no_licence_keeps_the_app_off(): void {
		$this->assertFalse( \Jetonomy\app_enabled() );
		$this->assertFalse( $this->config_says() );
	}

	public function test_a_licence_past_the_grace_days_turns_the_app_off(): void {
		$this->licence( 'valid', gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) );
		$this->assertFalse( \Jetonomy\app_enabled() );
		$this->assertFalse( $this->config_says() );
	}

	public function test_a_valid_licence_turns_the_app_on(): void {
		$this->licence( 'valid', gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ) );
		$this->assertTrue( \Jetonomy\app_enabled() );
		$this->assertTrue( $this->config_says() );

		$this->licence( 'valid', 'lifetime' );
		$this->assertTrue( \Jetonomy\app_enabled() );
	}

	public function test_without_a_licence_the_sign_in_door_issues_no_app_password(): void {
		$pass = wp_generate_password( 20 );
		$id   = self::factory()->user->create( array( 'user_pass' => $pass ) );
		$req  = new \WP_REST_Request( 'POST', '/jetonomy/v1/auth/login' );
		$req->set_body_params(
			array(
				'user_login'         => get_userdata( $id )->user_login,
				'user_password'      => $pass,
				'issue_app_password' => true,
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'jetonomy_app_disabled', $res->get_data()['code'] ?? '' );
		$this->assertSame( array(), \WP_Application_Passwords::get_user_application_passwords( $id ) );
	}

	public function test_the_licence_holders_name_and_email_are_never_stored(): void {
		update_option( 'jetonomy-pro_license_key', 'test-key' );
		$store = static fn() => array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => '{"success":true,"license":"valid","expires":"lifetime","customer_name":"Ann","customer_email":"ann@example.org"}',
		);
		add_filter( 'pre_http_request', $store );
		\Jetonomy_Pro\License\License::revalidate();
		remove_filter( 'pre_http_request', $store );
		delete_option( 'jetonomy-pro_license_key' );

		$saved = (array) get_option( 'jetonomy-pro_license' );
		$this->assertSame( 'valid', $saved['license'] );
		$this->assertArrayNotHasKey( 'customer_name', $saved );
		$this->assertArrayNotHasKey( 'customer_email', $saved );
	}

	public function test_the_owner_is_told_the_app_stops_without_a_licence(): void {
		$this->licence( 'expired', gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ) );
		$this->assertStringContainsString( 'mobile app needs a valid license', \Jetonomy_Pro\License\License::features_line() );
	}
}
