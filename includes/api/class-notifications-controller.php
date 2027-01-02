<?php
/**
 * Notifications REST API controller.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Jetonomy\API\REST_Auth;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;

class Notifications_Controller extends Base_Controller {

	protected $rest_base = 'notifications';

	/**
	 * Register all REST routes for notifications.
	 */
	public function register_routes() {
		$ns = $this->namespace;

		// Collection.
		register_rest_route(
			$ns,
			'/notifications',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_items' ),
				'permission_callback' => array( REST_Auth::class, 'member_read' ),
				'args'                => array_merge(
					$this->get_collection_params(),
					array(
						'since' => $this->since_param( __( 'Only notifications created at or after this UTC time (ISO-8601, as in created_at_gmt), newest first. Combines with filter.', 'jetonomy' ) ),
					)
				),
			)
		);

		// Unread count — registered before the (?P<id>\d+) route so it wins.
		register_rest_route(
			$ns,
			'/notifications/unread-count',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'unread_count' ),
				'permission_callback' => array( REST_Auth::class, 'member_read' ),
			)
		);

		// Mark all read.
		register_rest_route(
			$ns,
			'/notifications/mark-all-read',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'mark_all_read' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
			)
		);

		// Bulk action — mark read / delete a set of notifications in one round-trip.
		register_rest_route(
			$ns,
			'/notifications/bulk',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk_action' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'action' => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => array( 'mark_read', 'delete' ),
					),
					'ids'    => array(
						'required' => true,
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
					),
				),
			)
		);

		// Single notification PATCH (mark read) + DELETE (dismiss).
		// Ownership checks live inside the callbacks since they depend on the
		// row's user_id field, not a static cap.
		register_rest_route(
			$ns,
			'/notifications/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'mark_read' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_notification' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				),
			)
		);
	}

	/**
	 * GET /notifications — List notifications for the current user.
	 *
	 * Accepts `?filter=all|unread|mentions|replies|votes|badges`. Uses the
	 * target-enriched list method so every row already carries the post /
	 * space / reply slugs it needs — no per-row lookups required for url
	 * resolution. Filter slugs that don't match a known bucket collapse to
	 * `all` so the endpoint never 400s on a malformed query.
	 */
	public function list_items( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$pagination = $this->get_pagination( $request );
		$limit      = (int) $pagination['limit'];
		$offset     = (int) $pagination['offset'];
		$filter     = self::sanitize_filter( (string) $request->get_param( 'filter' ) );
		$since      = (string) $this->normalize_datetime( $request->get_param( 'since' ) );

		$notifications = Notification::list_for_user_with_targets( $user_id, $limit, $offset, $filter, $since );
		$total         = Notification::count_for_user( $user_id, $filter, $since );

		// Resolve every reply's page in one batch before building the rows.
		// Each reply deep link needs the page its reply renders on, and resolving
		// that per row cost a lookup + a COUNT apiece — measured at 20 queries for
		// 8 reply notifications, so a full bell paid dozens of round-trips for
		// nothing. The topic view never had this problem because it already knows
		// which page it drew; a notification list has to ask. Ask once.
		$this->prime_reply_pages( $notifications );

		// Batch-warm the actor users before the per-row serializer runs —
		// prepare_notification() does get_userdata + avatar + profile-url per
		// row, which costs ~3 cold queries x 20 rows on every bell fetch,
		// and the bell fires on every web page view. Built from the
		// ALREADY-MASKED actor id (anonymous rows contribute 0, which
		// batch_load_users drops) so the batch never warms caches for
		// identities this response deliberately hides.
		$this->batch_load_users(
			array_filter(
				array_map(
					static fn( $n ) => Notification::shown_actor( $n ),
					$notifications
				)
			)
		);

		$items = array_map( array( $this, 'prepare_notification' ), $notifications );

		return $this->paginated_response(
			$items,
			array(
				'total'  => $total,
				'offset' => $offset,
				'filter' => $filter,
			)
		);
	}

	/**
	 * DELETE /notifications/{id} — Dismiss a single notification.
	 *
	 * Ownership is enforced via Notification::delete_for_user(): the row must
	 * match BOTH the id and the current user. A forged id from another user
	 * silently affects zero rows — the response still 200s with deleted=0 so
	 * the client can detect the no-op and refresh. `counts` carries the fresh
	 * filter-tab counts for the notifications page.
	 */
	public function delete_notification( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id      = absint( $request->get_param( 'id' ) );
		$deleted = Notification::delete_for_user( $user_id, array( $id ) );

		return new WP_REST_Response(
			array(
				'success' => true,
				'deleted' => $deleted,
				'counts'  => Notification::counts_by_filter( $user_id ),
			),
			200
		);
	}

	/**
	 * POST /notifications/bulk — Run an action over a set of notifications.
	 *
	 * Body: `{ action: 'mark_read'|'delete', ids: [int, ...] }`.
	 *
	 * Both actions enforce ownership inside the model (WHERE user_id = %d) so
	 * a forged id list can never affect another user's rows. The response
	 * returns the number of rows actually changed, plus the fresh filter-tab
	 * counts (Notification::counts_by_filter), so the client can update the
	 * tab and unread counters without a follow-up GET.
	 */
	public function bulk_action( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$action = (string) $request->get_param( 'action' );
		$ids    = (array) $request->get_param( 'ids' );

		if ( empty( $ids ) ) {
			return new WP_Error( 'jetonomy_invalid_ids', __( 'No notifications selected.', 'jetonomy' ), array( 'status' => 400 ) );
		}

		if ( 'delete' === $action ) {
			$affected = Notification::delete_for_user( $user_id, $ids );
		} else {
			$affected = Notification::mark_read_for_user( $user_id, $ids );
		}

		return new WP_REST_Response(
			array(
				'success'  => true,
				'action'   => $action,
				'affected' => $affected,
				'counts'   => Notification::counts_by_filter( $user_id ),
			),
			200
		);
	}

	/**
	 * Sanitize an incoming filter slug against the canonical set.
	 *
	 * Kept in sync with Notification::filter_where() so the controller and the
	 * model agree on the same vocabulary.
	 *
	 * @param string $filter Raw input from the query string.
	 * @return string A known filter slug, or `all` for unknown input.
	 */
	private static function sanitize_filter( string $filter ): string {
		$allowed = array( 'all', 'unread', 'mentions', 'replies', 'votes', 'badges' );
		return in_array( $filter, $allowed, true ) ? $filter : 'all';
	}

	/**
	 * PATCH /notifications/{id} — Mark a single notification as read.
	 */
	public function mark_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id           = absint( $request->get_param( 'id' ) );
		$notification = Notification::find( $id );

		// Someone else's notification answers exactly like a missing one, so the
		// response never confirms that an id exists.
		if ( ! $notification || (int) $notification->user_id !== $user_id ) {
			return $this->not_found( 'Notification' );
		}

		Notification::mark_read( $id );

		$updated = Notification::find( $id );

		return new WP_REST_Response( $this->prepare_notification( $updated ), 200 );
	}

	/**
	 * POST /notifications/mark-all-read — Mark all notifications read for the current user.
	 */
	public function mark_all_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		Notification::mark_all_read( $user_id );

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * GET /notifications/unread-count — Return the unread notification count.
	 *
	 * Per-user data: never shared-cacheable. Core already sends no-cache, private
	 * on every logged-in REST call, so the route adds no header of its own.
	 */
	public function unread_count( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$count = Notification::unread_count( $user_id );

		return new WP_REST_Response( array( 'count' => $count ), 200 );
	}

	/**
	 * Batch-resolve the reply pages this response is about to link to.
	 *
	 * @param object[] $notifications Rows from list_for_user_with_targets().
	 */
	private function prime_reply_pages( array $notifications ): void {
		$reply_ids = array();
		foreach ( $notifications as $notification ) {
			if ( 'reply' === ( $notification->object_type ?? '' ) && ! empty( $notification->object_id ) ) {
				$reply_ids[] = (int) $notification->object_id;
			}
		}
		if ( $reply_ids ) {
			\Jetonomy\Models\Reply::prime_pages( $reply_ids, \Jetonomy\replies_per_page() );
		}
	}

	/**
	 * Format a notification row for API output.
	 */
	private function prepare_notification( ?object $notification ): array {
		if ( ! $notification ) {
			return array();
		}

		// actor_anonymous is the source of truth for masking — persisted on the
		// row at creation time from the reply/post's is_anonymous flag
		// (Notifier::create_and_maybe_email / Mentions::notify). Gating
		// get_userdata()/avatar/profile-url on it here (rather than trusting
		// the already-masked $message text) stops the real author's identity
		// leaking through this enriched actor_* payload.
		$is_actor_anonymous = ! empty( $notification->actor_anonymous );
		$actor_id           = Notification::shown_actor( $notification );
		$actor              = $actor_id ? get_userdata( $actor_id ) : null;

		$object_type = $notification->object_type ?? '';
		$object_id   = $notification->object_id ? (int) $notification->object_id : 0;

		$data = array(
			'id'             => (int) $notification->id,
			'user_id'        => (int) $notification->user_id,
			'type'           => $notification->type ?? '',
			'object_type'    => $object_type ?: null,
			'object_id'      => $object_id ?: null,
			'actor_id'       => $actor_id ?: null,
			'is_read'        => (bool) ( $notification->is_read ?? false ),
			'created_at'     => $notification->created_at ?? null,
			// Additive UTC ISO-8601 (`Z`) instant for app clients; column is already UTC.
			'created_at_gmt' => \Jetonomy\to_iso8601_z( $notification->created_at ?? null ),
			// Enriched actor data (for app clients + JS rendering)
			// Rebuilt in the reader's language; a row loaded through a list is already composed (compose() is idempotent).
			'message'        => \Jetonomy\Notifications\Message_Composer::compose( $notification ),
			'actor_name'     => $is_actor_anonymous ? __( 'Anonymous', 'jetonomy' ) : ( $actor ? \Jetonomy\user_display_name( $actor ) : ( in_array( $notification->type ?? '', Notification::SOMEONE_TYPES, true ) ? __( 'Someone', 'jetonomy' ) : __( 'System', 'jetonomy' ) ) ),
			'actor_avatar'   => $actor ? \Jetonomy\Avatar::display_url( $actor_id, 64 ) : '',
			'actor_login'    => $actor ? \Jetonomy\user_handle( $actor ) : '',
			'time_ago'       => $notification->created_at ? \Jetonomy\time_ago( (string) $notification->created_at ) : '',
			'profile_url'    => $actor_id ? \Jetonomy\get_profile_url( $actor_id ) : '',
			'object_url'     => $this->resolve_notification_url( $notification, $object_type, $object_id ),
		);

		/**
		 * Filter the REST response data for a single notification.
		 *
		 * @param array  $data         Prepared response data.
		 * @param object $notification Raw notification row object.
		 * @param null   $request      WP_REST_Request (null in non-request contexts).
		 */
		$data = apply_filters( 'jetonomy_rest_prepare_notification', $data, $notification, null );

		return $data;
	}

	/**
	 * Resolve URL for a notification, handling special types like badge.
	 *
	 * Prefers pre-joined slug columns (`post_slug`, `space_slug`, `reply_id`,
	 * `reply_post_slug`, `reply_space_slug`) when the row was loaded through
	 * Notification::list_for_user_with_targets(), and falls back to per-row
	 * model lookups for callers that loaded the row another way (e.g.
	 * mark_read which uses Notification::find).
	 */
	private function resolve_notification_url( object $notification, string $object_type, int $object_id ): string {
		if ( 'badge' === $object_type ) {
			$user = get_userdata( (int) $notification->user_id );
			if ( $user ) {
				// #jt-badges anchor = the profile badges section (Pro custom-badges).
				// Mirrors templates/views/notifications.php so the web page and the
				// REST/app dropdown resolve badge notifications identically.
				return \Jetonomy\get_profile_action_url( 'badges', (int) $user->ID );
			}
			return '';
		}

		// A join request is not a link to the space — it's a link to the queue
		// where the recipient can approve or reject it, which differs by who
		// they are. Same resolver the email and the /notifications/ page use;
		// this path had no case for the type at all, so it fell through to an
		// empty URL and header.js defaulted to /notifications/.
		if ( 'space' === $object_type && 'join_request' === ( $notification->type ?? '' ) ) {
			return \Jetonomy\join_request_url_for(
				(int) $notification->user_id,
				\Jetonomy\Models\Space::find( $object_id )
			);
		}

		// Fast path: pre-joined slugs come from list_for_user_with_targets().
		if ( 'post' === $object_type && ! empty( $notification->post_slug ) && ! empty( $notification->space_slug ) ) {
			return \Jetonomy\route_url( 'post', $notification->space_slug, $notification->post_slug );
		}

		if ( 'reply' === $object_type && ! empty( $notification->reply_post_slug ) && ! empty( $notification->reply_space_slug ) ) {
			return \Jetonomy\reply_permalink( (string) $notification->reply_space_slug, (string) $notification->reply_post_slug, $object_id );
		}

		// Slow path: per-row model lookup for callers that didn't use the JOIN.
		if ( $object_type && $object_id ) {
			return $this->resolve_object_url( $object_type, $object_id );
		}

		return '';
	}

	/**
	 * Resolve a deep-link URL for a notification's target object.
	 *
	 * @param string $object_type 'post', 'reply', or 'user'.
	 * @param int    $object_id   The object ID.
	 * @return string URL or empty string if unresolvable.
	 */
	private function resolve_object_url( string $object_type, int $object_id ): string {
		return \Jetonomy\notification_deep_link( $object_type, $object_id );
	}
}
