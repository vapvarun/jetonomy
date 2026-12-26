<?php
namespace Jetonomy\Tests\Unit\Api;

use WP_UnitTestCase;
use WP_REST_Request;
use Jetonomy\DB\Schema;
use Jetonomy\Models\UserProfile;

/**
 * Coverage for the `jetonomy_leaderboard_items` filter (consumed by
 * WB Gamification to enrich leaderboard rows without a second round-trip).
 */
class LeaderboardItemsFilterTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		do_action( 'rest_api_init' );
	}

	public function test_leaderboard_items_filter_enriches_rows(): void {
		$user_id = $this->factory()->user->create();
		UserProfile::find_or_create( $user_id );
		// Only reputation > 0 is ranked; a 0-rep member would leave the board
		// empty and the loop below would assert nothing.
		UserProfile::_apply_reputation_delta( $user_id, 10 );
		wp_set_current_user( $user_id );

		$cb = function ( $items, $request ) {
			$this->assertInstanceOf( WP_REST_Request::class, $request );
			foreach ( $items as &$row ) {
				$row['wb_gam_level'] = 'gold';
			}
			return $items;
		};
		add_filter( 'jetonomy_leaderboard_items', $cb, 10, 2 );

		$request  = new WP_REST_Request( 'GET', '/jetonomy/v1/leaderboards' );
		$response = rest_do_request( $request );
		remove_filter( 'jetonomy_leaderboard_items', $cb, 10 );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'data', $data );
		$this->assertNotEmpty( $data['data'] );
		foreach ( (array) $data['data'] as $row ) {
			$this->assertSame( 'gold', $row['wb_gam_level'] ?? null, 'Filter-injected key must survive to the response' );
			$this->assertSame( \Jetonomy\Trust\Trust_Levels::name( (int) $row['trust_level'] ), $row['trust_level_name'] );
		}
	}

	public function test_a_renamed_level_shows_at_once_on_a_cached_board(): void {
		$user_id = $this->factory()->user->create();
		UserProfile::find_or_create( $user_id );
		UserProfile::_apply_reputation_delta( $user_id, 10 );
		$label = static fn() => rest_do_request( new WP_REST_Request( 'GET', '/jetonomy/v1/leaderboards' ) )->get_data()['data'][0];

		$before = $label();
		$level  = (int) $before['trust_level'];
		$this->assertSame( \Jetonomy\Trust\Trust_Levels::label( $level ), $before['trust_level_label'] );

		update_option( 'jetonomy_settings', array( 'trust_level_names' => array( $level => 'Trail Scout' ) ) + (array) get_option( 'jetonomy_settings', array() ) );
		$after = $label();
		$this->assertSame( 'Trail Scout', $after['trust_level_label'] );
		$this->assertSame( $before['trust_level_name'], $after['trust_level_name'], 'The built-in name stays the same for API clients.' );
	}

	public function test_member_and_admin_lists_use_the_same_words(): void {
		$admin = \Jetonomy\Admin\Admin::email_types();
		foreach ( \Jetonomy\member_notification_prefs( $this->factory()->user->create() ) as $row ) {
			$this->assertSame( $admin[ $row['type'] ]['label'], $row['label'], $row['type'] );
		}
	}
}
