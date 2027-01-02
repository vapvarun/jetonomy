<?php
namespace Jetonomy\Tests\Integration;

use Jetonomy\DB\Schema;
use Jetonomy\Media_Library;
use Jetonomy\Models\Attachment;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use WP_UnitTestCase;

/**
 * Joined selects are derived tables: SQLite sites (Studio, Playground) refuse a bracketed SELECT, and the failure
 * reads as "nothing found" - an empty forum home, and a deleted member's files left behind.
 */
class UnionFormTest extends WP_UnitTestCase {

	public function test_joined_selects_have_no_brackets_and_find_the_rows(): void {
		Schema::create_tables();
		$seen = array();
		$spy  = static function ( $sql ) use ( &$seen ) {
			if ( str_contains( $sql, ' UNION ' ) ) {
				$seen[] = $sql;
			}
			return $sql;
		};
		$cats = array();
		for ( $c = 0; $c < 52; $c++ ) {
			$cats[ $c ] = Category::create( array( 'name' => "Union {$c}", 'visibility' => 'public' ) );
			foreach ( array( 'B', 'A', 'C' ) as $n ) {
				Space::create( array( 'category_id' => $cats[ $c ], 'title' => "{$n} {$c}", 'slug' => "union-{$n}-{$c}", 'visibility' => 'public', 'status' => 'active', 'author_id' => 1, 'sort_order' => 0 ) );
			}
		}
		$user = self::factory()->user->create();
		$mine = self::factory()->attachment->create( array( 'post_author' => $user ) );
		$set  = self::factory()->attachment->create( array( 'post_author' => 0 ) );
		update_post_meta( $mine, Media_Library::META_ORIGIN, 'upload' );
		update_post_meta( $set, Media_Library::META_ORIGIN, 'upload' );
		update_post_meta( $set, Attachment::ERASE_OF, (string) $user );

		add_filter( 'query', $spy );
		$tree = Space::top_by_category( 2, 0 );
		Attachment::delete_uploads_by( $user, 10 );
		remove_filter( 'query', $spy );

		foreach ( $cats as $c => $id ) {
			$this->assertSame( array( "A {$c}", "B {$c}" ), wp_list_pluck( $tree['spaces'][ $id ], 'title' ) );
		}
		$this->assertNull( get_post( $mine ) );
		$this->assertNull( get_post( $set ) );
		$this->assertGreaterThanOrEqual( 3, count( $seen ) );
		foreach ( $seen as $sql ) {
			$this->assertSame( 0, preg_match( '/^\s*\(|UNION( ALL)?\s*\(/', $sql ), substr( $sql, 0, 80 ) );
		}
	}
}
