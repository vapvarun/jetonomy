<?php
/**
 * A third-party search engine that returns rows the viewer may not read (here: every topic, private or not) must
 * not leak them through GET /jetonomy/v1/search: the controller re-checks its rows and lowers the total.
 *
 * Basecamp 10393703381.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use Jetonomy\Adapters\Adapter_Registry;
use Jetonomy\Adapters\Search_Query_Adapter;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;

class ExternalSearchEngineCannotLeakTest extends WP_UnitTestCase {

	public function test_private_topics_from_an_external_engine_are_dropped(): void {
		$author = self::factory()->user->create();
		$viewer = self::factory()->user->create();
		$cat    = Category::create( array( 'name' => 'Leak ' . uniqid() ) );
		$space  = Space::create( array( 'title' => 'Leak space', 'category_id' => $cat, 'visibility' => 'public', 'type' => 'forum' ) );
		$open   = Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'Open topic', 'slug' => 'open-' . uniqid(), 'content' => 'x', 'status' => 'publish' ) );
		$secret = Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'Secret topic', 'slug' => 'secret-' . uniqid(), 'content' => 'x', 'status' => 'publish', 'is_private' => 1 ) );

		$leaky = new class( array( $open, $secret ) ) implements Search_Query_Adapter {
			public bool $on = true;
			public array $replies = array();
			public function __construct( private array $ids ) {}
			public function is_active(): bool {
				return $this->on;
			}
			public function index( string $object_type, int $object_id, array $data ): void {}
			public function search( string $query, string $type, ?int $space_id, int $limit, int $offset ): array {
				return array();
			}
			public function delete( string $object_type, int $object_id ): void {}
			public function query( array $args ): array {
				$rows = 'reply' === ( $args['type'] ?? 'post' )
					? array_map( static fn( $id ) => \Jetonomy\Models\Reply::find( (int) $id ), $this->replies )
					: array_map( static fn( $id ) => Post::find( (int) $id ), $this->ids );
				return array( 'items' => $rows, 'total' => count( $rows ) );
			}
		};
		Adapter_Registry::register_search( 'leaky_test', $leaky );
		$pick = static fn() => 'leaky_test';
		add_filter( 'jetonomy_search_adapter', $pick );

		wp_set_current_user( $viewer );
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1/search' );
		$request->set_param( 'q', 'topic' );
		$request->set_param( 'type', 'post' );
		$data = rest_get_server()->dispatch( $request )->get_data();
		remove_filter( 'jetonomy_search_adapter', $pick );
		// The website search page asks the registry's engine directly, not the REST route.
		add_filter( 'jetonomy_search_adapter', $pick );
		$page = \Jetonomy\Adapters\Adapter_Registry::get_search_query()->query( array( 'q' => 'topic', 'type' => 'post' ) );

		// A reply the engine indexed and that was later held or marked spam stays out for other members.
		$shown         = \Jetonomy\Models\Reply::create( array( 'post_id' => $open, 'author_id' => $author, 'content' => 'shown', 'status' => 'publish' ) );
		$held          = \Jetonomy\Models\Reply::create( array( 'post_id' => $open, 'author_id' => $author, 'content' => 'held', 'status' => 'pending' ) );
		$leaky->replies = array( $shown, $held );
		$replies       = \Jetonomy\Adapters\Adapter_Registry::get_search_query()->query( array( 'q' => 'x', 'type' => 'reply' ) );
		wp_set_current_user( $author );
		$own = \Jetonomy\Adapters\Adapter_Registry::get_search_query()->query( array( 'q' => 'x', 'type' => 'reply' ) );
		remove_filter( 'jetonomy_search_adapter', $pick );
				$leaky->on = false; // The registry is static: later tests must get the built-in engine back.

		$ids = array_map( static fn( $row ) => (int) ( is_array( $row ) ? $row['id'] : $row->id ), (array) ( $data['data'] ?? $data['items'] ?? $data['results'] ?? array() ) );
		$this->assertContains( (int) $open, $ids, 'The readable topic is still found.' );
		$this->assertNotContains( (int) $secret, $ids, 'Another member\'s private topic must not leak.' );
		$this->assertSame( 1, (int) ( $data['meta']['total'] ?? $data['total'] ?? -1 ) );

		$this->assertSame( array( (int) $open ), array_map( static fn( $r ) => (int) $r->id, $page['items'] ), 'The search page gets the same re-check.' );
		$this->assertSame( 1, $page['total'] );
		$this->assertSame( array( (int) $shown ), array_map( static fn( $r ) => (int) $r->id, $replies['items'] ), 'A held reply is not found by other members.' );
		$this->assertCount( 2, $own['items'], 'Its author still finds it.' );
	}
}
