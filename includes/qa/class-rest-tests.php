<?php
/**
 * Phase 1: REST Round-Trip Tests
 *
 * Exercises every core action through rest_do_request() — the same code path
 * the browser uses. Every test checks the HTTP status code AND at least one
 * key in the response body. All created objects are cleaned up in reverse
 * order at the end of run().
 *
 * @package Jetonomy\QA
 * @since   1.0.0
 */

namespace Jetonomy\QA;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\table;

class REST_Tests {

	/**
	 * Count of passed tests.
	 *
	 * @var int
	 */
	private int $pass = 0;

	/**
	 * Count of failed tests.
	 *
	 * @var int
	 */
	private int $fail = 0;

	/**
	 * Count of checks that could not run.
	 *
	 * @var int
	 */
	private int $skipped = 0;

	/**
	 * Cleanup stack — items pushed during the run and processed in reverse order.
	 *
	 * Each entry: [ 'type' => string, 'id' => int, ... ]
	 *
	 * @var array<int, array<string,mixed>>
	 */
	private array $cleanup = array();

	/**
	 * Post fixture created by H48, reused as H49's reply parent.
	 *
	 * @var int
	 */
	private int $h48_post_id = 0;

	/**
	 * WordPress administrator ID (user ID 1 or first admin found).
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Subscriber (TL0) test user created for permission tests.
	 *
	 * @var int
	 */
	private int $test_user_id;

	/**
	 * The active space used as the fixture for all tests.
	 *
	 * @var object
	 */
	private object $space;

	/**
	 * A second active space (for move tests). May be the same as $space if only
	 * one space exists, in which case move tests are skipped gracefully.
	 *
	 * @var object|null
	 */
	private ?object $other_space = null;

	/**
	 * ID of the primary test post created in Group A.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	/**
	 * ID of the primary test reply created in Group B.
	 *
	 * @var int
	 */
	private int $reply_id = 0;

	/**
	 * ID of the second test reply (used for split).
	 *
	 * @var int
	 */
	private int $reply2_id = 0;

	/**
	 * ID of the post created by the split action.
	 *
	 * @var int
	 */
	private int $split_post_id = 0;

	/**
	 * Admin bio before we change it — restored on cleanup.
	 *
	 * @var string
	 */
	private string $original_bio = '';

	// ──────────────────────────────────────────────────────────────────────────
	// Public API
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Run all Phase-1 REST tests.
	 *
	 * Sets up fixtures, runs test groups A–G, then cleans up.
	 *
	 * @return array{ pass: int, fail: int, skipped: int }
	 */
	public function run(): array {
		$this->setup();

		if ( ! isset( $this->space ) ) {
			\WP_CLI::warning( '  [REST] No active space found — skipping REST tests. Run demo-seed first.' );
			return array( 'pass' => 0, 'fail' => 1, 'skipped' => 0 );
		}

		$this->run_group_a();
		$this->run_group_b();
		$this->run_group_c();
		$this->run_group_d();
		$this->run_group_e();
		$this->run_group_f();
		$this->run_group_g();
		$this->run_group_i_mobile_api();
		$this->run_group_j_blocks();
		$this->run_group_k_delete_account();
		$this->test_subscriber_actions();
		$this->test_approval_lifecycle_AP();
		$this->test_ajax_reorder_spaces_X4();
		$this->test_hook_jetonomy_post_publish_transition_H48();
		$this->test_hook_jetonomy_reply_publish_transition_H49();
		$this->test_ajax_generate_invite_X1();
		$this->test_ajax_list_invites_X2();
		$this->test_ajax_revoke_invite_X3();
		$this->test_extension_only_update_XF1();

		$this->cleanup();

		// Restore admin as the current user.
		wp_set_current_user( $this->admin_id );

		return array( 'pass' => $this->pass, 'fail' => $this->fail, 'skipped' => $this->skipped );
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Setup
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Resolve admin ID, find a fixture space, create the TL0 test user.
	 */
	private function setup(): void {
		global $wpdb;

		// Resolve admin.
		// A throwaway administrator, so fixtures never author as, or award reputation / gamification points to, the real admin.
		$suffix         = uniqid( '', false );
		$this->admin_id = (int) wp_insert_user( array( 'user_login' => 'jt_qa_rt_admin_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'rt-admin-' . $suffix . '@example.test', 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );

		// Find an active space. Prefer a PUBLIC + open-join space so the
		// low-trust / non-member participation tests (C14 downvote, H35 post,
		// H37 vote) exercise their intended behaviour. A private space is
		// members-only (Permission_Engine layer 2), so picking the first active
		// space blindly made those tests fail with a correct 403 whenever the
		// site's first space happened to be private. Fall back to any active
		// space if the install has no public+open one.
		$spaces_tbl = table( 'spaces' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$space = $wpdb->get_row( "SELECT * FROM {$spaces_tbl} WHERE status = 'active' AND visibility = 'public' AND join_policy = 'open' ORDER BY id LIMIT 1" );
		if ( ! $space ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$space = $wpdb->get_row( "SELECT * FROM {$spaces_tbl} WHERE status = 'active' LIMIT 1" );
		}
		if ( ! $space ) {
			return; // run() will detect this and bail.
		}
		$this->space = $space;

		// Try to find a second distinct space for move tests.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$other = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM {$spaces_tbl} WHERE status = 'active' AND id != %d LIMIT 1",
				(int) $this->space->id
			)
		);
		$this->other_space = $other ?: null;

		// Stash admin's current bio so we can restore it.
		$profile            = \Jetonomy\Models\UserProfile::find_or_create( $this->admin_id );
		$this->original_bio = $profile->bio ?? '';

		// Create TL0 subscriber for permission tests.
		$ts                 = time();
		$uid                = wp_insert_user( array(
			'user_login'   => 'jt_qa_tl0_' . $ts,
			'user_pass'    => wp_generate_password( 16 ),
			'user_email'   => 'jt-qa-tl0-' . $ts . '@test.local',
			'role'         => 'subscriber',
			'display_name' => 'QA Test User',
		) );
		$this->test_user_id = ( $uid && ! is_wp_error( $uid ) ) ? (int) $uid : 0;
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group A — Post CRUD
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Tests 1–7: post create, edit, pin/unpin, close, move.
	 */
	private function run_group_a(): void {
		\WP_CLI::log( '  Group A: Post CRUD' );

		$space_id  = (int) $this->space->id;
		$title     = 'QA REST Post ' . time();

		// 1. Create post.
		$r = $this->rest( 'POST', "/spaces/{$space_id}/posts", array(
			'title'   => $title,
			'content' => '<p>REST QA test post content.</p>',
			'type'    => 'discussion',
		) );
		$data = $r->get_data();
		$this->check( 'A1: POST /spaces/{id}/posts → 201', 201 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'A1: response has id', ! empty( $data['id'] ), 'missing id' );
		$this->check( 'A1: response has slug', ! empty( $data['slug'] ), 'missing slug' );
		$this->check( 'A1: response has title', ! empty( $data['title'] ), 'missing title' );

		if ( empty( $data['id'] ) ) {
			// Without a post ID the remaining groups cannot run.
			$this->check( 'A1: post created (fatal — aborting group A)', false, wp_json_encode( $data ) );
			return;
		}

		$this->post_id = (int) $data['id'];
		$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $this->post_id );

		// 2. Edit post.
		$r = $this->rest( 'PATCH', "/posts/{$this->post_id}", array(
			'content' => '<p>REST QA edited content.</p>',
		) );
		$data = $r->get_data();
		$this->check( 'A2: PATCH /posts/{id} → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'A2: content was updated', isset( $data['id'] ), 'response missing id' );

		// 3. Pin post (first call → sticky=true).
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/pin" );
		$data = $r->get_data();
		$this->check( 'A3: POST /posts/{id}/pin → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'A3: is_sticky = true after pin', ! empty( $data['is_sticky'] ), 'is_sticky was not true' );

		// 4. Unpin (second call toggles back).
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/pin" );
		$data = $r->get_data();
		$this->check( 'A4: POST /posts/{id}/pin (toggle) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'A4: is_sticky = false after unpin', empty( $data['is_sticky'] ), 'is_sticky was not false' );

		// 5. Close post.
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/close" );
		$data = $r->get_data();
		$this->check( 'A5: POST /posts/{id}/close → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'A5: is_closed = true', ! empty( $data['is_closed'] ), 'is_closed was not true' );

		// Re-open via direct DB — no REST re-open endpoint exists (close is one-way).
		// This is necessary so Group B can create replies on the same post.
		global $wpdb;
		$posts_tbl = table( 'posts' );
		$wpdb->update( $posts_tbl, array( 'is_closed' => 0 ), array( 'id' => $this->post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// 6+7. Move post (requires a second space).
		if ( $this->other_space ) {
			$target_id = (int) $this->other_space->id;

			// 6. Move to other space.
			$r = $this->rest( 'POST', "/posts/{$this->post_id}/move", array(
				'target_space_id' => $target_id,
			) );
			$data = $r->get_data();
			$this->check( 'A6: POST /posts/{id}/move → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
			$this->check( 'A6: space_id changed in response', isset( $data['space_id'] ) && (int) $data['space_id'] === $target_id, "space_id={$data['space_id']}" );

			// 7. Move back.
			$r = $this->rest( 'POST', "/posts/{$this->post_id}/move", array(
				'target_space_id' => $space_id,
			) );
			$data = $r->get_data();
			$this->check( 'A7: POST /posts/{id}/move back → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
			$this->check( 'A7: space_id restored', isset( $data['space_id'] ) && (int) $data['space_id'] === $space_id, "space_id={$data['space_id']}" );
		} else {
			$this->skip( 'A6: move post', 'only one active space' );
			$this->skip( 'A7: move post back', 'precondition not met' );
		}
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group B — Reply CRUD
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Tests 8–12: reply create, edit, accept, split.
	 */
	private function run_group_b(): void {
		\WP_CLI::log( '  Group B: Reply CRUD' );

		if ( ! $this->post_id ) {
			$this->check( 'B: skipped — no post_id from Group A', false );
			return;
		}

		// 8. Create reply.
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/replies", array(
			'content' => '<p>REST QA reply content.</p>',
		) );
		$data = $r->get_data();
		$this->check( 'B8: POST /posts/{id}/replies → 201', 201 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'B8: response has id', ! empty( $data['id'] ), 'missing id' );

		if ( empty( $data['id'] ) ) {
			$this->check( 'B8: reply created (fatal — aborting group B)', false, wp_json_encode( $data ) );
			return;
		}

		$this->reply_id  = (int) $data['id'];
		$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => $this->reply_id );

		// 9. Edit reply.
		$r = $this->rest( 'PATCH', "/replies/{$this->reply_id}", array(
			'content' => '<p>REST QA edited reply.</p>',
		) );
		$data = $r->get_data();
		$this->check( 'B9: PATCH /replies/{id} → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'B9: response has id', isset( $data['id'] ), 'response missing id' );

		// 14–16. Single-item detail reads on the fixtures Group A/B created.
		// Direct tests for these endpoints, not a stem-match against Pro extension tests.
		$r    = $this->rest( 'GET', "/posts/{$this->post_id}" );
		$data = $r->get_data();
		$this->check( 'B14: GET /posts/{id} → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'B14: response id matches fixture', (int) ( $data['id'] ?? 0 ) === $this->post_id, 'id mismatch' );
		$this->check( 'B14: response has title + space_id', isset( $data['title'], $data['space_id'] ), 'missing title/space_id' );

		// 14b. The view beacon is the only view counter: it answers with a
		// `counted` flag, an immediate repeat is deduped, and a plain GET read
		// does not move view_count.
		$r    = $this->rest( 'POST', "/posts/{$this->post_id}/view" );
		$data = $r->get_data();
		$this->check( 'B14b: POST /posts/{id}/view → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'B14b: response has boolean counted', is_bool( $data['counted'] ?? null ), 'missing counted' );
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/view" );
		$this->check( 'B14b: repeat view inside the window is not counted', false === ( $r->get_data()['counted'] ?? null ), 'repeat was counted' );
		$before = (int) ( \Jetonomy\Models\Post::find( $this->post_id )->view_count ?? 0 );
		$this->rest( 'GET', "/posts/{$this->post_id}" );
		$after = (int) ( \Jetonomy\Models\Post::find( $this->post_id )->view_count ?? 0 );
		$this->check( 'B14b: GET /posts/{id} does not count a view', $before === $after, "view_count {$before} -> {$after}" );

		$r    = $this->rest( 'GET', "/replies/{$this->reply_id}" );
		$data = $r->get_data();
		$this->check( 'B15: GET /replies/{id} → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'B15: response id matches fixture', (int) ( $data['id'] ?? 0 ) === $this->reply_id, 'id mismatch' );

		$r    = $this->rest( 'GET', "/users/{$this->admin_id}" );
		$data = $r->get_data();
		$this->check( 'B16: GET /users/{id} → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'B16: response has display_name + post_count', isset( $data['display_name'], $data['post_count'] ), 'missing display_name/post_count' );

		// 10. Accept reply as answer. Accepted answers are a Q&A-only workflow —
		// accept_reply() returns 400 on forum/discussion spaces by design, and the
		// shared fixture space is a discussion space. Stand up a dedicated Q&A
		// space + post + reply so this check exercises accept correctly, then
		// register all three for cleanup (reply, post, space — reversed order).
		$qa_suffix     = time();
		$qa_space      = $this->rest( 'POST', '/spaces', array(
			'title' => 'QA REST Accept Space ' . $qa_suffix,
			'type'  => 'qa',
		) );
		$qa_space_data = $qa_space->get_data();

		if ( 201 !== $qa_space->get_status() || empty( $qa_space_data['id'] ) ) {
			$this->check( 'B10: Q&A space created for accept test', false, wp_json_encode( $qa_space_data ) );
		} else {
			$qa_space_id     = (int) $qa_space_data['id'];
			$this->cleanup[] = array( 'type' => 'space_rest', 'id' => $qa_space_id );

			$qa_post    = $this->rest( 'POST', "/spaces/{$qa_space_id}/posts", array(
				'title'   => 'QA REST Accept Post ' . $qa_suffix,
				'content' => '<p>Question awaiting an accepted answer.</p>',
				'type'    => 'discussion',
			) );
			$qa_post_id = (int) ( $qa_post->get_data()['id'] ?? 0 );
			if ( $qa_post_id ) {
				$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $qa_post_id );
			}

			$qa_reply_id = 0;
			if ( $qa_post_id ) {
				$qa_reply    = $this->rest( 'POST', "/posts/{$qa_post_id}/replies", array(
					'content' => '<p>The accepted answer.</p>',
				) );
				$qa_reply_id = (int) ( $qa_reply->get_data()['id'] ?? 0 );
				if ( $qa_reply_id ) {
					$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => $qa_reply_id );
				}
			}

			if ( $qa_reply_id ) {
				$r    = $this->rest( 'POST', "/replies/{$qa_reply_id}/accept" );
				$data = $r->get_data();
				$this->check( 'B10: POST /replies/{id}/accept → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
				$this->check( 'B10: is_accepted = true', ! empty( $data['is_accepted'] ), 'is_accepted was not true' );

				// Unaccept (DELETE) — the accepted answer can be cleared.
				$r    = $this->rest( 'DELETE', "/replies/{$qa_reply_id}/accept" );
				$data = $r->get_data();
				$this->check( 'B10b: DELETE /replies/{id}/accept → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
				$this->check( 'B10b: is_accepted = false', empty( $data['is_accepted'] ), 'is_accepted was not cleared' );
			} else {
				$this->check( 'B10: Q&A accept fixture created (post + reply)', false, 'could not create post/reply in the Q&A space' );
			}
		}

		// 11. Create second reply for the split test.
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/replies", array(
			'content' => '<p>REST QA split-test reply.</p>',
		) );
		$data = $r->get_data();
		$this->check( 'B11: second reply created for split → 201', 201 === $r->get_status(), "HTTP {$r->get_status()}" );

		if ( ! empty( $data['id'] ) ) {
			$this->reply2_id = (int) $data['id'];
			$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => $this->reply2_id );

			// 12. Split second reply into a new topic.
			$r = $this->rest( 'POST', "/replies/{$this->reply2_id}/split", array(
				'title' => 'QA REST Split Topic ' . time(),
			) );
			$data = $r->get_data();
			$this->check( 'B12: POST /replies/{id}/split → 201', 201 === $r->get_status(), "HTTP {$r->get_status()}" );
			$this->check( 'B12: split response has id', ! empty( $data['id'] ), 'missing id in split response' );
			$this->check( 'B12: split response has slug', ! empty( $data['slug'] ), 'missing slug in split response' );

			if ( ! empty( $data['id'] ) ) {
				$this->split_post_id = (int) $data['id'];
				// Split post cleaned up first (before reply2).
				// We prepend to cleanup so it runs before the reply it was split from.
				array_unshift( $this->cleanup, array( 'type' => 'post_rest', 'id' => $this->split_post_id ) );
			}
		} else {
			$this->skip( 'B12: split', 'second reply not created' );
		}

		$this->test_media_B13();
		$this->test_private_reply_and_hidden_space_PV1();
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group C — Votes
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Tests 13–17: post upvote, downvote, remove, reply upvote, remove.
	 */
	private function run_group_c(): void {
		\WP_CLI::log( '  Group C: Votes' );

		if ( ! $this->post_id ) {
			$this->check( 'C: skipped — no post_id', false );
			return;
		}

		// Votes come from the TL0 test user: the admin wrote the test post and
		// reply, and your own vote never counts (C18 proves the refusal).
		$voter = $this->test_user_id ? $this->test_user_id : null;

		// 13. Upvote post.
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/vote", array( 'value' => 1 ), $voter );
		$data = $r->get_data();
		$this->check( 'C13: POST /posts/{id}/vote (up) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'C13: response has score', array_key_exists( 'score', $data ), 'missing score key' );

		// 14. Downvote post (should change or toggle score).
		// We first DELETE the existing vote so we can test a fresh downvote.
		$this->rest( 'DELETE', "/posts/{$this->post_id}/vote", array(), $voter );
		$r    = $this->rest( 'POST', "/posts/{$this->post_id}/vote", array( 'value' => -1 ), $voter );
		$data = $r->get_data();
		$this->check( 'C14: POST /posts/{id}/vote (down) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'C14: response has score', array_key_exists( 'score', $data ), 'missing score key' );

		// 15. Delete post vote (unvote).
		$r = $this->rest( 'DELETE', "/posts/{$this->post_id}/vote", array(), $voter );
		$this->check( 'C15: DELETE /posts/{id}/vote → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );

		// 18. The author's own vote is refused.
		$r = $this->rest( 'POST', "/posts/{$this->post_id}/vote", array( 'value' => 1 ), $this->admin_id );
		$this->check( 'C18: POST own post vote → 400 jetonomy_self_vote', 400 === $r->get_status() && 'jetonomy_self_vote' === ( $r->get_data()['code'] ?? '' ), "HTTP {$r->get_status()}" );

		// 16. Upvote reply.
		if ( $this->reply_id ) {
			$r = $this->rest( 'POST', "/replies/{$this->reply_id}/vote", array( 'value' => 1 ), $voter );
			$data = $r->get_data();
			$this->check( 'C16: POST /replies/{id}/vote (up) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
			$this->check( 'C16: response has score', array_key_exists( 'score', $data ), 'missing score key' );

			// 17. Delete reply vote.
			$r = $this->rest( 'DELETE', "/replies/{$this->reply_id}/vote", array(), $voter );
			$this->check( 'C17: DELETE /replies/{id}/vote → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
			wp_set_current_user( $this->admin_id );
		} else {
			$this->skip( 'C16: reply vote', 'no reply_id' );
			$this->skip( 'C17: reply unvote', 'precondition not met' );
		}
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group D — Subscriptions
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Tests 18–22: post subscribe, list, unsubscribe; space subscribe, unsubscribe.
	 */
	private function run_group_d(): void {
		\WP_CLI::log( '  Group D: Subscriptions' );

		if ( ! $this->post_id ) {
			$this->check( 'D: skipped — no post_id', false );
			return;
		}

		// 18. Subscribe to post.
		$r = $this->rest( 'POST', '/subscriptions', array(
			'object_type' => 'post',
			'object_id'   => $this->post_id,
		) );
		$data = $r->get_data();
		$ok   = in_array( $r->get_status(), array( 200, 201 ), true );
		$this->check( 'D18: POST /subscriptions (post) → 200/201', $ok, "HTTP {$r->get_status()}" );
		$this->check( 'D18: response has id', ! empty( $data['id'] ), 'missing id' );

		$post_sub_id = ! empty( $data['id'] ) ? (int) $data['id'] : 0;

		// 19. List subscriptions — verify our sub appears.
		$r = $this->rest( 'GET', '/subscriptions', array(
			'object_type' => 'post',
			'object_id'   => $this->post_id,
		) );
		$data = $r->get_data();
		$this->check( 'D19: GET /subscriptions → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'D19: response has data array', isset( $data['data'] ) && is_array( $data['data'] ), 'missing data array' );

		$found_sub = false;
		if ( isset( $data['data'] ) ) {
			foreach ( $data['data'] as $sub ) {
				if ( isset( $sub['id'] ) && (int) $sub['id'] === $post_sub_id ) {
					$found_sub = true;
					break;
				}
			}
		}
		$this->check( 'D19: subscription appears in list', $found_sub, "sub_id={$post_sub_id}" );

		// 20. Delete post subscription.
		if ( $post_sub_id ) {
			$r = $this->rest( 'DELETE', "/subscriptions/{$post_sub_id}" );
			$this->check( 'D20: DELETE /subscriptions/{id} → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		} else {
			$this->skip( 'D20: delete post sub', 'no sub_id' );
		}

		// 21. Subscribe to space.
		$space_id = (int) $this->space->id;
		$r = $this->rest( 'POST', '/subscriptions', array(
			'object_type' => 'space',
			'object_id'   => $space_id,
		) );
		$data = $r->get_data();
		$ok   = in_array( $r->get_status(), array( 200, 201 ), true );
		$this->check( 'D21: POST /subscriptions (space) → 200/201', $ok, "HTTP {$r->get_status()}" );

		$space_sub_id = ! empty( $data['id'] ) ? (int) $data['id'] : 0;

		// 22. Delete space subscription.
		if ( $space_sub_id ) {
			$r = $this->rest( 'DELETE', "/subscriptions/{$space_sub_id}" );
			$this->check( 'D22: DELETE /subscriptions/{id} (space) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		} else {
			$this->skip( 'D22: delete space sub', 'no sub_id' );
		}
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group E — Other Actions
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Tests 23–30: bookmarks, flags, profile update, notifications, space join.
	 */
	private function run_group_e(): void {
		\WP_CLI::log( '  Group E: Bookmarks / Flags / Profile / Notifications / Space Join' );

		if ( $this->post_id ) {
			// 23. Bookmark post (toggle on).
			$r = $this->rest( 'POST', '/bookmarks', array( 'post_id' => $this->post_id ) );
			$data = $r->get_data();
			$this->check( 'E23: POST /bookmarks (on) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
			$this->check( 'E23: bookmarked = true', ! empty( $data['bookmarked'] ), 'bookmarked was not true' );

			// 24. Bookmark toggle off.
			$r = $this->rest( 'POST', '/bookmarks', array( 'post_id' => $this->post_id ) );
			$data = $r->get_data();
			$this->check( 'E24: POST /bookmarks (off) → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
			$this->check( 'E24: bookmarked = false', empty( $data['bookmarked'] ), 'bookmarked was not false' );

			// 25. Create flag. Reporting your own content is server-rejected,
			// so the reporter is the TL0 test user
			// flagging the admin-authored post - same actor-switch pattern the
			// self-downvote step uses above.
			if ( $this->test_user_id ) {
				wp_set_current_user( $this->test_user_id );
			}
			$r = $this->rest( 'POST', '/flags', array(
				'object_type' => 'post',
				'object_id'   => $this->post_id,
				'reason'      => 'other',
				'description' => 'REST QA test flag',
			) );
			$data = $r->get_data();
			$ok   = in_array( $r->get_status(), array( 200, 201 ), true );
			$this->check( 'E25: POST /flags → 200/201', $ok, "HTTP {$r->get_status()}" );
			$this->check( 'E25: response has id', ! empty( $data['id'] ), 'missing id' );

			$flag_id = ! empty( $data['id'] ) ? (int) $data['id'] : 0;
			if ( $flag_id ) {
				$this->cleanup[] = array( 'type' => 'flag_db', 'id' => $flag_id );
			}

			// 25b. object_type=user - the third enum member had no coverage.
			$r = $this->rest( 'POST', '/flags', array(
				'object_type' => 'user',
				'object_id'   => $this->admin_id,
				'reason'      => 'harassment',
			) );
			$data = $r->get_data();
			$this->check( 'E25b: POST /flags (user target) → 200/201', in_array( $r->get_status(), array( 200, 201 ), true ), "HTTP {$r->get_status()}" );
			if ( ! empty( $data['id'] ) ) {
				$this->cleanup[] = array( 'type' => 'flag_db', 'id' => (int) $data['id'] );
			}

			// 25c. Nonexistent target must 404, never 201.
			$r = $this->rest( 'POST', '/flags', array(
				'object_type' => 'post',
				'object_id'   => 999999999,
				'reason'      => 'spam',
			) );
			$this->check( 'E25c: POST /flags (missing target) → 404', 404 === $r->get_status(), "HTTP {$r->get_status()}" );

			if ( $this->test_user_id ) {
				wp_set_current_user( $this->admin_id );
			}

			// 25d. Self-report is server-rejected, not just UI-hidden.
			$r = $this->rest( 'POST', '/flags', array(
				'object_type' => 'post',
				'object_id'   => $this->post_id,
				'reason'      => 'spam',
			) );
			$this->check( 'E25d: POST /flags (self-report) → 400', 400 === $r->get_status(), "HTTP {$r->get_status()}" );

			// 26. Resolve flag.
			if ( $flag_id ) {
				$r = $this->rest( 'POST', "/moderation/flags/{$flag_id}/resolve", array( 'status' => 'dismissed' ) );
				$data = $r->get_data();
				$this->check( 'E26: POST /moderation/flags/{id}/resolve → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
				$this->check( 'E26: resolved = true', ! empty( $data['resolved'] ), 'resolved was not true' );
			} else {
				$this->skip( 'E26: resolve flag', 'no flag_id' );
			}
		} else {
			$this->skip( 'E23: bookmark on', 'no post_id' );
			$this->skip( 'E24: bookmark off', 'precondition not met' );
			$this->skip( 'E25: flag', 'precondition not met' );
			$this->skip( 'E26: resolve flag', 'precondition not met' );
		}

		// 27. Update user profile (display_name via bio field).
		$r = $this->rest( 'PATCH', '/users/me', array(
			'bio' => 'REST QA test bio ' . time(),
		) );
		$data = $r->get_data();
		$this->check( 'E27: PATCH /users/me → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'E27: response has user_id or id', isset( $data['id'] ) || isset( $data['user_id'] ), 'response missing id/user_id' );

		// Queue cleanup: restore original bio.
		$this->cleanup[] = array( 'type' => 'restore_bio', 'id' => $this->admin_id );

		// 27b. Email opt-out round-trips through PATCH /users/me (1.5.0).
		// The verification reminder honours jetonomy_email_opt_out user meta;
		// this is the REST write path behind the profile master toggle.
		$r = $this->rest( 'PATCH', '/users/me', array( 'email_opt_out' => true ) );
		$set = (bool) get_user_meta( $this->admin_id, 'jetonomy_email_opt_out', true );
		$this->check( 'E27b: PATCH email_opt_out=true sets meta', 200 === $r->get_status() && $set, 'meta not set' );
		$me = $this->rest( 'GET', '/users/me' )->get_data();
		$this->check( 'E27b: GET /users/me reflects email_opt_out', ! empty( $me['email_opt_out'] ), 'GET did not echo opt-out' );
		$r = $this->rest( 'PATCH', '/users/me', array( 'email_opt_out' => false ) );
		$cleared = '' === (string) get_user_meta( $this->admin_id, 'jetonomy_email_opt_out', true );
		$this->check( 'E27b: PATCH email_opt_out=false clears meta', 200 === $r->get_status() && $cleared, 'meta not cleared' );

		// 28. Mark all notifications read.
		$r = $this->rest( 'POST', '/notifications/mark-all-read' );
		$data = $r->get_data();
		$this->check( 'E28: POST /notifications/mark-all-read → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'E28: success = true', ! empty( $data['success'] ), 'success was not true' );

		// 29. List notifications.
		$r = $this->rest( 'GET', '/notifications', array( 'limit' => 5 ) );
		$data = $r->get_data();
		$this->check( 'E29: GET /notifications → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'E29: response has data array', isset( $data['data'] ) && is_array( $data['data'] ), 'missing data array' );

		// 30. Space join as test user.
		if ( $this->test_user_id ) {
			$space_id = (int) $this->space->id;
			$r = $this->rest( 'POST', "/spaces/{$space_id}/members", array(), $this->test_user_id );
			$status = $r->get_status();
			// 200 = already member (or open join), 201 = just joined, 202 = pending approval, 409 = already member.
			$join_ok = in_array( $status, array( 200, 201, 202, 409 ), true );
			$this->check( 'E30: POST /spaces/{id}/members (join) → 200/201/202/409', $join_ok, "HTTP {$status}" );

			// Register cleanup only if actually joined (not approval/invite spaces).
			if ( in_array( $status, array( 200, 201 ), true ) ) {
				$this->cleanup[] = array( 'type' => 'space_member_db', 'space_id' => $space_id, 'user_id' => $this->test_user_id );
			}
		} else {
			$this->skip( 'E30: space join', 'test user not created' );
		}

		// 31. GET /auth/nonce — session nonce refresh (1.5.0). Backs the
		// restFetch 403-retry path; must return a verifiable wp_rest nonce
		// for the calling session. @covers GET /auth/nonce
		$r     = $this->rest( 'GET', '/auth/nonce' );
		$data  = $r->get_data();
		$nonce = is_array( $data ) ? (string) ( $data['nonce'] ?? '' ) : '';
		$this->check( 'E31: GET /auth/nonce → 200 with nonce', 200 === $r->get_status() && '' !== $nonce, "HTTP {$r->get_status()}" );
		$this->check( 'E31: refreshed nonce verifies for wp_rest', false !== wp_verify_nonce( $nonce, 'wp_rest' ), 'wp_verify_nonce failed' );

		// 31b. POST /auth/app-connect — the app-connect bridge mint step
		// (1.9.0, Wbcom App Auth standard). @covers POST /auth/app-connect
		//
		// This route is CONDITIONALLY registered, and which branch is correct
		// depends on the site, so the test asserts the topology it is actually
		// running on rather than one fixed shape:
		//
		//  - BuddyNext present: BN owns the single bridge for the site and
		//    Jetonomy joins its scheme allowlist. Jetonomy must NOT stand up a
		//    second door — two mint endpoints means two credential issuers to
		//    secure and audit, which is the whole point of the one-door rule.
		//  - BuddyNext absent: Jetonomy serves its own bridge, and the two
		//    gates in front of the mint must hold.
		$err_code       = static function ( \WP_REST_Response $res ): string {
			$d = $res->get_data();
			return is_array( $d ) ? (string) ( $d['code'] ?? '' ) : '';
		};
		$bn_owns_bridge = class_exists( '\\BuddyNext\\App\\AppConnectService' );
		add_filter( 'jetonomy_app_enabled', '__return_true', 98 ); // An app door: judged with the app on (a Free-only site has it off).
		$r              = $this->rest( 'POST', '/auth/app-connect', array( 'scheme' => 'nope', 'bridge_token' => 'nope' ), $this->admin_id );
		$code           = $err_code( $r );

		if ( $bn_owns_bridge ) {
			$this->check(
				'E31b: BuddyNext active → Jetonomy exposes no second bridge (one door per site)',
				404 === $r->get_status(),
				"HTTP {$r->get_status()} (expected 404: BN owns the bridge)"
			);
		} else {
			// An unrecognised scheme is rejected before anything is minted —
			// the allowlist is what stops a credential being handed to an app
			// this site never shipped.
			$this->check(
				'E31b: POST /auth/app-connect with unknown scheme → 400',
				400 === $r->get_status() && 'jetonomy_app_bad_scheme' === $code,
				"HTTP {$r->get_status()} code={$code}"
			);

			// Correct scheme, bogus bridge token: the one-time token proves the
			// request came from a freshly rendered approve screen, so a forged
			// or replayed one must not mint.
			$r2    = $this->rest( 'POST', '/auth/app-connect', array( 'scheme' => 'jetonomyapp', 'bridge_token' => 'not-a-real-token' ), $this->admin_id );
			$code2 = $err_code( $r2 );
			$this->check(
				'E31b: valid scheme + forged bridge token → 410, nothing minted',
				410 === $r2->get_status() && 'jetonomy_app_bridge_expired' === $code2,
				"HTTP {$r2->get_status()} code={$code2}"
			);
		}
		remove_filter( 'jetonomy_app_enabled', '__return_true', 98 );

		// 31c. Core's authorize-application door: a reconnect of one of our app installs replaces its old credential, and
		// a third-party app (whose app_id core allows to be the same on every device) keeps all of its credentials.
		$this->test_core_door_reconnect();

		// 31d. Every door that issues an app credential reads \Jetonomy\app_enabled(), the same answer as /app/config.
		$this->test_app_off_doors();

		// 31e. The password field takes the account password only, never an application password.
		$this->test_app_password_is_not_a_password();

		// 31f. Both erase paths leave no row pointing at the member, in every table either path covers (Free + Pro).
		$this->test_erase_leaves_no_row();

		// 32. Space RSS feed (1.5.0) — loopback HTTP because the feed is a
		// rewrite route, not REST. A public space serves RSS 2.0; a private/
		// hidden space must 404 (anonymous-reader gate; feeds cannot auth).
		global $wpdb;
		$public_slug  = $wpdb->get_var( "SELECT slug FROM {$wpdb->prefix}jt_spaces WHERE visibility = 'public' ORDER BY id LIMIT 1" );
		$private_slug = $wpdb->get_var( "SELECT slug FROM {$wpdb->prefix}jt_spaces WHERE visibility IN ('private','hidden') ORDER BY id LIMIT 1" );
		if ( $public_slug ) {
			$feed = wp_remote_get( \Jetonomy\base_url() . '/s/' . rawurlencode( $public_slug ) . '/feed/', array( 'timeout' => 10 ) );
			$code = (int) wp_remote_retrieve_response_code( $feed );
			$body = (string) wp_remote_retrieve_body( $feed );
			$type = (string) wp_remote_retrieve_header( $feed, 'content-type' );
			$this->check( 'E32: public space feed → 200 RSS', 200 === $code && false !== strpos( $body, '<rss' ), "HTTP {$code}" );
			$this->check( 'E32: feed content-type is application/rss+xml', false !== strpos( $type, 'application/rss+xml' ), $type );

			// E32b: the feed must parse as XML. A trimmed excerpt ends in
			// &hellip; and bodies can carry &nbsp;, neither of which XML
			// defines, and a pasted title can carry control characters XML
			// forbids, so a strict reader (Mailchimp, xmllint) drops the feed.
			$public_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}jt_spaces WHERE slug = %s", $public_slug ) );
			$probe     = $this->rest( 'POST', "/spaces/{$public_id}/posts", array(
				// A backspace and a vertical tab, as pasted from Word or a PDF: XML forbids both.
				'title'   => "QA feed probe &amp; more\x08pasted\x0Bfrom Word",
				'content' => '<p>' . str_repeat( "Teachers write about the past&nbsp;and present.\x08 ", 12 ) . '</p>',
			), $this->admin_id );
			$probe_id  = (int) ( $probe->get_data()['id'] ?? 0 );
			$feed      = wp_remote_get( \Jetonomy\base_url() . '/s/' . rawurlencode( $public_slug ) . '/feed/', array( 'timeout' => 10 ) );
			$xml_ok    = false;
			$xml_error = 'the simplexml extension is not loaded';
			if ( function_exists( 'simplexml_load_string' ) ) {
				$prev      = libxml_use_internal_errors( true );
				$xml_ok    = false !== simplexml_load_string( (string) wp_remote_retrieve_body( $feed ) );
				$xml_error = $xml_ok ? '' : trim( (string) ( libxml_get_last_error()->message ?? '' ) );
				libxml_clear_errors();
				libxml_use_internal_errors( $prev );
			}
			if ( ! function_exists( 'simplexml_load_string' ) ) {
				// No XML reader on this server: nothing to check with, which is not a failure.
				$this->skip( 'E32b: feed is valid XML', $xml_error );
			} else {
				$this->check( 'E32b: feed with a trimmed excerpt and pasted control characters is valid XML', $probe_id > 0 && $xml_ok, $probe_id ? $xml_error : 'probe topic not created' );
			}
			if ( $probe_id ) {
				$this->rest( 'DELETE', "/posts/{$probe_id}", array( 'force' => true ), $this->admin_id );
			}
		} else {
			$this->skip( 'E32: space feed', 'no public space' );
			$this->skip( 'E32b: feed is valid XML', 'no public space' );
		}

		// UN1: WordPress usernames may hold @ and spaces; by-login must
		// resolve them (the DM composer and header lookup both call it).
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( array( 'qa.ul1@example.com', 'qa ul1 space' ) as $ul1_login ) {
			$ul1_id = wp_insert_user( array(
				'user_login' => $ul1_login,
				'user_pass'  => wp_generate_password(),
				'user_email' => 'ul1-' . md5( $ul1_login ) . '@example.com',
			) );
			if ( is_wp_error( $ul1_id ) ) {
				$this->skip( "UN1: by-login '{$ul1_login}'", $ul1_id->get_error_message() );
				continue;
			}
			$r = $this->rest( 'GET', '/users/by-login/' . rawurlencode( $ul1_login ), array(), $this->admin_id );
			if ( is_email( $ul1_login ) ) {
				// An email address must never be an identifier anyone can look a member up by (privacy handles, 2.2.0): only the profile slug resolves.
				$this->check( "UN1: by-login refuses the email-address login '{$ul1_login}'", 404 === $r->get_status(), "HTTP {$r->get_status()}" );
			} else {
				$this->check( "UN1: by-login resolves '{$ul1_login}'", 200 === $r->get_status() && (int) ( $r->get_data()['id'] ?? 0 ) === $ul1_id, "HTTP {$r->get_status()}" );
			}
			// UN2: the header hover card passes the /u/{nicename} slug instead.
			$nicename = (string) get_userdata( $ul1_id )->user_nicename;
			$r        = $this->rest( 'GET', '/users/by-login/' . rawurlencode( $nicename ), array(), $this->admin_id );
			$this->check( "UN2: by-login resolves the profile slug '{$nicename}'", 200 === $r->get_status() && (int) ( $r->get_data()['id'] ?? 0 ) === $ul1_id, "HTTP {$r->get_status()}" );
			wp_delete_user( $ul1_id );
		}

		// SF1. Filter-only search (1.9.7). The advanced filters describe topics,
		// so "this author's topics" with no keyword has to return them - it is
		// the kind of URL people bookmark and share, and REST has always
		// answered it. Loopback HTTP because the defect lived in the rendered
		// template, not in REST: the WHERE always opened with MATCH(...)
		// AGAINST(%s) bound to the keyword, and AGAINST('') matches no row. A
		// REST-level check would have passed throughout.
		//
		// SF2 is the other half. When a typed name resolves to nobody the
		// filter must not silently drop, or the page answers "everything this
		// person wrote" with every topic on the site.
		$sf_author = $wpdb->get_var( "SELECT author_id FROM {$wpdb->prefix}jt_posts WHERE status = 'publish' AND is_anonymous = 0 GROUP BY author_id ORDER BY COUNT(*) DESC LIMIT 1" );
		if ( $sf_author ) {
			$sf_url  = \Jetonomy\base_url() . '/search/?author_id=' . (int) $sf_author;
			$sf_res  = wp_remote_get( $sf_url, array( 'timeout' => 10 ) );
			$sf_body = (string) wp_remote_retrieve_body( $sf_res );
			$sf_hits = preg_match( '/(\d+)\s+results?/i', wp_strip_all_tags( $sf_body ), $sf_m ) ? (int) $sf_m[1] : 0;

			$this->check(
				'SF1: author filter with no keyword returns results',
				$sf_hits > 0,
				"author {$sf_author} → {$sf_hits} results"
			);

			$sf_bad  = wp_remote_get( \Jetonomy\base_url() . '/search/?author=zzz-no-such-member-zzz', array( 'timeout' => 10 ) );
			$sf_btxt = wp_strip_all_tags( (string) wp_remote_retrieve_body( $sf_bad ) );
			$sf_bhit = preg_match( '/(\d+)\s+results?/i', $sf_btxt, $sf_bm ) ? (int) $sf_bm[1] : 0;

			$this->check(
				'SF2: an author nobody answers to returns nothing, not everything',
				0 === $sf_bhit,
				"unresolvable author → {$sf_bhit} results"
			);
		} else {
			$this->skip( 'SF1: filter-only search', 'no published non-anonymous post' );
		}

		// SM1. Sitemap survives an SEO plugin that claims the URL at request
		// time. Yoast and Rank Math compete through the rewrite table, so
		// Router::prioritize_rules() handles them; AIOSEO never registers a
		// rewrite rule at all - it matches `^(.+)-sitemap\.xml$` on
		// parse_request and served its own 404 XML over ours until we started
		// claiming the URL at parse_request priority 0.
		//
		// Asserts content-type AND body, never the status code alone. The
		// broken state returned 200 with an HTML page: a status-only check
		// passes it, which is exactly how this shipped unnoticed.
		$sitemap_url = \Jetonomy\base_url() . '-sitemap.xml';
		$sm   = wp_remote_get( $sitemap_url, array( 'timeout' => 10 ) );
		$code = (int) wp_remote_retrieve_response_code( $sm );
		$body = (string) wp_remote_retrieve_body( $sm );
		$type = (string) wp_remote_retrieve_header( $sm, 'content-type' );
		$this->check(
			'SM1: sitemap index serves XML, not just a 200',
			200 === $code && false !== strpos( $type, 'xml' ) && false !== strpos( $body, '<sitemapindex' ),
			sprintf( 'HTTP %d, type "%s", sitemapindex %s', $code, $type, false !== strpos( $body, '<sitemapindex' ) ? 'present' : 'MISSING' )
		);

		// MV1. Every space the viewer can move into must be reachable, not just
		// the first page. The picker asked for /spaces with no params, took the
		// default 20 and rendered them in a <select>, so on a bbPress import -
		// one space per imported forum - most targets were simply absent and
		// Move was unusable.
		//
		// Asserts REACHABILITY, not a row count or a search term: any check tied
		// to a specific number goes green the moment someone raises the cap while
		// a site past the new number stays broken.
		global $wpdb;
		$spaces_tbl   = $wpdb->prefix . 'jt_spaces';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$visible_ct = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$spaces_tbl} WHERE visibility = 'public' AND status = 'active'" );

		if ( $visible_ct <= 20 ) {
			$this->skip( 'MV1: the move picker can reach every movable space', "only {$visible_ct} visible spaces; need more than the 20-row default page" );
		} else {
			// Walk the endpoint the way the picker does and prove the walk ends up
			// with everything, including the space ranked last.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$last_title = (string) $wpdb->get_var( "SELECT title FROM {$spaces_tbl} WHERE visibility = 'public' AND status = 'active' ORDER BY sort_order DESC, title DESC LIMIT 1" );

			$titles = array();
			$offset = 0;
			do {
				$resp = $this->rest( 'GET', '/spaces', array( 'movable_by_me' => 1, 'limit' => 100, 'offset' => $offset ) );
				$body = $resp->get_data();
				$page = is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
				$total = (int) ( $body['meta']['total'] ?? 0 );
				foreach ( $page as $row ) {
					$titles[] = (string) ( is_array( $row ) ? ( $row['title'] ?? '' ) : ( $row->title ?? '' ) );
				}
				$offset += count( $page );
			} while ( count( $page ) > 0 && count( $titles ) < $total );

			$single = $this->rest( 'GET', '/spaces' );
			$sbody  = $single->get_data();
			$srows  = is_array( $sbody ) && isset( $sbody['data'] ) && is_array( $sbody['data'] ) ? $sbody['data'] : array();

			$this->check(
				'MV1: the move picker can reach every movable space',
				count( $srows ) < $visible_ct && in_array( $last_title, $titles, true ),
				sprintf(
					'one page returns %d of %d; walking pages reached %d and %s the last-ranked space',
					count( $srows ),
					$visible_ct,
					count( $titles ),
					in_array( $last_title, $titles, true ) ? 'included' : 'MISSED'
				)
			);
		}

		// SM2. That XML must be ours because we claim the URL EARLY, not by luck
		// of rewrite ordering. AIOSEO hooks parse_request at priority 10, so a
		// handler at >= 10 loses to it. Asserting the priority catches a silent
		// change (someone "tidying" the hook to default 10) that E33 would
		// not, because on a site with no SEO plugin installed E33 still passes.
		$claim_priority = null;
		if ( isset( $GLOBALS['wp_filter']['parse_request'] ) ) {
			foreach ( $GLOBALS['wp_filter']['parse_request']->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'] ?? null;
					if ( is_array( $fn ) && is_object( $fn[0] ) && $fn[0] instanceof \Jetonomy\Router && 'claim_sitemap_request' === ( $fn[1] ?? '' ) ) {
						$claim_priority = (int) $priority;
					}
				}
			}
		}
		$this->check(
			'SM2: sitemap claim runs before request-level SEO rivals (parse_request < 10)',
			null !== $claim_priority && $claim_priority < 10,
			null === $claim_priority ? 'handler not registered on parse_request at all' : "registered at priority {$claim_priority}"
		);
		if ( $private_slug ) {
			$feed = wp_remote_get( \Jetonomy\base_url() . '/s/' . rawurlencode( $private_slug ) . '/feed/', array( 'timeout' => 10 ) );
			$code = (int) wp_remote_retrieve_response_code( $feed );
			$this->check( 'E32: private space feed → 404 (no leak)', 404 === $code, "HTTP {$code}" );
		} else {
			$this->skip( 'E32: private feed gate', 'no private space' );
		}

		// 33. Join-request moderation (1.5.0) — list + approve + deny as a space
		// admin. Front-end twin of the wp-admin Join Requests tab.
		// @covers GET /spaces/(?P<id>\d+)/join-requests
		// @covers POST /spaces/(?P<id>\d+)/join-requests/(?P<request_id>\d+)/approve
		// @covers POST /spaces/(?P<id>\d+)/join-requests/(?P<request_id>\d+)/deny
		if ( $this->test_user_id ) {
			$space_id = (int) $this->space->id;
			global $wpdb;

			// Approve path: seed a pending request, list it, approve it, assert
			// the requester becomes a member.
			\Jetonomy\Models\SpaceMember::remove( $space_id, $this->test_user_id );
			$req_id = \Jetonomy\Models\JoinRequest::create_request( $space_id, $this->test_user_id, 'QA approve' );

			$r    = $this->rest( 'GET', "/spaces/{$space_id}/join-requests", array(), $this->admin_id );
			$data = $r->get_data();
			$this->check(
				'E33: GET /spaces/{id}/join-requests → 200 list',
				200 === $r->get_status() && isset( $data['data'] ) && is_array( $data['data'] ),
				"HTTP {$r->get_status()}"
			);

			$r        = $this->rest( 'POST', "/spaces/{$space_id}/join-requests/{$req_id}/approve", array(), $this->admin_id );
			$approved = 200 === $r->get_status() && \Jetonomy\Models\SpaceMember::is_member( $space_id, $this->test_user_id );
			$this->check( 'E33: POST join-requests/{id}/approve → 200 + member added', $approved, "HTTP {$r->get_status()}" );
			if ( $approved ) {
				$this->cleanup[] = array( 'type' => 'space_member_db', 'space_id' => $space_id, 'user_id' => $this->test_user_id );
			}

			// Deny path: seed a second request, deny it, assert no membership granted.
			\Jetonomy\Models\SpaceMember::remove( $space_id, $this->test_user_id );
			$req2_id = \Jetonomy\Models\JoinRequest::create_request( $space_id, $this->test_user_id, 'QA deny' );
			$r       = $this->rest( 'POST', "/spaces/{$space_id}/join-requests/{$req2_id}/deny", array(), $this->admin_id );
			$this->check(
				'E33: POST join-requests/{id}/deny → 200, no membership',
				200 === $r->get_status() && ! \Jetonomy\Models\SpaceMember::is_member( $space_id, $this->test_user_id ),
				"HTTP {$r->get_status()}"
			);

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}jt_join_requests WHERE id IN (%d, %d)", $req_id, $req2_id ) );
		} else {
			$this->skip( 'E33: join-request moderation', 'no test user' );
		}
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group F — Guest / Logged-out Rejection Tests
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Tests 31–33: unauthenticated requests must return 401.
	 */
	private function run_group_f(): void {
		\WP_CLI::log( '  Group F: Guest Rejection (401)' );

		// Guest user ID = 0.
		$guest = 0;

		// 31. Vote as guest.
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', "/posts/{$this->post_id}/vote", array( 'value' => 1 ), $guest );
			$this->check( 'F31: POST /posts/{id}/vote as guest → 401', 401 === $r->get_status(), "HTTP {$r->get_status()}" );
		} else {
			$this->skip( 'F31: guest vote', 'no post_id' );
		}

		// 32. Create reply as guest.
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', "/posts/{$this->post_id}/replies", array( 'content' => '<p>guest reply</p>' ), $guest );
			$this->check( 'F32: POST /posts/{id}/replies as guest → 401', 401 === $r->get_status(), "HTTP {$r->get_status()}" );
		} else {
			$this->skip( 'F32: guest reply', 'no post_id' );
		}

		// 33. Update profile as guest.
		$r = $this->rest( 'PATCH', '/users/me', array( 'bio' => 'guest bio' ), $guest );
		$this->check( 'F33: PATCH /users/me as guest → 401', 401 === $r->get_status(), "HTTP {$r->get_status()}" );
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group G — Permission Tests
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Test 34: non-moderator cannot resolve flags (403).
	 */
	private function run_group_g(): void {
		\WP_CLI::log( '  Group G: Permission Rejection (403)' );

		// Ensure we are back to admin after Group F's guest tests.
		wp_set_current_user( $this->admin_id );

		if ( ! $this->test_user_id ) {
			$this->skip( 'G34: non-mod resolve flag', 'no test user' );
			return;
		}

		// We need an existing flag to target. Members cannot report their own
		// content (E25d) and E25 already has the test user's report on the
		// fixture post, so the test user reports the admin's fixture reply -
		// then tries to resolve it without jetonomy_moderate.
		if ( $this->reply_id ) {
			$r = $this->rest(
				'POST',
				'/flags',
				array(
					'object_type' => 'reply',
					'object_id'   => $this->reply_id,
					'reason'      => 'other',
					'description' => 'Group G permission test flag',
				),
				$this->test_user_id
			);
			$data    = $r->get_data();
			$flag_id = ! empty( $data['id'] ) ? (int) $data['id'] : 0;

			if ( $flag_id ) {
				$this->cleanup[] = array( 'type' => 'flag_db', 'id' => $flag_id );

				// Try to resolve as non-moderator.
				$r = $this->rest( 'POST', "/moderation/flags/{$flag_id}/resolve", array( 'status' => 'dismissed' ), $this->test_user_id );
				$this->check( 'G34: POST /moderation/flags/{id}/resolve as non-mod → 403', 403 === $r->get_status(), "HTTP {$r->get_status()}" );
			} else {
				$this->skip( 'G34: permission test flag', 'flag creation failed' );
			}
		} else {
			$this->skip( 'G34: non-mod resolve flag', 'no reply_id' );
		}

		// G34 acts as the test user; later groups (J blocks as the admin) must not inherit it.
		wp_set_current_user( $this->admin_id );
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Group I — Mobile API (1.6.0)
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Smoke-test the 1.6.0 mobile-API additions: the public app-config
	 * endpoint and the global cross-space home feed.
	 */
	private function run_group_i_mobile_api(): void {
		\WP_CLI::log( '  Group I: Mobile API (1.6.0)' );

		// I1: GET /app/config — public branding + feature flags.
		$r    = $this->rest( 'GET', '/app/config' );
		$data = $r->get_data();
		$this->check( 'I1: GET /app/config â 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check(
			'I1: config has branding + features keys',
			is_array( $data )
				&& array_key_exists( 'accent_color', $data )
				&& array_key_exists( 'features', $data )
				&& is_array( $data['features'] )
				&& array_key_exists( 'messaging', $data['features'] ),
			'missing accent_color / features block'
		);

		// I1b-I1d: the shared app contract keys the kit gate reads, and a config_version that moves only on a real change.
		$this->check(
			'I1b: config carries contract_version, min_app_version, time, branding, legal and links in the shared shape',
			is_array( $data )
				&& 1 === ( $data['contract_version'] ?? null )
				&& is_string( $data['min_app_version'] ?? null )
				&& is_array( $data['time'] ?? null ) && isset( $data['time']['site_timezone'], $data['time']['gmt_offset'], $data['time']['server_utc'] )
				&& is_array( $data['branding'] ?? null ) && isset( $data['branding']['app_name'], $data['branding']['accent_color'], $data['branding']['color_scheme_default'] )
				&& is_array( $data['legal'] ?? null ) && array_key_exists( 'privacy_url', $data['legal'] ) && ( $data['legal']['terms_url'] ?? null ) === ( $data['legal']['eula_url'] ?? false )
				&& is_array( $data['links'] ?? null ) && \Jetonomy\route_url( 'moderation' ) === ( $data['links']['moderation'] ?? '' ) && wp_lostpassword_url() === ( $data['links']['lost_password'] ?? '' ),
			wp_json_encode( array_intersect_key( (array) $data, array_flip( array( 'contract_version', 'time', 'branding', 'legal', 'links' ) ) ) )
		);
		$as_member = $data['links']['account'] ?? '';
		$visitor   = wp_get_current_user()->ID;
		wp_set_current_user( 0 );
		$as_guest = $this->rest( 'GET', '/app/config' )->get_data();
		wp_set_current_user( $visitor );
		$this->check( 'I1e: the public, cached config is the same for a signed-in member and a guest', '' !== $as_member && $as_member === ( $as_guest['links']['account'] ?? null ) && ( $data['config_version'] ?? '' ) === ( $as_guest['config_version'] ?? null ), $as_member . ' / ' . ( $as_guest['links']['account'] ?? '' ) );
		$v1    = (string) ( $data['config_version'] ?? '' );
		$again = $this->rest( 'GET', '/app/config' )->get_data();
		$this->check( 'I1c: config_version is a hash that holds between requests (the server clock is not part of it)', 32 === strlen( $v1 ) && $v1 === ( $again['config_version'] ?? '' ), $v1 . ' / ' . ( $again['config_version'] ?? '' ) );
		$change = static function ( array $config ): array {
			$config['app_name'] = 'QA renamed community';
			return $config;
		};
		add_filter( 'jetonomy_app_config', $change );
		$changed = $this->rest( 'GET', '/app/config' )->get_data();
		remove_filter( 'jetonomy_app_config', $change );
		$this->check( 'I1d: config_version changes when the filtered payload changes', '' !== $v1 && ( $changed['config_version'] ?? $v1 ) !== $v1 );

		// I2: GET /feed — global cross-space home feed (default sort=hot).
		$r    = $this->rest( 'GET', '/feed' );
		$data = $r->get_data();
		$this->check( 'I2: GET /feed â 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'I2: feed has data envelope', is_array( $data ) && array_key_exists( 'data', $data ), 'missing data envelope' );

		// I3: GET /feed?sort=new — alternate sort is accepted.
		$r = $this->rest( 'GET', '/feed', array( 'sort' => 'new' ) );
		$this->check( 'I3: GET /feed?sort=new â 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );

		// I4: GET /feed?sort=top — windowed top sort is accepted.
		$r = $this->rest( 'GET', '/feed', array( 'sort' => 'top' ) );
		$this->check( 'I4: GET /feed?sort=top â 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );

		$this->test_app_deltas();
		$this->test_etags();

		// EA1: the app is Pro-only, so only Pro names the app the site expects (JET-PL-08).
		$expected = $this->rest( 'GET', '/app/config' )->get_data()['expected_app'] ?? null;
		$this->check( 'EA1: /app/config names the expected app (jetonomy unless white-labelled) with Pro active, and sends no key without Pro', defined( 'JETONOMY_PRO_VERSION' ) ? apply_filters( 'jetonomy_pro_expected_app', 'jetonomy' ) === $expected : null === $expected, wp_json_encode( $expected ) );
	}

	/**
	 * DL1-DL6: the app's cheap refresh, `since` on /notifications and /feed?sort=new, and GET /app/counts (JET-PL-06).
	 */
	private function test_app_deltas(): void {
		$was   = get_current_user_id();
		$uid   = $this->test_user_id;
		$all   = $this->rest( 'GET', '/notifications', array( 'limit' => 100 ), $uid )->get_data();
		$rows  = (array) ( $all['data'] ?? array() );
		$early = $this->rest( 'GET', '/notifications', array( 'since' => '2000-01-01T00:00:00Z' ), $uid )->get_data();
		$head  = (string) ( $rows[0]['created_at_gmt'] ?? '2000-01-01T00:00:00Z' );
		$after = (array) ( $this->rest( 'GET', '/notifications', array( 'since' => $head ), $uid )->get_data()['data'] ?? array() );
		$newer = array_filter( $after, static fn( $n ) => strcmp( (string) $n['created_at_gmt'], $head ) >= 0 );
		$this->check(
			'DL1: /notifications?since returns only rows at or after it (whole seconds, so a same-second row is not lost), and an early since returns the full total',
			( $early['meta']['total'] ?? -1 ) === ( $all['meta']['total'] ?? -2 ) && count( $newer ) === count( $after ),
			'total ' . ( $all['meta']['total'] ?? '?' ) . ' / since-early ' . ( $early['meta']['total'] ?? '?' ) . ' / after-head ' . count( $after )
		);

		$bad = $this->rest( 'GET', '/notifications', array( 'since' => 'not-a-time' ), $uid );
		$this->check( 'DL2: an unparseable since is 400 rest_invalid_param', 400 === $bad->get_status() && 'rest_invalid_param' === ( $bad->get_data()['code'] ?? '' ), "HTTP {$bad->get_status()}" );

		$feed  = (array) ( $this->rest( 'GET', '/feed', array( 'sort' => 'new' ), $uid )->get_data()['data'] ?? array() );
		$older = (string) ( $feed[ count( $feed ) - 1 ]['created_at_gmt'] ?? '2000-01-01T00:00:00Z' );
		// since is inclusive: one second past the page's oldest row must drop exactly the page rows older than that.
		$since = gmdate( 'Y-m-d\\TH:i:s\\Z', (int) strtotime( $older ) + 1 );
		$want  = count( array_filter( $feed, static fn( $p ) => strcmp( (string) $p['created_at_gmt'], $since ) >= 0 ) );
		$delta = (array) ( $this->rest( 'GET', '/feed', array( 'sort' => 'new', 'since' => $since ), $uid )->get_data()['data'] ?? array() );
		$ok    = array() === array_filter( $delta, static fn( $p ) => strcmp( (string) $p['created_at_gmt'], $since ) < 0 );
		$this->check( 'DL3: /feed?sort=new&since returns only topics created at or after it', $feed && $ok && count( $delta ) === $want, count( $feed ) . ' -> ' . count( $delta ) . " (want {$want})" );

		$hot = $this->rest( 'GET', '/feed', array( 'since' => $older ), $uid );
		$this->check( 'DL4: since with an offset-ordered sort (hot) is 400, never silently ignored', 400 === $hot->get_status() && 'rest_invalid_param' === ( $hot->get_data()['code'] ?? '' ), "HTTP {$hot->get_status()}" );

		add_filter( 'jetonomy_app_enabled', '__return_true', 98 ); // An app route: judged with the app on.
		$guest = $this->rest( 'GET', '/app/counts', array(), 0 );
		$c     = $this->rest( 'GET', '/app/counts', array(), $uid );
		$cd    = (array) $c->get_data();
		$bell  = (int) ( $this->rest( 'GET', '/notifications/unread-count', array(), $uid )->get_data()['count'] ?? -1 );
		// With messaging off the route is not registered at all, and /app/counts answers null.
		$msg   = isset( rest_get_server()->get_routes()['/jetonomy/v1/conversations/unread-count'] ) ? $this->rest( 'GET', '/conversations/unread-count', array(), $uid ) : null;
		$want  = $msg && 200 === $msg->get_status() ? (int) ( $msg->get_data()['data']['unread_count'] ?? -1 ) : null;
		$this->check(
			'DL5: /app/counts is 401 for a guest; for a member it matches /notifications/unread-count and /conversations/unread-count (null when messaging is off)',
			401 === $guest->get_status() && 200 === $c->get_status() && ( $cd['notifications'] ?? null ) === $bell && array_key_exists( 'messages', $cd ) && $cd['messages'] === $want,
			"guest {$guest->get_status()} member {$c->get_status()} " . wp_json_encode( $cd ) . " bell {$bell} msg " . wp_json_encode( $want )
		);
		remove_filter( 'jetonomy_app_enabled', '__return_true', 98 );

		add_filter( 'jetonomy_app_enabled', '__return_false', 99 );
		$off = $this->rest( 'GET', '/app/counts', array(), $uid );
		remove_filter( 'jetonomy_app_enabled', '__return_false', 99 );
		wp_set_current_user( $was );
		$this->check( 'DL6: app off → /app/counts is refused 403 jetonomy_app_disabled', 403 === $off->get_status() && 'jetonomy_app_disabled' === ( $off->get_data()['code'] ?? '' ), "HTTP {$off->get_status()}" );
	}

	/**
	 * ET1-ET4: ETag + 304 on the routes the app re-reads on focus (JET-PL-05).
	 */
	private function test_etags(): void {
		$was  = get_current_user_id();
		$send = static function ( string $route, string $tag = '' ): \WP_REST_Response {
			$request = new \WP_REST_Request( 'GET', '/jetonomy/v1' . $route );
			if ( '' !== $tag ) {
				$request->set_header( 'If-None-Match', $tag );
			}
			return rest_ensure_response( rest_do_request( $request ) );
		};

		$config = $send( '/app/config' );
		$tag    = (string) ( $config->get_headers()['ETag'] ?? '' );
		$replay = $send( '/app/config', $tag );
		$this->check( 'ET1: /app/config ETag is its config_version; a replay is an empty 304', '"' . ( $config->get_data()['config_version'] ?? '' ) . '"' === $tag && 304 === $replay->get_status() && null === $replay->get_data(), "{$tag} -> HTTP {$replay->get_status()}" );

		wp_set_current_user( $this->test_user_id );
		$ok = true;
		foreach ( array( '/spaces', '/categories' ) as $route ) {
			$tag = (string) ( $send( $route )->get_headers()['ETag'] ?? '' );
			$ok  = $ok && '' !== $tag && 304 === $send( $route, $tag )->get_status() && 200 === $send( $route, '"stale"' )->get_status();
		}
		$this->check( 'ET2: /spaces and /categories answer 304 on their ETag and 200 on a stale one', $ok );

		$me     = $send( '/users/me' );
		$tag    = (string) ( $me->get_headers()['ETag'] ?? '' );
		$replay = $send( '/users/me', $tag );
		$this->check( 'ET3: /users/me replays as a private 304', 304 === $replay->get_status() && str_contains( (string) ( $replay->get_headers()['Cache-Control'] ?? '' ), 'private' ), "HTTP {$replay->get_status()}" );

		wp_set_current_user( $this->admin_id );
		$other = $send( '/users/me', $tag );
		$this->check( "ET4: another member sending that /users/me ETag gets their own 200, never a 304", 200 === $other->get_status() && (int) ( $other->get_data()['user_id'] ?? 0 ) === $this->admin_id, "HTTP {$other->get_status()}" );
		wp_set_current_user( $was );
	}

	/**
	 * CN1-CN3: core's authorize-application door replaces an app install's earlier credential, only for our apps.
	 */
	/**
	 * ID1-ID6: the idempotency key on topic and reply creates (Idempotency::run).
	 *
	 * @param int $post_id A topic the test user may reply to.
	 */
	private function test_idempotent_create( int $post_id ): void {
		global $wpdb;
		// The admin is the main sender, so the test member's new-member topic limit stays for the approval tests.
		$uid   = 1;
		// Posting earns the admin reputation and deleting the topic keeps it (by design), so give it back at the end.
		$rep_was = (int) ( \Jetonomy\Models\UserProfile::find_by_user( $uid )->reputation ?? 0 );
		$posts = \Jetonomy\table( 'posts' );
		$key   = 'qa-idem-' . wp_generate_password( 12, false );
		$title = 'QA idempotent ' . $key;
		$body  = array(
			'title'             => $title,
			'content'           => '<p>Sent twice.</p>',
			'type'              => 'discussion',
			'client_request_id' => $key,
		);
		$route = '/spaces/' . $this->space->id . '/posts';
		$count = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$posts} WHERE title = %s", $title ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$first  = $this->rest( 'POST', $route, $body, $uid );
		$second = $this->rest( 'POST', $route, $body, $uid );
		$id     = (int) ( $first->get_data()['id'] ?? 0 );
		if ( $id ) {
			$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $id );
		}
		$this->check(
			'ID1: the same client_request_id twice creates one topic; the repeat returns it with 200',
			201 === $first->get_status() && 200 === $second->get_status() && $id && (int) ( $second->get_data()['id'] ?? 0 ) === $id && 1 === $count(),
			"first {$first->get_status()} second {$second->get_status()} rows {$count()}"
		);

		// The key is the member's own: another member sending the same id creates their own topic.
		// The member's topic counter is put back after, so the approval tests keep their daily allowance.
		$rate_key  = 'jetonomy_rate_' . $this->test_user_id . '_create_posts';
		$rate_was  = get_transient( $rate_key );
		$other = $this->rest( 'POST', $route, array_merge( $body, array( 'title' => $title . ' member' ) ), $this->test_user_id );
		false === $rate_was ? delete_transient( $rate_key ) : set_transient( $rate_key, $rate_was, DAY_IN_SECONDS );
		$oid   = (int) ( $other->get_data()['id'] ?? 0 );
		if ( $oid ) {
			$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $oid );
		}
		wp_set_current_user( $this->test_user_id );
		$this->check( 'ID2: the same id from another member is a new topic', 201 === $other->get_status() && $oid !== $id, "HTTP {$other->get_status()}" );

		if ( $post_id ) {
			$reply = array(
				'content'           => '<p>Reply sent twice.</p>',
				'client_request_id' => $key,
			);
			$r1    = $this->rest( 'POST', '/posts/' . $post_id . '/replies', $reply, $uid );
			$r2    = $this->rest( 'POST', '/posts/' . $post_id . '/replies', $reply, $uid );
			$rid   = (int) ( $r1->get_data()['id'] ?? 0 );
			if ( $rid ) {
				$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => $rid );
			}
			$this->check(
				'ID3: a reply with the same id twice is one reply (the key is scoped per route, so the topic key does not collide)',
				201 === $r1->get_status() && 200 === $r2->get_status() && $rid && (int) ( $r2->get_data()['id'] ?? 0 ) === $rid,
				"first {$r1->get_status()} second {$r2->get_status()}"
			);
		}

		// While another connection holds the create window, a repeat is refused with 409, not created.
		$held = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock = 'jt_' . md5( $wpdb->prefix . 'idem_' . md5( 'post:' . (int) $this->space->id . '|' . $uid . '|' . $key . '-busy' ) );
		$got  = 1 === (int) $held->get_var( $held->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		$busy = $this->rest( 'POST', $route, array_merge( $body, array( 'client_request_id' => $key . '-busy' ) ), $uid );
		$held->query( $held->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		$held->close();
		$this->check(
			'ID4: a repeat while the first is still running gets 409 jt_request_in_progress and creates nothing',
			$got && 409 === $busy->get_status() && 'jt_request_in_progress' === ( $busy->get_data()['code'] ?? '' ) && 1 === $count(),
			"lock {$got} HTTP {$busy->get_status()} rows {$count()}"
		);

		// A topic deleted since the first send: the retry creates it again instead of returning nothing.
		if ( $id ) {
			\Jetonomy\Models\Post::delete( $id );
			$again = $this->rest( 'POST', $route, $body, $uid );
			$aid   = (int) ( $again->get_data()['id'] ?? 0 );
			if ( $aid ) {
				$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $aid );
			}
			$this->check( 'ID5: a retry after the topic was deleted creates it again', 201 === $again->get_status() && $aid && $aid !== $id, "HTTP {$again->get_status()}" );
		}

		$bad = $this->rest( 'POST', $route, array_merge( $body, array( 'client_request_id' => 'no spaces!' ) ), $uid );
		$this->check( 'ID6: an id that is not 8-64 letters, digits, - or _ is refused with 400', 400 === $bad->get_status(), "HTTP {$bad->get_status()}" );

		// The shared app kit's outbox sends the key as an Idempotency-Key header instead of a body field.
		$hkey   = wp_generate_uuid4();
		wp_set_current_user( $uid );
		$h1 = rest_do_request( ( static function () use ( $route, $title, $hkey ) {
			$req = new \WP_REST_Request( 'POST', '/jetonomy/v1' . $route );
			$req->set_body_params( array( 'title' => $title . ' header', 'content' => '<p>Header key.</p>', 'type' => 'discussion' ) );
			$req->set_header( 'Idempotency-Key', $hkey );
			return $req;
		} )() );
		$h2 = rest_do_request( ( static function () use ( $route, $title, $hkey ) {
			$req = new \WP_REST_Request( 'POST', '/jetonomy/v1' . $route );
			$req->set_body_params( array( 'title' => $title . ' header', 'content' => '<p>Header key.</p>', 'type' => 'discussion' ) );
			$req->set_header( 'Idempotency-Key', $hkey );
			return $req;
		} )() );
		$hid = (int) ( $h1->get_data()['id'] ?? 0 );
		if ( $hid ) {
			$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $hid );
		}
		$this->check(
			'ID7: the same Idempotency-Key header twice (the app kit outbox) creates one topic; the repeat returns it with 200',
			201 === $h1->get_status() && 200 === $h2->get_status() && $hid && (int) ( $h2->get_data()['id'] ?? 0 ) === $hid,
			"first {$h1->get_status()} second {$h2->get_status()}"
		);
		$bad_req = new \WP_REST_Request( 'POST', '/jetonomy/v1' . $route );
		$bad_req->set_body_params( array( 'title' => $title . ' bad header', 'content' => '<p>x</p>', 'type' => 'discussion' ) );
		$bad_req->set_header( 'Idempotency-Key', 'no spaces!' );
		$hb = rest_do_request( $bad_req );
		$this->check( 'ID8: a malformed Idempotency-Key header is refused with 400 and creates nothing', 400 === $hb->get_status(), "HTTP {$hb->get_status()}" );
		$rep_now = (int) ( \Jetonomy\Models\UserProfile::find_by_user( $uid )->reputation ?? 0 );
		if ( $rep_now !== $rep_was ) {
			\Jetonomy\Models\UserProfile::_apply_reputation_delta( $uid, $rep_was - $rep_now );
		}
		wp_set_current_user( $this->test_user_id );
	}

	/**
	 * Run a deleted member's queued erase now. The erase is a queued job, and Action Scheduler's own runner only fires
	 * after this request ends (or WP-Cron holds it), so a test reads the finished erase on every site.
	 *
	 * @param int $uid Deleted account.
	 */
	private function drain_erase_job( int $uid ): void {
		$erase_hook = \Jetonomy\Privacy::ERASE_HOOK;
		$erase_args = array( $uid, get_current_blog_id(), 1 );
		for ( $slice = 0; $slice < 50; $slice++ ) {
			\Jetonomy\Queue::cancel( $erase_hook, $erase_args );
			do_action_ref_array( $erase_hook, $erase_args );
			$next = array_values( array_filter( \Jetonomy\Queue::pending_args( $erase_hook ), static fn( $a ) => (int) ( $a[0] ?? 0 ) === $uid ) );
			if ( ! $next ) {
				break;
			}
			$erase_args = $next[0];
		}
	}

	/**
	 * ER1-ER2: plant a row for a throwaway member in every column the erase covers (Privacy_Backfill::columns(), the
	 * one list Free and Pro both feed), run the personal-data erasers, then wp_delete_user(), and expect no row left
	 * that points at the member. Reading the live list means a table added later is covered without touching this test.
	 */
	private function test_erase_leaves_no_row(): void {
		global $wpdb;
		$columns = \Jetonomy\Privacy_Backfill::columns();

		// Cleared only when the ACCOUNT goes, by design: an erasure keeps the account, so other members' blocks of it
		// and Pro's "created by" pointers on site-owned records still name a live member.
		$delete_only = array( table( 'blocked_users' ) . '.blocked_id' );
		if ( class_exists( '\Jetonomy_Pro\Privacy' ) ) {
			$ref = new \ReflectionClassConstant( '\Jetonomy_Pro\Privacy', 'PRO_NULLIFY_TABLES' );
			foreach ( (array) $ref->getValue() as $pair ) {
				$delete_only[] = $wpdb->prefix . 'jt_pro_' . $pair[0] . '.' . $pair[1];
			}
		}

		$run = function ( bool $delete_account ) use ( $wpdb, $columns, $delete_only ): array {
			$email = 'jt-qa-erase-' . wp_generate_password( 8, false ) . '@example.com';
			$uid   = (int) wp_insert_user(
				array(
					'user_login' => 'jt_qa_erase_' . wp_generate_password( 8, false ),
					'user_email' => $email,
					'user_pass'  => wp_generate_password( 20 ),
					'role'       => 'subscriber',
				)
			);
			$planted = array();
			$failed  = array();
			foreach ( $columns as $c ) {
				$row = $this->plant_row( $c['table'], $c['column'], $c['where'], $uid );
				if ( null === $row ) {
					$failed[] = $c['table'] . '.' . $c['column'] . ': ' . $wpdb->last_error;
					continue;
				}
				$planted[] = $c + array( 'pk' => $row );
			}

			if ( $delete_account ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $uid );
				$this->drain_erase_job( $uid );
			} else {
				foreach ( (array) apply_filters( 'wp_privacy_personal_data_erasers', array() ) as $eraser ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
					for ( $page = 1; $page <= 50; $page++ ) {
						$res = call_user_func( $eraser['callback'], $email, $page );
						if ( ! is_array( $res ) || ! empty( $res['done'] ) ) {
							break;
						}
					}
				}
			}

			$left = array();
			foreach ( $planted as $c ) {
				$key = $c['table'] . '.' . $c['column'];
				if ( ! $delete_account && in_array( $key, $delete_only, true ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column come from the plugin's own list.
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$c['table']} WHERE {$c['column']} = %d" . ( '' !== $c['where'] ? " AND {$c['where']}" : '' ), $uid ) );
				if ( $n > 0 ) {
					$left[] = $key;
				}
			}

			// Remove what was planted, whatever the erase did to it (anonymized rows stay behind by design).
			foreach ( $planted as $c ) {
				// The erase hands a planted space to a site admin, so purge it the real way: a raw row delete left that
				// hand-over membership and its activity row behind on every run.
				if ( \Jetonomy\table( 'spaces' ) === $c['table'] && ! empty( $c['pk']['id'] ) ) {
					\Jetonomy\Space_Purge::purge( (int) $c['pk']['id'] );
					continue;
				}
				$wpdb->delete( $c['table'], $c['pk'] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			}
			if ( ! $delete_account ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $uid );
				$this->drain_erase_job( $uid );
			}
			return array( count( $planted ), $left, $failed );
		};

		foreach ( array( false, true ) as $delete_account ) {
			[ $count, $left, $failed ] = $run( $delete_account );
			$label = $delete_account ? 'ER2: wp_delete_user()' : 'ER1: the personal-data erasers';
			$this->check( "{$label} leave no row pointing at the member ({$count} columns planted)", $count > 0 && ! $left && ! $failed, 'left: ' . implode( ', ', $left ) . ( $failed ? ' | not planted: ' . implode( '; ', $failed ) : '' ) );
		}
	}

	/**
	 * Insert one row whose $column names the member, filling every other required column from the table's own schema.
	 *
	 * @param string $table  Full table name.
	 * @param string $column Column that holds the member's id.
	 * @param string $where  Extra condition from the column list, as "col = 'value'" (field_values: object_type).
	 * @param int    $uid    Member.
	 * @return array<string,mixed>|null Primary-key values of the new row, or null when the insert failed.
	 */
	private function plant_row( string $table, string $column, string $where, int $uid ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table name.
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM {$table}" );
		if ( ! $cols ) {
			return null;
		}
		$data = array();
		$pk   = array();
		foreach ( $cols as $col ) {
			$name = $col->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's own key.
			$type = strtolower( (string) $col->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( 'PRI' === $col->Key ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$pk[] = $name;
			}
			if ( false !== strpos( (string) $col->Extra, 'auto_increment' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				continue;
			}
			if ( $name === $column ) {
				$data[ $name ] = $uid;
			} elseif ( preg_match( '/^enum\((.+?)\)/', $type, $m ) ) {
				$data[ $name ] = trim( explode( ',', $m[1] )[0], "'" );
			} elseif ( preg_match( '/int|decimal|float|double/', $type ) ) {
				$data[ $name ] = wp_rand( 100000000, 2000000000 ); // Distinct, so no unique key collides with real rows.
			} elseif ( preg_match( '/date|time/', $type ) ) {
				$data[ $name ] = current_time( 'mysql', true );
			} elseif ( 'json' === $type ) {
				$data[ $name ] = '{}';
			} else {
				$len           = preg_match( '/\((\d+)\)/', $type, $m ) ? (int) $m[1] : 64;
				$data[ $name ] = substr( 'q' . wp_generate_password( 19, false ), 0, max( 1, $len ) );
			}
		}
		if ( preg_match( "/^\s*([a-z_]+)\s*=\s*'([^']*)'\s*$/", $where, $m ) ) {
			$data[ $m[1] ] = $m[2];
		}
		if ( false === $wpdb->insert( $table, $data ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			return null;
		}
		$keys = array();
		foreach ( $pk as $name ) {
			$keys[ $name ] = $data[ $name ] ?? (int) $wpdb->insert_id;
		}
		return $keys;
	}

	/**
	 * AP1-AP3: an application password typed into /auth/login's password field is refused like a wrong password.
	 */
	private function test_app_password_is_not_a_password(): void {
		$pass = wp_generate_password( 20 );
		$uid  = wp_insert_user(
			array(
				'user_login' => 'qa_apppw_' . wp_generate_password( 6, false ),
				'user_email' => 'qa-apppw-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => $pass,
				'role'       => 'subscriber',
			)
		);
		if ( is_wp_error( $uid ) ) {
			$this->check( 'AP: throwaway member created', false, $uid->get_error_message() );
			return;
		}
		// A live app request is a REST request on an app-password-capable site; WP-CLI is neither, so say so, as a real
		// request would. Without this the old code could not show the hole.
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'jetonomy_app_enabled', '__return_true', 98 );

		$created = \WP_Application_Passwords::create_new_application_password( $uid, array( 'name' => 'QA phone' ) );
		$app_pw  = is_array( $created ) ? (string) $created[0] : '';
		$login   = get_userdata( $uid )->user_login;
		$count   = static fn() => count( \WP_Application_Passwords::get_user_application_passwords( $uid ) );
		$sign    = function ( string $password, bool $mint ) use ( $login ) {
			$r = $this->rest(
				'POST',
				'/auth/login',
				array(
					'user_login'         => $login,
					'user_password'      => $password,
					'issue_app_password' => $mint,
				),
				0
			);
			wp_set_current_user( 0 );
			return $r;
		};

		$web = $sign( $app_pw, false );
		$this->check( 'AP1: an application password as the password does not start a web session (refused like a wrong password)', '' !== $app_pw && 200 !== $web->get_status() && 'jetonomy_invalid_credentials' === ( $web->get_data()['code'] ?? '' ), "HTTP {$web->get_status()}" );

		$mint = $sign( $app_pw, true );
		$this->check( 'AP2: an application password as the password mints no new credential', 200 !== $mint->get_status() && 1 === $count(), "HTTP {$mint->get_status()} passwords {$count()}" );

		$real = $sign( $pass, false );
		$this->check( 'AP3: the account password still signs in', 200 === $real->get_status(), "HTTP {$real->get_status()}" );

		// AP4-AP5: the shared app login (kit LoginScreen) sends user, username and password, not user_login / user_password.
		// AP1-AP3 used most of this minute's five sign-ins; start a fresh window so the 429 does not mask the answer.
		delete_transient( 'jt_auth_login_' . md5( \Jetonomy\client_ip() ?: 'unknown' ) );
		$kit = $this->rest(
			'POST',
			'/auth/login',
			array(
				'user'               => $login,
				'username'           => $login,
				'password'           => $pass,
				'issue_app_password' => true,
				'device_name'        => 'QA phone',
			),
			0
		);
		wp_set_current_user( 0 );
		$minted = $kit->get_data()['app_password'] ?? array();
		$this->check( 'AP4: the shared app login field names sign in and mint an app password for that member', 200 === $kit->get_status() && $login === ( $minted['username'] ?? '' ) && '' !== ( $minted['password'] ?? '' ), "HTTP {$kit->get_status()}" );
		$empty = $this->rest( 'POST', '/auth/login', array( 'user' => $login, 'password' => '' ), 0 );
		wp_set_current_user( 0 );
		$this->check( 'AP5: an empty password under the app field names is still 400 jetonomy_missing_credentials', 400 === $empty->get_status() && 'jetonomy_missing_credentials' === ( $empty->get_data()['code'] ?? '' ), "HTTP {$empty->get_status()}" );

		remove_filter( 'application_password_is_api_request', '__return_true' );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		remove_filter( 'jetonomy_app_enabled', '__return_true', 98 );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
		wp_set_current_user( $this->admin_id );
	}

	/**
	 * AO1-AO7: with the app off (a Free-only site), /app/config says so and no door issues an app credential.
	 */
	private function test_app_off_doors(): void {
		$on        = \Jetonomy\app_enabled();
		$free_only = ! defined( 'JETONOMY_PRO_VERSION' );
		$this->check( 'AO1: /app/config reports the helper\'s app state, and a Free-only site has the app off', $on === ( $this->rest( 'GET', '/app/config' )->get_data()['app_enabled'] ?? null ) && ! ( $free_only && $on ), ( $on ? 'on' : 'off' ) . ( $free_only ? ' (Free only)' : ' (Pro)' ) );

		$pass = wp_generate_password( 20 );
		$uid  = wp_insert_user(
			array(
				'user_login' => 'qa_app_off_' . wp_generate_password( 6, false ),
				'user_email' => 'qa-app-off-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => $pass,
				'role'       => 'subscriber',
			)
		);
		if ( is_wp_error( $uid ) ) {
			$this->check( 'AO: throwaway member created', false, $uid->get_error_message() );
			return;
		}
		$login = get_userdata( $uid )->user_login;
		$count = static fn() => count( \WP_Application_Passwords::get_user_application_passwords( $uid ) );
		$sign  = function () use ( $login, $pass ) {
			return $this->rest(
				'POST',
				'/auth/login',
				array(
					'user_login'         => $login,
					'user_password'      => $pass,
					'issue_app_password' => true,
					'device_name'        => 'QA phone',
					'app_id'             => 'jetonomy',
				),
				0
			);
		};

		add_filter( 'jetonomy_app_enabled', '__return_false', 99 );

		$this->check( 'AO2: app off → /app/config app_enabled is false even though Pro set it true', false === ( $this->rest( 'GET', '/app/config' )->get_data()['app_enabled'] ?? null ) );

		$r = $sign();
		wp_set_current_user( 0 );
		$this->check(
			'AO3: app off → password sign-in asking for an app password is refused 403 jetonomy_app_disabled and mints nothing',
			403 === $r->get_status() && 'jetonomy_app_disabled' === ( $r->get_data()['code'] ?? '' ) && 0 === $count(),
			"HTTP {$r->get_status()} passwords {$count()}"
		);

		// Called directly: on a BuddyNext site the route is not registered (BN owns the bridge), the gate must still hold.
		$req = new \WP_REST_Request( 'POST', '/jetonomy/v1/auth/app-connect' );
		$req->set_body_params( array( 'scheme' => 'jetonomyapp', 'bridge_token' => 'x' ) );
		wp_set_current_user( $uid );
		$ex = ( new \Jetonomy\API\Auth_Controller() )->app_connect( $req );
		$this->check( 'AO4: app off → the app-connect exchange is refused 403 before the bridge token is read', is_wp_error( $ex ) && 'jetonomy_app_disabled' === $ex->get_error_code() && 0 === $count() );

		$core = function ( string $success_url ) {
			return wp_is_authorize_application_password_request_valid(
				array(
					'app_name'    => 'QA',
					'app_id'      => wp_generate_uuid4(),
					'success_url' => $success_url,
				),
				wp_get_current_user()
			);
		};
		$ours  = $core( 'jetonomyapp://auth' );
		$third = $core( 'https://example.com/callback' );
		$this->check(
			'AO5: app off → core\'s authorize screen refuses the Jetonomy app, and still lets a third-party app through',
			is_wp_error( $ours ) && in_array( 'jetonomy_app_disabled', $ours->get_error_codes(), true ) && true === $third,
			is_wp_error( $ours ) ? implode( ',', $ours->get_error_codes() ) : 'allowed'
		);

		$bn = (array) apply_filters( 'buddynext_app_connect_schemes', array() );
		$this->check( 'AO6: app off → the Jetonomy scheme is not handed to BuddyNext\'s bridge', ! in_array( 'jetonomyapp', $bn, true ), implode( ',', $bn ) );

		remove_filter( 'jetonomy_app_enabled', '__return_false', 99 );

		if ( $on ) {
			add_filter( 'wp_is_application_passwords_available', '__return_true' ); // Core offers them only on HTTPS or a local site; AO7 tests the app switch.
			$r = $sign();
			remove_filter( 'wp_is_application_passwords_available', '__return_true' );
			wp_set_current_user( 0 );
			$this->check( 'AO7: app on again → the same sign-in gets its app password', 200 === $r->get_status() && ! empty( $r->get_data()['app_password'] ) && 1 === $count(), "HTTP {$r->get_status()} passwords {$count()}" );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
		wp_set_current_user( $this->admin_id );
	}

	private function test_core_door_reconnect(): void {
		if ( ! wp_is_application_passwords_available_for_user( $this->admin_id ) ) {
			$this->skip( 'CN1: core-door reconnect', 'application passwords unavailable' );
			return;
		}
		$user    = get_userdata( $this->admin_id );
		$connect = static function ( string $app_id, string $success_url, string $name ) use ( $user ): array {
			// What wp-admin/authorize-application.php does: validate the request, then create the credential.
			wp_is_authorize_application_password_request_valid(
				array(
					'app_name'    => $name,
					'app_id'      => $app_id,
					'success_url' => $success_url,
				),
				$user
			);
			$created = \WP_Application_Passwords::create_new_application_password(
				$user->ID,
				array(
					'name'   => $name,
					'app_id' => $app_id,
				)
			);
			return is_wp_error( $created ) ? array() : $created[1];
		};
		$live    = static function ( string $uuid ) use ( $user ): bool {
			return null !== \WP_Application_Passwords::get_user_application_password( $user->ID, $uuid );
		};

		$ours  = wp_generate_uuid4();
		$first = $connect( $ours, 'jetonomyapp://auth', 'QA Jetonomy core door 1' );
		$again = $connect( $ours, 'jetonomyapp://auth', 'QA Jetonomy core door 2' );
		$this->check( 'CN1: reconnecting our app through core\'s door removes the old credential', ! empty( $first['uuid'] ) && ! $live( $first['uuid'] ) );
		$this->check( 'CN2: the new credential stays', ! empty( $again['uuid'] ) && $live( $again['uuid'] ) );

		// Other plugins may prune by app_id for every app, so this checks Jetonomy's own rule: a request that hands the
		// credential to a scheme we do not ship sets no replace marker, so Jetonomy retires nothing for it.
		$theirs = wp_generate_uuid4();
		$key    = ( new \ReflectionMethod( \Jetonomy\Integrations\App_Connect::class, 'core_connect_key' ) )->invoke( null, $user->ID, $theirs );
		wp_is_authorize_application_password_request_valid(
			array(
				'app_name'    => 'QA third-party app',
				'app_id'      => $theirs,
				'success_url' => 'https://example.test/callback',
			),
			$user
		);
		$this->check( 'CN3: a third-party app (same app_id on every device, not our scheme) is never marked for replacing', false === get_transient( $key ) );

		if ( ! empty( $again['uuid'] ) ) {
			\WP_Application_Passwords::delete_application_password( $user->ID, $again['uuid'] );
		}
	}

	/**
	 * Smoke-test the 1.7.1 user-blocking routes.
	 *
	 * Blocker is the current (admin) user; the blocked party is the subscriber
	 * fixture. The reverse is deliberately asserted to fail - blocking a
	 * moderator would let a member hide themselves from moderation.
	 */
	private function run_group_j_blocks(): void {
		\WP_CLI::log( '  Group J: User Blocking (1.7.1)' );

		if ( ! $this->test_user_id ) {
			$this->skip( 'J1: block routes', 'no test user' );
			return;
		}

		// J1: Block the subscriber.
		$blocker = get_current_user_id();
		$r    = $this->rest( 'POST', '/users/me/blocks', array( 'user_id' => $this->test_user_id ) );
		$data = $r->get_data();
		$ok   = in_array( $r->get_status(), array( 200, 201 ), true );
		$this->check( 'J1: POST /users/me/blocks -> 200/201', $ok, "HTTP {$r->get_status()} " . wp_json_encode( $data ) . " uid=" . get_current_user_id() . " tu={$this->test_user_id}" );
		$this->check( 'J1: response confirms blocked user', ! empty( $data['user_id'] ) && (int) $data['user_id'] === $this->test_user_id, 'missing/incorrect user_id' );

		// J2: The block shows up in the viewer's list.
		$r    = $this->rest( 'GET', '/users/me/blocks' );
		$data = $r->get_data();
		$rows = is_array( $data ) && isset( $data['data'] ) ? $data['data'] : array();
		$ids  = array_map(
			static function ( $row ) {
				return (int) ( is_array( $row ) ? ( $row['user_id'] ?? 0 ) : ( $row->user_id ?? 0 ) );
			},
			(array) $rows
		);
		$this->check( 'J2: GET /users/me/blocks -> 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'J2: list contains the blocked user', in_array( $this->test_user_id, $ids, true ), 'blocked user absent from list' );

		// J3: Self-block is refused.
		$r = $this->rest( 'POST', '/users/me/blocks', array( 'user_id' => get_current_user_id() ) );
		$this->check( 'J3: self-block -> 400', 400 === $r->get_status(), "HTTP {$r->get_status()}" );

		// J4: Blocking a moderator is refused (subscriber tries to block the admin).
		$r = $this->rest( 'POST', '/users/me/blocks', array( 'user_id' => 1 ), $this->test_user_id );
		$this->check( 'J4: blocking a moderator -> 403', 403 === $r->get_status(), "HTTP {$r->get_status()}" );

		// J5: Unblock (also restores state - no cleanup entry needed).
		$r    = $this->rest( 'DELETE', "/users/me/blocks/{$this->test_user_id}", array(), $blocker );
		$data = $r->get_data();
		$this->check( 'J5: DELETE /users/me/blocks/{id} -> 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
		$this->check( 'J5: response confirms deletion', ! empty( $data['deleted'] ), 'deleted flag not set' );

		// J6: Unblock is idempotent - a repeat DELETE is a 200 no-op, not a 404.
		$r = $this->rest( 'DELETE', "/users/me/blocks/{$this->test_user_id}", array(), $blocker );
		$this->check( 'J6: repeat DELETE -> 200 (idempotent)', 200 === $r->get_status(), "HTTP {$r->get_status()}" );
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Cleanup
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Group H — Subscriber User Tests.
	 *
	 * Tests what a normal subscriber (non-admin) can actually do:
	 * create post, reply, vote, bookmark, subscribe, view notifications.
	 * Also tests they CANNOT do admin things (pin, move, merge, close, resolve flags).
	 */
	private function test_subscriber_actions(): void {
		\WP_CLI::log( '  Group H: Subscriber User Actions' );

		// Ensure test user is a space member (join the space first as admin, then act as subscriber).
		wp_set_current_user( $this->test_user_id );

		// H35: Subscriber can create a post.
		$r = $this->rest( 'POST', '/spaces/' . $this->space->id . '/posts', array(
			'title'   => 'Subscriber QA Post',
			'content' => '<p>Post by subscriber.</p>',
			'type'    => 'discussion',
		), $this->test_user_id );
		$sub_post_id = $r->get_data()['id'] ?? 0;
		$this->check( 'H35: Subscriber creates post → 201', $r->get_status() === 201 );
		if ( $sub_post_id ) {
			$this->cleanup[] = array( 'type' => 'post_rest', 'id' => $sub_post_id );
		}

		// H36: Subscriber can create a reply on their own post.
		if ( $sub_post_id ) {
			$r = $this->rest( 'POST', '/posts/' . $sub_post_id . '/replies', array(
				'content' => '<p>Reply by subscriber.</p>',
			), $this->test_user_id );
			$sub_reply_id = $r->get_data()['id'] ?? 0;
			$this->check( 'H36: Subscriber creates reply → 201', $r->get_status() === 201 );
			if ( $sub_reply_id ) {
				$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => $sub_reply_id );
			}
		}

		// ID1-ID6: client_request_id makes a retried create return the first result instead of a second row.
		$this->test_idempotent_create( $sub_post_id );

		// H37: Subscriber can vote on a post (the admin-created test post).
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', '/posts/' . $this->post_id . '/vote', array(
				'value' => 1,
			), $this->test_user_id );
			$this->check( 'H37: Subscriber votes on post → 200', $r->get_status() === 200, "HTTP {$r->get_status()} " . wp_json_encode( $r->get_data() ) );
			// Undo.
			$this->rest( 'DELETE', '/posts/' . $this->post_id . '/vote', array(), $this->test_user_id );
		}

		// H38: Subscriber can bookmark.
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', '/bookmarks', array(
				'post_id' => $this->post_id,
			), $this->test_user_id );
			$this->check( 'H38: Subscriber bookmarks → 200', $r->get_status() === 200 );
			// Undo.
			$this->rest( 'POST', '/bookmarks', array( 'post_id' => $this->post_id ), $this->test_user_id );
		}

		// H39: Subscriber can subscribe to a post.
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', '/subscriptions', array(
				'object_type' => 'post',
				'object_id'   => $this->post_id,
			), $this->test_user_id );
			$sub_sub_id = $r->get_data()['id'] ?? 0;
			$this->check( 'H39: Subscriber follows post → 200/201', in_array( $r->get_status(), array( 200, 201 ), true ) );
			// Undo.
			if ( $sub_sub_id ) {
				$this->rest( 'DELETE', '/subscriptions/' . $sub_sub_id, array(), $this->test_user_id );
			}
		}

		// H40: Subscriber can view notifications.
		$r = $this->rest( 'GET', '/notifications', array( 'limit' => 5 ), $this->test_user_id );
		$this->check( 'H40: Subscriber views notifications → 200', $r->get_status() === 200 );

		// H41: Subscriber can update own profile.
		$r = $this->rest( 'PATCH', '/users/me', array(
			'bio' => 'Subscriber bio test',
		), $this->test_user_id );
		$this->check( 'H41: Subscriber updates profile → 200', $r->get_status() === 200 );

		// H42: Subscriber CANNOT pin a post (admin-only action).
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', '/posts/' . $this->post_id . '/pin', array(), $this->test_user_id );
			$this->check( 'H42: Subscriber cannot pin → 403', $r->get_status() === 403 );
		}

		// H43: Subscriber CANNOT move a post to another space. The target must be
		// public: an unreadable target correctly answers 404, not 403.
		if ( $this->post_id ) {
			global $wpdb;
			$spaces_tbl = table( 'spaces' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$other = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$spaces_tbl} WHERE status = 'active' AND visibility = 'public' AND id != %d LIMIT 1", (int) $this->space->id ) );
			// phpcs:enable
			$target = $other ? (int) $other->id : (int) $this->space->id;
			$r = $this->rest( 'POST', '/posts/' . $this->post_id . '/move', array(
				'target_space_id' => $target,
			), $this->test_user_id );
			$this->check( 'H43: Subscriber cannot move → 403', $r->get_status() === 403 );
		}

		// H44: Subscriber CANNOT close a post.
		if ( $this->post_id ) {
			$r = $this->rest( 'POST', '/posts/' . $this->post_id . '/close', array(), $this->test_user_id );
			$this->check( 'H44: Subscriber cannot close → 403', $r->get_status() === 403 );
		}

		// H45: Subscriber CANNOT delete another user's post.
		if ( $this->post_id ) {
			$r = $this->rest( 'DELETE', '/posts/' . $this->post_id, array(), $this->test_user_id );
			$this->check( 'H45: Subscriber cannot delete others post → 403', $r->get_status() === 403 );
		}

		// H46: Subscriber CAN edit their own post.
		if ( $sub_post_id ) {
			$r = $this->rest( 'PATCH', '/posts/' . $sub_post_id, array(
				'content' => '<p>Edited by subscriber.</p>',
			), $this->test_user_id );
			$this->check( 'H46: Subscriber edits own post → 200', $r->get_status() === 200 );
		}

		// H47: Subscriber CAN delete their own post.
		if ( $sub_post_id ) {
			$r = $this->rest( 'DELETE', '/posts/' . $sub_post_id, array(), $this->test_user_id );
			$this->check( 'H47: Subscriber deletes own post → 200', $r->get_status() === 200 );
			// A member's delete only trashes; it stays in cleanup for the forced delete.
		}

		// Restore admin.
		wp_set_current_user( $this->admin_id );
	}

	/**
	 * Run the cleanup stack in reverse order.
	 *
	 * REST DELETE is used where an endpoint exists. Direct DB is used only for
	 * objects without a DELETE endpoint (flags, space member rows, notifications
	 * cleaned by cascade).
	 */
	private function cleanup(): void {
		\WP_CLI::log( '  Cleanup...' );

		// Restore admin as actor before cleanup DELETE calls.
		wp_set_current_user( $this->admin_id );

		foreach ( array_reverse( $this->cleanup ) as $item ) {
			switch ( $item['type'] ) {
				// force: a plain DELETE only trashes, and teardown must leave
				// nothing behind (the run asserts the site is unchanged).
				case 'post_rest':
					$this->rest( 'DELETE', "/posts/{$item['id']}", array( 'force' => true ) );
					break;

				case 'reply_rest':
					$this->rest( 'DELETE', "/replies/{$item['id']}", array( 'force' => true ) );
					break;

				case 'space_rest':
					// mode=purge, explicitly. DELETE now defaults to TRANSFER,
					// which archives the space and keeps its content - correct
					// for a customer, wrong for teardown. Without this every
					// qa-actions run left an archived "QA REST Accept Space"
					// behind and they accumulated one per run.
					$this->rest( 'DELETE', "/spaces/{$item['id']}", array( 'mode' => 'purge' ) );
					break;

				case 'flag_db':
					// No DELETE endpoint for flags — remove directly.
					global $wpdb;
					$flags_tbl = table( 'flags' );
					// Filing a flag notifies every real moderator; take those rows with it.
					$flag = \Jetonomy\Models\Flag::find( (int) $item['id'] );
					if ( $flag ) {
						$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . table( 'notifications' ) . " WHERE type = 'moderation' AND object_id = %d AND created_at >= %s", (int) $flag->object_id, $flag->created_at ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
					}
					$wpdb->delete( $flags_tbl, array( 'id' => (int) $item['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					break;

				case 'space_member_db':
					// Remove test user from space directly (no exposed LEAVE endpoint for another user).
					\Jetonomy\Models\SpaceMember::remove( (int) $item['space_id'], (int) $item['user_id'] );
					break;

				case 'restore_bio':
					// Restore admin bio via REST PATCH.
					$this->rest( 'PATCH', '/users/me', array( 'bio' => $this->original_bio ) );
					break;
			}
		}

		// Delete the TL0 test user.
		if ( $this->test_user_id ) {
			wp_delete_user( $this->test_user_id );
		}
		wp_set_current_user( 0 );
		wp_delete_user( $this->admin_id );

		\WP_CLI::log( sprintf( '  Cleaned up %d fixture object(s).', count( $this->cleanup ) ) );
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Helpers
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Record a test result and print a pass/fail line to WP-CLI output.
	 *
	 * @param string $label  Human-readable test description.
	 * @param bool   $ok     Whether the assertion passed.
	 * @param string $detail Optional detail appended on failure.
	 */
	/**
	 * Record a check that could NOT run.
	 *
	 * Skips are counted separately and never inflate the pass count: logged as
	 * `check( '... (skipped)', true )` they would be indistinguishable from real
	 * assertions, and a box where fixtures fail to build would report green while
	 * proving nothing.
	 *
	 * @param string $label  What did not run.
	 * @param string $reason Why not.
	 */
	private function skip( string $label, string $reason = '' ): void {
		$msg = "    SKIP  {$label}";
		if ( $reason ) {
			$msg .= " — {$reason}";
		}
		\WP_CLI::log( $msg );
		++$this->skipped;
	}

	private function check( string $label, bool $ok, string $detail = '' ): void {
		if ( $ok ) {
			\WP_CLI::log( "    PASS  {$label}" );
			$this->pass++;
		} else {
			$msg = "    FAIL  {$label}";
			if ( $detail ) {
				$msg .= " — {$detail}";
			}
			\WP_CLI::warning( $msg );
			$this->fail++;
		}
	}

	/**
	 * Execute a REST request internally via rest_do_request().
	 *
	 * This exercises the full WordPress REST stack (permission callbacks,
	 * controller logic, model layer) without an HTTP round-trip.
	 *
	 * @param string   $method   HTTP method: GET, POST, PATCH, DELETE.
	 * @param string   $route    Route path relative to /jetonomy/v1 (e.g. '/posts/5').
	 * @param array    $params   Query params (GET) or body params (POST/PATCH/DELETE).
	 * @param int|null $as_user  WP user ID to act as, or null to keep current user.
	 * @return \WP_REST_Response
	 */
	/**
	 * XF1: an update carrying only extension-owned data must not be rejected.
	 *
	 * update_item() bailed with "No fields provided for update." whenever no
	 * core post column changed, and it did so BEFORE jetonomy_after_update_post
	 * fired - so Pro's custom-fields listener never ran and the value could not
	 * be saved on its own. The only workaround was to send a title you did not
	 * want to change.
	 *
	 * Free deliberately knows nothing about custom_fields: an extension declares
	 * interest through jetonomy_post_update_has_extension_data. This asserts the
	 * SEAM rather than Pro's field, so it holds with Pro inactive, and it pins
	 * the negative case too - a genuinely empty PATCH must still be rejected
	 * rather than quietly returning 200.
	 */
	private function test_extension_only_update_XF1(): void {
		// Own fixture, created through the MODEL: the shared $this->post_id is trashed by
		// earlier tests, and creating through the REST collection depends on the fixture
		// space still being valid. Only the PATCH needs to go through REST here.
		global $wpdb;
		$spaces_tbl = $wpdb->prefix . 'jt_spaces';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space_id = (int) $wpdb->get_var( "SELECT id FROM {$spaces_tbl} ORDER BY id ASC LIMIT 1" );
		if ( $space_id <= 0 ) {
			$this->check( 'XF1: extension-only update seam', false, 'no space available' );
			return;
		}

		$created = \Jetonomy\Models\Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $this->admin_id,
				'title'     => 'XF1 seam fixture ' . wp_generate_password( 6, false ),
				'content'   => 'seam fixture body',
				'status'    => 'publish',
			)
		);
		$post_id = is_wp_error( $created ) ? 0 : (int) $created;
		if ( $post_id <= 0 ) {
			$this->check( 'XF1: extension-only update seam', false, 'could not create fixture post' );
			return;
		}

		// A genuinely empty update stays rejected, with no claimant.
		$empty = $this->rest( 'PATCH', "/posts/{$post_id}", array(), $this->admin_id );
		$this->check( 'XF1a: empty update is still rejected', 400 === $empty->get_status(), "HTTP {$empty->get_status()}" );

		// With a claimant, the same empty-of-core-columns request goes through so
		// the after-update hooks can fire.
		$claim = static fn() => true;
		add_filter( 'jetonomy_post_update_has_extension_data', $claim, 10, 1 );
		$claimed = $this->rest( 'PATCH', "/posts/{$post_id}", array(), $this->admin_id );
		remove_filter( 'jetonomy_post_update_has_extension_data', $claim, 10 );

		$this->check( 'XF1b: a claiming extension lets the update through', 200 === $claimed->get_status(), "HTTP {$claimed->get_status()}" );

		\Jetonomy\Models\Post::delete( $post_id );
	}

	private function rest( string $method, string $route, array $params = array(), ?int $as_user = null ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/jetonomy/v1' . $route );

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		if ( null !== $as_user ) {
			wp_set_current_user( $as_user );
		}

		$response = rest_do_request( $request );

		// If the response is a WP_Error (routing failure etc.), wrap it so callers
		// can still call get_status() / get_data() without crashing.
		if ( is_wp_error( $response ) ) {
			$error_data = $response->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 500;
			return new \WP_REST_Response( array(
				'code'    => $response->get_error_code(),
				'message' => $response->get_error_message(),
			), $status );
		}

		return $response;
	}


	/**
	 * Content held for approval announces nothing until a moderator approves it,
	 * then announces exactly once, credited to the author (AP1-AP8).
	 *
	 * The create hook fired only at creation, while the content was pending, so
	 * approval never notified subscribers or reached BuddyNext - but @mentions
	 * already notified and activity/reputation were already awarded for content
	 * nobody could read yet.
	 */
	private function test_approval_lifecycle_AP(): void {
		global $wpdb;

		if ( ! $this->test_user_id ) {
			$this->skip( 'AP: approval lifecycle', 'no TL0 test user' );
			return;
		}

		wp_set_current_user( $this->admin_id );
		$space = $this->rest( 'POST', '/spaces', array(
			'title'    => 'QA-N approval space ' . wp_rand(),
			'settings' => array( 'require_approval' => '1' ),
		) );
		$space_id = (int) ( $space->get_data()['id'] ?? 0 );
		if ( 201 !== $space->get_status() || ! $space_id ) {
			$this->check( 'AP: approval space created', false, wp_json_encode( $space->get_data() ) );
			return;
		}
		$this->cleanup[] = array( 'type' => 'space_rest', 'id' => $space_id );

		$handle  = (string) get_userdata( $this->admin_id )->user_nicename;
		$notif_tbl = table( 'notifications' );
		$log_tbl   = table( 'activity_log' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$mentions = static function ( string $type, int $id ) use ( $wpdb, $notif_tbl ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$notif_tbl} WHERE type = 'mention' AND object_type = %s AND object_id = %d", $type, $id ) );
		};
		$created = static function ( string $type, int $id ) use ( $wpdb, $log_tbl ): array {
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$log_tbl} WHERE action = %s AND object_type = %s AND object_id = %d", 'created_' . $type, $type, $id ) ) );
		};
		$rows = static function ( string $type, int $id ) use ( $wpdb, $notif_tbl ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$notif_tbl} WHERE object_type = %s AND object_id = %d", $type, $id ) );
		};
		// phpcs:enable

		// Approve through the real wp-admin AJAX handler (Approve / Not Spam buttons).
		$via_admin = static function ( string $type, int $id ): void {
			$_POST    = array(
				'nonce'       => wp_create_nonce( 'jetonomy_admin' ),
				'object_type' => $type,
				'object_id'   => $id,
			);
			$_REQUEST = $_POST;
			$stop     = static function () {
				return static function () {
					throw new \RuntimeException( 'ajax-done' );
				};
			};
			add_filter( 'wp_doing_ajax', '__return_true' );
			add_filter( 'wp_die_ajax_handler', $stop );
			ob_start();
			try {
				( new \Jetonomy\Admin\Ajax\Moderation_Handler() )->ajax_approve_content();
			} catch ( \RuntimeException $e ) {
				unset( $e ); // wp_send_json_* ends the request here.
			}
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $stop );
			$_POST    = array();
			$_REQUEST = array();
		};
		$count_fires = static function ( string $type, callable $act ): int {
			$hook  = 'jetonomy_after_create_' . $type;
			$fired = 0;
			$probe = static function () use ( &$fired ) {
				++$fired;
			};
			add_action( $hook, $probe );
			$act();
			remove_action( $hook, $probe );
			return $fired;
		};

		$held_post = 0;
		foreach ( array( 'post', 'reply' ) as $type ) {
			if ( 'post' === $type ) {
				$r = $this->rest( 'POST', "/spaces/{$space_id}/posts", array(
					'title'   => 'QA-N held post',
					'content' => "<p>Hello @{$handle}</p>",
					'type'    => 'discussion',
				), $this->test_user_id );
			} else {
				// Admin's own post publishes (staff bypass), the member's reply is held.
				wp_set_current_user( $this->admin_id );
				$parent    = $this->rest( 'POST', "/spaces/{$space_id}/posts", array( 'title' => 'QA-N parent', 'content' => '<p>parent</p>', 'type' => 'discussion' ) );
				$parent_id = (int) ( $parent->get_data()['id'] ?? 0 );
				$r         = $this->rest( 'POST', "/posts/{$parent_id}/replies", array( 'content' => "<p>Hi @{$handle}</p>" ), $this->test_user_id );
			}
			$id = (int) ( $r->get_data()['id'] ?? 0 );
			if ( 201 !== $r->get_status() || ! $id ) {
				$this->check( "AP: member {$type} created in approval space", false, wp_json_encode( $r->get_data() ) );
				continue;
			}

			$this->check( "AP: member {$type} is held as pending", 'pending' === ( $r->get_data()['status'] ?? '' ), (string) ( $r->get_data()['status'] ?? '' ) );
			$this->check( "AP: pending {$type} sends no mention", 0 === $mentions( $type, $id ) );
			$this->check( "AP: pending {$type} has zero notification rows", 0 === $rows( $type, $id ), (string) $rows( $type, $id ) );
			$this->check( "AP: pending {$type} logs no activity / reputation", array() === $created( $type, $id ) );

			// Approve as the admin: the activity must still be the author's. The
			// post goes through the moderation queue (REST service entry), the
			// reply through the wp-admin AJAX handler.
			wp_set_current_user( $this->admin_id );
			$fired = $count_fires(
				$type,
				function () use ( $type, $id, $via_admin ) {
					if ( 'post' === $type ) {
						\Jetonomy\Moderation\Moderation_Service::set_object_status( $this->admin_id, $type, $id, 'approve' );
					} else {
						$via_admin( $type, $id );
					}
				}
			);
			if ( 'post' === $type ) {
				$held_post = $id;
			}

			$this->check( "AP: approving the {$type} fires its create hook once", 1 === $fired, (string) $fired );

			$this->check( "AP: approved {$type} mentions exactly once", 1 === $mentions( $type, $id ), (string) $mentions( $type, $id ) );
			$this->check(
				"AP: approved {$type} activity logged once, for the author",
				array( $this->test_user_id ) === $created( $type, $id ),
				wp_json_encode( $created( $type, $id ) )
			);
		}

		// Holding a live post and approving it again must not re-announce it.
		if ( $held_post ) {
			\Jetonomy\Moderation\Moderation_Service::set_object_status( $this->admin_id, 'post', $held_post, 'hold' );
			$fired = $count_fires( 'post', fn() => $via_admin( 'post', $held_post ) );
			$this->check( 'AP: re-approving a post that was live does not re-announce', 0 === $fired && 1 === $mentions( 'post', $held_post ), "fired={$fired} mentions=" . $mentions( 'post', $held_post ) );
		}

		// Not Spam on content caught as spam at creation (Akismet false positive) announces it once.
		$spam_id = (int) \Jetonomy\Models\Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $this->test_user_id,
				'title'     => 'QA-N2 spam false positive',
				'content'   => "<p>Hey @{$handle}</p>",
				'status'    => 'spam',
			)
		);
		$fired   = $count_fires( 'post', fn() => $via_admin( 'post', $spam_id ) );
		$this->check( 'AP: approving spam content announces it once', 1 === $fired && 1 === $mentions( 'post', $spam_id ), "fired={$fired} mentions=" . $mentions( 'post', $spam_id ) );
		\Jetonomy\Models\Post::delete( $spam_id );

		// Draft then Publish now honours require_approval: held, silent until approved.
		$draft    = $this->rest( 'POST', "/spaces/{$space_id}/posts", array(
			'title'   => 'QA-N2 draft publish-now',
			'content' => "<p>Draft @{$handle}</p>",
			'type'    => 'discussion',
			'status'  => 'draft',
		), $this->test_user_id );
		$draft_id = (int) ( $draft->get_data()['id'] ?? 0 );
		$now      = $draft_id ? $this->rest( 'PATCH', "/posts/{$draft_id}", array( 'status' => 'publish' ), $this->test_user_id ) : null;
		$this->check(
			'AP: publish-now of a member draft under require_approval is held',
			$now && 'pending' === ( $now->get_data()['status'] ?? '' ) && 0 === $rows( 'post', $draft_id ),
			$now ? wp_json_encode( array( $now->get_status(), $now->get_data()['status'] ?? '', $rows( 'post', $draft_id ) ) ) : 'no draft'
		);
		wp_set_current_user( $this->admin_id );
		if ( $draft_id ) {
			$fired = $count_fires( 'post', fn() => \Jetonomy\Moderation\Moderation_Service::set_object_status( $this->admin_id, 'post', $draft_id, 'approve' ) );
			$this->check( 'AP: approving the held draft announces it once', 1 === $fired && 1 === $mentions( 'post', $draft_id ), "fired={$fired} mentions=" . $mentions( 'post', $draft_id ) );
		}

		wp_set_current_user( $this->admin_id );
	}


	/**
	 * @covers do_action( 'jetonomy_post_publish_transition' )
	 *
	 * Hook fired at: includes/models/class-post.php (Post::create when
	 * created publish; Post::update on publish transitions). (H48)
	 * Consumers: 1 (Pro analytics aggregate — the delta/created_at
	 * contract below is exactly what keeps the aggregate in lockstep
	 * with status='publish' query paths; audit A3).
	 */
	private function test_hook_jetonomy_post_publish_transition_H48(): void {
		$events   = array();
		$listener = function ( $id, $delta, $created_at ) use ( &$events ) {
			$events[] = array( (int) $id, (int) $delta, (string) $created_at );
		};
		add_action( 'jetonomy_post_publish_transition', $listener, 10, 3 );

		// Publish create → +1 carrying created_at.
		$post_id = \Jetonomy\Models\Post::create(
			array(
				'space_id'      => (int) $this->space->id,
				'author_id'     => $this->admin_id,
				'title'         => 'QA H48 publish transition',
				'slug'          => 'qa-h48-transition-' . wp_rand(),
				'content'       => 'transition fixture',
				'content_plain' => 'transition fixture',
				'type'          => 'topic',
			)
		);
		$created_ok = ! is_wp_error( $post_id ) && (int) $post_id > 0;
		if ( $created_ok ) {
			$this->cleanup[]   = array( 'type' => 'post_rest', 'id' => (int) $post_id );
			$this->h48_post_id = (int) $post_id;
		}
		$this->check(
			'H48: publish create fires +1 with created_at',
			$created_ok && 1 === count( $events ) && 1 === $events[0][1] && '' !== $events[0][2],
			'expected one +1 event with a created_at payload'
		);

		// Publish → trash → -1; trash → pending stays silent; approval → +1.
		\Jetonomy\Models\Post::update( (int) $post_id, array( 'status' => 'trash' ) );
		$this->check( 'H48: trash fires -1', 2 === count( $events ) && -1 === $events[1][1] );

		\Jetonomy\Models\Post::update( (int) $post_id, array( 'status' => 'pending' ) );
		$this->check( 'H48: trash→pending stays silent (no publish edge)', 2 === count( $events ) );

		\Jetonomy\Models\Post::update( (int) $post_id, array( 'status' => 'publish' ) );
		$this->check( 'H48: pending→publish approval fires +1', 3 === count( $events ) && 1 === $events[2][1] );

		remove_action( 'jetonomy_post_publish_transition', $listener, 10 );
	}


	/**
	 * @covers do_action( 'jetonomy_reply_publish_transition' )
	 *
	 * Hook fired at: includes/models/class-reply.php (Reply::create when
	 * created publish; Reply::update on publish transitions). (H49)
	 * Consumers: 1 (Pro analytics aggregate).
	 */
	private function test_hook_jetonomy_reply_publish_transition_H49(): void {
		if ( $this->h48_post_id <= 0 ) {
			$this->check( 'H49: reply publish transition', false, 'H48 parent-post fixture missing' );
			return;
		}

		$events   = array();
		$listener = function ( $id, $delta, $created_at ) use ( &$events ) {
			$events[] = array( (int) $id, (int) $delta, (string) $created_at );
		};
		add_action( 'jetonomy_reply_publish_transition', $listener, 10, 3 );

		$reply_id = \Jetonomy\Models\Reply::create(
			array(
				'post_id'       => $this->h48_post_id,
				'author_id'     => $this->admin_id,
				'content'       => 'transition reply fixture',
				'content_plain' => 'transition reply fixture',
			)
		);
		$created_ok = ! is_wp_error( $reply_id ) && (int) $reply_id > 0;
		if ( $created_ok ) {
			$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => (int) $reply_id );
		}
		$this->check(
			'H49: reply publish create fires +1 with created_at',
			$created_ok && 1 === count( $events ) && 1 === $events[0][1] && '' !== $events[0][2],
			'expected one +1 event with a created_at payload'
		);

		\Jetonomy\Models\Reply::update( (int) $reply_id, array( 'status' => 'trash' ) );
		$this->check( 'H49: reply trash fires -1', 2 === count( $events ) && -1 === $events[1][1] );

		remove_action( 'jetonomy_reply_publish_transition', $listener, 10 );
	}


	/**
	 * @generated qa-stub-gen — fill in fixture-specific assertions
	 * @covers wp_ajax_jetonomy_generate_invite
	 *
	 * Handler:    Admin\Ajax\Spaces_Handler::generate_invite
	 * Nonce:      jetonomy_admin
	 * Capability: jetonomy_manage_spaces
	 */
	private function test_ajax_generate_invite_X1(): void {
		// The wp_ajax_ handler wp_die()s on wp_send_json_*; exercise the model
		// layer it wraps (InviteLink::generate) so coverage runs in-process.
		$action = 'jetonomy_generate_invite'; // AJAX action under test (Spaces_Handler::ajax_generate_invite).
		wp_set_current_user( $this->admin_id );
		$spaces   = \Jetonomy\Models\Space::list_all( 'active', 1 );
		$space_id = ! empty( $spaces ) ? (int) $spaces[0]->id : 0;
		if ( ! $space_id ) {
			$this->check( "X1: {$action} (no active space)", false, 'no active space to test against' );
			return;
		}
		$token = \Jetonomy\Models\InviteLink::generate( $space_id, $this->admin_id, 3 );
		$this->check( 'X1: InviteLink::generate returns a token', is_string( $token ) && strlen( $token ) >= 16, 'token=' . wp_json_encode( $token ) );
		$row = $token ? \Jetonomy\Models\InviteLink::find_by_token( $token ) : null;
		$this->check( 'X1: invite link persisted to the space', $row && (int) $row->space_id === $space_id, 'row missing or wrong space' );
		if ( $row ) {
			\Jetonomy\Models\InviteLink::revoke( (int) $row->id, $space_id ); // cleanup.
		}
	}


	/**
	 * @generated qa-stub-gen — fill in fixture-specific assertions
	 * @covers wp_ajax_jetonomy_list_invites
	 *
	 * Handler:    Admin\Ajax\Spaces_Handler::list_invites
	 * Nonce:      jetonomy_admin
	 * Capability: jetonomy_manage_spaces
	 */
	private function test_ajax_list_invites_X2(): void {
		$action = 'jetonomy_list_invites'; // AJAX action under test (Spaces_Handler::ajax_list_invites).
		wp_set_current_user( $this->admin_id );
		$spaces   = \Jetonomy\Models\Space::list_all( 'active', 1 );
		$space_id = ! empty( $spaces ) ? (int) $spaces[0]->id : 0;
		if ( ! $space_id ) {
			$this->check( "X2: {$action} (no active space)", false, 'no active space to test against' );
			return;
		}
		$token = \Jetonomy\Models\InviteLink::generate( $space_id, $this->admin_id );
		$list  = \Jetonomy\Models\InviteLink::list_by_space( $space_id );
		$found = false;
		foreach ( (array) $list as $inv ) {
			if ( isset( $inv->token ) && $inv->token === $token ) {
				$found = true;
				break;
			}
		}
		$this->check( 'X2: list_by_space returns the generated link', $found, 'generated token not found in list of ' . count( (array) $list ) );
		$row = \Jetonomy\Models\InviteLink::find_by_token( $token );
		if ( $row ) {
			\Jetonomy\Models\InviteLink::revoke( (int) $row->id, $space_id ); // cleanup.
		}
	}


	/**
	 * @generated qa-stub-gen — fill in fixture-specific assertions
	 * @covers wp_ajax_jetonomy_revoke_invite
	 *
	 * Handler:    Admin\Ajax\Spaces_Handler::revoke_invite
	 * Nonce:      jetonomy_admin
	 * Capability: jetonomy_manage_spaces
	 */
	private function test_ajax_revoke_invite_X3(): void {
		$action = 'jetonomy_revoke_invite'; // AJAX action under test (Spaces_Handler::ajax_revoke_invite).
		wp_set_current_user( $this->admin_id );
		$spaces   = \Jetonomy\Models\Space::list_all( 'active', 1 );
		$space_id = ! empty( $spaces ) ? (int) $spaces[0]->id : 0;
		if ( ! $space_id ) {
			$this->check( "X3: {$action} (no active space)", false, 'no active space to test against' );
			return;
		}
		$token = \Jetonomy\Models\InviteLink::generate( $space_id, $this->admin_id );
		$row   = \Jetonomy\Models\InviteLink::find_by_token( $token );
		$this->check( 'X3: fixture invite created', (bool) $row, 'could not create an invite to revoke' );
		if ( ! $row ) {
			return;
		}
		$ok = \Jetonomy\Models\InviteLink::revoke( (int) $row->id, $space_id );
		$this->check( 'X3: InviteLink::revoke returns true', (bool) $ok, 'revoke returned a falsey value' );
		$gone = \Jetonomy\Models\InviteLink::find_by_token( $token );
		$this->check( 'X3: invite row deleted after revoke', null === $gone, 'row still present after revoke' );
	}

	/**
	 * Smoke-test DELETE /users/me (1.7.1 — in-app account deletion, Apple
	 * Guideline 5.1.1(v) / GDPR Art. 17).
	 *
	 * Creates a throwaway user with a self-authored post, a reply that
	 * targets the shared admin fixture post (so a jt_notifications row is
	 * created with actor_id = the throwaway user), and a vote. Deletes the
	 * account via the route and asserts: the WP account is gone, the
	 * authored content survives tombstoned (author_id = 0, renders
	 * "Deleted account"), the notification's actor_id is nullified, votes are
	 * purged, and the guard rails (bad password / missing confirm / admin)
	 * reject correctly.
	 */
	private function run_group_k_delete_account(): void {
		\WP_CLI::log( '  Group K: Account Deletion (1.7.1)' );

		// This group makes 3 real calls against the rate-limited DELETE
		// /users/me route (K1, K2, K4 — K3 is refused before the limiter
		// runs). The bucket is per-IP and CLI has no REMOTE_ADDR, so every
		// run shares the same 'unknown'-IP bucket. Reset it here so
		// `wp jetonomy qa-actions` stays safely re-runnable inside the same
		// hour instead of tripping its own limiter on the second run — the
		// same reason the rest of this suite never exercises the real
		// login/register/lost-password endpoints via REST either.
		delete_transient( 'jt_auth_delete_account_' . md5( \Jetonomy\client_ip() ?: 'unknown' ) );

		if ( ! $this->post_id ) {
			$this->skip( 'K: account deletion', 'no fixture post' );
			return;
		}

		$ts       = time();
		$password = wp_generate_password( 20 );
		$uid      = wp_insert_user(
			array(
				'user_login'   => 'jt_qa_del_' . $ts,
				'user_pass'    => $password,
				'user_email'   => 'jt-qa-del-' . $ts . '@test.local',
				'role'         => 'subscriber',
				'display_name' => 'QA Delete Test User',
			)
		);
		if ( is_wp_error( $uid ) || ! $uid ) {
			$this->check( 'K: fixture user created', false, is_wp_error( $uid ) ? $uid->get_error_message() : 'wp_insert_user failed' );
			return;
		}
		$uid = (int) $uid;

		// Self-authored fixture post (asserts the tombstone survives).
		$post_id = \Jetonomy\Models\Post::create(
			array(
				'space_id'      => (int) $this->space->id,
				'author_id'     => $uid,
				'title'         => 'QA K delete-account fixture post',
				'slug'          => 'qa-k-delete-account-' . $ts,
				'content'       => 'fixture',
				'content_plain' => 'fixture',
				'type'          => 'topic',
			)
		);
		$post_id = ! is_wp_error( $post_id ) ? (int) $post_id : 0;

		// Reply BY the throwaway user on the admin's fixture post — fires a
		// reply_to_post notification to the admin with actor_id = $uid.
		$r        = $this->rest(
			'POST',
			"/posts/{$this->post_id}/replies",
			array( 'content' => '<p>Reply by the soon-to-be-deleted user.</p>' ),
			$uid
		);
		$reply_id = (int) ( $r->get_data()['id'] ?? 0 );

		// A vote by the throwaway user.
		$this->rest( 'POST', "/posts/{$this->post_id}/vote", array( 'value' => 1 ), $uid );

		global $wpdb;
		$notifications_tbl = table( 'notifications' );
		$votes_tbl         = table( 'votes' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$notif_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$notifications_tbl} WHERE actor_id = %d", $uid ) );
		$this->check( 'K0: fixture notification exists with actor_id = throwaway user', $notif_before > 0, "notif_before={$notif_before}" );

		// K1: missing confirm → 400 (schema-required arg).
		$r = $this->rest( 'DELETE', '/users/me', array( 'password' => $password ), $uid );
		$this->check( 'K1: DELETE /users/me without confirm → 400', 400 === $r->get_status(), "HTTP {$r->get_status()}" );

		// K2: wrong password → 403.
		$r = $this->rest(
			'DELETE',
			'/users/me',
			array(
				'password' => 'definitely-the-wrong-password',
				'confirm'  => 'DELETE',
			),
			$uid
		);
		$this->check( 'K2: DELETE /users/me with wrong password → 403', 403 === $r->get_status(), "HTTP {$r->get_status()}" );

		// K3: admins are refused — they use wp-admin instead.
		$r = $this->rest( 'DELETE', '/users/me', array( 'confirm' => 'DELETE' ), $this->admin_id );
		$this->check( 'K3: admin DELETE /users/me → 403', 403 === $r->get_status(), "HTTP {$r->get_status()}" );

		// K4: correct password + confirm → 200: WordPress's erasure request is filed and emailed; nothing is deleted yet.
		// Mail is stubbed: WP-CLI's PHP may have no working mailer, and this group tests the request, not delivery.
		add_filter( 'pre_wp_mail', '__return_true' );
		$send = function () use ( $password, $uid ) {
			return $this->rest(
				'DELETE',
				'/users/me',
				array(
					'password' => $password,
					'confirm'  => 'DELETE',
				),
				$uid
			);
		};
		$r          = $send();
		$data       = $r->get_data();
		$request_id = (int) ( $data['request_id'] ?? 0 );
		$request    = $request_id ? wp_get_user_request( $request_id ) : null;
		$this->check( 'K4: DELETE /users/me → 200 with a pending erasure request', 200 === $r->get_status() && ! empty( $data['requested'] ) && empty( $data['deleted'] ) && 'request-pending' === ( $data['status'] ?? '' ), "HTTP {$r->get_status()} status=" . ( $data['status'] ?? '' ) );
		$this->check(
			'K4b: the request is core\'s remove_personal_data for the member\'s email, marked as started from the app',
			$request && 'remove_personal_data' === $request->action_name && $request->email === get_userdata( $uid )->user_email && ! empty( $request->request_data[ \Jetonomy\Privacy::APP_DELETE_FLAG ] )
		);
		wp_cache_delete( $uid, 'users' );
		$this->check( 'K4c: nothing is deleted before the member confirms', (bool) get_userdata( $uid ) && ( ! $post_id || $uid === (int) \Jetonomy\Models\Post::find( $post_id )->author_id ) );
		delete_transient( 'jt_auth_delete_account_' . md5( \Jetonomy\client_ip() ?: 'unknown' ) );
		$again = $send();
		$this->check( 'K4d: asking again reuses the same request instead of filing a second one', 200 === $again->get_status() && (int) ( $again->get_data()['request_id'] ?? 0 ) === $request_id, 'request_id=' . (int) ( $again->get_data()['request_id'] ?? 0 ) );

		// The member opens the confirmation link: core marks it confirmed, Jetonomy erases and deletes the account.
		wp_set_current_user( 0 );
		do_action( 'user_request_action_confirmed', $request_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action, fired as its confirm link does.
		$finish = array( $request_id, 0, 1 );
		\Jetonomy\Queue::cancel( \Jetonomy\Privacy::FINISH_HOOK, $finish );
		do_action_ref_array( \Jetonomy\Privacy::FINISH_HOOK, $finish ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a jetonomy_ constant.
		clean_post_cache( $request_id );
		$this->check( 'K4e: confirming finishes the request without the site owner (request-completed)', 'request-completed' === get_post_status( $request_id ), (string) get_post_status( $request_id ) );

		$this->drain_erase_job( $uid );

		// K5: the WP account is gone. Checked against the DB row directly, not
		// just get_userdata() — core's wp_delete_user() does not check the
		// return value of its own internal $wpdb->delete( $wpdb->users, ... )
		// call, so a transient DB error there can still leave wp_delete_user()
		// reporting success (and the object cache cleared) while the row
		// survives. A cache-only assertion would pass in that case; the direct
		// SELECT does not.
		wp_cache_delete( $uid, 'users' );
		$row_still_present = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d", $uid ) );
		$this->check( 'K5: wp_users row gone', ! $row_still_present, 'row still present in wp_users after DELETE /users/me reported success' );

		// K6/K7: authored content survives, tombstoned.
		if ( $post_id ) {
			$post_row = \Jetonomy\Models\Post::find( $post_id );
			$this->check( 'K6: authored post survives with author_id = 0', $post_row && 0 === (int) $post_row->author_id, $post_row ? "author_id={$post_row->author_id}" : 'post missing' );
			if ( $post_row ) {
				$display = \Jetonomy\Author::for_display( (int) $post_row->author_id, $post_row );
				$this->check( 'K6b: tombstoned post renders "Deleted account"', 'Deleted account' === $display['name'], 'name=' . $display['name'] );
			}
		} else {
			$this->check( 'K6: authored post fixture created', false, 'Post::create() failed' );
		}

		if ( $reply_id ) {
			$reply_row = \Jetonomy\Models\Reply::find( $reply_id );
			$this->check( 'K7: authored reply survives with author_id = 0', $reply_row && 0 === (int) $reply_row->author_id, $reply_row ? "author_id={$reply_row->author_id}" : 'reply missing' );
		} else {
			$this->check( 'K7: authored reply fixture created', false, 'reply create returned no id' );
		}

		// K8: jt_notifications.actor_id nullified — the deleted user no
		// longer shows up as the actor on the admin's notification.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$notif_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$notifications_tbl} WHERE actor_id = %d", $uid ) );
		$this->check( 'K8: notifications.actor_id nullified', 0 === $notif_after, "notif_after={$notif_after}" );

		// K9: no orphan jt_votes rows remain for the deleted user.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$votes_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$votes_tbl} WHERE user_id = %d", $uid ) );
		$this->check( 'K9: votes purged', 0 === $votes_after, "votes_after={$votes_after}" );

		// K10: an erasure request the site owner filed (not from the app) still waits for the owner.
		$other_email = 'jt-qa-del-owner-' . $ts . '@test.local';
		$other       = (int) wp_insert_user(
			array(
				'user_login' => 'jt_qa_del_owner_' . $ts,
				'user_pass'  => wp_generate_password( 20 ),
				'user_email' => $other_email,
				'role'       => 'subscriber',
			)
		);
		$owner_req   = wp_create_user_request( $other_email, 'remove_personal_data' );
		if ( $other && ! is_wp_error( $owner_req ) ) {
			do_action( 'user_request_action_confirmed', $owner_req ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action.
			clean_post_cache( $owner_req );
			wp_cache_delete( $other, 'users' );
			$this->check( 'K10: a request the site owner filed is not finished automatically', (bool) get_userdata( $other ) && 'request-confirmed' === get_post_status( $owner_req ), (string) get_post_status( $owner_req ) );
			wp_delete_post( $owner_req, true );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $other );
		} else {
			$this->check( 'K10: owner-filed fixture created', false );
		}
		if ( $request_id ) {
			wp_delete_post( $request_id, true );
		}
		remove_filter( 'pre_wp_mail', '__return_true' );

		// Cleanup — the fixture rows are now anonymized (author_id = 0), not
		// owned by any session, so remove them via the models rather than REST.
		// Model deletes (not raw $wpdb->delete) so the space's post_count and the
		// post's reply_count decrement — raw row deletes leaked +1 space
		// post_count per run. Reply first, then post, so
		// the reply's parent-post decrement lands on a row that still exists.
		wp_set_current_user( $this->admin_id );
		if ( $reply_id ) {
			\Jetonomy\Models\Reply::delete( $reply_id );
		}
		if ( $post_id ) {
			\Jetonomy\Models\Post::delete( $post_id );
		}

		// Safety net: never leave the fixture ACCOUNT behind in the live
		// wp_users table, regardless of what K4/K5 found — a real 429
		// (bucket exhausted by a prior run in the same hour) or the
		// wp_delete_user() edge case K5 now guards against would otherwise
		// leak a "jt_qa_del_*" account into the site's real user list forever.
		// Checked against the DB directly (see K5) rather than get_userdata().
		if ( (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d", $uid ) ) ) {
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			wp_delete_user( $uid );
		}
	}


	/**
	 * @covers GET /media
	 *
	 * Endpoint purpose: list uploaded media (the READ half; POST /media uploads).
	 * Permission:       current_user_can( 'jetonomy_manage_settings' )
	 *
	 * Added in 1.9.1. The route has registered GET + POST for some time, but the
	 * manifest listed only POST, so the app's `GET /media` call (api/media.ts)
	 * showed up as a call to a nonexistent route once the parity check started
	 * verifying methods. Covering the GET keeps the
	 * manifest entry honest instead of relying on it being remembered.
	 */
	/**
	 * PV1: a private reply is private on every read path, and a hidden space
	 * never confirms it exists.
	 *
	 * GET /replies/{id} and the profile Replies list used to return the body
	 * of a private reply to anyone; /privileged-members answered 200 for a
	 * hidden space that every other route answers 404 for.
	 */
	private function test_private_reply_and_hidden_space_PV1(): void {
		if ( ! $this->post_id ) {
			$this->skip( 'PV1: private reply', 'no test post' );
			return;
		}

		$token    = 'pvonezq' . strtolower( wp_generate_password( 6, false, false ) );
		$r        = $this->rest( 'POST', "/posts/{$this->post_id}/replies", array( 'content' => "<p>PV1 private body {$token}</p>", 'is_private' => true ), $this->test_user_id );
		$reply_id = (int) ( $r->get_data()['id'] ?? 0 );
		$this->check( 'PV1: private reply created', $reply_id > 0, "HTTP {$r->get_status()}" );
		if ( ! $reply_id ) {
			return;
		}
		$this->cleanup[] = array( 'type' => 'reply_rest', 'id' => $reply_id );

		// A private reply the viewer may not read answers exactly like a missing one.
		$guest = $this->rest( 'GET', "/replies/{$reply_id}", array(), 0 );
		$this->check(
			'PV1: GET /replies/{id} as guest answers like a missing reply',
			404 === $guest->get_status() && 'jetonomy_not_found' === ( $guest->get_data()['code'] ?? '' ) && false === strpos( (string) wp_json_encode( $guest->get_data() ), 'PV1 private body' ),
			"HTTP {$guest->get_status()} or body present"
		);

		$author = $this->rest( 'GET', "/replies/{$reply_id}", array(), $this->test_user_id )->get_data();
		$this->check( 'PV1: GET /replies/{id} shows the author their own private reply', empty( $author['is_private_hidden'] ), 'author was refused' );

		// Results only: meta.terms echoes the searched words back, so the whole body always holds the token.
		$found = static fn( $res ): bool => false !== strpos( (string) wp_json_encode( $res->get_data()['data'] ?? array() ), $token );
		$guest = $this->rest( 'GET', '/search', array( 'q' => $token, 'type' => 'reply' ), 0 );
		$this->check( 'PV1: reply search never returns a private reply to a guest', ! $found( $guest ) && 0 === (int) ( $guest->get_headers()['X-WP-Total'] ?? $guest->get_data()['meta']['total'] ?? 0 ), 'row or count leaked' );
		// The search runs on MySQL FULLTEXT. A database whose FULLTEXT index no longer sees new rows (seen after a MySQL
		// crash: new doc ids collide with ids already marked deleted) fails this for every search, so it is reported
		// as the site's index, not as a privacy bug. Fix on the site: ALTER TABLE <prefix>jt_replies FORCE.
		global $wpdb;
		$ft_sees_new = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \Jetonomy\table( 'replies' ) . ' WHERE id = %d AND MATCH(content_plain) AGAINST(%s IN BOOLEAN MODE)', $reply_id, '+' . $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! $ft_sees_new ) {
			$this->skip( 'PV1: reply search still finds it for its author', 'this database\'s FULLTEXT index does not see new replies; rebuild it with ALTER TABLE ' . \Jetonomy\table( 'replies' ) . ' FORCE' );
		} else {
			$this->check( 'PV1: reply search still finds it for its author', $found( $this->rest( 'GET', '/search', array( 'q' => $token, 'type' => 'reply' ), $this->test_user_id ) ), 'author search empty' );
		}

		wp_set_current_user( 0 );
		$rows = array_filter( \Jetonomy\Models\Reply::list_by_user( $this->test_user_id, 50 ), static fn( $row ) => (int) $row->id === $reply_id );
		$row  = reset( $rows );
		$this->check( 'PV1: profile replies list hides a private body from guests', $row && ! empty( $row->is_private_hidden ) && '' === (string) ( $row->content ?? '' ), 'row missing or body present' );

		wp_set_current_user( $this->admin_id );
		$space_id = \Jetonomy\Models\Space::create(
			array(
				'title'       => 'PV1 hidden ' . wp_generate_password( 6, false ),
				'visibility'  => 'hidden',
				'join_policy' => 'invite',
				'type'        => 'forum',
				'author_id'   => $this->admin_id,
			)
		);
		if ( is_wp_error( $space_id ) || ! $space_id ) {
			$this->skip( 'PV1: hidden space', 'could not create fixture' );
			return;
		}
		$this->cleanup[] = array( 'type' => 'space_rest', 'id' => (int) $space_id );

		$status = $this->rest( 'GET', "/spaces/{$space_id}/privileged-members", array(), 0 )->get_status();
		$this->check( 'PV1: /privileged-members of a hidden space is 404 for a guest', 404 === $status, "HTTP {$status}" );

		wp_set_current_user( $this->admin_id );
	}

	private function test_media_B13(): void {
		$r    = $this->rest( 'GET', '/media', array( 'per_page' => 5 ), $this->admin_id );
		$data = $r->get_data();
		$this->check( 'B13: GET /media as admin → 200', 200 === $r->get_status(), "HTTP {$r->get_status()}" );

		$items = is_array( $data ) ? ( $data['data'] ?? $data['items'] ?? null ) : null;
		$this->check( 'B13: GET /media returns a list payload', is_array( $items ), 'no array payload' );

		// Gated on jetonomy_manage_settings, not merely on being logged in.
		$r = $this->rest( 'GET', '/media', array(), 0 );
		$this->check(
			'B13: GET /media as guest → 401/403',
			in_array( $r->get_status(), array( 401, 403 ), true ),
			"HTTP {$r->get_status()}"
		);

		wp_set_current_user( $this->admin_id );
	}


	/**
	 * @generated qa-stub-gen — fill in fixture-specific assertions
	 * @covers wp_ajax_jetonomy_reorder_spaces
	 *
	 * Handler:    includes/admin/ajax/class-spaces-handler.php::ajax_reorder_spaces
	 * Nonce:      jetonomy_admin
	 * Capability: jetonomy_manage_spaces
	 */
	/**
	 * X4: the Spaces drag-and-drop reorder handler.
	 *
	 * Asserts the wiring and the ORDERING MATH, not the AJAX transport. The
	 * handler exits via wp_send_json_*, which cannot be invoked in-process
	 * without output buffering and a die-handler swap; the part that can
	 * actually be wrong is jetonomy_reorder_offset(), because a page-2 reorder
	 * that computes offset 0 silently rewrites page 1's order.
	 */
	private function test_ajax_reorder_spaces_X4(): void {
		// Source-level, not has_action(): the admin AJAX handlers are only
		// instantiated behind is_admin(), which is false under WP-CLI, so a
		// runtime hook check would fail here for an environment reason and
		// tell us nothing about the product.
		$action      = 'jetonomy_reorder_spaces';
		$handler_src = (string) file_get_contents( JETONOMY_DIR . 'includes/admin/ajax/class-spaces-handler.php' );
		$this->check(
			'X4: wp_ajax_jetonomy_reorder_spaces is registered',
			false !== strpos( $handler_src, 'wp_ajax_' . $action ),
			"no add_action for wp_ajax_{$action} in class-spaces-handler.php"
		);

		// Page 1 starts at 0; page 3 at 20 per page starts at 40. An offset that
		// ignores paged would renumber the wrong rows.
		$this->check(
			'X4: reorder offset respects the current page',
			0 === jetonomy_reorder_offset( 1, 20 ) && 40 === jetonomy_reorder_offset( 3, 20 ),
			sprintf( 'page1=%d page3=%d', jetonomy_reorder_offset( 1, 20 ), jetonomy_reorder_offset( 3, 20 ) )
		);

		// The handler is capability-gated, not merely nonce-gated. A nonce proves
		// the request came from our screen, never that the user may reorder.
		$has_cap = (bool) preg_match(
			'/function ajax_reorder_spaces.*?current_user_can\(\s*.jetonomy_manage_spaces./s',
			$handler_src
		);
		$this->check(
			'X4: reorder is gated on jetonomy_manage_spaces, not just a nonce',
			$has_cap,
			'no capability check found in ajax_reorder_spaces()'
		);
	}
}
