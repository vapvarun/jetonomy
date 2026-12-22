<?php
/**
 * Topic lists show each published topic's stored view count, on topic rows and feed cards, and a filter hides it.
 *
 * Basecamp 10599924746.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Template_Loader;

class TopicListViewsTest extends WP_UnitTestCase {

	private int $space;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->space = Space::create(
			array(
				'title'       => 'Views space',
				'category_id' => Category::create( array( 'name' => 'Views ' . uniqid() ) ),
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_show_topic_views_in_lists' );
		parent::tear_down();
	}

	private function card( string $partial, string $status = 'publish' ): string {
		$id = Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => self::factory()->user->create(),
				'title'     => 'Views ' . uniqid(),
				'content'   => 'Body',
				'status'    => $status,
			)
		);
		for ( $i = 0; $i < 3; $i++ ) {
			Post::increment_view_count( $id );
		}
		$post = Post::find( $id );
		\Jetonomy\prime_post_cards( array( $post ) );
		ob_start();
		Template_Loader::partial( $partial, array( 'post' => $post ) );
		return (string) ob_get_clean();
	}

	public function test_list_cards_show_the_stored_count_unless_hidden_or_unpublished(): void {
		foreach ( array( 'post-card', 'feed-card' ) as $partial ) {
			$html = $this->card( $partial );
			$this->assertStringContainsString( 'aria-label="3 views"', $html, $partial );
			$this->assertStringNotContainsString( 'data-jt-view-post', $html, $partial . ' must not count a view' );
		}

		$this->assertStringNotContainsString( 'jt-list-views', $this->card( 'post-card', 'pending' ) );

		add_filter( 'jetonomy_show_topic_views_in_lists', '__return_false' );
		$this->assertStringNotContainsString( 'jt-list-views', $this->card( 'post-card' ) );
		$this->assertStringNotContainsString( 'jt-list-views', $this->card( 'feed-card' ) );
	}
}
