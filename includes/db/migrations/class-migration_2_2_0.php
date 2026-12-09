<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName
/**
 * Step 2.2.0: answers to a private reply become private (queued, see Private_Reply_Backfill).
 *
 * @package Jetonomy
 */

namespace Jetonomy\DB\Migrations;

defined( 'ABSPATH' ) || exit;

class Migration_2_2_0 {

	public function up(): void {
		\Jetonomy\Private_Reply_Backfill::mark_pending();
	}
}
