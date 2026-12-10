<?php
/**
 * Every vote response carries `user_vote`, so view.js lights the arrows from the
 * response alone (no client fallback). The DELETE "no vote to remove" answer used
 * to omit it, and the page then lit the arrow as if a vote had been cast.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class VoteResponseContractTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $post_id;
	private int $voter;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();

		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$cat         = Category::create(
			array(
				'name' => 'Vote Cat',
				'slug' => 'vote-cat-' . uniqid(),
			)
		);
		$space_id    = Space::create(
			array(
				'title'       => 'Vote Space',
				'slug'        => 'vote-space-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$author      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->voter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		SpaceMember::add( $space_id, $author, 'member' );
		SpaceMember::add( $space_id, $this->voter, 'member' );
		$this->post_id = Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $author,
				'title'     => 'Vote post',
				'content'   => 'Body',
				'status'    => 'publish',
			)
		);
		wp_set_current_user( $this->voter );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function call( string $method, array $body = array() ): array {
		$req = new WP_REST_Request( $method, '/jetonomy/v1/posts/' . $this->post_id . '/vote' );
		$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$req->set_body_params( $body );
		return $this->server->dispatch( $req )->get_data();
	}

	public function test_unvote_without_a_vote_still_reports_user_vote(): void {
		$data = $this->call( 'DELETE' );

		$this->assertSame( 'none', $data['action'] );
		$this->assertArrayHasKey( 'user_vote', $data );
		$this->assertSame( 0, $data['user_vote'] );
	}

	/** @covers-existing */
	public function test_vote_then_unvote_both_report_user_vote(): void {
		$up = $this->call( 'POST', array( 'value' => 1 ) );
		$this->assertSame( 1, $up['user_vote'] );

		$down = $this->call( 'DELETE' );
		$this->assertSame( 0, $down['user_vote'] );
	}
}
