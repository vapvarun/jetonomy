<?php
namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\DB\Schema;
use Jetonomy\API\Categories_Controller;

/**
 * P9 Scale (2.2.0, card 10536409114): the home tree and GET /categories load
 * the first N spaces per category plus a grouped COUNT, never every space.
 * 50 categories x 12 spaces = 600 rows; the old visible_by_category() read all.
 */
class CategoriesScaleTest extends WP_UnitTestCase {

	private const CATS     = 50;
	private const PER_CAT  = 12;
	private array $cat_ids = array();

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		global $wp_rest_server, $wpdb;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		( new Categories_Controller() )->register_routes();

		for ( $c = 0; $c < self::CATS; $c++ ) {
			$cat_id          = Category::create(
				array(
					'name'       => 'Scale cat ' . $c,
					'visibility' => 'public',
				)
			);
			$this->cat_ids[] = $cat_id;
			for ( $s = 0; $s < self::PER_CAT; $s++ ) {
				$wpdb->insert(
					$wpdb->prefix . 'jt_spaces',
					array(
						'category_id' => $cat_id,
						'title'       => sprintf( 'Space %02d-%02d', $c, $s ),
						'slug'        => "scale-{$c}-{$s}-" . uniqid(),
						'visibility'  => 'public',
						'status'      => 'active',
						'sort_order'  => $s,
						'created_at'  => \Jetonomy\now(),
					)
				);
			}
		}
		Space::bump_tree_generation();
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	public function test_model_rows_are_bounded_by_n_times_categories_and_counts_are_true(): void {
		$tree = Space::top_by_category( 3, 0 );
		$rows = array_sum( array_map( 'count', $tree['spaces'] ) );
		$mine = array_intersect_key( $tree['spaces'], array_flip( $this->cat_ids ) );

		$this->assertSame( 3 * self::CATS, array_sum( array_map( 'count', $mine ) ), "loaded {$rows} rows for 600 spaces" );
		foreach ( $this->cat_ids as $id ) {
			$this->assertSame( self::PER_CAT, $tree['counts'][ $id ], 'count is the true total, not the capped list' );
			$this->assertSame( array( 0, 1, 2 ), array_map( static fn( $r ) => (int) $r->sort_order, $tree['spaces'][ $id ] ), 'first N in sort order' );
		}
	}

	public function test_it_is_a_constant_number_of_queries(): void {
		global $wpdb;
		wp_cache_flush();
		\Jetonomy\Cache::flush();
		$before = $wpdb->num_queries;
		Space::top_by_category( 3, 0 );
		$cost = $wpdb->num_queries - $before;
		// One COUNT + one UNION chunk per 50 categories, not a query per category.
		$this->assertLessThanOrEqual( 6, $cost, "{$cost} queries for 50 categories" );
	}

	public function test_rest_categories_per_category_caps_the_list_and_keeps_the_true_count(): void {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1/categories' );
		$request->set_param( 'per_category', 2 );
		$data = rest_get_server()->dispatch( $request )->get_data();
		$data = $data['data'] ?? $data;

		$mine = array_values( array_filter( $data, fn( $c ) => in_array( (int) $c['id'], $this->cat_ids, true ) ) );
		$this->assertCount( self::CATS, $mine );
		foreach ( $mine as $cat ) {
			$this->assertCount( 2, $cat['spaces'] );
			$this->assertSame( self::PER_CAT, $cat['space_count'] );
		}
	}

	/** @covers-existing */
	public function test_rest_default_keeps_existing_shape_for_small_categories(): void {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1/categories' );
		$data    = rest_get_server()->dispatch( $request )->get_data();
		$data    = $data['data'] ?? $data;
		$cat     = array_values( array_filter( $data, fn( $c ) => (int) $c['id'] === $this->cat_ids[0] ) )[0];
		$this->assertCount( self::PER_CAT, $cat['spaces'], 'default cap (200) does not change a small category' );
	}

	public function test_a_space_write_busts_the_cached_tree(): void {
		Space::top_by_category( 3, 0 ); // Warm.
		$cat = $this->cat_ids[0];
		Space::create(
			array(
				'title'       => 'Aaa first',
				'slug'        => 'aaa-first-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
				'sort_order'  => -1,
			)
		);
		$tree = Space::top_by_category( 3, 0 );
		$this->assertSame( self::PER_CAT + 1, $tree['counts'][ $cat ] );
	}
}
