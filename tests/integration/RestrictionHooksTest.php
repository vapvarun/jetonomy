<?php
/**
 * P4: restriction hooks follow rows changed, and a ban is issued once.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Restriction;
use WP_UnitTestCase;

class RestrictionHooksTest extends WP_UnitTestCase {

	private int $admin;
	private int $member;
	private array $issued = array();
	private array $lifted = array();

	public function set_up(): void {
		parent::set_up();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->admin );
		add_action(
			'jetonomy_restriction_issued',
			function ( ...$a ) {
				$this->issued[] = $a; },
			10,
			6
		);
		add_action(
			'jetonomy_restriction_lifted',
			function ( ...$a ) {
				$this->lifted[] = $a; },
			10,
			5
		);
	}

	public function test_issue_fires_once_and_a_duplicate_fires_nothing(): void {
		$id = Restriction::ban( $this->member, 'silence', $this->admin );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 0, Restriction::ban( $this->member, 'silence', $this->admin ), 'second ban refused' );
		$this->assertCount( 1, $this->issued );
		$this->assertSame( array( $id, $this->member, 'silence' ), array_slice( $this->issued[0], 0, 3 ) );
	}

	public function test_lift_fires_once_with_the_actor_and_a_second_lift_fires_nothing(): void {
		$id = Restriction::ban( $this->member, 'global_ban', $this->admin );
		$this->assertTrue( Restriction::remove_ban( $id ) );
		$this->assertFalse( Restriction::remove_ban( $id ), 'nothing left to remove' );
		$this->assertCount( 1, $this->lifted );
		$this->assertSame( $this->admin, $this->lifted[0][4] );
	}

	public function test_expiry_announces_each_row_it_removed_with_actor_zero(): void {
		$id = Restriction::ban( $this->member, 'silence', $this->admin, null, null, gmdate( 'Y-m-d H:i:s', time() + 3600 ) );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jt_restrictions', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $id ) );

		$this->assertSame( 1, Restriction::delete_expired( 10 ) );
		$this->assertSame( 0, Restriction::delete_expired( 10 ), 'a second sweep removes and announces nothing' );
		$this->assertCount( 1, $this->lifted );
		$this->assertSame( array( $id, 0 ), array( $this->lifted[0][0], $this->lifted[0][4] ) );
	}
}
