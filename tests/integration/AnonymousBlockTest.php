<?php
/**
 * Blocking a member says nothing about who wrote an anonymous topic or reply.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\BlockedUser;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use WP_REST_Request;
use WP_UnitTestCase;

class AnonymousBlockTest extends WP_UnitTestCase {

	private function get( string $route, array $params = array() ): array {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1' . $route );
		$request->set_query_params( $params );
		$data = (array) rest_do_request( $request )->get_data();
		return $data['data'] ?? $data;
	}

	public function test_a_block_hides_named_content_and_leaves_anonymous_content_alone(): void {
		do_action( 'rest_api_init' );
		$suspect = self::factory()->user->create();
		$staff   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$viewer  = self::factory()->user->create();
		$space   = (int) Space::create( array( 'title' => 'S', 'slug' => 's-' . uniqid(), 'visibility' => 'public', 'author_id' => $staff ) );
		$topic   = static fn( int $author, int $anonymous ): int => (int) Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'Tidewater', 'slug' => 't-' . uniqid(), 'content' => '<p>Tidewater words</p>', 'content_plain' => 'Tidewater words', 'type' => 'topic', 'status' => 'publish', 'is_anonymous' => $anonymous ) );
		$named   = $topic( $suspect, 0 );
		$hidden  = $topic( $suspect, 1 );
		$boss    = $topic( $staff, 1 );
		$reply   = (int) Reply::create( array( 'post_id' => $boss, 'author_id' => $suspect, 'content' => '<p>Anon reply</p>', 'content_plain' => 'Anon reply', 'status' => 'publish', 'is_anonymous' => 1 ) );

		wp_set_current_user( $viewer );
		$before = $this->get( '/posts/' . $hidden );
		$this->assertTrue( BlockedUser::block( $viewer, $suspect ) );
		$this->assertSame( $before, $this->get( '/posts/' . $hidden ), 'The anonymous topic answers the same before and after the block.' );
		$this->assertTrue( $this->get( '/posts/' . $named )['blocked_author'] );

		$ids = array_map( 'intval', wp_list_pluck( $this->get( "/spaces/{$space}/posts" ), 'id' ) );
		$this->assertContains( $hidden, $ids );
		$this->assertNotContains( $named, $ids );

		$answer = $this->get( "/posts/{$boss}/replies" )[0];
		$this->assertSame( $reply, (int) $answer['id'] );
		$this->assertFalse( $answer['is_blocked_author'] );
		$this->assertStringContainsString( 'Anon reply', $answer['content'] );
		$this->assertFalse( $answer['can_block_author'] );
		$this->assertSame( $this->get( '/posts/' . $boss )['can_block_author'], $this->get( '/posts/' . $hidden )['can_block_author'], 'Staff and members look the same.' );
	}

	public function test_the_large_block_list_keeps_anonymous_rows_too(): void {
		add_filter( 'jetonomy_blocked_user_ids', static fn() => range( 1, 5000 ) );
		[ $sql ] = BlockedUser::exclusion_sql( self::factory()->user->create(), 'p', 'author_id' );
		$this->assertStringContainsString( 'p.is_anonymous = 1', $sql );
		[ $sql ] = BlockedUser::exclusion_sql( self::factory()->user->create(), 'n', 'actor_id' );
		$this->assertStringNotContainsString( 'is_anonymous', $sql );
	}
}
