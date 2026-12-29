<?php
/**
 * Review fixes on the paused-for-deletion account: sitemap, shared list caches, request lookup by exact id, sign-in
 * while paused, and a staff member's site content surviving their own deletion. Each test fails on the code before.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Privacy;
use Jetonomy\Queue;

class AccountPauseReviewTest extends WP_UnitTestCase {

	private int $space;
	private int $member;
	private int $topic;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		delete_option( 'jetonomy_settings' );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'jetonomy_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->space  = (int) Space::create(
			array(
				'title'      => 'Review ' . wp_rand( 1000, 9999 ),
				'visibility' => 'public',
			)
		);
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		SpaceMember::add( $this->space, $this->member );
		$this->topic = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $this->member,
				'title'     => 'Paused topic',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function pause( int $uid ): int {
		$filed = Privacy::request_account_deletion( get_userdata( $uid ) );
		wp_set_current_user( $uid ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		$this->assertTrue( Privacy::is_paused( $uid ) );
		return (int) $filed['request_id'];
	}

	// A paused author's topics leave the sitemap at once (cached pages flushed) and come back on Cancel.
	public function test_sitemap_leaves_out_a_paused_author(): void {
		$this->assertContains( $this->topic, Post::sitemap_ids() );
		set_transient( 'jt_sitemap_cursors_posts', array( 'cursors' => array( 1 ) ) );
		$this->pause( $this->member );
		$this->assertNotContains( $this->topic, Post::sitemap_ids() );
		$this->assertFalse( get_transient( 'jt_sitemap_cursors_posts' ), 'pausing flushes the cached sitemap' );
		set_transient( 'jt_sitemap_cursors_posts', array( 'cursors' => array( 1 ) ) );
		Privacy::cancel_account_deletion( $this->member );
		$this->assertContains( $this->topic, Post::sitemap_ids() );
		$this->assertFalse( get_transient( 'jt_sitemap_cursors_posts' ), 'Cancel flushes it too' );
	}

	// A space moderator (who doesn't see paused authors) must not fill the cache a site admin (who does) then reads.
	public function test_moderator_and_admin_do_not_share_a_list_cache(): void {
		$this->pause( $this->member );
		$mod   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		SpaceMember::add( $this->space, $mod );
		SpaceMember::set_role( $this->space, $mod, 'moderator' );

		$this->assertSame( 0, Post::count_by_space_visible( $this->space, $mod, true ), 'the moderator does not count it' );
		$this->assertSame( 1, Post::count_by_space_visible( $this->space, $admin, true ), 'the admin does' );

		$ids = static fn( array $rows ): array => array_map( static fn( $r ) => (int) $r->id, $rows );
		wp_set_current_user( $mod );
		$this->assertNotContains( $this->topic, $ids( Post::list_top_voted( $this->space ) ) );
		wp_set_current_user( $admin );
		$this->assertContains( $this->topic, $ids( Post::list_top_voted( $this->space ) ) );
	}

	// The member's own request is found even when ten newer requests name members whose ids start with theirs.
	public function test_request_lookup_matches_the_whole_user_id(): void {
		Privacy::request_account_deletion( get_userdata( $this->member ) );
		for ( $i = 0; $i < 10; $i++ ) {
			wp_insert_post(
				array(
					'post_type'    => 'user_request',
					'post_name'    => 'remove_personal_data',
					'post_status'  => 'request-pending',
					'post_title'   => "other{$i}@example.test",
					'post_content' => wp_json_encode(
						array(
							Privacy::APP_DELETE_FLAG  => true,
							Privacy::REQUEST_USER_KEY => (int) ( $this->member . $i ),
						)
					),
				)
			);
		}
		// The email changed without profile_update (a direct import), so only the id finds the request.
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_email' => 'moved@example.test' ), array( 'ID' => $this->member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_user_cache( $this->member );
		$this->assertSame( 'pending', Privacy::deletion_status( $this->member )['status'] );
	}

	// Signing in is how a paused member reaches Cancel: the sign-in routes are not refused for the pause, while
	// writes still are, by the one REST gate (no permission-callback gate needed).
	public function test_paused_member_can_sign_in_but_not_write(): void {
		$this->pause( $this->member );
		wp_set_current_user( $this->member );
		foreach ( array( '/jetonomy/v1/auth/login', '/jetonomy/v1/auth/app-connect' ) as $route ) {
			if ( ! isset( rest_get_server()->get_routes()[ $route ] ) ) {
				continue;
			}
			$code = rest_do_request( new \WP_REST_Request( 'POST', $route ) )->get_data()['code'] ?? '';
			$this->assertNotSame( 'jetonomy_account_paused', $code, $route );
		}
		$request = new \WP_REST_Request( 'POST', "/jetonomy/v1/posts/{$this->topic}/vote" );
		$request->set_param( 'value', 1 );
		$this->assertSame( 'jetonomy_account_paused', rest_do_request( $request )->get_data()['code'] ?? '' );
		$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'POST', '/jetonomy/v1/account/delete/cancel' ) )->get_status() );
	}

	// An author who deletes their own account keeps their WordPress posts on the site, owned by the first admin;
	// their community content and forum uploads are gone.
	public function test_self_delete_hands_site_content_to_the_first_admin(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$page   = self::factory()->post->create( array( 'post_author' => $author ) );
		$topic  = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $author,
				'title'     => 'Author topic',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		// A forum upload (Jetonomy marks its origin) goes with the account, file and all; it is not handed over.
		$upload = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_update_post( array( 'ID' => $upload, 'post_author' => $author ) );
		update_post_meta( $upload, \Jetonomy\Media_Library::META_ORIGIN, 'upload' );
		$file = get_attached_file( $upload );
		$this->assertFileExists( $file );
		$heir   = Space::fallback_owner( $author );
		$this->assertGreaterThan( 0, $heir );

		$this->pause( $author );
		update_user_option( $author, Privacy::PAUSE_OPTION, time() - 1 );
		$args = array( $author, get_current_blog_id() );
		for ( $i = 0; $i < 50 && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			do_action( Privacy::ERASE_HOOK, $author, get_current_blog_id() );
		}

		clean_user_cache( $author );
		$this->assertFalse( get_userdata( $author ), 'the account is gone' );
		clean_post_cache( $page );
		$this->assertNotNull( get_post( $page ), 'their WordPress post survives' );
		$this->assertSame( $heir, (int) get_post( $page )->post_author );
		$this->assertNull( Post::find( $topic ), 'their community content is gone' );
		$this->assertNull( get_post( $upload ), 'their forum upload is deleted, not handed over' );
		$this->assertFileDoesNotExist( $file );
	}

	// Cancel is not app-only: the member's Edit Profile page shows the date and a Cancel button, and wp-admin's Users
	// screen has a Deletion pending view whose rows offer Cancel deletion.
	public function test_cancel_is_offered_on_the_website_and_in_wp_admin(): void {
		$this->pause( $this->member );
		wp_set_current_user( $this->member );
		ob_start();
		include JETONOMY_DIR . 'templates/views/edit-profile.php';
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'actions.cancelAccountDeletion', $html );
		$this->assertStringContainsString( esc_html( Privacy::wait_notice( Privacy::delete_after( $this->member ) ) ), $html );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$screen  = new \Jetonomy\Admin\Account_Deletions();
		$views   = $screen->add_view( array() );
		$actions = $screen->row_action( array(), get_userdata( $this->member ) );
		$this->assertStringContainsString( '(1)', $views['jetonomy_deleting'] ?? '' );
		$this->assertStringContainsString( 'jetonomy_cancel_deletion', $actions['jetonomy_cancel_deletion'] ?? '' );
		$this->assertSame( array(), $screen->row_action( array(), get_userdata( $admin ) ), 'no Cancel on an account that is not paused' );
	}

	/** An image file attachment by $author, with the given meta. */
	private function upload( int $author, array $meta ): int {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_update_post( array( 'ID' => $id, 'post_author' => $author ) );
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		return $id;
	}

	private function drain( int $uid ): void {
		$args = array( $uid, get_current_blog_id() );
		for ( $i = 0; $i < 50 && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			do_action( Privacy::ERASE_HOOK, $uid, get_current_blog_id() );
		}
	}

	// Only the member's own Jetonomy uploads are deleted: merely flagged media goes with the site content, and an
	// upload still used by surviving content is kept with no uploader.
	public function test_self_delete_deletes_only_own_unused_uploads(): void {
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$flagged = $this->upload( $author, array( \Jetonomy\Media_Library::META_FLAG => 1 ) );
		$shared  = $this->upload( $author, array( \Jetonomy\Media_Library::META_ORIGIN => 'upload' ) );
		$other   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $other,
				'title'     => 'Uses the image',
				'content'   => '<img src="' . esc_url( wp_get_attachment_url( $shared ) ) . '">',
				'status'    => 'publish',
			)
		);
		$heir = Space::fallback_owner( $author );

		$this->pause( $author );
		update_user_option( $author, Privacy::PAUSE_OPTION, time() - 1 );
		$this->drain( $author );

		clean_user_cache( $author );
		$this->assertFalse( get_userdata( $author ) );
		clean_post_cache( $flagged );
		clean_post_cache( $shared );
		$this->assertSame( $heir, (int) get_post( $flagged )->post_author, 'flagged media is site content, handed over' );
		$this->assertNotNull( get_post( $shared ), 'an upload another member still shows is kept' );
		$this->assertSame( 0, (int) get_post( $shared )->post_author );
	}

	// Deleted from wp-admin with content deletion on and a reassign user: core must not hand the member's own uploads
	// to the reassign user; their job deletes them.
	public function test_wp_admin_delete_with_reassign_still_deletes_own_uploads(): void {
		update_option( 'jetonomy_settings', array( 'erase_content_on_delete' => 1 ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$upload = $this->upload( $this->member, array( \Jetonomy\Media_Library::META_ORIGIN => 'upload' ) );
		$file   = get_attached_file( $upload );
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		wp_delete_user( $this->member, $admin );
		$this->drain( $this->member );
		clean_post_cache( $upload );
		$this->assertNull( get_post( $upload ), 'not handed to the reassign user' );
		$this->assertFileDoesNotExist( $file );
	}

	// A paused member's reply says nothing about a private reply, and names nobody (page, REST, search-engine data).
	public function test_a_paused_members_reply_is_unavailable_and_unnamed(): void {
		$ben   = self::factory()->user->create( array( 'role' => 'subscriber', 'user_login' => 'pausedben', 'display_name' => 'Ben Zebrafinch' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		SpaceMember::add( $this->space, $ben );
		$reply = (int) \Jetonomy\Models\Reply::create( array( 'post_id' => $this->topic, 'author_id' => $ben, 'content' => 'Ben text' ) );
		Post::update( $this->topic, array( 'type' => 'question', 'accepted_reply_id' => $reply ) );
		$this->pause( $ben );

		$read = function ( int $viewer ): array {
			wp_set_current_user( $viewer );
			$rows = rest_do_request( new \WP_REST_Request( 'GET', "/jetonomy/v1/posts/{$this->topic}/replies" ) )->get_data()['data'];
			ob_start();
			\Jetonomy\Template_Loader::partial(
				'reply-card',
				array(
					'reply' => \Jetonomy\Models\Reply::get_threaded( $this->topic )[0],
					'post'  => Post::find( $this->topic ),
					'space' => Space::find( $this->space ),
				)
			);
			$html = ob_get_clean();
			set_query_var( 'jetonomy_slug', Post::find( $this->topic )->slug );
			set_query_var( 'jetonomy_space_slug', Space::find( $this->space )->slug );
			$schema = new \ReflectionMethod( \Jetonomy\SEO\Schema_Markup::class, 'get_post_schema' );
			return array( $rows[0], $html, wp_json_encode( $schema->invoke( ( new \ReflectionClass( \Jetonomy\SEO\Schema_Markup::class ) )->newInstanceWithoutConstructor() ) ) );
		};
		foreach ( array( 0, $this->member ) as $viewer ) {
			[ $row, $html, $schema ] = $read( $viewer );
			$this->assertTrue( $row['is_unavailable'] ?? false );
			$this->assertSame( array( 0, '', '', 0, false ), array( $row['author_id'], $row['author_login'], $row['profile_url'], $row['reputation'], $row['can_block_author'] ) );
			$this->assertDoesNotMatchRegularExpression( '/zebrafinch|pausedben|Ben text/i', wp_json_encode( $row ) . $html . $schema );
			$this->assertStringContainsString( 'This content is not available.', $html );
			$this->assertStringNotContainsString( 'Private reply', $html );
		}
		[ $row, $html ] = $read( $admin );
		$this->assertFalse( $row['is_unavailable'] );
		$this->assertStringContainsString( 'Ben text', $html );
	}

	// A notice about a reply carries the name in its text; a moderator's notice names nobody and stays.
	public function test_deleting_a_member_deletes_the_notices_that_name_them(): void {
		$anna = self::factory()->user->create();
		foreach ( array( 'reply_to_post', 'moderation' ) as $type ) {
			\Jetonomy\Models\Notification::create( array( 'user_id' => $anna, 'actor_id' => $this->member, 'type' => $type, 'object_type' => 'space', 'object_id' => $this->space, 'message' => "Text of {$type}" ) );
		}
		wp_delete_user( $this->member );
		$this->drain( $this->member );
		global $wpdb;
		$left = $wpdb->get_results( $wpdb->prepare( 'SELECT type, actor_id FROM ' . \Jetonomy\table( 'notifications' ) . ' WHERE user_id = %d', $anna ), ARRAY_N );
		$this->assertEquals( array( array( 'moderation', 0 ) ), $left );
	}
}
