<?php
/**
 * Another plugin closes the whole site: the forums close with it.
 *
 * A private-community plugin answers `jetonomy_require_login_for_content`
 * (close the site) and `jetonomy_content_can_access` (who gets in). Pages, the
 * REST API, the permission engine, blocks, shortcodes and widgets all follow,
 * while the owner's own Community Access choice is left as it was saved.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Permissions\Permission_Engine;
use Jetonomy\Visibility;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class SiteClosedVisibilityTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $member;
	private int $space;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->space  = (int) Space::create(
			array(
				'title'      => 'Pottery corner',
				'slug'       => 'pottery-' . uniqid(),
				'visibility' => 'public',
			),
			$admin
		);
		Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $admin,
				'title'     => 'Glaze recipes that survived the kiln',
				'slug'      => 'glaze-' . uniqid(),
				'content'   => '<p>Body.</p>',
				'status'    => 'publish',
			)
		);
		Permission_Engine::reset_memo();
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_require_login_for_content' );
		remove_all_filters( 'jetonomy_content_can_access' );
		Permission_Engine::reset_memo();
		parent::tear_down();
	}

	private function close_site(): void {
		add_filter( 'jetonomy_require_login_for_content', '__return_true' );
		Permission_Engine::reset_memo();
	}

	private function spaces_as( int $user_id ) {
		wp_set_current_user( $user_id );
		return $this->server->dispatch( new WP_REST_Request( 'GET', '/jetonomy/v1/spaces' ) );
	}

	/** @covers-existing An open site already let guests read; this is the control for the closed-site checks. */
	public function test_open_site_lets_guests_read(): void {
		$this->assertSame( 200, $this->spaces_as( 0 )->get_status() );
		$this->assertTrue( Permission_Engine::can( 0, 'read', $this->space ) );
		$this->assertStringContainsString( 'Glaze recipes', do_shortcode( '[jetonomy_recent_posts]' ) );
	}

	public function test_closed_site_asks_guests_to_log_in_everywhere(): void {
		$this->close_site();

		$response = $this->spaces_as( 0 );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'community_private', $response->as_error()->get_error_code() );
		$this->assertFalse( Permission_Engine::can( 0, 'read', $this->space ) );

		foreach ( array( 'jetonomy_recent_posts', 'jetonomy_trending_posts', 'jetonomy_spaces', 'jetonomy_leaderboard' ) as $tag ) {
			$this->assertSame( '', do_shortcode( "[{$tag}]" ), $tag );
		}
		$login = array( 'blockName' => 'jetonomy/login', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() );
		$this->assertNotSame( '', render_block( $login ), 'Guests still get the sign-in block.' );
		foreach ( array( 'jetonomy/forum-feed', 'jetonomy/trending', 'jetonomy/space-list', 'jetonomy/leaderboard', 'jetonomy/navigation', 'jetonomy/compose-topic' ) as $name ) {
			$block = array(
				'blockName'    => $name,
				'attrs'        => array( 'showHeader' => true ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			);
			$this->assertSame( '', render_block( $block ), $name );
		}
	}

	public function test_closed_site_keeps_the_owners_own_choice(): void {
		$this->close_site();
		$this->assertSame( 'private', Visibility::get_mode() );
		$this->assertSame( 'public', Visibility::stored_mode(), 'The settings screen shows and saves the owner\'s choice, not the other plugin\'s.' );
	}

	/** @covers-existing Members could already read a closed site; this pins it while the closed-site rules change. */
	public function test_member_reads_a_closed_site(): void {
		$this->close_site();
		$this->assertSame( 200, $this->spaces_as( $this->member )->get_status() );
		$this->assertTrue( Permission_Engine::can( $this->member, 'read', $this->space ) );
		$this->assertStringContainsString( 'Glaze recipes', do_shortcode( '[jetonomy_recent_posts]' ) );
	}

	public function test_held_back_member_is_refused_with_403_not_sent_to_log_in(): void {
		$this->close_site();
		$member = $this->member;
		add_filter( 'jetonomy_content_can_access', static fn( $allowed, $user_id ) => $member === $user_id ? false : $allowed, 10, 2 );

		$response = $this->spaces_as( $this->member );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'jetonomy_community_forbidden', $response->as_error()->get_error_code() );
		// Pro routes that only ask the permission engine are refused too.
		$this->assertFalse( Permission_Engine::can( $this->member, 'read', $this->space ) );
		$this->assertSame( '', do_shortcode( '[jetonomy_recent_posts]' ) );
	}

	public function test_held_back_member_cannot_join_or_moderate(): void {
		$this->close_site();
		\Jetonomy\Models\SpaceMember::add( $this->space, $this->member, 'moderator' );
		$this->assertTrue( Permission_Engine::is_space_privileged( $this->member, $this->space ), 'Control: a moderator the site lets in.' );

		$member = $this->member;
		add_filter( 'jetonomy_content_can_access', static fn( $allowed, $user_id ) => $member === $user_id ? false : $allowed, 10, 2 );
		Permission_Engine::reset_memo();
		$this->assertFalse( Permission_Engine::is_space_privileged( $this->member, $this->space ) );
		$this->assertFalse( Permission_Engine::is_space_admin( $this->member, $this->space ) );
		$this->assertFalse( \Jetonomy\Moderation\Moderation_Permissions::can_view_any_queue( $this->member ) );

		$other = (int) Space::create( array( 'title' => 'Knitting', 'slug' => 'knit-' . uniqid(), 'visibility' => 'public' ), 1 );
		$join  = \Jetonomy\Models\SpaceMember::join( $other, $this->member );
		$this->assertSame( 'jetonomy_community_forbidden', is_wp_error( $join ) ? $join->get_error_code() : 'joined' );

		wp_set_current_user( $this->member );
		$response = $this->server->dispatch( new WP_REST_Request( 'POST', "/jetonomy/v1/spaces/{$other}/members" ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'jetonomy_community_forbidden', $response->as_error()->get_error_code() );
	}

	public function test_held_back_moderator_reads_no_staff_route(): void {
		$this->close_site();
		$moderator = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $moderator )->add_cap( 'jetonomy_moderate' );
		wp_set_current_user( $moderator );
		$routes = array( '/jetonomy/v1/moderation/queue', '/jetonomy/v1/users', "/jetonomy/v1/spaces/{$this->space}/moderation/flags" );
		foreach ( $routes as $route ) {
			$this->assertSame( 200, $this->server->dispatch( new WP_REST_Request( 'GET', $route ) )->get_status(), "Control: {$route} opens for a moderator the site lets in." );
		}

		add_filter( 'jetonomy_content_can_access', static fn( $allowed, $user_id ) => $moderator === $user_id ? false : $allowed, 10, 2 );
		Permission_Engine::reset_memo();
		foreach ( $routes as $route ) {
			$response = $this->server->dispatch( new WP_REST_Request( 'GET', $route ) );
			$this->assertSame( 403, $response->get_status(), $route );
			// The space queue refuses through its own privilege check, which reads the same hold.
			$this->assertContains( $response->as_error()->get_error_code(), array( 'jetonomy_community_forbidden', 'jetonomy_forbidden' ), $route );
		}
	}

	/** @covers-existing An owner's own filter could already keep the forums open; this pins it while the closed-site rules change. */
	public function test_a_later_filter_keeps_the_forums_open_on_a_private_site(): void {
		$this->close_site();
		add_filter( 'jetonomy_require_login_for_content', '__return_false', 20 );
		Permission_Engine::reset_memo();
		$this->assertSame( 200, $this->spaces_as( 0 )->get_status() );
	}
}
