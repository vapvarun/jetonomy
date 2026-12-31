<?php
/**
 * The digest's totals count what its reader can open, like the lists under them.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Privacy;
use Jetonomy_Pro\Extensions\Email_Digest\Extension;
use WP_UnitTestCase;

class EmailDigestTotalsTest extends WP_UnitTestCase {

	public function test_totals_match_what_the_reader_can_open(): void {
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		[ $anna, $mia, $gone ] = self::factory()->user->create_many( 3 );
		$admin                 = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$open                  = (int) Space::create( array( 'title' => 'Open', 'slug' => 'o-' . uniqid(), 'visibility' => 'public', 'author_id' => $admin ) );
		$closed                = (int) Space::create( array( 'title' => 'Closed', 'slug' => 'c-' . uniqid(), 'visibility' => 'private', 'author_id' => $admin ) );
		SpaceMember::add( $closed, $anna, 'member' );
		$post = static fn( int $space, int $author, int $private = 0 ): int => (int) Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'T', 'slug' => 't-' . uniqid(), 'content' => 'c', 'status' => 'publish', 'is_private' => $private ) );
		$base = ( new Extension() )->compile_digest( $admin, 'daily' )['stats'];

		$public = $post( $open, $anna );
		$post( $open, $gone );
		$hidden = $post( $closed, $anna );
		$secret = $post( $open, $anna, 1 );
		foreach ( array( array( $public, $anna, 0 ), array( $public, $gone, 0 ), array( $public, $gone, 1 ), array( $hidden, $anna, 0 ), array( $secret, $anna, 0 ) ) as [ $topic, $author, $private ] ) {
			Reply::create( array( 'post_id' => $topic, 'author_id' => $author, 'content' => 'r', 'is_private' => $private ) );
		}
		update_user_option( $gone, Privacy::PAUSE_OPTION, time() + DAY_IN_SECONDS );
		\Jetonomy\Cache::reset_memos();

		foreach ( array( array( $mia, 1, 1 ), array( $anna, 3, 3 ), array( $admin, 4, 5 ) ) as [ $reader, $topics, $replies ] ) {
			$stats = ( new Extension() )->compile_digest( $reader, 'daily' )['stats'];
			$this->assertSame( array( $topics, $replies ), array( $stats['new_posts'] - $base['new_posts'], $stats['new_replies'] - $base['new_replies'] ), "reader {$reader}" );
		}
	}
}
