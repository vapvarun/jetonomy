<?php
/**
 * The address of a topic that was merged away leads to the topic that was kept, for anyone who may read it.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Template_Loader;

class MergedTopicAddressTest extends WP_UnitTestCase {

	private function topic( int $space, int $author, string $title ): object {
		return Post::find(
			(int) Post::create(
				array(
					'space_id'  => $space,
					'author_id' => $author,
					'title'     => $title,
					'slug'      => sanitize_title( $title ) . '-' . uniqid(),
					'content'   => '<p>About <strong>' . $title . '</strong> &amp; more.</p>',
					'status'    => 'publish',
				)
			)
		);
	}

	private function space( string $visibility ): int {
		return (int) Space::create( array( 'title' => 'S ' . uniqid(), 'visibility' => $visibility, 'type' => 'qa' ) );
	}

	public function test_the_old_address_leads_to_the_kept_topic(): void {
		$author = self::factory()->user->create();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$space  = $this->space( 'public' );
		$old    = $this->topic( $space, $author, 'Swarm moved out' );
		$kept   = $this->topic( $space, $author, 'Why do bees swarm' );
		$last   = $this->topic( $space, $author, 'Swarming explained' );
		$plain  = $this->topic( $space, $author, 'Only trashed' );
		$this->assertSame( '', Template_Loader::merged_topic_url( $old->slug ), 'a live topic is not redirected' );

		Post::merge_into( (int) $old->id, (int) $kept->id );
		Post::update( (int) $plain->id, array( 'status' => 'trash' ) );
		wp_set_current_user( 0 );
		$this->assertStringContainsString( '/' . $kept->slug, Template_Loader::merged_topic_url( $old->slug ) );
		$this->assertSame( '', Template_Loader::merged_topic_url( $plain->slug ), 'a topic that was only trashed stays not found' );

		wp_set_current_user( $author );
		$this->assertStringContainsString( '/' . $kept->slug, Template_Loader::merged_topic_url( $old->slug ) );
		wp_set_current_user( $admin );
		$this->assertSame( '', Template_Loader::merged_topic_url( $old->slug ), 'a moderator still reaches Restore on the trashed topic' );

		// Merged again: the first address follows.
		Post::merge_into( (int) $kept->id, (int) $last->id );
		wp_set_current_user( 0 );
		$this->assertStringContainsString( '/' . $last->slug, Template_Loader::merged_topic_url( $old->slug ) );
	}

	public function test_a_visitor_who_may_not_read_the_kept_topic_gets_the_normal_refusal(): void {
		$author = self::factory()->user->create();
		$old    = $this->topic( $this->space( 'public' ), $author, 'Was public' );
		$kept   = $this->topic( $this->space( 'hidden' ), $author, 'Now in a hidden space' );
		Post::merge_into( (int) $old->id, (int) $kept->id );
		wp_set_current_user( 0 );
		$this->assertNotNull( Post::merged_into( Post::find( (int) $old->id ) ) );
		$this->assertSame( '', Template_Loader::merged_topic_url( $old->slug ) );
	}
}
