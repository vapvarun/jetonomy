<?php
/**
 * Day keys and day bounds follow display_timezone(), not UTC and not the server clock.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use Jetonomy\Models\ActivityLog;
use function Jetonomy\date_label;
use function Jetonomy\day_bounds_utc;
use function Jetonomy\display_time_sql;

defined( 'ABSPATH' ) || exit;

class DisplayTimeDayBoundsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_a_day_starts_at_the_display_timezone_midnight(): void {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		// The 5th in Kolkata runs 04 Nov 18:30 UTC to 05 Nov 18:29:59 UTC.
		$this->assertSame( array( '2026-11-04 18:30:00', '2026-11-05 18:29:59' ), day_bounds_utc( '2026-11-05' ) );
	}

	public function test_a_dst_zone_has_a_23_hour_day_on_the_spring_forward_date(): void {
		update_option( 'timezone_string', 'America/New_York' );
		// 2026-03-08: clocks jump at 02:00, so the day is 23 hours long (05:00 UTC to 03:59:59 UTC next day).
		$this->assertSame( array( '2026-03-08 05:00:00', '2026-03-09 03:59:59' ), day_bounds_utc( '2026-03-08' ) );
		// A day after the change uses EDT (UTC-4).
		$this->assertSame( '2026-03-09 04:00:00', day_bounds_utc( '2026-03-09' )[0] );
	}

	/** @covers-existing */
	public function test_a_day_key_is_the_display_day_not_the_utc_day(): void {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$late_utc = strtotime( '2026-11-04 20:00:00 UTC' ); // 01:30 on the 5th in Kolkata.
		$this->assertSame( '2026-11-05', date_label( $late_utc, '', 'Y-m-d' ) );
		$this->assertSame( '2026-11-04', gmdate( 'Y-m-d', $late_utc ), 'The UTC day differs, which is the bug current_time() hid.' );
	}

	public function test_the_report_sql_buckets_by_display_day(): void {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$this->assertSame( 'DATE(DATE_ADD(created_at, INTERVAL 19800 SECOND))', display_time_sql( 'created_at' ) );
		update_option( 'timezone_string', 'UTC' );
		$this->assertSame( 'DATE(created_at)', display_time_sql( 'created_at' ) );
	}

	public function test_an_unreadable_day_matches_nothing_instead_of_fataling(): void {
		$this->assertSame( '1970-01-01 00:00:00', day_bounds_utc( 'not a day' )[1] );
	}

	public function test_the_activity_filter_uses_the_display_day(): void {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		[ , $args ] = ( new \ReflectionMethod( ActivityLog::class, 'filter_where' ) )->invoke(
			null,
			array(
				'user_id'   => 0,
				'action'    => '',
				'date_from' => '2026-11-05',
				'date_to'   => '2026-11-05',
			)
		);
		$this->assertSame( array( '2026-11-04 18:30:00', '2026-11-05 18:29:59' ), $args );
	}
}
