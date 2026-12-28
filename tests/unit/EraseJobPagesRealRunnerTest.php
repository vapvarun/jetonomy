<?php
/**
 * The delete job runs one page per run and queues the next from inside its own run. Action Scheduler's real store
 * refuses a unique insert while the same job RUNS, so a test double that ignores uniqueness cannot prove the job
 * reaches page 2. This drives the real runner (in-progress first, then execute) until the job stops.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use Jetonomy\DB\Schema;
use Jetonomy\Privacy;
use Jetonomy\Queue;
use WP_UnitTestCase;
use function Jetonomy\table;

class EraseJobPagesRealRunnerTest extends WP_UnitTestCase {

	public function test_a_member_with_many_pages_of_rows_is_erased_to_the_end(): void {
		$this->assertTrue( Queue::has_as(), 'Action Scheduler must be loaded for this test' );
		Schema::create_tables();
		global $wpdb;
		add_filter( 'jetonomy_account_delete_gap', '__return_zero' );
		add_filter( 'jetonomy_account_delete_batch', static fn() => 2 );

		$uid = self::factory()->user->create();
		for ( $i = 0; $i < 7; $i++ ) {
			$wpdb->insert( table( 'notifications' ), array( 'user_id' => $uid, 'type' => 'qa', 'created_at' => '2026-12-29 00:00:00' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );

		$args = array( $uid, get_current_blog_id() );
		$runs = 0;
		while ( $runs < 30 ) {
			$ids = as_get_scheduled_actions(
				array(
					'hook'     => Privacy::ERASE_HOOK,
					'args'     => $args,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 5,
				),
				'ids'
			);
			if ( ! $ids ) {
				break;
			}
			\ActionScheduler::runner()->process_action( (int) reset( $ids ), 'WP Cron' );
			++$runs;
		}

		$this->assertGreaterThan( 2, $runs, 'more than one page ran' );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . table( 'notifications' ) . ' WHERE user_id = %d', $uid ) ), 'every page was erased' );
		$this->assertFalse( get_option( 'jetonomy_erase_' . $uid ), 'the job state is removed when it ends' );
		$this->assertFalse( as_has_scheduled_action( Privacy::ERASE_HOOK, $args ), 'nothing left pending' );
	}
}
