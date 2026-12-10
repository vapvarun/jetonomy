<?php
/**
 * P10: "Reset to defaults" for the Role Capability Mapping.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Permissions\Capabilities;
use WP_UnitTestCase;

class RoleCapsResetTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_role( 'jt_customer', 'Customer', array( 'read' => true ) );
		Capabilities::register();
	}

	public function tear_down(): void {
		remove_role( 'jt_customer' );
		delete_option( Capabilities::ROLE_CAPS_OPTION );
		parent::tear_down();
	}

	private function save_overrides( array $overrides ): void {
		update_option( Capabilities::ROLE_CAPS_OPTION, $overrides, false );
		Capabilities::register();
	}

	public function test_reset_restores_core_roles_to_the_default_map(): void {
		$default = Capabilities::default_map()['subscriber'];
		$this->save_overrides( array( 'subscriber' => array( 'jetonomy_read' ) ) );
		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'jetonomy_create_posts' ) );

		Capabilities::reset_to_defaults();

		foreach ( $default as $cap ) {
			$this->assertTrue( get_role( 'subscriber' )->has_cap( $cap ), "subscriber must hold $cap again" );
		}
	}

	public function test_reset_returns_a_third_party_role_to_the_fallback_not_to_nothing(): void {
		$this->save_overrides( array( 'jt_customer' => array() ) );
		$this->assertFalse( Capabilities::is_unmapped_role( 'jt_customer' ), 'saved empty = locked out' );

		Capabilities::reset_to_defaults();

		$this->assertTrue( Capabilities::is_unmapped_role( 'jt_customer' ), 'no stored row = member-grade fallback again' );
		$this->assertSame( array(), get_option( Capabilities::ROLE_CAPS_OPTION ), 'an empty array, so register() does not re-snapshot the live roles' );
	}

	public function test_reset_is_not_undone_by_the_first_sync_snapshot(): void {
		$this->save_overrides( array( 'editor' => array( 'jetonomy_read' ) ) );

		Capabilities::reset_to_defaults();
		Capabilities::register(); // The next request.

		$this->assertSame( array(), get_option( Capabilities::ROLE_CAPS_OPTION ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'jetonomy_moderate' ) );
	}

	public function test_form_reset_all_resets_and_saves_nothing_else_from_the_tab(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->save_overrides( array( 'subscriber' => array( 'jetonomy_read' ) ) );

		( new \Jetonomy\Admin\Admin() )->sanitize_settings(
			array(
				'role_caps_submitted' => '1',
				'role_caps_reset_all' => '1',
				'role_caps'           => array( 'subscriber' => array( 'jetonomy_read' ) ),
				'role_caps_roles'     => array( 'subscriber' ),
			)
		);

		$this->assertTrue( get_role( 'subscriber' )->has_cap( 'jetonomy_create_posts' ) );
	}

	/** @covers-existing */
	public function test_a_non_admin_cannot_reset(): void {
		$mgr = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $mgr )->add_cap( 'jetonomy_manage_settings' );
		wp_set_current_user( $mgr );
		$this->save_overrides( array( 'subscriber' => array( 'jetonomy_read' ) ) );

		( new \Jetonomy\Admin\Admin() )->sanitize_settings(
			array(
				'role_caps_submitted' => '1',
				'role_caps_reset_all' => '1',
			)
		);

		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'jetonomy_create_posts' ), 'still the owner-saved mapping' );
	}
}
