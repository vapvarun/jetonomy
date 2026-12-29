<?php
/**
 * "Delete my account" (Account Deletion Standard, owner 2026-12-28): confirm, a paused wait with Cancel, then
 * Jetonomy's own delete job removes everything the member posted, a small page per job, and the account.
 * Also the clean-up when anyone else deletes the account.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Permissions\Permission_Engine;
use Jetonomy\Privacy;
use Jetonomy\Queue;

use function Jetonomy\table;

class AccountDeletionWaitTest extends WP_UnitTestCase {

	private int $space;
	private int $member;
	private int $other_topic;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		delete_option( 'jetonomy_settings' ); // Owner setting off: only the member's own request deletes content.
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'jetonomy_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->space       = (int) Space::create(
			array(
				'title'      => 'Wait ' . wp_rand( 1000, 9999 ),
				'visibility' => 'public',
				'type'       => 'forum',
			)
		);
		$this->member      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other_topic = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => self::factory()->user->create(),
				'title'     => 'Someone else',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
	}

	/**
	 * Give the member 5,140 rows across five tables: 40 topics, 600 replies, 1,500 votes, 2,000 notifications and
	 * 1,000 activity rows (raw inserts where a model would only slow the seeding).
	 *
	 * @return int Rows the member has (topic creation may log an activity row of its own).
	 */
	private function seed( int $uid ): int {
		global $wpdb;
		for ( $i = 1; $i <= 40; $i++ ) {
			Post::create(
				array(
					'space_id'  => $this->space,
					'author_id' => $uid,
					'title'     => "Topic {$i}",
					'content'   => 'x',
					'status'    => 'publish',
				)
			);
		}
		$now   = gmdate( 'Y-m-d H:i:s' );
		$topic = $this->other_topic;
		$rows  = array(
			'replies'       => array( 600, static fn( int $i ): string => $wpdb->prepare( '(%d,%d,%s,%s,%s)', $topic, $uid, "r{$i}", "r{$i}", $now ) ),
			'votes'         => array( 1500, static fn( int $i ): string => $wpdb->prepare( "(%d,'post',%d,1,%s)", $uid, 100000 + $i, $now ) ),
			'notifications' => array( 2000, static fn( int $i ): string => $wpdb->prepare( "(%d,'reply',%d,%s)", $uid, 300000 + $i, $now ) ),
			'activity_log'  => array( 1000, static fn( int $i ): string => $wpdb->prepare( "(%d,'reply','reply',%d,%s)", $uid, 200000 + $i, $now ) ),
		);
		$cols = array(
			'replies'       => '(post_id,author_id,content,content_plain,created_at)',
			'votes'         => '(user_id,object_type,object_id,value,created_at)',
			'notifications' => '(user_id,type,object_id,created_at)',
			'activity_log'  => '(user_id,action,object_type,object_id,created_at)',
		);
		foreach ( $rows as $key => [ $count, $row ] ) {
			foreach ( array_chunk( range( 1, $count ), 500 ) as $chunk ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'INSERT INTO ' . table( $key ) . " {$cols[ $key ]} VALUES " . implode( ',', array_map( $row, $chunk ) ) );
			}
		}
		$seeded = $this->rows( $uid );
		$this->assertGreaterThanOrEqual( 5140, $seeded );
		return $seeded;
	}

	/** The member's rows left in the seeded tables. */
	private function rows( int $uid ): int {
		global $wpdb;
		$n = 0;
		foreach ( array( 'posts' => 'author_id', 'replies' => 'author_id', 'votes' => 'user_id', 'notifications' => 'user_id', 'activity_log' => 'user_id' ) as $t => $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$n += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . table( $t ) . " WHERE {$col} = %d", $uid ) );
		}
		return $n;
	}

	/** Pending delete jobs for this member (any arguments). */
	private function pending( int $uid ): int {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => Privacy::ERASE_HOOK,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 50,
			)
		);
		return count( array_filter( $ids, static fn( $a ) => (int) ( $a->get_args()[0] ?? 0 ) === $uid ) );
	}

	/** Run the member's one pending job, as Action Scheduler would. */
	private function step( int $uid ): void {
		$this->assertSame( 1, $this->pending( $uid ), 'exactly one job waits for the member' );
		$args = array( $uid, get_current_blog_id() );
		Queue::cancel( Privacy::ERASE_HOOK, $args );
		do_action( Privacy::ERASE_HOOK, $uid, get_current_blog_id() );
	}

	/** The member asks from the app and opens the email link. */
	private function request_and_confirm( int $uid ): int {
		$filed = Privacy::request_account_deletion( get_userdata( $uid ) );
		$this->assertSame( 'pending', $filed['status'] );
		$this->assertSame( 0, $this->pending( $uid ), 'nothing is queued before the member confirms' );
		wp_set_current_user( $uid ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		return (int) $filed['request_id'];
	}

	private function rest( string $method, string $route, int $as, array $params = array() ): \WP_REST_Response {
		wp_set_current_user( $as );
		$request = new \WP_REST_Request( $method, '/jetonomy/v1' . $route );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		$response = rest_do_request( $request );
		wp_set_current_user( 0 );
		return $response;
	}

	public function test_confirmed_member_is_paused_then_deleted_in_resumable_steps(): void {
		$uid   = $this->member;
		$total = $this->seed( $uid );
		$topic = (int) Post::ids_by_author( $uid, 1, true )[0];
		$rid   = $this->request_and_confirm( $uid );

		// Paused for the wait: status, refused writes, hidden content and profile; nothing deleted.
		$status = Privacy::deletion_status( $uid );
		$this->assertSame( 'scheduled', $status['status'] );
		$this->assertTrue( $status['can_cancel'] );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $status['delete_after'], 5 );
		$this->assertSame( 'jetonomy_account_paused', $this->rest( 'POST', "/posts/{$this->other_topic}/vote", $uid, array( 'value' => 1 ) )->get_data()['code'] ?? '' );
		$this->assertSame( 404, $this->rest( 'GET', "/users/{$uid}", 0 )->get_status(), 'profile hidden from guests' );
		$this->assertFalse( Permission_Engine::can_read_post( 0, Post::find( $topic ) ), 'topic hidden from guests' );
		$this->assertTrue( Permission_Engine::can_read_post( $uid, Post::find( $topic ) ), 'the member still sees their own' );
		$this->assertSame( 200, $this->rest( 'GET', '/account/delete', $uid )->get_status() );

		// A job that runs early deletes nothing and waits again.
		$this->step( $uid );
		$this->assertSame( $total, $this->rows( $uid ), 'nothing is deleted before the wait' );
		$this->assertSame( 1, $this->pending( $uid ) );

		// The wait is over. One page per job, each queuing the next; page 3 is killed midway.
		update_user_option( $uid, Privacy::PAUSE_OPTION, time() - 1 );
		$kill = static function ( $work, $u, $batch, $page ) {
			if ( 3 === (int) $page ) {
				throw new \RuntimeException( 'killed' );
			}
			return $work;
		};
		add_filter( 'jetonomy_erase_user_pass', $kill, 10, 4 );
		$left  = $total;
		$steps = 0;
		while ( $this->pending( $uid ) && $steps < 200 ) {
			$before = $this->rows( $uid );
			try {
				$this->step( $uid );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'killed', $e->getMessage() );
				remove_filter( 'jetonomy_erase_user_pass', $kill, 10 );
				$this->assertSame( 1, $this->pending( $uid ), 'the killed page left its retry queued' );
				$next = as_next_scheduled_action( Privacy::ERASE_HOOK, array( $uid, get_current_blog_id() ) );
				$this->assertGreaterThanOrEqual( time() + 290, $next, 'the retry waits, it does not run at once' );
			}
			$this->assertLessThanOrEqual( $before, $this->rows( $uid ) );
			$this->assertGreaterThanOrEqual( $before - 500, $this->rows( $uid ), 'a page clears at most 100 rows per table' );
			$left = $this->rows( $uid );
			++$steps;
		}
		$this->assertGreaterThan( 20, $steps, 'deleted over many small jobs' );
		$this->assertSame( 0, $left, 'every row is gone' );
		$this->assertSame( 0, $this->pending( $uid ), 'nothing left queued' );
		clean_user_cache( $uid );
		$this->assertFalse( get_userdata( $uid ), 'the account is gone' );
		$this->assertSame( 'request-completed', get_post_status( $rid ) );
		$this->assertFalse( get_option( 'jetonomy_erase_' . $uid ) );
	}

	public function test_cancel_restores_the_account_and_stops_the_job(): void {
		$uid   = $this->member;
		$total = $this->seed( $uid );
		$topic = (int) Post::ids_by_author( $uid, 1, true )[0];
		$rid   = $this->request_and_confirm( $uid );
		$this->assertTrue( Privacy::is_paused( $uid ) );

		$response = $this->rest( 'POST', '/account/delete/cancel', $uid );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'none', $response->get_data()['status'] );

		$this->assertFalse( Privacy::is_paused( $uid ) );
		$this->assertSame( 0, $this->pending( $uid ), 'the job is gone' );
		$this->assertNull( get_post( $rid ), 'the request is withdrawn' );
		$this->assertSame( $total, $this->rows( $uid ), 'nothing was deleted' );
		$this->assertTrue( Permission_Engine::can_read_post( 0, Post::find( $topic ) ) );
		$this->assertSame( 200, $this->rest( 'GET', "/users/{$uid}", 0 )->get_status() );
		$this->assertNotSame( 'jetonomy_account_paused', $this->rest( 'POST', "/posts/{$this->other_topic}/vote", $uid, array( 'value' => 1 ) )->get_data()['code'] ?? '' );
		$this->assertSame( 409, $this->rest( 'POST', '/account/delete/cancel', $uid )->get_status(), 'nothing left to cancel' );
	}

	public function test_deleting_the_user_from_wp_admin_clears_jetonomy_data_in_steps(): void {
		$uid = $this->member;
		$this->seed( $uid );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );

		$steps = 0;
		while ( $this->pending( $uid ) && $steps < 200 ) {
			$this->step( $uid );
			++$steps;
		}
		$this->assertGreaterThan( 15, $steps, 'in small jobs, not one request' );
		global $wpdb;
		foreach ( array( 'votes', 'notifications', 'activity_log' ) as $t ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . table( $t ) . ' WHERE user_id = %d', $uid ) ), $t );
		}
		$this->assertSame( array(), Post::ids_by_author( $uid, 0, true ), 'topics follow the owner setting: kept, anonymised' );
	}

	public function test_nothing_is_queued_for_a_user_with_no_jetonomy_data(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$uid = self::factory()->user->create();
		wp_delete_user( $uid );
		$this->assertSame( 0, $this->pending( $uid ) );
	}

	public function test_deleting_a_paused_member_from_wp_admin_runs_their_deletion_now(): void {
		$uid   = $this->member;
		$topic = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $uid,
				'title'     => 'Mine',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$rid   = $this->request_and_confirm( $uid );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );

		$this->assertLessThanOrEqual( time(), as_next_scheduled_action( Privacy::ERASE_HOOK, array( $uid, get_current_blog_id() ) ), 'brought forward' );
		while ( $this->pending( $uid ) ) {
			$this->step( $uid );
		}
		$this->assertNull( Post::find( $topic ), 'their own request: deleted, not anonymised' );
		$this->assertSame( 'request-completed', get_post_status( $rid ) );
	}

	public function test_administrators_and_owner_filed_requests_are_never_paused(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$req   = wp_create_user_request( get_userdata( $admin )->user_email, 'remove_personal_data', array( Privacy::APP_DELETE_FLAG => true ) );
		wp_set_current_user( $admin ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $req );
		$this->assertFalse( Privacy::is_paused( $admin ) );
		$this->assertSame( 0, $this->pending( $admin ) );

		$owner_filed = wp_create_user_request( get_userdata( $this->member )->user_email, 'remove_personal_data' );
		do_action( 'user_request_action_confirmed', $owner_filed );
		$this->assertFalse( Privacy::is_paused( $this->member ) );
		$this->assertSame( 0, $this->pending( $this->member ) );
		$this->assertSame( 'request-confirmed', get_post_status( $owner_filed ), 'left to the site owner' );
	}
}
