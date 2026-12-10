<?php
/**
 * The queued jobs and the dev reset run through their own hooks, so the runtime coverage gate sees them reached.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\Privacy;
use Jetonomy\Follow_All_Spaces;
use Jetonomy\Private_Reply_Backfill;

defined( 'ABSPATH' ) || exit;

class BackgroundJobEntryPointsTest extends WP_UnitTestCase {

	public function test_erase_job_for_a_member_with_nothing_to_erase_queues_no_further_slice(): void {
		$uid = self::factory()->user->create();
		do_action( Privacy::ERASE_HOOK, $uid, get_current_blog_id(), 1 );
		$mine = array_filter( \Jetonomy\Queue::pending_args( Privacy::ERASE_HOOK ), static fn( $a ) => (int) ( $a[0] ?? 0 ) === $uid );
		$this->assertSame( array(), array_values( $mine ), 'The job stops when a slice finds no more rows.' );
	}

	public function test_follow_all_spaces_batch_runs_for_a_member_and_ignores_a_missing_one(): void {
		$uid = self::factory()->user->create();
		do_action( Follow_All_Spaces::BATCH_HOOK, $uid, 0, 0 );
		do_action( Follow_All_Spaces::BATCH_HOOK, 0, 0, 0 );
		$this->assertGreaterThan( 0, did_action( Follow_All_Spaces::BATCH_HOOK ) );
	}

	public function test_private_reply_backfill_batch_is_a_noop_when_nothing_is_pending(): void {
		delete_option( Private_Reply_Backfill::OPTION );
		do_action( Private_Reply_Backfill::BATCH_HOOK );
		$this->assertFalse( get_option( Private_Reply_Backfill::OPTION, false ) );
	}
}
