<?php
/**
 * get-setup-state and run-setup share the wizard's Setup service: a fresh site
 * ends complete, the owner's saved choices are kept, a wrong value is refused
 * with nothing changed, and a second run adds no twin space.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Space;
use WP_UnitTestCase;

class SetupAbilitiesTest extends WP_UnitTestCase {

	private function ability( string $name ): \WP_Ability {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability;
	}

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'permalink_structure', '/%postname%/' );
		delete_option( 'jetonomy_setup_complete' );
		delete_option( 'jetonomy_settings' );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}jt_spaces" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test's own fresh community.
	}

	public function test_a_fresh_site_ends_complete(): void {
		$this->assertFalse( $this->ability( 'jetonomy/get-setup-state' )->execute()['complete'] );

		$result = $this->ability( 'jetonomy/run-setup' )->execute( array( 'space_name' => 'Gardening Questions' ) );
		$this->assertTrue( $result['state']['complete'], wp_json_encode( $result['state'] ) );
		$this->assertSame( 'Gardening Questions', Space::find( $result['first_space']['space_id'] )->title );
		$this->assertSame( 'community', get_option( 'jetonomy_settings' )['base_slug'] );
	}

	public function test_dry_run_saves_and_creates_nothing(): void {
		$result = $this->ability( 'jetonomy/run-setup' )->execute( array( 'dry_run' => true ) );
		$this->assertTrue( $result['dry_run'] );
		$this->assertSame( 0, Space::count_for_admin( array() ) );
		$this->assertFalse( get_option( 'jetonomy_settings' ) );
		$this->assertFalse( (bool) get_option( 'jetonomy_setup_complete' ) );
	}

	public function test_the_owner_choice_is_kept_and_a_second_run_adds_no_twin(): void {
		update_option(
			'jetonomy_settings',
			array(
				'base_slug'          => 'forums',
				'default_space_type' => 'qa',
			)
		);
		$run   = $this->ability( 'jetonomy/run-setup' );
		$first = $run->execute(
			array(
				'base_slug'          => 'talk',
				'default_space_type' => 'forum',
			)
		);
		$this->assertSame( array( 'base_slug', 'default_space_type' ), $first['kept'] );
		$this->assertSame( 'forums', get_option( 'jetonomy_settings' )['base_slug'] );
		$this->assertSame( 'qa', get_option( 'jetonomy_settings' )['default_space_type'] );

		$second = $run->execute();
		$this->assertNull( $second['first_space'], 'a community with a space gets no second one' );
		$this->assertSame( 1, Space::count_for_admin( array() ) );
	}

	public function test_a_wrong_value_is_refused_even_when_the_owner_choice_would_be_kept(): void {
		update_option( 'jetonomy_settings', array( 'default_space_type' => 'qa' ) );
		$before = get_option( 'jetonomy_settings' );
		$this->assertWPError( $this->ability( 'jetonomy/run-setup' )->execute( array( 'default_space_type' => 'chatroom' ) ) );
		$this->assertSame( $before, get_option( 'jetonomy_settings' ) );
		$this->assertSame( 0, Space::count_for_admin( array() ) );
	}

	/** The dry run names the finish, which the real run then does. */
	public function test_dry_run_lists_finishing_setup(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( \Jetonomy\Setup::COMPLETE_OPTION );
		$dry = wp_get_ability( 'jetonomy/run-setup' )->execute( array( 'dry_run' => true ) );
		$this->assertTrue( ( (array) $dry['changes'] )['setup_complete'] ?? false );
		$this->assertFalse( (bool) get_option( \Jetonomy\Setup::COMPLETE_OPTION ) );
		$real = wp_get_ability( 'jetonomy/run-setup' )->execute( array() );
		$this->assertTrue( ( (array) $real['changes'] )['setup_complete'] ?? false );
		$again = wp_get_ability( 'jetonomy/run-setup' )->execute( array( 'dry_run' => true ) );
		$this->assertArrayNotHasKey( 'setup_complete', (array) $again['changes'] );
	}
}
