<?php
/**
 * The sample community looks lived in: pictures, and dates that make sense.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\ErrorPaths;

use Jetonomy\Admin\Ajax\Demo_Seeder;
use Jetonomy\Avatar;
use WP_UnitTestCase;

use function Jetonomy\table;

class DemoPresentationTest extends WP_UnitTestCase {

	public function test_members_have_pictures_and_nothing_happens_before_its_topic(): void {
		global $wpdb;
		$planned = Demo_Seeder::planned();
		$demo    = Demo_Seeder::seed( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( $planned as $kind => $count ) {
			$this->assertCount( $count, $demo[ $kind ], "The preview number of {$kind} is not what a load adds." );
		}

		foreach ( $demo['users'] as $id ) {
			$url = Avatar::custom_avatar_url( (int) $id );
			$this->assertFileExists( JETONOMY_DIR . str_replace( JETONOMY_URL, '', $url ), "Demo member {$id} has no picture." );
		}

		$now    = gmdate( 'Y-m-d H:i:s' );
		$hour   = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$spaces = implode( ',', array_map( 'intval', $demo['spaces'] ) );
		$posts  = implode( ',', array_map( 'intval', $demo['posts'] ) );
		$early  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . table( 'votes' ) . ' v JOIN ' . table( 'posts' ) . " p ON p.id = v.object_id AND v.object_type = 'post' WHERE p.id IN ({$posts}) AND ( v.created_at < p.created_at OR v.created_at > '{$now}' )" ); // phpcs:ignore
		$joined = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . table( 'space_members' ) . " WHERE space_id IN ({$spaces}) AND joined_at > '{$hour}'" ); // phpcs:ignore
		$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . table( 'posts' ) . ' p JOIN ' . table( 'space_members' ) . " m ON m.space_id = p.space_id AND m.user_id = p.author_id WHERE p.id IN ({$posts}) AND p.created_at < m.joined_at" ); // phpcs:ignore
		$users  = implode( ',', array_map( 'intval', $demo['users'] ) );
		foreach ( array(
			'votes'        => 'user_id',
			'flags'        => 'reporter_id',
			'activity_log' => 'user_id',
		) as $name => $who ) {
			$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . table( $name ) . " r JOIN {$wpdb->users} u ON u.ID = r.{$who} WHERE u.ID IN ({$users}) AND r.created_at < u.user_registered" ), "A row in {$name} is older than its member." ); // phpcs:ignore
		}

		$this->assertSame( 0, $early, 'A vote is older than its topic.' );
		$this->assertSame( 0, $joined, 'Members joined at the moment of the load.' );
		$this->assertSame( 0, $before, 'A member wrote before joining.' );
	}
}
