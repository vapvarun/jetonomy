<?php
/**
 * list-notifications with unread_only finds unread rows behind a page of read ones.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Category;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use WP_UnitTestCase;

class ListNotificationsUnreadTest extends WP_UnitTestCase {

	public function test_three_unread_behind_thirty_read_are_found_with_limit_twenty(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API.' );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$actor = self::factory()->user->create();
		$cat   = Category::create( array( 'name' => 'Garden', 'slug' => 'garden-' . uniqid() ) );
		$space = Space::create( array( 'title' => 'Seeds', 'slug' => 'seeds-' . uniqid(), 'category_id' => $cat, 'visibility' => 'public' ) );
		$post  = Post::create( array( 'space_id' => $space, 'author_id' => $admin, 'title' => 'When to sow tomatoes', 'content' => 'Indoors in March.' ) );
		$make  = static function ( string $when, bool $read ) use ( $admin, $actor, $post ): void {
			$id = Notification::create( array( 'user_id' => $admin, 'actor_id' => $actor, 'type' => 'reply_to_post', 'object_type' => 'post', 'object_id' => $post ) );
			global $wpdb;
			$wpdb->update( $wpdb->prefix . "jt_notifications", array( 'created_at' => $when, 'is_read' => $read ? 1 : 0 ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		for ( $i = 0; $i < 3; $i++ ) {
			$make( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * ( 40 + $i ) ), false ); // Oldest: unread.
		}
		for ( $i = 0; $i < 30; $i++ ) {
			$make( gmdate( 'Y-m-d H:i:s', time() - 60 * $i ), true );
		}
		wp_set_current_user( $admin );
		$res = wp_get_ability( 'jetonomy/list-notifications' )->execute(
			array(
				'unread_only' => true,
				'limit'       => 20,
			)
		);
		$this->assertCount( 3, $res['items'] );
		$this->assertSame( 3, $res['total'] );
	}
}
