<?php
/**
 * /app/config names the app the site expects (JET-PL-08), and a white-label build can rename it.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;

class AppExpectedAppTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( \Jetonomy_Pro::class ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not loaded.' );
		}
		do_action( 'rest_api_init' );
	}

	private function config(): array {
		return (array) rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1/app/config' ) )->get_data();
	}

	public function test_app_config_names_the_standalone_jetonomy_app(): void {
		$this->assertSame( 'jetonomy', $this->config()['expected_app'] ?? null );
	}

	public function test_a_white_label_build_overrides_the_expected_app(): void {
		$white_label = static fn() => 'acme-community';
		add_filter( 'jetonomy_pro_expected_app', $white_label );
		$config = $this->config();
		remove_filter( 'jetonomy_pro_expected_app', $white_label );
		$this->assertSame( 'acme-community', $config['expected_app'] ?? null );
	}
}
