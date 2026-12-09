<?php
/**
 * Free's demo seeder names no Pro table: Pro seeds and cleans its own rows through the jetonomy_demo_* hooks.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;

defined( 'ABSPATH' ) || exit;

class DemoSeederNamesNoProTableTest extends WP_UnitTestCase {

	public function test_free_seeder_source_has_no_pro_table_name(): void {
		$src = (string) file_get_contents( JETONOMY_DIR . 'includes/admin/ajax/class-demo-seeder.php' );
		$this->assertSame( 0, preg_match( '/jt_pro_|JETONOMY_PRO_VERSION/', $src ), 'Pro tables belong to Pro\'s own demo seeder.' );
	}

	public function test_hooks_are_fired_so_an_extension_can_seed(): void {
		$src = (string) file_get_contents( JETONOMY_DIR . 'includes/admin/ajax/class-demo-seeder.php' );
		foreach ( array( 'jetonomy_demo_seed_extra', 'jetonomy_demo_cleanup', 'jetonomy_demo_reset_tables' ) as $hook ) {
			$this->assertStringContainsString( "'{$hook}'", $src );
		}
	}
}
