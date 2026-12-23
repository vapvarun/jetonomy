<?php
/**
 * Every key update-settings offers is really saved: send it, read it back with get-settings.
 *
 * Object settings get one inner value changed and sent alone: it must be saved and its neighbours kept.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Settings;
use WP_UnitTestCase;

class SettingsRoundTripTest extends WP_UnitTestCase {

	private function run_ability( string $name, array $input ) {
		return wp_get_ability( $name )->execute( $input );
	}

	private function read( string $key ) {
		return $this->run_ability( 'jetonomy/get-settings', array( 'keys' => array( $key ) ) )['settings'][ $key ] ?? null;
	}

	/** A valid value that differs from $current, or null when the key is covered elsewhere. */
	private function value_for( string $key, array $def, $current ) {
		if ( ! empty( $def['secret'] ) ) {
			return null; // SettingsAbilitiesTest covers secrets.
		}
		if ( isset( $def['enum'] ) ) {
			foreach ( array_reverse( $def['enum'] ) as $choice ) {
				if ( $choice !== $current ) {
					return $choice;
				}
			}
		}
		switch ( $def['type'] ) {
			case 'boolean':
				return ! $current;
			case 'integer':
				$min = (int) ( $def['minimum'] ?? 0 );
				$max = (int) ( $def['maximum'] ?? 100000 );
				return (int) $current === $min ? min( $max, $min + 1 ) : $min;
			case 'number':
				return (float) ( $def['minimum'] ?? 0 ) === (float) $current ? ( (float) ( $def['minimum'] ?? 0 ) + (float) ( $def['maximum'] ?? 1 ) ) / 2 : (float) ( $def['minimum'] ?? 0 );
		}
		if ( 'string' === $def['type'] ) {
			if ( isset( $def['pattern'] ) && false !== strpos( $def['pattern'], '#' ) ) {
				return '#123abc';
			}
			if ( preg_match( '/_url$|og_image$/', $key ) ) {
				return 'https://example.com/round-trip/' . $key;
			}
			if ( false !== strpos( $key, 'email' ) && false === strpos( $key, 'name' ) && false === strpos( $key, 'text' ) ) {
				return 'team@example.com';
			}
			if ( 'fb_app_id' === $key ) {
				return '123456789012345';
			}
			if ( 'base_slug' === $key ) {
				return 'talk';
			}
			if ( 'seo_twitter_handle' === $key ) {
				return 'gardenfriends'; // Stored without the @ the form strips.
			}
			if ( 'custom_css' === $key ) {
				return '.jt-card { border-radius: 4px; }';
			}
			return 'Round trip ' . str_replace( '_', ' ', $key );
		}
		return null;
	}

	public function test_every_scalar_setting_is_saved_as_sent(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$wrong = array();
		foreach ( Settings::schema() as $key => $def ) {
			if ( in_array( $def['type'], array( 'object', 'array' ), true ) ) {
				continue;
			}
			$sent = $this->value_for( $key, $def, $this->read( $key ) );
			if ( null === $sent ) {
				continue;
			}
			$res = $this->run_ability(
				'jetonomy/update-settings',
				array(
					'settings' => array( $key => $sent ),
					'confirm'  => true,
				)
			);
			$got = $this->read( $key );
			if ( is_wp_error( $res ) || $got != $sent ) { // phpcs:ignore Universal.Operators.StrictComparisonsSniff -- 0.5 vs "0.5".
				$wrong[ $key ] = array(
					'sent' => $sent,
					'got'  => is_wp_error( $res ) ? $res->get_error_message() : $got,
				);
			}
		}
		$this->assertSame( array(), $wrong, wp_json_encode( $wrong, JSON_PRETTY_PRINT ) );
	}

	public function test_one_inner_value_of_an_object_setting_keeps_its_neighbours(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$wrong = array();
		foreach ( Settings::schema() as $key => $def ) {
			if ( 'object' !== $def['type'] ) {
				continue;
			}
			$before = (array) $this->read( $key );
			if ( count( $before ) < 2 ) {
				$wrong[ $key ] = 'fewer than two inner values to test with: ' . wp_json_encode( $before );
				continue;
			}
			$first = array_key_first( $before );
			$inner = $before[ $first ];
			if ( is_array( $inner ) ) {
				$leaf          = array_key_first( $inner );
				$inner[ $leaf ] = is_bool( $inner[ $leaf ] ) ? ! $inner[ $leaf ] : (int) $inner[ $leaf ] + 1;
			} else {
				$inner = (int) $inner + 1;
			}
			$res  = $this->run_ability(
				'jetonomy/update-settings',
				array(
					'settings' => array( $key => array( $first => $inner ) ),
					'confirm'  => true,
				)
			);
			$want           = $before;
			$want[ $first ] = is_array( $inner ) ? array_merge( (array) $before[ $first ], $inner ) : $inner;
			$got            = (array) $this->read( $key );
			if ( is_wp_error( $res ) || $got != $want ) { // phpcs:ignore Universal.Operators.StrictComparisonsSniff -- "5" vs 5.
				$wrong[ $key ] = array(
					'sent' => array( $first => $inner ),
					'lost' => is_wp_error( $res ) ? $res->get_error_message() : array_keys( array_diff_key( $want, $got ) ),
					'got'  => is_wp_error( $res ) ? null : $got,
				);
			}
		}
		$this->assertSame( array(), $wrong, wp_json_encode( $wrong, JSON_PRETTY_PRINT ) );
	}

	public function test_a_facebook_app_id_with_letters_is_refused_not_blanked(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertWPError(
			$this->run_ability(
				'jetonomy/update-settings',
				array(
					'settings' => array( 'fb_app_id' => 'my-app' ),
					'confirm'  => true,
				)
			)
		);
	}
}
