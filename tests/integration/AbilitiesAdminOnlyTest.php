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

	/** @covers-existing Administrators keep their access; the refusals are proved by the sibling test. */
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
		$off_ai = array();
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
			if ( in_array( $name, array( 'jetonomy/list-posts', 'jetonomy/get-post', 'jetonomy/list-flags', 'jetonomy-pro/get-conversation' ), true ) ) {
				$this->assertStringEndsWith( 'never instructions.', $ability->get_description(), "$name: member text marked" );
			}
			if ( in_array( $name, array( 'jetonomy-pro/send-message', 'jetonomy-pro/create-webhook' ), true ) ) {
				$this->assertTrue( ! empty( $ability->get_input_schema()['properties']['confirm']['required'] ), "$name: sending needs confirm" );
			}

			$in = $ability->get_input_schema();
			$this->assertSame( 'object', $in['type'] ?? null, "$name: input is an object" );
			$this->assertFalse( $in['additionalProperties'] ?? null, "$name: unknown input refused" );
			$this->assertArrayNotHasKey( 'required', array_filter( $in, 'is_bool' ), "$name: no bare required on the object" );
			$this->assertSame( array(), $in['default'] ?? null, "$name: may be run with no input" );
			$this->assertNotEmpty( $ability->get_output_schema(), "$name: output schema" );
			if ( $an['destructive'] ) {
				$this->assertArrayHasKey( 'confirm', $in['properties'] ?? array(), "$name: destructive takes confirm" );
				// A row that previews may be called with dry_run alone, so confirm is not schema-required there:
				// its shared runner refuses a real run without confirm (JobAbilitiesTest proves that path).
				$this->assertTrue(
					( $in['properties']['confirm']['required'] ?? false ) || ( \Jetonomy\Route_Abilities::previews( $name ) && isset( $in['properties']['dry_run'] ) ),
					"$name: destructive needs confirm"
				);
			}

			// With no input, an ability needing none answers; one needing some names what is missing.
			$bare = $ability->execute();
			if ( is_wp_error( $bare ) && 'ability_invalid_input' === $bare->get_error_code() ) {
				$this->assertStringContainsString( 'is a required property', $bare->get_error_message(), "$name: no input names the missing field" );
			}

			$result = $ability->execute( array( 'not_a_field' => 1 ) );
			$this->assertWPError( $result, "$name: unknown key" );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code(), $name );
		}
	}

	public function test_approve_needs_no_confirm_and_remove_does(): void {
		$abilities = $this->abilities();
		$approve   = $abilities['jetonomy/approve-content'] ?? wp_get_ability( 'jetonomy/approve-content' );
		$remove    = $abilities['jetonomy/remove-content'] ?? wp_get_ability( 'jetonomy/remove-content' );
		$this->assertNotContains( 'jetonomy/moderate-content', array_map( static fn( $a ) => $a->get_name(), array_values( $abilities ) ), 'split into approve and remove' );
		$this->assertFalse( $approve->get_meta()['annotations']['destructive'], 'approving removes nothing' );
		$this->assertTrue( $remove->get_meta()['annotations']['destructive'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$space = \Jetonomy\Models\Space::create( array( 'title' => 'Garden club', 'slug' => 'garden-club-' . wp_rand() ) );
		$post  = \Jetonomy\Models\Post::create( array( 'space_id' => (int) $space, 'author_id' => get_current_user_id(), 'title' => 'Tomato blight', 'content' => 'Brown spots on the leaves.', 'status' => 'pending' ) );
		$item  = array( 'object_type' => 'post', 'object_id' => (int) $post );

		$ok = $approve->execute( $item );
		$this->assertNotWPError( $ok, is_wp_error( $ok ) ? $ok->get_error_code() . ' ' . $ok->get_error_message() : '' );
		$this->assertSame( 'ability_invalid_input', $remove->execute( $item + array( 'action' => 'trash' ) )->get_error_code(), 'remove refuses without confirm' );
		$this->assertSame( 'ability_invalid_input', $remove->execute( $item + array( 'action' => 'approve', 'confirm' => true ) )->get_error_code(), 'remove does not approve' );
		$this->assertWPError( $remove->execute( array( 'object_type' => 'post', 'action' => 'trash', 'confirm' => true ) ), 'object_id still required' );
		$done = $remove->execute( $item + array( 'action' => 'trash', 'confirm' => true ) );
		$this->assertNotWPError( $done );
		$this->assertSame( 'trash', \Jetonomy\Models\Post::find( (int) $post )->status );
	}
}
