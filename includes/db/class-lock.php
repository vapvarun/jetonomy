<?php
/**
 * Named database lock (MySQL GET_LOCK) behind \Jetonomy\with_lock().
 *
 * Kept in the data layer so the one lock query lives here and nowhere else.
 * The ceiling is documented on with_lock(): a lock is per database connection,
 * so it does not serialise across a ProxySQL / HyperDB read-write split.
 *
 * @package Jetonomy
 */

namespace Jetonomy\DB;

defined( 'ABSPATH' ) || exit;

class Lock {

	/**
	 * Run `$fn` while holding the named lock; the lock is always released.
	 *
	 * @param string   $name Short lock name.
	 * @param callable $fn   Work to run.
	 * @param int      $wait Seconds to wait before running un-serialised.
	 * @return mixed Whatever `$fn` returns.
	 */
	public static function run( string $name, callable $fn, int $wait ) {
		global $wpdb;
		$lock = 'jt_' . md5( $wpdb->prefix . $name );
		$held = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			return $fn();
		} finally {
			if ( $held ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}
	}
}
