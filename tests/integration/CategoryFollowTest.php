<?php
/**
 * Following a category (Basecamp 10435757215): ONE jt_subscriptions row; the spaces in it are derived, so a
 * space added later is covered with no job, an unfollow leaves manual space follows alone, and fan-out
 * reaches each follower once.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Models\Subscription;

class CategoryFollowTest extends WP_UnitTestCase {

	private int $member;
	private int $cat;
	private int $child_cat;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		$this->member    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->cat       = (int) Category::create( array( 'name' => 'Parent', 'slug' => 'cf-p-' . uniqid() ) );
		$this->child_cat = (int) Category::create( array( 'name' => 'Child', 'slug' => 'cf-c-' . uniqid(), 'parent_id' => $this->cat ) );
	}

	private function space( int $cat, string $visibility = 'public' ): int {
		return (int) Space::create(
			array(
				'title'       => 'CF ' . uniqid(),
				'slug'        => 'cf-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => $visibility,
				'author_id'   => 1,
			)
		);
	}

	private function rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \Jetonomy\table( 'subscriptions' ) . ' WHERE user_id = %d', $this->member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_a_category_follow_covers_every_space_in_it_including_one_created_afterwards(): void {
		$before = $this->space( $this->cat );
		$nested = $this->space( $this->child_cat );
		$other  = $this->space( (int) Category::create( array( 'name' => 'Other', 'slug' => 'cf-o-' . uniqid() ) ) );

		$this->assertFalse( Subscription::is_subscribed( $this->member, 'space', $before ) );
		Subscription::subscribe( $this->member, 'category', $this->cat );
		$after = $this->space( $this->cat );

		$this->assertTrue( Subscription::is_subscribed( $this->member, 'space', $before ) );
		$this->assertTrue( Subscription::is_subscribed( $this->member, 'space', $nested ), 'a sub-category space is covered by its parent' );
		$this->assertTrue( Subscription::is_subscribed( $this->member, 'space', $after ), 'a space added later is covered with no job' );
		$this->assertFalse( Subscription::is_subscribed( $this->member, 'space', $other ) );
		$this->assertSame( 1, $this->rows(), 'no per-space rows are written' );
		$this->assertEqualsCanonicalizing( array( $before, $nested, $after ), Subscription::followed_space_ids( $this->member ) );

		Subscription::reset_memo();
		Subscription::warm_viewer_subscriptions( $this->member, 'space', array( $before, $nested, $after, $other ) );
		$this->assertTrue( Subscription::is_subscribed( $this->member, 'space', $nested ) );
		$this->assertFalse( Subscription::is_subscribed( $this->member, 'space', $other ) );
	}

	public function test_a_sub_category_follow_does_not_cover_the_parent(): void {
		$in_parent = $this->space( $this->cat );
		$in_child  = $this->space( $this->child_cat );
		Subscription::subscribe( $this->member, 'category', $this->child_cat );
		$this->assertTrue( Subscription::is_subscribed( $this->member, 'space', $in_child ) );
		$this->assertFalse( Subscription::is_subscribed( $this->member, 'space', $in_parent ) );
	}

	/** @covers-existing */
	public function test_unfollowing_the_category_keeps_a_manual_space_follow(): void {
		$manual = $this->space( $this->cat );
		$other  = $this->space( $this->cat );
		Subscription::subscribe( $this->member, 'space', $manual );
		Subscription::subscribe( $this->member, 'category', $this->cat );

		Subscription::unsubscribe( $this->member, 'category', $this->cat );

		$this->assertTrue( Subscription::is_subscribed( $this->member, 'space', $manual ), 'the manual follow survives' );
		$this->assertFalse( Subscription::is_subscribed( $this->member, 'space', $other ), 'the derived follow is gone' );
	}

	public function test_fanout_counts_and_lists_a_follower_once_when_following_both_ways(): void {
		$space = $this->space( $this->cat );
		$both  = self::factory()->user->create();
		$only  = self::factory()->user->create();
		Subscription::subscribe( $both, 'space', $space );
		Subscription::subscribe( $both, 'category', $this->cat );
		Subscription::subscribe( $only, 'category', $this->cat );

		$this->assertSame( array( $both, $only ), Subscription::get_subscribers( 'space', $space ) );
		$this->assertSame( 2, Subscription::count_subscribers( 'space', $space ) );
		$this->assertSame( array( $only ), Subscription::get_subscribers( 'space', $space, $both, 10 ), 'the cursor pages through category followers' );
	}

	public function test_a_new_topic_notifies_category_followers_once_and_skips_unreadable_spaces(): void {
		$public  = $this->space( $this->cat );
		$hidden  = $this->space( $this->cat, 'hidden' );
		$both    = self::factory()->user->create();
		$cat_only = self::factory()->user->create();
		Subscription::subscribe( $both, 'space', $public );
		Subscription::subscribe( $both, 'category', $this->cat );
		Subscription::subscribe( $cat_only, 'category', $this->cat );
		$author = self::factory()->user->create();

		$pub_post = (int) Post::create( array( 'space_id' => $public, 'author_id' => $author, 'title' => 'News', 'content' => 'Body', 'status' => 'publish' ) );
		do_action( 'jetonomy_after_create_post', $pub_post, $public, null );
		$hid_post = (int) Post::create( array( 'space_id' => $hidden, 'author_id' => $author, 'title' => 'Secret', 'content' => 'Body', 'status' => 'publish' ) );
		do_action( 'jetonomy_after_create_post', $hid_post, $hidden, null );

		global $wpdb;
		$notice = static fn( int $post, int $uid ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_notifications WHERE object_type = 'post' AND object_id = %d AND user_id = %d AND type = 'new_post_in_sub'", $post, $uid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, $notice( $pub_post, $both ), 'following the space and its category tells them once' );
		$this->assertSame( 1, $notice( $pub_post, $cat_only ), 'a category follower is told' );
		$this->assertSame( 0, $notice( $hid_post, $cat_only ), 'a space they cannot read stays silent' );
	}

	public function test_rest_follow_validates_the_category_and_hides_a_concealed_one(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( $this->member );

		$post = static function ( int $id ) use ( $wp_rest_server ) {
			$req = new WP_REST_Request( 'POST', '/jetonomy/v1/subscriptions' );
			$req->set_param( 'object_type', 'category' );
			$req->set_param( 'object_id', $id );
			return $wp_rest_server->dispatch( $req );
		};

		$this->space( $this->cat ); // A category with nothing visible in it is not served either.
		$ok = $post( $this->cat );
		$this->assertSame( 201, $ok->get_status() );
		$this->assertSame( 'category', $ok->get_data()['object_type'] );
		$this->assertSame( 404, $post( 987654 )->get_status(), 'unknown category' );

		$concealed = (int) Category::create( array( 'name' => 'Hid', 'slug' => 'cf-h-' . uniqid(), 'visibility' => 'hidden' ) );
		$this->assertSame( 404, $post( $concealed )->get_status(), 'a concealed category is indistinguishable from a missing one' );

		$list = new WP_REST_Request( 'GET', '/jetonomy/v1/subscriptions' );
		$list->set_query_params( array( 'object_type' => 'category', 'object_id' => $this->cat ) );
		$res = $wp_rest_server->dispatch( $list )->get_data();
		$this->assertSame( $this->cat, (int) ( ( $res['data'] ?? $res )[0]['object_id'] ?? 0 ) );
		$wp_rest_server = null;
	}

	public function test_deleting_a_category_drops_its_follows(): void {
		$empty = (int) Category::create( array( 'name' => 'Gone', 'slug' => 'cf-g-' . uniqid() ) );
		Subscription::subscribe( $this->member, 'category', $empty );
		Category::delete( $empty );
		$this->assertSame( 0, $this->rows() );
	}
}
