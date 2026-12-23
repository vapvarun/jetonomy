<?php
/**
 * Settings groups (Jetonomy Pro's extensions) through get-settings and update-settings, with a stand-in group.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_Error;
use WP_UnitTestCase;

class SettingsGroupsTest extends WP_UnitTestCase {

	/** @var array<int, array{patch: array, dry: bool}> */
	private array $writes = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API.' );
		}
		update_option( 'jt_test_group', array( 'label' => 'Old label', 'token' => 'real-token', 'on' => false ) );
		add_filter( 'jetonomy_ability_settings_groups', array( $this, 'group' ) );
		self::register_again();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'jetonomy_ability_settings_groups', array( $this, 'group' ) );
		self::register_again();
		parent::tear_down();
	}

	/** The input schemas are built at registration: register Jetonomy's abilities again with the groups as they are now. */
	private static function register_again(): void {
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 === strpos( $name, 'jetonomy/' ) ) {
				wp_unregister_ability( $name );
			}
		}
		$GLOBALS['wp_current_filter'][] = 'wp_abilities_api_init';
		( new \Jetonomy\Abilities() )->register_abilities();
		array_pop( $GLOBALS['wp_current_filter'] );
	}

	public function group( array $groups ): array {
		$groups['testgroup'] = array(
			'label'  => 'Test group',
			'where'  => admin_url( 'admin.php?page=x' ),
			'fields' => array(
				'label' => array( 'type' => 'string', 'maxLength' => 50 ),
				'token' => array( 'type' => 'string', 'secret' => true ),
				'on'    => array( 'type' => 'boolean', 'confirm' => true ),
			),
			'read'   => static fn() => (array) get_option( 'jt_test_group' ),
			'write'  => function ( array $patch, bool $dry ) {
				$this->writes[] = array( 'patch' => $patch, 'dry' => $dry );
				if ( 'refuse me' === ( $patch['label'] ?? '' ) ) {
					return new WP_Error( 'jt_test_refused', 'Label refused.' );
				}
				$saved = array_merge( (array) get_option( 'jt_test_group' ), $patch );
				if ( ! $dry ) {
					update_option( 'jt_test_group', $saved );
				}
				return array( 'saved' => $saved );
			},
		);
		return $groups;
	}

	private function update( array $settings, array $extra = array() ) {
		return wp_get_ability( 'jetonomy/update-settings' )->execute( array( 'settings' => $settings ) + $extra );
	}

	public function test_read_masks_the_secret_and_lists_the_group(): void {
		$read = wp_get_ability( 'jetonomy/get-settings' )->execute( array( 'keys' => array( 'testgroup:label', 'testgroup:token', 'terms_url' ) ) )['settings'];
		$this->assertSame( 'Old label', $read['testgroup:label'] );
		$this->assertSame( '********', $read['testgroup:token'] );
		$this->assertArrayHasKey( 'terms_url', $read );
		$this->assertContains( 'testgroup', array_column( wp_get_ability( 'jetonomy/describe' )->execute()['settings_sections'], 'id' ) );
	}

	public function test_a_change_answers_old_and_new_and_a_masked_secret_keeps_the_real_one(): void {
		$res = $this->update( array( 'testgroup:label' => 'New label', 'testgroup:token' => '********' ) );
		$this->assertSame( 'New label', $res['settings']['testgroup:label'] );
		$this->assertSame( 'Old label', $res['previous']['testgroup:label'] );
		$this->assertSame( 'real-token', get_option( 'jt_test_group' )['token'] );
		$this->assertSame( 'New label', get_option( 'jt_test_group' )['label'] );
	}

	public function test_one_refused_part_saves_nothing_either_way(): void {
		update_option( 'jetonomy_settings', array( 'terms_url' => 'https://example.com/old' ) );
		$this->assertWPError( $this->update( array( 'terms_url' => 'https://example.com/new', 'testgroup:label' => 'refuse me' ) ) );
		$this->assertSame( 'https://example.com/old', get_option( 'jetonomy_settings' )['terms_url'], 'Free part not saved' );

		$this->assertWPError( $this->update( array( 'posts_per_page' => 999, 'testgroup:label' => 'Fine label' ) ) );
		$this->assertSame( 'Old label', get_option( 'jt_test_group' )['label'], 'group part not saved' );
	}

	public function test_a_marked_field_needs_confirm_and_a_dry_run_saves_nothing(): void {
		$this->assertSame( 'jetonomy_confirm_required', $this->update( array( 'testgroup:on' => true ) )->get_error_code() );
		$this->assertSame( 'jetonomy_confirm_required', $this->update( array( 'testgroup:token' => 'new-token' ) )->get_error_code(), 'a new secret' );
		$dry = $this->update( array( 'testgroup:on' => true ), array( 'dry_run' => true ) );
		$this->assertSame( array( 'testgroup:on' ), $dry['needs_confirm'] );
		$this->assertFalse( get_option( 'jt_test_group' )['on'] );
		$this->update( array( 'testgroup:on' => true ), array( 'confirm' => true ) );
		$this->assertTrue( get_option( 'jt_test_group' )['on'] );
	}

	public function test_an_unknown_group_key_is_refused(): void {
		$this->assertWPError( $this->update( array( 'testgroup:nope' => 1 ) ) );
	}
}
