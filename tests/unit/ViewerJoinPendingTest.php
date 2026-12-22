<?php
namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\JoinRequest;
use Jetonomy\DB\Schema;

/**
 * A space tells the viewer their join request is still waiting, so a client
 * that restarted shows "Withdraw request" instead of "Request to join" again.
 */
class ViewerJoinPendingTest extends WP_UnitTestCase {

	private int $space;
	private int $member;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$cat          = Category::create( array( 'name' => 'JP', 'slug' => 'jp-' . uniqid() ) );
		$this->space  = Space::create( array( 'title' => 'JP', 'slug' => 'jp-' . uniqid(), 'category_id' => $cat, 'visibility' => 'public', 'join_policy' => 'approval' ) );
		$this->member = self::factory()->user->create();
		wp_set_current_user( $this->member );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function pending(): mixed {
		return rest_do_request( new WP_REST_Request( 'GET', "/jetonomy/v1/spaces/{$this->space}" ) )->get_data()['viewer_join_pending'] ?? null;
	}

	public function test_pending_request_is_reported_to_the_requester(): void {
		$this->assertFalse( $this->pending() );
		JoinRequest::create_request( $this->space, $this->member );
		$this->assertTrue( $this->pending() );
	}
}
