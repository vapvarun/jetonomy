<?php
/**
 * A space's topic count matches what the visitor can see, the saved list carries author and Resolved, and the
 * site overview answers the dashboard's numbers.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Bookmark;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;
use WP_UnitTestCase;

class VisibleTopicCountTest extends WP_UnitTestCase {

	private int $space;
	private int $asker;
	private int $member;
	private int $moderator;

	public function set_up(): void {
		parent::set_up();
		$this->asker     = self::factory()->user->create( array( 'display_name' => 'Ada Asker' ) );
		$this->member    = self::factory()->user->create();
		$this->moderator = self::factory()->user->create();
		$this->space     = (int) Space::create(
			array(
				'title'     => 'Help desk',
				'slug'      => 'help-desk-' . wp_generate_password( 6, false, false ),
				'type'      => 'qa',
				'author_id' => $this->moderator,
			)
		);
		SpaceMember::add( $this->space, $this->asker, 'member' );
		SpaceMember::add( $this->space, $this->member, 'member' );
		SpaceMember::add( $this->space, $this->moderator, 'moderator' );
		$this->topic( 'Public one' );
		$this->topic( 'Private one', array( 'is_private' => 1 ) );
		$this->topic( 'Private two', array( 'is_private' => 1 ) );
	}

	private function topic( string $title, array $extra = array() ): int {
		return (int) Post::create(
			$extra + array(
				'space_id'      => $this->space,
				'author_id'     => $this->asker,
				'title'         => $title,
				'slug'          => sanitize_title( $title ) . '-' . wp_generate_password( 6, false, false ),
				'content'       => '<p>Body</p>',
				'content_plain' => 'Body',
				'type'          => 'question',
				'status'        => 'publish',
			)
		);
	}

	private function rest( string $route ): array {
		return rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1' . $route ) )->get_data();
	}

	public function test_the_count_is_what_this_visitor_can_read(): void {
		$this->assertSame( 3, (int) Space::find( $this->space )->post_count, 'the stored counter keeps every topic' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		foreach ( array( array( 0, 1 ), array( $this->member, 1 ), array( $this->asker, 3 ), array( $this->moderator, 3 ), array( $admin, 3 ) ) as [ $viewer, $want ] ) {
			wp_set_current_user( $viewer );
			$this->assertSame( $want, Space::visible_post_count( Space::find( $this->space ) ), "viewer {$viewer}" );
			$this->assertSame( $want, $this->rest( '/spaces/' . $this->space )['post_count'], "REST, viewer {$viewer}" );
		}
	}

	public function test_the_count_leaves_out_a_member_waiting_for_deletion(): void {
		$this->topic( 'By someone else', array( 'author_id' => $this->member ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_option( $this->asker, \Jetonomy\Privacy::PAUSE_OPTION, time() + DAY_IN_SECONDS );
		\Jetonomy\Cache::reset_memos();
		foreach ( array( array( 0, 1 ), array( $this->member, 1 ), array( $this->moderator, 1 ), array( $this->asker, 4 ), array( $admin, 4 ) ) as [ $viewer, $want ] ) {
			wp_set_current_user( $viewer );
			$this->assertSame( $want, Space::visible_post_count( Space::find( $this->space ) ), "viewer {$viewer}" );
			$this->assertSame( $want, $this->rest( '/spaces/' . $this->space )['post_count'], "REST, viewer {$viewer}" );
		}
		delete_user_option( $this->asker, \Jetonomy\Privacy::PAUSE_OPTION );
		\Jetonomy\Cache::reset_memos();
		wp_set_current_user( 0 );
		$this->assertSame( 2, Space::visible_post_count( Space::find( $this->space ) ), 'back after Cancel' );
	}

	public function test_a_members_numbers_match_the_list_on_their_profile(): void {
		$public = $this->topic( 'Public two' );
		$this->topic( 'Nobody knows', array( 'is_anonymous' => 1 ) );
		$private = $this->topic( 'Private three', array( 'is_private' => 1 ) );
		$secret  = (int) Space::create( array( 'title' => 'Staff', 'slug' => 'staff-' . wp_generate_password( 6, false, false ), 'visibility' => 'hidden', 'author_id' => $this->moderator ) );
		$this->topic( 'In a hidden space', array( 'space_id' => $secret ) );
		foreach ( array( $public, $private ) as $post_id ) {
			Reply::create( array( 'post_id' => $post_id, 'author_id' => $this->asker, 'content' => 'Mine' ) );
		}
		UserProfile::find_or_create( $this->asker );
		UserProfile::_apply_reputation_delta( $this->asker, 50 );

		// Guest, another member, the author (posting made them a member of the hidden space), then the guest again: the board is cached for all of them.
		foreach ( array( array( 0, 2, 1 ), array( $this->member, 2, 1 ), array( $this->asker, 6, 2 ), array( 0, 2, 1 ) ) as [ $viewer, $topics, $replies ] ) {
			wp_set_current_user( $viewer );
			$board = array_column( $this->rest( '/leaderboards' )['data'], null, 'user_id' )[ $this->asker ];
			foreach ( array( (array) UserProfile::find_public( $this->asker ), $this->rest( '/users/' . $this->asker ), $board ) as $where => $row ) {
				$this->assertSame( array( $topics, $replies ), array( (int) $row['post_count'], (int) $row['reply_count'] ), "viewer {$viewer}, place {$where}" );
			}
			$this->assertCount( $topics, Post::list_by_author( $this->asker, 50 ) );
			$this->assertCount( $replies, Reply::list_by_user( $this->asker, 50 ) );
		}
	}

	public function test_guest_totals_leave_private_topics_out(): void {
		$all = Space::sum_post_counts();
		$this->assertSame( $all - 2, Space::sum_post_counts( 0 ) );
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$this->assertSame( Post::count_published_since( $since ) - 2, Post::count_published_since( $since, 0 ) );
	}

	public function test_a_list_of_spaces_asks_once(): void {
		global $wpdb;
		wp_set_current_user( $this->member );
		$ids = array( $this->space );
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = (int) Space::create( array( 'title' => "S{$i}", 'slug' => 'vc-' . $i . wp_generate_password( 6, false, false ), 'author_id' => $this->moderator ) );
		}
		\Jetonomy\Privacy::hidden_author_ids( $this->member ); // Read once per request, shared by every list.
		$before = $wpdb->num_queries;
		Post::warm_hidden_counts( $ids );
		array_map( array( Post::class, 'hidden_count' ), $ids );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_saved_topics_carry_author_and_resolved_without_leaking_an_anonymous_name(): void {
		global $wpdb;
		$named = $this->topic( 'Saved one', array( 'is_resolved' => 1 ) );
		$anon  = $this->topic( 'Saved two' );
		$gone  = $this->topic( 'Saved three' );
		$posts = \Jetonomy\table( 'posts' );
		$wpdb->update( $posts, array( 'is_anonymous' => 1 ), array( 'id' => $anon ) );
		$wpdb->update( $posts, array( 'author_id' => 0 ), array( 'id' => $gone ) );
		wp_cache_flush();
		foreach ( array( $named, $anon, $gone ) as $id ) {
			Bookmark::toggle( $this->member, $id );
		}
		wp_set_current_user( $this->member );

		$answer = $this->rest( '/bookmarks' );
		$rows   = array_column( $answer['data'] ?? $answer['items'] ?? $answer, null, 'id' );

		$this->assertSame( 'Ada Asker', $rows[ $named ]['author_name'] );
		$this->assertTrue( $rows[ $named ]['is_resolved'] );
		$this->assertArrayHasKey( 'author_avatar', $rows[ $named ] );
		$this->assertNotEmpty( $rows[ $named ]['bookmarked_at'] );
		foreach ( array( $anon, $gone ) as $id ) {
			$this->assertSame( 0, $rows[ $id ]['author_id'] );
			$this->assertStringNotContainsString( 'Ada', wp_json_encode( $rows[ $id ] ) );
		}
	}

	/** @covers-existing */
	public function test_saved_list_queries_do_not_grow_with_rows(): void {
		global $wpdb;
		wp_set_current_user( $this->member );
		$cost = function () use ( $wpdb ): int {
			wp_cache_flush();
			\Jetonomy\Cache::reset_memos();
			$before = $wpdb->num_queries;
			$this->rest( '/bookmarks' );
			return $wpdb->num_queries - $before;
		};
		$save = function ( int $n ): void {
			for ( $i = 0; $i < $n; $i++ ) {
				Bookmark::toggle( $this->member, $this->topic( "saved {$i}" ) );
			}
		};
		$save( 1 );
		$cost(); // One-off lookups settle first.
		$save( 5 );
		$six = $cost();
		$save( 6 );
		$this->assertSame( $six, $cost() );
	}

	public function test_the_overview_answers_the_dashboard_totals_to_administrators_only(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not loaded.' );
		}
		$ability = wp_get_ability( 'jetonomy/get-site-overview' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $ability->execute();
		$this->assertSame( Post::count( array( 'status' => 'publish' ) ), $answer['discussions'] );
		$this->assertSame( 3, $answer['discussions_today'] );
		$this->assertSame( array( 'spaces', 'discussions', 'replies', 'discussions_today', 'open_flags', 'members' ), array_keys( $answer ) );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );

		wp_set_current_user( $this->member );
		$this->assertNotTrue( $ability->check_permissions() );
	}
}
