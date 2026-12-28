<?php
/**
 * Reply model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Cache;
use function Jetonomy\now;

class Reply extends Model {

	/**
	 * Hard ceiling on parent-chain walks in top_level_ancestor().
	 *
	 * Real threads never approach this — the tree builder renders 3 levels and
	 * flattens deeper ones. It exists so a cyclic parent_id (only reachable via
	 * direct DB edits or a future bug) can't hang a page render.
	 */
	private const MAX_ANCESTOR_HOPS = 10;

	/**
	 * Columns a write may carry without being an edit: counters and flags the plugin keeps itself, and `content_plain`, the derived search text (a real edit also carries `content`). Such a write is
	 * neither vetoed by `jetonomy_before_update_reply` nor announced by `jetonomy_reply_updated`.
	 */
	private const BOOKKEEPING_COLUMNS = array( 'vote_score', 'flag_count', 'is_accepted', 'updated_at', 'content_plain' );

	/**
	 * Ordering a topic's replies render in when no ?rsort is supplied.
	 *
	 * The page_of() helper computes a reply's page under THIS ordering, so it is a
	 * contract between the link-builder and the view, not a cosmetic default.
	 * \Jetonomy\reply_permalink() deliberately emits no ?rsort precisely so the
	 * page it computed is the page that renders. Changing this value without
	 * revisiting page_of() would silently mis-target every reply deep link;
	 * Journey_Tests::test_reply_deep_link_targets() fails if they disagree.
	 */
	public const DEFAULT_SORT = 'oldest';

	/** Columns the reply edit form writes; fingerprinted by edit_token(). */
	public const EDIT_FIELDS = array( 'content' );

	protected static function table_name(): string {
		return 'replies';
	}

	/**
	 * Insert override: the LAST write barrier for the content pipeline.
	 * See Post::insert() - closes the post-filter and raw-insert bypasses
	 * (QA 2026-07-30).
	 *
	 * @param array $data Column data.
	 * @return int New row id.
	 */
	public static function insert( array $data ): int {
		$id = parent::insert( self::sanitize_content_fields( $data ) );

		// After the write, never before: busting first is a re-prime race
		// where a concurrent read re-caches the pre-insert tree in the gap.
		self::bust_thread( (int) ( $data['post_id'] ?? 0 ) );

		return $id;
	}

	/**
	 * Create a new reply.
	 *
	 * Sets created_at and status defaults if absent, refuses a parent that is
	 * missing, in another topic, trashed or spam, and after a successful insert
	 * increments the parent post's reply_count.
	 *
	 * @param array $data Column data.
	 * @return int|\WP_Error Inserted row ID, or the reason it was refused.
	 */
	public static function create( array $data ): int|\WP_Error {
		/**
		 * Filter reply data before creation. Return WP_Error to abort.
		 *
		 * @param array $data      Column data.
		 * @param int   $author_id Author user ID.
		 * @param int   $post_id   Parent post ID.
		 */
		$data = apply_filters( 'jetonomy_before_create_reply', $data, $data['author_id'] ?? 0, $data['post_id'] ?? 0 );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$data = array_merge(
			array(
				'status'       => 'publish',
				'is_anonymous' => 0,
				'created_at'   => now(),
			),
			$data
		);

		// A reply can only answer a live reply in the same topic. A parent from
		// another topic rendered as a stray root and notified a stranger.
		$parent_id = (int) ( $data['parent_id'] ?? 0 );
		if ( $parent_id > 0 ) {
			$parent = self::find( $parent_id );
			if ( ! $parent || (int) $parent->post_id !== (int) ( $data['post_id'] ?? 0 ) || in_array( $parent->status, array( 'trash', 'spam' ), true ) ) {
				return new \WP_Error( 'jetonomy_invalid_parent', sprintf( /* translators: %s: the singular Reply label, lowercase. */ __( 'The %s you are answering is no longer available.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ), array( 'status' => 400 ) );
			}
		}

		// An answer to a private reply is private too: it is part of the same conversation, and a public child would quote or
		// answer text the visitor cannot read.
		if ( isset( $parent ) && ! empty( $parent->is_private ) ) {
			$data['is_private'] = 1;
		}

		// Not a column: a reply written on someone's behalf (the opening post a
		// merge carries over) must not join its author to the space.
		$auto_join = empty( $data['skip_auto_join'] );
		unset( $data['skip_auto_join'] );

		$id = static::insert( $data );

		if ( $id > 0 && 'pending' === ( $data['status'] ?? '' ) ) {
			\Jetonomy\Moderation\Moderation_Service::record_hold( 'reply', $id );
		}

		if ( $id > 0 ) {
			/*
			 * Both counters mean "published replies" - Recount defines them that
			 * way (`COUNT(*) ... WHERE status = 'publish'`), and update() below
			 * already applies a +1/-1 delta when a reply crosses into or out of
			 * publish. Incrementing here regardless of status therefore
			 * double-counted every reply that did not start published.
			 *
			 * On a site that holds replies for approval the sequence was:
			 * created pending -> counter 1, actually 0 published; approved ->
			 * update() correctly adds its +1 -> counter 2, actually 1. Every
			 * moderated reply permanently inflated the thread by one, and the
			 * same applied to the author's profile count.
			 *
			 * last_reply_at rides along with this call, which is the behaviour
			 * we want too: a reply nobody can see yet should not advance the
			 * thread's "last activity" time.
			 */
			$is_published = 'publish' === ( $data['status'] ?? 'publish' );

			if ( $is_published && ! empty( $data['post_id'] ) ) {
				Post::increment_reply_count( (int) $data['post_id'], 1, (string) $data['created_at'], (int) ( $data['author_id'] ?? 0 ) );
			}
			if ( $is_published && ! empty( $data['author_id'] ) && self::topic_is_published( (int) ( $data['post_id'] ?? 0 ) ) ) {
				UserProfile::increment_reply_count( (int) $data['author_id'] );
			}

			// Auto-join the replier to the space on their first reply — same rules
			// as Post::create (open spaces only, no demotion of existing members).
			$parent_post = ! empty( $data['post_id'] ) ? Post::find( (int) $data['post_id'] ) : null;
			if ( $auto_join && $parent_post && ! empty( $data['author_id'] ) ) {
				SpaceMember::auto_join( (int) $parent_post->space_id, (int) $data['author_id'] );
			}

			if ( 'publish' === ( $data['status'] ?? 'publish' ) ) {
				/**
				 * Fires when a reply enters or leaves `publish`.
				 *
				 * Mirrors `jetonomy_post_publish_transition` for the reply
				 * path — fired here for replies created directly as publish;
				 * Reply::update() fires it for later transitions.
				 *
				 * @since 1.5.0
				 *
				 * @param int    $reply_id   Reply ID.
				 * @param int    $delta      +1 entering publish, -1 leaving it.
				 * @param string $created_at Reply creation datetime (MySQL, UTC).
				 */
				do_action( 'jetonomy_reply_publish_transition', (int) $id, 1, (string) $data['created_at'] );
			}

			/**
			 * Fires after a reply is created.
			 *
			 * Mirrors `jetonomy_post_created` for the reply path. Listeners
			 * should inspect $context['status'] when status matters.
			 *
			 * @param int   $reply_id Inserted reply ID.
			 * @param int   $post_id  Parent post ID (0 if unset).
			 * @param int   $user_id  Author user ID (0 if unset).
			 * @param array $context  Inserted column data (status, parent_id,
			 *                        content, etc.).
			 */
			do_action(
				'jetonomy_reply_created',
				(int) $id,
				(int) ( $data['post_id'] ?? 0 ),
				(int) ( $data['author_id'] ?? 0 ),
				$data
			);
		}

		return $id;
	}

	/**
	 * Status-aware update. Mirrors Post::update — any transition in/out of
	 * `publish` adjusts the parent post's reply_count and the author's reply_count
	 * so every caller (REST, admin AJAX, abilities, CLI) stays counter-consistent.
	 */
	public static function update( int $id, array $data ): bool|\WP_Error {
		$data = self::sanitize_content_fields( $data );

		// A write that only moves a counter or a flag the plugin keeps itself is bookkeeping: never vetoed, never announced.
		$is_edit = (bool) array_diff_key( $data, array_flip( self::BOOKKEEPING_COLUMNS ) );
		if ( $is_edit ) {
			/**
			 * Filter whether a reply write may proceed. Return a WP_Error to refuse it.
			 *
			 * Mirror of `jetonomy_before_update_post`: every writer funnels through Reply::update() (REST, wp-admin AJAX,
			 * WP-CLI, moderation, Pro). Writes that only change counters or the accepted flag do not run it. Inspect
			 * `$data` and answer `true` for the columns you do not care about.
			 *
			 * @since 2.2.0
			 *
			 * @param true|\WP_Error      $proceed Default true.
			 * @param int                 $id      Reply ID.
			 * @param array<string,mixed> $data    Column data about to be written.
			 */
			$proceed = apply_filters( 'jetonomy_before_update_reply', true, $id, $data );
			if ( is_wp_error( $proceed ) ) {
				return $proceed;
			}
		}

		$private_cascade = false;
		if ( array_key_exists( 'is_private', $data ) ) {
			$current = self::find( $id );
			if ( $current ) {
				$wants = ! empty( $data['is_private'] );
				if ( ! $wants && $current->parent_id && self::is_private_row( (int) $current->parent_id ) ) {
					return new \WP_Error(
						'jetonomy_reply_private_child',
						__( 'It answers a private one, so it stays private. Make the one above it public first.', 'jetonomy' ),
						array( 'status' => 400 )
					);
				}
				$private_cascade = $wants && empty( $current->is_private );
			}
		}

		// Resolve the parent BEFORE the write: a split can move a reply to a
		// different post, and then only the pre-write value identifies the
		// thread this edit is leaving.
		$jt_prev_post = (int) ( self::find( $id )->post_id ?? 0 );

		$delta = 0;
		$reply = null;

		if ( array_key_exists( 'status', $data ) ) {
			$reply = self::find( $id );
			if ( $reply ) {
				$was_publish = 'publish' === ( $reply->status ?? '' );
				$is_publish  = 'publish' === (string) $data['status'];
				if ( $was_publish && ! $is_publish ) {
					$delta = -1;
				} elseif ( ! $was_publish && $is_publish ) {
					$delta = 1;
				}
			}
		}

		$result = parent::update( $id, $data );
		if ( $result && 'pending' === ( $data['status'] ?? '' ) ) {
			\Jetonomy\Moderation\Moderation_Service::record_hold( 'reply', $id );
		}

		if ( $private_cascade && $result ) {
			// A reply made private takes its answers with it. Making it public later leaves them private (their authors
			// and the topic author keep them; each is opened on its own).
			self::make_children_private( $id );
		}

		if ( 0 !== $delta && $reply ) {
			if ( ! empty( $reply->post_id ) ) {
				Post::increment_reply_count( (int) $reply->post_id, $delta, null, (int) ( $reply->author_id ?? 0 ) );
			}
			if ( ! empty( $reply->author_id ) && self::topic_is_published( (int) ( $reply->post_id ?? 0 ) ) ) {
				UserProfile::increment_reply_count( (int) $reply->author_id, $delta );
			}

			/** This action is documented in includes/models/class-reply.php (Reply::create) */
			do_action( 'jetonomy_reply_publish_transition', $id, $delta, (string) ( $reply->created_at ?? '' ) );

			self::sync_accepted_answer( $reply, $delta > 0 );
		}

		// Both threads when a split moved the reply: the one it left and the
		// one it arrived in. bust_thread() no-ops on 0, so the common case
		// where they are the same post costs one extra call and nothing else.
		self::bust_thread( $jt_prev_post );
		$jt_now_post = (int) ( self::find( $id )->post_id ?? 0 );
		if ( $jt_now_post !== $jt_prev_post ) {
			self::bust_thread( $jt_now_post );
		}

		if ( $result && $is_edit ) {
			/**
			 * Fires once after a reply was edited, whoever wrote it (REST, wp-admin, WP-CLI, moderation, Pro).
			 *
			 * Not fired for writes that only change counters or the accepted flag.
			 *
			 * @since 1.0.0 Fired by the REST and wp-admin edit routes only.
			 * @since 2.2.0 Fired by Reply::update(), so every writer announces its edit.
			 *
			 * @param int $id       Reply ID.
			 * @param int $space_id Space ID of the parent topic.
			 * @param int $user_id  Editing user ID (0 outside a request).
			 */
			do_action( 'jetonomy_reply_updated', $id, (int) ( Post::find( $jt_now_post )->space_id ?? 0 ), get_current_user_id() );
		}

		return $result;
	}

	/**
	 * Keep the topic's accepted answer in step with the reply's visibility.
	 *
	 * A trashed, held or deleted accepted reply stops being the answer: the
	 * topic loses accepted_reply_id and is_resolved, so it no longer shows
	 * "Resolved" over a callout quoting removed text. The reply keeps its
	 * is_accepted mark, so restoring it makes it the answer again, unless
	 * another reply was accepted meanwhile (accepting clears the mark on the
	 * others).
	 *
	 * @param object $reply   Reply row as it was before the change.
	 * @param bool   $is_live True when the reply just became published.
	 */
	private static function sync_accepted_answer( object $reply, bool $is_live ): void {
		$post_id = (int) ( $reply->post_id ?? 0 );
		$post    = $post_id > 0 ? Post::find( $post_id ) : null;
		if ( ! $post ) {
			return;
		}
		$accepted = (int) ( $post->accepted_reply_id ?? 0 );
		if ( ! $is_live && $accepted === (int) ( $reply->id ?? 0 ) ) {
			Post::clear_accepted_reply( $post_id );
		} elseif ( $is_live && 0 === $accepted && ! empty( $reply->is_accepted ) ) {
			Post::accept_reply( $post_id, (int) ( $reply->id ?? 0 ) );
		}
	}

	/**
	 * Whether a reply in this topic counts on its author: a trashed topic takes its
	 * replies out of the count (Post::shift_replier_counts), so writes there do not move it.
	 *
	 * @param int $post_id Topic.
	 */
	private static function topic_is_published( int $post_id ): bool {
		$post = $post_id > 0 ? Post::find( $post_id ) : null;
		return $post && 'publish' === ( $post->status ?? '' );
	}

	/**
	 * Delete a reply by ID.
	 *
	 * Fires `jetonomy_before_delete_reply` before deletion. Return WP_Error
	 * from the filter to abort.
	 *
	 * @param int $id Reply ID.
	 * @return bool|\WP_Error
	 */
	public static function delete( int $id ): bool|\WP_Error {
		/**
		 * Filter whether a reply deletion should proceed. Return WP_Error to abort.
		 *
		 * @param bool $proceed Whether to proceed with deletion.
		 * @param int  $id      Reply ID.
		 */
		$proceed = apply_filters( 'jetonomy_before_delete_reply', true, $id );
		if ( is_wp_error( $proceed ) ) {
			return $proceed;
		}

		// Load before deletion so a hard delete reverses the same counters a
		// published reply incremented in create(). REST deletes go through
		// update( status => trash ), which already handles this; the direct
		// delete path (CLI content journey, QA fixtures, abilities) must mirror
		// it so post + author reply_count stay consistent across every delete
		// mechanism.
		$reply  = self::find( $id );
		$result = parent::delete( $id );

		if ( $result && $reply && 'publish' === ( $reply->status ?? '' ) ) {
			if ( ! empty( $reply->post_id ) ) {
				Post::increment_reply_count( (int) $reply->post_id, -1 );
			}
			if ( ! empty( $reply->author_id ) && self::topic_is_published( (int) ( $reply->post_id ?? 0 ) ) ) {
				UserProfile::increment_reply_count( (int) $reply->author_id, -1 );
			}

			/** This action is documented in includes/models/class-reply.php (Reply::create) */
			do_action( 'jetonomy_reply_publish_transition', $id, -1, (string) ( $reply->created_at ?? '' ) );
		}
		if ( true === $result && $reply ) {
			self::sync_accepted_answer( $reply, false );
		}

		// $reply was loaded above, before the row went away - the only place
		// the parent post id is still knowable.
		if ( $result && $reply ) {
			self::bust_thread( (int) ( $reply->post_id ?? 0 ) );
		}

		if ( true === $result ) {
			// Votes, flags, notifications, activity, revisions, attachment
			// links and Pro's rows for this reply - the same relation map a
			// space purge and Post::delete() use. Child replies are left in
			// place on purpose: build_threaded() renders a reply whose parent
			// is gone as a root, so nobody else's words disappear with it.
			\Jetonomy\Space_Purge::delete_dependents( 'reply', array( $id ) );

			/**
			 * Fires after a reply row is deleted, whatever deleted it.
			 *
			 * Moved here from Replies_Controller::delete_item() in 1.9.5 - see
			 * the matching note in Post::delete(). Firing from the controller
			 * only held the contract on the REST path and orphaned Pro's
			 * attachment rows on every other one.
			 *
			 * @since 1.4.1
			 * @param int $id Deleted reply ID.
			 */
			do_action( 'jetonomy_after_delete_reply', $id );
		}

		return $result;
	}

	/**
	 * List published replies for a post with sorting and cursor-based pagination.
	 *
	 * Sort options:
	 *   'oldest' — created_at ASC (default)
	 *   'newest' — created_at DESC
	 *   'best'   — vote_score DESC
	 *
	 * Cursor param:
	 *   $after > 0  — return only rows with id > $after (forward cursor)
	 *
	 * @param int    $post_id
	 * @param string $sort
	 * @param int    $limit
	 * @param int    $offset  Legacy offset; ignored when $after > 0.
	 * @param int    $after   Cursor: return replies after this reply ID.
	 * @return object[]
	 */
	public static function list_by_post( int $post_id, string $sort = self::DEFAULT_SORT, int $limit = -1, int $offset = 0, int $after = 0 ): array {
		if ( -1 === $limit ) {
			$limit = \Jetonomy\replies_per_page();
		}
		$table = static::table();

		switch ( $sort ) {
			case 'newest':
				$order_by = 'created_at DESC, id DESC';
				break;

			case 'best':
				$order_by = 'vote_score DESC, id ASC';
				break;

			case 'oldest':
			default:
				$order_by = 'created_at ASC, id ASC';
				break;
		}

		/**
		 * Filter reply query parameters before execution.
		 *
		 * @param array $args    Query parameters: order_by, limit, offset, after.
		 * @param int   $post_id Parent post ID being queried.
		 */
		$args = apply_filters(
			'jetonomy_replies_query_args',
			array(
				'order_by' => $order_by,
				'limit'    => $limit,
				'offset'   => $offset,
				'after'    => $after,
			),
			$post_id
		);

		$order_by = $args['order_by'];
		$limit    = (int) $args['limit'];
		$offset   = (int) $args['offset'];
		$after    = (int) $args['after'];

		// Blocked authors are TOMBSTONED here, not SQL-excluded.
		//
		// This is the flat list REST clients (and the mobile app) consume, and
		// they re-nest it client-side on parent_id. Dropping a blocked author's
		// row would leave every child of theirs pointing at a parent that isn't
		// in the payload — an innocent third party's reply then either vanishes
		// or silently re-parents to the thread root, detached from the
		// conversation it was answering. Same reasoning as build_tree(): keep
		// the node so the subtree survives, and empty its content instead. The
		// row count also stays stable, so pagination and `has_more` don't shift
		// per viewer.
		$blocked_ids = BlockedUser::blocked_ids( get_current_user_id() );

		// $after is a forward cursor carrying an OFFSET, not a row id.
		//
		// Offset is the only scheme every sort supports: a keyset `id > %d` filter does
		// not follow `created_at DESC` or `vote_score DESC`, so each next page would
		// re-serve the head of the thread. Offset matches how has_more/cursor_next are
		// computed in paginated_response(), so the two cannot disagree.
		$offset = $after > 0 ? $after : $offset;

		$rows = static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM {$table} WHERE post_id = %d AND status = 'publish' ORDER BY {$order_by} LIMIT %d OFFSET %d",
				$post_id,
				$limit,
				$offset
			)
		) ?: array();

		// Private replies tombstone per-viewer (1.9.0) — one post fetch for the
		// whole list, then O(1) per row. Same never-row-filter contract as the
		// block tombstone above.
		$viewer_id   = get_current_user_id();
		$parent_post = \Jetonomy\Models\Post::find( $post_id );
		foreach ( $rows as $row ) {
			self::apply_block_tombstone( $row, $blocked_ids );
			if ( $parent_post ) {
				self::apply_private_tombstone( $row, $parent_post, $viewer_id );
			}
		}

		return $rows;
	}

	/**
	 * Mark a reply as the accepted answer.
	 *
	 * The flip is one conditional UPDATE (`... AND is_accepted = 0`), so it
	 * is an atomic check-and-set: when two requests race, MySQL lets exactly
	 * one of them change the row. Callers use the return value to decide
	 * whether side effects (hooks, reputation) belong to them.
	 *
	 * Any other accepted reply on the same post is cleared afterwards, so a
	 * Q&A post keeps at most one accepted reply.
	 *
	 * @param int $id Reply ID.
	 * @return bool True when this call flipped the flag 0 -> 1.
	 */
	public static function mark_accepted( int $id ): bool {
		$reply = static::find( $id );
		if ( ! $reply ) {
			return false;
		}

		$won = self::set_accepted_flag( $id, 1 );

		$post_id = (int) $reply->post_id;
		if ( $won && $post_id > 0 ) {
			static::db()->query(
				static::db()->prepare(
					'UPDATE ' . static::table() . ' SET is_accepted = 0 WHERE post_id = %d AND is_accepted = 1 AND id <> %d',
					$post_id,
					$id
				)
			);
		}

		return $won;
	}

	/**
	 * Clear the accepted flag on a reply (reverse of mark_accepted()).
	 *
	 * Same atomic check-and-set as mark_accepted().
	 *
	 * @param int $id Reply ID.
	 * @return bool True when this call flipped the flag 1 -> 0.
	 */
	public static function unmark_accepted( int $id ): bool {
		return self::set_accepted_flag( $id, 0 );
	}

	/**
	 * Flip is_accepted only if it currently holds the opposite value.
	 *
	 * @param int $id    Reply ID.
	 * @param int $value 1 to accept, 0 to clear.
	 * @return bool True when exactly this call changed the row.
	 */
	private static function set_accepted_flag( int $id, int $value ): bool {
		$changed = static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET is_accepted = %d WHERE id = %d AND is_accepted = %d',
				$value,
				$id,
				1 - $value
			)
		);
		if ( 1 !== (int) $changed ) {
			return false;
		}
		self::bust_thread( (int) ( static::find( $id )->post_id ?? 0 ) );
		return true;
	}

	/**
	 * Whether accepting an answer on this topic would succeed for the viewer:
	 * the topic author or anyone who can close posts in the space (the REST
	 * gate in Replies_Controller::accept_reply()), not silenced or banned, in a
	 * Q&A space (accept_as_answer()'s guards). One rule for the REST
	 * viewer_can_accept flag and the Accept button, so neither offers an
	 * accept that fails.
	 *
	 * @param int         $user_id Viewer.
	 * @param object      $post    Topic row.
	 * @param object|null $space   The topic's space when the caller has it.
	 */
	public static function viewer_can_accept( int $user_id, object $post, ?object $space = null ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$space = $space ?? Space::find( (int) $post->space_id );
		return $space && 'qa' === ( $space->type ?? '' )
			&& ( (int) $post->author_id === $user_id
				|| \Jetonomy\Permissions\Permission_Engine::can( $user_id, 'close_posts', (int) $post->space_id ) )
			&& ! \Jetonomy\Permissions\Permission_Engine::restriction_error( $user_id, 'close_posts', (int) $post->space_id );
	}

	/**
	 * Accept a reply as its post's answer - the one "accept" transaction.
	 *
	 * Writes both sides (reply is_accepted + post accepted_reply_id /
	 * is_resolved), fires jetonomy_reply_accepted (Notifier, Pro badges) and
	 * awards the reply author. REST and WP-CLI both call this, so the reply's own
	 * is_accepted flag is always set.
	 *
	 * Authorization is the caller's job (REST: post author or close_posts;
	 * CLI: whoever runs it). Idempotent, also under concurrency: only the
	 * request whose conditional UPDATE flips is_accepted 0 -> 1 fires the
	 * hook and awards, so a double tap or a retried request arriving while
	 * the first is still running cannot award +15 twice.
	 *
	 * @param int $id       Reply ID.
	 * @param int $actor_id Who accepted (0 = system/CLI). No self-award.
	 * @return true|\WP_Error
	 */
	public static function accept_as_answer( int $id, int $actor_id ) {
		$reply = static::find( $id );
		if ( ! $reply ) {
			return new \WP_Error( 'jetonomy_not_found', sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s not found.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ), array( 'status' => 404 ) );
		}
		$post = Post::find( (int) $reply->post_id );
		if ( ! $post ) {
			return new \WP_Error( 'jetonomy_not_found', sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s not found.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ), array( 'status' => 404 ) );
		}

		// Accepting is a write: a silenced or banned member cannot, topic author or not.
		$restricted = \Jetonomy\Permissions\Permission_Engine::restriction_error( $actor_id, 'close_posts', (int) $post->space_id );
		if ( $restricted ) {
			return $restricted;
		}

		// A trashed or unpublished reply, or one inside such a topic, cannot
		// become the accepted answer (409). Shared by REST and WP-CLI.
		$live = \Jetonomy\Permissions\Content_Gate::target_is_live( 'reply', $id );
		if ( is_wp_error( $live ) ) {
			return $live;
		}

		// Accepted answers are a Q&A workflow. Other space types read
		// is_resolved differently (Ideas roadmap) or not at all.
		$space = Space::find( (int) $post->space_id );
		if ( ! $space || 'qa' !== ( $space->type ?? '' ) ) {
			return new \WP_Error(
				'jetonomy_not_qa_space',
				sprintf( /* translators: %s: the plural Space label, lowercase. */ __( 'Accepted answers only apply to Q&A %s.', 'jetonomy' ), \Jetonomy\space_label( true, true ) ),
				array( 'status' => 400 )
			);
		}

		if ( ! self::mark_accepted( $id ) ) {
			// Already accepted (earlier or by a concurrent request). Heal a
			// post row that lost its pointer, but award nothing.
			if ( (int) ( $post->accepted_reply_id ?? 0 ) !== $id ) {
				Post::accept_reply( (int) $post->id, $id );
			}
			return true;
		}

		Post::accept_reply( (int) $post->id, $id );

		/**
		 * Fires after a reply is marked as the accepted answer.
		 *
		 * @since 1.0.0
		 *
		 * @param int $reply_id Accepted reply ID.
		 * @param int $post_id  Parent post ID.
		 */
		do_action( 'jetonomy_reply_accepted', $id, (int) $post->id );

		$author_id = (int) $reply->author_id;
		if ( $author_id && $author_id !== $actor_id ) {
			UserProfile::find_or_create( $author_id );
			\Jetonomy\Trust\Reputation::award(
				$author_id,
				'reply_accepted',
				array(
					'object_type' => 'reply',
					'object_id'   => $id,
				)
			);
		}

		return true;
	}

	/**
	 * Reverse of accept_as_answer(): clear both sides, fire
	 * jetonomy_reply_unaccepted, revoke the acceptance reputation.
	 *
	 * @param int $id       Reply ID.
	 * @param int $actor_id Who un-accepted (0 = system/CLI). No self-revoke.
	 * @return true|\WP_Error
	 */
	public static function unaccept_as_answer( int $id, int $actor_id ) {
		$reply = static::find( $id );
		if ( ! $reply ) {
			return new \WP_Error( 'jetonomy_not_found', sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s not found.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ), array( 'status' => 404 ) );
		}
		$post = Post::find( (int) $reply->post_id );
		if ( ! $post ) {
			return new \WP_Error( 'jetonomy_not_found', sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s not found.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ), array( 'status' => 404 ) );
		}

		// Accepting is a write: a silenced or banned member cannot, topic author or not.
		$restricted = \Jetonomy\Permissions\Permission_Engine::restriction_error( $actor_id, 'close_posts', (int) $post->space_id );
		if ( $restricted ) {
			return $restricted;
		}

		$author_id = (int) $reply->author_id;
		// Atomic: of N concurrent un-accepts only one flips the row, so the
		// revoke cannot run twice.
		if ( ! self::unmark_accepted( $id ) ) {
			return new \WP_Error(
				'jetonomy_not_accepted',
				__( 'Not the accepted answer.', 'jetonomy' ),
				array( 'status' => 400 )
			);
		}

		Post::clear_accepted_reply( (int) $post->id );

		/**
		 * Fires after a reply loses its accepted-answer mark.
		 *
		 * @since 1.4.4
		 *
		 * @param int $reply_id Reply ID.
		 * @param int $post_id  Parent post ID.
		 */
		do_action( 'jetonomy_reply_unaccepted', $id, (int) $post->id );

		if ( $author_id && $author_id !== $actor_id ) {
			\Jetonomy\Trust\Reputation::revoke(
				$author_id,
				'reply_accepted',
				array(
					'object_type' => 'reply',
					'object_id'   => $id,
				)
			);
		}

		return true;
	}

	/**
	 * Return the highest reply id for a post (1.4.0 C.5 fallback for posts
	 * whose Post row didn't keep last_reply_id in sync).
	 *
	 * @param int $post_id
	 * @return int 0 when the post has no replies.
	 */
	public static function latest_id_for_post( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		return (int) static::db()->get_var(
			static::db()->prepare(
				'SELECT MAX(id) FROM ' . static::table() . ' WHERE post_id = %d',
				$post_id
			)
		);
	}

	/**
	 * Count replies for a given post.
	 *
	 * @param int $post_id
	 * @return int
	 */
	public static function count_by_post( int $post_id ): int {
		return (int) static::db()->get_var(
			static::db()->prepare(
				// status = 'publish', not every row. This is the total the REST
				// replies collection reports and the value Post::merge_into()
				// copies onto the merge target, and counting trashed, spammed
				// and pending rows made both wrong: the endpoint advertised a
				// total it would never return, so `has_more` stayed true and a
				// client paged forever against an empty tail. Matches
				// Recount::run(), which defines reply_count the same way.
				'SELECT COUNT(*) FROM ' . static::table() . " WHERE post_id = %d AND status = 'publish'",
				$post_id
			)
		);
	}

	/**
	 * List replies in the given moderation statuses, newest first, paginated.
	 *
	 * Mirrors Post::list_by_status() so the REST moderation queue and the
	 * wp-admin Moderation screen share one implementation. Served by the
	 * status_created (status, created_at) index.
	 *
	 * @param string[]                            $statuses  One or more of publish|pending|draft|spam|trash.
	 * @param int                                 $limit     Max rows.
	 * @param int                                 $offset    Pagination offset.
	 * @param int[]|array{skip_spaces:int[]}|null $space_ids Limit to replies whose POST lives in these
	 *                              spaces, or null for every space.
	 * @return object[]
	 */
	public static function list_by_status( array $statuses, int $limit = 20, int $offset = 0, ?array $space_ids = null ): array {
		$statuses = array_values( array_filter( array_map( 'strval', $statuses ) ) );
		if ( empty( $statuses ) ) {
			return array();
		}
		$scope = static::space_scope_sql( $space_ids );
		if ( null === $scope ) {
			return array();
		}
		$table        = static::table();
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$params       = array_merge( $statuses, $scope['params'], array( $limit, $offset ) );

		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables trusted, $placeholders and $scope['sql'] are lists of %s / %d.
				"SELECT r.* FROM {$table} r{$scope['join']} WHERE r.status IN ({$placeholders}){$scope['sql']} ORDER BY r.created_at DESC, r.id DESC LIMIT %d OFFSET %d",
				...$params
			)
		) ?: array();
	}

	/**
	 * Build the optional space filter shared by the two status queries.
	 *
	 * Unlike Post, jt_replies carries no space_id - a reply's space is its
	 * post's space - so scoping costs a join. It is a primary-key lookup on
	 * jt_posts, and status_created (status, created_at) still drives the
	 * outer scan, so the join adds one row fetch per candidate rather than
	 * changing the access path.
	 *
	 * The null-vs-empty distinction matters exactly as it does on Post: null
	 * means "no filter", an EMPTY array means "no spaces in scope" and must
	 * return nothing.
	 *
	 * @param int[]|array{skip_spaces:int[]}|null $space_ids
	 * @return array{join:string,sql:string,params:array<int,int>}|null Null = match nothing.
	 */
	protected static function space_scope_sql( ?array $space_ids ): ?array {
		if ( null === $space_ids ) {
			return array(
				'join'   => '',
				'sql'    => '',
				'params' => array(),
			);
		}
		$posts = \Jetonomy\table( 'posts' );
		// array( 'skip_spaces' => ids ): every space but these, as Post::space_scope_sql().
		if ( isset( $space_ids['skip_spaces'] ) ) {
			$skip = array_values( array_unique( array_filter( array_map( 'absint', (array) $space_ids['skip_spaces'] ) ) ) );
			return array(
				'join'   => $skip ? " INNER JOIN {$posts} p ON p.id = r.post_id" : '',
				'sql'    => $skip ? ' AND p.space_id NOT IN (' . implode( ', ', array_fill( 0, count( $skip ), '%d' ) ) . ')' : '',
				'params' => $skip,
			);
		}
		// Any other keyed array is a malformed scope: match nothing rather than
		// coerce it into space ids (fail closed - a moderator filter must never
		// silently widen).
		if ( array_filter( array_keys( $space_ids ), 'is_string' ) ) {
			return null;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) );
		if ( empty( $ids ) ) {
			return null;
		}

		return array(
			'join'   => " INNER JOIN {$posts} p ON p.id = r.post_id",
			'sql'    => ' AND p.space_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
			'params' => $ids,
		);
	}

	/**
	 * Count replies in the given moderation statuses via COUNT(*).
	 *
	 * @param string[]                            $statuses
	 * @param int[]|array{skip_spaces:int[]}|null $space_ids Limit to replies whose POST lives in these
	 *                              spaces, or null for every space.
	 * @return int
	 */
	public static function count_by_status( array $statuses, ?array $space_ids = null ): int {
		$statuses = array_values( array_filter( array_map( 'strval', $statuses ) ) );
		if ( empty( $statuses ) ) {
			return 0;
		}
		$scope = static::space_scope_sql( $space_ids );
		if ( null === $scope ) {
			return 0;
		}
		$table        = static::table();
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		return (int) static::db()->get_var(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables trusted, $placeholders and $scope['sql'] are lists of %s / %d.
				"SELECT COUNT(*) FROM {$table} r{$scope['join']} WHERE r.status IN ({$placeholders}){$scope['sql']}",
				...array_merge( $statuses, $scope['params'] )
			)
		);
	}

	/**
	 * Who wrote each row, and whether anonymously - just those columns, in
	 * chunks, for screens that only need to mask an anonymous author (the
	 * Activity Log export can hold tens of thousands of ids).
	 *
	 * @param int[] $ids Row IDs.
	 * @return array<int, object> id => object with id, author_id, is_anonymous.
	 */
	public static function authorship_by_ids( array $ids ): array {
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		$by_id = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows         = static::db()->get_results(
				static::db()->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table trusted, $placeholders is a list of %d.
					'SELECT id, author_id, is_anonymous FROM ' . static::table() . " WHERE id IN ({$placeholders})",
					...$chunk
				)
			) ?: array();
			foreach ( $rows as $row ) {
				$by_id[ (int) $row->id ] = $row;
			}
		}
		return $by_id;
	}

	/**
	 * Hydrate reply rows for a given set of IDs.
	 *
	 * Mirrors Post::list_by_ids(). The moderation queue starts from flags, so
	 * it knows the reply ids it needs before it needs the rows - batching them
	 * is what turns a per-row lookup into one indexed query.
	 *
	 * @param int[] $ids
	 * @return array<int,object> Keyed by reply id. Sparse: missing ids are absent.
	 */
	public static function list_by_ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table trusted, $placeholders is a list of %d.
				'SELECT * FROM ' . static::table() . " WHERE id IN ({$placeholders})",
				...$ids
			)
		) ?: array();

		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (int) $row->id ] = $row;
		}

		return $by_id;
	}

	/**
	 * Get replies as a threaded tree.
	 *
	 * Returns top-level replies with nested 'children' arrays.
	 * Max depth: 3 levels.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $sort    Sort order: 'oldest', 'newest', or 'best'.
	 * @param int    $limit   Max top-level replies to return (0 = all).
	 * @param int    $offset  Offset for top-level replies.
	 * @return array Threaded reply tree.
	 */
	public static function get_threaded( int $post_id, string $sort = self::DEFAULT_SORT, int $limit = 0, int $offset = 0 ): array {
		if ( $post_id <= 0 ) {
			return array();
		}

		/*
		 * The cached value is the RAW tree - no viewer state in it.
		 *
		 * This originally cached the finished tree, which was a
		 * confidentiality bug: build_threaded() applies per-viewer scrubbing
		 * (block tombstones, private-reply tombstones) and the key has no
		 * viewer component, so whoever primed the entry decided what everyone
		 * else saw for the rest of the TTL. Reproduced: an author primed a
		 * thread containing their own private reply and a LOGGED-OUT visitor
		 * read the private body straight out of that entry.
		 *
		 * Caching raw and scrubbing per read also fixes the other direction -
		 * a block now takes effect on the next view instead of waiting out a
		 * TTL, which is what the caching gate demands.
		 */
		$raw = Cache::remember(
			sprintf(
				'reply_thread_raw:%d:%d:%s:%d:%d',
				$post_id,
				self::thread_version( $post_id ),
				$sort,
				$limit,
				$offset
			),
			static fn () => self::build_threaded( $post_id, $sort, $limit, $offset ),
			120
		);

		return self::apply_viewer_state( self::clone_tree( $raw ), $post_id );
	}

	/**
	 * Deep-copy a cached tree before anything is allowed to touch it.
	 *
	 * Not defensive padding: wp_cache_get() can hand back the SAME object
	 * graph it is holding - the runtime layer in front of a persistent backend
	 * does exactly that - so scrubbing in place would write the viewer's
	 * tombstones into the cached entry and hand them to the next reader. That
	 * is the original bug wearing a different hat, and it would only show up
	 * on installs with a drop-in.
	 *
	 * @param object[] $nodes Raw tree.
	 * @return object[] An independent copy.
	 */
	private static function clone_tree( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			$copy = clone $node;
			if ( ! empty( $copy->children ) && is_array( $copy->children ) ) {
				$copy->children = self::clone_tree( $copy->children );
			}
			$out[] = $copy;
		}

		return $out;
	}

	/**
	 * Apply everything that depends on WHO is asking.
	 *
	 * Runs on every read, against freshly resolved state, so nothing here is
	 * ever shared between viewers or held past a change.
	 *
	 * @param object[] $nodes   Tree copy, safe to mutate.
	 * @param int      $post_id Parent post, for the private-reply rule.
	 * @return object[]
	 */
	private static function apply_viewer_state( array $nodes, int $post_id ): array {
		$viewer_id   = get_current_user_id();
		$blocked_ids = BlockedUser::blocked_ids( $viewer_id );
		$parent_post = Post::find( $post_id );

		self::scrub_tree( $nodes, $blocked_ids, $parent_post, $viewer_id, array(), \Jetonomy\Privacy::hidden_author_ids( $viewer_id ) );

		return $nodes;
	}

	/**
	 * Walk a tree applying both tombstone passes at every depth.
	 *
	 * @param object[]    $nodes       Nodes to scrub, by reference.
	 * @param int[]       $blocked_ids Authors this viewer has blocked.
	 * @param object|null $parent_post Parent post, or null when it is gone.
	 * @param int         $viewer_id   Current viewer.
	 * @param int[]       $above       Authors of the private replies above these nodes.
	 * @param int[]       $paused      Authors whose account is paused for deletion: their text is withheld the way a
	 *                                 private reply's is, and the node stays so the answers under it keep their place.
	 */
	private static function scrub_tree( array &$nodes, array $blocked_ids, ?object $parent_post, int $viewer_id, array $above = array(), array $paused = array() ): void {
		foreach ( $nodes as $node ) {
			// Answers to a private reply are private even when an old row was never flagged (before 2.2.0): treated so at
			// render, until the backfill has written the flag. The authors above are handed down, so a tree costs no
			// extra query.
			if ( $above && $node instanceof \stdClass ) {
				$node->is_private               = 1;
				$node->private_ancestor_authors = $above;
			}
			if ( $parent_post instanceof \stdClass && $node instanceof \stdClass ) {
				self::apply_private_tombstone( $node, $parent_post, $viewer_id );
			}
			self::apply_block_tombstone( $node, $blocked_ids );
			if ( $paused && in_array( (int) ( $node->author_id ?? 0 ), $paused, true ) ) {
				$node->is_private_hidden = true;
				$node->content           = '';
				$node->content_plain     = '';
			}

			if ( ! empty( $node->children ) && is_array( $node->children ) ) {
				$below = ! empty( $node->is_private ) ? array_merge( array( (int) ( $node->author_id ?? 0 ) ), $above ) : array();
				self::scrub_tree( $node->children, $blocked_ids, $parent_post, $viewer_id, $below, $paused );
			}
		}
	}

	/**
	 * Current cache namespace for one post's threaded reads.
	 *
	 * A thread is cached once per (sort, limit, offset) combination, so a new
	 * reply would otherwise have to invalidate a key set nobody can enumerate.
	 * Versioning sidesteps that: every variant carries the version in its key,
	 * and bumping the version orphans all of them at once.
	 *
	 * When the counter is MISSING it seeds from time() rather than from 1. If
	 * it reset to 1 - because the key expired or Redis was flushed - entries
	 * written under the previous life of version 1 would still be inside their
	 * own TTL and would come back as hits. A timestamp can never collide with
	 * a namespace that has already been used.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function thread_version( int $post_id ): int {
		$key     = 'reply_thread_ver:' . $post_id;
		$version = Cache::get( $key );

		if ( ! is_numeric( $version ) ) {
			$version = time();
			Cache::set( $key, $version, 0 );
		}

		return (int) $version;
	}

	/**
	 * Give parentless replies the parent they should have had, in one write.
	 *
	 * For importers repairing threading on rows an older release created flat.
	 * Only a NULL parent is filled, and only with a reply on the same post, so
	 * a reply that has been re-threaded or moved since is never overwritten.
	 *
	 * @param array<int,int> $parents Reply id => parent reply id.
	 * @return int Replies changed.
	 */
	public static function fill_missing_parents( array $parents ): int {
		$parents = array_filter(
			array_map( 'intval', $parents ),
			static fn( int $parent, $id ): bool => $parent > 0 && $parent !== (int) $id,
			ARRAY_FILTER_USE_BOTH
		);
		if ( ! $parents ) {
			return 0;
		}

		$db    = static::db();
		$table = static::table();
		$ids   = array_unique( array_merge( array_keys( $parents ), array_values( $parents ) ) );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name + placeholder list.
		$rows = $db->get_results( $db->prepare( "SELECT id, post_id, parent_id FROM {$table} WHERE id IN ({$in})", ...$ids ), OBJECT_K );

		$case    = '';
		$args    = array();
		$targets = array();
		$posts   = array();
		foreach ( $parents as $id => $parent ) {
			$child = $rows[ $id ] ?? null;
			if ( ! $child || null !== $child->parent_id || ! isset( $rows[ $parent ] ) || $rows[ $parent ]->post_id !== $child->post_id ) {
				continue;
			}
			$case     .= ' WHEN %d THEN %d';
			$args[]    = (int) $id;
			$args[]    = $parent;
			$targets[] = (int) $id;

			$posts[ (int) $child->post_id ] = true;
		}
		if ( ! $targets ) {
			return 0;
		}

		$in = implode( ',', array_fill( 0, count( $targets ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name, CASE arms and placeholder list.
		$changed = (int) $db->query( $db->prepare( "UPDATE {$table} SET parent_id = CASE id{$case} END WHERE id IN ({$in}) AND parent_id IS NULL", ...$args, ...$targets ) );

		foreach ( array_keys( $posts ) as $post_id ) {
			self::bust_thread( $post_id );
		}

		return $changed;
	}

	/**
	 * Invalidate every cached threaded read for a post.
	 *
	 * Called on every reply write. Bumping past the current value rather than
	 * incrementing keeps it monotonic even if two writers race.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function bust_thread( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		Cache::set( 'reply_thread_ver:' . $post_id, max( time(), self::thread_version( $post_id ) + 1 ), 0 );

		// The post row carries reply_count / last_reply_at, which this write
		// has just changed.
		Post::bust_cache( $post_id );
	}

	/**
	 * Uncached body of get_threaded().
	 *
	 * @param int    $post_id Post ID.
	 * @param string $sort    Sort order.
	 * @param int    $limit   Max top-level replies (0 = all).
	 * @param int    $offset  Offset for top-level replies.
	 * @return array Threaded reply tree.
	 */
	private static function build_threaded( int $post_id, string $sort = self::DEFAULT_SORT, int $limit = 0, int $offset = 0 ): array {
		// SQL-side pagination: one bounded top-level page, then the page's descendants
		// level by level, so a 500-reply topic does not transfer every longtext body to
		// render 30. Behavior contracts:
		// - DEFAULT_SORT ordering stays byte-identical to page_of()'s
		// correlated COUNT (created_at ASC, id ASC) — the deep-link
		// contract the journey test asserts, incl. tied created_at.
		// - 'newest'/'best' carry explicit id tiebreaks; without them a
		// LIMIT/OFFSET repeats or skips tied rows between pages (the
		// classic paging bug). Note 'best' pages can shift
		// as votes land mid-pagination, which a whole-thread snapshot
		// would not do; this is accepted.
		// - Children always render oldest-first regardless of top sort.
		// - ORPHANS RENDER AS ROOTS. A published reply whose parent row is missing,
		// pending, spammed or trashed would be unreachable (the level walk starts at
		// parent_id 0 and never descends to it) yet still counted, so a topic would
		// advertise "3 replies" and render none. Resolved at READ time via the LEFT JOIN
		// below rather than by reparenting rows on delete: restore the parent and the
		// thread nests again, with nothing rewritten.
		$order_by = 'created_at ASC, id ASC';
		if ( 'newest' === $sort ) {
			$order_by = 'created_at DESC, id DESC';
		} elseif ( 'best' === $sort ) {
			$order_by = 'vote_score DESC, created_at ASC, id ASC';
		}

		// Same ordering, qualified for the aliased top-level query below.
		$order_by_qualified = str_replace( ', ', ', r.', $order_by );

		// `p.id IS NULL` is the orphan arm: the parent is gone or not published,
		// so this row IS a root for rendering purposes. The join runs on
		// post_parent (post_id,parent_id), so it is an index lookup per row.
		$t       = static::table();
		$top_sql = "SELECT r.* FROM {$t} r"
			. " LEFT JOIN {$t} p ON p.id = r.parent_id AND p.post_id = r.post_id AND p.status = 'publish'"
			. " WHERE r.post_id = %d AND r.status = 'publish'"
			. ' AND ( r.parent_id IS NULL OR r.parent_id = 0 OR p.id IS NULL )'
			. " ORDER BY r.{$order_by_qualified}";
		$params  = array( $post_id );
		if ( $limit > 0 ) {
			$top_sql .= ' LIMIT %d OFFSET %d';
			$params[] = $limit;
			$params[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$top = static::db()->get_results( static::db()->prepare( $top_sql, $params ) ) ?: array();

		if ( empty( $top ) ) {
			return array();
		}

		// Descendants of THIS page's top-level rows, one query per depth
		// level. Nesting is unbounded in the data model (the depth cap only
		// caps the CSS label), so a single parent_id IN (top ids) fetch would
		// silently drop grandchildren — the level loop walks until a level
		// comes back empty. post_id stays in the predicate so the
		// post_created index serves it (jt_replies has no parent_id index).
		// Termination is guaranteed by the seen-id dedupe below: every level
		// holds only never-before-seen ids and the row set is finite, so even
		// corrupt cyclic parent_id data cannot loop.
		$all       = $top;
		$level_ids = array_map( static fn( $r ) => (int) $r->id, $top );
		$seen_ids  = array_flip( $level_ids );

		while ( ! empty( $level_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $level_ids ), '%d' ) );
			// Children always oldest-first (created_at ASC, id ASC), the order build_tree()
			// consumes.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$children = static::db()->get_results(
				static::db()->prepare(
					'SELECT * FROM ' . static::table()
						. " WHERE post_id = %d AND status = 'publish' AND parent_id IN ({$placeholders})"
						. ' ORDER BY created_at ASC, id ASC',
					array_merge( array( $post_id ), $level_ids )
				)
			) ?: array();

			$level_ids = array();
			foreach ( $children as $child ) {
				$cid = (int) $child->id;
				if ( isset( $seen_ids[ $cid ] ) ) {
					continue; // Corrupt self/cyclic parent_id — never re-walk.
				}
				$seen_ids[ $cid ] = true;
				$all[]            = $child;
				$level_ids[]      = $cid;
			}
		}

		// Build tree: group by parent_id. Top-level rows land in $by_parent[0]
		// in SQL order, so build_tree() emits the final ordering directly —
		// no post-sort, no post-slice.
		// A row selected as a ROOT by the top query is grouped under 0 even when
		// it still carries a parent_id. That is the orphan case: its parent is
		// missing or not published, so there is no bucket for it to be emitted
		// from, and grouping it by its dangling parent_id is what made it
		// invisible while still being counted.
		$top_ids   = array_flip( array_map( static fn( $r ) => (int) $r->id, $top ) );
		$by_parent = array();
		foreach ( $all as $reply ) {
			$pid                 = isset( $top_ids[ (int) $reply->id ] ) ? 0 : (int) ( $reply->parent_id ?? 0 );
			$by_parent[ $pid ][] = $reply;
		}

		/*
		 * NOTHING viewer-dependent happens here. Block tombstones and private-reply
		 * tombstones run in apply_viewer_state(), after the cache, so one viewer's
		 * permissions are never baked into an entry every other viewer reads.
		 *
		 * If you are adding something that calls get_current_user_id(), it
		 * does not belong in this method.
		 */

		// Recursively attach children (depth label capped at 3).
		return self::build_tree( $by_parent, 0, 0, 3 );
	}

	/**
	 * Reply ids the single-post view is rendering this request, per post
	 * (paged tree + off-page accepted answer). Published by the view so
	 * hook-driven batch primes (Pro reactions on jetonomy_before_replies)
	 * can scope to the rendered set without a new public hook
	 * carrying ids. Request-scope by nature; empty on non-view requests,
	 * in which case consumers keep their per-row fallback.
	 *
	 * @var array<int, int[]>
	 */
	private static array $rendered_ids = array();

	/**
	 * Record the reply ids a view is about to render for a post.
	 *
	 * @param int   $post_id Parent post id.
	 * @param int[] $ids     Rendered reply ids.
	 */
	public static function set_rendered_ids( int $post_id, array $ids ): void {
		self::$rendered_ids[ $post_id ] = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Reply ids the current request's view renders for a post ([] if unknown).
	 *
	 * @param int $post_id Parent post id.
	 * @return int[]
	 */
	public static function rendered_ids( int $post_id ): array {
		return self::$rendered_ids[ $post_id ] ?? array();
	}

	/**
	 * Whether a reply id appears anywhere in a threaded tree (any nesting depth).
	 *
	 * Canonical membership test for a `get_threaded()` result so callers don't
	 * each hand-roll a recursive walker. Used by the single-post view to decide
	 * whether the Q&A accepted-answer callout is a duplicate of an inline reply
	 * on the current page.
	 *
	 * @param array $tree Threaded nodes (each may carry a ->children array).
	 * @param int   $id   Reply id to search for.
	 * @return bool
	 */
	public static function tree_contains( array $tree, int $id ): bool {
		foreach ( $tree as $node ) {
			if ( (int) $node->id === $id ) {
				return true;
			}
			if ( ! empty( $node->children ) && self::tree_contains( $node->children, $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Recursively build threaded tree from grouped replies.
	 *
	 * Blocked-author replies are tombstoned, NOT dropped: dropping a node
	 * whose id is some other (innocent) reply's parent_id would orphan that
	 * entire subtree, silently hiding replies from users the viewer never
	 * blocked. See self::apply_block_tombstone().
	 *
	 * @param array $by_parent   Replies grouped by parent_id.
	 * @param int   $parent_id   Current parent ID.
	 * @param int   $depth       Current depth.
	 * @param int   $max_depth   Maximum nesting depth.
	 * @param int[] $blocked_ids Viewer's blocked author ids (loaded once by the caller).
	 * @return array Nested reply nodes.
	 */
	private static function build_tree( array &$by_parent, int $parent_id, int $depth, int $max_depth, array $blocked_ids = array() ): array {
		if ( ! isset( $by_parent[ $parent_id ] ) ) {
			return array();
		}

		$nodes = array();
		foreach ( $by_parent[ $parent_id ] as $reply ) {
			$reply->depth    = $depth;
			$reply->children = array();

			self::apply_block_tombstone( $reply, $blocked_ids );

			if ( $depth < $max_depth ) {
				$reply->children = self::build_tree( $by_parent, (int) $reply->id, $depth + 1, $max_depth, $blocked_ids );
			} else {
				// At max depth, flatten further children at the same level.
				$reply->children = self::build_tree( $by_parent, (int) $reply->id, $depth, $max_depth, $blocked_ids );
			}

			$nodes[] = $reply;
		}

		return $nodes;
	}

	/**
	 * Mark + scrub a reply row authored by a user the viewer has blocked.
	 *
	 * The reply-shaped call into the one tombstone —
	 * {@see BlockedUser::apply_tombstone()}. A reply has no title, so only the
	 * body fields are emptied; the reply-card partial then renders "Content
	 * hidden — you blocked this user" instead of the body.
	 *
	 * Kept as a named seam because callers outside this model use it:
	 * get_threaded()'s tree builder and the off-page Q&A accepted-answer
	 * callout (single-post.php), which fetches its reply via Reply::find()
	 * instead of the tree and must get the same treatment.
	 *
	 * @param object $reply       Reply row, mutated in place.
	 * @param int[]  $blocked_ids Viewer's blocked author ids.
	 */
	public static function apply_block_tombstone( object $reply, array $blocked_ids ): void {
		BlockedUser::apply_tombstone( $reply, $blocked_ids, array( 'content', 'content_plain' ) );
	}

	/**
	 * Tombstone a PRIVATE reply for an unauthorized viewer (1.9.0).
	 *
	 * Same shape as the blocked-author tombstone and for the same reasons:
	 * the row stays in the payload (children keep their parent, counts and
	 * reply_permalink() page math stay viewer-independent) but its text is
	 * withheld. Sets ->is_private_hidden which the REST serializer and
	 * reply-card template branch on.
	 *
	 * @param \stdClass $reply     Reply row (mutated in place).
	 * @param \stdClass $post      Parent post row.
	 * @param int       $viewer_id Viewer user ID (0 for guests).
	 */
	public static function apply_private_tombstone( \stdClass $reply, \stdClass $post, int $viewer_id ): void {
		if ( empty( $reply->is_private ) ) {
			return;
		}
		if ( \Jetonomy\Permissions\Permission_Engine::can_read_reply( $viewer_id, $reply, $post ) ) {
			return;
		}
		$reply->is_private_hidden = true;
		$reply->content           = '';
		$reply->content_plain     = '';
	}

	/**
	 * Whether a reply row is private (one primary-key read).
	 *
	 * @param int $id Reply ID.
	 */
	private static function is_private_row( int $id ): bool {
		return ! empty( self::find( $id )->is_private );
	}

	/**
	 * Make every answer under a reply private, level by level, through update() so each copy refreshes.
	 *
	 * @param int $id Reply that just became private.
	 */
	private static function make_children_private( int $id ): void {
		$ids = static::db()->get_col(
			static::db()->prepare(
				'SELECT id FROM ' . static::table() . ' WHERE parent_id = %d AND is_private = 0 LIMIT 500',
				$id
			)
		);
		foreach ( $ids as $child ) {
			self::update( (int) $child, array( 'is_private' => 1 ) );
		}
	}

	/**
	 * Flag the answers under private replies for the next slice of topics (Private_Reply_Backfill).
	 *
	 * @param int $after_post Last topic id handled.
	 * @param int $topics     Topics to take.
	 * @return int|null Last topic id handled, or null when no topic is left.
	 */
	public static function flag_private_answers_after( int $after_post, int $topics ): ?int {
		$db       = static::db();
		$post_ids = array_map(
			'intval',
			$db->get_col(
				$db->prepare(
					'SELECT DISTINCT post_id FROM ' . static::table() . ' WHERE is_private = 1 AND post_id > %d ORDER BY post_id LIMIT %d',
					$after_post,
					$topics
				)
			)
		);
		if ( ! $post_ids ) {
			return null;
		}
		foreach ( $post_ids as $post_id ) {
			// Level by level: the private ids of the topic, then their unflagged answers, until none is left.
			$level = array_map( 'intval', $db->get_col( $db->prepare( 'SELECT id FROM ' . static::table() . ' WHERE post_id = %d AND is_private = 1', $post_id ) ) );
			for ( $guard = 0; $level && $guard < 50; ++$guard ) {
				$in    = implode( ',', $level );
				$level = array_map( 'intval', $db->get_col( $db->prepare( 'SELECT id FROM ' . static::table() . " WHERE post_id = %d AND is_private = 0 AND parent_id IN ({$in})", $post_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are cast to int.
				foreach ( $level as $id ) {
					self::update( $id, array( 'is_private' => 1 ) );
				}
			}
		}
		return (int) end( $post_ids );
	}

	/**
	 * Authors of the private replies a reply descends from, nearest first.
	 *
	 * Their conversation continues under their own reply, so they may read the answers to it even though the
	 * answers are private. Memoised per request; bounded depth.
	 *
	 * @param object $reply Reply row (needs parent_id).
	 * @return int[]
	 */
	public static function private_ancestor_authors( object $reply ): array {
		if ( isset( $reply->private_ancestor_authors ) && is_array( $reply->private_ancestor_authors ) ) {
			return $reply->private_ancestor_authors; // Handed down by scrub_tree(): no query at all.
		}
		$authors = array();
		$parent  = (int) ( $reply->parent_id ?? 0 );
		for ( $depth = 0; $parent > 0 && $depth < 20; ++$depth ) {
			$row = self::find( $parent );
			if ( ! $row || empty( $row->is_private ) ) {
				break;
			}
			$authors[] = (int) ( $row->author_id ?? 0 );
			$parent    = (int) ( $row->parent_id ?? 0 );
		}
		return $authors;
	}

	/**
	 * Set the privacy flag on a reply. Mirrors Post::set_private.
	 *
	 * @param int  $id         Reply ID.
	 * @param bool $is_private New privacy state.
	 * @return bool
	 */
	public static function set_private( int $id, bool $is_private ): bool {
		return true === self::update( $id, array( 'is_private' => $is_private ? 1 : 0 ) );
	}

	/**
	 * What the current viewer may see of a member's replies, as SQL on r (replies), p (topics) and sp (spaces).
	 *
	 * @return array{0:string,1:array} SQL starting with ' AND', or '', and its params.
	 */
	private static function profile_gate_sql(): array {
		[ $space_vis_sql, $space_vis_params ] = \Jetonomy\Models\Space::content_visibility_sql( get_current_user_id(), 'sp' );
		[ $priv_sql, $priv_params ]           = \Jetonomy\Permissions\Read_Visibility::post_clause( null, 'p' );

		$gate_sql    = '';
		$gate_params = array();
		if ( '1=1' !== $space_vis_sql ) {
			$gate_sql   .= ' AND ' . $space_vis_sql;
			$gate_params = array_merge( $gate_params, $space_vis_params );
		}
		if ( '' !== $priv_sql ) {
			$gate_sql   .= ' AND ' . $priv_sql;
			$gate_params = array_merge( $gate_params, $priv_params );
		}

		// Hide replies from users the viewer has blocked. no-op for guests/no-blocks.
		[ $block_sql ] = BlockedUser::exclusion_sql( get_current_user_id(), 'r', 'author_id' );
		if ( '' !== $block_sql ) {
			$gate_sql .= ' AND ' . $block_sql;
		}

		return array( $gate_sql, $gate_params );
	}

	/**
	 * How many replies list_by_user() pages through, for several members in one query (KEY author_created).
	 *
	 * @since 2.2.3
	 * @param int[] $user_ids Author user IDs.
	 * @return array<int,int> Author id => replies the viewer sees listed; authors with none are left out.
	 */
	public static function count_by_users( array $user_ids ): array {
		$in = implode( ',', array_map( 'intval', $user_ids ) );
		if ( '' === $in ) {
			return array();
		}
		$posts_tbl  = \Jetonomy\table( 'posts' );
		$spaces_tbl = \Jetonomy\table( 'spaces' );

		[ $gate_sql, $gate_params ] = self::profile_gate_sql();

		$sql = 'SELECT r.author_id, COUNT(*) AS n FROM ' . static::table() . " r
			LEFT JOIN {$posts_tbl} p ON p.id = r.post_id
			LEFT JOIN {$spaces_tbl} sp ON sp.id = p.space_id
			WHERE r.author_id IN ({$in}) AND r.status = 'publish' AND p.status = 'publish' AND r.is_anonymous = 0{$gate_sql} GROUP BY r.author_id";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers cast above, literal SQL and bound values.
		$rows = static::db()->get_results( $gate_params ? static::db()->prepare( $sql, ...$gate_params ) : $sql );
		return array_map( 'intval', array_column( $rows ?: array(), 'n', 'author_id' ) );
	}

	/**
	 * List published replies by a specific user, with parent post info.
	 *
	 * Anonymous replies (is_anonymous = 1) are always excluded, including from
	 * the author's own profile: surfacing them here — even to the author
	 * themselves — would deanonymize the reply by correlating it to this
	 * identity, defeating the anonymity the space/activity views already mask.
	 *
	 * @param int $user_id  Author user ID.
	 * @param int $limit    Max rows.
	 * @param int $offset   Pagination offset.
	 * @return object[]
	 */
	public static function list_by_user( int $user_id, int $limit = 20, int $offset = 0 ): array {
		$replies_tbl = static::table();
		$posts_tbl   = \Jetonomy\table( 'posts' );
		$spaces_tbl  = \Jetonomy\table( 'spaces' );

		// The parent topic must be published too: trashing a topic leaves its
		// replies 'publish', and they must not stay readable here.
		// Space-visibility + per-post is_private gate on the PARENT post: a
		// reply in a private/hidden space (or under a private post) must not
		// surface to non-member / non-author viewers of this user's profile.
		[ $gate_sql, $gate_params ] = self::profile_gate_sql();

		// post_content_plain gives feed-space topics (stored without a title) a
		// readable "on <excerpt>" line in the profile Replies tab.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT r.*, p.title AS post_title, p.slug AS post_slug, p.content_plain AS post_content_plain,
				        p.author_id AS post_author_id, p.space_id AS post_space_id, sp.slug AS space_slug, sp.title AS space_title
				 FROM {$replies_tbl} r
				 LEFT JOIN {$posts_tbl} p ON p.id = r.post_id
				 LEFT JOIN {$spaces_tbl} sp ON sp.id = p.space_id
				 WHERE r.author_id = %d AND r.status = 'publish' AND p.status = 'publish' AND r.is_anonymous = 0{$gate_sql}
				 ORDER BY r.created_at DESC, r.id DESC
				 LIMIT %d OFFSET %d",
				$user_id,
				...array_merge( $gate_params, array( $limit, $offset ) )
			)
		) ?: array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Private replies stay in the list (pagination stays even) but lose their body.
		foreach ( $rows as $row ) {
			$post = (object) array(
				'author_id' => (int) $row->post_author_id,
				'space_id'  => (int) $row->post_space_id,
			);
			self::apply_private_tombstone( $row, $post, get_current_user_id() );
		}
		return $rows;
	}

	/**
	 * Count top-level replies (parent_id IS NULL or 0).
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public static function count_top_level( int $post_id ): int {
		$t = static::table();

		// Counts ROOTS AS RENDERED, which now includes orphans - a published
		// reply whose parent is missing or not published. This is the mismatch
		// the card is named after: the counter said "(parent_id IS NULL OR 0)"
		// while build_threaded() walks down from those roots, so any orphan was
		// counted by neither and rendered by neither, and the thread advertised
		// replies it would not show. Same LEFT JOIN as build_threaded(), so the
		// number and the walk agree by construction rather than by two
		// independently-maintained predicates.
		return (int) static::db()->get_var(
			static::db()->prepare(
				"SELECT COUNT(*) FROM {$t} r"
				. " LEFT JOIN {$t} p ON p.id = r.parent_id AND p.post_id = r.post_id AND p.status = 'publish'"
				. " WHERE r.post_id = %d AND r.status = 'publish'"
				. ' AND ( r.parent_id IS NULL OR r.parent_id = 0 OR p.id IS NULL )',
				$post_id
			)
		);
	}

	/**
	 * Walk up to the top-level ancestor of a reply.
	 *
	 * A deep link to a nested reply has to page to wherever its top-level
	 * ancestor sits, because pagination slices the TOP-LEVEL list only
	 * (get_threaded()) — a child is rendered with its root, never on a page
	 * of its own.
	 *
	 * Iterative primary-key lookups rather than a recursive CTE: CTEs need
	 * MySQL 8 / MariaDB 10.2 and WordPress still supports 5.7. The chain is
	 * short in practice (build_tree() renders 3 levels and flattens below
	 * that), and MAX_ANCESTOR_HOPS bounds it regardless of stored depth so a
	 * corrupted parent cycle can never spin here.
	 *
	 * @param object $reply Reply row.
	 * @return object|null Top-level ancestor (may be $reply itself), or null if the chain is broken.
	 */
	public static function top_level_ancestor( object $reply ): ?object {
		$current = $reply;
		for ( $hops = 0; $hops < self::MAX_ANCESTOR_HOPS; $hops++ ) {
			$parent_id = (int) ( $current->parent_id ?? 0 );
			if ( ! $parent_id ) {
				return $current;
			}
			$parent = static::find( $parent_id );
			if ( ! $parent ) {
				// Orphaned child (parent deleted). It renders at top level in
				// the tree builder, so treat it as its own root.
				return $current;
			}
			$current = $parent;
		}
		return null;
	}

	/**
	 * Which page of top-level replies a given reply appears on.
	 *
	 * Counts siblings ordered before the reply's top-level ancestor in SQL —
	 * one indexed COUNT (post_created covers post_id + created_at) rather
	 * than loading the thread. This runs per notification and per deep link,
	 * on topics that can hold thousands of replies.
	 *
	 * ORDERING CONTRACT — read before changing this query. The position is
	 * computed under self::DEFAULT_SORT only (created_at ASC, id ASC as a
	 * deterministic tiebreak), matching get_threaded()'s default. That is
	 * sound only because \Jetonomy\reply_permalink() emits no ?rsort, so the
	 * target page always renders in this same order. It must stay that way:
	 *
	 *   - 'newest' reverses the top-level list, so a reply's page number is
	 *     different (often mirrored) under it.
	 *   - 'best' orders by vote_score, which CHANGES AS PEOPLE VOTE. A page
	 *     number computed under 'best' is not merely different, it rots —
	 *     yesterday's link points somewhere else today. A permalink must be
	 *     stable, so it pins the ordering by omitting the param rather than
	 *     inheriting whatever the linking reader happened to be viewing.
	 *
	 * Journey_Tests::test_reply_deep_link_targets() asserts this function and
	 * the rendered page still agree, so a change to either side fails loudly
	 * instead of silently mis-targeting every reply link.
	 *
	 * Thin wrapper over {@see self::pages_of()} so the ordering contract above has
	 * exactly ONE implementation. Resolving a single reply costs the same either
	 * way; anything resolving a LIST must call pages_of() directly.
	 *
	 * @param int $reply_id Reply ID (top-level or nested).
	 * @param int $per_page Top-level replies per page.
	 * @return int 1-based page number; 1 when unresolvable.
	 */
	public static function page_of( int $reply_id, int $per_page ): int {
		$key = $per_page . ':' . $reply_id;
		if ( isset( self::$page_cache[ $key ] ) ) {
			return self::$page_cache[ $key ];
		}
		return self::pages_of( array( $reply_id ), $per_page )[ $reply_id ] ?? 1;
	}

	/**
	 * Resolved page numbers for this request, keyed "per_page:reply_id".
	 *
	 * @var array<string,int>
	 */
	private static array $page_cache = array();

	/**
	 * Which page each of many replies appears on — in a fixed number of queries.
	 *
	 * Same contract as {@see self::page_of()} (read its ORDERING CONTRACT), for a
	 * set instead of one reply.
	 *
	 * This exists because the singular form is a per-row cost, and the surfaces
	 * that need reply pages are LISTS. The notifications endpoint resolves a deep
	 * link for every row it returns; at find() + COUNT apiece that was ~2 queries
	 * per notification — measured 20 queries for 8 rows — so opening the bell on a
	 * busy account paid dozens of avoidable round-trips. Rendering a topic avoided
	 * this only because the view already knows which page it drew and hands it to
	 * reply_permalink() directly.
	 *
	 * Cost is O(depth) queries, not O(rows): one to load the requested replies,
	 * one per ancestor level to climb (nesting is one level in practice; the loop
	 * is bounded by MAX_ANCESTOR_HOPS regardless), and one to position every
	 * anchor. The positioning query uses the same indexed predicate as before,
	 * once per anchor inside a single round-trip, rather than one round-trip per
	 * anchor.
	 *
	 * @param int[] $reply_ids Reply IDs (top-level or nested; unknown IDs are omitted).
	 * @param int   $per_page  Top-level replies per page.
	 * @return array<int,int> reply_id => 1-based page. Unresolvable replies map to 1.
	 */
	public static function pages_of( array $reply_ids, int $per_page ): array {
		$per_page  = max( 1, $per_page );
		$reply_ids = array_values( array_unique( array_filter( array_map( 'intval', $reply_ids ), static fn( $id ) => $id > 0 ) ) );
		if ( ! $reply_ids ) {
			return array();
		}

		$db    = static::db();
		$table = static::table();

		// Every unresolvable case degrades to page 1, matching page_of().
		$pages = array_fill_keys( $reply_ids, 1 );

		$rows = self::rows_by_id( $reply_ids );
		if ( ! $rows ) {
			return $pages;
		}

		// Climb to each reply's top-level ancestor, one batched query per level.
		// An orphaned child (parent deleted) roots at itself — the tree builder
		// renders it top-level, so it must page as top-level too.
		$anchor_of = array();
		$pending   = array();
		foreach ( $rows as $id => $row ) {
			$parent = (int) ( $row->parent_id ?? 0 );
			if ( $parent ) {
				$pending[ $id ] = $parent;
			} else {
				$anchor_of[ $id ] = $row;
			}
		}

		$known = $rows;
		for ( $hops = 0; $pending && $hops < self::MAX_ANCESTOR_HOPS; $hops++ ) {
			$need = array_values( array_diff( array_unique( array_values( $pending ) ), array_keys( $known ) ) );
			if ( $need ) {
				$known += self::rows_by_id( $need );
			}

			$next = array();
			foreach ( $pending as $id => $parent_id ) {
				$parent = $known[ $parent_id ] ?? null;
				if ( ! $parent ) {
					$anchor_of[ $id ] = $rows[ $id ];          // orphan: roots at itself
					continue;
				}
				$grandparent = (int) ( $parent->parent_id ?? 0 );
				if ( $grandparent ) {
					$next[ $id ] = $grandparent;
				} else {
					$anchor_of[ $id ] = $parent;
				}
			}
			$pending = $next;
		}
		// Anything still climbing at the hop limit roots at itself, as page_of() does.
		foreach ( array_keys( $pending ) as $id ) {
			$anchor_of[ $id ] = $rows[ $id ];
		}

		$anchors = array();
		foreach ( $anchor_of as $anchor ) {
			$anchors[ (int) $anchor->id ] = $anchor;
		}
		if ( ! $anchors ) {
			return $pages;
		}

		// Position every anchor among its published top-level siblings in ONE
		// round-trip. The correlated subquery is the same predicate page_of() used,
		// and rides the same post_created index.
		$ids_sql = implode( ',', array_map( 'intval', array_keys( $anchors ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is a trusted prefixed name; $ids_sql is intval-mapped.
		$positions = $db->get_results(
			"SELECT a.id AS anchor_id,
				( SELECT COUNT(*) FROM {$table} s
				   WHERE s.post_id = a.post_id
					 AND ( s.parent_id IS NULL OR s.parent_id = 0 )
					 AND s.status = 'publish'
					 AND ( s.created_at < a.created_at
						OR ( s.created_at = a.created_at AND s.id <= a.id ) )
				) AS pos
			 FROM {$table} a
			 WHERE a.id IN ({$ids_sql})"
		);

		$pos_of = array();
		foreach ( (array) $positions as $row ) {
			$pos_of[ (int) $row->anchor_id ] = (int) $row->pos;
		}

		foreach ( $anchor_of as $reply_id => $anchor ) {
			$position = $pos_of[ (int) $anchor->id ] ?? 0;
			// 0 means the anchor is not published (unapproved/trashed): it renders
			// on no page, so send the reader to page 1 rather than page 0.
			$pages[ $reply_id ] = $position < 1 ? 1 : (int) ceil( $position / $per_page );
		}

		// Memoize for the rest of the request so page_of() — which every
		// reply_permalink() call reaches when the caller has no page in hand —
		// answers from here instead of re-querying per row. This is what turns a
		// primed list into zero further queries without changing reply_permalink()
		// or any of its seven callers.
		foreach ( $pages as $reply_id => $page ) {
			self::$page_cache[ $per_page . ':' . $reply_id ] = $page;
		}

		return $pages;
	}

	/**
	 * Resolve the pages for a set of replies up front, so the per-row lookups
	 * that follow are free.
	 *
	 * Call this from any surface that is about to build deep links for a LIST of
	 * replies. It is the batching seam: one call here, then every subsequent
	 * \Jetonomy\reply_permalink() for those replies answers from cache.
	 *
	 * Deliberately not required — page_of() still resolves a lone reply on its
	 * own, so a caller that forgets this is slower, never wrong.
	 *
	 * @param int[] $reply_ids Reply IDs about to be linked.
	 * @param int   $per_page  Top-level replies per page.
	 */
	public static function prime_pages( array $reply_ids, int $per_page ): void {
		$uncached = array();
		foreach ( $reply_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! isset( self::$page_cache[ $per_page . ':' . $id ] ) ) {
				$uncached[] = $id;
			}
		}
		if ( $uncached ) {
			self::pages_of( $uncached, max( 1, $per_page ) );
		}
	}

	/**
	 * Fetch reply rows by ID in one query, keyed by ID.
	 *
	 * @param int[] $ids
	 * @return array<int,object>
	 */
	private static function rows_by_id( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		$db      = static::db();
		$table   = static::table();
		$ids_sql = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is trusted; $ids_sql is intval-mapped.
		$rows = $db->get_results( "SELECT id, parent_id, post_id, created_at, status FROM {$table} WHERE id IN ({$ids_sql})" );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->id ] = $row;
		}
		return $out;
	}


	/**
	 * Split a reply (and its children) into a new topic.
	 *
	 * Creates a new post from the reply content, moves child replies to
	 * the new post, deletes the original reply from the source post,
	 * and updates all denormalized counters.
	 *
	 * @param int    $reply_id       The reply to split.
	 * @param string $new_title      Title for the new post.
	 * @param int    $target_space_id Space for the new post (0 = same space as source post).
	 * @return int|\WP_Error New post ID, 0 on failure, or WP_Error when the thread holds a private reply.
	 */
	public static function split_to_topic( int $reply_id, string $new_title, int $target_space_id = 0 ): int|\WP_Error {
		$reply = static::find( $reply_id );
		if ( ! $reply ) {
			return 0;
		}

		$source_post = Post::find( (int) $reply->post_id );
		if ( ! $source_post ) {
			return 0;
		}

		if ( $target_space_id <= 0 ) {
			$target_space_id = (int) $source_post->space_id;
		}
		// Refuse before any reply moves: Post::create() would refuse later, after the subtree moved.
		if ( ! Space::find( $target_space_id ) ) {
			return Space::missing_error();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Move the split reply's whole subtree, not only its direct children, so
		// no reply is left in the source answering a parent in another topic.
		// Direct children become top-level (NULL, like every root reply); deeper
		// replies keep their parent, which moves with them.
		$table   = static::table();
		$db      = static::db();
		$subtree = array();
		$level   = array( $reply_id );
		while ( $level ) {
			$in      = implode( ',', array_map( 'intval', $level ) );
			$level   = array_map( 'intval', (array) $db->get_col( $db->prepare( "SELECT id FROM {$table} WHERE post_id = %d AND parent_id IN ({$in})", (int) $reply->post_id ) ) );
			$level   = array_diff( $level, $subtree );
			$subtree = array_merge( $subtree, $level );
		}

		// A private reply is for its author, the topic author and staff. Moved
		// into a new topic it would be readable by that topic's author instead,
		// and the trace below would name it publicly. Same rule as merge: the
		// moderator makes them public first, on purpose.
		$private = ! empty( $reply->is_private )
			|| ( $subtree && (int) $db->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_private = 1 AND id IN (" . implode( ',', $subtree ) . ')' ) > 0 );
		if ( $private ) {
			return new \WP_Error(
				'jetonomy_split_private',
				sprintf( /* translators: %s: the plural reply label, lowercase (e.g. replies). */ __( 'It has private %s. Make them public before splitting it.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
				array( 'status' => 400 )
			);
		}

		// Create new post from reply content.
		$new_post_id = Post::create(
			array(
				'space_id'      => $target_space_id,
				'author_id'     => (int) $reply->author_id,
				'title'         => $new_title,
				'slug'          => sanitize_title( $new_title ),
				'content'       => $reply->content ?? '',
				'content_plain' => $reply->content_plain ?? \jetonomy_content_to_plain( $reply->content ?? '' ),
				'type'          => $source_post->type ?? 'topic',
				'status'        => 'publish',
				// An anonymous reply stays anonymous as its own topic.
				'is_anonymous'  => empty( $reply->is_anonymous ) ? 0 : 1,
				'created_at'    => $reply->created_at ?? now(),
			)
		);

		if ( is_wp_error( $new_post_id ) || ! $new_post_id ) {
			return 0;
		}
		// Pro drops the anonymous flag on create in spaces that have not opted
		// in; a reply that was already anonymous must never be unmasked by a split.
		if ( ! empty( $reply->is_anonymous ) && empty( Post::find( $new_post_id )->is_anonymous ) ) {
			Post::update( $new_post_id, array( 'is_anonymous' => 1 ) );
		}

		// An accepted answer that is leaving (the split reply or one under it)
		// stops being the source's answer. Un-accepted while it still sits in the
		// source, so the normal path runs (hook, reputation taken back).
		$accepted = (int) ( $source_post->accepted_reply_id ?? 0 );
		if ( $accepted && ( $accepted === $reply_id || in_array( $accepted, $subtree, true ) ) ) {
			self::unaccept_as_answer( $accepted, 0 );
		}

		$moved_count = 0;
		if ( $subtree ) {
			$in = implode( ',', $subtree );
			// Both counters mean published replies; the move itself includes trashed, pending and spam rows.
			$moved_count = (int) $db->get_var( "SELECT COUNT(*) FROM {$table} WHERE id IN ({$in}) AND status = 'publish'" );
			$db->query( $db->prepare( "UPDATE {$table} SET post_id = %d WHERE id IN ({$in})", $new_post_id ) );
			$db->query( $db->prepare( "UPDATE {$table} SET parent_id = NULL WHERE post_id = %d AND parent_id = %d", $new_post_id, $reply_id ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Update reply count on new post.
		if ( $moved_count > 0 ) {
			Post::update( $new_post_id, array( 'reply_count' => $moved_count ) );
		}

		// Delete original reply from source post (soft-delete). The publish→trash
		// transition inside update() already decrements the source post's
		// reply_count and the author's reply_count by 1 for the split reply itself.
		static::update( $reply_id, array( 'status' => 'trash' ) );

		// Decrement source post reply count for the moved children only — the
		// split reply's own -1 was handled by the trash transition above.
		if ( $moved_count > 0 ) {
			Post::increment_reply_count( (int) $reply->post_id, -1 * $moved_count );
		}

		// Leave a trace in the SOURCE thread.
		//
		// Split is a move: the reply disappears from the thread everyone else is
		// reading, with no explanation. Members following a conversation saw a
		// reply vanish; the hook below existed but nothing listened, so the
		// community never learned where it went. Discourse leaves a marker for
		// exactly this reason.
		//
		// A real reply row, authored by the same member, so it renders normally
		// and cannot be mistaken for someone else speaking. Best-effort: a
		// failure here must not undo a completed split, which is why the return
		// value is not checked.
		$new_post  = Post::find( $new_post_id );
		$new_space = $new_post ? Space::find( (int) $new_post->space_id ) : null;

		if ( $new_post && $new_space ) {
			// Built the same way every other topic URL in the plugin is - there is
			// no shared permalink helper to call.
			$new_url = \Jetonomy\route_url( 'post', $new_space->slug, $new_post->slug );

			// Name and link the new topic only where every reader of this thread
			// may follow it; a private or hidden space keeps its topics to itself.
			$where = 'public' === ( $new_space->visibility ?? '' )
				? '<a href="' . esc_url( $new_url ) . '">' . esc_html( (string) $new_post->title ) . '</a>'
				: esc_html__( 'another discussion', 'jetonomy' );

			$trace = static::create(
				array(
					'post_id'      => (int) $reply->post_id,
					'author_id'    => (int) $reply->author_id,
					'is_anonymous' => empty( $reply->is_anonymous ) ? 0 : 1,
					'content'      => sprintf(
						/* translators: %s: link to the new topic, or "another discussion". */
						'<p><em>' . esc_html__( 'Split into a new discussion: %s', 'jetonomy' ) . '</em></p>',
						$where
					),
					'status'       => 'publish',
				)
			);
			if ( ! empty( $reply->is_anonymous ) && is_int( $trace ) && $trace > 0 ) {
				static::update( $trace, array( 'is_anonymous' => 1 ) ); // Same reason as the topic above.
			}
		}

		/**
		 * Fires after a reply is split out into a new post.
		 *
		 * @since 1.0.0
		 *
		 * @param int $reply_id    ID of the reply that was split.
		 * @param int $new_post_id ID of the new post.
		 * @param int $old_post_id ID of the original parent post.
		 */
		do_action( 'jetonomy_reply_split', $reply_id, $new_post_id, (int) $reply->post_id );

		return $new_post_id;
	}


	// ── wp-admin listings ──

	/**
	 * Parent topic id and title for a set of reply ids, keyed by reply id.
	 *
	 * @param int[] $ids Reply ids.
	 * @return array<int,array{post_id:int,title:string}>
	 */
	public static function parents_by_ids( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in    = implode( ',', $ids );
		$posts = \Jetonomy\table( 'posts' );
		$rows  = static::db()->get_results( 'SELECT r.id, r.post_id, p.title FROM ' . static::table() . " r LEFT JOIN {$posts} p ON p.id = r.post_id WHERE r.id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->id ] = array(
				'post_id' => (int) $row->post_id,
				'title'   => (string) $row->title,
			);
		}
		return $out;
	}

	/**
	 * Published replies created since a moment.
	 *
	 * @param string $since UTC MySQL datetime.
	 * @return int
	 */
	public static function count_published_since( string $since ): int {
		return (int) static::db()->get_var(
			static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . " WHERE status = 'publish' AND created_at >= %s", $since )
		);
	}

	/**
	 * Replies awaiting approval, newest first, with their topic title.
	 *
	 * @param int   $limit  Max rows.
	 * @param int   $offset Offset.
	 * @param int[] $exclude_space_ids Spaces to leave out (site moderator scope).
	 * @return object[]
	 */
	public static function list_pending_with_post( int $limit, int $offset, array $exclude_space_ids = array() ): array {
		$posts  = \Jetonomy\table( 'posts' );
		$skip   = array_values( array_unique( array_filter( array_map( 'absint', $exclude_space_ids ) ) ) );
		$not_in = $skip ? ' AND p.space_id NOT IN (' . implode( ', ', array_fill( 0, count( $skip ), '%d' ) ) . ')' : '';
		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $not_in holds only %d placeholders.
				'SELECT r.*, p.title as post_title FROM ' . static::table() . " r
				 LEFT JOIN {$posts} p ON p.id = r.post_id
				 WHERE r.status = 'pending'{$not_in}
				 ORDER BY r.created_at DESC
				 LIMIT %d OFFSET %d",
				...array_merge( $skip, array( $limit, $offset ) )
			)
		) ?: array();
	}

	/**
	 * One topic's replies for the wp-admin replies screen, oldest first.
	 *
	 * @param int    $post_id Topic.
	 * @param string $status  'all' (everything but trash) or a status.
	 * @param string $search  Text to match in the reply.
	 * @param int    $limit   Max rows.
	 * @param int    $offset  Offset.
	 * @return object[]
	 */
	public static function list_for_admin_post( int $post_id, string $status, string $search, int $limit, int $offset ): array {
		[ $where, $args ] = self::admin_where( $post_id, $status, $search );
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT r.* FROM ' . static::table() . " r WHERE {$where} ORDER BY r.created_at ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...array_merge( $args, array( $limit, $offset ) )
			)
		) ?: array();
	}

	/**
	 * How many replies list_for_admin_post() pages through.
	 *
	 * @param int    $post_id Topic.
	 * @param string $status  'all' or a status.
	 * @param string $search  Text to match.
	 * @return int
	 */
	public static function count_for_admin_post( int $post_id, string $status, string $search ): int {
		[ $where, $args ] = self::admin_where( $post_id, $status, $search );
		return (int) static::db()->get_var( static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . " r WHERE {$where}", ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * WHERE for the wp-admin replies screen; "all" leaves out the trash.
	 *
	 * @param int    $post_id Topic.
	 * @param string $status  'all' or a status.
	 * @param string $search  Text to match.
	 * @return array{0:string,1:array}
	 */
	private static function admin_where( int $post_id, string $status, string $search ): array {
		$where = 'r.post_id = %d';
		$args  = array( $post_id );
		if ( 'all' !== $status ) {
			$where .= ' AND r.status = %s';
			$args[] = $status;
		} else {
			$where .= " AND r.status <> 'trash'";
		}
		if ( '' !== $search ) {
			$where .= ' AND r.content_plain LIKE %s';
			$args[] = '%' . static::db()->esc_like( $search ) . '%';
		}
		return array( $where, $args );
	}

	/**
	 * Ids of a topic's published replies created after a moment, oldest
	 * first, for the "new replies" banner. Pending, spam and trashed replies
	 * are excluded so a reader cannot watch moderation traffic. The viewer's
	 * own replies are left out (they are already on their screen), and so are
	 * private replies they may not read (Read_Visibility, as in search).
	 *
	 * @param int    $post_id Topic.
	 * @param string $since   UTC MySQL datetime (exclusive).
	 * @param int    $viewer  Who is asking (0 = guest).
	 * @return int[]
	 */
	public static function ids_since( int $post_id, string $since, int $viewer = 0 ): array {
		$space                    = (int) ( Post::find( $post_id )->space_id ?? 0 );
		[ $vis_sql, $vis_params ] = \Jetonomy\Permissions\Read_Visibility::reply_clause( $space ?: null );
		$where                    = "r.post_id = %d AND r.status = 'publish' AND r.created_at > %s";
		$params                   = array( $post_id, $since );
		if ( $viewer > 0 ) {
			$where   .= ' AND r.author_id <> %d';
			$params[] = $viewer;
		}
		if ( '' !== $vis_sql ) {
			$where .= ' AND ' . $vis_sql;
			$params = array_merge( $params, $vis_params );
		}
		$ids = static::db()->get_col(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built from fixed fragments above.
				'SELECT r.id FROM ' . static::table() . ' r INNER JOIN ' . \Jetonomy\table( 'posts' ) . " p ON p.id = r.post_id WHERE {$where} ORDER BY r.created_at ASC LIMIT 200",
				...$params
			)
		);
		return array_map( 'intval', $ids ?: array() );
	}

	/**
	 * Published replies each author received on their topics from other
	 * members, for a batch of authors in one query.
	 *
	 * @param int[] $user_ids Topic authors (non-empty).
	 * @return object[] Rows with author_id and cnt; authors with none are absent.
	 */
	public static function count_received_by_authors( array $user_ids ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$posts_t         = \Jetonomy\table( 'posts' );
		$id_placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT p.author_id, COUNT(*) AS cnt
				 FROM ' . static::table() . " r
				 INNER JOIN {$posts_t} p ON r.post_id = p.id
				 WHERE p.author_id IN ({$id_placeholders})
				   AND r.author_id != p.author_id
				   AND r.status = 'publish'
				 GROUP BY p.author_id",
				...$user_ids
			)
		) ?: array();
	}

	/**
	 * Ids of every reply an author wrote that is not in the trash.
	 *
	 * @param int  $user_id       Author user ID.
	 * @param int  $limit         Most ids to return; 0 is all of them.
	 * @param bool $include_trash Also the trashed ones (an erasure leaves none behind).
	 * @return int[]
	 */
	public static function ids_by_author( int $user_id, int $limit = 0, bool $include_trash = false ): array {
		$sql = 'SELECT id FROM ' . static::table() . ' WHERE author_id = %d' . ( $include_trash ? '' : " AND status != 'trash'" ) . ' ORDER BY id' . ( $limit > 0 ? ' LIMIT ' . $limit : '' );
		return array_map( 'intval', (array) static::db()->get_col( static::db()->prepare( $sql, $user_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name and an int limit only.
	}

	/**
	 * Replies whose body contains a text fragment (e.g. an upload's file path).
	 *
	 * @param string $fragment Literal text, LIKE-escaped here.
	 * @return int
	 */
	public static function count_content_containing( string $fragment ): int {
		return (int) static::db()->get_var(
			static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . ' WHERE content LIKE %s', '%' . static::db()->esc_like( $fragment ) . '%' )
		);
	}
}
