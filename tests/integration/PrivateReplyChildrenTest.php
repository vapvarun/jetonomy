<?php
/**
 * P2d: an answer to a private reply is private, whoever writes it, and readable by the people in that conversation.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Permissions\Permission_Engine;
use WP_UnitTestCase;

class PrivateReplyChildrenTest extends WP_UnitTestCase {

	private int $post;
	private int $topic_author;
	private int $root_author;
	private int $child_author;
	private int $stranger;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->topic_author = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->root_author  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->child_author = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->stranger     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$cat                = Category::create(
			array(
				'name' => 'C',
				'slug' => 'c-' . uniqid(),
			)
		);
		$space              = Space::create(
			array(
				'title'       => 'S',
				'category_id' => $cat,
				'type'        => 'forum',
			)
		);
		$this->post         = Post::create(
			array(
				'space_id'      => $space,
				'author_id'     => $this->topic_author,
				'title'         => 'T',
				'content'       => 'x',
				'content_plain' => 'x',
				'type'          => 'discussion',
			)
		);
	}

	private function reply( int $author, int $parent = 0, int $private = 0 ): int {
		return Reply::create(
			array(
				'post_id'       => $this->post,
				'author_id'     => $author,
				'parent_id'     => $parent ?: null,
				'content'       => 'c',
				'content_plain' => 'c',
				'is_private'    => $private,
			)
		);
	}

	public function test_an_answer_to_a_private_reply_is_stored_private(): void {
		$root  = $this->reply( $this->root_author, 0, 1 );
		$child = $this->reply( $this->child_author, $root, 0 );
		$this->assertSame( 1, (int) Reply::find( $child )->is_private );
	}

	public function test_the_answer_cannot_be_made_public_while_its_parent_is_private(): void {
		$root  = $this->reply( $this->root_author, 0, 1 );
		$child = $this->reply( $this->child_author, $root );
		$r     = Reply::update( $child, array( 'is_private' => 0 ) );
		$this->assertWPError( $r );
		$this->assertSame( 'jetonomy_reply_private_child', $r->get_error_code() );
		$this->assertSame( 1, (int) Reply::find( $child )->is_private );
	}

	public function test_making_a_parent_private_takes_the_whole_subtree_and_making_it_public_does_not_undo_it(): void {
		$root  = $this->reply( $this->root_author );
		$child = $this->reply( $this->child_author, $root );
		$grand = $this->reply( $this->stranger, $child );

		Reply::set_private( $root, true );
		$this->assertSame( array( 1, 1 ), array( (int) Reply::find( $child )->is_private, (int) Reply::find( $grand )->is_private ) );

		Reply::set_private( $root, false );
		$this->assertSame( 0, (int) Reply::find( $root )->is_private );
		$this->assertSame( array( 1, 1 ), array( (int) Reply::find( $child )->is_private, (int) Reply::find( $grand )->is_private ), 'answers stay private' );
	}

	public function test_who_can_read_a_private_answer(): void {
		$root  = $this->reply( $this->root_author, 0, 1 );
		$child = Reply::find( $this->reply( $this->child_author, $root ) );
		$post  = Post::find( $this->post );

		$this->assertTrue( Permission_Engine::can_read_reply( $this->child_author, $child, $post ), 'its author' );
		$this->assertTrue( Permission_Engine::can_read_reply( $this->topic_author, $child, $post ), 'the topic author' );
		$this->assertTrue( Permission_Engine::can_read_reply( $this->root_author, $child, $post ), 'the author of the private reply it answers' );
		$this->assertFalse( Permission_Engine::can_read_reply( $this->stranger, $child, $post ) );
		$this->assertFalse( Permission_Engine::can_read_reply( 0, $child, $post ) );
	}

	public function test_a_legacy_unflagged_answer_is_hidden_in_the_tree_until_the_backfill_runs(): void {
		$root  = $this->reply( $this->root_author, 0, 1 );
		$child = $this->reply( $this->child_author, $root );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jt_replies', array( 'is_private' => 0 ), array( 'id' => $child ) ); // As stored before 2.2.0.
		\Jetonomy\Cache::flush();

		wp_set_current_user( $this->stranger );
		$flat = $this->flatten( Reply::get_threaded( $this->post ) );
		$this->assertTrue( ! empty( $flat[ $child ]->is_private_hidden ), 'the stranger sees a tombstone' );
		$this->assertSame( '', $flat[ $child ]->content );

		wp_set_current_user( $this->root_author );
		$flat = $this->flatten( Reply::get_threaded( $this->post ) );
		$this->assertEmpty( $flat[ $child ]->is_private_hidden ?? false, 'the author of the private reply above still reads it' );

		$this->assertSame( $this->post, Reply::flag_private_answers_after( 0, 10 ), 'the backfill slice handles this topic' );
		$this->assertSame( 1, (int) Reply::find( $child )->is_private, 'the backfill slice flags it' );
		$this->assertNull( Reply::flag_private_answers_after( PHP_INT_MAX - 1, 10 ), 'and reports when no topic is left' );
	}

	/** @return array<int,object> */
	private function flatten( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $n ) {
			$out[ (int) $n->id ] = $n;
			if ( ! empty( $n->children ) ) {
				$out += $this->flatten( $n->children );
			}
		}
		return $out;
	}
}
