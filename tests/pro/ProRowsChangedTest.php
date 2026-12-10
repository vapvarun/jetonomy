<?php
/**
 * A Pro hook or notification follows the rows a request changed, never the requests it received.
 *
 * Reactions (one per member per object), poll vote / unvote, conversation archive / block, webhook delivery opt-in at
 * delivery time, and the CLI poll delete. A parallel request is played by the `query` filter: the other request's write
 * lands the moment this one makes its first matching query.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\Post;

class ProRowsChangedTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $user_id;
	private int $author_id;
	private int $post_id;
	private int $space_id;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		update_option( 'jetonomy_pro_extensions', array( 'private-messaging', 'reactions', 'polls', 'webhooks' ) );
		update_option(
			'jetonomy_pro_license',
			array(
				'key'        => 'test-key',
				'status'     => 'valid',
				'expires'    => 'lifetime',
				'tier'       => 'lifetime',
				'item_name'  => 'Jetonomy Pro',
				'checked_at' => current_time( 'mysql', true ),
			)
		);
		foreach ( array( 'Reactions\Extension', 'Polls\Extension', 'Private_Messaging\Extension', 'Webhooks\Extension' ) as $class ) {
			$ext = new ( 'Jetonomy_Pro\Extensions\\' . $class )();
			$ext->activate();
			$ext->boot();
		}
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$this->user_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $this->user_id )->add_cap( 'jetonomy_vote' );
		$this->author_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		$cat            = Category::create(
			array(
				'name' => 'Rows Cat',
				'slug' => 'rows-cat-' . uniqid(),
			)
		);
		$this->space_id = Space::create(
			array(
				'title'       => 'Rows Space',
				'slug'        => 'rows-space-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
			)
		);
		$this->post_id  = Post::create(
			array(
				'space_id'  => $this->space_id,
				'author_id' => $this->author_id,
				'title'     => 'Rows Post',
				'slug'      => 'rows-post-' . uniqid(),
				'content'   => '<p>x</p>',
				'status'    => 'publish',
			)
		);
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	// ---- helpers ------------------------------------------------------------------------------------------------

	private function call( string $method, string $route, array $params, int $user_id ): \WP_REST_Response {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		return $this->server->dispatch( $request );
	}

	/** Count an action's firings. */
	private function count_hook( string $hook ): \ArrayObject {
		$n = new \ArrayObject( array( 'n' => 0 ) );
		add_action(
			$hook,
			static function () use ( $n ): void {
				++$n['n'];
			},
			10,
			9
		);
		return $n;
	}

	/** Run $other once, the moment a query matching $when is made. */
	private function on_query( string $when, callable $other ): void {
		$done = false;
		add_filter(
			'query',
			static function ( $sql ) use ( &$done, $when, $other ) {
				if ( ! $done && 1 === preg_match( $when, $sql ) ) {
					$done = true;
					$other();
				}
				return $sql;
			}
		);
	}

	/**
	 * Whether another database connection can take the named lock right now (so: whether it is NOT held).
	 */
	private function lock_is_free_for_others( string $name ): bool {
		global $wpdb;
		$host   = DB_HOST;
		$socket = null;
		$port   = 3306;
		if ( str_contains( $host, ':' ) ) {
			list( $host, $rest ) = explode( ':', $host, 2 );
			if ( ctype_digit( $rest ) ) {
				$port = (int) $rest;
			} else {
				$socket = $rest;
			}
		}
		$other = new \mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket );
		$got   = (int) $other->query( "SELECT GET_LOCK('jt_" . md5( $wpdb->prefix . $name ) . "', 0)" )->fetch_row()[0];
		$other->close();
		return 1 === $got;
	}

	private function rows( string $sql, ...$args ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	// ---- 1. reactions -------------------------------------------------------------------------------------------

	public function test_a_members_reaction_write_runs_under_their_lock(): void {
		global $wpdb;
		$held = null;
		$this->on_query(
			'/INSERT INTO .*jt_pro_reactions/',
			function () use ( &$held ): void {
				$held = ! $this->lock_is_free_for_others( sprintf( 'reaction_%d_post_%d', $this->user_id, $this->post_id ) );
			}
		);
		$this->call( 'POST', "/jetonomy/v1/posts/{$this->post_id}/reactions", array( 'emoji' => 'thumbsup' ), $this->user_id );
		$this->assertTrue( $held, 'The check and the write for one member and one object share one lock.' );
	}

	public function test_twenty_first_reactions_with_different_emojis_leave_one_row_and_one_first_notice(): void {
		$first   = $this->count_hook( 'jetonomy_pro_first_reaction' );
		$toggled = $this->count_hook( 'jetonomy_pro_reaction_toggled' );
		$emojis  = array( 'thumbsup', 'heart', 'laugh', 'hooray', 'eyes', 'rocket', 'thinking', 'thumbsdown' );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->call( 'POST', "/jetonomy/v1/posts/{$this->post_id}/reactions", array( 'emoji' => $emojis[ $i % 8 ] ), $this->user_id );
		}
		global $wpdb;
		$this->assertSame( 1, $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_pro_reactions WHERE user_id = %d AND object_id = %d", $this->user_id, $this->post_id ) );
		$this->assertSame( 1, $first['n'], 'The author hears about the first reaction once.' );
	}

	// ---- 2. polls -----------------------------------------------------------------------------------------------

	/** @return array{0:int,1:int[]} Poll id and option ids. */
	private function make_poll(): array {
		$res  = $this->call(
			'POST',
			"/jetonomy/v1/posts/{$this->post_id}/poll",
			array(
				'question' => 'Pick',
				'type'     => 'single',
				'options'  => array( 'A', 'B', 'C' ),
			),
			$this->author_id
		);
		$data = $res->get_data()['data'] ?? $res->get_data();
		return array( (int) $data['id'], array_map( 'intval', array_column( $data['options'], 'id' ) ) );
	}

	public function test_a_vote_that_changed_no_row_fires_nothing_and_runs_under_a_lock(): void {
		global $wpdb;
		list( $poll_id, $opts ) = $this->make_poll();
		$voted                  = $this->count_hook( 'jetonomy_pro_poll_voted' );
		$held                   = null;
		$this->on_query(
			'/INSERT IGNORE INTO .*jt_pro_poll_votes/',
			function () use ( $wpdb, $poll_id, $opts, &$held ): void {
				$held = ! $this->lock_is_free_for_others( sprintf( 'poll_vote_%d_%d', $poll_id, $this->user_id ) );
				// The parallel request got its identical vote in first.
				$wpdb->insert(
					$wpdb->prefix . 'jt_pro_poll_votes',
					array(
						'poll_id'    => $poll_id,
						'option_id'  => $opts[0],
						'user_id'    => $this->user_id,
						'created_at' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
			}
		);
		$this->call( 'POST', "/jetonomy/v1/polls/{$poll_id}/vote", array( 'option_id' => $opts[0] ), $this->user_id );

		$this->assertTrue( $held, 'A vote runs under the member\'s lock.' );
		$this->assertSame( 1, $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_pro_poll_votes WHERE poll_id = %d AND user_id = %d", $poll_id, $this->user_id ) );
		$this->assertSame( 0, $voted['n'], 'The request that inserted nothing fires nothing.' );
	}

	public function test_repeating_a_vote_and_an_unvote_fires_once_each(): void {
		list( $poll_id, $opts ) = $this->make_poll();
		$voted                  = $this->count_hook( 'jetonomy_pro_poll_voted' );
		$unvoted                = $this->count_hook( 'jetonomy_pro_poll_unvoted' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->call( 'POST', "/jetonomy/v1/polls/{$poll_id}/vote", array( 'option_id' => $opts[0] ), $this->user_id );
		}
		$this->assertSame( 1, $voted['n'] );
		$first  = $this->call( 'DELETE', "/jetonomy/v1/polls/{$poll_id}/vote", array(), $this->user_id );
		$second = $this->call( 'DELETE', "/jetonomy/v1/polls/{$poll_id}/vote", array(), $this->user_id );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 404, $second->get_status() );
		$this->assertSame( 1, $unvoted['n'] );
	}

	public function test_an_unvote_that_deleted_no_row_fires_nothing(): void {
		global $wpdb;
		list( $poll_id, $opts ) = $this->make_poll();
		$this->call( 'POST', "/jetonomy/v1/polls/{$poll_id}/vote", array( 'option_id' => $opts[0] ), $this->user_id );
		$unvoted = $this->count_hook( 'jetonomy_pro_poll_unvoted' );
		$this->on_query(
			'/^\s*DELETE FROM .*jt_pro_poll_votes/',
			function () use ( $wpdb, $poll_id ): void {
				$wpdb->delete(
					$wpdb->prefix . 'jt_pro_poll_votes',
					array(
						'poll_id' => $poll_id,
						'user_id' => $this->user_id,
					)
				);
			}
		);
		$this->call( 'DELETE', "/jetonomy/v1/polls/{$poll_id}/vote", array(), $this->user_id );
		$this->assertSame( 0, $unvoted['n'] );
	}

	// ---- 3. conversations ---------------------------------------------------------------------------------------

	public function test_archive_and_block_fire_only_when_the_state_changed(): void {
		$other = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$me    = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$conv  = (int) $this->call(
			'POST',
			'/jetonomy/v1/conversations',
			array(
				'recipient_ids' => array( $other ),
				'message'       => 'hi',
			),
			$me
		)->get_data()['conversation_id'];
		$this->assertGreaterThan( 0, $conv );

		$archived = $this->count_hook( 'jetonomy_pro_conversation_archived' );
		$blocked  = $this->count_hook( 'jetonomy_pro_conversation_blocked' );
		for ( $i = 0; $i < 2; $i++ ) {
			$this->assertSame( 200, $this->call( 'POST', "/jetonomy/v1/conversations/{$conv}/archive", array( 'archived' => true ), $me )->get_status() );
			$this->assertSame( 200, $this->call( 'POST', "/jetonomy/v1/conversations/{$conv}/block", array( 'blocked' => true ), $me )->get_status() );
		}
		$this->assertSame( 1, $archived['n'] );
		$this->assertSame( 1, $blocked['n'] );

		$this->call( 'POST', "/jetonomy/v1/conversations/{$conv}/archive", array( 'archived' => false ), $me );
		$this->call( 'POST', "/jetonomy/v1/conversations/{$conv}/block", array( 'blocked' => false ), $me );
		$this->assertSame( 2, $archived['n'], 'Un-archiving is a real change.' );
		$this->assertSame( 2, $blocked['n'], 'Unblocking is a real change.' );
	}

	// ---- 4. webhooks --------------------------------------------------------------------------------------------

	public function test_a_queued_delivery_to_a_webhook_that_dropped_private_events_is_skipped_not_failed(): void {
		global $wpdb;
		$private = Space::create(
			array(
				'title'       => 'Priv',
				'slug'        => 'priv-' . uniqid(),
				'category_id' => Category::create(
					array(
						'name' => 'P',
						'slug' => 'p-' . uniqid(),
					)
				),
				'visibility'  => 'private',
			)
		);
		$table   = $wpdb->prefix . 'jt_pro_webhooks';
		$wpdb->insert(
			$table,
			array(
				'url'             => 'https://hooks.example.test/x',
				'events'          => '["post.created"]',
				'secret'          => 's',
				'is_active'       => 1,
				'include_private' => 0,
				'created_by'      => 1,
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id   = (int) $wpdb->insert_id;
		$sent = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$sent ) {
				++$sent;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				);
			}
		);

		$ext     = new \Jetonomy_Pro\Extensions\Webhooks\Extension();
		$payload = wp_json_encode(
			array(
				'event' => 'post.created',
				'data'  => array(
					'space_id' => $private,
					'post_id'  => 0,
				),
			)
		);
		$ext->deliver( $id, 'post.created', $payload );
		$this->assertSame( 0, $sent, 'Nothing is sent to a webhook that no longer takes private-space events.' );
		$this->assertSame( 1, $this->rows( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_pro_webhook_deliveries WHERE webhook_id = %d AND status_code IS NULL AND response LIKE 'skipped%%'", $id ) );
		$this->assertSame( 0, $this->rows( "SELECT fail_count FROM {$table} WHERE id = %d", $id ), 'Skipped is not failed.' );

		// A public-space event still goes out.
		$ext->deliver(
			$id,
			'post.created',
			wp_json_encode(
				array(
					'event' => 'post.created',
					'data'  => array( 'space_id' => $this->space_id ),
				)
			)
		);
		$this->assertSame( 1, $sent );
	}

	// ---- 5. CLI poll delete -------------------------------------------------------------------------------------

	public function test_cli_poll_delete_fires_the_deleted_hook_once(): void {
		list( $poll_id ) = $this->make_poll();
		$deleted         = $this->count_hook( 'jetonomy_pro_poll_deleted' );
		require_once JETONOMY_PRO_DIR . 'includes/cli/journeys/class-polls-journey.php';
		$journey = new \Jetonomy_Pro\CLI\Journeys\Polls_Journey();
		$this->assertTrue( $journey->delete_poll( $this->post_id )->is_success() );
		$this->assertSame( 1, $deleted['n'] );
		$this->assertFalse( $journey->delete_poll( $this->post_id )->is_success(), 'A second delete finds no poll.' );
		$this->assertSame( 1, $deleted['n'] );
		$this->assertGreaterThan( 0, $poll_id );
	}
}
