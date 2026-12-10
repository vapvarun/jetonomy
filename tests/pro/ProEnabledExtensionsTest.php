<?php
/**
 * Pro answers Free's enabled-extensions filter from its own option.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use function Jetonomy\enabled_extensions;

defined( 'ABSPATH' ) || exit;

class ProEnabledExtensionsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_enabled_extensions' );
		delete_option( 'jetonomy_pro_extensions' );
		parent::tear_down();
	}

	public function test_pro_answers_the_filter_from_its_option(): void {
		if ( ! class_exists( '\Jetonomy_Pro\Extension' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not loaded.' );
		}
		add_filter( 'jetonomy_enabled_extensions', array( '\Jetonomy_Pro\Extension', 'enabled_ids' ) );
		update_option( 'jetonomy_pro_extensions', array( 'polls', '' ) );
		$this->assertSame( array( 'polls' ), enabled_extensions() );
	}
}
