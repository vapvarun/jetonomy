<?php
/**
 * Second review of account deletion: uploads past the first set-aside page, a step killed inside wp_delete_user(),
 * the upload step's own cap, kept content keeping its inline uploads, and the Cancel notice arg. Each test fails on
 * the code before.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Media_Library;
use Jetonomy\Models\Attachment;
use Jetonomy\Privacy;
use Jetonomy\Queue;

class AccountDeletionUploadsReviewTest extends WP_UnitTestCase {

	private int $member;
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		delete_option( 'jetonomy_settings' );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'jetonomy_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->member = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
	}

	/** Jetonomy uploads by $author, rows only (no files), $n of them. */
	private function uploads( int $author, int $n ): array {
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$id = self::factory()->attachment->create(
				array(
					'post_author'    => $author,
					'post_mime_type' => 'image/jpeg',
					'file'           => "2026/12/u{$author}-{$i}.jpg",
				)
			);
			update_post_meta( $id, Media_Library::META_ORIGIN, 'upload' );
			update_post_meta( $id, '_wp_attached_file', "2026/12/u{$author}-{$i}.jpg" );
			$ids[] = $id;
		}
		return $ids;
	}

	private function owned_by( array $ids, int $author ): int {
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND ID IN ({$in})", $author ) );
	}

	// wp-admin / WP-CLI delete with content deletion on: every own upload is set aside, not just the first 500, so
	// core hands none of them to the reassign user.
	public function test_more_than_one_page_of_uploads_is_set_aside(): void {
		update_option( 'jetonomy_settings', array( 'erase_content_on_delete' => 1 ) );
		$ids = $this->uploads( $this->member, 520 );
		wp_delete_user( $this->member, $this->admin );
		$this->assertSame( 0, $this->owned_by( $ids, $this->admin ), 'no own upload is handed to the reassign user' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$aside = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Attachment::ERASE_OF, (string) $this->member ) );
		$this->assertSame( 520, $aside );
	}

	// Kept (anonymised) content keeps the member's own uploads, which are inline in it with no link row: they lose
	// their uploader before core deletes or reassigns the account's media.
	public function test_keep_mode_keeps_own_uploads_with_no_uploader(): void {
		$ids = $this->uploads( $this->member, 3 );
		wp_delete_user( $this->member ); // No reassign: core deletes whatever the account still owns.
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
			$this->assertNotNull( get_post( $id ), 'the file inline in kept content stays' );
			$this->assertSame( 0, (int) get_post( $id )->post_author );
		}
	}

	// Tools > Erase Personal Data pages 1000 rows per table, but uploads at most 10 a page (each costs LIKE scans).
	public function test_tools_erase_caps_the_upload_step(): void {
		update_option( 'jetonomy_settings', array( 'erase_content_on_delete' => 1 ) );
		$ids    = $this->uploads( $this->member, 15 );
		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['jetonomy']['callback'];
		$eraser( get_userdata( $this->member )->user_email, 1 );
		$left = 0;
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
			$left += get_post( $id ) ? 1 : 0;
		}
		$this->assertSame( 5, $left );
	}

	// A step killed inside wp_delete_user() leaves the member paused, the job state kept and a retry queued; the retry
	// then deletes the account.
	public function test_step_killed_in_wp_delete_user_stays_paused_and_retries(): void {
		$filed = Privacy::request_account_deletion( get_userdata( $this->member ) );
		wp_set_current_user( $this->member ); // The emailed link counts only when opened signed in as the member.
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		update_user_option( $this->member, Privacy::PAUSE_OPTION, time() - 1 );
		$args = array( $this->member, get_current_blog_id() );

		$kill = static function () {
			throw new \RuntimeException( 'killed' );
		};
		add_action( 'delete_user', $kill, 1 );
		$killed = false;
		for ( $i = 0; $i < 20 && ! $killed && Queue::is_pending( Privacy::ERASE_HOOK, $args ); $i++ ) {
			Queue::cancel( Privacy::ERASE_HOOK, $args );
			try {
				do_action( Privacy::ERASE_HOOK, $this->member, get_current_blog_id() );
			} catch ( \RuntimeException $e ) {
				$killed = true;
			}
		}
		remove_action( 'delete_user', $kill, 1 );
		$this->assertTrue( $killed );
		$this->assertTrue( Privacy::is_paused( $this->member ), 'still paused, still under Deletion pending' );
		$this->assertIsArray( get_option( 'jetonomy_erase_' . $this->member ), 'job state kept' );
		$this->assertTrue( Queue::is_pending( Privacy::ERASE_HOOK, $args ), 'a retry is queued' );

		Queue::cancel( Privacy::ERASE_HOOK, $args );
		do_action( Privacy::ERASE_HOOK, $this->member, get_current_blog_id() );
		clean_user_cache( $this->member );
		$this->assertFalse( get_userdata( $this->member ) );
		$this->assertFalse( get_option( 'jetonomy_erase_' . $this->member ) );
		$this->assertFalse( Queue::is_pending( Privacy::ERASE_HOOK, $args ), 'no second job after the account went' );
		$this->assertSame( 'request-completed', get_post_status( $filed['request_id'] ) );
	}

	// Core strips the Cancel notice's arg from the address bar.
	public function test_cancel_notice_arg_is_removable(): void {
		new \Jetonomy\Admin\Account_Deletions();
		$this->assertContains( 'jetonomy_cancelled', apply_filters( 'removable_query_args', array() ) );
	}
}
