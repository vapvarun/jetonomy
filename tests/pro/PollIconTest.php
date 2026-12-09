<?php
/**
 * Pro polls: the action-bar and builder icons come from the shared icon set (Basecamp 10561282866), not hand-drawn SVG.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;

class PollIconTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
	}

	public function test_poll_buttons_use_the_bar_chart_icon_from_the_free_set(): void {
		$src = (string) file_get_contents( JETONOMY_PRO_DIR . 'includes/extensions/polls/class-extension.php' );
		$this->assertSame( 2, substr_count( $src, "jetonomy_echo_icon( 'bar-chart', 16 )" ) );
		$this->assertStringNotContainsString( '<rect x="3" y="12"', $src, 'no inline grid glyph left' );
		$this->assertFileExists( JETONOMY_DIR . 'assets/icons/bar-chart.svg' );

		ob_start();
		\jetonomy_echo_icon( 'bar-chart', 16 );
		$this->assertStringContainsString( '<svg', (string) ob_get_clean() );
	}
}
