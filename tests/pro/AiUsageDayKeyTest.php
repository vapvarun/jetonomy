<?php
/**
 * AI usage is bucketed by the display timezone's day, the same day every other screen shows.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use Jetonomy_Pro\Extensions\Ai\Usage_Tracker;

class AiUsageDayKeyTest extends WP_UnitTestCase {

	public function test_usage_is_recorded_and_read_on_the_display_timezone_day(): void {
		global $wpdb;
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-usage-tracker.php';

		// One of these two zones is always on a different calendar day from UTC, and neither is the site zone (UTC).
		$utc_day = gmdate( 'Y-m-d' );
		$zone    = new \DateTimeZone( 'Pacific/Kiritimati' ); // UTC+14.
		if ( ( new \DateTimeImmutable( 'now', $zone ) )->format( 'Y-m-d' ) === $utc_day ) {
			$zone = new \DateTimeZone( 'Pacific/Pago_Pago' ); // UTC-11.
		}
		add_filter( 'jetonomy_display_timezone', static fn() => $zone );
		$display_day = ( new \DateTimeImmutable( 'now', $zone ) )->format( 'Y-m-d' );
		$this->assertNotSame( $utc_day, $display_day, 'Test setup: the zones must differ by a day.' );

		$table = \Jetonomy_Pro\table( 'ai_usage' );
		$wpdb->delete( $table, array( 'provider' => 'day-key-test' ) );
		$tracker = new Usage_Tracker( array() );
		$tracker->record(
			'summary',
			array(
				'provider'   => 'day-key-test',
				'model'      => 'm',
				'usage'      => array(
					'prompt_tokens'     => 10,
					'completion_tokens' => 10,
				),
				'latency_ms' => 5,
			)
		);

		$day = $wpdb->get_var( $wpdb->prepare( "SELECT date FROM {$table} WHERE provider = %s", 'day-key-test' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->delete( $table, array( 'provider' => 'day-key-test' ) );
		$wpdb->delete( \Jetonomy_Pro\table( 'ai_log' ), array( 'provider' => 'day-key-test' ) );

		$this->assertSame( $display_day, $day );
	}
}
