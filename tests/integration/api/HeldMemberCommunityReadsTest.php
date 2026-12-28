<?php
/**
 * A member the private community holds back reads no community content over REST.
 *
 * Signed-in reads used to check only is_user_logged_in(), so a held member got
 * mention suggestions (other members), bookmarks, notifications, followed topics,
 * drafts and badge counts while every space and topic answered 403. The account's
 * own routes stay open so the member can still manage their account.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\Permissions\Permission_Engine;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class HeldMemberCommunityReadsTest extends WP_UnitTestCase {

	/** Community reads a held member is refused. */
	private const CLOSED = array(
		'/jetonomy/v1/users/suggest',
		'/jetonomy/v1/bookmarks',
		'/jetonomy/v1/notifications',
		'/jetonomy/v1/notifications/unread-count',
		'/jetonomy/v1/subscriptions',
		'/jetonomy/v1/posts/drafts',
		'/jetonomy/v1/app/counts',
	);

	/** The account's own routes, open to a held member. Any other GET route that answers them is a leak. */
	private const ACCOUNT = array(
		'/jetonomy/v1/users/me',
		'/jetonomy/v1/account/delete',
		'/jetonomy/v1/users/me/blocks',
		'/jetonomy/v1/users/me/digest-preferences',
		'/jetonomy/v1/auth/nonce',
		'/jetonomy/v1/app/config',
	);

	private WP_REST_Server $server;
	private int $member;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'jetonomy_app_enabled', '__return_true' );
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->member );
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_require_login_for_content' );
		remove_all_filters( 'jetonomy_content_can_access' );
		remove_all_filters( 'jetonomy_app_enabled' );
		Permission_Engine::reset_memo();
		parent::tear_down();
	}

	private function hold(): void {
		add_filter( 'jetonomy_require_login_for_content', '__return_true' );
		add_filter( 'jetonomy_content_can_access', '__return_false' );
		Permission_Engine::reset_memo();
	}

	private function get( string $route ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_param( 'q', 'ali' );
		return $this->server->dispatch( $request );
	}

	/** @covers-existing Members who are not held keep reading. */
	public function test_community_reads_open_to_a_member_the_site_lets_in(): void {
		foreach ( self::CLOSED as $route ) {
			$this->assertSame( 200, $this->get( $route )->get_status(), $route );
		}
	}

	public function test_community_reads_refuse_a_held_member(): void {
		$this->hold();
		foreach ( self::CLOSED as $route ) {
			$response = $this->get( $route );
			$this->assertSame( 403, $response->get_status(), $route );
			$this->assertSame( 'jetonomy_community_forbidden', $response->as_error()->get_error_code(), $route );
		}
	}

	/** @covers-existing A held member keeps the account routes. */
	public function test_account_routes_stay_open_to_a_held_member(): void {
		$this->hold();
		$routes = $this->server->get_routes();
		foreach ( self::ACCOUNT as $route ) {
			if ( ! isset( $routes[ $route ] ) ) {
				continue; // Digest preferences come with Pro.
			}
			$this->assertSame( 200, $this->get( $route )->get_status(), $route );
		}
	}

	/** @covers-existing Guests were already asked to sign in. */
	public function test_guest_is_asked_to_sign_in(): void {
		wp_set_current_user( 0 );
		foreach ( self::CLOSED as $route ) {
			$this->assertSame( 401, $this->get( $route )->get_status(), $route );
		}
	}

	/** Every Jetonomy GET route a held member can read must be an account route: a new route that forgets the check fails here. */
	public function test_no_other_get_route_answers_a_held_member(): void {
		$this->hold();
		$open = array();
		foreach ( $this->server->get_routes() as $route => $handlers ) {
			if ( ! preg_match( '#^/jetonomy(-pro)?/v1/#', $route ) || preg_match( '#verify-email|inbound#', $route ) ) {
				continue; // Signed links that end the request themselves.
			}
			$readable = false;
			foreach ( $handlers as $handler ) {
				$readable = $readable || ! empty( $handler['methods']['GET'] );
			}
			$path = (string) preg_replace( '#\(\?P<[a-z_]+>[^)]*\)#', '1', $route );
			if ( $readable && ! in_array( $path, self::ACCOUNT, true ) && $this->get( $path )->get_status() < 400 ) {
				$open[] = $route;
			}
		}
		$this->assertSame( array(), $open, 'GET routes a held member can read.' );
	}
}
