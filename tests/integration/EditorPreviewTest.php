<?php
/**
 * List blocks show the real block in the editor, with its own styles.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Blocks;
use WP_UnitTestCase;

class EditorPreviewTest extends WP_UnitTestCase {

	public function test_editor_script_and_style_bring_what_the_preview_needs(): void {
		wp_deregister_script( 'jetonomy-blocks-editor' );
		wp_deregister_style( 'jetonomy-blocks-editor' );
		Blocks::register_block_assets();
		$this->assertContains( 'wp-server-side-render', wp_scripts()->registered['jetonomy-blocks-editor']->deps );
		$this->assertContains( 'jetonomy-blocks', wp_styles()->registered['jetonomy-blocks-editor']->deps );
	}
}
