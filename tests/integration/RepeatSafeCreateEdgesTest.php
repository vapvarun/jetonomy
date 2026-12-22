<?php
/**
 * Repeat-safe creates (QA card 10627394514):
 * - a server that refuses named locks (GET_LOCK answers NULL) still lets a keyed create through, instead of 409 forever;
 * - a key reused for a reply to another topic creates that reply, never replays the first topic's reply.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use Jetonomy\DB\Lock;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;

class RepeatSafeCreateEdgesTest extends WP_UnitTestCase {

	public function test_a_refused_lock_runs_the_work_and_a_held_one_is_busy(): void {
		$refuse = static fn( $q ) => str_contains( (string) $q, 'GET_LOCK' ) ? 'SELECT NULL' : $q;
		add_filter( 'query', $refuse );
		$this->assertSame( 'ran', Lock::try_run( 'qa_refused', static fn() => 'ran', static fn() => 'busy' ), 'NULL from GET_LOCK: run unlocked.' );
		remove_filter( 'query', $refuse );

		$held = static fn( $q ) => str_contains( (string) $q, 'GET_LOCK' ) ? 'SELECT 0' : $q;
		add_filter( 'query', $held );
		$this->assertSame( 'busy', Lock::try_run( 'qa_held', static fn() => 'ran', static fn() => 'busy' ), '0 from GET_LOCK: busy.' );
		remove_filter( 'query', $held );
	}

	public function test_a_key_reused_on_another_topic_creates_there(): void {
		$member = self::factory()->user->create();
		$cat    = Category::create( array( 'name' => 'Idem ' . uniqid() ) );
		$space  = Space::create( array( 'title' => 'Idem space', 'category_id' => $cat, 'visibility' => 'public', 'type' => 'forum' ) );
		$a      = Post::create( array( 'space_id' => $space, 'author_id' => $member, 'title' => 'Topic A', 'slug' => 'a-' . uniqid(), 'content' => 'x', 'status' => 'publish' ) );
		$b      = Post::create( array( 'space_id' => $space, 'author_id' => $member, 'title' => 'Topic B', 'slug' => 'b-' . uniqid(), 'content' => 'x', 'status' => 'publish' ) );
		\Jetonomy\Models\SpaceMember::add( $space, $member, 'member' );
		wp_set_current_user( $member );

		$reply = static function ( int $post, string $text ) {
			$r = new WP_REST_Request( 'POST', "/jetonomy/v1/posts/{$post}/replies" );
			$r->set_param( 'content', $text );
			$r->set_param( 'client_request_id', 'qa-reused-key-0001' );
			return rest_get_server()->dispatch( $r );
		};
		$first  = $reply( (int) $a, 'Reply on A' );
		$again  = $reply( (int) $a, 'Reply on A' );
		$second = $reply( (int) $b, 'Reply on B' );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 200, $again->get_status(), 'Same key, same topic: the first reply comes back.' );
		$this->assertSame( (int) $first->get_data()['id'], (int) $again->get_data()['id'] );
		$this->assertSame( 201, $second->get_status(), 'Same key, another topic: a new reply there.' );
		$this->assertSame( (int) $b, (int) $second->get_data()['post_id'] );
	}
}
