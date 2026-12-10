<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName
/**
 * Step 2.2.0: answers to a private reply become private (queued, see Private_Reply_Backfill),
 * and jt_subscriptions.object_type accepts 'category' (a category follow is one row; its spaces are derived).
 *
 * @package Jetonomy
 */

namespace Jetonomy\DB\Migrations;

defined( 'ABSPATH' ) || exit;

class Migration_2_2_0 {

	public function up(): void {
		\Jetonomy\Private_Reply_Backfill::mark_pending();
		$this->allow_category_follows();
	}

	/**
	 * Extend the object_type ENUM, once (same guard as Migration_1_2_3).
	 */
	private function allow_category_follows(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'jt_subscriptions';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$column_type = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
				DB_NAME,
				$table,
				'object_type'
			)
		);

		if ( is_string( $column_type ) && false === strpos( $column_type, "'category'" ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} MODIFY COLUMN object_type ENUM('space','post','category') NOT NULL DEFAULT 'space'" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
}
