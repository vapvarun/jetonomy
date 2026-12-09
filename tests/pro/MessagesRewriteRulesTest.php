<?php
/**
 * The /messages/ rewrite rules have one owner: the Pro private-messaging extension.
 *
 * Free used to register the same two rules whenever Pro was merely present, even with the extension switched off, so the
 * URL routed to a page nothing served. Free's router no longer registers them; the extension does, when it is on.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;

defined( 'ABSPATH' ) || exit;

class MessagesRewriteRulesTest extends WP_UnitTestCase {

	private function messages_rules(): array {
		global $wp_rewrite;
		$base = \Jetonomy\base_slug();
		return array_filter(
			array_keys( (array) $wp_rewrite->extra_rules_top ),
			static fn( $re ) => 0 === strpos( $re, "^{$base}/messages" )
		);
	}

	public function test_free_router_does_not_register_messages_rules(): void {
		global $wp_rewrite;
		$wp_rewrite->extra_rules_top = array();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			define( 'JETONOMY_PRO_VERSION', 'test' ); // The old code keyed off exactly this.
		}

		( new \Jetonomy\Router() )->add_rewrite_rules();

		$this->assertSame( array(), $this->messages_rules(), 'Free reserves nothing: the extension owns /messages/.' );
		$this->assertNotEmpty( $wp_rewrite->extra_rules_top, 'Setup: Free did register its own rules.' );
	}

	public function test_the_extension_registers_both_rules(): void {
		global $wp_rewrite;
		$class = '\Jetonomy_Pro\Extensions\Private_Messaging\Extension';
		if ( ! class_exists( $class ) ) {
			$this->markTestSkipped( 'Jetonomy Pro private messaging is not loaded.' );
		}
		$wp_rewrite->extra_rules_top = array();

		( new $class() )->add_rewrite_rules();

		$this->assertCount( 2, $this->messages_rules() );
	}
}
