<?php
/**
 * QA findings on "Delete my account" (2.2.3): no notices to a paused member, their topic titles stay out of reply
 * lists, the emailed Cancel page, the site name in the app, and what the Users screen says. Each test fails on the code before.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\Cache;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Notifications\Notifier;
use Jetonomy\Privacy;

class AccountPauseQaTest extends WP_UnitTestCase {

	private int $space;
	private int $cleo;
	private int $anna;
	private int $topic;
	private int $reply;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		delete_option( 'jetonomy_settings' );
		$this->space = (int) Space::create(
			array(
				'title'      => 'Pause ' . wp_rand( 1000, 9999 ),
				'visibility' => 'public',
			)
		);
		$this->cleo  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->anna  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		SpaceMember::add( $this->space, $this->cleo );
		SpaceMember::add( $this->space, $this->anna );
		$this->topic = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $this->cleo,
				'title'     => 'Cleo topic',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$this->reply = (int) Reply::create(
			array(
				'post_id'   => $this->topic,
				'author_id' => $this->anna,
				'content'   => 'quokka answer',
				'status'    => 'publish',
			)
		);
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function pause( int $uid, int $after ): void {
		update_user_option( $uid, Privacy::PAUSE_OPTION, $after );
		Cache::reset_memos();
	}

	private function unpause( int $uid ): void {
		delete_user_option( $uid, Privacy::PAUSE_OPTION );
		Cache::reset_memos();
	}

	/** Notices of the given type sent to Cleo now: [ bell rows, emails ]. */
	private function notify_cleo( string $type, string $object_type, int $object_id ): array {
		$mails = 0;
		$count = static function () use ( &$mails ) {
			++$mails;
			return true;
		};
		add_filter( 'pre_wp_mail', $count );
		$before = count( Notification::list_for_user( $this->cleo, 100 ) );
		Notifier::create_and_maybe_email( $this->cleo, $this->anna, $type, $object_type, $object_id, 'hello' );
		remove_filter( 'pre_wp_mail', $count );
		return array( count( Notification::list_for_user( $this->cleo, 100 ) ) - $before, $mails );
	}

	public function test_a_paused_member_gets_no_bell_and_no_email(): void {
		$both = array(
			'web'   => 1,
			'email' => 1,
		);
		update_option( 'jetonomy_settings', array( 'notification_defaults' => array( 'mention' => $both, 'badge_earned' => $both ) ) );
		$this->pause( $this->cleo, time() + DAY_IN_SECONDS );
		$this->assertSame( array( 0, 0 ), $this->notify_cleo( 'mention', 'reply', $this->reply ) );
		$this->assertSame( array( 0, 0 ), $this->notify_cleo( 'badge_earned', 'badge', 1 ), 'a notice about no topic too' );
		$this->assertFalse( Notifier::should_email( $this->cleo ), 'the digest asks this gate' );

		$this->unpause( $this->cleo );
		$this->assertSame( array( 1, 1 ), $this->notify_cleo( 'mention', 'reply', $this->reply ), 'back after Cancel' );
	}

	public function test_a_reply_under_a_hidden_topic_is_not_listed_for_others(): void {
		$listed = fn(): array => array( count( Reply::list_by_user( $this->anna ) ), Reply::count_by_users( array( $this->anna ) )[ $this->anna ] ?? 0 );
		$this->assertSame( array( 1, 1 ), $listed() );

		$this->pause( $this->cleo, time() + DAY_IN_SECONDS );
		$this->assertSame( array( 0, 0 ), $listed(), 'a guest' );

		SpaceMember::set_role( $this->space, $this->anna, 'moderator' );
		wp_set_current_user( $this->anna );
		foreach ( array( null, $this->space ) as $space ) {
			$this->assertStringContainsString( 'p.author_id NOT IN (' . $this->cleo . ')', \Jetonomy\Permissions\Read_Visibility::post_clause( $space, 'p' )[0], 'search; space staff too' );
		}

		wp_set_current_user( $this->cleo );
		$this->assertSame( array( 1, 1 ), $listed(), 'the member still sees their own topic' );
		wp_set_current_user( 0 );
		$this->unpause( $this->cleo );
		$this->assertSame( array( 1, 1 ), $listed(), 'back after Cancel' );
	}

	/** What the emailed Cancel page answers: [ text, HTTP status ]. */
	private function cancel_page(): array {
		$out   = array();
		$catch = static function () use ( &$out ) {
			return static function ( $message, $title, $args ) use ( &$out ) {
				$out = array( (string) $message, (int) $args['response'] );
				throw new \RuntimeException( 'page' );
			};
		};
		add_filter( 'wp_die_handler', $catch );
		$_GET['jetonomy_cancel_deletion'] = '1';
		try {
			Privacy::cancel_page();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		unset( $_GET['jetonomy_cancel_deletion'] );
		remove_filter( 'wp_die_handler', $catch );
		return $out;
	}

	public function test_the_emailed_cancel_link_cancels_on_the_button_only(): void {
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->pause( $this->cleo, time() + DAY_IN_SECONDS );
		wp_set_current_user( $this->cleo );
		$this->assertStringContainsString( '<button type="submit"', $this->cancel_page()[0] );
		$this->assertTrue( Privacy::is_paused( $this->cleo ), 'opening the link changes nothing' );

		$nonce                = wp_create_nonce( 'jetonomy_cancel_deletion' );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		$this->assertSame( 200, $this->cancel_page()[1] );
		unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		$this->assertFalse( Privacy::is_paused( $this->cleo ) );
		$this->assertStringContainsString( 'no account deletion to cancel', $this->cancel_page()[0], 'opened again later' );
	}

	public function test_the_app_gets_the_site_title_as_typed(): void {
		update_option( 'blogname', "Tom & Jerry's Harbour" );
		$data = rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1/app/config' ) )->get_data();
		$this->assertSame( "Tom & Jerry's Harbour", $data['branding']['site_name'] );
	}

	public function test_the_delete_screen_says_what_happens_to_a_member_who_asked(): void {
		$note = static function ( array $ids ): string {
			ob_start();
			( new Privacy() )->render_delete_screen_note( wp_get_current_user(), $ids );
			return (string) ob_get_clean();
		};
		$filed = Privacy::request_account_deletion( get_userdata( $this->cleo ) );
		wp_update_post(
			array(
				'ID'          => $filed['request_id'],
				'post_status' => 'request-confirmed',
			)
		);
		$name = get_userdata( $this->cleo )->display_name;

		$this->assertStringContainsString( 'stay and show as', $note( array( $this->anna ) ) );
		$this->assertStringNotContainsString( 'stay and show as', $note( array( $this->cleo ) ) );
		$both = $note( array( $this->cleo, $this->anna ) );
		$this->assertStringContainsString( 'stay and show as', $both );
		$this->assertStringContainsString( $name, $both );
	}

	public function test_deletion_pending_narrows_only_the_users_table(): void {
		$this->pause( $this->cleo, time() + DAY_IN_SECONDS );
		$_GET['jetonomy_deleting'] = '1';
		set_current_screen( 'users' );
		new \Jetonomy\Admin\Account_Deletions();
		$table = apply_filters( 'users_list_table_query_args', array( 'fields' => 'ID' ) );
		$other = get_users( array( 'fields' => 'ID' ) );
		unset( $_GET['jetonomy_deleting'] );
		set_current_screen( 'front' );

		$this->assertSame( array( $this->cleo ), array_map( 'intval', get_users( $table ) ) );
		$this->assertGreaterThan( 1, count( $other ), "another plugin's own user query is left alone" );
	}
}
