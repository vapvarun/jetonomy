<?php
/**
 * jetonomy/describe: what the Demo Installer and the admin's AI read about the plugin.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Settings;
use WP_UnitTestCase;

class DescribeAbilityTest extends WP_UnitTestCase {

	private function describe(): array {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return wp_get_ability( 'jetonomy/describe' )->execute();
	}

	public function test_it_names_the_version_sections_and_sample_content(): void {
		$d = $this->describe();
		$this->assertSame( JETONOMY_VERSION, $d['version'] );
		$this->assertSame(
			array_merge( array_values( array_unique( array_column( Settings::schema(), 'section' ) ) ), array_keys( \Jetonomy\Settings_Groups::all() ) ),
			array_column( $d['settings_sections'], 'id' ),
			'every settings section and settings group, each once'
		);
		$kinds = array_column( $d['demo_kinds'], 'default_count', 'kind' );
		$this->assertGreaterThan( 0, $kinds['users'] );
		$this->assertGreaterThan( 0, $kinds['spaces'] );
		$this->assertContains( 'discuss', $d['does'] );
	}

	public function test_pro_reports_itself_even_when_it_is_an_older_pro(): void {
		if ( defined( 'JETONOMY_PRO_VERSION' ) ) {
			$d = $this->describe();
			$this->assertTrue( $d['pro_active'] );
			$this->assertSame( JETONOMY_PRO_VERSION, $d['pro_version'] );
			$this->assertContains( $d['licence'], array( 'valid', 'expired', 'invalid' ) );
		}
		// An older Pro does not fill the filter: Pro still shows, its licence unknown. Free alone says none.
		remove_all_filters( 'jetonomy_describe' );
		$older = $this->describe();
		$this->assertSame( defined( 'JETONOMY_PRO_VERSION' ), $older['pro_active'] );
		$this->assertSame( defined( 'JETONOMY_PRO_VERSION' ) ? 'unknown' : 'none', $older['licence'] );
	}

	public function test_a_subscriber_is_refused(): void {
		$this->describe();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->assertWPError( wp_get_ability( 'jetonomy/describe' )->execute() );
	}
}
