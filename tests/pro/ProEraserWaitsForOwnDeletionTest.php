<?php
/**
 * Erase Personal Data pressed during a member's own deletion wait does not erase Pro data early: it goes with the
 * account at the end of the wait (Account Deletion Standard, Known failure classes).
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use Jetonomy\DB\Schema;
use Jetonomy\Privacy;
use WP_UnitTestCase;

class ProEraserWaitsForOwnDeletionTest extends WP_UnitTestCase {

	public function test_the_pro_eraser_waits_for_a_members_own_deletion(): void {
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		global $wpdb;
		add_filter( 'pre_wp_mail', '__return_true' );
		$uid = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$wpdb->insert(
			$wpdb->prefix . 'jt_pro_push_subscriptions',
			array(
				'user_id'    => $uid,
				'endpoint'   => 'https://push.example.org/wait',
				'p256dh'     => 'k',
				'auth'       => 'a',
				'created_at' => '2026-12-29 10:00:00',
			)
		);
		wp_set_current_user( $uid );
		$this->assertNotWPError( Privacy::request_account_deletion( get_userdata( $uid ), true ) );
		$this->assertTrue( Privacy::is_paused( $uid ) );

		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['jetonomy-pro']['callback'];
		$out    = call_user_func( $eraser, get_userdata( $uid )->user_email, 1 );
		$this->assertTrue( $out['done'] );
		$this->assertSame( 0, $out['items_removed'] );
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_pro_push_subscriptions WHERE user_id = %d", $uid ) ) );
	}
}
