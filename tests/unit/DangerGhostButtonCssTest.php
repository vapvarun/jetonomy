<?php
/**
 * The outlined red button look also applies when the control is not a <button>:
 * "Delete account" on Edit Profile is a <summary>, and on hover it was white
 * text on the pale ghost background.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;

defined( 'ABSPATH' ) || exit;

class DangerGhostButtonCssTest extends WP_UnitTestCase {

	public function test_danger_ghost_is_red_on_its_own_background_for_any_element(): void {
		$css = (string) file_get_contents( JETONOMY_DIR . 'assets/css/jetonomy.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertStringContainsString( '.jt-app .jt-btn-ghost.jt-btn-danger { background: var(--jt-bg); color: var(--jt-danger); }', $css );
		$this->assertStringContainsString( '.jt-app .jt-btn-ghost.jt-btn-danger:hover { background: var(--jt-danger-light); color: var(--jt-danger-strong);', $css );
	}
}
