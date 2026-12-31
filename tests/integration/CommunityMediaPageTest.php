<?php
/**
 * A community upload has no public WordPress page of its own: a visitor gets "not found", with core's attachment pages
 * on or off, and core's oEmbed route agrees. The site owner's own media is left alone.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Media_Library;
use WP_UnitTestCase;

class CommunityMediaPageTest extends WP_UnitTestCase {

	private int $ours;
	private int $theirs;

	public function set_up(): void {
		parent::set_up();
		$this->ours   = self::factory()->attachment->create_object( 'a/one.png', 0, array( 'post_mime_type' => 'image/png', 'post_title' => 'one' ) );
		$this->theirs = self::factory()->attachment->create_object( 'two.png', 0, array( 'post_mime_type' => 'image/png', 'post_title' => 'two' ) );
		Media_Library::tag_upload( $this->ours );
	}

	/** Open an attachment address and answer: is it a 404, and does core's redirect still run after it? */
	private function open( string $query ): array {
		add_action( 'template_redirect', 'redirect_canonical' );
		$this->go_to( home_url( '/' . $query ) );
		( new Media_Library() )->hide_community_media_page();
		return array( is_404(), (bool) has_action( 'template_redirect', 'redirect_canonical' ) );
	}

	public function test_only_someone_who_may_edit_the_file_gets_its_page(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		foreach ( array( '0', '1' ) as $pages_on ) {
			update_option( 'wp_attachment_pages_enabled', $pages_on );
			foreach ( array( 0, $member ) as $viewer ) {
				wp_set_current_user( $viewer );
				$this->assertSame( array( true, false ), $this->open( '?attachment_id=' . $this->ours ), "pages {$pages_on}, viewer {$viewer}" );
				$this->assertSame( array( false, true ), $this->open( '?attachment_id=' . $this->theirs ), "owner's media, viewer {$viewer}" );
			}
			wp_set_current_user( $admin );
			$this->assertSame( array( false, true ), $this->open( '?attachment_id=' . $this->ours ), 'admin' );
		}
	}

	public function test_oembed_leaves_it_out(): void {
		$library = new Media_Library();
		$this->assertSame( 0, $library->hide_community_media_from_oembed( $this->ours ) );
		$this->assertSame( $this->theirs, $library->hide_community_media_from_oembed( $this->theirs ) );
	}

	public function test_both_are_hooked(): void {
		$library = new Media_Library();
		$library->register();
		$this->assertSame( 1, has_action( 'template_redirect', array( $library, 'hide_community_media_page' ) ) );
		$this->assertSame( 10, has_filter( 'oembed_request_post_id', array( $library, 'hide_community_media_from_oembed' ) ) );
	}
}
