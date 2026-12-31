<?php
/**
 * GET /auth/nonce answers our own pages and refuses other origins.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration\API;

use WP_REST_Request;
use WP_UnitTestCase;

class AuthNonceOriginTest extends WP_UnitTestCase {

	public function tear_down(): void {
		unset( $_SERVER['HTTP_ORIGIN'], $_GET['_jsonp'] );
		parent::tear_down();
	}

	private function status(): int {
		return rest_do_request( new WP_REST_Request( 'GET', '/jetonomy/v1/auth/nonce' ) )->get_status();
	}

	public function test_only_allowed_origins_get_a_nonce(): void {
		do_action( 'rest_api_init' );
		$this->assertSame( 200, $this->status(), 'no Origin: our own page' );
		$_SERVER['HTTP_ORIGIN'] = 'http://' . wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertSame( 200, $this->status(), 'own origin' );
		$_SERVER['HTTP_ORIGIN'] = 'https://shop.' . wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertSame( 403, $this->status(), 'sister subdomain' );
		unset( $_SERVER['HTTP_ORIGIN'] );
		$_GET['_jsonp'] = 'cb';
		$this->assertSame( 403, $this->status(), 'JSONP' );
	}
}
