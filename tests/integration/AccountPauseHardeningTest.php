<?php
/**
 * A member whose account is paused for deletion: hidden on every read, refused on every write, and the delete job
 * matches their own request by user id. Each test fails on the first 2.2.3 build of the wait.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Permissions\Content_Gate;
use Jetonomy\Permissions\Permission_Engine;
use Jetonomy\Privacy;
use Jetonomy\Queue;

class AccountPauseHardeningTest extends WP_UnitTestCase {

	private int $space;
	private int $member;
	private int $viewer;
	private int $topic;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		delete_option( 'jetonomy_settings' );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'jetonomy_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->space  = (int) Space::create(
			array(
				'title'      => 'Pause ' . wp_rand( 1000, 9999 ),
				'visibility' => 'public',
				'type'       => 'qa',
			)
		);
		$this->member = self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Pausedperson',
				'user_login'   => 'pausedperson' . wp_rand( 100, 999 ),
			)
		);
		$this->viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		SpaceMember::add( $this->space, $this->member );
		SpaceMember::add( $this->space, $this->viewer );
		$this->topic = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $this->viewer,
				'title'     => 'Question',
				'content'   => 'q',
				'status'    => 'publish',
			)
		);
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** The member asks, confirms, and is paused. */
	private function pause(): int {
		$filed = Privacy::request_account_deletion( get_userdata( $this->member ) );
		wp_set_current_user( $this->member ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		$this->assertTrue( Privacy::is_paused( $this->member ) );
		return (int) $filed['request_id'];
	}

	private function rest( string $method, string $route, int $as, array $body = array() ): \WP_REST_Response {
		wp_set_current_user( $as );
		$request = new \WP_REST_Request( $method, $route );
		foreach ( $body as $k => $v ) {
			$request->set_param( $k, $v );
		}
		$response = rest_do_request( $request );
		wp_set_current_user( 0 );
		return $response;
	}

	/** Run the member's delete job until nothing is queued. */
	private function drain( int $uid ): void {
		$args = array( $uid, get_current_blog_id() );
		for ( $i = 0; $i < 50 && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			do_action( Privacy::ERASE_HOOK, $uid, get_current_blog_id() );
		}
	}

	// 1. A paused author's public reply is withheld on every reply read, and GET /replies/{id} answers 404.
	public function test_paused_authors_public_reply_is_hidden_on_every_reply_read(): void {
		$reply = (int) Reply::create(
			array(
				'post_id'   => $this->topic,
				'author_id' => $this->member,
				'content'   => 'secret answer',
			)
		);
		$this->pause();

		$this->assertSame( 404, $this->rest( 'GET', "/jetonomy/v1/replies/{$reply}", 0 )->get_status() );
		$this->assertFalse( Permission_Engine::can_read_reply( $this->viewer, Reply::find( $reply ), Post::find( $this->topic ) ) );

		wp_set_current_user( $this->viewer );
		$row = array_values( array_filter( Reply::list_by_post( $this->topic ), static fn( $r ) => (int) $r->id === $reply ) )[0];
		$this->assertSame( '', $row->content, 'flat list' );

		// The accepted-answer callout fetches the reply on its own and runs the same helper.
		$callout = Reply::find( $reply );
		Reply::apply_private_tombstone( $callout, Post::find( $this->topic ), $this->viewer );
		$this->assertSame( '', $callout->content, 'accepted-answer callout' );

		// The member themself still reads it.
		$this->assertTrue( Permission_Engine::can_read_reply( $this->member, Reply::find( $reply ), Post::find( $this->topic ) ) );
	}

	// 2. The pause is enforced in the auth layer: a different spelling of a route cannot skip it, and profile edits
	// are refused too; the delete routes declare allow_paused.
	public function test_route_spelling_does_not_skip_the_pause(): void {
		$this->pause();
		$vote = $this->rest( 'POST', "/JETONOMY/v1/posts/{$this->topic}/vote", $this->member, array( 'value' => 1 ) );
		$this->assertSame( 'jetonomy_account_paused', $vote->get_data()['code'] ?? '', 'upper-case namespace' );
		$edit = $this->rest( 'PATCH', '/jetonomy/v1/users/me', $this->member, array( 'bio' => 'x' ) );
		$this->assertSame( 'jetonomy_account_paused', $edit->get_data()['code'] ?? '', 'profile edit' );
		$this->assertSame( 200, $this->rest( 'POST', '/jetonomy/v1/account/delete/cancel', $this->member )->get_status(), 'Cancel stays open' );
	}

	// 3. Every write path outside REST refuses a paused member: topics, replies, votes, joins, and the permission layer.
	public function test_non_rest_write_paths_refuse_a_paused_member(): void {
		$other = (int) Space::create(
			array(
				'title'      => 'Open ' . wp_rand( 1000, 9999 ),
				'visibility' => 'public',
				'type'       => 'forum',
			)
		);
		$this->pause();
		$this->assertFalse( Permission_Engine::can( $this->member, 'create_posts', $this->space ) );
		$this->assertTrue( Permission_Engine::can( $this->member, 'read', $this->space ), 'reading continues' );
		$this->assertSame( 'jetonomy_account_paused', $this->code( Content_Gate::check_post( $this->member, $this->space ) ) );
		$this->assertSame( 'jetonomy_account_paused', $this->code( Content_Gate::check( $this->member, Post::find( $this->topic ) ) ) );
		$this->assertSame( 'jetonomy_account_paused', $this->code( Content_Gate::check_vote( $this->member, 'post', $this->topic, 1 ) ) );
		$this->assertSame( 'jetonomy_account_paused', $this->code( SpaceMember::join( $other, $this->member ) ) );
	}

	private function code( $result ): string {
		return is_wp_error( $result ) ? $result->get_error_code() : 'allowed';
	}

	// 4a. The job matches the request by user id: a member who changes their email during the wait is still deleted.
	public function test_job_matches_the_request_by_user_id_not_email(): void {
		$rid = $this->pause();
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'changed-' . wp_rand( 1000, 9999 ) . '@example.test',
			)
		);
		update_user_option( $this->member, Privacy::PAUSE_OPTION, time() - 1 );
		$this->drain( $this->member );
		clean_user_cache( $this->member );
		$this->assertFalse( get_userdata( $this->member ), 'deleted after the wait' );
		$this->assertSame( 'request-completed', get_post_status( $rid ) );
	}

	// 4b. A request that no longer qualifies unpauses the member instead of leaving them paused for ever.
	public function test_a_dropped_request_unpauses_the_member(): void {
		$rid = $this->pause();
		wp_delete_post( $rid, true );
		update_user_option( $this->member, Privacy::PAUSE_OPTION, time() - 1 );
		$this->drain( $this->member );
		$this->assertNotFalse( get_userdata( $this->member ), 'nothing deleted' );
		$this->assertFalse( Privacy::is_paused( $this->member ), 'no longer paused' );
		$this->assertSame( 'none', Privacy::deletion_status( $this->member )['status'] );
	}

	// 4c. Tools > Erase Personal Data finishing during the wait keeps the delete job's state.
	public function test_the_core_eraser_keeps_the_delete_jobs_state(): void {
		$this->pause();
		$eraser = new Privacy();
		for ( $page = 1; $page < 20; $page++ ) {
			if ( $eraser->erase_data( get_userdata( $this->member )->user_email, $page )['done'] ) {
				break;
			}
		}
		$this->assertIsArray( get_option( 'jetonomy_erase_' . $this->member ), 'self-delete state survives' );
		$this->assertSame( 'scheduled', Privacy::deletion_status( $this->member )['status'] );
	}

	// 5. A new deletion starts counting failures afresh: an exhausted job does not stop the next one at once.
	public function test_a_new_deletion_resets_tries_and_page(): void {
		$uid = self::factory()->user->create();
		Reply::create(
			array(
				'post_id'   => $this->topic,
				'author_id' => $uid,
				'content'   => 'r',
			)
		);
		update_option(
			'jetonomy_erase_' . $uid,
			array(
				'request' => 0,
				'delete'  => false,
				'page'    => 9,
				'tries'   => 3,
			),
			false
		);
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
		$state = get_option( 'jetonomy_erase_' . $uid );
		$this->assertSame( 0, $state['tries'] );
		$this->assertSame( 1, $state['page'] );
		$this->drain( $uid );
		$this->assertFalse( get_option( 'jetonomy_erase_' . $uid ), 'the job ran to the end' );
	}

	// 6. Profile reads: mention typeahead, the profile ability, the space roster and the leaderboard leave them out.
	public function test_profile_reads_leave_a_paused_member_out(): void {
		global $wpdb;
		$wpdb->replace( \Jetonomy\table( 'user_profiles' ), array( 'user_id' => $this->member, 'reputation' => 50 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->pause();

		foreach ( array( array(), array( 'space_id' => $this->space ) ) as $scope ) {
			$found = $this->rest( 'GET', '/jetonomy/v1/users/suggest', $this->viewer, array( 'q' => 'Pausedperson' ) + $scope )->get_data();
			$this->assertNotContains( $this->member, array_map( static fn( $u ) => (int) $u['id'], (array) $found ), 'suggest ' . wp_json_encode( $scope ) );
		}

		wp_set_current_user( $this->viewer );
		$profile = ( new \Jetonomy\Abilities() )->execute_get_user_profile( array( 'user_id' => $this->member ) );
		$this->assertWPError( $profile );
		$this->assertNotContains( $this->member, array_map( static fn( $m ) => (int) $m->user_id, SpaceMember::list_by_space( $this->space ) ) );
		$this->assertSame( 1, SpaceMember::count_by_space( $this->space ), 'roster count agrees' );
		$this->assertNotContains( $this->member, array_map( static fn( $r ) => (int) $r->user_id, \Jetonomy\Models\UserProfile::list_for_leaderboard( 'all', 50 ) ) );
	}

	// 7. The space's managers card (shared cache) and the top-members list leave a paused member out, cached or not.
	public function test_privileged_and_top_lists_leave_a_paused_member_out(): void {
		global $wpdb;
		SpaceMember::set_role( $this->space, $this->member, 'moderator' );
		$wpdb->replace( \Jetonomy\table( 'user_profiles' ), array( 'user_id' => $this->member, 'reputation' => 99 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		SpaceMember::bust_privileged_cache( $this->space );
		$ids = static fn( array $rows ): array => array_map( static fn( $r ) => (int) $r->user_id, $rows );
		$this->assertContains( $this->member, $ids( SpaceMember::list_privileged( $this->space ) ), 'cached before the pause' );
		$this->pause();
		wp_set_current_user( $this->viewer );
		$this->assertNotContains( $this->member, $ids( SpaceMember::list_privileged( $this->space ) ), 'cache hit' );
		SpaceMember::bust_privileged_cache( $this->space );
		$this->assertNotContains( $this->member, $ids( SpaceMember::list_privileged( $this->space ) ), 'cache miss' );
		$top = SpaceMember::list_top_by_reputation( $this->space, 1 );
		$this->assertCount( 1, $top, 'the list stays full' );
		$this->assertNotContains( $this->member, $ids( $top ) );
	}

	// 8. Confirming needs the request's email to still be the member's; an email change drops the unconfirmed
	// request, and a new request after it goes to the new address.
	public function test_confirmation_needs_the_members_current_email(): void {
		$filed = Privacy::request_account_deletion( get_userdata( $this->member ) );
		$rid   = (int) $filed['request_id'];
		$new   = 'moved-' . wp_rand( 1000, 9999 ) . '@example.test';
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => $new,
			)
		);
		$this->assertNull( get_post( $rid ), 'the unconfirmed request for the old address is dropped' );

		$again = Privacy::request_account_deletion( get_userdata( $this->member ) );
		$this->assertSame( 'pending', $again['status'] );
		$this->assertSame( $new, wp_get_user_request( $again['request_id'] )->email );

		// A request still naming another address does not pause the member when its link is opened.
		wp_update_post(
			array(
				'ID'         => $again['request_id'],
				'post_title' => 'stale@example.test',
			)
		);
		update_post_meta( $again['request_id'], '_wp_user_request_confirmed_timestamp', time() );
		wp_update_post(
			array(
				'ID'          => $again['request_id'],
				'post_status' => 'request-confirmed',
			)
		);
		wp_set_current_user( $this->member ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $again['request_id'] );
		$this->assertFalse( Privacy::is_paused( $this->member ), 'the email is no longer the member\'s' );
	}

	// 8b. Cancel finds the member's pending request by user id, even when only the stored id still points to it.
	public function test_status_finds_the_pending_request_by_user_id(): void {
		$filed = Privacy::request_account_deletion( get_userdata( $this->member ) );
		wp_update_post(
			array(
				'ID'         => $filed['request_id'],
				'post_title' => 'elsewhere@example.test',
			)
		);
		$this->assertSame( $filed['request_id'], Privacy::deletion_status( $this->member )['request_id'] );
		$this->assertTrue( Privacy::cancel_account_deletion( $this->member ) );
		$this->assertNull( get_post( $filed['request_id'] ) );
	}

	// 9. A request that names another member is never adopted or rewritten.
	public function test_a_request_naming_another_member_is_not_taken_over(): void {
		$victim = (int) wp_create_user_request(
			get_userdata( $this->member )->user_email,
			'remove_personal_data',
			array(
				Privacy::APP_DELETE_FLAG  => true,
				Privacy::REQUEST_USER_KEY => $this->viewer,
			)
		);
		$this->assertGreaterThan( 0, $victim );
		$mine = Privacy::request_account_deletion( get_userdata( $this->member ) );
		$this->assertNotSame( $victim, is_array( $mine ) ? $mine['request_id'] : 0, 'not adopted' );
		$this->assertSame( $this->viewer, (int) wp_get_user_request( $victim )->request_data[ Privacy::REQUEST_USER_KEY ], 'not rewritten' );
	}
}
