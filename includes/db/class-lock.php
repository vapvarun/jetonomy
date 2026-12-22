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

	/**
	 * Run `$fn` only if the named lock is free right now; otherwise return `$busy()`.
	 *
	 * For work that must never run twice at once (an idempotent create), where
	 * running un-serialised, as run() does on timeout, would defeat the point.
	 *
	 * @param string   $name Short lock name.
	 * @param callable $fn   Work to run while holding the lock.
	 * @param callable $busy Called instead when another request holds the lock.
	 * @return mixed Whatever `$fn` or `$busy` returns.
	 */
	public static function try_run( string $name, callable $fn, callable $busy ) {
		global $wpdb;
		$lock = 'jt_' . md5( $wpdb->prefix . $name );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// '0': another request holds it. NULL: the server refused named locks (some clusters and proxies do); then
		// run unlocked, as run() does, rather than refuse the work forever.
		if ( '0' === (string) $got ) {
			return $busy();
		}
		$held = 1 === (int) $got;
		try {
			return $fn();
		} finally {
			if ( $held ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}
	}
}
