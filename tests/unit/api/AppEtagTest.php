<?php
/**
 * ETag + 304 on the routes the app re-reads on focus (JET-PL-05): /app/config, /spaces, /categories, /users/me.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Unit\API;

use WP_UnitTestCase;
use WP_REST_Request;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;

defined( 'ABSPATH' ) || exit;

class AppEtagTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$cat = Category::create( array( 'name' => 'ET', 'slug' => 'et-' . uniqid() ) );
		Space::create(
			array(
				'title'       => 'ET Space',
				'slug'        => 'et-space-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
			)
		);
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function get( string $route, string $if_none_match = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1' . $route );
		if ( '' !== $if_none_match ) {
			$request->set_header( 'If-None-Match', $if_none_match );
		}
		return rest_do_request( $request );
	}

	public function test_app_config_etag_is_the_config_version_and_a_replay_is_an_empty_304(): void {
		$first = $this->get( '/app/config' );
		$etag  = $first->get_headers()['ETag'] ?? '';
		$this->assertSame( '"' . $first->get_data()['config_version'] . '"', $etag );

		$replay = $this->get( '/app/config', $etag );
		$this->assertSame( 304, $replay->get_status() );
		$this->assertNull( $replay->get_data() );
		$this->assertSame( $etag, $replay->get_headers()['ETag'] );
		$this->assertSame( 304, $this->get( '/app/config', 'W/' . $etag )->get_status(), 'A weak validator matches.' );
		$this->assertSame( 200, $this->get( '/app/config', '"stale"' )->get_status() );
	}

	/**
	 * @dataProvider list_routes
	 *
	 * @param string $route List route.
	 */
	public function test_list_routes_answer_304_on_a_matching_etag_and_200_once_the_data_changes( string $route ): void {
		$etag = $this->get( $route )->get_headers()['ETag'] ?? '';
		$this->assertMatchesRegularExpression( '/^"[0-9a-f]{32}"$/', $etag );
		$this->assertSame( 304, $this->get( $route, $etag )->get_status() );

		Space::create(
			array(
				'title'       => 'ET Space 2',
				'slug'        => 'et-space2-' . uniqid(),
				'category_id' => Category::create( array( 'name' => 'ET2', 'slug' => 'et2-' . uniqid() ) ),
				'visibility'  => 'public',
			)
		);
		\Jetonomy\Cache::flush();
		$changed = $this->get( $route, $etag );
		$this->assertSame( 200, $changed->get_status(), 'New data, new tag: never a stale 304.' );
		$this->assertNotSame( $etag, $changed->get_headers()['ETag'] ?? '' );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function list_routes(): array {
		return array(
			'spaces'     => array( '/spaces' ),
			'categories' => array( '/categories' ),
		);
	}

	public function test_users_me_etag_is_per_member_and_private(): void {
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();

		wp_set_current_user( $alice );
		$mine = $this->get( '/users/me' );
		$etag = $mine->get_headers()['ETag'] ?? '';
		$this->assertNotSame( '', $etag );
		$replay = $this->get( '/users/me', $etag );
		$this->assertSame( 304, $replay->get_status() );
		$this->assertStringContainsString( 'private', $replay->get_headers()['Cache-Control'] ?? '' );

		wp_set_current_user( $bob );
		$theirs = $this->get( '/users/me', $etag );
		$this->assertSame( 200, $theirs->get_status(), "Another member never gets a 304 on alice's tag." );
		$this->assertSame( $bob, (int) $theirs->get_data()['user_id'] );
	}
}
