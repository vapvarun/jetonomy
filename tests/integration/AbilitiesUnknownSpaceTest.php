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
}
