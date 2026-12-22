<?php
/**
 * One-time read for the 2.2.2 BuddyPress member backfill: the groups already paired with a space.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Pages through BuddyPress's group meta for linked groups, oldest group first.
 *
 * BuddyPress owns the table and its API cannot list "groups with this meta key after id N", so this backfill keeps
 * its own query, as the data-layer rule allows for one-time repair code ({@see Space_Backfill} and the others).
 */
class BP_Pairs_Backfill {

	/**
	 * Paired groups after a group id.
	 *
	 * @param string $meta_key Group meta key that holds the linked space id.
	 * @param int    $after    Last group id handled (0 to start).
	 * @param int    $limit    Page size.
	 * @return object[] Rows with group_id and meta_value (the space id).
	 */
	public static function page( string $meta_key, int $after, int $limit ): array {
		global $wpdb;
		$table = buddypress()->groups->table_name_groupmeta;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- BuddyPress's own group meta table, read once per page.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from BuddyPress.
				"SELECT group_id, meta_value FROM {$table} WHERE meta_key = %s AND meta_value != '' AND group_id > %d ORDER BY group_id ASC LIMIT %d",
				$meta_key,
				max( 0, $after ),
				$limit
			)
		);
		return (array) $rows;
	}
}
