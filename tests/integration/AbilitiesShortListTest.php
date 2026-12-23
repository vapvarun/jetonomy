<?php
/**
 * List abilities answer short pages: 10 rows by default, the full count, a next cursor and the admin screen.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\SpaceMember;
use WP_UnitTestCase;

class AbilitiesShortListTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not loaded.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function run_ability( string $name, array $input = array() ) {
		return wp_get_ability( $name )->execute( $input );
	}

	public function test_members_page_by_ten_with_total_cursor_and_screen(): void {
		$space = (int) $this->run_ability( 'jetonomy/create-space', array( 'title' => 'Beekeepers' ) )['id'];
		foreach ( self::factory()->user->create_many( 12 ) as $user_id ) {
			SpaceMember::add( $space, $user_id );
		}
		$total = SpaceMember::count_by_space( $space );
		$this->assertGreaterThanOrEqual( 12, $total );

		$first = $this->run_ability( 'jetonomy/list-space-members', array( 'space_id' => $space ) );
		$this->assertIsArray( $first, wp_json_encode( $first ) );
		$this->assertCount( 10, $first['items'] );
		$this->assertSame( $total, $first['total'] );
		$this->assertTrue( $first['has_more'] );
		$this->assertSame( 10, $first['next_cursor'] );
		$this->assertStringContainsString( 'tab=members', $first['more_url'] );

		$rest = $this->run_ability(
			'jetonomy/list-space-members',
			array(
				'space_id' => $space,
				'after'    => $first['next_cursor'],
			)
		);
		$this->assertCount( $total - 10, $rest['items'] );
		$this->assertFalse( $rest['has_more'] );
		$this->assertNull( $rest['next_cursor'] );
		$this->assertSame( array(), array_intersect( array_column( $first['items'], 'user_id' ), array_column( $rest['items'], 'user_id' ) ), 'pages do not overlap' );
	}

	public function test_search_rows_are_cut_and_hide_an_anonymous_author(): void {
		// FULLTEXT does not see rows inside the test transaction, so the row the search adapter returns is given here.
		$cut = new \ReflectionMethod( \Jetonomy\Abilities::class, 'search_row' );
		$cut->setAccessible( true );
		$row = $cut->invoke(
			null,
			'posts',
			(object) array(
				'id'            => '7',
				'space_id'      => '2',
				'space_title'   => 'Orchard',
				'author_id'     => '5',
				'is_anonymous'  => '1',
				'title'         => 'Pruning <old> apple trees',
				'content'       => '<p>secret</p>',
				'content_plain' => str_repeat( 'Cut back to an outward bud in late winter. ', 12 ),
				'vote_score'    => '3',
				'reply_count'   => '4',
				'flag_count'    => '9',
				'created_at'    => '2026-12-01 10:00:00',
			)
		);
		$this->assertSame( array( 'id', 'space_id', 'space_title', 'title', 'excerpt', 'author_id', 'vote_score', 'reply_count', 'created_at' ), array_keys( $row ) );
		$this->assertSame( 'Pruning <old> apple trees', $row['title'] );
		$this->assertSame( 0, $row['author_id'], 'an anonymous author stays hidden' );
		$this->assertSame( 7, $row['id'] );
		$this->assertLessThanOrEqual( 201, mb_strlen( $row['excerpt'] ) );
	}
}
