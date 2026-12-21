<?php
/**
 * The app's cheap refresh (JET-PL-06): `since` deltas on /notifications and /feed?sort=new, and one /app/counts call.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Unit\API;

use WP_UnitTestCase;
use WP_REST_Request;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;

defined( 'ABSPATH' ) || exit;

class AppDeltaAndCountsTest extends WP_UnitTestCase {

	private int $member;
	private int $space_id;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->member   = self::factory()->user->create();
		$cat_id         = Category::create( array( 'name' => 'AD', 'slug' => 'ad-' . uniqid() ) );
		$this->space_id = Space::create(
			array(
				'title'       => 'AD Space',
				'slug'        => 'ad-space-' . uniqid(),
				'category_id' => $cat_id,
				'visibility'  => 'public',
			)
		);
		add_filter( 'jetonomy_app_enabled', '__return_true' );
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		remove_filter( 'jetonomy_app_enabled', '__return_true' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function get( string $route, array $query = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1' . $route );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	private function notify_at( string $created_at ): int {
		global $wpdb;
		$id = (int) Notification::create(
			array(
				'user_id'     => $this->member,
				'actor_id'    => 0,
				'type'        => 'mention',
				'object_type' => 'user',
				'object_id'   => $this->member,
				'message'     => 'n ' . $created_at,
			)
		);
		$wpdb->update( \Jetonomy\table( 'notifications' ), array( 'created_at' => $created_at ), array( 'id' => $id ) );
		return $id;
	}

	private function topic_at( string $created_at ): int {
		global $wpdb;
		$id = (int) Post::create(
			array(
				'space_id'  => $this->space_id,
				'author_id' => $this->member,
				'title'     => 'AD ' . $created_at,
				'slug'      => 'ad-' . uniqid(),
				'content'   => '<p>Body</p>',
			)
		);
		$wpdb->update(
			\Jetonomy\table( 'posts' ),
			array(
				'created_at'   => $created_at,
				'published_at' => $created_at,
			),
			array( 'id' => $id )
		);
		return $id;
	}

	public function test_notifications_since_returns_rows_at_or_after_it_newest_first(): void {
		$this->notify_at( '2026-12-21 04:00:00' );
		$edge  = $this->notify_at( '2026-12-21 04:30:36' );
		$newer = $this->notify_at( '2026-12-21 05:00:00' );
		$new2  = $this->notify_at( '2026-12-21 06:00:00' );
		wp_set_current_user( $this->member );

		$r   = $this->get( '/notifications', array( 'since' => '2026-12-21T04:30:36Z' ) );
		$ids = wp_list_pluck( $r->get_data()['data'], 'id' );

		$this->assertSame( 200, $r->get_status() );
		// Inclusive: created_at is whole seconds, so a row written later in the same second as the last sync is kept.
		$this->assertSame( array( $new2, $newer, $edge ), array_map( 'intval', $ids ), 'At or after since, newest first.' );
		$this->assertSame( 3, $r->get_data()['meta']['total'] );
		$this->assertCount( 4, $this->get( '/notifications' )->get_data()['data'], 'Without since nothing changes.' );
	}

	public function test_notifications_invalid_since_is_a_400(): void {
		wp_set_current_user( $this->member );
		$r = $this->get( '/notifications', array( 'since' => 'not-a-time' ) );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'rest_invalid_param', $r->get_data()['code'] );
	}

	public function test_since_takes_only_strict_iso_8601(): void {
		wp_set_current_user( $this->member );
		// strtotime() reads all of these; the contract is ISO-8601 with a zone, so each is a 400.
		foreach ( array( 'yesterday', 'next monday', '2026-12-21', '2026-12-21 04:30:36', '2026-12-21T04:30:36', '1797837709' ) as $bad ) {
			$r = $this->get( '/notifications', array( 'since' => $bad ) );
			$this->assertSame( 400, $r->get_status(), "since={$bad} must be refused." );
			$f = $this->get( '/feed', array( 'sort' => 'new', 'since' => $bad ) );
			$this->assertSame( 400, $f->get_status(), "feed since={$bad} must be refused." );
		}
		foreach ( array( '2026-12-21T04:30:36Z', '2026-12-21T04:30:36.123Z', '2026-12-21T10:00:36+05:30' ) as $good ) {
			$this->assertSame( 200, $this->get( '/notifications', array( 'since' => $good ) )->get_status(), "since={$good} is valid." );
		}
	}

	public function test_feed_since_with_sort_new_returns_only_newer_topics_and_other_sorts_refuse_it(): void {
		// Past times only: the hot score cannot rank a topic dated in the future.
		$this->topic_at( gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) );
		$newer = $this->topic_at( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$since = gmdate( 'Y-m-d\TH:i:s\Z', time() - DAY_IN_SECONDS );
		wp_set_current_user( $this->member );

		$r = $this->get(
			'/feed',
			array(
				'sort'  => 'new',
				'since' => $since,
			)
		);
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( $newer ), array_map( 'intval', wp_list_pluck( $r->get_data()['data'], 'id' ) ) );

		$hot = $this->get( '/feed', array( 'since' => $since ) );
		$this->assertSame( 400, $hot->get_status(), 'Hot is offset-ordered: since is refused, not ignored.' );
		$this->assertSame( 'rest_invalid_param', $hot->get_data()['code'] );
	}

	public function test_app_counts_answers_unread_notifications_and_null_messages_through_the_filter(): void {
		$this->notify_at( '2026-12-21 05:00:00' );
		$this->notify_at( '2026-12-21 06:00:00' );
		Notification::bust_user_cache( $this->member );

		$guest = $this->get( '/app/counts' );
		$this->assertSame( 401, $guest->get_status() );

		wp_set_current_user( $this->member );
		$no_messaging = static function ( $counts ) {
			$counts['messages'] = null;
			return $counts;
		};
		add_filter( 'jetonomy_app_counts', $no_messaging, 99 );
		$r = $this->get( '/app/counts' );
		remove_filter( 'jetonomy_app_counts', $no_messaging, 99 );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame(
			array(
				'notifications' => 2,
				'messages'      => null,
			),
			$r->get_data()
		);

		$seen    = array();
		$filling = static function ( $counts, $user_id ) use ( &$seen ) {
			$seen               = array( $counts['notifications'], $user_id );
			$counts['messages'] = 5;
			return $counts;
		};
		add_filter( 'jetonomy_app_counts', $filling, 100, 2 );
		$filled = $this->get( '/app/counts' )->get_data();
		remove_filter( 'jetonomy_app_counts', $filling, 100 );
		$this->assertSame( 5, $filled['messages'] );
		$this->assertSame( array( 2, $this->member ), $seen );
	}

	public function test_app_counts_is_refused_while_the_app_is_off(): void {
		wp_set_current_user( $this->member );
		add_filter( 'jetonomy_app_enabled', '__return_false', 99 );
		$r = $this->get( '/app/counts' );
		remove_filter( 'jetonomy_app_enabled', '__return_false', 99 );
		$this->assertSame( 403, $r->get_status() );
		$this->assertSame( 'jetonomy_app_disabled', $r->get_data()['code'] );
	}
}
