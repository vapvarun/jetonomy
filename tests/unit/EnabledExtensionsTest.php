<?php
/**
 * Free reads which Pro extensions are on through one filter, never Pro's option.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use function Jetonomy\enabled_extensions;

defined( 'ABSPATH' ) || exit;

class EnabledExtensionsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_enabled_extensions' );
		delete_option( 'jetonomy_pro_extensions' );
		parent::tear_down();
	}

	public function test_the_filter_is_the_only_source(): void {
		remove_all_filters( 'jetonomy_enabled_extensions' );
		update_option( 'jetonomy_pro_extensions', array( 'polls' ) );
		$this->assertSame( array(), enabled_extensions(), 'The option alone says nothing: only Pro answers the filter.' );

		add_filter( 'jetonomy_enabled_extensions', static fn() => array( 'polls', 7, 'reactions' ) );
		$this->assertSame( array( 'polls', 'reactions' ), enabled_extensions(), 'Non-string ids are dropped.' );
	}

	public function test_pro_answers_the_filter_from_its_option(): void {
		if ( ! class_exists( '\Jetonomy_Pro\Extension' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not loaded.' );
		}
		add_filter( 'jetonomy_enabled_extensions', array( '\Jetonomy_Pro\Extension', 'enabled_ids' ) );
		update_option( 'jetonomy_pro_extensions', array( 'polls', '' ) );
		$this->assertSame( array( 'polls' ), enabled_extensions() );
	}

	public function test_brand_name_follows_the_filter_for_free_and_pro(): void {
		add_filter( 'jetonomy_brand_name', static fn() => 'Acme' );
		$this->assertSame( 'Acme', \Jetonomy\brand_name() );
		$this->assertSame( 'Acme', \Jetonomy\Admin\Admin::brand_name() );
		if ( function_exists( '\Jetonomy_Pro\brand_name' ) ) {
			$this->assertSame( 'Acme', \Jetonomy_Pro\brand_name() );
		}
		remove_all_filters( 'jetonomy_brand_name' );
	}
}
