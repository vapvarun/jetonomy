<?php
/**
 * Categories and sub-categories are searchable, gated like the category listings.
 *
 * In 2.1.0 /search and the results page answered posts, spaces and tags only, so a sub-category could not be found by name.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Search\Fulltext_Search;

class CategorySearchTest extends WP_UnitTestCase {

	private string $token;
	private int $parent;
	private int $child;
	private int $hidden;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->token  = 'qzx' . wp_rand( 1000, 9999 );
		$this->parent = Category::create( array( 'name' => "Parent {$this->token}" ) );
		$this->child  = Category::create(
			array(
				'name'      => "Child {$this->token}",
				'parent_id' => $this->parent,
			)
		);
		$this->hidden = Category::create(
			array(
				'name'       => "Secret {$this->token}",
				'visibility' => 'hidden',
			)
		);
		foreach ( array( $this->parent, $this->child, $this->hidden ) as $cat ) {
			Space::create(
				array(
					'title'       => "Space {$cat} {$this->token}",
					'category_id' => $cat,
					'visibility'  => 'public',
					'type'        => 'forum',
				)
			);
		}
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function names( string $q ): array {
		$found = ( new Fulltext_Search() )->query(
			array(
				'type' => 'category',
				'q'    => $q,
			)
		);
		return array( wp_list_pluck( $found['items'], 'name' ), $found['total'], $found['items'] );
	}

	public function test_a_member_finds_a_sub_category_by_name_with_its_parent(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		[ $names, $total, $items ] = $this->names( "Child {$this->token}" );

		$this->assertSame( array( "Child {$this->token}" ), $names );
		$this->assertSame( 1, $total );
		$this->assertSame( "Parent {$this->token}", $items[0]->parent_name );
	}

	public function test_a_hidden_category_is_not_found_by_a_member_but_is_by_an_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		[ $names ] = $this->names( "Secret {$this->token}" );
		$this->assertSame( array(), $names );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		[ $names ] = $this->names( "Secret {$this->token}" );
		$this->assertSame( array( "Secret {$this->token}" ), $names );
	}

	public function test_a_guest_total_matches_the_rows(): void {
		wp_set_current_user( 0 );

		[ $names, $total ] = $this->names( $this->token );

		$this->assertCount( 2, $names, 'parent and child, not the hidden one' );
		$this->assertSame( 2, $total );
	}

	public function test_rest_all_mode_groups_categories_beside_spaces_and_tags(): void {
		global $wp_rest_server, $wpdb;
		$wpdb->suppress_errors( true ); // The test database has no FULLTEXT index for the topics half of an "all" search.
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$request = new WP_REST_Request( 'GET', '/jetonomy/v1/search' );
		$request->set_query_params(
			array(
				'q'    => "Child {$this->token}",
				'type' => 'all',
			)
		);
		$data = $wp_rest_server->dispatch( $request )->get_data()['data'];

		$this->assertSame( array( "Child {$this->token}" ), wp_list_pluck( $data['categories'], 'name' ) );
		$this->assertSame( 'category', $data['categories'][0]['type'] );
		$this->assertSame( "Parent {$this->token}", $data['categories'][0]['parent_name'] );
	}

	public function test_rest_type_category_lists_only_categories(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$request = new WP_REST_Request( 'GET', '/jetonomy/v1/search' );
		$request->set_query_params(
			array(
				'q'    => $this->token,
				'type' => 'category',
			)
		);
		$response = $wp_rest_server->dispatch( $request );
		$items    = $response->get_data()['data'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $items );
		$this->assertSame( array( 'category' ), array_values( array_unique( wp_list_pluck( $items, 'type' ) ) ) );
	}
}
