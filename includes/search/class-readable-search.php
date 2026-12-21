<?php
/**
 * Wraps a third-party search engine so its rows are re-checked against what the viewer may read.
 *
 * The adapter contract asks engines to leave out private topics, held or spam replies and spaces the viewer cannot
 * read. An engine's index can lag behind (a topic made private, a reply later held), so every caller of
 * Adapter_Registry::get_search_query() (the REST route, the website search page) gets this wrapper instead of the
 * engine itself. The built-in engine applies the same rules in SQL and is never wrapped.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Search;

use Jetonomy\Adapters\Search_Query_Adapter;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Permissions\Permission_Engine;

defined( 'ABSPATH' ) || exit;

final class Readable_Search implements Search_Query_Adapter {

	/**
	 * @param Search_Query_Adapter $engine The third-party engine.
	 */
	public function __construct( private Search_Query_Adapter $engine ) {}

	public function is_active(): bool {
		return $this->engine->is_active();
	}

	public function index( string $object_type, int $object_id, array $data ): void {
		$this->engine->index( $object_type, $object_id, $data );
	}

	public function search( string $query, string $type, ?int $space_id, int $limit, int $offset ): array {
		return $this->engine->search( $query, $type, $space_id, $limit, $offset );
	}

	public function delete( string $object_type, int $object_id ): void {
		$this->engine->delete( $object_type, $object_id );
	}

	/**
	 * Run the engine's query, drop rows the viewer may not read, and lower the total by what was dropped.
	 * Rows are judged against the stored topic or reply, never the engine's copy of its flags.
	 *
	 * @param array $args Query arguments (see the adapter contract).
	 * @return array{items: object[], total: int}
	 */
	public function query( array $args ): array {
		$found  = (array) $this->engine->query( $args );
		$items  = array_values( (array) ( $found['items'] ?? array() ) );
		$viewer = get_current_user_id();
		$type   = (string) ( $args['type'] ?? 'post' );
		$kept   = array_values( array_filter( $items, fn( $row ): bool => is_object( $row ) && $this->readable( $viewer, $type, $row ) ) );
		return array(
			'items' => $kept,
			'total' => max( 0, (int) ( $found['total'] ?? 0 ) - ( count( $items ) - count( $kept ) ) ),
		);
	}

	/**
	 * May the viewer read this row?
	 *
	 * @param int    $viewer Viewer id.
	 * @param string $type   post, reply, space, category or tag.
	 * @param object $row    The engine's row.
	 */
	private function readable( int $viewer, string $type, object $row ): bool {
		switch ( $type ) {
			case 'post':
				$post = Post::find( (int) ( $row->id ?? 0 ) );
				return $post && Permission_Engine::can_read_post( $viewer, $post );
			case 'reply':
				$reply = Reply::find( (int) ( $row->id ?? 0 ) );
				$post  = $reply ? Post::find( (int) $reply->post_id ) : null;
				if ( ! $post || ! Permission_Engine::can_read_post( $viewer, $post ) || ! Permission_Engine::can_read_reply( $viewer, $reply, $post ) ) {
					return false;
				}
				// A held or spam reply is shown to its author and the space's staff only, as on the topic page.
				return 'publish' === (string) ( $reply->status ?? '' )
					|| ( $viewer > 0 && (int) $reply->author_id === $viewer )
					|| Permission_Engine::is_space_privileged( $viewer, (int) $post->space_id );
			case 'space':
				return Permission_Engine::can( $viewer, 'read', (int) ( $row->id ?? 0 ) );
			default:
				// Category and tag names are public; the built-in engine lists them without a per-viewer filter too.
				return true;
		}
	}
}
