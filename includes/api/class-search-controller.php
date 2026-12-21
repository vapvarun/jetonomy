<?php
/**
 * Search REST API controller.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use function Jetonomy\table;

class Search_Controller extends Base_Controller {

	protected $rest_base = 'search';

	/**
	 * Register REST routes for search.
	 */
	public function register_routes() {
		$ns = $this->namespace;

		register_rest_route(
			$ns,
			'/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search' ),
				'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
				'args'                => array(
					'q'         => array(
						// Optional: a tag/space/author scope is a valid listing on its
						// own (e.g. a tag page). The 2-char minimum is enforced in the
						// handler only when there is no scope to narrow by.
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'type'      => array(
						'type'    => 'string',
						'default' => 'post',
						'enum'    => array( 'post', 'reply', 'space', 'category', 'tag', 'all' ),
					),
					'space_id'  => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'date_from' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'date_to'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'author_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'author'    => array(
						'type'              => 'string',
						'description'       => 'Author name or username; resolved to author_id server-side (headless parity with the search UI).',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'tag'       => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'sort'      => array(
						'type'    => 'string',
						'default' => 'relevance',
						'enum'    => array( 'relevance', 'newest', 'votes' ),
					),
					'limit'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 50,
						'description' => 'Page size (1-50, default 20). No default is declared here so an unsent value can fall back to the per_page alias.',
					),
					'offset'    => array(
						'type'        => 'integer',
						'default'     => 0,
						'minimum'     => 0,
						'description' => 'Row offset for pagination.',
					),
					'per_page'  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 50,
						'description' => 'Alias for limit — kept for existing web callers (assets/js/header.js) that already send per_page.',
					),
				),
			)
		);
	}

	/**
	 * GET /jetonomy/v1/search — Full-text search across posts, replies, or spaces.
	 */
	public function search( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$q        = trim( (string) $request->get_param( 'q' ) );
		$type     = $request->get_param( 'type' ) ?? 'post';
		$space_id = $request->get_param( 'space_id' ) ? absint( $request->get_param( 'space_id' ) ) : null;
		// A space the viewer cannot read is refused as /spaces/{id}/posts
		// refuses it, not answered with an empty list that hides the refusal.
		if ( $space_id ) {
			$space = $this->find_unconcealed_space( $space_id );
			if ( is_wp_error( $space ) ) {
				return $space;
			}
			if ( ! $this->check_permission( 'read', $space_id ) ) {
				return $this->permission_error();
			}
		}
		$date_from = $request->get_param( 'date_from' ) ? sanitize_text_field( $request->get_param( 'date_from' ) ) : null;
		$date_to   = $request->get_param( 'date_to' ) ? sanitize_text_field( $request->get_param( 'date_to' ) ) : null;
		$author_id = $request->get_param( 'author_id' ) ? absint( $request->get_param( 'author_id' ) ) : null;
		// Headless parity with the search UI: accept an author name/username and
		// resolve it to an id (exact handle, then display-name/nicename match).
		// `author_id` wins if both are sent.
		$author_name = $request->get_param( 'author' ) ? sanitize_text_field( $request->get_param( 'author' ) ) : '';
		if ( ! $author_id && '' !== $author_name ) {
			$author_user = get_user_by( 'slug', sanitize_title( $author_name ) );
			if ( ! $author_user ) {
				$author_matches = get_users(
					array(
						'search'         => '*' . $author_name . '*',
						'search_columns' => array( 'display_name', 'user_nicename' ),
						'number'         => 1,
						'fields'         => array( 'ID' ),
					)
				);
				$author_user    = $author_matches ? $author_matches[0] : null;
			}
			if ( $author_user ) {
				$author_id = (int) $author_user->ID;
			}
		}
		$tag_slug = $request->get_param( 'tag' ) ? sanitize_text_field( $request->get_param( 'tag' ) ) : null;
		$sort     = $request->get_param( 'sort' ) ?? 'relevance';

		// A tag / space / author scope is a valid listing on its own (tag pages,
		// "posts in this space", "posts by this author"). Only require the 2-char
		// free-text minimum when there is no scope to narrow by; a too-short query
		// alongside a scope is treated as "no query" (scope-only listing) rather
		// than an error.
		$has_scope = $tag_slug || $space_id || $author_id;
		if ( strlen( $q ) < 2 ) {
			if ( ! $has_scope ) {
				return $this->validation_error( __( 'Search query must be at least 2 characters.', 'jetonomy' ) );
			}
			$q = '';
		}

		// Pagination — mirrors Feed_Controller::list_items() (get_pagination() +
		// clamp to 1..50). `per_page` is accepted as an alias for `limit`: the
		// header search overlay (assets/js/header.js) already sends per_page,
		// and the composer typeahead (assets/js/composer.js) already sends
		// limit, so the route schema declares both.
		//
		// Big-site note: limit is capped at 50; a deep OFFSET on a FULLTEXT+JOIN
		// query is O(offset), which is fine at ~2000 rows. A keyset cursor would
		// only work for sort=newest (relevance has no monotonic key to page on),
		// so we deliberately do not half-build one here.
		$pagination = $this->get_pagination( $request );
		$limit_raw  = $request->get_param( 'limit' );
		if ( null === $limit_raw || '' === $limit_raw ) {
			$per_page = $request->get_param( 'per_page' );
			if ( null !== $per_page && '' !== $per_page ) {
				$limit_raw = $per_page;
			}
		}
		$limit  = max( 1, min( 50, (int) ( $limit_raw ?? $pagination['limit'] ) ) );
		$offset = max( 0, (int) $pagination['offset'] );

		// One search behind every entry point: the built-in MySQL search, or an
		// adapter a plugin registered.
		$adapter = \Jetonomy\Adapters\Adapter_Registry::get_search_query();
		$scope   = compact( 'q', 'space_id', 'date_from', 'date_to', 'author_id', 'tag_slug', 'sort' );
		// The words to highlight in results, matched as word prefixes.
		$terms = \Jetonomy\Search\Fulltext_Search::query_terms( (string) $q );

		// Combined "all" mode returns posts, spaces, categories and tags grouped. Limit/offset
		// apply to the posts group only — spaces/tags are a header slice (a fixed
		// preview list), not a paginated collection in this mode.
		if ( 'all' === $type || empty( $type ) ) {
			$found_posts = self::readable_query(
				$adapter,
				array_merge(
					$scope,
					array(
						'type'   => 'post',
						'limit'  => $limit,
						'offset' => $offset,
					)
				)
			);
			// Spaces and tags answer the keyword alone, as on the search page: a
			// topic filter (author, date, tag, space) narrows topics, and an empty
			// keyword would match every tag on the site.
			$side         = '' !== $q && ! ( $date_from || $date_to || $author_id || $tag_slug || $space_id );
			$none         = array(
				'items' => array(),
				'total' => 0,
			);
			$found_spaces = $side ? self::readable_query(
				$adapter,
				array(
					'type'  => 'space',
					'q'     => $q,
					'limit' => 20,
				)
			) : $none;
			$found_cats   = $side ? self::readable_query(
				$adapter,
				array(
					'type'  => 'category',
					'q'     => $q,
					'limit' => 10,
				)
			) : $none;
			$found_tags   = $side ? self::readable_query(
				$adapter,
				array(
					'type'  => 'tag',
					'q'     => $q,
					'limit' => 10,
				)
			) : $none;
			$posts        = $found_posts['items'];
			$posts_total  = $found_posts['total'];
			$spaces       = $found_spaces['items'];
			$spaces_total = $found_spaces['total'];
			$cats         = $found_cats['items'];
			$cats_total   = $found_cats['total'];
			$tags         = $found_tags['items'];
			$tags_total   = $found_tags['total'];

			$response = new WP_REST_Response(
				array(
					'data' => array(
						'posts'      => array_map(
							function ( $row ) {
								$item         = $this->prepare_post( $row );
								$item['type'] = 'post';
								return $item; },
							$this->enrich_viewer_state( $this->enrich_with_author( $posts ) )
						),
						// Shared serializer, not `(array) $row` — see
						// Base_Controller::prepare_space(). Casting the raw row here
						// shipped string-typed numerics and internal columns to
						// clients.
						'spaces'     => array_map(
							function ( $row ) {
								$item         = $this->prepare_space( $row );
								$item['type'] = 'space';
								return $item; },
							$spaces
						),
						'categories' => array_map(
							function ( $row ) {
								$item         = $this->prepare_category( $row );
								$item['type'] = 'category';
								return $item; },
							$cats
						),
						'tags'       => array_map(
							function ( $row ) {
								return (array) $row; },
							$tags
						),
					),
					'meta' => array(
						// `total` is the posts group's real total (matching every other search mode and the
						// X-WP-Total/X-WP-TotalPages headers). `totals` carries the real per-group counts, so
						// callers that need a combined number can add them up themselves.
						'total'    => $posts_total,
						'totals'   => array(
							'posts'      => $posts_total,
							'spaces'     => $spaces_total,
							'categories' => $cats_total,
							'tags'       => $tags_total,
						),
						'offset'   => $offset,
						'has_more' => ( $offset + count( $posts ) ) < $posts_total,
						'terms'    => $terms,
					),
				),
				200
			);

			$response->header( 'X-WP-Total', (string) $posts_total );
			$response->header( 'X-WP-TotalPages', (string) (int) ceil( $posts_total / max( 1, $limit ) ) );

			return $response;
		}

		$results = array();
		$total   = 0;

		if ( in_array( $type, array( 'post', 'reply', 'space', 'category', 'tag' ), true ) ) {
			$found   = self::readable_query(
				$adapter,
				array_merge(
					$scope,
					array(
						'type'   => $type,
						'limit'  => $limit,
						'offset' => $offset,
					)
				)
			);
			$results = $found['items'];
			$total   = $found['total'];
		}

		// Batch-load author data before serializing so prepare_post()/prepare_reply()
		// read pre-enriched fields instead of falling back to a per-row lookup.
		if ( 'post' === $type || 'reply' === $type ) {
			$results = $this->enrich_with_author( $results );
		}
		// Viewer state (bookmark/vote) batched too — without this prepare_post()
		// fell through to 2 point queries PER ROW. Post rows only;
		// the base method's type-gate additionally refuses reply/space rows.
		if ( 'post' === $type ) {
			$results = $this->enrich_viewer_state( $results );
		}

		$items = array_map(
			function ( $row ) use ( $type ) {
				// Every row type goes through the SAME serializer the dedicated
				// endpoints use, so an object cannot have one shape from /search and
				// a different one from /feed or /spaces/{id}/posts. Casting the raw
				// DB row here shipped string-typed numerics, no _gmt twins and no
				// author enrichment.
				switch ( $type ) {
					case 'space':
						$item = $this->prepare_space( $row );
						break;
					case 'category':
						$item = $this->prepare_category( $row );
						break;
					case 'post':
						$item = $this->prepare_post( $row );
						break;
					default:
						// Replies and tags: replies carry joined post/space columns
						// the reply serializer does not model, and tags are a flat
						// {id,name,slug,post_count} row with no serializer of their
						// own. Cast, but normalize the numerics so a typed client
						// never receives "12" where it expects 12.
						$item = $this->normalize_row_numerics( (array) $row );
						break;
				}
				$item['type'] = $type;
				return $item;
			},
			$results
		);

		// paginated_response() computes has_more from offset + count(items) vs
		// total (base-controller.php), which is correct on every page.
		$response = $this->paginated_response(
			$items,
			array(
				'total'  => $total,
				'offset' => $offset,
				'terms'  => $terms,
			)
		);

		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / max( 1, $limit ) ) );

		return $response;
	}

	/**
	 * Run an adapter query and, for any engine but the built-in one, drop rows the viewer may not read. The adapter
	 * contract asks engines to do this themselves; a third-party engine that forgets must not leak a private topic,
	 * reply or space, so its rows are re-checked one by one and the total lowered by what was dropped.
	 *
	 * @param \Jetonomy\Adapters\Search_Query_Adapter $adapter Engine.
	 * @param array                                   $args    Query args (see the adapter contract).
	 * @return array{items: object[], total: int}
	 */
	private static function readable_query( $adapter, array $args ): array {
		$found = (array) $adapter->query( $args );
		$found = array(
			'items' => array_values( (array) ( $found['items'] ?? array() ) ),
			'total' => (int) ( $found['total'] ?? 0 ),
		);
		if ( \Jetonomy\Search\Fulltext_Search::class === get_class( $adapter ) ) {
			return $found;
		}
		$viewer         = get_current_user_id();
		$type           = (string) ( $args['type'] ?? 'post' );
		$kept           = array_values(
			array_filter(
				$found['items'],
				static function ( $row ) use ( $viewer, $type ): bool {
					if ( ! is_object( $row ) ) {
						return false;
					}
					switch ( $type ) {
						// Judge the stored record, not the engine's copy of it (its flags may be stale or missing).
						case 'post':
							$post = \Jetonomy\Models\Post::find( (int) ( $row->id ?? 0 ) );
							return $post && \Jetonomy\Permissions\Permission_Engine::can_read_post( $viewer, $post );
						case 'reply':
							$reply = \Jetonomy\Models\Reply::find( (int) ( $row->id ?? 0 ) );
							$post  = $reply ? \Jetonomy\Models\Post::find( (int) $reply->post_id ) : null;
							return $post && \Jetonomy\Permissions\Permission_Engine::can_read_post( $viewer, $post )
								&& \Jetonomy\Permissions\Permission_Engine::can_read_reply( $viewer, $reply, $post );
						case 'space':
							return \Jetonomy\Permissions\Permission_Engine::can( $viewer, 'read', (int) ( $row->id ?? 0 ) );
						default:
							return true;
					}
				}
			)
		);
		$found['total'] = max( 0, $found['total'] - ( count( $found['items'] ) - count( $kept ) ) );
		$found['items'] = $kept;
		return $found;
	}
}
