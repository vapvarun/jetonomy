<?php
namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\Post;
use Jetonomy\DB\Schema;

/**
 * GET /posts/drafts pages like every other list: it used to return the first
 * 20 drafts and no meta, so the app could never show draft 21.
 */
class DraftsPagingTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$author = self::factory()->user->create();
		$cat    = Category::create( array( 'name' => 'DP', 'slug' => 'dp-' . uniqid() ) );
		$space  = Space::create( array( 'title' => 'DP', 'slug' => 'dp-' . uniqid(), 'category_id' => $cat, 'visibility' => 'public' ) );
		for ( $i = 1; $i <= 3; $i++ ) {
			Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => "Draft {$i}", 'content' => 'x', 'status' => 'draft' ) );
		}
		wp_set_current_user( $author );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function page( array $query ): array {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1/posts/drafts' );
		$request->set_query_params( $query );
		return rest_do_request( $request )->get_data();
	}

	public function test_drafts_page_with_limit_and_offset(): void {
		$first  = $this->page( array( 'limit' => 2 ) );
		$second = $this->page( array( 'limit' => 2, 'offset' => 2 ) );

		$this->assertCount( 2, $first['data'] );
		$this->assertTrue( $first['meta']['has_more'] );
		$this->assertSame( 3, (int) $first['meta']['total'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertFalse( $second['meta']['has_more'] );
	}
}
