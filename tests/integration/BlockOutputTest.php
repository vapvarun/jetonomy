<?php
/**
 * A shortcode typed into member text never runs inside our blocks or shortcodes.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Block_Output;
use Jetonomy\Models\Space;
use WP_UnitTestCase;

class BlockOutputTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_shortcode( 'probe', static fn() => 'PROBE-RAN' );
		Block_Output::hook_content();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Space::create(
			array(
				'title'       => 'Pottery corner',
				'slug'        => 'pottery-' . uniqid(),
				'description' => 'Glazes and kilns [probe] for everyone',
				'visibility'  => 'public',
			),
			$admin
		);
	}

	public function tear_down(): void {
		remove_shortcode( 'probe' );
		parent::tear_down();
	}

	public function test_typed_shortcode_in_a_block_stays_text(): void {
		$html = apply_filters( 'the_content', '<!-- wp:jetonomy/space-list /-->' );
		$this->assertStringContainsString( 'Pottery corner', $html );
		$this->assertStringNotContainsString( 'PROBE-RAN', $html );
		$this->assertStringContainsString( '&#x5B;probe]', $html );
	}

	public function test_shortcode_output_survives_a_second_pass(): void {
		// A page builder runs shortcodes, then WordPress runs them over the page again.
		$html = do_shortcode( do_shortcode( '[jetonomy_spaces]' ) );
		$this->assertStringContainsString( 'Pottery corner', $html );
		$this->assertStringNotContainsString( 'PROBE-RAN', $html );
	}

	public function test_page_own_shortcodes_still_run(): void {
		$html = apply_filters( 'the_content', "[probe]\n\n<!-- wp:jetonomy/space-list /-->" );
		$this->assertSame( 1, substr_count( $html, 'PROBE-RAN' ) );
	}
}
