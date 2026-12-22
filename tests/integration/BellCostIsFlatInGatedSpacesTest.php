<?php
/**
 * The spaces a member is admitted to by access rules (what the header bell, follows and search filter on) cost the
 * same number of queries whether 3 or 15 spaces are rule-gated: rows, rules, roles and bans are loaded in bulk.
 *
 * Basecamp 10483579845.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\Cache;
use Jetonomy\Models\AccessRule;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;

class BellCostIsFlatInGatedSpacesTest extends WP_UnitTestCase {

	private function gate( int $count ): void {
		$cat = Category::create( array( 'name' => 'Gated ' . uniqid() ) );
		for ( $i = 0; $i < $count; $i++ ) {
			$sid = Space::create( array( 'title' => 'Gated ' . uniqid(), 'category_id' => $cat, 'visibility' => 'private', 'type' => 'forum' ) );
			AccessRule::create( array( 'space_id' => $sid, 'rule_type' => 0 === $i % 2 ? 'logged_in' : 'role', 'rule_value' => 0 === $i % 2 ? '' : 'subscriber', 'grants' => wp_json_encode( array( 'read' ) ), 'space_role' => 'viewer', 'priority' => 10 ) );
		}
	}

	private function cost( int $user_id ): array {
		global $wpdb;
		Cache::reset_memos();
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$ids    = AccessRule::admitted_space_ids( $user_id );
		return array( count( $ids ), $wpdb->num_queries - $before );
	}

	public function test_query_count_does_not_grow_with_gated_spaces(): void {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->gate( 3 );
		[ $few_ids, $few ] = $this->cost( $user );
		$this->gate( 12 );
		[ $many_ids, $many ] = $this->cost( $user );

		$this->assertGreaterThanOrEqual( $few_ids + 12, $many_ids, 'The member is admitted to the new spaces too.' );
		$this->assertSame( $few, $many, "Same query count for 3 and 15 gated spaces ({$few} vs {$many})." );
	}
}
