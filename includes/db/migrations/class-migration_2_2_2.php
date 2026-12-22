<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName
/**
 * Step 2.2.2: BuddyPress groups paired before linking added the group's members get those members once
 * (queued; Integrations\BuddyPress::backfill_existing_pairs, add-only). A site without BuddyPress runs a job with no
 * listener, which does nothing.
 *
 * @package Jetonomy
 */

namespace Jetonomy\DB\Migrations;

defined( 'ABSPATH' ) || exit;

class Migration_2_2_2 {

	public function up(): void {
		\Jetonomy\Queue::async_once( 'jetonomy_bp_backfill_pairs', array( 0 ) );
	}
}
