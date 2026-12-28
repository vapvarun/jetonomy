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
}
