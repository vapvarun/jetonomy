<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName
/**
 * Step 2.2.2.2: a forum created with a private or hidden BuddyPress group, but left public, follows the group's privacy
 * again (queued; Integrations\BuddyPress::restore_forum_privacy). A site without BuddyPress runs a job with no listener,
 * which does nothing.
 *
 * @package Jetonomy
 */

namespace Jetonomy\DB\Migrations;

defined( 'ABSPATH' ) || exit;

class Migration_2_2_2_2 {

	public function up(): void {
		\Jetonomy\Queue::async_once( 'jetonomy_bp_restore_forum_privacy', array( 0 ) );
	}
}
