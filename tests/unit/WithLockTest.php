<?php
/**
 * \Jetonomy\with_lock(): runs the work, returns its value, and always releases the lock.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use function Jetonomy\with_lock;

defined( 'ABSPATH' ) || exit;

class WithLockTest extends WP_UnitTestCase {

	public function test_returns_the_callback_value(): void {
		$this->assertSame( 42, with_lock( 't', static fn() => 42 ) );
	}

	public function test_lock_is_released_after_a_throw(): void {
		global $wpdb;
		try {
			with_lock(
				't2',
				static function () {
					throw new \RuntimeException( 'x' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$name = 'jt_' . md5( $wpdb->prefix . 't2' );
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) ), 'The lock is free again.' );
	}

	public function test_lock_is_held_while_the_callback_runs(): void {
		global $wpdb;
		$name = 'jt_' . md5( $wpdb->prefix . 't3' );
		$held = with_lock( 't3', fn() => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) ) );
		$this->assertSame( '0', $held );
	}
}
