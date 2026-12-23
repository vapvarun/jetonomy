<?php
/**
 * Route abilities: every row follows the contract, lists answer short, edits answer the previous values.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Route_Abilities;
use WP_UnitTestCase;

class RouteAbilitiesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not loaded.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function run_ability( string $name, array $input = array() ) {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	public function test_every_row_is_registered_admin_only_and_described(): void {
		$rows = Route_Abilities::rows();
		$this->assertGreaterThan( 30, count( $rows ) );
		foreach ( $rows as $name => $row ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$an = $ability->get_meta()['annotations'];
			foreach ( array( 'readonly', 'destructive', 'idempotent', 'open_world' ) as $key ) {
				$this->assertIsBool( $an[ $key ] ?? null, "$name $key" );
			}
			$this->assertSame( 'GET' === $row['method'], $an['readonly'], $name );
			foreach ( (array) ( $ability->get_input_schema()['properties'] ?? array() ) as $prop => $def ) {
				$this->assertNotEmpty( $def['description'] ?? '', "$name $prop has a description" );
			}
			$needs = ! empty( $row['destructive'] ) || ! empty( $row['confirm'] );
			$this->assertSame( $needs, isset( $ability->get_input_schema()['properties']['confirm'] ), "$name confirm" );
			$this->assertNotEmpty( $ability->get_output_schema(), "$name output schema" );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertWPError( wp_get_ability( 'jetonomy/list-tags' )->check_permissions( array() ) );
	}

	public function test_a_long_list_answers_ten_rows_cut_to_the_schema_with_total_and_screen(): void {
		// The route lists tags used on topics the viewer can read, so each tag goes on one public topic.
		$space = $this->run_ability( 'jetonomy/create-space', array( 'title' => 'Allotment notes' ) );
		$topic = $this->run_ability(
			'jetonomy/create-post',
			array(
				'space_id' => (int) $space['id'],
				'title'    => 'What to sow in March',
				'content'  => 'Broad beans, early peas and onion sets all go in this month.',
			)
		);
		for ( $i = 1; $i <= 12; $i++ ) {
			\Jetonomy\Models\Tag::attach_to_post( (int) $topic['id'], \Jetonomy\Models\Tag::find_or_create( 'garden-tag-' . $i ) );
		}
		$total = (int) $this->run_ability( 'jetonomy/list-tags', array( 'per_page' => 100 ) )['total'];
		$this->assertGreaterThanOrEqual( 12, $total );

		$first = $this->run_ability( 'jetonomy/list-tags' );
		$this->assertIsArray( $first, wp_json_encode( $first ) );
		$this->assertCount( 10, $first['items'] );
		$this->assertSame( $total, $first['total'] );
		$this->assertTrue( $first['has_more'] );
		$this->assertStringContainsString( 'page=jetonomy-tags', $first['more_url'] );
		$this->assertSame( array( 'id', 'name', 'slug', 'post_count' ), array_keys( (array) $first['items'][0] ) );

		$last = $this->run_ability(
			'jetonomy/list-tags',
			array(
				'page'     => 2,
				'per_page' => 10,
			)
		);
		$this->assertCount( $total - 10, $last['items'] );
		$this->assertFalse( $last['has_more'] );

		$this->assertWPError( $this->run_ability( 'jetonomy/list-tags', array( 'per_page' => 101 ) ), 'at most 100' );
	}

	public function test_a_fixed_page_route_answers_the_window_asked_for(): void {
		// A route that pages by 20 itself and says has_next, as the attachment files route does.
		$route = '/jetonomy-test/v1/fixed';
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'jetonomy-test/v1',
					'/fixed',
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => static function ( \WP_REST_Request $request ) {
							$page = max( 1, (int) $request->get_param( 'page' ) );
							$all  = range( 1, 45 );
							$rows = array_map(
								static fn( $n ) => array(
									'id'    => $n,
									'extra' => 'x',
								),
								array_slice( $all, ( $page - 1 ) * 20, 20 )
							);
							return array(
								'rows'     => $rows,
								'page'     => $page,
								'has_next' => $page * 20 < 45,
							);
						},
					)
				);
			}
		);
		$GLOBALS['wp_rest_server'] = null;
		add_filter(
			'jetonomy_abilities_rest_table',
			static function ( $rows ) use ( $route ) {
				$rows['jetonomy/test-fixed'] = array(
					'label'       => 'Fixed',
					'description' => 'Fixed pages.',
					'method'      => 'GET',
					'route'       => $route,
					'list'        => array(
						'item'   => array( 'id' => array( 'type' => 'integer' ) ),
						'paging' => 'fixed',
						'size'   => 20,
					),
				);
				return $rows;
			}
		);
		$this->register_again();

		$window = $this->run_ability(
			'jetonomy/test-fixed',
			array(
				'per_page' => 15,
				'page'     => 2,
			)
		);
		$this->assertSame( range( 16, 30 ), array_map( static fn( $r ) => $r->id, $window['items'] ) );
		$this->assertTrue( $window['has_more'] );
		$this->assertArrayNotHasKey( 'extra', (array) $window['items'][0] );

		$end = $this->run_ability(
			'jetonomy/test-fixed',
			array(
				'per_page' => 15,
				'page'     => 3,
			)
		);
		$this->assertSame( range( 31, 45 ), array_map( static fn( $r ) => $r->id, $end['items'] ) );
		$this->assertFalse( $end['has_more'] );

		remove_all_filters( 'jetonomy_abilities_rest_table' );
		$this->register_again();
	}

	public function test_an_edit_answers_the_previous_values_and_a_delete_needs_confirm(): void {
		$made = $this->run_ability( 'jetonomy/create-category', array( 'name' => 'Seed swaps' ) );
		$this->assertIsArray( $made, wp_json_encode( $made ) );
		$id = (int) $made['id'];

		$edit = $this->run_ability(
			'jetonomy/update-category',
			array(
				'id'          => $id,
				'description' => 'Trade seeds with neighbours.',
				'confirm'     => true,
			)
		);
		$this->assertSame( '', (string) $edit['previous']->description );
		$this->assertSame( 'Trade seeds with neighbours.', $edit['item']['description'] );

		$this->assertWPError( $this->run_ability( 'jetonomy/delete-category', array( 'id' => $id ) ), 'confirm is needed' );
		$this->assertNotNull( \Jetonomy\Models\Category::find( $id ) );
		$this->assertIsArray( $this->run_ability( 'jetonomy/delete-category', array( 'id' => $id, 'confirm' => true ) ) );
		$this->assertNull( \Jetonomy\Models\Category::find( $id ) );

		$missing = $this->run_ability( 'jetonomy/get-category', array( 'id' => 99999999 ) );
		$this->assertWPError( $missing );
		$this->assertSame( 404, $missing->get_error_data()['status'] ?? 0 );
	}

	public function test_a_ban_expiry_must_be_a_real_future_utc_time(): void {
		$member = self::factory()->user->create();
		foreach ( array( '2020-01-30 10:00:00', '2099-02-30 10:00:00' ) as $bad ) {
			$refused = $this->run_ability(
				'jetonomy/ban-member',
				array(
					'user_id'    => $member,
					'type'       => 'silence',
					'expires_at' => $bad,
					'confirm'    => true,
				)
			);
			$this->assertWPError( $refused, $bad );
			$this->assertSame( 400, $refused->get_error_data()['status'] ?? 0 );
		}
		$this->assertSame( array(), \Jetonomy\Models\Restriction::active_rows_for_users( array( $member ) ) );

		$banned = $this->run_ability(
			'jetonomy/ban-member',
			array(
				'user_id'    => $member,
				'type'       => 'silence',
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'confirm'    => true,
			)
		);
		$this->assertTrue( $banned['banned'] ?? false, wp_json_encode( $banned ) );
	}

	/** Schemas follow registration: register Jetonomy's abilities again inside the init hook. */
	private function register_again(): void {
		foreach ( wp_get_abilities() as $ability ) {
			if ( 0 === strpos( $ability->get_name(), 'jetonomy' ) ) {
				wp_unregister_ability( $ability->get_name() );
			}
		}
		$GLOBALS['wp_current_filter'][] = 'wp_abilities_api_init';
		( new \Jetonomy\Abilities() )->register_abilities();
		if ( class_exists( '\\Jetonomy_Pro\\Abilities' ) ) {
			( new \Jetonomy_Pro\Abilities() )->register_abilities();
		}
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}
