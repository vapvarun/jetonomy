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

	/** @var array<int,object> group id => group, read by the stub groups_get_group(). */
	public static array $groups = array();

	/** @var array<int,object[]> group id => members (ID, is_admin, is_mod), read by the stub groups_get_group_members(). */
	public static array $members = array();

	/** @var array<int,int[]> group id => admin user ids, read by the stub groups_is_user_admin(). */
	public static array $admins = array();

	/** When the group's creator became its member (first creation step), read by the stub BP_Groups_Member. */
	public static string $joined = '';

	/** The group the stub bp_get_current_group_id() reports. */
	public static int $current = 0;

	private int $member;
	private BuddyPress $bp;
	private int $cat;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		if ( function_exists( 'groups_get_groupmeta' ) ) {
			return; // Real BuddyPress is loaded; leave its functions alone.
		}
		$t = '\\Jetonomy\\Tests\\Integration\\BuddyPressSyncTest';
		// phpcs:disable Squiz.PHP.Eval.Discouraged -- test stubs for functions BuddyPress defines.
		eval( 'function groups_get_groupmeta( $group_id, $key = "", $single = true ) { return ' . $t . '::$linked[ (int) $group_id ] ?? ""; }' );
		eval( 'function groups_update_groupmeta( $group_id, $key, $value ) { ' . $t . '::$linked[ (int) $group_id ] = (int) $value; return true; }' );
		eval( 'function groups_delete_groupmeta( $group_id, $key = "" ) { unset( ' . $t . '::$linked[ (int) $group_id ] ); return true; }' );
		eval( 'function groups_get_group( $group_id ) { return ' . $t . '::$groups[ (int) $group_id ] ?? null; }' );
		eval( 'function groups_get_group_members( $args = array() ) { $m = ' . $t . '::$members[ (int) $args["group_id"] ] ?? array(); return array( "members" => array_slice( $m, ( $args["page"] - 1 ) * $args["per_page"], $args["per_page"] ), "count" => count( $m ) ); }' );
		eval( 'function groups_is_user_admin( $user_id, $group_id ) { return in_array( (int) $user_id, ' . $t . '::$admins[ (int) $group_id ] ?? array(), true ); }' );
		eval( 'class BP_Groups_Member { public $date_modified; public function __construct( $user_id = 0, $group_id = 0 ) { $this->date_modified = ' . $t . '::$joined; } }' );
		eval( 'function bp_get_current_group_id() { return ' . $t . '::$current; }' );
		eval( 'function buddypress() { global $wpdb; return (object) array( "groups" => (object) array( "table_name_groupmeta" => $wpdb->prefix . "bp_groups_groupmeta" ) ); }' );
		// phpcs:enable Squiz.PHP.Eval.Discouraged
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'groups_get_groupmeta' ) || ! str_contains( (string) ( new \ReflectionFunction( 'groups_get_groupmeta' ) )->getFileName(), 'eval' ) ) {
			$this->markTestSkipped( 'Real BuddyPress is loaded.' );
		}
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		self::$linked  = array();
		self::$groups  = array();
		self::$members = array();
		self::$admins  = array();
		self::$joined  = \Jetonomy\now();
		self::$current = 0;
		$_POST         = array();
		global $wpdb;
		// find_group_by_space() reads BuddyPress's group meta table; an empty one says "not linked elsewhere".
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bp_groups_groupmeta ( id bigint(20) NOT NULL AUTO_INCREMENT, group_id bigint(20) NOT NULL, meta_key varchar(255), meta_value longtext, PRIMARY KEY (id) )" ); // phpcs:ignore WordPress.DB
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->cat    = (int) Category::create(
			array(
				'name' => 'BP',
				'slug' => 'bp-' . uniqid(),
			)
		);
		require_once JETONOMY_DIR . 'includes/integrations/class-buddypress.php';
		$this->bp = new BuddyPress(); // Registers the groups_* handlers; the test case restores the hooks afterwards.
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

	private function group( int $id, string $status, int $creator ): void {
		self::$groups[ $id ] = (object) array(
			'id'          => $id,
			'name'        => 'Group ' . $id,
			'description' => 'About group ' . $id,
			'status'      => $status,
			'creator_id'  => $creator,
		);
	}

	/** Card 10598435974: the posted link_<id> is not trusted; the dropdown's rule decides. */
	public function test_linking_a_space_the_member_does_not_run_is_refused(): void {
		$space = $this->linked_space( 'active' );
		unset( self::$linked[77] );
		wp_set_current_user( $this->member );
		$_POST['jt_bp_forum_action'] = 'link_' . $space;

		$this->bp->save_group_forum_settings( 77 );
		$this->assertArrayNotHasKey( 77, self::$linked, 'a forged link to another member\'s space' );

		SpaceMember::add( $space, $this->member, 'admin' );
		$this->bp->save_group_forum_settings( 77 );
		$this->assertSame( $space, self::$linked[77] ?? null, 'a space the member runs' );
	}

	/** Card 10598435974: a space moderator may not link, since the group's admins become space admins. */
	public function test_a_space_moderator_cannot_link_the_space_to_a_group(): void {
		$space = $this->linked_space( 'active' );
		unset( self::$linked[77] );
		SpaceMember::add( $space, $this->member, 'moderator' );
		wp_set_current_user( $this->member );
		$_POST['jt_bp_forum_action'] = 'link_' . $space;

		$this->bp->save_group_forum_settings( 77 );
		$this->assertArrayNotHasKey( 77, self::$linked );
		$this->assertSame( array(), Space::list_linkable( array(), $this->member ), 'the dropdown offers it neither' );
	}

	/** Card 10598435974: the group Forum tab applies the space's read rule. */
	public function test_the_group_forum_tab_keeps_a_private_space_private(): void {
		$space = $this->linked_space( 'active' );
		Space::update( $space, array( 'visibility' => 'private' ) );
		self::$current = 77;

		wp_set_current_user( 0 );
		ob_start();
		$this->bp->group_forum_content();
		$this->assertStringContainsString( 'This forum is private.', (string) ob_get_clean(), 'guest' );

		SpaceMember::add( $space, $this->member );
		wp_set_current_user( $this->member );
		ob_start();
		$this->bp->group_forum_content();
		$this->assertStringNotContainsString( 'This forum is private.', (string) ob_get_clean(), 'member' );
	}

	/** Card 10597651929: both group paths follow "Who can create spaces". */
	public function test_group_screens_follow_who_can_create_spaces(): void {
		update_option( 'jetonomy_settings', array( 'frontend_space_creation_roles' => array( 'administrator' ) ) );
		wp_set_current_user( $this->member );
		$this->group( 77, 'public', $this->member );
		$this->group( 78, 'public', $this->member );
		$_POST['jt_bp_forum_action'] = 'create';

		$this->bp->save_group_forum_settings( 77 );
		$this->bp->on_group_created( 78, self::$groups[78] );
		$this->assertArrayNotHasKey( 77, self::$linked, 'Forum settings create' );
		$this->assertArrayNotHasKey( 78, self::$linked, 'group creation' );

		update_option( 'jetonomy_settings', array( 'frontend_space_creation_roles' => array( 'subscriber' ) ) );
		$this->bp->save_group_forum_settings( 77 );
		$this->assertArrayHasKey( 77, self::$linked, 'an allowed role still creates' );
	}

	/** Card 10598436670: privacy saved on the group's Settings screen reaches the space. */
	public function test_group_privacy_from_the_settings_screen_reaches_the_space(): void {
		$space = $this->linked_space( 'active' );
		$this->group( 77, 'private', 1 );

		do_action( 'groups_settings_updated', 77 );
		$this->assertSame( 'private', Space::find( $space )->visibility );
	}

	/** Card 10598438136: an accepted invite and an accepted request join the space. */
	public function test_an_accepted_invite_or_request_joins_the_space(): void {
		$space   = $this->linked_space( 'active' );
		$invited = self::factory()->user->create();

		do_action( 'groups_accept_invite', $invited, 77, 1 );
		do_action( 'groups_membership_accepted', $this->member, 77, true );
		$this->assertTrue( SpaceMember::is_member( $space, $invited ), 'invite' );
		$this->assertTrue( SpaceMember::is_member( $space, $this->member ), 'request' );
	}

	/** Card 10598440482: linking brings the group's existing members, with their roles, add-only. */
	public function test_linking_brings_the_groups_existing_members(): void {
		$space                    = $this->linked_space( 'active' );
		list( $admin, $mod, $old ) = self::factory()->user->create_many( 3 );
		SpaceMember::add( $space, $old, 'member' );
		self::$members[77] = array(
			(object) array( 'ID' => $admin, 'is_admin' => 1, 'is_mod' => 0 ),
			(object) array( 'ID' => $mod, 'is_admin' => 0, 'is_mod' => 1 ),
			(object) array( 'ID' => $this->member, 'is_admin' => 0, 'is_mod' => 0 ),
			(object) array( 'ID' => $old, 'is_admin' => 1, 'is_mod' => 0 ),
		);

		do_action( BuddyPress::SYNC_HOOK, 77, $space, 1 ); // Through the queued hook, so the listener is proven wired.
		$this->assertSame( 'admin', SpaceMember::get_role( $space, $admin ) );
		$this->assertSame( 'moderator', SpaceMember::get_role( $space, $mod ) );
		$this->assertSame( 'member', SpaceMember::get_role( $space, $this->member ) );
		$this->assertSame( 'member', SpaceMember::get_role( $space, $old ), 'add-only: an existing member keeps their role' );

		$other = self::factory()->user->create();
		self::$members[77][] = (object) array( 'ID' => $other, 'is_admin' => 0, 'is_mod' => 0 );
		$this->bp->sync_group_members( 77, $space + 1, 1 );
		$this->assertFalse( SpaceMember::is_member( $space, $other ), 'a job for a link that changed does nothing' );
	}

	/** Owner 2026-12-21: the 2.2.2 update backfills every group paired before linking added members. */
	public function test_the_update_backfills_groups_paired_before_it(): void {
		global $wpdb;
		require_once JETONOMY_DIR . 'includes/db/migrations/class-migration_2_2_2.php';
		( new \Jetonomy\DB\Migrations\Migration_2_2_2() )->up();
		$this->assertTrue( \Jetonomy\Queue::is_queued( BuddyPress::PAIRS_HOOK, array( 0 ) ), 'the update queues the walk' );

		$table = $wpdb->prefix . 'bp_groups_groupmeta';
		$wpdb->insert( $table, array( 'group_id' => 81, 'meta_key' => BuddyPress::META_KEY, 'meta_value' => '501' ) ); // phpcs:ignore WordPress.DB
		$wpdb->insert( $table, array( 'group_id' => 82, 'meta_key' => 'other_key', 'meta_value' => '502' ) ); // phpcs:ignore WordPress.DB
		do_action( BuddyPress::PAIRS_HOOK, 0 ); // Through the queued hook, so the listener is proven wired.
		$this->assertTrue( \Jetonomy\Queue::is_queued( BuddyPress::SYNC_HOOK, array( 81, 501, 1, true ) ), 'a paired group' );
		$this->assertFalse( \Jetonomy\Queue::is_queued( BuddyPress::SYNC_HOOK, array( 82, 502, 1, true ) ), 'another meta key' );
	}

	/** Owner 2026-12-24 (10634790759): the update adds missing members quietly, and nobody who left. */
	public function test_the_update_skips_people_who_left_and_is_quiet(): void {
		$space                = $this->linked_space( 'active' );
		list( $left, $never ) = self::factory()->user->create_many( 2 );
		( new \Jetonomy\Activity_Tracker() )->on_space_join( $space, $left, 'member' );
		self::$members[77] = array_map( static fn( $id ) => (object) array( 'ID' => $id, 'is_admin' => 0, 'is_mod' => 0 ), array( $left, $never ) );
		$quiet             = array();
		$listen            = static function () use ( &$quiet ) {
			$quiet[] = apply_filters( 'jetonomy_quiet_space_join', false );
		};
		add_action( 'jetonomy_user_joined_space', $listen );

		do_action( BuddyPress::SYNC_HOOK, 77, $space, 1, true ); // Through the queued hook: the fourth argument must arrive.
		$this->assertFalse( SpaceMember::is_member( $space, $left ), 'left once: stays out' );
		$this->assertTrue( SpaceMember::is_member( $space, $never ), 'never joined: added' );

		do_action( BuddyPress::SYNC_HOOK, 77, $space, 1 );
		$this->assertTrue( SpaceMember::is_member( $space, $left ), 'linking by hand adds every group member, as before' );
		$this->assertSame( array( true, false ), $quiet, 'only the update is quiet' );
		remove_action( 'jetonomy_user_joined_space', $listen );
	}

	/** Owner 2026-12-24: a forum created with a private or hidden group, but public, follows the group again. */
	public function test_the_update_closes_forums_that_were_left_public(): void {
		global $wpdb;
		require_once JETONOMY_DIR . 'includes/db/migrations/class-migration_2_2_2_2.php';
		( new \Jetonomy\DB\Migrations\Migration_2_2_2_2() )->up();
		$this->assertTrue( \Jetonomy\Queue::is_queued( BuddyPress::PRIVACY_HOOK, array( 0 ) ), 'the update queues the walk' );

		self::$joined = gmdate( 'Y-m-d H:i:s', time() - 60 ); // The creator joined just before the spaces below were made.
		$make         = function ( int $group, string $status, string $visibility, int $creator ) use ( $wpdb ): int {
			$space = $this->linked_space( 'active' );
			Space::update( $space, array( 'visibility' => $visibility ) );
			$this->group( $group, $status, $creator );
			$wpdb->insert( $wpdb->prefix . 'bp_groups_groupmeta', array( 'group_id' => $group, 'meta_key' => BuddyPress::META_KEY, 'meta_value' => (string) $space ) ); // phpcs:ignore WordPress.DB
			return $space;
		};
		$private = $make( 91, 'private', 'public', 1 );
		$hidden  = $make( 92, 'hidden', 'public', 1 );
		$public  = $make( 93, 'public', 'public', 1 );
		$chosen  = $make( 94, 'private', 'hidden', 1 );
		$linked  = $make( 95, 'private', 'public', $this->member ); // Someone else's space, linked later.

		do_action( BuddyPress::PRIVACY_HOOK, 0 );
		$now = static fn( int $id ): string => (string) Space::find( $id )->visibility;
		$this->assertSame( array( 'private', 'hidden', 'public', 'hidden', 'public' ), array_map( $now, array( $private, $hidden, $public, $chosen, $linked ) ) );
	}

	/** QA card 10627393210: an unchanged re-link (every space save sends one) does not re-add members who left. */
	public function test_resaving_the_same_link_does_not_rerun_the_backfill(): void {
		$space = $this->linked_space( 'active' );
		\Jetonomy\Queue::cancel( BuddyPress::SYNC_HOOK );
		BuddyPress::link_group_to_space( 77, $space );
		$this->assertFalse( \Jetonomy\Queue::is_queued( BuddyPress::SYNC_HOOK, array( 77, $space, 1 ) ), 'same group, same space: nothing queued' );
		BuddyPress::link_group_to_space( 78, $space );
		$this->assertTrue( \Jetonomy\Queue::is_queued( BuddyPress::SYNC_HOOK, array( 78, $space, 1 ) ), 'a new link still backfills' );
	}

	/** QA card 10627393210: a join listener failing on one member does not stop later pages. */
	public function test_a_failing_member_does_not_stop_the_next_page(): void {
		$space             = $this->linked_space( 'active' );
		$ids               = self::factory()->user->create_many( ( new \ReflectionClassConstant( BuddyPress::class, 'SYNC_PAGE' ) )->getValue() + 1 );
		self::$members[77] = array_map( static fn( $id ) => (object) array( 'ID' => $id, 'is_admin' => 0, 'is_mod' => 0 ), $ids );
		$boom              = static function () {
			throw new \RuntimeException( 'listener failed' );
		};
		add_action( 'jetonomy_user_joined_space', $boom );
		try {
			$this->bp->sync_group_members( 77, $space, 1 );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_action( 'jetonomy_user_joined_space', $boom );
		$this->assertTrue( \Jetonomy\Queue::is_queued( BuddyPress::SYNC_HOOK, array( 77, $space, 2 ) ), 'page 2 is queued even though page 1 failed' );
	}

	/** QA card 10627394104: a group save that does not change privacy leaves a private or hidden forum alone. */
	public function test_a_group_save_that_keeps_its_privacy_does_not_open_the_forum(): void {
		$space = $this->linked_space( 'active' );
		Space::update( $space, array( 'visibility' => 'hidden' ) );
		$this->group( 77, 'public', 1 );

		// Settings screen, only "who can invite" changed: before-save sees public, after-save public.
		$this->bp->remember_group_status( (object) array( 'id' => 77 ) );
		do_action( 'groups_settings_updated', 77 );
		$this->assertSame( 'hidden', Space::find( $space )->visibility, 'unchanged privacy: the forum stays hidden' );

		// Details screen with the same status.
		$this->bp->on_group_updated( 77, (object) array( 'status' => 'public' ) );
		$this->assertSame( 'hidden', Space::find( $space )->visibility );

		// A real change from public to private does reach the space.
		$this->bp->remember_group_status( (object) array( 'id' => 77 ) );
		$this->group( 77, 'private', 1 );
		do_action( 'groups_settings_updated', 77 );
		$this->assertSame( 'private', Space::find( $space )->visibility, 'a privacy change still applies' );
	}

	/** One saved step of BuddyPress's creation wizard (or, with no fields, a REST update) for group 90. */
	private function save_group( string $status, array $post, string $name = 'Group 90' ): void {
		$_POST = $post;
		if ( isset( self::$groups[90] ) ) {
			do_action( 'groups_group_before_save', (object) array( 'id' => 90 ) );
		}
		$this->group( 90, $status, $this->member );
		self::$groups[90]->name = $name;
		do_action( 'groups_created_group', 90, self::$groups[90] );
		$_POST = array();
	}

	private function start_wizard_with_new_forum(): int {
		update_option( 'jetonomy_settings', array( 'frontend_space_creation_roles' => array( 'subscriber' ) ) );
		wp_set_current_user( $this->member );
		$this->save_group( 'public', array( 'jt_bp_forum_action' => 'create' ) );
		$this->assertArrayHasKey( 90, self::$linked );
		return self::$linked[90];
	}

	/** Card 10634790534: the privacy step decides the privacy of a forum made in the same wizard. */
	public function test_a_forum_made_with_its_group_gets_the_groups_privacy(): void {
		$space = $this->start_wizard_with_new_forum();
		foreach ( array( 'private', 'hidden', 'public', 'private' ) as $status ) {
			$this->save_group( $status, array( 'group-status' => $status ) );
			$this->assertSame( $status, Space::find( $space )->visibility );
		}
	}

	/** Card 10634790534: step 1 saved again keeps the one forum and its privacy, and carries a new name. */
	public function test_going_back_to_the_first_step_keeps_one_forum(): void {
		$space = $this->start_wizard_with_new_forum();
		$this->save_group( 'private', array( 'group-status' => 'private' ) );
		$count = Space::count();

		$this->save_group( 'public', array( 'jt_bp_forum_action' => 'create' ), 'Renamed' );
		$this->assertSame( $space, self::$linked[90] );
		$this->assertSame( $count, Space::count(), 'no second forum' );
		$this->assertSame( 'private', Space::find( $space )->visibility, 'not opened by a step that asks no privacy' );
		$this->assertSame( 'Renamed', Space::find( $space )->title );
	}

	/**
	 * The steps can be reopened after the group was made; a creator who is no space admin any more cannot open the space.
	 *
	 * @covers-existing The old steps changed no privacy at all; this pins the limit of the new sync.
	 */
	public function test_a_demoted_creator_cannot_open_the_space_from_the_steps(): void {
		$space = $this->start_wizard_with_new_forum();
		Space::update( $space, array( 'visibility' => 'private' ) );
		self::$admins[90] = array( $this->member );
		do_action( 'groups_demote_member', 90, $this->member );

		$this->save_group( 'public', array( 'group-status' => 'public' ) );
		$this->assertSame( 'private', Space::find( $space )->visibility );
	}

	/** Card 10634790534: an existing space linked in the wizard is made stricter, never opened. */
	public function test_an_existing_space_linked_in_the_wizard_is_never_opened(): void {
		$space = $this->linked_space( 'active' );
		self::$linked = array();
		self::$joined = gmdate( 'Y-m-d H:i:s', time() + 60 ); // The group came after the space.
		wp_set_current_user( 1 );
		$link = array( 'jt_bp_forum_action' => 'link_' . $space );
		$this->save_group( 'public', $link );
		$this->assertSame( $space, self::$linked[90] );

		$this->save_group( 'private', array( 'group-status' => 'private' ) );
		$this->assertSame( 'private', Space::find( $space )->visibility );
		$this->assertSame( 'BP linked', Space::find( $space )->title, 'and keeps its own name' );

		$this->save_group( 'public', $link );
		$this->save_group( 'public', array( 'group-status' => 'public' ) );
		$this->assertSame( 'private', Space::find( $space )->visibility );
	}

	/** Card 10634790534: a REST update of the group fires the same hook. */
	public function test_a_privacy_change_through_rest_reaches_the_forum(): void {
		$space        = $this->linked_space( 'active' );
		self::$linked = array( 90 => $space );
		$this->group( 90, 'public', 1 );

		$this->save_group( 'private', array() );
		$this->assertSame( 'private', Space::find( $space )->visibility );

		Space::update( $space, array( 'visibility' => 'hidden' ) );
		$this->save_group( 'private', array() );
		$this->assertSame( 'hidden', Space::find( $space )->visibility, 'an update of something else leaves it' );
	}

	/** Card 10634790595: a lower role in the group is a lower role in the space, for the owner and last admin too. */
	public function test_a_lower_group_role_lowers_the_space_role(): void {
		$space = $this->linked_space( 'active' );
		Space::update( $space, array( 'author_id' => $this->member ) );
		SpaceMember::remove( $space, 1 );
		do_action( 'groups_join_group', 77, $this->member );
		do_action( 'groups_promote_member', 77, $this->member, 'admin' );
		self::$admins[77] = array( $this->member );
		$this->assertSame( 1, SpaceMember::count_admins( $space ) );

		do_action( 'groups_promote_member', 77, $this->member, 'mod' );
		self::$admins[77] = array();
		$this->assertSame( 'moderator', SpaceMember::get_role( $space, $this->member ), 'admin to moderator' );

		do_action( 'groups_demote_member', 77, $this->member );
		$this->assertSame( 'member', SpaceMember::get_role( $space, $this->member ), 'moderator to member' );

		do_action( 'groups_promote_member', 77, $this->member, 'admin' );
		self::$admins[77] = array( $this->member );
		do_action( 'groups_demote_member', 77, $this->member );
		$this->assertSame( 'member', SpaceMember::get_role( $space, $this->member ), 'admin to member' );
	}

	/**
	 * Card 10634790595: a space admin who was no group admin keeps that role, both when they become a group moderator
	 * and when they stop being one.
	 *
	 * @covers-existing
	 */
	public function test_a_group_change_never_lowers_a_role_the_group_did_not_give(): void {
		$space = $this->linked_space( 'active' );
		SpaceMember::add( $space, $this->member, 'admin' );
		do_action( 'groups_promote_member', 77, $this->member, 'mod' );
		$this->assertSame( 'admin', SpaceMember::get_role( $space, $this->member ), 'member to moderator' );
		do_action( 'groups_demote_member', 77, $this->member );
		$this->assertSame( 'admin', SpaceMember::get_role( $space, $this->member ), 'moderator to member' );
	}
}
