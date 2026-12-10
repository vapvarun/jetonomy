<?php
/**
 * P3: jetonomy_category_updated follows a real visibility change.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Category;
use WP_UnitTestCase;

class CategoryUpdatedHookTest extends WP_UnitTestCase {

	public function test_fires_once_for_a_visibility_change_and_not_for_a_rename_or_same_value(): void {
		$id    = Category::create(
			array(
				'name' => 'Cat',
				'slug' => 'cat-' . uniqid(),
			)
		);
		$calls = array();
		add_action(
			'jetonomy_category_updated',
			function ( $i, $from, $to ) use ( &$calls ) {
				$calls[] = array( $i, $from, $to ); },
			10,
			3
		);

		Category::update( $id, array( 'name' => 'Renamed' ) );
		Category::update( $id, array( 'visibility' => 'public' ) );
		$this->assertSame( array(), $calls );

		Category::update( $id, array( 'visibility' => 'hidden' ) );
		$this->assertSame( array( array( $id, 'public', 'hidden' ) ), $calls );
	}
}
