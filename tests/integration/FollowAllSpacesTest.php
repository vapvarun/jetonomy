<?php
/**
 * "Follow all spaces": one member follows every space they can read, as a bounded Queue cursor job
 * (Basecamp 10435757215, owner decision D17). Follows only, no notifications, never a private space the
 * member cannot read, and every door (REST, CLI, admin row action) starts the same job.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Follow_All_Spaces;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\Subscription;

class FollowAllSpacesTest extends WP_UnitTestCase {

	private int $member;
	private int $cat_a;
	private int $cat_b;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->cat_a  = (int) Category::create(
			array(
				'name' => 'A',
				'slug' => 'fa-a-' . uniqid(),
			)
		);
		$this->cat_b  = (int) Category::create(
			array(
				'name' => 'B',
				'slug' => 'fa-b-' . uniqid(),
			)
		);
	}

	private function space( int $cat, string $visibility = 'public', string $status = 'active' ): int {
		$id = (int) Space::create(
			array(
				'title'       => 'Follow ' . uniqid(),
				'slug'        => 'follow-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => $visibility,
				'author_id'   => 1,
			)
		);
		if ( 'active' !== $status ) {
			Space::update( $id, array( 'status' => $status ) );
		}
		return $id;
	}

	private function followed(): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( $wpdb->prepare( 'SELECT object_id FROM ' . \Jetonomy\table( 'subscriptions' ) . " WHERE user_id = %d AND object_type = 'space' ORDER BY object_id", $this->member ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/** Run the job to completion the way Action Scheduler would, slice by slice. */
	private function run_job( int $category = 0 ): int {
		$slices = 0;
		$after  = 0;
		do {
			$slice = Follow_All_Spaces::follow_slice( $this->member, $after, $category );
			$after = (int) $slice['next'];
			++$slices;
		} while ( null !== $slice['next'] );
		return $slices;
	}

	public function test_follows_every_readable_space_and_only_those(): void {
		$public   = $this->space( $this->cat_a );
		$other    = $this->space( $this->cat_b );
		$hidden   = $this->space( $this->cat_a, 'hidden' );
		$archived = $this->space( $this->cat_a, 'public', 'archived' );

		$this->run_job();

		$followed = $this->followed();
		$this->assertContains( $public, $followed );
		$this->assertContains( $other, $followed );
		$this->assertNotContains( $hidden, $followed, 'a hidden space the member is not in stays unfollowed' );
		$this->assertNotContains( $archived, $followed, 'an archived space is not followed' );
	}

	public function test_category_limit_follows_only_that_category(): void {
		$in  = $this->space( $this->cat_a );
		$out = $this->space( $this->cat_b );

		$this->run_job( $this->cat_a );

		$this->assertContains( $in, $this->followed() );
		$this->assertNotContains( $out, $this->followed() );
	}

	public function test_existing_follows_are_untouched_and_a_rerun_adds_nothing(): void {
		$space = $this->space( $this->cat_a );
		Subscription::subscribe( $this->member, 'space', $space, 'web' );
		$before = Subscription::find_for( $this->member, 'space', $space );

		$this->run_job();
		$this->run_job();

		$after = Subscription::find_for( $this->member, 'space', $space );
		$this->assertSame( (int) $before->id, (int) $after->id, 'the existing row is not replaced' );
		$this->assertSame( 'web', (string) $after->notify_via );
		$this->assertCount( 1, array_keys( $this->followed(), $space, true ) );
	}

	public function test_sends_no_notification(): void {
		$this->space( $this->cat_a );
		global $wpdb;
		$table  = \Jetonomy\table( 'notifications' );
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$this->run_job();

		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_walks_by_cursor_in_bounded_slices(): void {
		$ids = array();
		for ( $i = 0; $i < 205; $i++ ) {
			$ids[] = $this->space( $this->cat_a );
		}

		$first = Follow_All_Spaces::follow_slice( $this->member, 0, 0, false );
		$this->assertCount( 200, $first['ids'], 'a slice is bounded' );
		$this->assertNotNull( $first['next'], 'a full slice names the cursor for the next' );
		$this->assertSame( array(), $this->followed(), 'a dry run writes nothing' );

		$this->assertSame( 2, $this->run_job() );
		$this->assertEmpty( array_diff( $ids, $this->followed() ) );
	}

	public function test_start_queues_once_and_refuses_an_unknown_member(): void {
		$this->assertTrue( Follow_All_Spaces::start( $this->member ) );
		$this->assertTrue( Follow_All_Spaces::start( $this->member ), 'a second click does not queue a second copy' );
		$this->assertFalse( Follow_All_Spaces::start( 99999999 ) );
		$this->assertFalse( Follow_All_Spaces::start( 0 ) );
	}

	public function test_rest_route_answers_202_for_a_member_and_refuses_a_guest_or_unknown_category(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( 0 );
		$guest = $wp_rest_server->dispatch( new WP_REST_Request( 'POST', '/jetonomy/v1/subscriptions/follow-all-spaces' ) );
		$this->assertContains( $guest->get_status(), array( 401, 403 ) );

		wp_set_current_user( $this->member );
		$bad = new WP_REST_Request( 'POST', '/jetonomy/v1/subscriptions/follow-all-spaces' );
		$bad->set_param( 'category_id', 987654 );
		$this->assertSame( 404, $wp_rest_server->dispatch( $bad )->get_status() );

		$ok = $wp_rest_server->dispatch( new WP_REST_Request( 'POST', '/jetonomy/v1/subscriptions/follow-all-spaces' ) );
		$this->assertSame( 202, $ok->get_status() );
		$this->assertTrue( $ok->get_data()['queued'] );
		$wp_rest_server = null;
	}

	public function test_job_hook_is_listened_to_and_cancelled_on_deactivation(): void {
		$this->assertNotFalse( has_action( Follow_All_Spaces::BATCH_HOOK ) );
		$source = (string) file_get_contents( JETONOMY_DIR . 'includes/class-cron.php' );
		$this->assertStringContainsString( 'Follow_All_Spaces::BATCH_HOOK', $source );
	}
}
