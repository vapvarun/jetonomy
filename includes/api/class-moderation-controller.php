<?php
/**
 * Moderation REST API controller.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Jetonomy\API\REST_Auth;
use Jetonomy\Models\Flag;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Moderation\Moderation_Service;
use Jetonomy\Models\Restriction;
use Jetonomy\Models\Space;
use Jetonomy\Models\UserProfile;
use function Jetonomy\table;

class Moderation_Controller extends Base_Controller {

	protected $rest_base = 'moderation';

	/**
	 * Register REST routes for moderation.
	 */
	public function register_routes() {
		$ns = $this->namespace;

		// GET moderation queue. Accepts `status=pending|spam|all` (default: pending)
		// so moderators can see the spam bucket without opening wp-admin.
		register_rest_route(
			$ns,
			'/moderation/queue',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_queue' ),
				'permission_callback' => array( $this, 'require_moderate' ),
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'required' => false,
						'default'  => 'pending',
						// No sanitize_callback: a custom one replaces rest_parse_request_arg(), so the enum would never be checked.
						'enum'     => array( 'pending', 'spam', 'all' ),
					),
					'type'   => array(
						'type'     => 'string',
						'required' => false,
						// No sanitize_callback: a custom one replaces rest_parse_request_arg(), so the enum would never be checked.
						'enum'     => array( 'post', 'reply' ),
					),
				),
			)
		);

		// Approve a post or reply.
		register_rest_route(
			$ns,
			'/moderation/approve/(?P<type>post|reply)/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'approve' ),
				'permission_callback' => REST_Auth::auth_mutation( 'jetonomy_moderate' ),
				'args'                => self::expected_status_arg(),
			)
		);

		// Mark a post or reply as spam.
		register_rest_route(
			$ns,
			'/moderation/spam/(?P<type>post|reply)/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'mark_spam' ),
				'permission_callback' => REST_Auth::auth_mutation( 'jetonomy_moderate' ),
				'args'                => self::expected_status_arg(),
			)
		);

		// Create a flag report (requires jetonomy_flag, not moderate).
		// Silenced-user gate runs inside the handler — REST_Auth covers
		// login + nonce + cap, the silenced check needs to read a Restriction
		// row that is too business-rule heavy to live in the auth helper.
		register_rest_route(
			$ns,
			'/flags',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_flag' ),
				// Whether this member may report here is the engine's answer, in
				// Moderation_Service::check_flag(), so the route and the Report
				// buttons cannot disagree.
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'object_type' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'post', 'reply', 'user' ),
					),
					'object_id'   => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'reason'      => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'spam', 'offensive', 'off_topic', 'harassment', 'other' ),
					),
					'description' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);

		// List flags, optionally filtered by status.
		register_rest_route(
			$ns,
			'/moderation/flags',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_flags' ),
				'permission_callback' => array( $this, 'require_moderate' ),
				'args'                => array(
					// Was undeclared, so the route ALWAYS returned pending flags and
					// any "resolved" / "all" filter a client offered was dead UI.
					// Statuses are the ones Flag actually writes: a new flag is
					// 'pending'; resolving it sets 'valid' or 'dismissed'.
					'status' => array(
						'type'    => 'string',
						'default' => 'pending',
						'enum'    => array( 'pending', 'valid', 'dismissed', 'all' ),
					),
				),
			)
		);

		// Trash content.
		register_rest_route(
			$ns,
			'/moderation/trash/(?P<type>post|reply)/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'trash_content' ),
				'permission_callback' => REST_Auth::auth_mutation( 'jetonomy_moderate' ),
				'args'                => self::expected_status_arg(),
			)
		);

		// Resolve flag.
		register_rest_route(
			$ns,
			'/moderation/flags/(?P<id>\d+)/resolve',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resolve_flag' ),
				'permission_callback' => REST_Auth::auth_mutation( 'jetonomy_moderate' ),
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'valid', 'dismissed' ),
					),
				),
			)
		);

		// Bulk moderation action — REST parity with the wp-admin AJAX handler
		// `wp_ajax_jetonomy_bulk_content_action` (1.4.1 A4). The AJAX handler
		// stays in place for the wp-admin Content page; this endpoint exposes
		// the same operation to frontend custom-mod tooling that talks REST.
		register_rest_route(
			$ns,
			'/moderation/bulk',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk_action' ),
				'permission_callback' => REST_Auth::auth_mutation( 'jetonomy_moderate' ),
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'required' => true,
						// No sanitize_callback: a custom one replaces rest_parse_request_arg(), so the enum would never be checked.
						'enum'     => array( 'approve', 'spam', 'trash' ),
					),
					'items'  => array(
						'type'     => 'array',
						'required' => true,
					),
				),
			)
		);

		// Per-post flag inspection (1.4.1 A5). Mods looking at a specific post
		// shouldn't have to filter the global flags list to see what was
		// reported on that post — this returns an empty array (200), never 404,
		// when a post has no flags.
		register_rest_route(
			$ns,
			'/posts/(?P<id>\d+)/flags',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_post_flags' ),
				'permission_callback' => array( $this, 'require_moderate' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);

		// Ban user — REST_Auth handles login + cookie nonce only. The cap
		// matrix here is too contextual for the helper: global bans + silences
		// require jetonomy_moderate / manage_options, but space_ban also accepts
		// the per-space admin role from the supplied body `space_id`. The
		// detailed gate runs inside ban_user() once the request body has been
		// parsed; REST_Auth still blocks anonymous + un-nonced requests at the
		// route layer so unauthenticated callers never reach the handler.
		register_rest_route(
			$ns,
			'/moderation/ban',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'ban_user' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					// Required for every type except ip_ban, which blocks an address on its own.
					'user_id'    => array( 'type' => 'integer' ),
					'type'       => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'global_ban', 'space_ban', 'silence', 'ip_ban' ),
					),
					// Required when type is ip_ban: the address to block.
					'ip'         => array( 'type' => 'string' ),
					'reason'     => array( 'type' => 'string' ),
					'space_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'expires_at' => array( 'type' => 'string' ),
				),
			)
		);

		// Unban user.
		register_rest_route(
			$ns,
			'/moderation/ban/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'unban_user' ),
				// Space admins (and opted-in space moderators) lift their own space bans; lift_error() decides.
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
			)
		);

		// List active restrictions (the moderator ban-management surface). This is
		// a SECOND endpoint on the same /moderation/ban path — register_rest_route
		// with override=false appends it to the POST endpoint above rather than
		// clobbering it, so GET (list) and POST (ban) coexist on one route.
		register_rest_route(
			$ns,
			'/moderation/ban',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_bans' ),
				'permission_callback' => array( $this, 'require_moderate' ),
				'args'                => array(
					'type'     => array(
						'type' => 'string',
						'enum' => array( 'global_ban', 'space_ban', 'silence', 'ip_ban' ),
					),
					'user_id'  => array( 'type' => 'integer' ),
					'space_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'limit'    => array( 'type' => 'integer' ),
					'offset'   => array( 'type' => 'integer' ),
				),
			)
		);
	}

	/**
	 * Permission callback: requires jetonomy_moderate capability. A guest is
	 * told to sign in (401), a signed-in member is refused (403).
	 */
	public function require_moderate(): bool|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( ! current_user_can( 'jetonomy_moderate' ) ) {
			return $this->permission_error();
		}
		return REST_Auth::community_forbidden( $user_id ) ?? true;
	}

	/**
	 * The optional `from` argument of a single-item moderation action: the
	 * status the moderator's card showed. A queue card sends it, so a stale
	 * Reject on an item another moderator already approved answers 409
	 * instead of trashing published content.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function expected_status_arg(): array {
		return array(
			'from' => array(
				'type'        => 'string',
				'required'    => false,
				'enum'        => array( 'pending', 'publish', 'spam', 'trash', 'draft' ),
				'description' => 'Status the item had when the moderator saw it. When it has changed since, the action is refused with 409 jetonomy_already_handled.',
			),
		);
	}

	/**
	 * GET /moderation/queue — Fetch pending posts, replies, and flag count.
	 */
	public function get_queue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$status_filter = (string) $request->get_param( 'status' );
		$type_filter   = (string) $request->get_param( 'type' );

		// Map the status filter to the set of moderation statuses. Data access
		// goes through the Post/Reply models (shared with the wp-admin queue) —
		// no raw SQL here — and is paginated so a 100k-item queue never loads
		// the whole set into memory. Served by the status_created index.
		$statuses = 'all' === $status_filter || '' === $status_filter
			? array( 'pending', 'spam' )
			: array( $status_filter );

		$pagination = $this->get_pagination( $request );
		$want_posts = '' === $type_filter || 'post' === $type_filter;
		$want_reply = '' === $type_filter || 'reply' === $type_filter;

		// Site moderators see every space they can read; private and hidden
		// spaces they are not in stay out of the rows AND the totals.
		$scope       = \Jetonomy\Moderation\Moderation_Permissions::staff_scope( get_current_user_id() );
		$post_total  = $want_posts ? Post::count_by_status( $statuses, $scope ) : 0;
		$reply_total = $want_reply ? Reply::count_by_status( $statuses, $scope ) : 0;
		$total       = $post_total + $reply_total;

		// Fetch a bounded window from each table, tag the object type, merge and
		// sort by created_at DESC, then trim to the page size. Over-fetching each
		// side by (offset + limit) is what lets a single interleaved page be
		// assembled correctly; both slices are still index-served and bounded.
		$window = $pagination['offset'] + $pagination['limit'];

		$posts = $want_posts ? Post::list_by_status( $statuses, $window, 0, $scope ) : array();
		foreach ( $posts as $row ) {
			$row->object_type = 'post';
		}
		$replies = $want_reply ? Reply::list_by_status( $statuses, $window, 0, $scope ) : array();
		foreach ( $replies as $row ) {
			$row->object_type = 'reply';
		}

		$merged = array_merge( $posts, $replies );
		usort(
			$merged,
			static function ( $a, $b ) {
				return strcmp( (string) $b->created_at, (string) $a->created_at );
			}
		);
		$page = array_slice( $merged, $pagination['offset'], $pagination['limit'] );

		// Open report count per row. Replies have no flag_count column (only
		// jt_posts keeps that counter), so a reported reply showed no badge.
		// One grouped query for the page, the same count for posts and replies.
		$reports = Flag::pending_summary(
			array_map(
				static fn( $row ) => (object) array(
					'object_type' => $row->object_type,
					'object_id'   => (int) $row->id,
				),
				$page
			)
		);
		foreach ( $page as $row ) {
			$row->flag_count = $reports[ $row->object_type . ':' . (int) $row->id ]['count'] ?? 0;
		}

		// Why each item was held (Jetonomy Pro's AI review), one lookup per kind for the page; '' when nothing knows.
		$notes = array();
		foreach ( array( 'post', 'reply' ) as $kind ) {
			$ids            = array_map( static fn( $row ) => (int) $row->id, array_filter( $page, static fn( $row ) => $kind === $row->object_type ) );
			$notes[ $kind ] = Moderation_Service::held_notes( $kind, $ids );
		}
		foreach ( $page as $row ) {
			$row->held_note = $notes[ $row->object_type ][ (int) $row->id ] ?? '';
		}

		// Name the author. The raw rows carry only author_id, so every client was
		// rendering "post by unknown" — a moderation queue that cannot tell you who
		// wrote the thing you are about to approve, spam or trash is close to
		// useless, and the decision often turns on exactly that. Batch-loaded via
		// the shared helper: one query for the page, never a get_userdata() per row.
		foreach ( $page as $row ) {
			// The raw row goes out as-is, so a masked anonymous author loses the id too, and enrichment then loads no one.
			if ( ! empty( $row->is_anonymous ) && isset( $row->author_id ) && 0 === \Jetonomy\Author::for_display( (int) $row->author_id, $row )['id'] ) {
				// Any other column that holds the author's id names them as well (their own edit, their own last reply).
				foreach ( array( 'edited_by', 'last_reply_by' ) as $col ) {
					if ( isset( $row->$col ) && (int) $row->$col === (int) $row->author_id ) {
						$row->$col = 0;
					}
				}
				$row->author_id = 0;
			}
		}
		$page = $this->enrich_with_author( $page );

		$response = $this->paginated_response(
			$page,
			array(
				'total'  => $total,
				'offset' => $pagination['offset'],
			)
		);
		$response->header( 'X-Jetonomy-Pending-Flags', (string) Flag::count_pending( \Jetonomy\Moderation\Moderation_Permissions::unreadable_space_ids( get_current_user_id() ) ) );

		return $response;
	}

	/**
	 * POST /moderation/approve/{type}/{id} — Approve a pending post or reply.
	 */
	public function approve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$type = $request->get_param( 'type' );
		$id   = absint( $request->get_param( 'id' ) );

		$result = $this->approve_item( $type, $id, (string) $request->get_param( 'from' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'approved'    => true,
				'object_type' => $type,
				'id'          => $id,
			),
			200
		);
	}

	/**
	 * POST /moderation/spam/{type}/{id} — Mark a post or reply as spam.
	 *
	 * Applies a -20 reputation penalty to the author.
	 */
	public function mark_spam( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$type = $request->get_param( 'type' );
		$id   = absint( $request->get_param( 'id' ) );

		$result = $this->spam_item( $type, $id, (string) $request->get_param( 'from' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'marked_spam' => true,
				'object_type' => $type,
				'id'          => $id,
			),
			200
		);
	}

	/**
	 * POST /flags — Create a flag report.
	 *
	 * REST_Auth covers login + nonce + the `jetonomy_flag` cap; the business
	 * rules (restriction, readable target, self, duplicate, note length) and
	 * the side effects are Moderation_Service::create_flag(), shared with the
	 * abilities API and WP-CLI.
	 */
	public function create_flag( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();

		$object_type = sanitize_text_field( (string) $request->get_param( 'object_type' ) );
		$object_id   = absint( $request->get_param( 'object_id' ) );
		$reason      = sanitize_text_field( (string) $request->get_param( 'reason' ) );
		$description = sanitize_textarea_field( (string) ( $request->get_param( 'description' ) ?? '' ) );

		$flag_id = Moderation_Service::create_flag( $user_id, $object_type, $object_id, $reason, $description, array( 'request' => $request ) );
		if ( is_wp_error( $flag_id ) ) {
			return $flag_id;
		}

		return new WP_REST_Response(
			array(
				'created' => true,
				'id'      => $flag_id,
			),
			201
		);
	}

	/**
	 * GET /moderation/flags — List all pending flags.
	 */
	public function list_flags( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$pagination = $this->get_pagination( $request );
		$limit      = (int) $pagination['limit'];
		$offset     = (int) $pagination['offset'];
		$status     = (string) ( $request->get_param( 'status' ) ?: 'pending' );

		// Private and hidden spaces the caller cannot read stay out (rows and total).
		$skip  = \Jetonomy\Moderation\Moderation_Permissions::unreadable_space_ids( get_current_user_id() );
		$flags = 'all' === $status
			? Flag::list_all( $limit, $offset, $skip )
			: Flag::list_by_status( $status, $limit, $offset, $skip );

		// Shared with the per-space queue — see Base_Controller::enrich_flag_actors().
		// Both queues share it, so neither shows "Reported by unknown".
		$flags = $this->enrich_flag_actors( $flags );

		// Count for the SAME status we listed, or has_more lies on every filter
		// other than 'pending'.
		$total = Flag::count_by_status( $status, $skip );

		return $this->paginated_response(
			$flags,
			array(
				'total'  => $total,
				'offset' => $offset,
			)
		);
	}

	/**
	 * POST /moderation/trash/{type}/{id} — Trash (soft-delete) a post or reply.
	 */
	public function trash_content( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$type = $request->get_param( 'type' );
		$id   = absint( $request->get_param( 'id' ) );

		$result = $this->trash_item( $type, $id, (string) $request->get_param( 'from' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'trashed'     => true,
				'object_type' => $type,
				'id'          => $id,
			),
			200
		);
	}

	/**
	 * POST /moderation/bulk — Apply approve/spam/trash across many items in one call (1.4.1 A4).
	 *
	 * REST parity with the wp-admin AJAX path `wp_ajax_jetonomy_bulk_content_action`.
	 * Each item is dispatched through the same per-item helper used by the single-item
	 * routes so any side effect (reputation penalty, `jetonomy_content_moderated`
	 * action, future notify-reporter logic) fires identically.
	 *
	 * Response is always 200 with a per-item `results` array; individual item
	 * failures are reported in the row's `status` field rather than aborting
	 * the whole batch (a moderator approving 50 comments shouldn't lose progress
	 * because one row was already deleted by another mod).
	 */
	public function bulk_action( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$action = sanitize_key( (string) $request->get_param( 'action' ) );
		$items  = $request->get_param( 'items' );

		if ( ! is_array( $items ) || empty( $items ) ) {
			return $this->validation_error( __( 'items must be a non-empty array.', 'jetonomy' ) );
		}

		if ( ! in_array( $action, array( 'approve', 'spam', 'trash' ), true ) ) {
			return $this->validation_error( __( 'Invalid action; expected approve, spam, or trash.', 'jetonomy' ) );
		}

		$results = array();
		foreach ( $items as $item ) {
			// Tolerate both array and stdClass payloads (REST decodes JSON to assoc arrays
			// by default, but PHP arg passing through internal callers can yield objects).
			$type = '';
			$id   = 0;
			if ( is_array( $item ) ) {
				$type = isset( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : '';
				$id   = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			} elseif ( is_object( $item ) ) {
				$type = isset( $item->type ) ? sanitize_key( (string) $item->type ) : '';
				$id   = isset( $item->id ) ? absint( $item->id ) : 0;
			}

			if ( ! in_array( $type, array( 'post', 'reply' ), true ) || $id <= 0 ) {
				$results[] = array(
					'type'   => $type,
					'id'     => $id,
					'status' => 'invalid_item',
				);
				continue;
			}

			$result = match ( $action ) {
				'approve' => $this->approve_item( $type, $id ),
				'spam'    => $this->spam_item( $type, $id ),
				'trash'   => $this->trash_item( $type, $id ),
			};

			if ( is_wp_error( $result ) ) {
				$results[] = array(
					'type'   => $type,
					'id'     => $id,
					'status' => $result->get_error_code() ?: 'error',
				);
			} else {
				$results[] = array(
					'type'   => $type,
					'id'     => $id,
					'status' => 'ok',
				);
			}
		}

		return new WP_REST_Response(
			array(
				'action'  => $action,
				'results' => $results,
			),
			200
		);
	}

	/**
	 * GET /posts/{id}/flags — List all flags filed against a single post (1.4.1 A5).
	 *
	 * Mod-only inspection view. Returns `[]` (200) — never 404 — when the post
	 * has no flags, because the resource (the post) exists and the relationship
	 * "this post's flags" is simply empty.
	 */
	public function get_post_flags( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = absint( $request->get_param( 'id' ) );

		if ( $post_id <= 0 ) {
			return $this->validation_error( __( 'Invalid post id.', 'jetonomy' ) );
		}

		$post = \Jetonomy\Models\Post::find( $post_id );
		// A topic in a space the caller cannot read answers exactly like a missing one.
		if ( ! $post || in_array( (int) $post->space_id, \Jetonomy\Moderation\Moderation_Permissions::unreadable_space_ids( get_current_user_id() ), true ) ) {
			return $this->not_found( 'Post' );
		}

		$flags = Flag::find_for_post( $post_id );

		return new WP_REST_Response( $flags, 200 );
	}

	/**
	 * POST /moderation/flags/{id}/resolve — Resolve a flag as valid or dismissed.
	 *
	 * Delegates to Moderation_Service::resolve_flag — the single owner of the
	 * resolution contract (content trash on valid, related-flag clearing,
	 * reporter reputation award, jetonomy_flag_resolved hook), so flags resolved through
	 * the global REST surface get the same side effects as the admin-AJAX, CLI, and
	 * space-moderation surfaces.
	 */
	public function resolve_flag( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = absint( $request->get_param( 'id' ) );
		$status = sanitize_text_field( (string) $request->get_param( 'status' ) );

		// The service answers a missing report and one the caller may not act on alike (404).
		$resolved = Moderation_Service::resolve_flag( get_current_user_id(), $id, $status );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		return new WP_REST_Response(
			array(
				'resolved' => true,
				'id'       => $id,
				'status'   => $status,
			),
			200
		);
	}

	/**
	 * POST /moderation/ban — Issue a ban, space ban, silence, or IP ban.
	 *
	 * The route only requires a signed-in member; the cap matrix runs here.
	 * Global bans, silences and IP bans need `jetonomy_moderate` or
	 * `manage_options`. A `space_ban` also accepts whoever may ban from that
	 * space through its roster (Permission_Engine::can_space_ban: the space
	 * admin, or a space moderator when the owner allows it, since 2.1.0).
	 */
	public function ban_user( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id    = absint( $request->get_param( 'user_id' ) );
		$type       = sanitize_text_field( (string) $request->get_param( 'type' ) );
		$reason     = $request->get_param( 'reason' ) ? sanitize_textarea_field( (string) $request->get_param( 'reason' ) ) : null;
		$space_id   = $request->get_param( 'space_id' ) ? absint( $request->get_param( 'space_id' ) ) : null;
		$expires_at = $request->get_param( 'expires_at' ) ? sanitize_text_field( (string) $request->get_param( 'expires_at' ) ) : null;

		// Who may ISSUE this type (the same rule WP-CLI asks).
		$actor_id = get_current_user_id();
		$refused  = \Jetonomy\Moderation\Moderation_Permissions::issue_error( $actor_id, $type, $space_id );
		if ( $refused ) {
			return $refused;
		}

		// An IP ban stands alone: no member is named or stored, so the
		// member-target rules below do not apply (validate_ip_ban() keeps it
		// administrator-only and refuses the actor's own address).
		if ( 'ip_ban' === $type ) {
			$ip = Restriction::validate_ip_ban( (string) $request->get_param( 'ip' ), $actor_id );
			if ( is_wp_error( $ip ) ) {
				return $ip;
			}
			return $this->issue_restriction( 0, $type, null, $ip, $expires_at, $ip );
		}

		if ( ! get_userdata( $user_id ) ) {
			return $this->not_found( 'User' );
		}

		// Who may be TARGETED: one rule for every entry point and for lifting
		// (Restriction::actor_may_restrict): not yourself, not an administrator,
		// a moderator only by an administrator, and a space moderator only a
		// member or viewer of their space who is not its author.
		$allowed = Restriction::actor_may_restrict( $user_id, $actor_id, 'space_ban' === $type ? $space_id : null );
		if ( is_wp_error( $allowed ) ) {
			if ( 'jetonomy_cannot_ban_peer_moderator' === $allowed->get_error_code() ) {
				// The REST code this route has always answered with.
				return new WP_Error( 'jetonomy_cannot_ban_moderator', __( 'Only an administrator can restrict a moderator.', 'jetonomy' ), array( 'status' => 403 ) );
			}
			return $allowed;
		}
		// Stricter than the model over REST: not even an administrator restricts another administrator here.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return new WP_Error( 'jetonomy_cannot_ban_admin', __( 'Administrators cannot be restricted.', 'jetonomy' ), array( 'status' => 403 ) );
		}

		return $this->issue_restriction( $user_id, $type, $space_id, $reason, $expires_at, null );
	}

	/**
	 * Store a restriction ban_user() has cleared and answer 201.
	 *
	 * @param int         $user_id    Member (0 for an IP ban).
	 * @param string      $type       Restriction type.
	 * @param int|null    $space_id   Space for a space ban.
	 * @param string|null $reason     Reason, or the address for an IP ban.
	 * @param string|null $expires_at Expiry or null.
	 * @param string|null $ip         The banned address (IP ban only).
	 */
	private function issue_restriction( int $user_id, string $type, ?int $space_id, ?string $reason, ?string $expires_at, ?string $ip ): WP_REST_Response|WP_Error {
		$duplicate = Restriction::validate_not_duplicate( $user_id, $type, $space_id );
		if ( is_wp_error( $duplicate ) ) {
			return $duplicate;
		}

		$restriction_id = Restriction::ban(
			$user_id,
			$type,
			get_current_user_id(),
			$space_id,
			$reason,
			$expires_at
		);

		if ( ! $restriction_id ) {
			return new WP_Error(
				'jetonomy_ban_failed',
				__( 'Failed to issue restriction.', 'jetonomy' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response(
			array(
				'banned'         => true,
				'restriction_id' => $restriction_id,
				'user_id'        => $user_id,
				'type'           => $type,
				'ip'             => $ip,
			),
			201
		);
	}

	/**
	 * DELETE /moderation/ban/{id} — Lift a restriction by its ID.
	 */
	public function unban_user( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = absint( $request->get_param( 'id' ) );

		$restriction = Restriction::find( $id );
		if ( ! $restriction ) {
			return $this->not_found( 'Restriction' );
		}

		$refused = \Jetonomy\Moderation\Moderation_Permissions::lift_error( get_current_user_id(), $restriction );
		if ( $refused ) {
			return $refused;
		}

		$removed = Restriction::remove_ban( $id );

		if ( ! $removed ) {
			return new WP_Error(
				'jetonomy_unban_failed',
				__( 'Failed to remove restriction.', 'jetonomy' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response(
			array(
				'removed' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * GET /moderation/ban — list active member restrictions for the moderator
	 * ban-management surface (the app's "Banned members" screen).
	 *
	 * Gated on jetonomy_moderate (require_moderate). Paginated + filterable by
	 * type / user_id / space_id. Each row is enriched with the banned member,
	 * the issuing moderator, and the space (for space bans), plus UTC-ISO
	 * timestamps so the app formats expiry/issued time in the site timezone.
	 */
	public function list_bans( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$pagination = $this->get_pagination( $request );

		$filters = array(
			'limit'  => $pagination['limit'],
			'offset' => $pagination['offset'],
		);

		$type = (string) $request->get_param( 'type' );
		if ( '' !== $type ) {
			$filters['type'] = $type;
		}
		$user_id = absint( $request->get_param( 'user_id' ) );
		if ( $user_id ) {
			$filters['user_id'] = $user_id;
		}
		$space_id = $request->get_param( 'space_id' ) ? absint( $request->get_param( 'space_id' ) ) : null;
		if ( $space_id ) {
			$filters['space_id'] = $space_id;
		}

		$rows  = Restriction::list_active( $filters );
		$total = Restriction::count_active( $filters );

		// Batch-load banned members AND issuing moderators in one query, plus the
		// spaces referenced by space bans — no per-row get_userdata()/Space::find().
		$user_ids  = array();
		$space_ids = array();
		foreach ( $rows as $row ) {
			$user_ids[] = (int) $row->user_id;
			if ( (int) $row->issued_by ) {
				$user_ids[] = (int) $row->issued_by;
			}
			if ( $row->space_id ) {
				$space_ids[] = (int) $row->space_id;
			}
		}
		$users  = $this->batch_load_users( array_values( array_unique( array_filter( $user_ids ) ) ) );
		$spaces = array();
		foreach ( array_unique( array_filter( $space_ids ) ) as $sid ) {
			$space = Space::find( (int) $sid );
			if ( $space ) {
				$spaces[ (int) $sid ] = $space;
			}
		}

		$items = array();
		foreach ( $rows as $row ) {
			$uid    = (int) $row->user_id;
			$banned = $users[ $uid ] ?? null;
			$issuer = isset( $users[ (int) $row->issued_by ] ) ? $users[ (int) $row->issued_by ] : null;
			$space  = ( $row->space_id && isset( $spaces[ (int) $row->space_id ] ) ) ? $spaces[ (int) $row->space_id ] : null;

			$items[] = array(
				'id'             => (int) $row->id,
				'user_id'        => $uid,
				// An IP ban belongs to no member (user_id 0), so it has no user rather than a "Deleted account" one.
				'user'           => $uid ? array(
					'id'           => $uid,
					'display_name' => $banned ? $banned->display_name : __( 'Deleted account', 'jetonomy' ),
					'user_login'   => $banned ? $banned->user_login : '',
					'avatar_url'   => $banned ? \Jetonomy\Avatar::display_url( $uid, 64 ) : '',
				) : null,
				'type'           => (string) $row->type,
				'space_id'       => $row->space_id ? (int) $row->space_id : null,
				'space_title'    => $space ? $space->title : null,
				// An IP ban blocks an address, not this member: the address is in `reason`, so it is
				// returned as `ip` and the ban carries no reason of its own.
				'ip'             => 'ip_ban' === $row->type ? (string) $row->reason : null,
				'reason'         => null !== $row->reason && 'ip_ban' !== $row->type ? (string) $row->reason : null,
				'issued_by'      => (int) $row->issued_by,
				'issuer_name'    => $issuer ? \Jetonomy\user_display_name( $issuer ) : ( (int) $row->issued_by ? __( 'Deleted account', 'jetonomy' ) : __( 'System', 'jetonomy' ) ),
				'expires_at'     => $row->expires_at ?: null,
				'expires_at_gmt' => \Jetonomy\to_iso8601_z( $row->expires_at ?? null ),
				'created_at'     => $row->created_at,
				'created_at_gmt' => \Jetonomy\to_iso8601_z( $row->created_at ?? null ),
			);
		}

		return $this->paginated_response(
			$items,
			array(
				'total'  => $total,
				'offset' => $pagination['offset'],
			)
		);
	}

	/**
	 * Approve a single post or reply (shared by single-item POST and bulk REST routes).
	 *
	 * Delegates to the Moderation_Service choke-point, which owns the status
	 * write, pending-flag resolution, reputation, and the canonical
	 * `jetonomy_content_moderated` ('approve') action — so REST, admin AJAX,
	 * abilities, and space-mod all behave identically. Idempotent.
	 *
	 * @param string $type 'post' or 'reply'.
	 * @param int    $id   Row ID.
	 * @param string $from Status the moderator saw, or ''.
	 * @return bool|WP_Error True on success, WP_Error if the row is missing.
	 */
	private function approve_item( string $type, int $id, string $from = '' ): bool|WP_Error {
		return Moderation_Service::set_object_status( get_current_user_id(), $type, $id, 'approve', $from );
	}

	/**
	 * Mark a single post or reply as spam (shared by single-item POST and bulk REST routes).
	 *
	 * Delegates to the Moderation_Service choke-point (status write, flag
	 * resolution, author reputation penalty, and the `jetonomy_content_moderated`
	 * 'spam' action).
	 *
	 * @param string $type 'post' or 'reply'.
	 * @param int    $id   Row ID.
	 * @param string $from Status the moderator saw, or ''.
	 * @return bool|WP_Error True on success, WP_Error if the row is missing.
	 */
	private function spam_item( string $type, int $id, string $from = '' ): bool|WP_Error {
		return Moderation_Service::set_object_status( get_current_user_id(), $type, $id, 'spam', $from );
	}

	/**
	 * Soft-delete a single post or reply (shared by single-item POST and bulk REST routes).
	 *
	 * Delegates to the Moderation_Service choke-point (status write, flag
	 * resolution, and the `jetonomy_content_moderated` 'trash' action).
	 *
	 * @param string $type 'post' or 'reply'.
	 * @param int    $id   Row ID.
	 * @param string $from Status the moderator saw, or ''.
	 * @return bool|WP_Error True on success, WP_Error if the row is missing.
	 */
	private function trash_item( string $type, int $id, string $from = '' ): bool|WP_Error {
		return Moderation_Service::set_object_status( get_current_user_id(), $type, $id, 'trash', $from );
	}
}
