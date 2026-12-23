<?php
/**
 * Custom fields add a fixed number of queries to a topic list, not some per topic.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro\Extensions;

use WP_UnitTestCase;
use WP_REST_Request;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;

class CustomFieldsListQueriesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		$fields = new \Jetonomy_Pro\Extensions\Custom_Fields\Extension();
		$fields->activate();
		$fields->boot();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function send( string $method, string $route, array $params ): array {
		$request = new WP_REST_Request( $method, '/jetonomy/v1' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		'GET' === $method ? $request->set_query_params( $params ) : $request->set_body( (string) wp_json_encode( $params ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertLessThan( 300, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return (array) $response->get_data();
	}

	private function space( int $topics, string $slug ): int {
		$space = Space::create( array( 'title' => $slug, 'slug' => $slug, 'type' => 'forum', 'visibility' => 'public', 'author_id' => get_current_user_id() ) );
		for ( $i = 1; $i <= $topics; $i++ ) {
			Post::create( array( 'space_id' => $space, 'author_id' => get_current_user_id(), 'title' => "Topic $i", 'slug' => "$slug-$i", 'content' => 'Text', 'status' => 'publish' ) );
		}
		return (int) $space;
	}

	private function cost( int $space ): int {
		global $wpdb;
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->send( 'GET', "/spaces/$space/posts", array( 'limit' => 50 ) );
		return $wpdb->num_queries - $before;
	}

	public function test_a_long_list_costs_no_more_queries_and_still_shows_the_values(): void {
		global $wpdb;
		$few   = $this->space( 5, 'cf-few' );
		$many  = $this->space( 30, 'cf-many' );
		$field = (int) $this->send( 'POST', '/fields', array( 'name' => 'Colour', 'slug' => 'colour', 'field_type' => 'text', 'context' => 'post' ) )['data']['id'];
		$other = (int) $this->send( 'POST', '/fields', array( 'name' => 'Elsewhere', 'slug' => 'elsewhere', 'field_type' => 'text', 'context' => 'post', 'space_id' => $few ) )['data']['id'];
		$ids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}jt_posts WHERE space_id = %d ORDER BY id", $many ) ) );
		foreach ( $ids as $id ) {
			$wpdb->insert( $wpdb->prefix . 'jt_pro_field_values', array( 'field_id' => $field, 'object_type' => 'post', 'object_id' => $id, 'value' => "red $id" ) );
			$wpdb->insert( $wpdb->prefix . 'jt_pro_field_values', array( 'field_id' => $other, 'object_type' => 'post', 'object_id' => $id, 'value' => 'field of another space' ) );
		}

		$this->cost( $few ); // Settings and other one-time reads.
		$cost_few = $this->cost( $few );
		$this->assertLessThanOrEqual( $cost_few + 2, $this->cost( $many ) );

		$list = $this->send( 'GET', "/spaces/$many/posts", array( 'limit' => 50 ) );
		$rows = $list['data'] ?? $list;
		$this->assertCount( 30, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( array( 'colour' ), array_keys( $row['custom_fields'] ) );
			$this->assertSame( 'red ' . $row['id'], $row['custom_fields']['colour']['value'] );
		}

		// A value saved after a list in the same request is read again.
		$this->send( 'PATCH', "/posts/{$ids[0]}/fields", array( 'colour' => 'blue' ) );
		$this->assertSame( 'blue', $this->send( 'GET', "/posts/{$ids[0]}", array() )['custom_fields']['colour']['value'] );
	}
}
