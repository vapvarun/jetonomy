<?php
/**
 * A notice that says "Someone" gives no member away, on any surface.
 *
 * @package Jetonomy
 */

use Jetonomy\Models\Category;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Notifications\Community_Notification_Contract;

class SomeoneNoticeTest extends WP_UnitTestCase {

	public function test_rest_and_host_get_no_member_for_a_vote_or_reaction(): void {
		$author = self::factory()->user->create();
		$actor  = self::factory()->user->create( array( 'display_name' => 'Quiet Voter', 'user_login' => 'quietvoter' ) );
		$cat    = Category::create( array( 'name' => 'S', 'slug' => 's-' . uniqid() ) );
		$space  = Space::create( array( 'title' => 'S', 'slug' => 's-' . uniqid(), 'category_id' => $cat, 'visibility' => 'public' ) );
		$post   = Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'T', 'slug' => 't-' . uniqid(), 'content' => '<p>T</p>' ) );
		foreach ( array( 'vote_on_post', 'reaction', 'reply_to_post' ) as $type ) {
			Notification::create( array( 'user_id' => $author, 'actor_id' => $actor, 'type' => $type, 'object_type' => 'post', 'object_id' => $post, 'message' => $type ) );
		}

		wp_set_current_user( $author );
		$rows = array_column( rest_do_request( new WP_REST_Request( 'GET', '/jetonomy/v1/notifications' ) )->get_data()['data'], null, 'type' );
		foreach ( array( 'vote_on_post', 'reaction' ) as $type ) {
			$this->assertNull( $rows[ $type ]['actor_id'] );
			$this->assertSame( 'Someone', $rows[ $type ]['actor_name'] );
			$this->assertSame( '', $rows[ $type ]['actor_avatar'] . $rows[ $type ]['actor_login'] . $rows[ $type ]['profile_url'] );
			$this->assertSame( 0, Community_Notification_Contract::payload( 1, $author, $actor, $type, 'post', $post, 'x', '' )['actor_id'] );
		}
		$this->assertSame( $actor, $rows['reply_to_post']['actor_id'], 'Other notices still name the member.' );
		$this->assertSame( $actor, Community_Notification_Contract::payload( 1, $author, $actor, 'reply_to_post', 'post', $post, 'x', '' )['actor_id'] );
	}
}
