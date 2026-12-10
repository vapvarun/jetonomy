<?php
/**
 * BuddyPress group -> Jetonomy space member sync goes through the real hook handlers
 * (Basecamp 10413578909). The earlier regression test called SpaceMember::add_unless_blocked() directly, so
 * switching on_member_join() back to SpaceMember::add() would not have failed it.
 *
 * Groups are stubbed with group meta (the only BuddyPress call these handlers make for a linked space), and the
 * test is skipped when real BuddyPress is loaded.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Integrations\BuddyPress;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;

class BuddyPressSyncTest extends WP_UnitTestCase {

	/** @var array<int,int> group id => space id, read by the stub groups_get_groupmeta(). */
	public static array $linked = array();

	private int $member;
	private int $cat;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		if ( function_exists( 'groups_get_groupmeta' ) ) {
			return; // Real BuddyPress is loaded; leave its functions alone.
		}
		eval( 'function groups_get_groupmeta( $group_id, $key = "", $single = true ) { return \Jetonomy\Tests\Integration\BuddyPressSyncTest::$linked[ (int) $group_id ] ?? ""; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stub for a function BuddyPress defines.
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'groups_get_groupmeta' ) || ! str_contains( (string) ( new \ReflectionFunction( 'groups_get_groupmeta' ) )->getFileName(), 'eval' ) ) {
			$this->markTestSkipped( 'Real BuddyPress is loaded.' );
		}
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		self::$linked = array();
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->cat    = (int) Category::create(
			array(
				'name' => 'BP',
				'slug' => 'bp-' . uniqid(),
			)
		);
		require_once JETONOMY_DIR . 'includes/integrations/class-buddypress.php';
		new BuddyPress(); // Registers the groups_* handlers; the test case restores the hooks afterwards.
	}

	private function linked_space( string $status ): int {
		$space = (int) Space::create(
			array(
				'title'       => 'BP linked',
				'slug'        => 'bp-linked-' . uniqid(),
				'category_id' => $this->cat,
				'visibility'  => 'public',
				'join_policy' => 'open',
				'author_id'   => 1,
			)
		);
		if ( 'active' !== $status ) {
			Space::update( $space, array( 'status' => $status ) );
		}
		self::$linked[77] = $space;
		return $space;
	}

	/** @covers-existing */
	public function test_joining_the_group_cannot_enter_an_archived_or_locked_space(): void {
		foreach ( array( 'archived', 'locked' ) as $status ) {
			$space = $this->linked_space( $status );
			do_action( 'groups_join_group', 77, $this->member );
			$this->assertFalse( SpaceMember::is_member( $space, $this->member ), "join, {$status}" );

			do_action( 'groups_unban_member', 77, $this->member );
			$this->assertFalse( SpaceMember::is_member( $space, $this->member ), "unban, {$status}" );
		}
	}

	/** @covers-existing */
	public function test_promoting_or_demoting_in_the_group_cannot_enter_a_closed_space(): void {
		$space = $this->linked_space( 'locked' );

		do_action( 'groups_promote_member', 77, $this->member, 'mod' );
		$this->assertFalse( SpaceMember::is_member( $space, $this->member ), 'promote' );

		do_action( 'groups_demote_member', 77, $this->member );
		$this->assertFalse( SpaceMember::is_member( $space, $this->member ), 'demote' );
	}

	/** @covers-existing */
	public function test_the_same_group_events_do_sync_an_open_space(): void {
		$space = $this->linked_space( 'active' );

		do_action( 'groups_join_group', 77, $this->member );
		$this->assertSame( 'member', SpaceMember::get_role( $space, $this->member ) );

		do_action( 'groups_promote_member', 77, $this->member, 'mod' );
		$this->assertSame( 'moderator', SpaceMember::get_role( $space, $this->member ) );

		do_action( 'groups_leave_group', 77, $this->member );
		$this->assertFalse( SpaceMember::is_member( $space, $this->member ) );
	}
}
