<?php
/**
 * Files of a private topic or private reply are served like files of a private space (the checked route, folder
 * locked), and rendering a list of files reads each link row once.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro\Extensions;

use Jetonomy\Media_Library;
use Jetonomy\Models\Attachment;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy_Pro\Extensions\Attachments\Rest;
use WP_UnitTestCase;

class AttachmentsPrivateLinksTest extends WP_UnitTestCase {

	private int $space;
	private int $author;
	/** @var string[] */
	private array $dirs = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( Rest::class ) ) {
			$this->markTestSkipped( 'Pro attachments extension not loaded.' );
		}
		$this->author = self::factory()->user->create();
		$this->space  = (int) Space::create( array( 'title' => 'Open', 'slug' => 'open-' . uniqid(), 'visibility' => 'public', 'author_id' => $this->author ) );
	}

	public function tear_down(): void {
		foreach ( $this->dirs as $dir ) {
			array_map( 'unlink', array_filter( array( "{$dir}/f.png", "{$dir}/.htaccess" ), 'file_exists' ) );
			rmdir( $dir );
		}
		parent::tear_down();
	}

	private function topic( array $extra = array() ): int {
		return (int) Post::create( $extra + array( 'space_id' => $this->space, 'author_id' => $this->author, 'title' => 'T', 'slug' => 't-' . uniqid(), 'content' => '<p>c</p>', 'status' => 'publish' ) );
	}

	/** Link one file, uploaded into its own folder; returns {link id, folder}. */
	private function file( string $type, int $object ): array {
		$dir = wp_upload_dir()['basedir'] . '/jetonomy/' . md5( uniqid( '', true ) );
		wp_mkdir_p( $dir );
		file_put_contents( "{$dir}/f.png", 'x' );
		$this->dirs[] = $dir;
		$id           = self::factory()->attachment->create_object( "{$dir}/f.png", 0, array( 'post_mime_type' => 'image/png', 'post_author' => $this->author ) );
		Media_Library::tag_upload( $id );
		return array( Attachment::link( $type, $object, $id ), $dir );
	}

	private function url( int $link ): string {
		return ( new Rest() )->public_attachment_data( Attachment::find( $link ) )['url'];
	}

	public function test_private_topic_and_reply_files_use_the_checked_route(): void {
		$public  = $this->topic();
		$private = $this->topic( array( 'is_private' => 1 ) );
		$open    = (int) Reply::create( array( 'post_id' => $public, 'author_id' => $this->author, 'content' => 'a' ) );
		$secret  = (int) Reply::create( array( 'post_id' => $public, 'author_id' => $this->author, 'content' => 'b', 'is_private' => 1 ) );
		$files   = array(
			array( $this->file( 'post', $public ), false ),
			array( $this->file( 'post', $private ), true ),
			array( $this->file( 'reply', $open ), false ),
			array( $this->file( 'reply', $secret ), true ),
			array( $this->file( 'reply', (int) Reply::create( array( 'post_id' => $private, 'author_id' => $this->author, 'content' => 'c' ) ) ), true ),
		);
		foreach ( $files as $i => [ [ $link, $dir ], $locked ] ) {
			$this->assertSame( $locked, str_contains( $this->url( $link ), '/download' ) || str_contains( $this->url( $link ), 'download&' ), "address of file {$i}" );
			$this->assertSame( $locked, file_exists( "{$dir}/.htaccess" ), "folder of file {$i}" );
		}
		// The background jobs agree with the render, in both directions.
		foreach ( array( array( 'space_id' => $this->space ), array( 'sweep' => 1 ) ) as $args ) {
			unlink( $files[1][0][1] . '/.htaccess' );
			Rest::run_lock_job( $args );
			foreach ( $files as $i => [ [ , $dir ], $locked ] ) {
				$this->assertSame( $locked, file_exists( "{$dir}/.htaccess" ), "folder of file {$i} after " . key( $args ) );
			}
		}
		Post::update( $private, array( 'is_private' => 0 ) );
		$this->assertStringNotContainsString( 'download', $this->url( $files[1][0][0] ) );
		$this->assertFileDoesNotExist( $files[1][0][1] . '/.htaccess' );
	}

	/** A file on a private topic and a public one stays locked, and the public one shows it through the checked route. */
	public function test_a_second_public_link_does_not_unlock_a_private_file(): void {
		[ $link, $dir ] = $this->file( 'post', $this->topic( array( 'is_private' => 1 ) ) );
		$this->url( $link );
		$public = Attachment::link( 'post', $this->topic(), (int) Attachment::find( $link )->attachment_id );
		$this->assertStringContainsString( 'download', $this->url( $public ) );
		Rest::run_lock_job( array( 'space_id' => $this->space ) );
		$this->assertFileExists( "{$dir}/.htaccess" );
		Attachment::unlink( $link );
		$this->assertStringNotContainsString( 'download', $this->url( $public ) );
		$this->assertFileDoesNotExist( "{$dir}/.htaccess" );
	}

	/** An editor who is not in the space neither sees its files in the batch list nor links them elsewhere. */
	public function test_an_editor_cannot_list_or_link_files_of_a_space_they_cannot_read(): void {
		$space  = (int) Space::create( array( 'title' => 'Closed', 'slug' => 'closed-' . uniqid(), 'visibility' => 'private', 'author_id' => $this->author ) );
		$secret = $this->topic( array( 'space_id' => $space ) );
		$open   = $this->topic();
		[ $link ] = $this->file( 'post', $secret );
		$this->file( 'post', $open );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$batch = new \WP_REST_Request( 'GET', '/jetonomy-pro/v1/attachments/batch' );
		$batch->set_query_params( array( 'object_type' => 'post', 'object_ids' => "{$secret},{$open}" ) );
		$groups = ( new Rest() )->batch( $batch )->get_data();
		$this->assertSame( array(), $groups[ $secret ] );
		$this->assertCount( 1, $groups[ $open ] );

		$attach = new \WP_REST_Request( 'POST', '/jetonomy-pro/v1/attachments' );
		$attach->set_body_params( array( 'object_type' => 'post', 'object_id' => $this->topic( array( 'author_id' => $editor ) ), 'attachment_id' => (int) Attachment::find( $link )->attachment_id ) );
		$answer = ( new Rest() )->attach( $attach );
		$this->assertWPError( $answer );
		$this->assertSame( 'jetonomy_attach_forbidden', $answer->get_error_code() );
	}

	public function test_files_of_a_page_cost_one_read(): void {
		global $wpdb;
		$topic   = $this->topic();
		$replies = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$replies[] = (int) Reply::create( array( 'post_id' => $topic, 'author_id' => $this->author, 'content' => "r{$i}" ) );
			$this->file( 'reply', end( $replies ) );
		}
		$reads = 0;
		$count = static function ( $sql ) use ( &$reads ) {
			$reads += str_contains( $sql, 'jt_attachments' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		foreach ( Attachment::get_for_many( 'reply', $replies ) as $links ) {
			( new Rest() )->public_attachment_data( $links[0] );
		}
		remove_filter( 'query', $count );
		$this->assertSame( 1, $reads );
	}
}
