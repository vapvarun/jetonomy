<?php
/**
 * Multisite: a member removed from a site and added back before the clean-up job runs keeps their topics.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Privacy;
use WP_UnitTestCase;

class RejoinedMemberKeepsDataTest extends WP_UnitTestCase {

	/**
	 * Network only, so the single-site "fails on the old code" check cannot run it. By hand on a network it fails on 2.2.2.
	 *
	 * @covers-existing
	 */
	public function test_the_job_stops_when_the_member_is_back(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog = get_current_blog_id();
		foreach ( array( true, false ) as $back ) {
			$user  = self::factory()->user->create();
			$space = (int) Space::create( array( 'title' => 'S', 'slug' => 's-' . uniqid(), 'visibility' => 'public', 'author_id' => 1 ) );
			$topic = (int) Post::create( array( 'space_id' => $space, 'author_id' => $user, 'title' => 'T', 'slug' => 't-' . uniqid(), 'content' => '<p>c</p>', 'status' => 'publish' ) );
			remove_user_from_blog( $user, $blog );
			if ( $back ) {
				add_user_to_blog( $blog, $user, 'subscriber' );
			}
			for ( $i = 0; $i < 5; $i++ ) {
				( new Privacy() )->run_erase_job( $user, $blog );
			}
			\Jetonomy\Cache::reset_memos();
			$row = Post::find( $topic );
			$this->assertSame( $back, $row && (int) $row->author_id === $user, $back ? 'back: kept' : 'gone: cleared' );
		}
	}
}
