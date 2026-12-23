<?php
/**
 * Switching an extension on or off re-routes its pages on the next page load, whoever saves the list (the Extensions
 * screen, WP-CLI, an upgrade step), and switching one on by WP-CLI sets it up the way the screen does.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use Jetonomy_Pro\CLI\Journeys\Extension_Journey;

class ExtensionSwitchReroutesTest extends WP_UnitTestCase {

	private string $flag;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro not loaded.' );
		}
		$this->flag = 'jetonomy_permalinks_flushed_' . JETONOMY_VERSION;
		update_option( 'jetonomy_pro_extensions', array(), false );
		wp_cache_delete( 'jetonomy_pro_extensions_stored', 'jetonomy_pro' );
	}

	private function flushed(): void {
		update_option( $this->flag, 1 );
		$this->assertNotFalse( get_option( $this->flag ), 'fixture: the routes start flushed' );
	}

	public function test_the_cli_switch_marks_the_routes_for_a_flush_both_ways(): void {
		$cli = new Extension_Journey();

		$this->flushed();
		$this->assertTrue( $cli->enable( 'polls' )->success );
		$this->assertFalse( get_option( $this->flag ), 'enable by CLI left the old routes in place' );

		$this->flushed();
		$this->assertTrue( $cli->disable( 'polls' )->success );
		$this->assertFalse( get_option( $this->flag ), 'disable by CLI left the old routes in place' );
	}

	public function test_the_screens_save_marks_the_flush_too(): void {
		$this->flushed();
		\Jetonomy_Pro\Extension::update_enabled_ids( static fn( array $ids ): array => array_merge( $ids, array( 'polls' ) ) );
		$this->assertFalse( get_option( $this->flag ) );
	}

	public function test_a_cli_enable_sets_the_extension_up_as_the_screen_does(): void {
		global $wpdb;
		$tables  = $wpdb->prefix . 'jt_pro_poll';
		$touched = false;
		// activate() builds the polls tables (dbDelta) and recounts votes; a CLI enable that skips it only writes the option.
		$spy = static function ( $sql ) use ( $tables, &$touched ) {
			if ( false !== stripos( (string) $sql, $tables ) ) {
				$touched = true;
			}
			return $sql;
		};
		add_filter( 'query', $spy, 1 );
		$this->assertTrue( ( new Extension_Journey() )->enable( 'polls' )->success );
		remove_filter( 'query', $spy, 1 );
		$this->assertTrue( $touched, 'enabled by CLI without its activate(): its tables were never set up' );
	}

	public function test_the_cli_sees_a_switch_made_on_the_screen_at_once(): void {
		$cli = new Extension_Journey();
		$this->assertFalse( $cli->status( 'polls' )->data['enabled'] ?? true, 'fixture: polls starts off (and the CLI has cached that)' );
		\Jetonomy_Pro\Extension::update_enabled_ids( static fn( array $ids ): array => array_merge( $ids, array( 'polls' ) ) );
		$this->assertTrue( $cli->status( 'polls' )->data['enabled'] ?? false, 'the CLI read a stale cached list' );
	}
}
