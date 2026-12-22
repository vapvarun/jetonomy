<?php
/**
 * A table that exists but lacks a column the schema defines is repaired once per plugin version.
 *
 * The table sentinel (SHOW TABLES) cannot see a missing column: a db_version stamped by a dev build before the column was
 * added, or a restore from an older backup, left every query that names it failing. The once-per-version pass runs
 * dbDelta(), which adds missing columns; the steady state stays one option read.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use Jetonomy\Jetonomy;

defined( 'ABSPATH' ) || exit;

class SchemaColumnRepairTest extends WP_UnitTestCase {

	private function has_column( string $table, string $column ): bool {
		global $wpdb;
		$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}{$table}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return in_array( $column, $cols, true );
	}

	private function repair(): void {
		$m = new \ReflectionMethod( Jetonomy::instance(), 'maybe_repair_schema' );
		$m->invoke( Jetonomy::instance() );
	}

	public function test_a_missing_column_is_added_on_the_version_pass(): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}jt_spaces DROP COLUMN cover_image" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$this->assertFalse( $this->has_column( 'jt_spaces', 'cover_image' ), 'Setup: the column is gone.' );

		delete_option( 'jetonomy_schema_checked' );
		delete_transient( 'jetonomy_schema_recheck' );
		$this->repair();

		$this->assertTrue( $this->has_column( 'jt_spaces', 'cover_image' ), 'The version pass restores the column.' );
		$this->assertSame( JETONOMY_VERSION, get_option( 'jetonomy_schema_checked' ) );
	}

	/** @covers-existing */
	public function test_the_steady_state_does_not_run_dbdelta(): void {
		global $wpdb;
		update_option( 'jetonomy_schema_checked', JETONOMY_VERSION );
		set_transient( 'jetonomy_schema_recheck', 1, DAY_IN_SECONDS );
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}jt_spaces DROP COLUMN cover_image" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange

		$this->repair();

		$this->assertFalse( $this->has_column( 'jt_spaces', 'cover_image' ), 'Checked this version and rechecked today: nothing runs.' );
		// Put the column back so later tests in this request see the full schema.
		\Jetonomy\DB\Schema::create_tables();
	}

	/**
	 * A schema pass on tables that are already up to date changes nothing. On MariaDB and MySQL before 8.0.17 an
	 * integer column reports its display width (int(11)), and dbDelta re-ALTERed every column written without one on
	 * every pass: slow table rebuilds on big sites, and an implicit commit mid-request.
	 *
	 * @covers-existing On WordPress 6.9+ this held before; on 6.7 and 6.8 it fails on the old uppercase enum types.
	 */
	public function test_an_up_to_date_schema_runs_no_alter(): void {
		$alters = array();
		$spy    = static function ( $q ) use ( &$alters ) {
			if ( preg_match( '/^\s*ALTER\s/i', $q ) ) {
				$alters[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		\Jetonomy\DB\Schema::create_tables();
		remove_filter( 'query', $spy );
		$this->assertSame( array(), $alters );
	}
}
