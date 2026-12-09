<?php
/**
 * One extension that throws while a template renders must not take the page down.
 *
 * \Jetonomy\render_action() keeps a failing listener inside its own region: the
 * partial output is dropped, the error is logged and announced, the filter stack
 * is repaired and the page carries on.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use function Jetonomy\render_action;

defined( 'ABSPATH' ) || exit;

class RenderActionTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_actions( 'jetonomy_test_region' );
		remove_all_actions( 'jetonomy_render_action_failed' );
		parent::tear_down();
	}

	public function test_a_quiet_listener_prints_exactly_as_do_action_would(): void {
		add_action(
			'jetonomy_test_region',
			static function ( $who ) {
				echo 'hello ' . $who;
			}
		);

		ob_start();
		render_action( 'jetonomy_test_region', 'world' );
		$out = ob_get_clean();

		$this->assertSame( 'hello world', $out );
		$this->assertSame( 1, did_action( 'jetonomy_test_region' ), 'did_action() still counts it.' );
	}

	public function test_a_listener_that_throws_is_skipped_and_the_page_continues(): void {
		$seen = array();
		add_action(
			'jetonomy_render_action_failed',
			static function ( $hook, $e ) use ( &$seen ) {
				$seen = array( $hook, $e->getMessage() );
			},
			10,
			2
		);
		add_action(
			'jetonomy_test_region',
			static function () {
				echo 'half a widget';
				throw new \RuntimeException( 'boom' );
			}
		);

		$depth = count( $GLOBALS['wp_current_filter'] );
		ob_start();
		render_action( 'jetonomy_test_region' );
		echo 'rest of the page';
		$out = ob_get_clean();

		$this->assertSame( 'rest of the page', $out, 'The failed region prints nothing, the page goes on.' );
		$this->assertSame( array( 'jetonomy_test_region', 'boom' ), $seen, 'The failure is announced.' );
		$this->assertSame( $depth, count( $GLOBALS['wp_current_filter'] ), 'The filter stack is repaired.' );
		$this->assertFalse( doing_action( 'jetonomy_test_region' ), 'The hook is not left "running".' );
	}

	public function test_an_engine_error_is_caught_like_an_exception(): void {
		add_action(
			'jetonomy_test_region',
			static function () {
				strlen(); // ArgumentCountError (an Error, not an Exception).
			}
		);

		ob_start();
		render_action( 'jetonomy_test_region' );
		$out = ob_get_clean();

		$this->assertSame( '', $out );
	}
}
