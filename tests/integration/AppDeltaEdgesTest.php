<?php
/**
 * The app's refresh deltas (QA card 10627393781):
 * - a notification written in the same second as the last sync is still returned (created_at is whole seconds);
 * - an approved topic dates from its approval, so a feed delta taken while it waited returns it;
 * - the "new replies" banner leaves out the viewer's own replies and private replies they may not read.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\Models\Category;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;

class AppDeltaEdgesTest extends WP_UnitTestCase {

	public function test_same_second_rows_approved_topics_and_the_reply_banner(): void {
		global $wpdb;
		$member = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$cat    = Category::create( array( 'name' => 'Delta ' . uniqid() ) );
		$space  = Space::create( array( 'title' => 'Delta space', 'category_id' => $cat, 'visibility' => 'public', 'type' => 'forum' ) );

		// Same second: the last sync saw a row at 10:00:00; another written at 10:00:00 must still come back.
		$second = '2026-12-21 10:00:00';
		$wpdb->insert( \Jetonomy\table( 'notifications' ), array( 'user_id' => $member, 'type' => 'reply', 'object_type' => 'post', 'object_id' => 1, 'actor_id' => $other, 'created_at' => $second ) );
		$late = (int) $wpdb->insert_id;
		$since = Notification::list_for_user_with_targets( $member, 20, 0, 'all', $second );
		$this->assertContains( $late, array_map( static fn( $n ) => (int) $n->id, (array) ( $since['items'] ?? $since ) ), 'A same-second notification is returned.' );

		// Approval: held at submit time, approved later, so it must date from the approval.
		$held = Post::create( array( 'space_id' => $space, 'author_id' => $other, 'title' => 'Held topic', 'slug' => 'held-' . uniqid(), 'content' => 'x', 'status' => 'pending' ) );
		Post::update( (int) $held, array( 'created_at' => '2026-01-01 00:00:00' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$result = \Jetonomy\Moderation\Moderation_Service::set_object_status( $admin, 'post', (int) $held, 'approve' );
		$this->assertNotWPError( $result );
		$this->assertGreaterThan( '2026-01-01 00:00:00', (string) Post::find( (int) $held )->created_at, 'An approved topic dates from its approval.' );

		// Banner: the viewer's own reply and a private reply they cannot read are not "new replies".
		$topic   = Post::create( array( 'space_id' => $space, 'author_id' => $other, 'title' => 'Busy topic', 'slug' => 'busy-' . uniqid(), 'content' => 'x', 'status' => 'publish' ) );
		$mine    = Reply::create( array( 'post_id' => $topic, 'author_id' => $member, 'content' => 'mine', 'status' => 'publish' ) );
		$theirs  = Reply::create( array( 'post_id' => $topic, 'author_id' => $other, 'content' => 'theirs', 'status' => 'publish' ) );
		$hidden  = Reply::create( array( 'post_id' => $topic, 'author_id' => self::factory()->user->create(), 'content' => 'private', 'status' => 'publish', 'is_private' => 1 ) );
		wp_set_current_user( $member );
		$banner = Reply::ids_since( (int) $topic, '2000-01-01 00:00:00', $member );
		$this->assertSame( array( (int) $theirs ), $banner, "Own ({$mine}) and unreadable private ({$hidden}) replies are left out." );
	}
}
