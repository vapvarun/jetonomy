<?php
/**
 * Bookmarks REST API controller.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Jetonomy\API\REST_Auth;
use Jetonomy\Models\Bookmark;

class Bookmarks_Controller extends Base_Controller {

	protected $rest_base = 'bookmarks';

	public function register_routes() {
		$ns = $this->namespace;

		register_rest_route(
			$ns,
			'/bookmarks',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_items' ),
					// Bookmarks list community topics: a held-back member reads none.
					'permission_callback' => array( REST_Auth::class, 'member_read' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'toggle_item' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/bookmarks/(?P<post_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
			)
		);
	}

	/**
	 * GET /bookmarks — List current user's bookmarked posts.
	 */
	public function list_items( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$pagination = $this->get_pagination( $request );
		$limit      = (int) $pagination['limit'];
		$offset     = (int) $pagination['offset'];

		$posts = Bookmark::list_by_user( $user_id, $limit, $offset );
		$total = Bookmark::count_by_user( $user_id );

		$items = array_map(
			// The same shape as the other topic lists, so a saved topic shows its author and Resolved mark too.
			fn( $post ) => array( 'bookmarked_at' => $post->bookmarked_at ?? null ) + $this->prepare_post( $post ),
			$this->enrich_viewer_state( $this->enrich_with_author( $posts ) )
		);

		return $this->paginated_response(
			$items,
			array(
				'total'  => $total,
				'offset' => $offset,
			)
		);
	}

	/**
	 * POST /bookmarks — Toggle bookmark on a post.
	 */
	public function toggle_item( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( ! $post_id ) {
			return $this->validation_error( __( 'A valid post_id is required.', 'jetonomy' ) );
		}

		$live = \Jetonomy\Permissions\Content_Gate::target_is_live( 'post', $post_id, $user_id );
		if ( is_wp_error( $live ) ) {
			return $live;
		}

		$result = Bookmark::toggle( $user_id, $post_id );

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * DELETE /bookmarks/{post_id} — Remove a bookmark.
	 */
	public function delete_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$post_id = absint( $request->get_param( 'post_id' ) );
		Bookmark::remove( $user_id, $post_id );

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'post_id' => $post_id,
			),
			200
		);
	}
}
