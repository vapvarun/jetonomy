<?php
/**
 * A chat Block / Unblock is Free's BlockedUser block: one source of truth.
 *
 * Before 2.2.0 the chat kept its own flag on the participant row, so a chat block never reached
 * People you have blocked, the forum or the profile, and the blocker could still send into the thread.
 * Each test asserts one promise; the migration tests cover the flags an older version left behind.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use Jetonomy\Cache;
use Jetonomy\DB\Schema;
use Jetonomy\Models\BlockedUser;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;
use Jetonomy_Pro\Extensions\Private_Messaging\Extension;
use Jetonomy_Pro\Extensions\Private_Messaging\Model;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

class ChatBlockTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $a;
	private int $b;
	private int $admin_id;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		update_option( 'jetonomy_pro_extensions', array( 'private-messaging', 'reactions', 'polls', 'analytics' ) );
		update_option(
			'jetonomy_pro_license',
			array(
				'key'        => 'test-key',
				'status'     => 'valid',
				'expires'    => 'lifetime',
				'tier'       => 'lifetime',
				'item_name'  => 'Jetonomy Pro',
				'checked_at' => current_time( 'mysql', true ),
			)
		);
		$ext = new Extension();
		$ext->activate();
		$ext->boot();

		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$this->a        = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->b        = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		global $wpdb;
		foreach ( array( $this->a, $this->b ) as $uid ) {
			UserProfile::find_or_create( $uid );
			$wpdb->update( $wpdb->prefix . 'jt_user_profiles', array( 'trust_level' => 1 ), array( 'user_id' => $uid ) );
			Cache::reset_memos();
			Cache::delete( "profile:{$uid}" );
		}
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function req( string $method, string $route, array $params, int $as ): \WP_REST_Response {
		wp_set_current_user( $as );
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		return $this->server->dispatch( $request );
	}

	/** A direct conversation opened by $from towards $to. */
	private function conversation( int $from, int $to ): int {
		// Members may only open a chat with someone they share a space with.
		$cat   = (int) Category::create(
			array(
				'name' => 'Chat',
				'slug' => 'chat-' . uniqid(),
			)
		);
		$space = (int) Space::create(
			array(
				'title'       => 'Chat',
				'slug'        => 'chat-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
			)
		);
		SpaceMember::add( $space, $from );
		SpaceMember::add( $space, $to );
		$r = $this->req(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $to ),
				'message'       => 'hi',
			),
			$from
		);
		$this->assertContains( $r->get_status(), array( 200, 201 ), wp_json_encode( $r->get_data() ) );
		return (int) $r->get_data()['conversation_id'];
	}

	private function chat_block( int $conv, int $as, bool $blocked = true ): \WP_REST_Response {
		return $this->req( 'POST', "/jetonomy/v1/conversations/{$conv}/block", array( 'blocked' => $blocked ), $as );
	}

	private function send( int $conv, int $as ): \WP_REST_Response {
		return $this->req( 'POST', "/jetonomy/v1/conversations/{$conv}/messages", array( 'content' => 'msg' ), $as );
	}

	private function flag( int $conv, int $uid, int $value ): void {
		global $wpdb;
		$wpdb->update(
			Model::table( 'conversation_participants' ),
			array( 'is_blocked' => $value ),
			array(
				'conversation_id' => $conv,
				'user_id'         => $uid,
			)
		);
		Cache::reset_memos();
	}

	private function flag_of( int $conv, int $uid ): int {
		global $wpdb;
		$table = Model::table( 'conversation_participants' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT is_blocked FROM {$table} WHERE conversation_id = %d AND user_id = %d", $conv, $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_chat_block_is_a_blocked_user_row_and_shows_in_the_blocked_list(): void {
		$conv  = $this->conversation( $this->a, $this->b );
		$fired = did_action( 'jetonomy_user_blocked' );

		$r = $this->chat_block( $conv, $this->a );
		$this->assertSame( 200, $r->get_status() );
		$this->assertTrue( $r->get_data()['data']['is_blocked'] );

		$this->assertTrue( BlockedUser::is_blocked( $this->a, $this->b ) );
		$this->assertFalse( BlockedUser::is_blocked( $this->b, $this->a ), 'The block is the blocker\'s row, not a mirror.' );
		$this->assertSame( 0, $this->flag_of( $conv, $this->b ), 'The chat no longer keeps its own flag.' );
		$this->assertSame( $fired + 1, did_action( 'jetonomy_user_blocked' ) );

		wp_set_current_user( $this->a );
		$list = $this->server->dispatch( new WP_REST_Request( 'GET', '/jetonomy/v1/users/me/blocks' ) )->get_data();
		$this->assertSame( array( $this->b ), array_map( 'intval', wp_list_pluck( $list['data'] ?? $list, 'user_id' ) ), 'People you have blocked must list a chat block.' );
	}

	public function test_a_block_refuses_the_message_in_both_directions(): void {
		$conv = $this->conversation( $this->a, $this->b );
		$this->chat_block( $conv, $this->a );

		$this->assertSame( 403, $this->send( $conv, $this->a )->get_status(), 'The blocker must not be able to send into the thread (card 10561424577).' );
		$this->assertSame( 403, $this->send( $conv, $this->b )->get_status() );
	}

	public function test_unblock_in_chat_removes_the_block_everywhere(): void {
		$conv = $this->conversation( $this->a, $this->b );
		$this->chat_block( $conv, $this->a );
		$r = $this->chat_block( $conv, $this->a, false );

		$this->assertFalse( $r->get_data()['data']['is_blocked'] );
		$this->assertFalse( BlockedUser::is_blocked( $this->a, $this->b ) );
		$this->assertSame( 201, $this->send( $conv, $this->b )->get_status() );
	}

	public function test_a_profile_block_shows_as_blocked_in_the_chat_and_unblocks_from_it(): void {
		$conv = $this->conversation( $this->a, $this->b );
		BlockedUser::block( $this->a, $this->b );

		$this->assertTrue( $this->req( 'GET', "/jetonomy/v1/conversations/{$conv}", array(), $this->a )->get_data()['data']['is_blocked'] );

		$this->chat_block( $conv, $this->a, false );
		$this->assertFalse( BlockedUser::is_blocked( $this->a, $this->b ), 'One list: unblocking in the chat unblocks the profile block.' );
	}

	public function test_a_chat_block_of_staff_is_refused_and_stores_nothing(): void {
		$conv = $this->conversation( $this->a, $this->admin_id );
		$r    = $this->chat_block( $conv, $this->a );

		$this->assertSame( 403, $r->get_status() );
		$this->assertSame( 'jetonomy_cannot_block_moderator', $r->as_error()->get_error_code() );
		$this->assertFalse( BlockedUser::is_blocked( $this->a, $this->admin_id ) );
		$this->assertSame( 0, $this->flag_of( $conv, $this->admin_id ) );
	}

	public function test_hook_fires_only_on_a_real_change(): void {
		$conv  = $this->conversation( $this->a, $this->b );
		$fired = did_action( 'jetonomy_pro_conversation_blocked' );
		$this->chat_block( $conv, $this->a );
		$this->chat_block( $conv, $this->a );
		$this->assertSame( $fired + 1, did_action( 'jetonomy_pro_conversation_blocked' ) );
		$this->chat_block( $conv, $this->a, false );
		$this->chat_block( $conv, $this->a, false );
		$this->assertSame( $fired + 2, did_action( 'jetonomy_pro_conversation_blocked' ) );
	}

	public function test_unblock_clears_a_flag_an_older_version_left(): void {
		$conv = $this->conversation( $this->a, $this->b );
		$this->flag( $conv, $this->b, 1 );

		$this->assertSame( 403, $this->send( $conv, $this->b )->get_status(), 'An unmigrated flag still refuses the blocked member.' );
		$this->chat_block( $conv, $this->a, false );
		$this->assertSame( 0, $this->flag_of( $conv, $this->b ) );
		$this->assertSame( 201, $this->send( $conv, $this->b )->get_status() );
	}

	public function test_migration_converts_flags_clears_them_and_can_run_again(): void {
		$c1    = $this->conversation( $this->a, $this->b );
		$other = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$c2    = $this->conversation( $this->a, $other );
		$c3    = $this->conversation( $this->a, $this->admin_id );
		$this->flag( $c1, $this->b, 1 ); // a blocked b.
		$this->flag( $c2, $this->a, 1 ); // other blocked a.
		$this->flag( $c3, $this->admin_id, 1 ); // a blocked staff: Free refuses it.

		// One conversation per slice proves the cursor walks them all.
		$total = array(
			'converted' => 0,
			'skipped'   => 0,
		);
		$after = 0;
		do {
			$slice               = Model::migrate_blocks_slice( $after, 1 );
			$after               = $slice['last'];
			$total['converted'] += $slice['converted'];
			$total['skipped']   += $slice['skipped'];
		} while ( $slice['more'] );

		$this->assertSame( array( 2, 1 ), array( $total['converted'], $total['skipped'] ) );
		$this->assertTrue( BlockedUser::is_blocked( $this->a, $this->b ) );
		$this->assertTrue( BlockedUser::is_blocked( $other, $this->a ) );
		$this->assertFalse( BlockedUser::is_blocked( $this->a, $this->admin_id ) );
		foreach ( array( array( $c1, $this->b ), array( $c2, $this->a ), array( $c3, $this->admin_id ) ) as [ $c, $u ] ) {
			$this->assertSame( 0, $this->flag_of( $c, $u ) );
		}

		$again = Model::migrate_blocks_slice( 0 );
		$this->assertSame( array( false, 0, 0 ), array( $again['more'], $again['converted'], $again['skipped'] ), 'A second run finds nothing and changes nothing.' );
		$this->assertSame( 1, BlockedUser::count_by_blocker( $this->a ) );
	}

	public function test_upgrade_job_runs_from_an_older_version_only(): void {
		$conv = $this->conversation( $this->a, $this->b );
		$this->flag( $conv, $this->b, 1 );
		$ext = new Extension();

		$this->assertFalse( $ext->upgrade_jobs( '2.2.0' ), 'A site already on 2.2.0 has nothing to convert.' );
		$this->assertFalse( BlockedUser::is_blocked( $this->a, $this->b ) );

		$this->assertFalse( $ext->upgrade_jobs( '2.1.0' ), 'One slice is enough here, so no further pass is asked for.' );
		$this->assertTrue( BlockedUser::is_blocked( $this->a, $this->b ) );
		$this->assertFalse( get_option( Extension::BLOCKS_CURSOR ) );
	}

	public function test_a_blocked_authors_reply_is_scrubbed_from_the_tree_without_a_private_tombstone(): void {
		$cat   = (int) Category::create(
			array(
				'name' => 'C',
				'slug' => 'c-' . uniqid(),
			)
		);
		$space = (int) Space::create(
			array(
				'title'       => 'S',
				'slug'        => 's-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
			)
		);
		$post  = (int) Post::create(
			array(
				'space_id'  => $space,
				'author_id' => $this->a,
				'title'     => 'T',
				'content'   => '<p>q</p>',
				'status'    => 'publish',
			)
		);
		$bad   = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $this->b,
				'content'   => '<p>BLOCKED-BODY</p>',
				'status'    => 'publish',
			)
		);
		$child = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $this->admin_id,
				'parent_id' => $bad,
				'content'   => '<p>CHILD-BODY</p>',
				'status'    => 'publish',
			)
		);

		$conv = $this->conversation( $this->a, $this->b );
		$this->chat_block( $conv, $this->a ); // The chat block, not BlockedUser::block() directly.

		wp_set_current_user( $this->a );
		Cache::reset_memos();
		$tree = Reply::get_threaded( $post );
		$this->assertSame( $bad, (int) $tree[0]->id );
		$this->assertTrue( (bool) $tree[0]->is_blocked_author );
		$this->assertSame( '', (string) $tree[0]->content, 'The blocked body must never reach the blocker.' );
		$this->assertEmpty( $tree[0]->is_private_hidden ?? false, 'No private tombstone is needed for a blocked author.' );
		$this->assertSame( $child, (int) $tree[0]->children[0]->id, 'A blocked parent must not orphan an innocent reply.' );
		$this->assertStringContainsString( 'CHILD-BODY', (string) $tree[0]->children[0]->content );
	}
}
