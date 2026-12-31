<?php
/**
 * The owner's opt-in: deleting an account also deletes the member's topics and replies.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Privacy;
use Jetonomy\Queue;

class DeleteContentOnAccountDeleteTest extends WP_UnitTestCase {

	private int $space;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->space = Space::create(
			array(
				'title'      => 'Erase ' . wp_rand( 1000, 9999 ),
				'visibility' => 'public',
				'type'       => 'forum',
			)
		);
	}

	/** Remove the account the way wp-admin does and run the delete job it queues, a page at a time. */
	private function drain( int $uid ): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
		$args = array( $uid, get_current_blog_id() );
		for ( $i = 0; $i < 50 && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			do_action( Privacy::ERASE_HOOK, $uid, get_current_blog_id() );
		}
	}

	/** @return array{0:int,1:int,2:int} leaver, their topic, their reply under another member's topic. */
	private function fixture(): array {
		$leaver = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$mine   = Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $leaver,
				'title'     => 'Mine',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$theirs = Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $other,
				'title'     => 'Theirs',
				'content'   => 'y',
				'status'    => 'publish',
			)
		);
		$under  = Reply::create(
			array(
				'post_id'   => $mine,
				'author_id' => $other,
				'content'   => 'under mine',
				'status'    => 'publish',
			)
		);
		$reply  = Reply::create(
			array(
				'post_id'   => $theirs,
				'author_id' => $leaver,
				'content'   => 'mine too',
				'status'    => 'publish',
			)
		);
		$this->assertNotEmpty( $under );
		return array( $leaver, (int) $mine, (int) $reply, (int) $theirs );
	}

	public function test_off_keeps_content_anonymised(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine, $reply ] = $this->fixture();

		$this->drain( $leaver );

		Post::bust_cache( $mine );
		$this->assertSame( 0, (int) Post::find( $mine )->author_id );
		$this->assertSame( 0, (int) Reply::find( $reply )->author_id );
	}

	public function test_on_deletes_topics_replies_and_fixes_counts(): void {
		update_option( 'jetonomy_settings', array( 'erase_content_on_delete' => 1 ) );
		[ $leaver, $mine, $reply, $theirs ] = $this->fixture();
		$before                             = (int) Post::find( $theirs )->reply_count;

		$this->drain( $leaver );

		$this->assertNull( Post::find( $mine ), 'their topic is gone' );
		$this->assertNull( Reply::find( $reply ), 'their reply is gone' );
		$this->assertSame( $before - 1, (int) Post::find( $theirs )->reply_count, 'the topic they replied under is recounted' );
	}

	public function test_on_is_bounded_per_slice(): void {
		update_option( 'jetonomy_settings', array( 'erase_content_on_delete' => 1 ) );

		$leaver = self::factory()->user->create();
		foreach ( range( 1, 5 ) as $i ) {
			Post::create(
				array(
					'space_id'  => $this->space,
					'author_id' => $leaver,
					'title'     => "T$i",
					'content'   => 'x',
					'status'    => 'publish',
				)
			);
		}

		$privacy = new Privacy();
		$run     = new \ReflectionMethod( $privacy, 'erase_pass' );
		$run->invoke( $privacy, $leaver, 1, true, true, 2 );

		$this->assertCount( 3, Post::ids_by_author( $leaver, 0, true ), 'one slice removes at most the batch size' );
	}

	public function test_a_trashed_topic_is_erased_too(): void {
		update_option( 'jetonomy_settings', array( 'erase_content_on_delete' => 1 ) );
		$leaver = self::factory()->user->create();
		$id     = Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $leaver,
				'title'     => 'Trashed',
				'content'   => 'x',
				'status'    => 'trash',
			)
		);

		$this->drain( $leaver );

		$this->assertNull( Post::find( (int) $id ) );
	}

	public function test_a_member_deleting_their_own_account_loses_their_content_with_the_setting_off(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine, $reply ] = $this->fixture();
		$request = wp_create_user_request( get_userdata( $leaver )->user_email, 'remove_personal_data', array( Privacy::APP_DELETE_FLAG => true ) );
		wp_update_post( array( 'ID' => $request, 'post_status' => 'request-confirmed' ) ); // The member opened the email link.

		$this->drain( $leaver );

		$this->assertNull( Post::find( $mine ), 'their topic is gone' );
		$this->assertNull( Reply::find( $reply ), 'their reply is gone' );
	}

	public function test_an_erasure_request_the_owner_filed_still_anonymises(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine, $reply ] = $this->fixture();
		wp_create_user_request( get_userdata( $leaver )->user_email, 'remove_personal_data' );

		$this->drain( $leaver );

		Post::bust_cache( $mine );
		$this->assertSame( 0, (int) Post::find( $mine )->author_id, 'kept, anonymised' );
		$this->assertSame( 0, (int) Reply::find( $reply )->author_id );
	}

	public function test_a_request_the_member_has_not_confirmed_yet_still_anonymises(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine, $reply ] = $this->fixture();
		wp_create_user_request( get_userdata( $leaver )->user_email, 'remove_personal_data', array( Privacy::APP_DELETE_FLAG => true ) );

		$this->drain( $leaver );

		Post::bust_cache( $mine );
		$this->assertSame( 0, (int) Post::find( $mine )->author_id, 'kept until the email link is opened' );
		$this->assertSame( 0, (int) Reply::find( $reply )->author_id );
	}
	public function test_a_member_deleting_their_own_account_through_another_plugin_loses_their_content(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine, $reply ] = $this->fixture();
		// Another plugin's own "Delete my account" (BuddyNext, say): a confirmed core request with its own flag, then a
		// plain wp_delete_user() with a reassign, the request still confirmed while the user is deleted.
		$request = wp_create_user_request( get_userdata( $leaver )->user_email, 'remove_personal_data', array( 'other_plugin_self_delete' => true ) );
		wp_update_post( array( 'ID' => $request, 'post_status' => 'request-confirmed' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $leaver, $admin );
		$args = array( $leaver, get_current_blog_id() );
		for ( $i = 0; $i < 50 && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			do_action( Privacy::ERASE_HOOK, $leaver, get_current_blog_id() );
		}

		$this->assertNull( Post::find( $mine ), 'their topic is gone' );
		$this->assertNull( Reply::find( $reply ), 'their reply is gone' );
	}

	/** @covers-existing */
	public function test_a_confirmed_request_of_another_plugin_does_not_change_an_erase_personal_data_run(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine ] = $this->fixture();
		$request = wp_create_user_request( get_userdata( $leaver )->user_email, 'remove_personal_data' );
		wp_update_post( array( 'ID' => $request, 'post_status' => 'request-confirmed' ) );

		// Tools > Erase Personal Data on an owner-filed request: no account is being deleted, the owner's setting decides.
		( new Privacy() )->erase_data( get_userdata( $leaver )->user_email, 1 );

		Post::bust_cache( $mine );
		$this->assertSame( 0, (int) Post::find( $mine )->author_id, 'kept, anonymised' );
	}
	/** File another plugin's confirmed request for $email, naming $named when given. */
	private function confirmed_request( string $email, int $named = 0 ): void {
		$data    = array( 'other_plugin_self_delete' => true ) + ( $named ? array( Privacy::REQUEST_USER_KEY => $named ) : array() );
		$request = wp_create_user_request( $email, 'remove_personal_data', $data );
		wp_update_post( array( 'ID' => $request, 'post_status' => 'request-confirmed' ) );
	}

	public function test_a_confirmed_request_of_another_member_does_not_count(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine, $reply ] = $this->fixture();
		$other                     = self::factory()->user->create();
		// Filed for the leaver's address but naming someone else, and one filed for another member's address.
		$this->confirmed_request( get_userdata( $leaver )->user_email, $other );
		$this->confirmed_request( get_userdata( $other )->user_email );

		$this->drain( $leaver );

		Post::bust_cache( $mine );
		$this->assertSame( 0, (int) Post::find( $mine )->author_id, 'kept, anonymised' );
		$this->assertSame( 0, (int) Reply::find( $reply )->author_id );
	}

	/** @covers-existing */
	public function test_removing_from_the_site_alone_keeps_the_settings_behaviour(): void {
		delete_option( 'jetonomy_settings' );
		[ $leaver, $mine ] = $this->fixture();
		$this->confirmed_request( get_userdata( $leaver )->user_email );

		// What remove_user_from_blog() fires on multisite; the account itself stays.
		do_action( 'remove_user_from_blog', $leaver, get_current_blog_id(), 0 );
		$args = array( $leaver, get_current_blog_id() );
		for ( $i = 0; $i < 50 && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			do_action( Privacy::ERASE_HOOK, $leaver, get_current_blog_id() );
		}

		Post::bust_cache( $mine );
		$this->assertNotNull( Post::find( $mine ), 'not deleted' );
	}
}
