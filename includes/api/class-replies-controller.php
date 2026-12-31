<?php
/**
 * Replies REST API controller.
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
use Jetonomy\Models\Reply;
use Jetonomy\Models\Revision;
use Jetonomy\Models\Notification;
use Jetonomy\Models\UserProfile;
use Jetonomy\Moderation\Moderation_Service;

class Replies_Controller extends Base_Controller {

	protected $rest_base = 'replies';

	/**
	 * Register all REST routes for replies.
	 */
	public function register_routes() {
		$ns = $this->namespace;

		// Collection routes nested under posts.
		register_rest_route(
			$ns,
			'/posts/(?P<post_id>\d+)/replies',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_items' ),
					'permission_callback' => array( \Jetonomy\Visibility::class, 'rest_check' ),
					'args'                => array_merge(
						$this->get_collection_params(),
						array(
							'post_id' => array(
								'type'     => 'integer',
								'required' => true,
								'minimum'  => 1,
							),
							'sort'    => array(
								'type'    => 'string',
								'default' => 'oldest',
								'enum'    => array( 'oldest', 'newest', 'best' ),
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

		// Single-item routes.
		register_rest_route(
			$ns,
			'/replies/(?P<id>\d+)',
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

		// Accept action.
		register_rest_route(
			$ns,
			'/replies/(?P<id>\d+)/accept',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'accept_reply' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unaccept_reply' ),
					'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/replies/(?P<id>\d+)/split',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'split_reply' ),
				'permission_callback' => REST_Auth::auth_mutation( 'read' ),
				'args'                => array(
					'title'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'space_id' => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
					),
				),
			)
		);
	}

	/**
	 * GET /posts/{post_id}/replies — List replies for a post.
	 */
	public function list_items( $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );
		$post    = Post::find( $post_id );

		if ( ! $post ) {
			return $this->not_found( 'Post' );
		}

		// Gate on the parent POST, not just its space. The rows themselves are
		// already status-filtered and block-tombstoned by Reply::list_by_post(),
		// but a space-level check left every reply under a trashed or pending
		// post readable — so deleting a topic did not take its conversation with
		// it, and a private topic's thread answered to non-members
		// 404, not 403, and for the same reason GET /posts/{id} answers 404: a
		// 403 on the thread confirms the topic exists to a viewer the post
		// route refuses to tell. Two answers to one question is the leak.
		if ( ! \Jetonomy\Permissions\Permission_Engine::can_read_post( get_current_user_id(), $post ) ) {
			return $this->not_found( 'Post' );
		}

		$pagination = $this->get_pagination( $request );
		// Replies default to 'oldest'; honour sort override from request.
		$sort = $request->get_param( 'sort' ) ?? 'oldest';

		$replies = Reply::list_by_post(
			$post_id,
			$sort,
			(int) $pagination['limit'],
			(int) $pagination['offset'],
			(int) $pagination['after']
		);

		// Eager-load all author data in a single batch before preparing items.
		$replies = $this->enrich_with_author( $replies );

		// Warm the viewer's vote map for this page in ONE query. prepare_reply()
		// reads viewer_vote through Vote::get_user_vote(), which user_votes_map()
		// memoizes for exactly these ids — so the per-row read below costs no
		// further queries and a 200-reply thread stays at one vote query, not 200.
		$uid = get_current_user_id();
		if ( $uid ) {
			$reply_ids = array_map( static fn( $r ) => (int) $r->id, $replies );
			\Jetonomy\Models\Vote::user_votes_map( $uid, 'reply', $reply_ids );
			// Same one-query-per-page warm for the viewer_flagged flag below.
			\Jetonomy\Models\Flag::reporter_flag_map( $uid, 'reply', $reply_ids );
		}

		$items = array_map( array( $this, 'prepare_reply' ), $replies );

		return $this->paginated_response(
			$items,
			array(
				'total'  => Reply::count_by_post( $post_id ),
				'offset' => (int) $pagination['offset'],
			)
		);
	}

	/**
	 * POST /posts/{post_id}/replies — Create a new reply.
	 */
	public function create_item( $request ) {
		return Idempotency::run(
			'reply:' . (int) $request->get_param( 'post_id' ), // A key reused for another topic is a different create.
			$request,
			fn() => $this->insert_item( $request ),
			function ( int $id ) {
				$reply = Reply::find( $id );
				return $reply ? $this->prepare_reply( $reply ) : null;
			}
		);
	}

	/**
	 * Create the reply; create_item() wraps this in the idempotency key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	private function insert_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$post_id = absint( $request->get_param( 'post_id' ) );
		$post    = $this->find_unconcealed_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$space_id = (int) $post->space_id;

		/*
		 * Banned/silenced, archived or locked space, closed post, and the
		 * space-level right to reply - now shared with the inbound-email writer
		 * through Content_Gate. These were spelled out here and only here, which
		 * is exactly why the email path had none of them. Error codes and statuses are unchanged.
		 *
		 * Rate limiting and CAPTCHA stay below: they are per-surface policy
		 * rather than facts about the post, and a CAPTCHA is meaningless for a
		 * mail webhook.
		 */
		$gate = \Jetonomy\Permissions\Content_Gate::check( $user_id, $post, absint( $request->get_param( 'parent_id' ) ) );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		if ( ! $this->check_permission( 'create_replies', $space_id ) ) {
			return $this->permission_error();
		}

		// Rate limit check.
		$profile = UserProfile::find_or_create( $user_id );
		$trust   = (int) ( $profile->trust_level ?? 0 );
		if ( ! \Jetonomy\Permissions\Rate_Limiter::check( $user_id, 'create_replies', $trust ) ) {
			// Rate_Limiter::message() names the allowance and the real wait.
			// A bare "Rate limit exceeded. Please try again later." would not tell a member
			// whether "later" means a minute or a day.
			return \Jetonomy\Permissions\Rate_Limiter::error( $user_id, 'create_replies', $trust );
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

		$content = jetonomy_sanitize_editor_content( (string) $request->get_param( 'content' ) );
		if ( jetonomy_content_is_blank( $content ) ) {
			return $this->validation_error( sprintf( /* translators: %s: the singular Reply label. */ __( '%s content is required.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ) );
		}

		$content_plain = jetonomy_content_to_plain( $content );

		// Akismet spam check — skip for site admins and space admins/moderators.
		// Staff replies should never be quarantined by the automatic filter.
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

		$reply_data = array(
			'post_id'       => $post_id,
			'author_id'     => $user_id,
			'content'       => $content,
			'content_plain' => $content_plain,
		);

		// Carry the client-requested flag into the create data. Free only
		// plumbs it through (see requested_anonymity()) — Pro validates/enforces it via the
		// `jetonomy_before_create_reply` filter.
		$reply_data['is_anonymous'] = $this->requested_anonymity( $request );

		// Private reply (1.9.0): author's choice at compose time. Readable only
		// by the author, the topic author, admins, and space staff — everyone
		// else gets a tombstone (Permission_Engine::can_read_reply).
		$reply_data['is_private'] = (int) (bool) $request->get_param( 'is_private' );

		if ( $akismet_spam ) {
			$reply_data['status'] = 'spam';
		}

		// Support threaded replies via parent_id.
		$parent_id = absint( $request->get_param( 'parent_id' ) );
		if ( $parent_id ) {
			$reply_data['parent_id'] = $parent_id;
		}

		// Backdate via published_at — maps to created_at since jt_replies has no separate column.
		// Gated to manage_options; reply date must not precede parent post's published_at/created_at.
		$raw_published_at = $request->get_param( 'published_at' );
		$backdate         = null;
		if ( null !== $raw_published_at && '' !== $raw_published_at ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return $this->permission_error();
			}
			$backdate = $this->sanitize_backdate( $raw_published_at );
			if ( is_wp_error( $backdate ) ) {
				return $backdate;
			}
			if ( null !== $backdate ) {
				$parent_date = $post->published_at ?? $post->created_at ?? null;
				if ( $parent_date && strtotime( $backdate ) < strtotime( $parent_date ) ) {
					return $this->validation_error( sprintf( /* translators: 1: the singular Reply label, 2: the singular Topic label, lowercase. */ __( '%1$s published_at cannot precede the parent %2$s date.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ) );
				}
				$reply_data['created_at'] = $backdate;
			}
		}

		// Content rules + require_approval (the one shared hold decision).
		$screened = Moderation_Service::screen_new_content( 'reply', $reply_data, $space_id, $user_id );
		if ( is_wp_error( $screened ) ) {
			return $screened;
		}
		$reply_data['status'] = $screened['status'];

		$reply_id = Reply::create( $reply_data );

		if ( is_wp_error( $reply_id ) ) {
			return $reply_id;
		}

		if ( ! $reply_id ) {
			return new WP_Error(
				'jetonomy_create_failed',
				sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Failed to create %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
				array( 'status' => 500 )
			);
		}

		// Increment rate limit counter.
		\Jetonomy\Permissions\Rate_Limiter::increment( $user_id, 'create_replies' );

		if ( $screened['flag'] ) {
			Moderation_Service::auto_flag( 'reply', (int) $reply_id );
		}

		// For backdated replies, roll the parent's last_reply_at back to the reply's
		// date so stale "just now" stamps don't surface on historical topics.
		if ( null !== $backdate ) {
			Post::update( $post_id, array( 'last_reply_at' => $backdate ) );
		}

		// Fire action for Notifier and other listeners (handles all notifications).
		// 3rd arg mirrors the post-create hook (jetonomy_after_create_post,
		// class-posts-controller.php:612) so Pro extensions reading
		// $request->get_param() on the reply path work the same as on posts —
		// e.g. attachment_ids from a JSON REST body (the mobile app), which the
		// old 2-arg fire silently dropped (see attachments extension).
		// @mentions are notified by the create-hook listener (Mentions::notify_for)
		// once the reply is published, so a held reply mentions nobody until approved.
		do_action( 'jetonomy_after_create_reply', $reply_id, $post_id, $request );

		$reply = Reply::find( $reply_id );

		return new WP_REST_Response( $this->prepare_reply( $reply ), 201 );
	}

	/**
	 * GET /replies/{id} — a single reply.
	 *
	 * Exists so a client holding only a reply id can resolve its parent thread:
	 * the payload carries `post_id`. Reply notifications carry the reply id and
	 * nothing else, so without this route the app had no way to route the tap and
	 * every reply notification was a dead end.
	 *
	 * Read gate is the parent post's, not the reply's — a reply is only as visible
	 * as the thread it lives in, and Permission_Engine::can_read_post already
	 * encodes space visibility, membership and private-topic rules. Mirrors the
	 * check list_items() runs before returning a thread's replies.
	 */
	public function get_item( $request ) {
		$id    = absint( $request->get_param( 'id' ) );
		$reply = Reply::find( $id );

		if ( ! $reply || 'publish' !== ( $reply->status ?? '' ) ) {
			return $this->not_found( 'Reply' );
		}

		$post = Post::find( (int) $reply->post_id );
		if ( ! $post ) {
			return $this->not_found( 'Post' );
		}

		// Unreadable answers like missing, as GET /posts/{id} does: a 403, or the
		// thread's private-reply placeholder with its author and date, would
		// confirm the reply exists.
		$viewer = get_current_user_id();
		if ( ! \Jetonomy\Permissions\Permission_Engine::can_read_post( $viewer, $post )
			|| ! \Jetonomy\Permissions\Permission_Engine::can_read_reply( $viewer, $reply, $post ) ) {
			return $this->not_found( 'Reply' );
		}

		$enriched = $this->enrich_with_author( array( $reply ) );

		return new WP_REST_Response( $this->prepare_reply( $enriched[0] ), 200 );
	}

	/**
	 * PATCH /replies/{id} — Update a reply.
	 */
	public function update_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id    = absint( $request->get_param( 'id' ) );
		$found = $this->find_unconcealed_reply( $id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $reply, $post ] = $found;

		$space_id  = (int) $post->space_id;
		$is_author = (int) $reply->author_id === $user_id;

		$can_edit = ( $is_author && $this->check_permission( 'edit_own_posts', $space_id ) )
			|| $this->check_permission( 'edit_others_posts', $space_id );

		if ( ! $can_edit ) {
			return $this->permission_error();
		}

		// Trashed content is restored or purged, not edited in place.
		if ( 'trash' === ( $reply->status ?? '' ) ) {
			return $this->already_trashed_error();
		}

		$conflict = $this->edit_conflict( $request, $reply, Reply::EDIT_FIELDS, 'reply' );
		if ( $conflict ) {
			return $conflict;
		}

		// Privacy toggle (1.9.0): same author-or-editor gate as content edits.
		// Only applied when the client actually sent the param, so ordinary
		// content edits don't silently reset the flag.
		if ( null !== $request->get_param( 'is_private' ) ) {
			Reply::set_private( $id, rest_sanitize_boolean( $request->get_param( 'is_private' ) ) );
			$reply->is_private = (int) rest_sanitize_boolean( $request->get_param( 'is_private' ) );
		}

		$update_data = array();

		$raw_content = $request->get_param( 'content' );
		if ( null !== $raw_content ) {
			$content = jetonomy_sanitize_editor_content( (string) $raw_content );
			if ( jetonomy_content_is_blank( $content ) ) {
				return $this->validation_error( sprintf( /* translators: %s: the singular Reply label. */ __( '%s content is required.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ) );
			}

			\Jetonomy\Moderation\Moderation_Service::reset_hold_reason();
			$moderation_action = apply_filters( 'jetonomy_check_content', null, array( 'content' => $content ), $space_id, $user_id );
			if ( 'block' === $moderation_action ) {
				return $this->validation_error( sprintf( /* translators: %s: the singular Topic or Reply label, lowercase. */ __( 'Your %s was blocked by our content policy.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ) );
			}
			// Enforce hold/spam/flag on EDIT too (only 'block' was handled before,
			// so editing spam into a published reply bypassed moderation).
			if ( 'hold' === $moderation_action ) {
				$update_data['status'] = 'pending';
			}
			if ( 'spam' === $moderation_action ) {
				$update_data['status'] = 'spam';
			}
			if ( 'flag' === $moderation_action ) {
				Moderation_Service::auto_flag( 'reply', (int) $id );
			}

			// Create a revision before updating.
			Revision::create(
				array(
					'object_type' => 'reply',
					'object_id'   => $id,
					'author_id'   => $user_id,
					'content'     => $reply->content ?? '',
				)
			);

			$update_data['content']       = $content;
			$update_data['content_plain'] = jetonomy_content_to_plain( $content );
			$update_data['edited_at']     = current_time( 'mysql', true );
			$update_data['edited_by']     = $user_id;
		}

		// Backdate: accept published_at to rewrite created_at. Gated to manage_options.
		$raw_published_at = $request->get_param( 'published_at' );
		if ( null !== $raw_published_at && '' !== $raw_published_at ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return $this->permission_error();
			}
			$backdate = $this->sanitize_backdate( $raw_published_at );
			if ( is_wp_error( $backdate ) ) {
				return $backdate;
			}
			if ( null !== $backdate ) {
				$parent_date = $post->published_at ?? $post->created_at ?? null;
				if ( $parent_date && strtotime( $backdate ) < strtotime( $parent_date ) ) {
					return $this->validation_error( sprintf( /* translators: 1: the singular Reply label, 2: the singular Topic label, lowercase. */ __( '%1$s published_at cannot precede the parent %2$s date.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ) );
				}
				$update_data['created_at'] = $backdate;
			}
		}

		if ( empty( $update_data ) ) {
			return $this->validation_error( __( 'No fields provided for update.', 'jetonomy' ) );
		}

		$written = Reply::update( $id, $update_data );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		// Keep parent's last_reply_at consistent when we backdated.
		if ( isset( $update_data['created_at'] ) ) {
			Post::update( (int) $post->id, array( 'last_reply_at' => $update_data['created_at'] ) );
		}

		$updated = Reply::find( $id );

		/**
		 * Fires after a reply is updated with the full reply object plus context.
		 *
		 * @since 1.4.1
		 * @param object          $updated Reply object.
		 * @param array{space_id:int,user_id:int,request:WP_REST_Request} $context Context.
		 */
		do_action(
			'jetonomy_after_update_reply',
			$updated,
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
				'request'  => $request,
			)
		);

		return new WP_REST_Response( $this->prepare_reply( $updated ), 200 );
	}

	/**
	 * DELETE /replies/{id} — Soft-delete (trash) a reply.
	 */
	public function delete_item( $request ) {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id    = absint( $request->get_param( 'id' ) );
		$found = $this->find_unconcealed_reply( $id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $reply, $post ] = $found;

		$space_id  = (int) $post->space_id;
		$is_author = (int) $reply->author_id === $user_id;

		$can_delete = ( $is_author && $this->check_permission( 'delete_own_posts', $space_id ) )
			|| $this->check_permission( 'delete_others_posts', $space_id );

		if ( ! $can_delete ) {
			return $this->permission_error();
		}

		// ?force=true - permanent delete, moderators only. Mirrors
		// DELETE /posts/{id}?force=true; restore is POST
		// /spaces/{space_id}/moderation/approve/reply/{id}.
		if ( rest_sanitize_boolean( $request->get_param( 'force' ) ) ) {
			if ( ! $this->check_permission( 'delete_others_posts', $space_id ) ) {
				return $this->permission_error();
			}
			$result = Reply::delete( $id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( true !== $result ) {
				return new WP_Error( 'jetonomy_delete_failed', sprintf( /* translators: %s: the singular Reply label, lowercase. */ __( 'The %s could not be deleted.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ), array( 'status' => 500 ) );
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

		if ( 'trash' === ( $reply->status ?? '' ) ) {
			return $this->already_trashed_error();
		}

		// Reply::update() detects the publish→trash transition and decrements
		// post/user counters atomically — no manual pre-decrement needed.
		// Someone else's reply is a moderator removal; see the posts endpoint.
		if ( $is_author ) {
			Reply::update( $id, array( 'status' => 'trash' ) );
		} else {
			Moderation_Service::system_set_object_status( 'reply', $id, 'trash', $user_id );
		}

		/**
		 * Fires after a reply is deleted through the REST API.
		 *
		 * @since 1.0.0
		 *
		 * @param int $reply_id Deleted reply ID.
		 * @param int $space_id Space ID.
		 * @param int $user_id  Acting user ID.
		 */
		do_action( 'jetonomy_reply_deleted', $id, $space_id, $user_id );

		// jetonomy_after_delete_reply now fires from the model, so every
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
	 * POST /replies/{id}/accept — Mark a reply as the accepted answer (Q&A).
	 */
	public function accept_reply( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id    = absint( $request->get_param( 'id' ) );
		$found = $this->find_unconcealed_reply( $id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $reply, $post ] = $found;

		$space_id       = (int) $post->space_id;
		$post_author_id = (int) $post->author_id;

		// Only post author or a moderator/admin may accept a reply.
		$can_accept = ( $post_author_id === $user_id )
			|| $this->check_permission( 'close_posts', $space_id );

		if ( ! $can_accept ) {
			return $this->permission_error();
		}

		// One transaction shared with WP-CLI: both flags, the
		// jetonomy_reply_accepted action (Notifier), the Q&A-only guard
		// (400 jetonomy_not_qa_space) and the reputation award.
		$accepted = Reply::accept_as_answer( $id, $user_id );
		if ( is_wp_error( $accepted ) ) {
			return $accepted;
		}

		$updated_reply = Reply::find( $id );

		return new WP_REST_Response( $this->prepare_reply( $updated_reply ), 200 );
	}

	/**
	 * DELETE /replies/{id}/accept — Un-accept a reply (clear the accepted answer).
	 *
	 * Reverse of accept_reply(): the reply stops being the accepted answer, the
	 * post returns to unresolved, and the reputation awarded on acceptance is
	 * revoked so trust scores stay honest. Same gate as accepting — the post
	 * author or anyone who can close posts in the space.
	 */
	public function unaccept_reply( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$id    = absint( $request->get_param( 'id' ) );
		$found = $this->find_unconcealed_reply( $id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $reply, $post ] = $found;

		$space_id       = (int) $post->space_id;
		$post_author_id = (int) $post->author_id;

		// Only post author or a moderator/admin may un-accept (mirrors accept).
		$can_unaccept = ( $post_author_id === $user_id )
			|| $this->check_permission( 'close_posts', $space_id );
		if ( ! $can_unaccept ) {
			return $this->permission_error();
		}

		// Shared with WP-CLI: 400 jetonomy_not_accepted, both flags, the
		// jetonomy_reply_unaccepted action and the reputation revoke.
		$unaccepted = Reply::unaccept_as_answer( $id, $user_id );
		if ( is_wp_error( $unaccepted ) ) {
			return $unaccepted;
		}

		$updated_reply = Reply::find( $id );

		return new WP_REST_Response( $this->prepare_reply( $updated_reply ), 200 );
	}

	/**
	 * POST /replies/{id}/split — Split a reply into a new topic.
	 */
	public function split_reply( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$reply_id = absint( $request->get_param( 'id' ) );
		$found    = $this->find_unconcealed_reply( $reply_id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $reply, $post ] = $found;

		// Require moderator permission.
		if ( ! $this->check_permission( 'move_posts', (int) $post->space_id ) ) {
			return $this->permission_error();
		}

		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( empty( $title ) ) {
			return $this->validation_error( __( 'A title is required.', 'jetonomy' ) );
		}

		$target_space_id = absint( $request->get_param( 'space_id' ) );

		// If moving to a different space, check permission there too.
		if ( $target_space_id > 0 && $target_space_id !== (int) $post->space_id ) {
			if ( ! $this->check_permission( 'move_posts', $target_space_id ) ) {
				return $this->permission_error();
			}
		}

		$new_post_id = \Jetonomy\Models\Reply::split_to_topic( $reply_id, $title, $target_space_id );
		if ( is_wp_error( $new_post_id ) ) {
			return $new_post_id;
		}

		if ( ! $new_post_id ) {
			return new \WP_Error(
				'jetonomy_split_failed',
				sprintf( /* translators: %s: the singular reply label, lowercase (e.g. reply). */ __( 'Failed to move the %s to a new discussion.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
				array( 'status' => 500 )
			);
		}

		$new_post = \Jetonomy\Models\Post::find( $new_post_id );
		$space    = \Jetonomy\Models\Space::find( (int) $new_post->space_id );

		return new \WP_REST_Response(
			array(
				'id'         => $new_post_id,
				'title'      => $new_post->title ?? '',
				'slug'       => $new_post->slug ?? '',
				'space_slug' => $space ? $space->slug : '',
			),
			201
		);
	}

	/**
	 * Format a reply object for API output.
	 *
	 * When called after enrich_with_author() the author fields are already set
	 * on the object — individual DB/cache lookups are skipped in that case.
	 */
	private function prepare_reply( object $reply ): array {
		$author_id = (int) ( $reply->author_id ?? 0 );

		// The REAL author, captured before the anonymous mask below rewrites
		// $author_id to 0 — see the identical note in prepare_post().
		$real_author_id = $author_id;

		// Use pre-enriched data if present, otherwise fall back to per-item lookup.
		if ( isset( $reply->author_name ) ) {
			$author_name   = $reply->author_name;
			$author_avatar = $reply->author_avatar;
			$author_login  = $reply->author_login;
			$trust_level   = $reply->trust_level;
			$reputation    = $reply->reputation;
			$profile_url   = $reply->profile_url;
		} else {
			$author  = $author_id ? get_userdata( $author_id ) : null;
			$profile = $author_id ? \Jetonomy\Models\UserProfile::find_by_user( $author_id ) : null;
			// Routed through the same seam as everywhere else so a deleted
			// account (author_id = 0, tombstoned by Privacy::on_user_delete())
			// reads "Deleted account" here too instead of "Anonymous". $author is
			// already fetched above — passed through to avoid a second query.
			$author_name   = \Jetonomy\Author::for_display( $author_id, $reply, $author ?: null )['name'] ?: __( 'Anonymous', 'jetonomy' );
			$author_avatar = $author ? \Jetonomy\Avatar::display_url( $author_id, 64 ) : '';
			$author_login  = $author ? \Jetonomy\user_handle( $author ) : '';
			$trust_level   = $profile ? (int) $profile->trust_level : 0;
			$reputation    = $profile ? (int) $profile->reputation : 0;
			$profile_url   = $author_id ? \Jetonomy\get_profile_url( $author_id ) : '';
		}

		// Anonymous masking — one place, overrides both the enriched batch path
		// and the per-item lookup above. Real author_id is kept on the row.
		$display = \Jetonomy\Author::for_display( $author_id, $reply );
		if ( ! empty( $reply->is_anonymous ) && 0 === $display['id'] ) {
			$author_id     = 0;
			$author_name   = $display['name'];
			$author_avatar = $display['avatar'];
			$author_login  = '';
			$trust_level   = 0;
			$reputation    = 0;
			$profile_url   = $display['url'];
		}

		// The author's account is paused for deletion: this viewer learns nothing about them.
		if ( ! empty( $reply->is_unavailable ) ) {
			$author_id     = 0;
			$author_name   = __( 'Unavailable', 'jetonomy' );
			$author_avatar = '';
			$author_login  = '';
			$trust_level   = 0;
			$reputation    = 0;
			$profile_url   = '';
		}

		$author_last_seen = UserProfile::last_seen_for_viewer( $author_id, $reply->author_last_seen_at ?? null );

		$data = array(
			'id'                      => (int) $reply->id,
			'post_id'                 => (int) $reply->post_id,
			'parent_id'               => $reply->parent_id ? (int) $reply->parent_id : null,
			'author_id'               => $author_id,
			'content'                 => \Jetonomy\Embeds::process( $reply->content ?? '' ),
			'content_plain'           => $reply->content_plain ?? '',
			'status'                  => $reply->status ?? 'publish',
			'is_accepted'             => (bool) ( $reply->is_accepted ?? false ),
			'vote_score'              => (int) ( $reply->vote_score ?? 0 ),
			'edited_at'               => $reply->edited_at ?? null,
			// An anonymous author's own edit must not name them; a moderator's edit still shows.
			'edited_by'               => $reply->edited_by && ! ( 0 === $author_id && (int) $reply->edited_by === $real_author_id ) ? (int) $reply->edited_by : null,
			// Send back as edit_token on PATCH.
			'edit_token'              => isset( $reply->content ) ? Reply::edit_token( $reply, Reply::EDIT_FIELDS ) : null,
			'created_at'              => $reply->created_at ?? null,
			// Aliased from created_at since jt_replies has no separate published_at column.
			'published_at'            => $reply->created_at ?? null,
			// Additive UTC ISO-8601 (`Z`) instants for app clients; columns are already UTC.
			'created_at_gmt'          => \Jetonomy\to_iso8601_z( $reply->created_at ?? null ),
			'published_at_gmt'        => \Jetonomy\to_iso8601_z( $reply->created_at ?? null ),
			'edited_at_gmt'           => \Jetonomy\to_iso8601_z( $reply->edited_at ?? null ),
			// Enriched author data (for app clients + JS rendering)
			'author_name'             => $author_name,
			'author_avatar'           => $author_avatar,
			'author_login'            => $author_login,
			'author_last_seen_at'     => $author_last_seen,
			'author_last_seen_at_gmt' => \Jetonomy\to_iso8601_z( $author_last_seen ),
			'trust_level'             => $trust_level,
			'reputation'              => $reputation,
			'time_ago'                => $reply->created_at ? \Jetonomy\time_ago( (string) $reply->created_at ) : '',
			'profile_url'             => $profile_url,
			// True when the viewer has blocked this author. Reply::list_by_post()
			// and build_tree() keep the node (with its content emptied) rather than
			// dropping the row, so the children of a blocked author still render;
			// clients use this flag to draw a tombstone in place of the body.
			'is_blocked_author'       => ! empty( $reply->is_blocked_author ),
			// Private-reply contract (1.9.0): is_private marks the row for
			// authorized viewers (badge + toggle UI); is_private_hidden means
			// THIS viewer may not read it — content arrives blanked (the model
			// tombstone already stripped it) and clients draw a tombstone.
			'is_private'              => ! empty( $reply->is_private ),
			'is_private_hidden'       => ! empty( $reply->is_private_hidden ),
			// Hidden because its author's account is paused for deletion (2.2.3), not because it is private: clients say
			// "not available". is_private_hidden stays true with it, so older clients keep their tombstone.
			'is_unavailable'          => ! empty( $reply->is_unavailable ),
		);

		// Viewer-relative state (additive, 1.9.3). prepare_post() has shipped
		// viewer_vote since 1.6.0 but replies never did, so app clients seeded
		// every reply's vote control at 0: a reply the viewer had ALREADY upvoted
		// rendered un-voted, and tapping upvote re-sent value=1, which the server
		// reads as a toggle and REMOVES the vote — the tap did the opposite of
		// what it showed. Batched by list_items()' user_votes_map() warm above;
		// single-item paths (create/update/accept) cost one memoized read.
		$uid                  = get_current_user_id();
		$data['viewer_vote']  = isset( $reply->viewer_vote )
			? (int) $reply->viewer_vote
			: ( $uid ? (int) ( \Jetonomy\Models\Vote::get_user_vote( $uid, 'reply', (int) $reply->id ) ?? 0 ) : 0 );
		$data['can_downvote'] = $uid > 0 && $real_author_id !== $uid;

		/*
		 * Additive (1.9.4): may THIS viewer block this reply's author?
		 *
		 * BlockedUser::block() refuses two targets outright - yourself, and any
		 * moderator or administrator, because a member who could block the
		 * moderators would make them unreachable to themselves. The API
		 * published nothing to read that rule from, so the app rendered a Block
		 * control on staff replys and the tap failed
		 *
		 * Same shape, and the same fix, as can_downvote directly above: a
		 * server-owned rule gets a server-published flag rather than every
		 * client re-deriving it. Clients that predate this field fall back to
		 * their old behaviour, so the flag is additive, never required.
		 */
		$data['can_block_author']  = $uid > 0
			&& empty( $reply->is_anonymous ) // The answer would say whether the author is staff.
			&& $real_author_id > 0
			&& empty( $reply->is_unavailable )
			&& $real_author_id !== $uid
			&& ! user_can( $real_author_id, 'manage_options' )
			&& ! user_can( $real_author_id, 'jetonomy_moderate' );
		$reply_post                = \Jetonomy\Models\Post::find( (int) $reply->post_id );
		$reply_space_id            = (int) ( $reply_post->space_id ?? 0 );
		$data                     += $this->viewer_content_caps( $uid, $real_author_id, $reply_space_id );
		$data['viewer_can_accept'] = $reply_post && Reply::viewer_can_accept( $uid, $reply_post );
		// See the identical note in prepare_post().
		$data['viewer_flagged'] = isset( $reply->viewer_flagged )
			? (bool) $reply->viewer_flagged
			: \Jetonomy\Models\Flag::has_reported( $uid, 'reply', (int) $reply->id );

		/**
		 * Filter the REST response data for a single reply.
		 *
		 * @param array  $data    Prepared response data.
		 * @param object $reply   Raw reply row object.
		 * @param null   $request WP_REST_Request (null in non-request contexts).
		 */
		$data = apply_filters( 'jetonomy_rest_prepare_reply', $data, $reply, null );

		return $data;
	}

	/**
	 * Args for create_item.
	 */
	private function get_create_args(): array {
		return array(
			Idempotency::PARAM => Idempotency::arg(),
			'content'          => array(
				'type'     => 'string',
				'required' => true,
			),
			'parent_id'        => array(
				'type'     => 'integer',
				'required' => false,
				'minimum'  => 1,
			),
			'is_anonymous'     => array(
				'type'              => 'boolean',
				'required'          => false,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'is_private'       => array(
				'type'              => 'boolean',
				'required'          => false,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'published_at'     => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
			// Pro's File Attachments extension reads this via $request->get_param()
			// (class-extension.php link_on_create_reply()); declaring it makes it discoverable
			// from the route schema. Must stay a CSV STRING: Pro's link_pending() does
			// explode(',', $csv), not an array walk.
			'attachment_ids'   => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Args for update_item.
	 */
	private function get_update_args(): array {
		return array(
			'content'      => array(
				'type'     => 'string',
				'required' => false,
			),
			'edit_token'   => array(
				'type'        => 'string',
				'required'    => false,
				'description' => 'The edit_token this reply had when the edit form loaded. A save after someone else changed it is refused with 409 jetonomy_edit_conflict.',
			),
			'published_at' => array(
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}
}
