<?php
/**
 * Verifies the "Community as Homepage" request handling is strictly additive:
 * `suppress_default_query()` leaves every ordinary request (posts, pages,
 * feeds, pagination, search) untouched, and only rewrites a request that
 * already carries a `jetonomy_route` — stripping the slug lookups WP_Query
 * would fail on and returning an empty result set for handle_request() to
 * render over. `is_mapped_front_page()` is gated purely on the setting.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use Jetonomy\Router;

defined( 'ABSPATH' ) || exit;

/**
 * @covers \Jetonomy\Router::suppress_default_query
 * @covers \Jetonomy\Router::is_mapped_front_page
 */
class RouterFrontPageTest extends WP_UnitTestCase {

	private Router $router;

	public function set_up(): void {
		parent::set_up();
		$this->router = new Router();
	}

	public function tear_down(): void {
		delete_option( 'jetonomy_settings' );
		parent::tear_down();
	}

	public function test_mapped_front_page_off_by_default(): void {
		$this->assertFalse( $this->router->is_mapped_front_page() );
	}

	public function test_mapped_front_page_disabled_explicitly(): void {
		update_option( 'jetonomy_settings', array( 'front_page' => false ) );
		$this->assertFalse( $this->router->is_mapped_front_page() );
	}

	/**
	 * A request that carries no jetonomy_route must pass through untouched —
	 * posts, pages, feeds, pagination and search are none of Jetonomy's business.
	 *
	 * @dataProvider non_community_requests
	 */
	public function test_non_community_requests_pass_through_untouched( array $vars ): void {
		$this->assertSame( $vars, $this->router->suppress_default_query( $vars ) );
	}

	public function non_community_requests(): array {
		return array(
			'blog pagination' => array( array( 'paged' => 2 ) ),
			'site feed'       => array( array( 'feed' => 'feed' ) ),
			'single post'     => array( array( 'name' => 'hello-world' ) ),
			'static page'     => array( array( 'pagename' => 'about' ) ),
			'post by id'      => array( array( 'p' => 123 ) ),
			'search'          => array( array( 's' => 'wordpress' ) ),
		);
	}

	/**
	 * A request that already resolved to a jetonomy_route gets its slug-based
	 * lookups stripped (no backing post exists) and an empty result set, so
	 * WP_Query does not try and fail to find a post before handle_request()
	 * renders the community output.
	 *
	 * @dataProvider community_route_requests
	 */
	public function test_community_route_request_is_suppressed( array $vars, string $expected_route ): void {
		$out = $this->router->suppress_default_query( $vars );

		$this->assertSame( $expected_route, $out['jetonomy_route'] );
		$this->assertArrayNotHasKey( 'name', $out );
		$this->assertArrayNotHasKey( 'pagename', $out );
		$this->assertArrayNotHasKey( 'page', $out );
		$this->assertSame( array( 0 ), $out['post__in'] );
	}

	public function community_route_requests(): array {
		return array(
			'community home route'  => array(
				array( 'jetonomy_route' => 'home' ),
				'home',
			),
			'community space route' => array(
				array(
					'jetonomy_route' => 'space',
					'name'           => 'general',
				),
				'space',
			),
			'community topic route' => array(
				array(
					'jetonomy_route'      => 'post',
					'jetonomy_space_slug' => 'general',
					'jetonomy_slug'       => 'welcome',
					'pagename'            => 'welcome',
				),
				'post',
			),
		);
	}

	public function test_a_half_typed_community_address_stays_in_the_community(): void {
		$home  = home_url( '/community/' );
		$guess = home_url( '/services/' );
		$this->go_to( home_url( '/?p=99999999' ) );
		$this->assertTrue( is_404() );

		$this->assertSame( $home, $this->router->keep_unknown_address_in_community( $guess, $home . 's/' ) );
		$this->assertSame( $home, $this->router->keep_unknown_address_in_community( $guess, $home . 'u?x=1' ) );
		$this->assertFalse( $this->router->keep_unknown_address_in_community( $guess, $home . 'nothing-here/' ) );
		$this->assertSame( $guess, $this->router->keep_unknown_address_in_community( $guess, home_url( '/serv/' ) ), 'Other addresses keep the guess.' );
	}

	/** Core skips its canonical filter when it finds no page to guess, so the redirect may not depend on it. */
	public function test_every_half_typed_address_redirects_without_a_guess(): void {
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
		$sent = array();
		add_filter(
			'wp_redirect',
			static function ( $to ) {
				throw new \RuntimeException( $to ); // Stands in for the exit that follows.
			}
		);
		foreach ( array( 's', 'u', 'tag', 'category', 'invite', 'nothing-here' ) as $part ) {
			$this->go_to( home_url( '/?p=99999999' ) );
			$GLOBALS['wp']->request = 'community/' . $part;
			$sent[ $part ]          = '';
			try {
				$this->router->open_community_for_half_address();
			} catch ( \RuntimeException $e ) {
				$sent[ $part ] = $e->getMessage();
			}
		}
		$home = home_url( '/community/' );
		$this->assertSame( array_merge( array_fill_keys( array( 's', 'u', 'tag', 'category', 'invite' ), $home ), array( 'nothing-here' => '' ) ), $sent );
	}
}
