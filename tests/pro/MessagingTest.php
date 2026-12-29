<?php
/**
 * Integration tests for the Private Messaging Pro extension.
 *
 * All tests exercise the REST endpoints defined by
 * Jetonomy_Pro\Extensions\Private_Messaging\Extension via rest_do_request()
 * so the full permission-callback / validation / DB stack is exercised.
 *
 * The entire class is skipped when Jetonomy Pro is not active, so these
 * tests are safely included in the default suite and will simply report
 * "skipped" in CI environments that only have the free plugin.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\UserProfile;
use Jetonomy\DB\Schema;

class MessagingTest extends WP_UnitTestCase {

	/** @var WP_REST_Server */
	private WP_REST_Server $server;

	/** @var int Admin user who can always send messages (manage_options bypass). */
	private int $admin_id;

	/** @var int Subscriber with trust_level >= 1 set explicitly. */
	private int $sender_id;

	/** @var int Subscriber who receives the conversation. */
	private int $recipient_id;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			return; // Individual tests will call markTestSkipped().
		}
	}

	public function set_up(): void {
		parent::set_up();

		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active — messaging tests skipped.' );
		}

		Schema::create_tables();

		// Enable the extension and fake a valid lifetime license so boot() runs.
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

		// Ensure the Pro messaging tables exist and boot the extension so
		// REST routes are registered before rest_api_init fires.
		if ( class_exists( 'Jetonomy_Pro\Extensions\Private_Messaging\Extension' ) ) {
			$ext = new \Jetonomy_Pro\Extensions\Private_Messaging\Extension();
			$ext->activate();
			$ext->boot();
		}

		// Bootstrap REST server.
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		// Create users.
		$this->admin_id     = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$this->sender_id    = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->recipient_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		// Grant the sender trust_level 1 so they pass the messaging gate.
		global $wpdb;
		$profiles_table = $wpdb->prefix . 'jt_user_profiles';
		// Ensure profile rows exist then set trust level.
		UserProfile::find_or_create( $this->sender_id );
		UserProfile::find_or_create( $this->recipient_id );
		$wpdb->update( $profiles_table, array( 'trust_level' => 1 ), array( 'user_id' => $this->sender_id ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Dispatch a REST request and return the response.
	 *
	 * @param string   $method  HTTP method.
	 * @param string   $route   Full route including namespace, e.g. '/jetonomy/v1/conversations'.
	 * @param array    $params  Body params for POST/PATCH, query params for GET.
	 * @param int|null $user_id User to authenticate as, or null for guest.
	 */
	private function do_request( string $method, string $route, array $params = array(), ?int $user_id = null ): \WP_REST_Response {
		wp_set_current_user( $user_id ?? 0 );

		$request = new WP_REST_Request( $method, $route );

		if ( in_array( $method, array( 'POST', 'PATCH' ), true ) ) {
			$request->set_body_params( $params );
		} else {
			foreach ( $params as $k => $v ) {
				$request->set_param( $k, $v );
			}
		}

		return $this->server->dispatch( $request );
	}

	// -------------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------------

	/**
	 * Creating a conversation with a valid recipient must return 201 and
	 * include a conversation_id in the response body.
	 */
	/**
	 * A member paused for deletion is hidden, so naming them by id does not start a conversation with them.
	 */
	public function test_paused_member_is_not_a_valid_recipient(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		$filed = \Jetonomy\Privacy::request_account_deletion( get_userdata( $this->recipient_id ) );
		wp_set_current_user( $this->recipient_id ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		$this->assertTrue( \Jetonomy\Privacy::is_paused( $this->recipient_id ) );
		get_userdata( $this->sender_id )->add_cap( 'jetonomy_moderate' ); // Past the trust gate; not a site admin, who sees paused members.

		$response = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id ),
				'message'       => 'Hello',
			),
			$this->sender_id
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'jetonomy_validation', $response->get_data()['code'] ?? '' );
	}

	/**
	 * A thread that existed before the pause no longer delivers to (or notifies) the paused member, and the composer's
	 * typeahead does not offer them. Cancel restores both.
	 */
	public function test_paused_member_gets_no_messages_in_an_existing_thread_or_suggestions(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		$create = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id ),
				'message'       => 'Before the pause.',
			),
			$this->admin_id
		);
		$conv_id = (int) $create->get_data()['conversation_id'];
		// The sender joins the thread and shares a space with the recipient (the typeahead's scope).
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'jt_pro_conversation_participants',
			array(
				'conversation_id' => $conv_id,
				'user_id'         => $this->sender_id,
			)
		);
		$space = (int) Space::create( array( 'title' => 'Shared ' . wp_rand( 1000, 9999 ), 'visibility' => 'public' ) );
		\Jetonomy\Models\SpaceMember::add( $space, $this->sender_id );
		\Jetonomy\Models\SpaceMember::add( $space, $this->recipient_id );
		wp_update_user( array( 'ID' => $this->recipient_id, 'display_name' => 'Pausedperson' ) );
		\Jetonomy\Cache::delete( "profile:{$this->sender_id}" ); // set_up raised the trust level past the cached row.

		$filed = \Jetonomy\Privacy::request_account_deletion( get_userdata( $this->recipient_id ) );
		wp_set_current_user( $this->recipient_id ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );

		$send = $this->do_request( 'POST', "/jetonomy/v1/conversations/{$conv_id}/messages", array( 'content' => 'After.' ), $this->sender_id );
		$this->assertSame( 403, $send->get_status() );
		$ids = static fn( $r ) => array_map( static fn( $row ) => (int) $row['id'], (array) $r->get_data() );
		$this->assertNotContains( $this->recipient_id, $ids( $this->do_request( 'GET', '/jetonomy/v1/messaging/recipient-suggestions', array( 'q' => 'Pausedperson' ), $this->sender_id ) ) );

		\Jetonomy\Privacy::cancel_account_deletion( $this->recipient_id );
		$this->assertSame( 201, $this->do_request( 'POST', "/jetonomy/v1/conversations/{$conv_id}/messages", array( 'content' => 'Back.' ), $this->sender_id )->get_status() );
		$this->assertContains( $this->recipient_id, $ids( $this->do_request( 'GET', '/jetonomy/v1/messaging/recipient-suggestions', array( 'q' => 'Pausedperson' ), $this->sender_id ) ) );
	}

	public function test_create_conversation_returns_201_with_conversation_id(): void {
		$response = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id ),
				'message'       => 'Hello, this is the first message.',
			),
			$this->admin_id
		);

		$this->assertEquals( 201, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey(
			'conversation_id',
			$data,
			'Response must include conversation_id key.'
		);
		$this->assertGreaterThan(
			0,
			(int) $data['conversation_id'],
			'conversation_id must be a positive integer.'
		);
	}

	/**
	 * After a conversation exists, the sender can post a follow-up message
	 * to the conversation thread. The response must be 201.
	 */
	public function test_send_message_to_conversation_returns_201(): void {
		// First create a conversation as admin (bypasses trust gate).
		$create = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id ),
				'message'       => 'Opening message.',
			),
			$this->admin_id
		);

		$this->assertContains(
			$create->get_status(),
			array( 200, 201 ),
			'Conversation creation must succeed before sending a message.'
		);

		$conv_id = (int) $create->get_data()['conversation_id'];

		// Send a follow-up message as the same admin user.
		$response = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$conv_id}/messages",
			array( 'content' => 'A follow-up message.' ),
			$this->admin_id
		);

		$this->assertEquals(
			201,
			$response->get_status(),
			'Sending a message to an existing conversation must return 201.'
		);
	}

	/**
	 * A user who is not a participant in a conversation must receive the
	 * same 404 as for a conversation that does not exist.
	 */
	public function test_non_participant_cannot_read_conversation(): void {
		// Admin creates a conversation between admin and recipient only.
		$create = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id ),
				'message'       => 'Private message.',
			),
			$this->admin_id
		);

		$this->assertContains( $create->get_status(), array( 200, 201 ) );

		$conv_id = (int) $create->get_data()['conversation_id'];

		// Outsider: sender_id was not invited to this conversation.
		$response = $this->do_request(
			'GET',
			"/jetonomy/v1/conversations/{$conv_id}",
			array(),
			$this->sender_id
		);

		$this->assertEquals(
			404,
			$response->get_status(),
			'A non-participant must get the same 404 as a missing conversation.'
		);
	}

	/**
	 * GET /conversations for a logged-in user must return a response that
	 * contains a "data" key holding an array (even if empty).
	 */
	public function test_list_conversations_returns_data_array(): void {
		$response = $this->do_request(
			'GET',
			'/jetonomy/v1/conversations',
			array(),
			$this->admin_id
		);

		$this->assertEquals( 200, $response->get_status() );

		$body = $response->get_data();
		$this->assertArrayHasKey(
			'data',
			$body,
			'Response must include a "data" key.'
		);
		$this->assertIsArray(
			$body['data'],
			'"data" must be an array.'
		);
	}

	// -------------------------------------------------------------------------
	// WS3-C — Conversation actions: mute / archive / leave / block
	// -------------------------------------------------------------------------

	/**
	 * Helper: create a direct conversation between admin and recipient and
	 * return its ID. Skips the test cleanly if creation fails.
	 */
	private function create_direct_conversation(): int {
		$response = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id ),
				'message'       => 'Direct convo for action test.',
			),
			$this->admin_id
		);
		$this->assertContains( $response->get_status(), array( 200, 201 ) );
		return (int) $response->get_data()['conversation_id'];
	}

	/**
	 * Helper: create a group conversation between admin, recipient, and sender.
	 */
	private function create_group_conversation(): int {
		$response = $this->do_request(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $this->recipient_id, $this->sender_id ),
				'message'       => 'Group convo for action test.',
				'title'         => 'Action Test Group',
			),
			$this->admin_id
		);
		$this->assertContains( $response->get_status(), array( 200, 201 ) );
		return (int) $response->get_data()['conversation_id'];
	}

	/**
	 * POST /conversations/{id}/mute flips is_muted and the conversation
	 * payload reflects the new state.
	 */
	public function test_mute_endpoint_toggles_state(): void {
		$conv_id = $this->create_direct_conversation();

		$response = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$conv_id}/mute",
			array( 'muted' => true ),
			$this->admin_id
		);

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data()['data'] ?? array();
		$this->assertTrue(
			(bool) ( $data['is_muted'] ?? false ),
			'Conversation must surface is_muted=true after muting.'
		);

		// Unmute round-trip.
		$response = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$conv_id}/mute",
			array( 'muted' => false ),
			$this->admin_id
		);
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data()['data'] ?? array();
		$this->assertFalse(
			(bool) ( $data['is_muted'] ?? true ),
			'Conversation must surface is_muted=false after unmuting.'
		);
	}

	/**
	 * POST /conversations/{id}/archive moves the conversation out of the
	 * default list and into ?filter=archived.
	 */
	public function test_archive_endpoint_moves_conversation_to_archived_filter(): void {
		$conv_id = $this->create_direct_conversation();

		$archive = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$conv_id}/archive",
			array( 'archived' => true ),
			$this->admin_id
		);
		$this->assertEquals( 200, $archive->get_status() );

		// Default (active) list — should NOT contain the conv.
		$active     = $this->do_request( 'GET', '/jetonomy/v1/conversations', array(), $this->admin_id );
		$active_ids = array_column( $active->get_data()['data'] ?? array(), 'id' );
		$this->assertNotContains(
			$conv_id,
			$active_ids,
			'Archived conversation must not appear in the default list.'
		);

		// Archived list — should contain the conv.
		$archived     = $this->do_request( 'GET', '/jetonomy/v1/conversations', array( 'filter' => 'archived' ), $this->admin_id );
		$archived_ids = array_column( $archived->get_data()['data'] ?? array(), 'id' );
		$this->assertContains(
			$conv_id,
			$archived_ids,
			'Archived conversation must appear under ?filter=archived.'
		);
	}

	/**
	 * POST /conversations/{id}/leave is rejected for direct conversations
	 * and accepted (with system message) for group conversations.
	 */
	public function test_leave_endpoint_group_only(): void {
		// Direct: 400.
		$direct_id = $this->create_direct_conversation();
		$direct    = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$direct_id}/leave",
			array(),
			$this->admin_id
		);
		$this->assertEquals(
			400,
			$direct->get_status(),
			'Leave on a direct conversation must return 400.'
		);

		// Group: success, and conversation drops from the default list.
		$group_id = $this->create_group_conversation();
		$leave    = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$group_id}/leave",
			array(),
			$this->admin_id
		);
		$this->assertEquals( 200, $leave->get_status() );

		$listing = $this->do_request( 'GET', '/jetonomy/v1/conversations', array(), $this->admin_id );
		$ids     = array_column( $listing->get_data()['data'] ?? array(), 'id' );
		$this->assertNotContains(
			$group_id,
			$ids,
			'Left group must not appear in the default conversations list.'
		);

		// A system message announcing the departure must exist in the thread.
		global $wpdb;
		$msg_table = $wpdb->prefix . 'jt_pro_messages';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$system_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$msg_table} WHERE conversation_id = %d AND is_system = 1",
				$group_id
			)
		);
		$this->assertGreaterThanOrEqual(
			1,
			$system_count,
			'Leaving a group must insert at least one system message into the thread.'
		);
	}

	/**
	 * Leaving inserts a system message, which no member sent, so it must not
	 * fire jetonomy_pro_message_sent; a real message still does. Basecamp 10462570276.
	 */
	public function test_leave_system_message_does_not_fire_message_sent(): void {
		$group_id = $this->create_group_conversation();

		$before = did_action( 'jetonomy_pro_message_sent' );
		$this->do_request( 'POST', "/jetonomy/v1/conversations/{$group_id}/leave", array(), $this->admin_id );
		$this->assertSame(
			$before,
			did_action( 'jetonomy_pro_message_sent' ),
			'Leaving a conversation must not count as sending a message.'
		);

		$direct_id = $this->create_direct_conversation();
		$before    = did_action( 'jetonomy_pro_message_sent' );
		$this->do_request( 'POST', "/jetonomy/v1/conversations/{$direct_id}/messages", array( 'content' => 'Still here.' ), $this->admin_id );
		$this->assertSame(
			$before + 1,
			did_action( 'jetonomy_pro_message_sent' ),
			'A member-written message must still fire jetonomy_pro_message_sent.'
		);
	}

	/**
	 * POST /conversations/{id}/block is rejected for group conversations
	 * and toggles is_blocked for direct conversations.
	 */
	public function test_block_endpoint_direct_only(): void {
		// Group: 400.
		$group_id = $this->create_group_conversation();
		$bad      = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$group_id}/block",
			array( 'blocked' => true ),
			$this->admin_id
		);
		$this->assertEquals(
			400,
			$bad->get_status(),
			'Block on a group conversation must return 400.'
		);

		// Direct: success.
		$direct_id = $this->create_direct_conversation();
		$ok        = $this->do_request(
			'POST',
			"/jetonomy/v1/conversations/{$direct_id}/block",
			array( 'blocked' => true ),
			$this->admin_id
		);
		$this->assertEquals( 200, $ok->get_status() );

		$data = $ok->get_data()['data'] ?? array();
		$this->assertTrue(
			(bool) ( $data['is_blocked'] ?? false ),
			'Direct conversation must surface is_blocked=true after blocking.'
		);

		// The chat block is Free's BlockedUser row (admin -> recipient), not a row flag.
		$this->assertTrue( \Jetonomy\Models\BlockedUser::is_blocked( $this->admin_id, $this->recipient_id ) );
	}

	/**
	 * The four action endpoints must require an authenticated request — an
	 * anonymous caller hits the REST_Auth nonce/login gate before reaching
	 * the handler.
	 */
	public function test_action_endpoints_reject_anonymous(): void {
		$conv_id = $this->create_direct_conversation();

		foreach ( array( 'mute', 'archive', 'block' ) as $action ) {
			$response = $this->do_request(
				'POST',
				"/jetonomy/v1/conversations/{$conv_id}/{$action}",
				array(),
				null // anonymous.
			);
			$this->assertContains(
				$response->get_status(),
				array( 401, 403 ),
				"Anonymous POST to /{$action} must be rejected (got {$response->get_status()})."
			);
		}
	}

	// Messages the member sent stay in the other person's conversation, shown as from a deleted account (sender 0),
	// whether they deleted their own account or an admin did (Account Deletion Standard, owner 2026-12-28). In both,
	// no notice or "left the conversation" line names them.
	public function test_account_deletion_and_the_members_messages(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'jt_pro_';
		foreach ( array( true, false ) as $own ) {
			$mia  = self::factory()->user->create( array( 'role' => 'subscriber', 'display_name' => 'Mia Zebrafinch' ) );
			$anna = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			$bob  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			$room = (int) \Jetonomy\Models\Space::create( array( 'title' => 'Room ' . wp_generate_password( 8, false ), 'visibility' => 'public' ) );
			foreach ( array( $mia, $anna, $bob ) as $member ) {
				\Jetonomy\Models\SpaceMember::add( $room, $member );
				UserProfile::find_or_create( $member );
				$wpdb->update( $wpdb->prefix . 'jt_user_profiles', array( 'trust_level' => 1 ), array( 'user_id' => $member ) ); // phpcs:ignore WordPress.DB
			}
			wp_cache_flush();
			$new  = fn( int $from, array $to, string $text ): int => (int) ( $this->do_request( 'POST', '/jetonomy/v1/conversations', array( 'recipient_ids' => $to, 'title' => 'G', 'message' => $text ), $from )->get_data()['conversation_id'] ?? 0 );
			$both  = $new( $anna, array( $mia ), 'Anna words' );
			$this->assertSame( 201, $this->do_request( 'POST', "/jetonomy/v1/conversations/{$both}/messages", array( 'content' => 'Mia secret' ), $mia )->get_status() );
			$alone = $new( $mia, array( $bob ), 'Mia alone' );
			$group = $new( $anna, array( $mia, $bob ), 'Anna group' );
			$this->do_request( 'POST', "/jetonomy/v1/conversations/{$group}/leave", array(), $mia );
			$this->assertNotContains( 0, array( $both, $alone, $group ) );

			if ( $own ) {
				$request = \Jetonomy\Privacy::request_account_deletion( get_userdata( $mia ) )['request_id'];
				wp_set_current_user( $mia ); // The emailed link counts only when opened signed in as the member.
				do_action( 'user_request_action_confirmed', $request );
				update_user_option( $mia, \Jetonomy\Privacy::PAUSE_OPTION, time() - 1 );
			} else {
				wp_delete_user( $mia );
			}
			for ( $i = 0; $i < 20; $i++ ) {
				do_action( \Jetonomy\Privacy::ERASE_HOOK, $mia, get_current_blog_id() );
			}
			$this->assertFalse( get_userdata( $mia ), 'The account should be gone.' );

			// phpcs:disable WordPress.DB
			$words = (string) $wpdb->get_var( "SELECT GROUP_CONCAT(content) FROM {$p}messages WHERE conversation_id IN ({$both},{$alone},{$group})" )
				. $wpdb->get_var( "SELECT GROUP_CONCAT(last_message_preview) FROM {$p}conversations WHERE id IN ({$both},{$alone},{$group})" );
			$this->assertStringNotContainsString( 'Zebrafinch', $words . $wpdb->get_var( 'SELECT GROUP_CONCAT(message) FROM ' . \Jetonomy\table( 'notifications' ) ) );
			$this->assertStringContainsString( 'Anna words', $words );
			$how = $own ? 'own deletion' : 'admin deletion';
			$this->assertStringContainsString( 'Mia secret', $words, $how );
			$this->assertStringContainsString( 'Mia alone', $words, "$how: the other person keeps the conversation" );
			$this->assertNotNull( $wpdb->get_row( "SELECT id FROM {$p}conversations WHERE id = {$alone}" ), $how );
			$this->assertSame( '0', $wpdb->get_var( "SELECT sender_id FROM {$p}messages WHERE content = 'Mia secret' ORDER BY id DESC LIMIT 1" ), "$how: from a deleted account" );
			$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}messages WHERE sender_id = %d", $mia ) ), $how );
			// phpcs:enable WordPress.DB

			// The one-to-one conversation stays readable for Bob, but nothing more goes into it; the group goes on.
			$this->assertSame( 200, $this->do_request( 'GET', "/jetonomy/v1/conversations/{$alone}", array(), $bob )->get_status(), $how );
			$sent = $this->do_request( 'POST', "/jetonomy/v1/conversations/{$alone}/messages", array( 'content' => 'Hello?' ), $bob );
			$this->assertSame( 403, $sent->get_status(), $how );
			$this->assertSame( 'jetonomy_recipient_deleted', $sent->get_data()['code'] ?? '', $how );
			$this->assertSame( 201, $this->do_request( 'POST', "/jetonomy/v1/conversations/{$group}/messages", array( 'content' => 'Still here' ), $anna )->get_status(), $how );
			// phpcs:disable WordPress.DB
			// phpcs:enable WordPress.DB
		}
	}
}
