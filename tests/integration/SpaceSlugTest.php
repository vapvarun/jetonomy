<?php
/**
 * P1: the model owns the Space slug, so every writer behaves the same.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use WP_UnitTestCase;

class SpaceSlugTest extends WP_UnitTestCase {

	private int $cat;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->cat = Category::create(
			array(
				'name' => 'Slug Cat',
				'slug' => 'slug-cat-' . uniqid(),
			)
		);
	}

	private function make( array $extra = array() ) {
		return Space::create(
			array_merge(
				array(
					'title'       => 'General',
					'category_id' => $this->cat,
					'type'        => 'forum',
				),
				$extra
			),
			0
		);
	}

	public function test_same_title_twice_gets_a_suffix_not_a_failure(): void {
		$a = $this->make();
		$b = $this->make();

		$this->assertGreaterThan( 0, $a );
		$this->assertGreaterThan( 0, $b );
		$this->assertSame( 'general', Space::find( $a )->slug );
		$this->assertSame( 'general-1', Space::find( $b )->slug );
	}

	public function test_symbol_only_title_falls_back_to_space(): void {
		$id = $this->make( array( 'title' => '!!!' ) );

		$this->assertSame( 'space', Space::find( $id )->slug );
	}

	public function test_explicit_taken_slug_on_create_is_suffixed(): void {
		$this->make( array( 'slug' => 'news' ) );
		$id = $this->make( array( 'slug' => 'news' ) );

		$this->assertSame( 'news-1', Space::find( $id )->slug );
	}

	public function test_update_to_a_slug_another_space_has_is_refused_with_a_reason(): void {
		$a = $this->make( array( 'slug' => 'alpha' ) );
		$b = $this->make( array( 'slug' => 'beta' ) );

		$result = Space::update( $b, array( 'slug' => 'alpha' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'jetonomy_slug_taken', $result->get_error_code() );
		$this->assertSame( 'beta', Space::find( $b )->slug );
		$this->assertSame( 'alpha', Space::find( $a )->slug );
	}

	/** @covers-existing */
	public function test_update_keeping_its_own_slug_is_not_a_conflict(): void {
		$a = $this->make( array( 'slug' => 'alpha' ) );

		$this->assertNotWPError(
			Space::update(
				$a,
				array(
					'slug'  => 'alpha',
					'title' => 'Alpha 2',
				)
			)
		);
		$this->assertSame( 'alpha', Space::find( $a )->slug );
	}

	public function test_clearing_the_slug_on_update_derives_it_again(): void {
		$a = $this->make(
			array(
				'title' => 'Original',
				'slug'  => 'custom',
			)
		);

		Space::update( $a, array( 'slug' => '' ) );

		$this->assertSame( 'original', Space::find( $a )->slug );
	}

	/**
	 * Two creates both see "free", one wins the UNIQUE key. The loser retries once and still succeeds.
	 */
	public function test_losing_the_insert_race_retries_instead_of_failing(): void {
		global $wpdb;
		$table = \Jetonomy\table( 'spaces' );
		$armed = true;
		add_filter(
			'query',
			function ( $sql ) use ( &$armed, $wpdb, $table ) {
				if ( $armed && 0 === strpos( ltrim( $sql ), 'INSERT INTO `' . $table . '`' ) ) {
					$armed = false;
					$wpdb->insert(
						$table,
						array(
							'title'      => 'Rival',
							'slug'       => 'raced',
							'type'       => 'forum',
							'created_at' => gmdate( 'Y-m-d H:i:s' ),
							'updated_at' => gmdate( 'Y-m-d H:i:s' ),
						)
					);
				}
				return $sql;
			}
		);

		$id = $this->make(
			array(
				'title' => 'Raced',
				'slug'  => 'raced',
			)
		);

		$this->assertGreaterThan( 0, $id, 'the loser of the race must not fail' );
		$this->assertSame( 'raced-1', Space::find( $id )->slug );
	}
}
