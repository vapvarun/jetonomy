<?php
/**
 * Posts REST API controller.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Jetonomy\API\REST_Auth;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Models\Revision;
use Jetonomy\Models\Subscription;
use Jetonomy\Models\Tag;
use Jetonomy\Models\UserProfile;
use Jetonomy\Moderation\Moderation_Service;

class Posts_Controller extends Base_Controller {

	protected $rest_base = 'posts';

	/**
	 * Register all REST routes for posts.
	 */
	public function register_routes() {
		$ns = $this->namespace;

		// Collection routes nested under spaces.
		register_rest_route(
			$ns,
			'/spaces/(?P<space_id>\d+)/posts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_items' ),
					'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
					'args'                => array_merge(
						$this->get_collection_params(),
						array(
							'space_id' => array(
								'type'     => 'integer',
								'required' => true,
								'minimum'  => 1,
							),
							// Posts-specific sort enum. Overrides the shared
							// Base_Controller default so `unanswered` (which
							// is a posts-only filter) is advertised here
							// without polluting Bookmarks/Users/Subscriptions
							// list endpoints that inherit the base params.
							'sort'     => array(
								'type'    => 'string',
								'default' => 'latest',
								'enum'    => array( 'latest', 'popular', 'oldest', 'newest', 'unanswered' ),
							),
							// WordPress clients send `orderby`; it was silently
							// ignored. Same values as `sort`, so an unknown one is a 400.
							'orderby'  => array(
								'type'        => 'string',
								'description' => 'Alias of sort; used when sort is not sent.',
								'enum'        => array( 'latest', 'popular', 'oldest', 'newest', 'unanswered' ),
							),
						)
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
					'args'                => $this->get_create_args(),
				),
			)
		);

		// Drafts list for the current user.
		register_rest_route(
			$ns,
			'/posts/drafts',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_drafts' ),
				'permission_callback' => array( REST_Auth::class, 'member_read' ),
			)
		);

		// Single-item routes.
		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
					'args'                => $this->get_update_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
					'args'                => array(
						'force' => array(
							'type'        => 'boolean',
							'default'     => false,
							// jt-terms-ok: REST schema description for API developers.
							'description' => __( 'Delete permanently instead of moving to trash. Space moderators and admins only.', 'jetonomy' ),
						),
					),
				),
			)
		);

		// Action routes.
		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/close',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'close_post' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'closed' => array(
						'type'        => 'boolean',
						// jt-terms-ok: REST schema description for API developers.
						'description' => __( 'Close (true) or reopen (false). Omit to toggle.', 'jetonomy' ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/pin',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'pin_post' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'pinned' => array(
						'type'        => 'boolean',
						// jt-terms-ok: REST schema description for API developers.
						'description' => __( 'Pin (true) or unpin (false). Omit to toggle.', 'jetonomy' ),
					),
				),
			)
		);

		// Topic view beacon. Public on purpose: views are counted from the topic
		// page by a client-side beacon (view.js) so the page response itself
		// stays cookie-free and page-cacheable. A cached page's nonce is stale
		// by design, so a guest's beacon carries none. Abuse is bounded by
		// record_view()'s per-IP, per-topic window, not by auth.
		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/view',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_view' ),
				'permission_callback' => REST_Auth::auth_public_write(),
			)
		);

		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/move',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'move_post' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'target_space_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/merge',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'merge_post' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'target_post_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);

		// Idea roadmap status — only meaningful on `type=ideas` spaces, gated
		// to space moderators. The post-author cannot self-curate their own
		// status; that's the owner's job.
		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/idea-status',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_idea_status' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'idea_status' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Post::valid_idea_statuses(),
					),
				),
			)
		);

		// Link preview — fetch OG metadata for a URL. Public-readable:
		// anonymous visitors to a public post deserve the same rich link
		// preview cards that logged-in members see. The URL being previewed
		// is already visible in the post body, the Preview_Service only
		// scrapes the URL's own OG metadata, and Url_Guard vets the address
		// (the fetch is pinned to it). A per-IP limit bounds abuse; a cached
		// preview never spends it.
		register_rest_route(
			$ns,
			'/link-preview',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'link_preview' ),
				'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
				'args'                => array(
					'url' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
	}

	/**
	 * GET /link-preview?url= — Rich LinkedIn-style preview metadata for a URL.
	 *
	 * Returns the full Preview_Data shape (title/description/image/site_name/
	 * favicon/embed_html/provider…) — the web card and the mobile app consume
	 * the same response.
	 *
	 * @see \Jetonomy\Services\Links\Preview_Service
	 * @see \Jetonomy\Services\Links\Preview_Data
	 */
	public function link_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$url = (string) $request->get_param( 'url' );
		// SSRF guard: core's wp_http_validate_url() covers the IPv4 private ranges but not
		// IPv6 loopback/ULA/link-local, DNS rebinding or redirects. This endpoint is reachable
		// unauthenticated in public mode, so resolve + reject internal addresses
		// before fetching (the fetcher repeats the check on every redirect hop).
		// A URL we will not fetch (no DNS, internal, malformed) answers the same
		// empty preview a failed fetch does: "no preview" is not an error, and a
		// 400 here logged a failed request in every reader's console for a post
		// linking to a dead host. One answer for every refusal keeps it
		// non-enumerating.
		// Each distinct URL costs an outbound fetch, so a visitor cannot make the
		// server crawl at will; over the limit answers like any other refusal.
		// A cached preview costs no fetch, so it never spends the limit, and an
		// over-limit answer is not cached by the client (the blank card must not stick).
		$service = new \Jetonomy\Services\Links\Preview_Service();
		$limited = '' !== $url && ! $service->is_cached( $url ) && ! self::check_rate_limit( 'link_preview', 60 );
		if ( '' === $url || $limited || ! wp_http_validate_url( $url ) || is_wp_error( \Jetonomy\Services\Links\Url_Guard::check_remote_url( $url ) ) ) {
			$preview = \Jetonomy\Services\Links\Preview_Data::empty_for( $url );
		} else {
			$preview = $service->fetch( $url );
		}

		$response = new \WP_REST_Response( $preview->to_array(), 200 );
		// Clients (web + mobile) can layer their own cache; 10-minute
		// Cache-Control keeps repeat renders cheap without blocking refresh.
		$response->header( 'Cache-Control', $limited ? 'no-store' : 'private, max-age=600' );
		return $response;
	}

	/**
	 * GET /posts/drafts — List the current user's draft posts.
	 */
	public function list_drafts( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Paged like every other list: before this, the route returned the first
		// 20 drafts with no way to ask for the rest.
		$pagination = $this->get_pagination( $request );
		$offset     = (int) $pagination['offset'];
		$drafts     = Post::list_drafts_by_user( $user_id, (int) $pagination['limit'], $offset );
		$items      = array_map( array( $this, 'prepare_post' ), $this->enrich_viewer_state( $this->enrich_with_author( $drafts ) ) );

		return $this->paginated_response(
			$items,
			array(
				'total'  => Post::count_drafts_by_user( $user_id ),
				'offset' => $offset,
			)
		);
	}

	/**
	 * GET /spaces/{space_id}/posts — List posts in a space.
	 */
	public function list_items( $request ) {
		$space_id = absint( $request->get_param( 'space_id' ) );

		// Missing and hidden answer alike (404), before the 403 a listed
		// private space may give.
		$space = $this->find_unconcealed_space( $space_id );
		if ( is_wp_error( $space ) ) {
			return $space;
		}
		if ( ! $this->check_permission( 'read', $space_id ) ) {
			return $this->permission_error();
		}

		$user_id       = get_current_user_id();
		$is_privileged = \Jetonomy\Permissions\Permission_Engine::is_space_privileged( $user_id, $space_id );

		$pagination = $this->get_pagination( $request );
		if ( ! isset( $request->get_query_params()['sort'] ) && null !== $request->get_param( 'orderby' ) ) {
			$pagination['sort'] = (string) $request->get_param( 'orderby' );
		}

		// Resolve limit: explicit query-param from client → Space::get_posts_per_page()
		// (space → global → 20). Use raw query params, NOT get_param(), because route
		// schemas auto-fill defaults and would mask the "not provided" case.
		// `per_page` (core's name) counts as asking, as get_pagination() reads it.
		$query     = $request->get_query_params();
		$has_limit = '' !== (string) ( $query['limit'] ?? '' ) || '' !== (string) ( $query['per_page'] ?? '' );
		$limit     = $has_limit ? $pagination['limit'] : Space::get_posts_per_page( $space_id );
		// get_pagination() turned ?page=N into an offset with its default 20;
		// with the space's own page size, page N starts at (N-1) x that size.
		if ( ! $has_limit && empty( $query['after'] ) && empty( $query['offset'] ) ) {
			$pagination['offset'] = jetonomy_page_offset( (int) ( $query['page'] ?? 1 ), $limit );
		}

		$posts = Post::list_by_space_visible(
			$space_id,
			$user_id,
			$is_privileged,
			$pagination['sort'],
			$limit,
			(int) $pagination['offset'],
			(int) $pagination['after']
		);

		// Eager-load all author data in a single batch before preparing items.
		$posts = $this->enrich_with_author( $posts );
		// Eager-load viewer bookmark + vote state in two batched queries (no N+1).
		$posts = $this->enrich_viewer_state( $posts );

		$items = array_map( array( $this, 'prepare_post' ), $posts );

		// `total` drives has_more in paginated_response(), so it must count the
		// SAME population the listing returned. $space->post_count is the
		// denormalized all-published counter — it ignores is_private and blocked
		// authors, so a space with 3 topics of which 2 are invisible to the viewer
		// reported total=3 against 1 returned row and pinned "Load More" on
		// forever. Mirrors templates/views/space.php.
		return $this->paginated_response(
			$items,
			array(
				'total'  => Post::count_by_space_visible( $space_id, $user_id, $is_privileged, $pagination['sort'] ),
				'offset' => (int) $pagination['offset'],
			)
		);
	}

	/**
	 * GET /posts/{id} — Retrieve a single post.
	 */
	public function get_item( $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = Post::find( $id );

		if ( ! $post ) {
			return $this->not_found( 'Post' );
		}

		// Combined space + post-level visibility check. Return 404, not 403, to
		// match the documented can_read_post() contract and the front-end
		// (single-post.php renders "Post not found."): a viewer who cannot read a
		// post should not be able to confirm it exists.
		if ( ! \Jetonomy\Permissions\Permission_Engine::can_read_post( get_current_user_id(), $post ) ) {
			return $this->not_found( 'Post' );
		}

		// No view is counted here. This is an API read (apps, MCP, embeds,
		// refreshes after an edit), and counting it double-counted every topic
		// a client fetched and rendered. POST /posts/{id}/view is the one counter.
		$data = $this->prepare_post( $post );
		// The answer POST /posts/{id}/replies would give, so an app offers the reply field only to a member who can use it.
		$data['viewer_can_reply'] = true === \Jetonomy\Permissions\Content_Gate::check( get_current_user_id(), $post );
		return new WP_REST_Response( $data, 200 );
	}

	/** View beacons one visitor (IP) may send per minute, across all topics. */
	const VIEW_LIMIT_PER_MINUTE = 120;

	/** Seconds one IP's view of one topic is counted once for. */
	const VIEW_WINDOW = 30 * MINUTE_IN_SECONDS;

	/**
	 * POST /posts/{id}/view - count one view of a topic.
	 *
	 * The single view counter. The topic page fires it once per browser session
	 * per topic (sessionStorage, no cookie), so page responses carry no
	 * Set-Cookie and a page-cached hit still counts. The server adds a cheap
	 * per-IP, per-topic window so replaying the request cannot inflate a count.
	 *
	 * No nonce is required. A guest's beacon sends none, because a cached
	 * page's nonce is stale by design; a logged-in member's page is never
	 * page-cached, so view.js sends its fresh nonce and the member is resolved,
	 * which is what lets views of private-space topics count. A topic that is
	 * missing, unpublished, or unreadable by the requester answers the same 404
	 * as GET /posts/{id}, so the route cannot be used to probe for private
	 * topics. The window keys on IP alone, so guests and members count alike.
	 */
	public function record_view( $request ) {
		// One visitor (IP) may send 120 beacons a minute across all topics: the shared
		// per-IP limiter, so a botnet-style loop cannot flood the counter or the cache.
		if ( ! self::check_rate_limit( 'view', self::VIEW_LIMIT_PER_MINUTE ) ) {
			return new \WP_Error( 'jetonomy_rate_limited', __( 'Too many requests. Please slow down.', 'jetonomy' ), array( 'status' => 429 ) );
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = Post::find( $id );

		if ( ! $post || 'publish' !== $post->status || ! \Jetonomy\Permissions\Permission_Engine::can_read_post( get_current_user_id(), $post ) ) {
			return $this->not_found( 'Post' );
		}

		$key = 'jt_view_' . md5( ( \Jetonomy\client_ip() ?: 'unknown' ) . '|' . $id );
		if ( wp_using_ext_object_cache() ) {
			// Atomic: of a concurrent burst exactly one add() wins.
			$first = wp_cache_add( $key, 1, 'jetonomy_views', self::VIEW_WINDOW );
		} else {
			// ponytail: get-then-set can let a few truly concurrent requests
			// through without a persistent object cache; sequential replays
			// are blocked. Good enough for an approximate counter.
			$first = false === get_transient( $key ) && set_transient( $key, 1, self::VIEW_WINDOW );
		}

		if ( $first ) {
			Post::increment_view_count( $id );
		}

		return new WP_REST_Response( array( 'counted' => (bool) $first ), 200 );
	}

	/**
	 * POST /spaces/{space_id}/posts — Create a new post.
	 */
	public function create_item( $request ) {
		return Idempotency::run(
			'post:' . (int) $request->get_param( 'space_id' ), // A key reused for another space is a different create.
			$request,
			fn() => $this->insert_item( $request ),
			function ( int $id ) {
				$post = Post::find( $id );
				return $post ? $this->prepare_post( $post ) : null;
			}
		);
	}

	/**
	 * Create the topic; create_item() wraps this in the idempotency key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	private function insert_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$space_id = absint( $request->get_param( 'space_id' ) );

		// A hidden space's id answers like a missing one; a listed space the
		// member may not post in gets the gate's 403 below.
		$space = $this->find_unconcealed_space( $space_id );
		if ( is_wp_error( $space ) ) {
			return $space;
		}

		// Restrictions, archived/locked space and the create_posts permission:
		// the one gate every post writer (REST, abilities, WP-CLI) runs.
		$gate = \Jetonomy\Permissions\Content_Gate::check_post( $user_id, $space_id );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		// Rate limit check.
		$profile = UserProfile::find_or_create( $user_id );
		$trust   = (int) ( $profile->trust_level ?? 0 );
		if ( ! \Jetonomy\Permissions\Rate_Limiter::check( $user_id, 'create_posts', $trust ) ) {
			// Rate_Limiter::message() names the allowance and the real wait.
			// A bare "Rate limit exceeded. Please try again later." would not tell a member
			// whether "later" means a minute or a day.
			return \Jetonomy\Permissions\Rate_Limiter::error( $user_id, 'create_posts', $trust );
		}

		// CAPTCHA verification (skipped for trust level 2+ users and admins).
		$captcha_token  = sanitize_text_field( (string) $request->get_param( 'captcha_token' ) );
		$captcha_result = \Jetonomy\Captcha\Captcha_Manager::verify_or_skip(
			$user_id,
			$captcha_token,
			\Jetonomy\client_ip()
		);
		if ( false === $captcha_result ) {
			return $this->validation_error( __( 'Security check failed. Please refresh the page and try again.', 'jetonomy' ) );
		}

		$title       = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$title_error = Post::title_length_error( $title );
		if ( $title_error ) {
			return $title_error;
		}
		$content = jetonomy_sanitize_editor_content( (string) $request->get_param( 'content' ) );
		if ( jetonomy_content_is_blank( $content ) ) {
			return $this->validation_error( __( 'Post content is required.', 'jetonomy' ) );
		}

		// Feed spaces are short-form: the composer omits the title field, so a
		// missing title is expected. Derive one from the body so breadcrumbs,
		// notifications, search results, emails, and OG previews still have a
		// headline, instead of forcing the member to write one for a status
		// update. Every other space type still requires a real title.
		if ( empty( $title ) ) {
			if ( 'feed' === ( $space->type ?? '' ) ) {
				// First paragraph only - stripping the whole body ran
				// paragraphs together in the headline and slug.
				$derived = jetonomy_first_paragraph_text( $content );
				$title   = '' !== $derived
					? trim( (string) mb_substr( $derived, 0, 60 ) )
					: __( 'Status update', 'jetonomy' );
			} else {
				return $this->validation_error( __( 'Post title is required.', 'jetonomy' ) );
			}
		}

		// The post type always follows the space, the same as the website's form.
		// A client-sent type is ignored: the column only stores topic, question,
		// idea and status, and a type that does not match the space mislabels it.
		$type = \Jetonomy\compose_post_type( (string) ( $space->type ?? 'forum' ) );

		$content_plain = jetonomy_content_to_plain( $content );

		// Slug generation: title is required (validated above), so slugify
		// it. If sanitize_title yields nothing (e.g. emoji-only title), fall
		// back to a randomised stub so the INSERT never violates the
		// NOT NULL slug column.
		$slug_seed = sanitize_title( $title );
		if ( '' === $slug_seed ) {
			$slug_seed = 'post-' . wp_generate_password( 6, false, false );
		}
		$slug = $this->unique_post_slug( $slug_seed );

		// Akismet spam check — skip for site admins and space admins/moderators.
		// They cannot meaningfully spam their own community and false positives
		// (flagging legitimate staff replies) erode trust in the admin workflow.
		$akismet_spam = false;
		if ( ! $this->author_bypasses_spam_check( $user_id, $space_id ) ) {
			$ip           = \Jetonomy\client_ip();
			$user         = get_userdata( $user_id );
			$akismet_spam = \Jetonomy\Moderation\Akismet::check_spam(
				$content,
				$user->display_name ?? '',
				$user->user_email ?? '',
				$ip
			);
		}

		$is_private = ! empty( $request->get_param( 'is_private' ) ) ? 1 : 0;

		// Validate prefix against space settings.
		$prefix = sanitize_text_field( (string) $request->get_param( 'prefix' ) );
		if ( ! empty( $prefix ) ) {
			$space_settings   = Space::get_settings( $space_id );
			$allowed_prefixes = ! empty( $space_settings['prefixes'] ) ? array_column( $space_settings['prefixes'], 'name' ) : array();
			if ( ! in_array( $prefix, $allowed_prefixes, true ) ) {
				$prefix = '';
			}
		}

		$post_data = array(
			'space_id'      => $space_id,
			'author_id'     => $user_id,
			'title'         => $title,
			'slug'          => $slug,
			'content'       => $content,
			'content_plain' => $content_plain,
			'type'          => $type,
			'is_private'    => $is_private,
		);

		// Carry the client-requested flag into the create data. Free only
		// plumbs it through (see requested_anonymity()) — Pro validates/enforces it via the
		// `jetonomy_before_create_post` filter.
		$post_data['is_anonymous'] = $this->requested_anonymity( $request );

		if ( ! empty( $prefix ) ) {
			$post_data['prefix'] = $prefix;
		}

		if ( $akismet_spam ) {
			$post_data['status'] = 'spam';
		}

		// Handle draft status — must run before moderation so a draft isn't overridden to 'pending'.
		$requested_status = sanitize_text_field( (string) $request->get_param( 'status' ) );
		if ( 'draft' === $requested_status && ! isset( $post_data['status'] ) ) {
			$post_data['status'] = 'draft';
		}

		// Handle published_at for scheduling (draft) and backdating (publish).
		// Backdating is gated to users with manage_options — seed/import workflows.
		$raw_published_at = $request->get_param( 'published_at' );
		if ( null !== $raw_published_at && '' !== $raw_published_at ) {
			$backdate = $this->sanitize_backdate( $raw_published_at );
			if ( is_wp_error( $backdate ) ) {
				return $backdate;
			}
			if ( null !== $backdate ) {
				$is_publishing = 'draft' !== ( $post_data['status'] ?? 'publish' );
				if ( $is_publishing && ! current_user_can( 'manage_options' ) ) {
					return $this->permission_error();
				}
				if ( ! $is_publishing ) {
					$schedule_error = $this->validate_schedule( (string) $raw_published_at, $backdate );
					if ( $schedule_error ) {
						return $schedule_error;
					}
					// A second click on the composer (or a retried request)
					// must not queue a second copy that goes live beside the
					// first. Same author, space, title and instant is never
					// two intended topics.
					$existing = Post::find_scheduled_duplicate( $user_id, $space_id, $title, $backdate );
					if ( $existing ) {
						return new WP_Error(
							'jetonomy_duplicate_scheduled',
							__( 'You already scheduled this for the same time. Find it in your profile under Drafts.', 'jetonomy' ),
							array(
								'status'  => 409,
								'post_id' => (int) $existing->id,
							)
						);
					}
				}
				$post_data['published_at'] = $backdate;
				if ( $is_publishing ) {
					// For backdated publishes, sync the sort/display columns so listings order correctly.
					$post_data['created_at']    = $backdate;
					$post_data['updated_at']    = $backdate;
					$post_data['last_reply_at'] = $backdate;
				}
			}
		}

		// Content rules + require_approval; drafts are screened when published.
		$screened = Moderation_Service::screen_new_content( 'post', $post_data, $space_id, $user_id );
		if ( is_wp_error( $screened ) ) {
			return $screened;
		}
		$post_data['status'] = $screened['status'];

		$post_id = Post::create( $post_data );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! $post_id ) {
			return new WP_Error(
				'jetonomy_create_failed',
				__( 'Failed to create post.', 'jetonomy' ),
				array( 'status' => 500 )
			);
		}

		if ( $screened['flag'] ) {
			Moderation_Service::auto_flag( 'post', (int) $post_id );
		}

		// Fire action for Activity_Tracker, Notifier, and other listeners.
		// Skip for draft posts — they are not visible yet.
		if ( 'draft' !== $post_data['status'] ) {
			do_action( 'jetonomy_after_create_post', $post_id, $space_id, $request );
		} else {
			/**
			 * Fires when a topic is saved as a draft (or scheduled), with the create request.
			 *
			 * The create hook above is deliberately skipped for a draft (no
			 * notifications, activity or mentions for something nobody can see),
			 * but the request also carries data that belongs to the draft itself:
			 * a poll, custom-field values, attachments. Persist those here, with
			 * NO public side effect. Publishing later fires
			 * jetonomy_after_create_post with a null request, so a listener that
			 * persists here must not rely on that second call.
			 *
			 * @since 2.2.0
			 *
			 * @param int             $post_id  The draft's id.
			 * @param int             $space_id The space id.
			 * @param \WP_REST_Request $request  The create request.
			 */
			do_action( 'jetonomy_draft_saved', $post_id, $space_id, $request );
		}

		// Note: UserProfile::increment_post_count is handled inside Post::create() for published
		// posts. The call below is intentionally removed to prevent double-counting.

		// Increment rate limit counter.
		\Jetonomy\Permissions\Rate_Limiter::increment( $user_id, 'create_posts' );

		// Auto-subscribe the author — only for published/pending posts, not drafts.
		if ( 'draft' !== $post_data['status'] ) {
			Subscription::subscribe( $user_id, 'post', $post_id );
		}

		// Attach tags if provided.
		$tags = $request->get_param( 'tags' );
		if ( ! empty( $tags ) && is_array( $tags ) ) {
			foreach ( $tags as $tag_name ) {
				$tag_name = sanitize_text_field( (string) $tag_name );
				if ( ! empty( $tag_name ) ) {
					$tag_id = Tag::find_or_create( $tag_name );
					if ( $tag_id ) {
						Tag::attach_to_post( $post_id, $tag_id );
					}
				}
			}
		}

		// @mentions are notified by the create-hook listener (Mentions::notify_for),
		// only once the post is published - including later, on approval.
		$post = Post::find( $post_id );

		return new WP_REST_Response( $this->prepare_post( $post ), 201 );
	}

	/**
	 * PATCH /posts/{id} — Update a post.
	 */
	public function update_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = $this->find_unconcealed_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$space_id  = (int) $post->space_id;
		$is_author = (int) $post->author_id === $user_id;

		// Must be author with edit_own_posts or moderator/admin with edit_others_posts.
		$can_edit = ( $is_author && $this->check_permission( 'edit_own_posts', $space_id ) )
			|| $this->check_permission( 'edit_others_posts', $space_id );

		if ( ! $can_edit ) {
			return $this->permission_error();
		}

		// Trashed content is restored or purged, not edited in place.
		if ( 'trash' === ( $post->status ?? '' ) ) {
			return $this->already_trashed_error();
		}

		$conflict = $this->edit_conflict( $request, $post, Post::EDIT_FIELDS, 'topic' );
		if ( $conflict ) {
			return $conflict;
		}

		// Publish-now: an author (or moderator) can publish their own draft
		// immediately instead of waiting for the scheduled cron run. This is the
		// only status transition exposed through update, and it runs the exact
		// same path as a scheduled publish (Post::publish_draft -> counts +
		// jetonomy_after_create_post). Edits and publishing are separate calls:
		// the drafts UI sends status=publish alone.
		if ( 'publish' === $request->get_param( 'status' ) && 'draft' === ( $post->status ?? '' ) ) {
			if ( ! Post::publish_draft( $id ) ) {
				return $this->validation_error( __( 'Could not publish this draft.', 'jetonomy' ) );
			}
			return new WP_REST_Response( $this->prepare_post( Post::find( $id ) ), 200 );
		}

		$update_data = array();

		if ( null !== $request->get_param( 'title' ) ) {
			$update_data['title'] = sanitize_text_field( $request->get_param( 'title' ) );
			$title_error          = Post::title_update_error( $update_data['title'] );
			if ( $title_error ) {
				return $title_error;
			}
		}

		if ( null !== $request->get_param( 'content' ) ) {
			$content = jetonomy_sanitize_editor_content( (string) $request->get_param( 'content' ) );
			if ( jetonomy_content_is_blank( $content ) ) {
				return $this->validation_error( __( 'Post content is required.', 'jetonomy' ) );
			}
			$update_data['content']       = $content;
			$update_data['content_plain'] = jetonomy_content_to_plain( $content );
		}

		if ( null !== $request->get_param( 'is_private' ) ) {
			$update_data['is_private'] = ! empty( $request->get_param( 'is_private' ) ) ? 1 : 0;
		}

		if ( null !== $request->get_param( 'prefix' ) ) {
			$prefix_val = sanitize_text_field( (string) $request->get_param( 'prefix' ) );
			if ( '' === $prefix_val ) {
				// Explicitly clear prefix.
				$update_data['prefix'] = null;
			} else {
				$space_settings   = Space::get_settings( $space_id );
				$allowed_prefixes = ! empty( $space_settings['prefixes'] ) ? array_column( $space_settings['prefixes'], 'name' ) : array();
				if ( in_array( $prefix_val, $allowed_prefixes, true ) ) {
					$update_data['prefix'] = $prefix_val;
				}
			}
		}

		$raw_published_at = $request->get_param( 'published_at' );
		if ( 'draft' === ( $post->status ?? '' ) ) {
			// On a draft, published_at is its schedule, and whoever may edit the
			// draft may move or cancel it ('' = cancel, back to a plain draft).
			// Post::update() re-arms the publish job either way.
			if ( '' === $raw_published_at ) {
				$update_data['published_at'] = null;
			} elseif ( null !== $raw_published_at ) {
				$schedule = $this->sanitize_backdate( $raw_published_at );
				if ( is_wp_error( $schedule ) ) {
					return $schedule;
				}
				$schedule_error = $this->validate_schedule( (string) $raw_published_at, (string) $schedule );
				if ( $schedule_error ) {
					return $schedule_error;
				}
				$update_data['published_at'] = $schedule;
			}
		} elseif ( null !== $raw_published_at && '' !== $raw_published_at ) {
			// Backdate a live post: rewrites its date. Gated to manage_options.
			if ( ! current_user_can( 'manage_options' ) ) {
				return $this->permission_error();
			}
			$backdate = $this->sanitize_backdate( $raw_published_at );
			if ( is_wp_error( $backdate ) ) {
				return $backdate;
			}
			if ( null !== $backdate ) {
				$update_data['published_at']  = $backdate;
				$update_data['created_at']    = $backdate;
				$update_data['last_reply_at'] = $backdate;
			}
		}

		/**
		 * Filters whether an extension has data to persist for this update even
		 * though no core post column changed.
		 *
		 * Without this seam a PATCH carrying only extension-owned data - Pro's
		 * `custom_fields` being the case that surfaced it - was rejected with
		 * "No fields provided for update." before `jetonomy_after_update_post`
		 * could fire, so the value was never saved and the only workaround was
		 * to send a title you did not want to change.
		 *
		 * Free deliberately does not learn what `custom_fields` is: an extension
		 * declares its own interest here, so this holds for any future
		 * extension-owned field without another change in core.
		 *
		 * @since 1.9.5
		 * @param bool            $has_data Whether an extension will persist something.
		 * @param WP_REST_Request $request  The update request.
		 * @param int             $id       Post ID.
		 */
		$has_extension_data = (bool) apply_filters( 'jetonomy_post_update_has_extension_data', false, $request, $id );

		if ( empty( $update_data ) && ! $has_extension_data ) {
			return $this->validation_error( __( 'No fields provided for update.', 'jetonomy' ) );
		}

		// Advanced Moderation: check updated content.
		$check_data = array_intersect_key( $update_data, array_flip( array( 'title', 'content' ) ) );
		\Jetonomy\Moderation\Moderation_Service::reset_hold_reason();
		$moderation_action = apply_filters( 'jetonomy_check_content', null, $check_data, $space_id, $user_id );
		if ( 'block' === $moderation_action ) {
			return $this->validation_error( sprintf( /* translators: %s: the singular Topic or Reply label, lowercase. */ __( 'Your %s was blocked by our content policy.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ) );
		}
		// Enforce hold/spam on EDIT too (mirrors the create path). Without this a
		// user could publish clean then edit spam/held content in — only 'block'
		// was handled before. 'flag' is filed after the update (need $id).
		if ( 'hold' === $moderation_action ) {
			$update_data['status'] = 'pending';
		}
		if ( 'spam' === $moderation_action ) {
			$update_data['status'] = 'spam';
		}

		// Only stamp an "edited" audit trail when the user actually edited content.
		// Pure backdates (published_at/created_at/last_reply_at only) shouldn't appear edited.
		$content_fields = array_intersect_key( $update_data, array_flip( array( 'title', 'content', 'content_plain', 'is_private', 'prefix' ) ) );
		if ( ! empty( $content_fields ) ) {
			// Create a revision before updating.
			Revision::create(
				array(
					'object_type' => 'post',
					'object_id'   => $id,
					'author_id'   => $user_id,
					'content'     => $post->content ?? '',
					'title'       => $post->title ?? '',
				)
			);

			$update_data['edited_at'] = current_time( 'mysql', true );
			$update_data['edited_by'] = $user_id;
		}

		// May be empty when the request carries only extension-owned data; the
		// hooks below still have to fire so the extension can persist it.
		if ( ! empty( $update_data ) ) {
			$written = Post::update( $id, $update_data );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}

		// Auto-flag on edit when a rule asked to flag (mirrors the create path):
		// the edit stays published but surfaces in the moderation queue.
		if ( 'flag' === $moderation_action ) {
			Moderation_Service::auto_flag( 'post', (int) $id );
		}

		// Post::update() announced the edit; an extension-only request wrote no topic column, so announce it here.
		if ( empty( $update_data ) ) {
			do_action( 'jetonomy_post_updated', $id, $space_id, $user_id );
		}

		$updated = Post::find( $id );

		/**
		 * Fires after a post is updated. Receives the updated post object plus
		 * a context array (space_id, user_id, request). Listener-friendly variant
		 * of `jetonomy_post_updated` for extensions that need the full object.
		 *
		 * @since 1.4.1
		 * @param object          $updated Post object.
		 * @param array{space_id:int,user_id:int,request:WP_REST_Request} $context Context.
		 */
		do_action(
			'jetonomy_after_update_post',
			$updated,
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
				'request'  => $request,
			)
		);

		return new WP_REST_Response( $this->prepare_post( $updated ), 200 );
	}

	/**
	 * Validate a schedule time for a draft.
	 *
	 * The raw value must carry a time of day: a date alone would be read as
	 * midnight, so "today, no time picked" would go live at the next run. The
	 * normalized UTC value must be in the future, compared against the UTC
	 * clock it is stored in (sanitize_backdate() already read a naive value
	 * in the site timezone).
	 *
	 * @param string $raw Raw published_at from the request.
	 * @param string $utc Normalized UTC 'Y-m-d H:i:s' from sanitize_backdate().
	 * @return WP_Error|null Error to return, or null when the schedule is valid.
	 */
	private function validate_schedule( string $raw, string $utc ): ?WP_Error {
		if ( ! preg_match( '/\d{1,2}:\d{2}/', $raw ) ) {
			return new WP_Error(
				'jetonomy_schedule_time_required',
				__( 'Choose a time as well as a date to schedule this.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}
		if ( strtotime( $utc . ' UTC' ) <= time() ) {
			return new WP_Error(
				'jetonomy_schedule_in_past',
				__( 'The scheduled time has already passed. Choose a time in the future, or publish now.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}
		return null;
	}

	/**
	 * DELETE /posts/{id} — Soft-delete (trash) a post.
	 *
	 * `?force=true` deletes it permanently instead, through Post::delete()
	 * (replies and everything hanging off the topic go with it). Same
	 * convention as core's wp/v2 routes. Moderator-only: an author can trash
	 * their own topic but not destroy it, so a moderator can always review or
	 * restore what was removed. Restoring is POST
	 * /spaces/{space_id}/moderation/approve/post/{id}.
	 */
	public function delete_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = $this->find_unconcealed_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$space_id  = (int) $post->space_id;
		$is_author = (int) $post->author_id === $user_id;

		$can_delete = ( $is_author && $this->check_permission( 'delete_own_posts', $space_id ) )
			|| $this->check_permission( 'delete_others_posts', $space_id );

		if ( ! $can_delete ) {
			return $this->permission_error();
		}

		if ( rest_sanitize_boolean( $request->get_param( 'force' ) ) ) {
			if ( ! $this->check_permission( 'delete_others_posts', $space_id ) ) {
				return $this->permission_error();
			}
			$result = Post::delete( $id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( true !== $result ) {
				return new WP_Error( 'jetonomy_delete_failed', __( 'The post could not be deleted.', 'jetonomy' ), array( 'status' => 500 ) );
			}
			return new WP_REST_Response(
				array(
					'deleted'   => true,
					'permanent' => true,
					'id'        => $id,
				),
				200
			);
		}

		if ( 'trash' === ( $post->status ?? '' ) ) {
			return $this->already_trashed_error();
		}

		// Post::update() detects the publish→trash transition and decrements
		// space/user counters atomically — no manual pre-decrement needed.
		// Someone else's post is a moderator removal: run it through the
		// moderation choke point (already authorised above) so its open reports
		// resolve and the author's "post removed" reputation applies.
		if ( $is_author ) {
			Post::update( $id, array( 'status' => 'trash' ) );
		} else {
			Moderation_Service::system_set_object_status( 'post', $id, 'trash', $user_id );
		}

		/**
		 * Fires after a post is deleted through the REST API.
		 *
		 * @since 1.0.0
		 *
		 * @param int $post_id  Deleted post ID.
		 * @param int $space_id Space ID.
		 * @param int $user_id  Acting user ID.
		 */
		do_action( 'jetonomy_post_deleted', $id, $space_id, $user_id );

		// jetonomy_after_delete_post now fires from the model, so every
		// delete path carries the contract, not just this one. Firing it
		// here as well would double-fire for REST callers.

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * POST /posts/{id}/close — Close a post to prevent new replies.
	 */
	public function close_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = $this->find_unconcealed_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! $this->check_permission( 'close_posts', (int) $post->space_id ) ) {
			return $this->permission_error();
		}

		// `closed` sets the state the moderator saw on the button, so a second
		// moderator or a retried request cannot reopen a topic someone just
		// closed. Without it the route toggles, as it always has for API clients.
		$new_value = null !== $request->get_param( 'closed' ) ? (int) (bool) $request->get_param( 'closed' ) : ( $post->is_closed ? 0 : 1 );
		Post::update( $id, array( 'is_closed' => $new_value ) );

		$updated = Post::find( $id );

		return new WP_REST_Response( $this->prepare_post( $updated ), 200 );
	}

	/**
	 * POST /posts/{id}/idea-status — Set the roadmap status for an idea.
	 *
	 * Only valid on `type=ideas` spaces. Other space types get 400 so a
	 * moderator with API access can't accidentally pollute non-Ideas posts
	 * with a status field that means nothing for those types.
	 */
	public function set_idea_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = $this->find_unconcealed_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$space = \Jetonomy\Models\Space::find( (int) $post->space_id );
		if ( ! $space || 'ideas' !== ( $space->type ?? '' ) ) {
			return new \WP_Error(
				'jetonomy_not_ideas_space',
				sprintf( /* translators: %s: the plural Space label, lowercase. */ __( 'Roadmap status only applies to Ideas %s.', 'jetonomy' ), \Jetonomy\space_label( true, true ) ),
				array( 'status' => 400 )
			);
		}

		if ( ! $this->check_permission( 'close_posts', (int) $post->space_id ) ) {
			return $this->permission_error();
		}

		$status          = sanitize_key( (string) $request->get_param( 'idea_status' ) );
		$previous_status = (string) ( $post->idea_status ?? '' );
		// `set_idea_status` is the canonical write site — it fires
		// `jetonomy_idea_status_changed` itself so the seeder / CLI /
		// abilities paths emit the same event without coupling each
		// caller to do_action.
		if ( ! Post::set_idea_status( $id, $status, (int) $user_id ) ) {
			return $this->validation_error( __( 'Invalid roadmap status.', 'jetonomy' ) );
		}

		// The author's roadmap reputation is awarded / revoked by
		// Activity_Tracker on jetonomy_idea_status_changed, so the CLI, the
		// Abilities API and the seeder follow the same rule as REST.

		$updated = Post::find( $id );
		return new WP_REST_Response( $this->prepare_post( $updated ), 200 );
	}

	/**
	 * POST /posts/{id}/pin — Pin (sticky) a post.
	 */
	public function pin_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = $this->find_unconcealed_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! $this->check_permission( 'pin_posts', (int) $post->space_id ) ) {
			return $this->permission_error();
		}

		// `pinned` sets the state the button showed (see close_post); omitted, it toggles.
		$new_value = null !== $request->get_param( 'pinned' ) ? (int) (bool) $request->get_param( 'pinned' ) : ( $post->is_sticky ? 0 : 1 );

		// Pinning a trashed or unpublished topic is refused; unpinning stays open.
		if ( 1 === $new_value ) {
			$live = \Jetonomy\Permissions\Content_Gate::target_is_live( 'post', $id );
			if ( is_wp_error( $live ) ) {
				return $live;
			}
		}

		// Cap the number of pinned topics per space so the top of a space
		// stays scarce. Default 3, filterable per space. Only checked when
		// pinning (not when unpinning), and a post already counted toward the
		// cap can always be unpinned.
		if ( 1 === $new_value ) {
			/**
			 * Filters how many posts can be pinned in one space.
			 *
			 * @since 1.4.4
			 *
			 * @param int $max      Maximum pinned posts. Default 3.
			 * @param int $space_id Space ID.
			 * @return int Maximum pinned posts.
			 */
			$max = (int) apply_filters( 'jetonomy_max_space_pins', 3, (int) $post->space_id );
			if ( $max > 0 && Post::count_sticky_in_space( (int) $post->space_id ) >= $max ) {
				return new WP_Error(
					'jetonomy_pin_limit',
					sprintf(
						/* translators: 1: maximum number of pinned topics allowed per space, 2: the topic label (singular or plural to match the number), lowercase, 3: the singular space label, lowercase. */
						__( 'You can pin up to %1$d %2$s per %3$s. Unpin one first.', 'jetonomy' ),
						$max,
						\Jetonomy\jetonomy_label( 'topic', $max > 1, true ),
						\Jetonomy\space_label( false, true )
					),
					array( 'status' => 400 )
				);
			}
		}

		Post::update( $id, array( 'is_sticky' => $new_value ) );

		$updated = Post::find( $id );

		return new WP_REST_Response( $this->prepare_post( $updated ), 200 );
	}

	/**
	 * POST /posts/{id}/move — Move a post to a different space.
	 */
	public function move_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id   = absint( $request->get_param( 'id' ) );
		$post = $this->find_unconcealed_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$source_space_id = (int) $post->space_id;
		$target_space_id = absint( $request->get_param( 'target_space_id' ) );

		if ( ! $target_space_id ) {
			return $this->validation_error( __( 'A valid target_space_id is required.', 'jetonomy' ) );
		}

		if ( $source_space_id === $target_space_id ) {
			return $this->validation_error( sprintf( /* translators: 1: the singular Topic label, 2: the singular Space label, lowercase. */ __( '%1$s is already in the target %2$s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ), \Jetonomy\space_label( false, true ) ) );
		}

		$target_space = $this->find_unconcealed_space( $target_space_id, 'Target space' );
		if ( is_wp_error( $target_space ) ) {
			return $target_space;
		}

		// Require move_posts permission in both source and target spaces.
		if ( ! $this->check_permission( 'move_posts', $source_space_id ) ) {
			return $this->permission_error();
		}

		if ( ! $this->check_permission( 'move_posts', $target_space_id ) ) {
			return $this->permission_error();
		}

		// Move the post. Post::update() moves the published-topic count with it.
		Post::update( $id, array( 'space_id' => $target_space_id ) );

		$updated = Post::find( $id );

		return new WP_REST_Response( $this->prepare_post( $updated ), 200 );
	}

	/**
	 * POST /posts/{id}/merge — Merge this post into another.
	 */
	public function merge_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$source_id = absint( $request->get_param( 'id' ) );
		$source    = $this->find_unconcealed_post( $source_id );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$target_id = absint( $request->get_param( 'target_post_id' ) );
		$target    = $this->find_unconcealed_post( $target_id, 'Target post' );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		if ( $source_id === $target_id ) {
			return $this->validation_error( __( 'Cannot merge a post with itself.', 'jetonomy' ) );
		}

		// Require moderator permission in both spaces.
		if ( ! $this->check_permission( 'move_posts', (int) $source->space_id ) ) {
			return $this->permission_error();
		}

		if ( ! $this->check_permission( 'move_posts', (int) $target->space_id ) ) {
			return $this->permission_error();
		}

		$success = Post::merge_into( $source_id, $target_id );
		if ( is_wp_error( $success ) ) {
			return $success;
		}

		if ( ! $success ) {
			return new WP_Error(
				'jetonomy_merge_failed',
				sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Failed to merge %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ),
				array( 'status' => 500 )
			);
		}

		$updated = Post::find( $target_id );

		return new WP_REST_Response( $this->prepare_post( $updated ), 200 );
	}


	/**
	 * Generate a unique post slug by appending a numeric suffix if needed.
	 */
	private function unique_post_slug( string $base_slug ): string {
		$slug    = $base_slug;
		$counter = 1;

		while ( Post::find_by_slug( $slug ) ) {
			$slug = $base_slug . '-' . $counter;
			++$counter;
		}

		return $slug;
	}

	/**
	 * Args for create_item.
	 */
	private function get_create_args(): array {
		return array(
			Idempotency::PARAM => Idempotency::arg(),
			// Title is optional at the REST layer; the handler still
			// requires it for non-Feed spaces and derives it from content
			// for Feed spaces. Marking it `required: true` here would
			// short-circuit the body-derived title path before reaching
			// the handler.
			'title'            => array(
				'type'     => 'string',
				'required' => false,
			),
			'content'          => array(
				'type'     => 'string',
				'required' => true,
			),
			'tags'             => array(
				'type'     => 'array',
				'required' => false,
				'items'    => array( 'type' => 'string' ),
			),
			'prefix'           => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'is_private'       => array(
				'type'     => 'boolean',
				'required' => false,
				'default'  => false,
			),
			'is_anonymous'     => array(
				'type'              => 'boolean',
				'required'          => false,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'status'           => array(
				'type'     => 'string',
				'required' => false,
				'enum'     => array( 'publish', 'draft' ),
				'default'  => 'publish',
			),
			'published_at'     => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
			// Pro's File Attachments extension reads this via $request->get_param() (see
			// link_on_create_post() in jetonomy-pro/includes/extensions/attachments/
			// class-extension.php); declaring it makes it discoverable from the route schema.
			// Must stay a CSV STRING: Pro's link_pending() does explode(',', $csv).
			'attachment_ids'   => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Args for update_item (all optional).
	 */
	private function get_update_args(): array {
		return array(
			'title'        => array(
				'type'     => 'string',
				'required' => false,
			),
			'content'      => array(
				'type'     => 'string',
				'required' => false,
			),
			'edit_token'   => array(
				'type'        => 'string',
				'required'    => false,
				'description' => 'The edit_token this topic had when the edit form loaded. A save after someone else changed it is refused with 409 jetonomy_edit_conflict.',
			),
			'is_private'   => array(
				'type'     => 'boolean',
				'required' => false,
			),
			'prefix'       => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'published_at' => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'status'       => array(
				'type'        => 'string',
				'required'    => false,
				'enum'        => array( 'publish' ),
				'description' => 'Publish a draft now. Only "publish" is accepted, and only when the post is currently a draft.',
			),
		);
	}
}
