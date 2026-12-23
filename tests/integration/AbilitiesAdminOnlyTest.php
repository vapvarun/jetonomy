<?php
/**
 * Every Jetonomy (and Pro) ability is for site administrators only.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;

class AbilitiesAdminOnlyTest extends WP_UnitTestCase {

	private const REFUSAL = 'Only site administrators can use this.';

	/** @return \WP_Ability[] */
	private function abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}
		$ours = array_filter( wp_get_abilities(), static fn( $a ) => (bool) preg_match( '#^jetonomy(-pro)?/#', $a->get_name() ) );
		$this->assertNotEmpty( $ours, 'Jetonomy registers abilities.' );
		return $ours;
	}

	public function test_visitor_and_subscriber_are_refused_every_ability(): void {
		$abilities = $this->abilities();
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user ) {
			wp_set_current_user( $user );
			foreach ( $abilities as $ability ) {
				$result = $ability->check_permissions( array() );
				$this->assertWPError( $result, $ability->get_name() . ' for user ' . $user );
				$this->assertSame( self::REFUSAL, $result->get_error_message(), $ability->get_name() );
			}
		}
	}

	public function test_administrator_reaches_each_ability_own_check(): void {
		$abilities = $this->abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( $abilities as $ability ) {
			$result = $ability->check_permissions( array() );
			$this->assertFalse( is_wp_error( $result ) && self::REFUSAL === $result->get_error_message(), $ability->get_name() );
		}
	}

	public function test_every_row_follows_the_contract(): void {
		$abilities = $this->abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$off_ai = array( 'jetonomy/list-flags', 'jetonomy-pro/list-webhooks', 'jetonomy-pro/create-webhook', 'jetonomy-pro/delete-webhook' );
		foreach ( $abilities as $ability ) {
			$name = $ability->get_name();
			$meta = $ability->get_meta();
			$an   = (array) ( $meta['annotations'] ?? array() );
			foreach ( array( 'readonly', 'destructive', 'idempotent', 'open_world' ) as $key ) {
				$this->assertIsBool( $an[ $key ] ?? null, "$name: annotation $key" );
			}
			$this->assertFalse( $an['readonly'] && $an['destructive'], "$name: a read never removes anything" );
			$this->assertIsBool( $meta['public'] ?? null, "$name: public" );
			$this->assertSame( ! in_array( $name, $off_ai, true ), $meta['public'], "$name: AI exposure" );

			$in = $ability->get_input_schema();
			$this->assertSame( 'object', $in['type'] ?? null, "$name: input is an object" );
			$this->assertFalse( $in['additionalProperties'] ?? null, "$name: unknown input refused" );
			$this->assertNotEmpty( $ability->get_output_schema(), "$name: output schema" );
			if ( $an['destructive'] ) {
				$this->assertContains( 'confirm', (array) ( $in['required'] ?? array() ), "$name: destructive needs confirm" );
			}

			$result = $ability->execute( array( 'not_a_field' => 1 ) );
			$this->assertWPError( $result, "$name: unknown key" );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code(), $name );
		}
	}
}
