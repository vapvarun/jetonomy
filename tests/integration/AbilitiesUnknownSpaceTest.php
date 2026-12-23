<?php
/**
 * P4: an ability that names a space that does not exist answers not found (404).
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;

class AbilitiesUnknownSpaceTest extends WP_UnitTestCase {

	private function ability(): \Jetonomy\Abilities {
		return new \Jetonomy\Abilities();
	}

	public function test_join_space_with_no_such_space_is_404(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( array( 99999999, 9.3e30 ) as $id ) {
			$r = $this->ability()->execute_join_space( array( 'space_id' => $id ) );
			$this->assertWPError( $r );
			$this->assertSame( 'jetonomy_space_not_found', $r->get_error_code() );
			$this->assertSame( 404, $r->get_error_data()['status'] );
		}
	}

	/** @covers-existing */
	public function test_a_huge_id_does_not_wrap_to_a_real_space(): void {
		$cat  = \Jetonomy\Models\Category::create(
			array(
				'name' => 'C',
				'slug' => 'c-' . uniqid(),
			)
		);
		$real = \Jetonomy\Models\Space::create(
			array(
				'title'       => 'Real',
				'category_id' => $cat,
				'type'        => 'forum',
			)
		);
		$this->assertIsInt( $real );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		// 2^64 + id wraps to id when cast naively on a 64-bit build that wraps; either way it must not join.
		$r = $this->ability()->execute_join_space( array( 'space_id' => 1.8446744073709552e19 + $real ) );
		$this->assertWPError( $r );
	}

	/** Through core's run route, as QA called it: a missing target is 404 for an administrator, never 403 or 500. */
	public function test_missing_targets_answer_404_over_rest(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not loaded.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$calls = array(
			array( 'jetonomy/get-user-profile', 'GET', array( 'user_id' => 99999999 ) ),
			array( 'jetonomy/create-post', 'POST', array( 'space_id' => 99999999, 'title' => 'Hello there', 'content' => 'Body text for the topic.' ) ),
			array( 'jetonomy/create-reply', 'POST', array( 'post_id' => 99999999, 'content' => 'A reply.' ) ),
			array( 'jetonomy/list-posts', 'GET', array( 'space_id' => 99999999 ) ),
		);
		foreach ( $calls as list( $name, $method, $input ) ) {
			$request = new \WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
			if ( 'GET' === $method ) {
				$request->set_query_params( array( 'input' => $input ) );
			} else {
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body( wp_json_encode( array( 'input' => $input ) ) );
			}
			$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status(), $name );
		}
	}

	/** Titles come back as typed, not in their stored form. */
	public function test_titles_come_back_as_typed(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$cat   = \Jetonomy\Models\Category::create( array( 'name' => 'C', 'slug' => 'c-' . uniqid() ) );
		$space = \Jetonomy\Models\Space::create( array( 'title' => 'Pots', 'category_id' => $cat, 'type' => 'forum' ) );
		$made  = $this->ability()->execute_create_post( array( 'space_id' => $space, 'title' => '5 < 6 & more', 'content' => 'Which pot is bigger?' ) );
		$this->assertSame( '5 < 6 & more', $made['title'] );
		$this->assertSame( '5 < 6 & more', $this->ability()->execute_get_post( array( 'post_id' => $made['id'] ) )['title'] );
	}
}
