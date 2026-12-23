<?php
/**
 * GET /posts/{id} says whether this viewer may reply, and it is the answer POST /posts/{id}/replies gives.
 *
 * Without it an app shows the reply field to a member the site refuses, and hides it from a moderator on a closed topic.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Restriction;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class ViewerCanReplyTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $space;
	private int $topic;
	private int $member;
	private int $moderator;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->member    = $this->user();
		$this->moderator = $this->user();
		$cat             = Category::create( array( 'name' => 'Help', 'slug' => 'help-' . uniqid() ) );
		$this->space     = (int) Space::create( array( 'title' => 'Help Desk', 'slug' => 'help-desk-' . uniqid(), 'category_id' => $cat, 'visibility' => 'public', 'join_policy' => 'approval' ) );
		SpaceMember::add( $this->space, $this->member, 'member' );
		SpaceMember::add( $this->space, $this->moderator, 'moderator' );
		$this->topic = (int) Post::create( array( 'space_id' => $this->space, 'author_id' => $this->moderator, 'title' => 'How do I reset my password?', 'content' => 'The link never arrives.', 'status' => 'publish' ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function user(): int {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		foreach ( array( 'jetonomy_read', 'jetonomy_create_posts', 'jetonomy_create_replies' ) as $cap ) {
			get_user_by( 'id', $id )->add_cap( $cap );
		}
		return $id;
	}

	private function close(): void {
		$this->assertNotWPError( Post::update( $this->topic, array( 'is_closed' => 1 ) ) );
	}

	/** The flag, after checking that a real reply is accepted or refused the same way. */
	private function can_reply( int $user ): bool {
		wp_set_current_user( $user );
		$data = $this->server->dispatch( new WP_REST_Request( 'GET', "/jetonomy/v1/posts/{$this->topic}" ) )->get_data();
		$this->assertArrayHasKey( 'viewer_can_reply', $data );
		$reply = new WP_REST_Request( 'POST', "/jetonomy/v1/posts/{$this->topic}/replies" );
		$reply->set_param( 'content', 'Check the spam folder.' );
		$this->assertSame( 201 === $this->server->dispatch( $reply )->get_status(), $data['viewer_can_reply'], 'The flag and the reply route disagree' );
		return $data['viewer_can_reply'];
	}

	public function test_a_member_can_reply(): void {
		$this->assertTrue( $this->can_reply( $this->member ) );
	}

	public function test_a_guest_and_someone_outside_the_space_cannot(): void {
		$this->assertFalse( $this->can_reply( 0 ) );
		$this->assertFalse( $this->can_reply( $this->user() ) );
	}

	public function test_a_closed_topic_takes_replies_from_a_moderator_only(): void {
		$this->close();
		$this->assertFalse( $this->can_reply( $this->member ) );
		$this->assertTrue( $this->can_reply( $this->moderator ) );
	}

	public function test_a_silenced_member_cannot(): void {
		$this->assertNotWPError( Restriction::ban( $this->member, 'silence', self::factory()->user->create( array( 'role' => 'administrator' ) ) ) );
		$this->assertFalse( $this->can_reply( $this->member ) );
	}
}
