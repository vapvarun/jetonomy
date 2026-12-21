<?php
/**
 * Topic cards show the creation time by default, and jetonomy_post_card_time lets a site show the latest activity on
 * both list and feed cards.
 *
 * Basecamp 10424967367 (Zoho #42222).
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

class TopicCardTimeTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_post_card_time' );
		parent::tear_down();
	}

	public function test_cards_follow_the_filter_on_list_and_feed(): void {
		Schema::create_tables();
		$space = Space::create(
			array(
				'title'       => 'Time space',
				'category_id' => Category::create( array( 'name' => 'Time ' . uniqid() ) ),
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$id    = Post::create(
			array(
				'space_id'  => $space,
				'author_id' => self::factory()->user->create(),
				'title'     => 'Old topic',
				'content'   => 'Body',
			)
		);
		global $wpdb;
		$wpdb->update( \Jetonomy\table( 'posts' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 200 * DAY_IN_SECONDS ), 'last_reply_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ), array( 'id' => $id ) );
		$post = Post::find( $id );
		\Jetonomy\prime_post_cards( array( $post ) );
		$card = static function ( string $partial ) use ( $post ): string {
			ob_start();
			Template_Loader::partial( $partial, array( 'post' => $post ) );
			return (string) ob_get_clean();
		};

		$created = \Jetonomy\time_ago( (string) $post->created_at );
		$latest  = \Jetonomy\time_ago( (string) $post->last_reply_at );
		$this->assertNotSame( $created, $latest );
		$this->assertStringContainsString( esc_html( $created ), $card( 'post-card' ), 'Default stays the creation time.' );

		$seen = array();
		add_filter(
			'jetonomy_post_card_time',
			static function ( $time, $p, $context ) use ( &$seen ) {
				$seen[] = $context;
				return (string) $p->last_reply_at;
			},
			10,
			3
		);
		foreach ( array( 'post-card', 'feed-card' ) as $partial ) {
			$html = $card( $partial );
			$this->assertStringContainsString( esc_html( $latest ), $html, $partial );
			$this->assertStringNotContainsString( esc_html( $created ), $html, $partial );
		}
		$this->assertSame( array( 'list', 'feed' ), $seen );
	}
}
