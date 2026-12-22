<?php
/**
 * Pro repairs a missing COLUMN once per version, like Free (the table sentinel cannot see one).
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;

defined( 'ABSPATH' ) || exit;

class ProSchemaColumnRepairTest extends WP_UnitTestCase {

	private function has_column( string $table, string $column ): bool {
		global $wpdb;
		$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}{$table}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return in_array( $column, $cols, true );
	}

	public function test_a_missing_column_is_added_on_the_first_admin_request_of_a_version(): void {
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not loaded.' );
		}
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}jt_pro_reactions DROP COLUMN created_at" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$this->assertFalse( $this->has_column( 'jt_pro_reactions', 'created_at' ), 'Setup: the column is gone.' );

		delete_option( 'jetonomy_pro_schema_checked' );
		delete_transient( 'jetonomy_pro_schema_recheck' );
		set_current_screen( 'dashboard' ); // is_admin() is true.

		$m = new \ReflectionMethod( \Jetonomy_Pro::instance(), 'maybe_repair_schema' );
		$m->invoke( \Jetonomy_Pro::instance() );

		$this->assertTrue( $this->has_column( 'jt_pro_reactions', 'created_at' ), 'The version pass restores the column.' );
		$this->assertSame( JETONOMY_PRO_VERSION, get_option( 'jetonomy_pro_schema_checked' ) );
	}

	/** Every extension's activate() on up-to-date tables changes nothing (see the Free schema test of the same name). */
	public function test_an_up_to_date_schema_runs_no_alter(): void {
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not loaded.' );
		}
		$extensions = ( new \ReflectionProperty( \Jetonomy_Pro::instance(), 'extensions' ) )->getValue( \Jetonomy_Pro::instance() );
		foreach ( $extensions as $ext ) {
			$ext->activate(); // Tables exist and match.
		}
		$alters = array();
		$spy    = static function ( $q ) use ( &$alters ) {
			if ( preg_match( '/^\s*ALTER\s/i', $q ) ) {
				$alters[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		foreach ( $extensions as $ext ) {
			$ext->activate();
		}
		remove_filter( 'query', $spy );
		$this->assertSame( array(), $alters );
	}
}
