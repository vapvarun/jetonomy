<?php
/**
 * Space model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;
use Jetonomy\Cache;

class Space extends Model {

	/** Settings key set by hand_over() when it archives; reserved, never editable. */
	public const HANDOVER_ARCHIVE = '_handover_archive';

	/**
	 * Columns whose change fires `jetonomy_space_updated`.
	 */
	private const WATCHED_COLUMNS = array( 'visibility', 'status', 'join_policy', 'parent_id' );

	protected static function table_name(): string {
		return 'spaces';
	}

	/**
	 * Find a space by ID, with 5-minute object-cache.
	 *
	 * @param int $id Space ID.
	 * @return object|null
	 */
	public static function find( int $id ): ?object {
		return Cache::remember_object(
			"space:{$id}",
			fn() => parent::find( $id ),
			300
		);
	}

	/**
	 * The 404 for a write that names a space that does not exist, so no caller
	 * stores a row for it. One wording for every entry point.
	 *
	 * @return \WP_Error jetonomy_space_not_found, status 404.
	 */
	public static function missing_error(): \WP_Error {
		/* translators: %s: the singular Space label, lowercase. */
		return new \WP_Error( 'jetonomy_space_not_found', sprintf( __( 'That %s no longer exists.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ), array( 'status' => 404 ) );
	}

	/**
	 * Load several spaces into the find() cache with one query, so a list of
	 * topics from many spaces (tag page, drafts, search) does not run one
	 * find() query per space. Already cached ids are
	 * skipped, so priming twice never re-queries.
	 *
	 * @param int[] $ids Space ids.
	 */
	public static function prime( array $ids ): void {
		$missing = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 && false === Cache::get( "space:{$id}" ) ) {
				$missing[] = $id;
			}
		}
		if ( ! $missing ) {
			return;
		}

		$ph = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = static::db()->get_results( static::db()->prepare( 'SELECT * FROM ' . static::table() . " WHERE id IN ({$ph})", ...$missing ) ) ?: array();
		foreach ( $rows as $row ) {
			Cache::set( "space:{$row->id}", $row, 300 );
		}
	}

	/**
	 * Bust every object-cache key that serves a space row.
	 *
	 * Row data lives once, under space:{id} (find()); find_by_slug() caches only
	 * the stable slug->id mapping under space:slug:{slug}. A row-data change
	 * therefore busts only space:{id}; the slug key is dropped only when the
	 * mapping itself changes — a slug rename or a delete (Caching Standard §2b).
	 * Callers bust AFTER the DB write — busting first is a re-prime race, and the
	 * slug-keyed disclosure gap (a space turned private still readable by URL) is
	 * exactly the member-visible staleness §4b forbids.
	 *
	 * @param int         $id   Space id.
	 * @param string|null $slug Slug whose mapping to also drop (rename/delete only).
	 */
	public static function bust_cache( int $id, ?string $slug = null ): void {
		$keys = array( "space:{$id}" );
		if ( ! empty( $slug ) ) {
			$keys[] = "space:slug:{$slug}";
		}
		Cache::delete_many( $keys );
		// The decoded-settings memo sits above the row cache — clear it with
		// the row or merge_settings()'s read-modify-write reads stale.
		unset( self::$settings_memo[ $id ] );
		// The category tree holds row COPIES (title, visibility, counts) —
		// a rename/visibility change must go cold with the row.
		self::bump_tree_generation();
		// Visibility / join-policy / settings changes alter permission
		// verdicts — clear the request-scope verdict memo.
		\Jetonomy\Permissions\Permission_Engine::reset_memo();
	}

	/**
	 * Update a space, then invalidate its cache (after the write).
	 *
	 * Busting before the write is a re-prime race: a concurrent read between the
	 * delete and the write re-caches the OLD row. So we write first, then bust
	 * space:{id}. Only when the slug changes do we also drop the old + new
	 * slug->id mappings (we read the old slug just for that case).
	 *
	 * @param int   $id   Space ID.
	 * @param array $data Column data.
	 * @return bool|\WP_Error WP_Error (400) when `type` is not a valid space type.
	 */
	public static function update( int $id, array $data ): bool|\WP_Error {
		$invalid = self::check_type( $data ) ?? ( array_key_exists( 'parent_id', $data ) ? self::parent_error( $id, (int) $data['parent_id'] ) : null );
		if ( $invalid ) {
			return $invalid;
		}

		if ( array_key_exists( 'slug', $data ) ) {
			$slug = self::slug_for_update( $id, $data );
			if ( is_wp_error( $slug ) ) {
				return $slug;
			}
			$data['slug'] = $slug;
		}

		/**
		 * Filter whether a space update may be written. Return a WP_Error to refuse it.
		 *
		 * Every writer funnels through here (REST, the wp-admin forms, access rules, WP-CLI, the integrations), so this is
		 * the one place a plugin that owns a space's state can refuse a change that would contradict it.
		 *
		 * @since 2.1.0
		 *
		 * @param true|\WP_Error      $proceed Default true.
		 * @param int                 $id      Space ID.
		 * @param array<string,mixed> $data    Column data about to be written.
		 */
		$allowed = apply_filters( 'jetonomy_before_update_space', true, $id, $data );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// The hand-over marker lets an owner undo the archive their hand-over
		// made. Every status change clears it, whatever else the write carries
		// (the wp-admin form saves settings alongside status); hand_over() sets
		// it afterwards in a settings-only write.
		if ( array_key_exists( 'status', $data ) ) {
			$settings = array_key_exists( 'settings', $data )
				? (array) ( json_decode( (string) $data['settings'], true ) ?: array() )
				: self::get_settings( $id );
			if ( isset( $settings[ self::HANDOVER_ARCHIVE ] ) || array_key_exists( 'settings', $data ) ) {
				unset( $settings[ self::HANDOVER_ARCHIVE ] );
				$data['settings'] = $settings ? wp_json_encode( $settings ) : '';
			}
		}

		$slug_changing = ! empty( $data['slug'] );
		$type_changing = ! empty( $data['type'] );
		// A space counts toward a category only while it is active and in one,
		// so BOTH a category move and a status change can alter two counters.
		$count_changing = array_key_exists( 'category_id', $data ) || array_key_exists( 'status', $data );
		// Visibility and join_policy together decide whether this space takes
		// join requests at all (see join_mode()).
		$access_changing = array_key_exists( 'join_policy', $data ) || array_key_exists( 'visibility', $data );

		// One read covers every comparison below.
		$existing = ( $slug_changing || $type_changing || $count_changing || $access_changing || array_intersect_key( $data, array_flip( self::WATCHED_COLUMNS ) ) ) ? parent::find( $id ) : null;
		$old_slug = $slug_changing ? ( $existing->slug ?? null ) : null;
		$old_type = $type_changing ? ( $existing->type ?? null ) : null;

		// Private always means request or invite (owner decision, 2.0.2): an
		// "open" join policy on a private space is stored as approval, so the
		// saved value, the gate and the admin form all say the same thing.
		if ( $access_changing && $existing
			&& 'private' === ( $data['visibility'] ?? $existing->visibility ?? 'public' )
			&& 'open' === ( $data['join_policy'] ?? $existing->join_policy ?? 'open' ) ) {
			$data['join_policy'] = 'approval';
		}

		$watched = array_intersect_key( $data, array_flip( self::WATCHED_COLUMNS ) );
		$result  = parent::update( $id, $data );

		/*
		 * Keep jt_categories.space_count honest.
		 *
		 * Only create() incremented it and only purge decremented it, so
		 * moving a space between categories left both counters wrong - the old
		 * one too high, the new one too low - and archiving a space never
		 * decremented at all, while Recount counts active spaces only. Measured
		 * on a demo install: one category stored 23 against 5 actual spaces.
		 * `wp jetonomy recount` repaired it and the next move broke it again,
		 * which is the signature of a missing write-path adjustment rather than
		 * a bad backfill.
		 *
		 * Expressed as "which category was this space counted in, before and
		 * after" so one comparison covers a move, an archive, a restore, and a
		 * move-and-archive in the same call.
		 */
		if ( $result && $count_changing && $existing ) {
			$counted_in = static function ( $category_id, $status ): int {
				return ( 'active' === (string) $status ) ? (int) $category_id : 0;
			};

			$was = $counted_in( $existing->category_id ?? 0, $existing->status ?? '' );
			$now = $counted_in(
				array_key_exists( 'category_id', $data ) ? $data['category_id'] : ( $existing->category_id ?? 0 ),
				array_key_exists( 'status', $data ) ? $data['status'] : ( $existing->status ?? '' )
			);

			if ( $was !== $now ) {
				if ( $was > 0 ) {
					Category::increment_space_count( $was, -1 );
				}
				if ( $now > 0 ) {
					Category::increment_space_count( $now, 1 );
				}
			}
		}

		// Retype the posts inside when the space changes what it is. Post type
		// drives real behaviour, not just a label: schema markup only emits
		// QAPage with acceptedAnswer for `question`, so a forum space switched
		// to Q&A must not keep every post as `topic` and lose the rich result. Ideas
		// spaces are the same.
		if ( $type_changing && $old_type && $old_type !== $data['type'] ) {
			self::retype_posts( $id, (string) $data['type'] );
		}

		/*
		 * Settle the request queue when the space stops taking requests.
		 * Pending rows would otherwise linger after approval -> open/invite, looking
		 * unprocessed in the owner's queue forever.
		 * Every writer - REST PATCH, admin AJAX, WP-CLI - funnels through
		 * here, so this is the one place that sees all of them.
		 */
		if ( $result && $access_changing && $existing ) {
			$was = self::join_mode( (string) ( $existing->visibility ?? 'public' ), (string) ( $existing->join_policy ?? 'open' ) );
			$now = self::join_mode(
				(string) ( $data['visibility'] ?? ( $existing->visibility ?? 'public' ) ),
				(string) ( $data['join_policy'] ?? ( $existing->join_policy ?? 'open' ) )
			);
			if ( 'request' === $was && 'request' !== $now ) {
				JoinRequest::resolve_pending_for_space( $id, 'open' === $now, get_current_user_id() );
			}
		}

		self::bust_cache( $id );
		if ( $result && ( array_key_exists( 'visibility', $data ) || array_key_exists( 'status', $data ) ) ) {
			\Jetonomy\SEO\Sitemap_Emitter::flush();
		}

		// Tell hosts and extensions what actually moved, once, whoever wrote it.
		if ( $result && $existing && $watched ) {
			$changes = array();
			foreach ( $watched as $column => $new ) {
				$old = $existing->$column ?? null;
				if ( (string) $old !== (string) $new ) {
					$changes[ $column ] = array(
						'from' => $old,
						'to'   => $new,
					);
				}
			}
			if ( $changes ) {
				/**
				 * Fires after a space's visibility, status, join policy or parent changed.
				 *
				 * Every writer (REST, wp-admin, access rules, WP-CLI, integrations) funnels through Space::update(), so a host
				 * mirroring a space's access (BuddyNext) listens here instead of on each route. Fires only for a column whose
				 * value really changed, never for a save that wrote the same values back. A hidden category conceals its
				 * spaces without a space write: that case is `jetonomy_category_updated`.
				 *
				 * @since 2.2.0
				 *
				 * @param int                                           $id      Space ID.
				 * @param array<string,array{from:mixed,to:mixed}>      $changes Changed watched column => old and new value.
				 */
				do_action( 'jetonomy_space_updated', $id, $changes );
			}
		}
		if ( $slug_changing && $data['slug'] !== $old_slug ) {
			$keys = array( "space:slug:{$data['slug']}" );
			if ( $old_slug ) {
				$keys[] = "space:slug:{$old_slug}";
			}
			Cache::delete_many( $keys );
		}
		return $result;
	}

	/**
	 * Why a space cannot move under $parent_id, or null when it can (0 = top
	 * level): the parent must exist and must not be the space itself or one of
	 * its own sub-spaces.
	 *
	 * @param int $id        Space being moved.
	 * @param int $parent_id Proposed parent.
	 */
	private static function parent_error( int $id, int $parent_id ): ?\WP_Error {
		// Walk up from the proposed parent; reaching the space itself is a cycle.
		for ( $at = $parent_id, $hops = 0; $at > 0 && $hops < 100; $hops++ ) {
			if ( $at === $id ) {
				return new \WP_Error(
					'jetonomy_space_parent_cycle',
					/* translators: 1: singular space label, lowercase. 2: plural space label, lowercase. */
					sprintf( __( 'A %1$s cannot be placed inside itself or one of its own sub-%2$s.', 'jetonomy' ), \Jetonomy\space_label( false, true ), \Jetonomy\space_label( true, true ) ),
					array( 'status' => 400 )
				);
			}
			$row = parent::find( $at );
			if ( ! $row ) {
				return 0 === $hops
					/* translators: %s: the singular Category or Space label, lowercase. */
					? new \WP_Error( 'jetonomy_space_parent_missing', sprintf( __( 'The parent %s does not exist.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ), array( 'status' => 400 ) )
					: null;
			}
			$at = (int) ( $row->parent_id ?? 0 );
		}
		return null;
	}

	/**
	 * Move a space's sub-spaces up to $new_parent (its own parent, or 0 for the
	 * top level), so deleting it never leaves children pointing at a space that
	 * is gone. Space_Purge calls this before it removes the space row.
	 *
	 * @param int $space_id   Space whose children move.
	 * @param int $new_parent Their new parent.
	 */
	public static function reparent_children( int $space_id, int $new_parent ): void {
		$table    = static::table();
		$children = static::db()->get_col( static::db()->prepare( "SELECT id FROM {$table} WHERE parent_id = %d", $space_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $children ) {
			return;
		}
		static::db()->query( static::db()->prepare( "UPDATE {$table} SET parent_id = %d WHERE parent_id = %d", $new_parent, $space_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $children as $child ) {
			self::bust_cache( (int) $child );
		}
	}

	/**
	 * Rewrite every post in a space to the type its new space type creates.
	 *
	 * Post type is behavioural, not cosmetic: schema markup emits QAPage with
	 * acceptedAnswer only for `question`, the composer and roadmap key off it,
	 * and listings label by it. A space switched to Q&A whose posts stayed
	 * `topic` therefore looked converted and behaved like a forum.
	 *
	 * Uses \Jetonomy\compose_post_type() rather than a local map so this can
	 * never disagree with what the composer and REST create.
	 *
	 * @param int    $space_id   Space whose posts to retype.
	 * @param string $space_type New space type.
	 * @return int Rows updated.
	 */
	protected static function retype_posts( int $space_id, string $space_type ): int {
		$post_type = \Jetonomy\compose_post_type( $space_type );
		$table     = \Jetonomy\table( 'posts' );

		$updated = (int) static::db()->query(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from table().
				"UPDATE {$table} SET type = %s WHERE space_id = %d AND type <> %s",
				$post_type,
				$space_id,
				$post_type
			)
		);

		if ( $updated > 0 ) {
			// Post's own object caches (postcount:*, feed:*) are TTL-only by
			// design - their key space is unbounded per space, so no write can
			// enumerate them. A retype therefore surfaces within the ≤120s TTL,
			// same as any other bulk post change. What DOES need clearing is the
			// request-scope slug memo, since a row this request already read now
			// carries a different type.
			Post::reset_slug_memo();

			/**
			 * Fires after a space type change retypes the posts inside it.
			 *
			 * @since 1.9.3
			 *
			 * @param int    $space_id  The space.
			 * @param string $post_type The type every post now carries.
			 * @param int    $updated   Rows changed.
			 */
			do_action( 'jetonomy_space_posts_retyped', $space_id, $post_type, $updated );
		}

		return $updated;
	}

	/**
	 * Delete a space and everything it owns.
	 *
	 * A bare row delete orphaned every topic and reply in the space (700 topics
	 * after one imported space), so this is the same purge the admin screen,
	 * REST and WP-CLI run: a small space is gone on return, a large one is
	 * locked and drained in the background. Space_Purge removes the space row
	 * and busts its cache itself.
	 *
	 * @param int $id Space ID.
	 * @return bool|\WP_Error True when the space is gone or its background
	 *                        purge is under way, false when there is no such
	 *                        space, WP_Error when the database refused (the
	 *                        space and whatever it still holds are kept, and
	 *                        the purge retries).
	 */
	public static function delete( int $id ): bool|\WP_Error {
		if ( ! parent::find( $id ) ) {
			return false;
		}

		\Jetonomy\Space_Purge::queue( $id );
		if ( '' !== \Jetonomy\Space_Purge::last_error() ) {
			return new \WP_Error(
				'jetonomy_space_delete_failed',
				/* translators: %s: space label, lowercase (e.g. "space"). */
				sprintf( __( 'The %s could not be deleted, so it was kept with its content. Deletion will be retried shortly.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'space', false, true ) ),
				array( 'status' => 500 )
			);
		}
		return true;
	}

	/**
	 * Move ownership of a space to another member.
	 *
	 * The mechanics shared by every hand-over: an owner archiving their space,
	 * a site admin doing it from wp-admin or WP-CLI, and account deletion or a
	 * GDPR erase. `author_id` is attribution and the `space_members` admin row
	 * is the actual power, so both are written and both are checked; the hook
	 * fires only when the space really changed hands.
	 *
	 * @param int  $space_id        Space to hand over.
	 * @param int  $to_user_id      New owner.
	 * @param bool $archive         Park the space as well as reassigning it.
	 * @param bool $demote_previous Make the former owner a moderator (an
	 *                              explicit hand-over; account deletion has no
	 *                              former owner left to demote).
	 * @return true|\WP_Error
	 */
	public static function hand_over( int $space_id, int $to_user_id, bool $archive = false, bool $demote_previous = false ) {
		$space = $space_id > 0 ? self::find( $space_id ) : null;
		if ( ! $space ) {
			return new \WP_Error( 'jetonomy_space_not_found', sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s not found.', 'jetonomy' ), \Jetonomy\space_label() ), array( 'status' => 404 ) );
		}

		$from_user_id = (int) $space->author_id;
		if ( $to_user_id <= 0 || $to_user_id === $from_user_id ) {
			return new \WP_Error( 'jetonomy_transfer_noop', __( 'They already own it.', 'jetonomy' ), array( 'status' => 409 ) );
		}

		// Power first: if the new owner cannot be made an admin (a join filter
		// can veto it), nothing else changes.
		$heir_role = SpaceMember::get_role( $space_id, $to_user_id );
		$added     = SpaceMember::add( $space_id, $to_user_id, 'admin' );
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		// A hand-over that reports failure must leave the space as it found it:
		// the heir goes back to the role they had (or out of the space).
		$failed = static function () use ( $space_id, $to_user_id, $heir_role ): \WP_Error {
			if ( null === $heir_role ) {
				SpaceMember::remove( $space_id, $to_user_id );
			} elseif ( 'admin' !== $heir_role ) {
				SpaceMember::set_role( $space_id, $to_user_id, $heir_role );
			}
			return new \WP_Error( 'jetonomy_transfer_failed', sprintf( /* translators: %s: the singular Space label, lowercase. */ __( 'The %s could not be handed over. Please try again.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ), array( 'status' => 500 ) );
		};

		$data = array( 'author_id' => $to_user_id );
		if ( $archive ) {
			$data['status'] = 'archived';
		}
		$written = self::update( $space_id, $data );

		// A refused update (jetonomy_before_update_space) says why: put the heir back and answer with its own error, not
		// the generic "could not be handed over".
		if ( is_wp_error( $written ) ) {
			$failed();
			return $written;
		}

		$after = self::find( $space_id );
		if ( true !== $written || ! $after || (int) $after->author_id !== $to_user_id || ( $archive && 'archived' !== (string) $after->status ) ) {
			return $failed();
		}

		// The marker records that this hand-over archived the space, so it is
		// stamped only once the archive is confirmed. Without it the new owner
		// could not unarchive, so a missing marker undoes the whole hand-over.
		if ( $archive ) {
			$marked = self::update( $space_id, array( 'settings' => wp_json_encode( array_merge( self::get_settings( $space_id ), array( self::HANDOVER_ARCHIVE => 1 ) ) ) ) );
			if ( true !== $marked || empty( self::get_settings( $space_id )[ self::HANDOVER_ARCHIVE ] ) ) {
				self::update(
					$space_id,
					array(
						'author_id' => $from_user_id,
						'status'    => (string) $space->status,
					)
				);
				return $failed();
			}
		}

		if ( $demote_previous && $from_user_id > 0 && 'admin' === SpaceMember::get_role( $space_id, $from_user_id ) ) {
			SpaceMember::set_role( $space_id, $from_user_id, 'moderator' );
		}

		/**
		 * A space changed hands.
		 *
		 * @since 1.9.4
		 *
		 * @param int $space_id     The space.
		 * @param int $from_user_id Previous owner (0 when the space had none).
		 * @param int $to_user_id   New owner.
		 */
		do_action( 'jetonomy_space_transferred', $space_id, $from_user_id, $to_user_id );

		return true;
	}

	/**
	 * Archive a space and hand it to its successor (an explicit hand-over).
	 *
	 * The former owner stays on as a moderator. Callers check can_hand_over()
	 * first; WP-CLI runs as a trusted operator.
	 *
	 * @param int $space_id Space to hand over.
	 * @return int|\WP_Error New owner's user ID.
	 */
	public static function archive_and_hand_over( int $space_id ) {
		$space = self::find( $space_id );
		if ( ! $space ) {
			return new \WP_Error( 'jetonomy_space_not_found', sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s not found.', 'jetonomy' ), \Jetonomy\space_label() ), array( 'status' => 404 ) );
		}
		if ( 'archived' === ( $space->status ?? '' ) ) {
			return new \WP_Error( 'jetonomy_space_archived', __( 'Already archived.', 'jetonomy' ), array( 'status' => 409 ) );
		}

		$successor = self::resolve_successor( $space_id );
		if ( ! $successor ) {
			return new \WP_Error(
				'jetonomy_no_successor',
				__( 'No one else can take it over, so it cannot be transferred. An administrator must delete it permanently instead.', 'jetonomy' ),
				array( 'status' => 409 )
			);
		}

		$result = self::hand_over( $space_id, $successor, true, true );
		return is_wp_error( $result ) ? $result : $successor;
	}

	/**
	 * Whether a user may archive and hand over a space: its owner or a site
	 * admin. Other space admins may not, or ownership could bounce between them.
	 *
	 * @param object $space   Space row.
	 * @param int    $user_id User.
	 * @return bool
	 */
	public static function can_hand_over( object $space, int $user_id ): bool {
		if ( $user_id <= 0 || 'archived' === ( $space->status ?? '' ) ) {
			return false;
		}
		return user_can( $user_id, 'manage_options' ) || self::is_acting_owner( $space, $user_id );
	}

	/**
	 * Whether a user owns a space AND still holds its power: an admin row and
	 * no ban from it. author_id alone is attribution, so an owner who was
	 * removed or banned from their space cannot act on it as owner.
	 *
	 * @param object $space   Space row.
	 * @param int    $user_id User.
	 * @return bool
	 */
	private static function is_acting_owner( object $space, int $user_id ): bool {
		return (int) $space->author_id === $user_id
			&& 'admin' === SpaceMember::get_role( (int) $space->id, $user_id )
			&& ! Restriction::is_banned( $user_id )
			&& ! Restriction::is_space_banned( $user_id, (int) $space->id );
	}

	/**
	 * Whether a user may bring an archived space back: a site admin, or the
	 * owner when the archive came from a hand-over (never one a site admin
	 * imposed).
	 *
	 * @param object $space   Space row.
	 * @param int    $user_id User.
	 * @return bool
	 */
	public static function can_unarchive( object $space, int $user_id ): bool {
		if ( $user_id <= 0 || 'archived' !== ( $space->status ?? '' ) ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		return self::is_acting_owner( $space, $user_id ) && ! empty( self::get_settings( (int) $space->id )[ self::HANDOVER_ARCHIVE ] );
	}

	/**
	 * Who should own this space if the current owner goes away.
	 *
	 * One rule for every hand-over:
	 *   1. A surviving space admin - earliest joined_at, user_id as tiebreak.
	 *      They already hold the admin row, so the space keeps working as-is.
	 *   2. The lowest-id site administrator.
	 * The current owner, the user named in $excluding and anyone banned from
	 * the site or this space never qualify.
	 *
	 * @param int $space_id  Space to find an heir for.
	 * @param int $excluding Another user to exclude (a departing member).
	 * @return int Successor user ID, or 0 when nobody qualifies.
	 */
	public static function resolve_successor( int $space_id, int $excluding = 0 ): int {
		return static::surviving_admin( $space_id, $excluding ) ?: static::fallback_owner( $excluding, $space_id );
	}

	/**
	 * The surviving space admin who inherits, if any (precedence step 1).
	 *
	 * Split out so a caller can tell "a space admin is still running this space"
	 * from "nobody is, fall back to the site admin". Any role counts here, site
	 * administrator included: the question is only whether a space admin row
	 * survives.
	 *
	 * @param int $space_id  Space to look in.
	 * @param int $excluding Another user to exclude (a departing member).
	 * @return int Space admin user ID, or 0 when none survives.
	 */
	public static function surviving_admin( int $space_id, int $excluding = 0 ): int {
		$members = \Jetonomy\table( 'space_members' );
		$space   = self::find( $space_id );
		$owner   = $space ? (int) $space->author_id : 0;

		return (int) static::db()->get_var(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from table(), ban clause prepared by Restriction.
				"SELECT user_id FROM {$members} WHERE space_id = %d AND user_id NOT IN ( %d, %d ) AND role = 'admin'" . Restriction::not_banned_sql( 'user_id', $space_id ) . ' ORDER BY joined_at ASC, user_id ASC LIMIT 1',
				$space_id,
				$excluding,
				$owner
			)
		);
	}

	/**
	 * Lowest-id site administrator who is not banned, the owner of last
	 * resort (precedence step 2).
	 *
	 * @param int $excluding User to exclude (the departing owner).
	 * @param int $space_id  Space being handed over: its owner never qualifies
	 *                       and its own bans count.
	 * @return int User ID, or 0 when no other site administrator qualifies.
	 */
	public static function fallback_owner( int $excluding = 0, int $space_id = 0 ): int {
		$space   = $space_id ? self::find( $space_id ) : null;
		$exclude = array_filter( array( $excluding, $space ? (int) $space->author_id : 0 ) );

		$admins = get_users(
			array(
				'capability' => 'manage_options',
				'exclude'    => $exclude,
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'number'     => 20,
				'fields'     => 'ID',
			)
		);

		foreach ( $admins as $admin_id ) {
			$admin_id = (int) $admin_id;
			if ( ! Restriction::is_banned( $admin_id ) && ( ! $space_id || ! Restriction::is_space_banned( $admin_id, $space_id ) ) ) {
				return $admin_id;
			}
		}
		return 0;
	}

	/**
	 * Next free manual-order position within a category.
	 *
	 * @param int $category_id Category the space belongs to (0 = uncategorised).
	 * @return int One past the highest position currently in use.
	 */
	protected static function next_sort_order( int $category_id ): int {
		$table = static::table();
		$max   = static::db()->get_var(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from static::table().
				"SELECT MAX(sort_order) FROM {$table} WHERE category_id = %d",
				$category_id
			)
		);

		return null === $max ? 0 : ( (int) $max + 1 );
	}

	/**
	 * Create a new space.
	 *
	 * Sets created_at and updated_at if absent, increments the parent
	 * category's space_count after a successful insert, and seeds the
	 * creator as a space admin so the new owner can run their space
	 * from the moment it exists.
	 *
	 * The seeding step is the behaviour change in 1.4.0. Prior to this,
	 * only the Abilities flow seeded the creator; REST POST /spaces and
	 * the wp-admin AJAX path created spaces with no admin row, leaving
	 * legitimate owners locked out of role management until they were
	 * added by another admin.
	 *
	 * Callers that intentionally create spaces on behalf of someone
	 * else (importers, BuddyPress group sync, demo seeders running
	 * unattended) can pass an explicit user ID, or pass 0 to skip
	 * seeding when the seed cannot be determined.
	 *
	 * @param array    $data            Column data.
	 * @param int|null $creator_user_id Optional. User ID to seed as
	 *                                  space admin. Defaults to the
	 *                                  current logged-in user. Pass 0
	 *                                  to skip seeding entirely.
	 * @return int|\WP_Error Inserted row ID (0 when the insert failed), or
	 *                       WP_Error (400) when `type` is not a valid space type.
	 */
	public static function create( array $data, ?int $creator_user_id = null ): int|\WP_Error {
		$invalid = self::check_type( $data );
		if ( $invalid ) {
			return $invalid;
		}

		$now  = now();
		$data = array_merge(
			array(
				'created_at' => $now,
				'updated_at' => $now,
			),
			$data
		);

		// Land new spaces at the END of their category's manual order. The
		// column defaults to 0, and listings sort `sort_order ASC, title ASC`,
		// so without this a space created after an owner arranged their
		// category would jump straight to the front - ahead of everything they
		// deliberately placed. Only computed when the caller did not set a
		// position explicitly.
		if ( ! isset( $data['sort_order'] ) ) {
			$data['sort_order'] = static::next_sort_order( (int) ( $data['category_id'] ?? 0 ) );
		}

		// A parent that does not exist (an importer's stale map entry) files the
		// space at the top level instead of pointing it at nothing; a new space
		// cannot be its own ancestor, so the cycle checks of update() do not apply.
		if ( ! empty( $data['parent_id'] ) && ! parent::find( (int) $data['parent_id'] ) ) {
			$data['parent_id'] = 0;
		}

		// Private always means request or invite; see update().
		if ( 'private' === ( $data['visibility'] ?? 'public' ) && 'open' === ( $data['join_policy'] ?? 'open' ) ) {
			$data['join_policy'] = 'approval';
		}

		// Every writer (wp-admin, REST, setup wizard, importers, BuddyPress sync, Pro provisioner, CLI)
		// gets a free slug here, so none of them keeps its own copy. Same rule as Category::create()
		// and wp_unique_post_slug(): suffix, never refuse.
		$data['slug'] = self::unique_slug( (string) ( $data['slug'] ?? '' ) ?: (string) ( $data['title'] ?? '' ) );

		// Two creates can both see a slug free and race to the UNIQUE key; the loser
		// takes the next free one once, and only then reports failure.
		$id = static::insert_quiet( $data );
		if ( $id <= 0 ) {
			$data['slug'] = self::unique_slug( $data['slug'] );
			$id           = static::insert( $data );
		}

		if ( $id <= 0 ) {
			return new \WP_Error(
				'jetonomy_space_not_created',
				/* translators: %s: the singular Space label, lowercase. */
				sprintf( __( 'The %s could not be saved. Please try again.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
				array( 'status' => 500 )
			);
		}

		// find_by_slug() caches the slug->id mapping INCLUDING the id=0 miss.
		// Without this bust, a probe for a slug that didn't exist yet (the
		// REST unique_slug() duplicate guard does exactly that) left a cached
		// "no such slug" for 300s — so a second create in that window minted a
		// duplicate slug on persistent-cache installs.
		if ( ! empty( $data['slug'] ) ) {
			Cache::delete( 'space:slug:' . (string) $data['slug'] );
		}

		// A new space must appear in the cached category tree, and in the sitemap now.
		self::bump_tree_generation();
		\Jetonomy\SEO\Sitemap_Emitter::flush();

		// Counted as update() counts: only active spaces (a space created
		// archived or locked is not in its category's count).
		if ( ! empty( $data['category_id'] ) && 'active' === (string) ( $data['status'] ?? 'active' ) ) {
			Category::increment_space_count( (int) $data['category_id'] );
		}

		$seed_user_id = $creator_user_id ?? get_current_user_id();
		if ( $seed_user_id > 0 ) {
			SpaceMember::add( $id, $seed_user_id, 'admin' );
		}

		return $id;
	}

	/**
	 * Find a space by its slug, with 5-minute object-cache.
	 *
	 * @param string $slug
	 * @return object|null
	 */
	public static function find_by_slug( string $slug ): ?object {
		// Cache only the STABLE slug->id mapping here; the mutable row data lives
		// once, under space:{id} via find(). Caching the whole row under the slug
		// key too would double-store it and force every count change to bust this
		// key (an extra read on hot paths). The mapping only changes on a slug
		// rename or a delete, so it rarely needs busting. (Caching Standard §2b.)
		$id = (int) Cache::remember(
			"space:slug:{$slug}",
			function () use ( $slug ) {
				return (int) static::db()->get_var(
					static::db()->prepare(
						'SELECT id FROM ' . static::table() . ' WHERE slug = %s',
						$slug
					)
				);
			},
			300
		);

		return $id > 0 ? self::find( $id ) : null;
	}

	/**
	 * A slug no other space uses: `$base`, then `$base-1`, `$base-2`...
	 *
	 * The one rule for space slugs. The `slug` column has a UNIQUE key, so every
	 * writer reaches this through Space::create() / Space::update(); callers do
	 * not run their own copy. A title that sanitizes to nothing (symbols, an
	 * emoji) falls back to "space".
	 *
	 * @param string $base       Requested slug or title; sanitized here.
	 * @param int    $exclude_id Space being updated (0 on create).
	 * @return string
	 */
	public static function unique_slug( string $base, int $exclude_id = 0 ): string {
		$base = sanitize_title( $base );
		if ( '' === $base ) {
			$base = 'space';
		}

		$slug = $base;
		$n    = 1;
		while ( self::slug_taken( $slug, $exclude_id ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * Whether another space already uses `$slug`.
	 *
	 * A direct read, not find_by_slug(): that one caches the miss, so a probe
	 * for a slug a parallel request has just taken would still say "free".
	 *
	 * @param string $slug       Slug.
	 * @param int    $exclude_id Space being updated (0 on create).
	 * @return bool
	 */
	private static function slug_taken( string $slug, int $exclude_id ): bool {
		$table = static::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the model.
		return (bool) static::db()->get_var( static::db()->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id <> %d LIMIT 1", $slug, $exclude_id ) );
	}

	/**
	 * The slug an update writes: derived when cleared, refused when another space has it.
	 *
	 * An explicit slug is the owner's choice and is already in shared links, so it
	 * is never renamed behind their back: they are told why (wp_update_term() rule,
	 * and what Category::update() does). Clearing the field means "derive it again".
	 *
	 * @param int                 $id   Space being updated.
	 * @param array<string,mixed> $data Column data of the update.
	 * @return string|\WP_Error
	 */
	private static function slug_for_update( int $id, array $data ): string|\WP_Error {
		$slug = sanitize_title( (string) $data['slug'] );
		if ( '' === $slug ) {
			return self::unique_slug( (string) ( $data['title'] ?? static::find( $id )->title ?? '' ), $id );
		}
		if ( self::slug_taken( $slug, $id ) ) {
			return new \WP_Error(
				'jetonomy_slug_taken',
				/* translators: 1: the slug the owner typed, 2: the singular Space or Category label, lowercase. */
				sprintf( __( 'The slug "%1$s" is already used by another %2$s.', 'jetonomy' ), $slug, \Jetonomy\space_label( false, true ) ),
				array( 'status' => 409 )
			);
		}
		return $slug;
	}

	/**
	 * Canonical CONTENT-visibility predicate — "can this viewer READ content in the space."
	 *
	 * SQL form of {@see \Jetonomy\Permissions\Permission_Engine::can()} with
	 * action 'read', so every cross-space content query (full-text search,
	 * feeds, recent-post lists, oEmbed list paths) applies the same gate and
	 * cannot surface a post whose parent space the viewer may not read:
	 *   - WP admin: every space.
	 *   - Guest: public spaces only.
	 *   - Logged-in: public spaces, plus any space they are a member of
	 *     (covers PRIVATE and HIDDEN spaces they belong to).
	 *
	 * A space also inherits its CATEGORY's concealment ({@see
	 * self::parent_category_clause()}). A public space inside a `hidden`
	 * category is not readable by a stranger, because the category promised the
	 * owner that nothing in it is reachable yet. Without this, `hidden` was
	 * cosmetic on every read surface: the space's topics still surfaced in
	 * search, tag pages, the sidebar, profile activity and the Pro digest,
	 * because only the LISTING predicate consulted the parent.
	 *
	 * Fails CLOSED relative to can(): AccessRule grants and site-wide bans are
	 * intentionally not modelled in SQL (a space ban is: it is subtracted) — the predicate is the membership-based
	 * common case and may only ever UNDER-include (never leak). Single-item
	 * reads still pass through Permission_Engine::can_read_post() for the
	 * authoritative decision. The per-post `is_private` flag is a separate axis
	 * layered on top by the search adapter, not here.
	 *
	 * @param int|null $user_id Viewer ID. Null = current user; pass 0 to force guest.
	 * @param string   $alias   Spaces-table alias without trailing dot (e.g. 's'); '' if unaliased.
	 * @return array{0:string,1:array} [SQL fragment, bind values]
	 */
	public static function content_visibility_sql( ?int $user_id, string $alias = '' ): array {
		$user_id = $user_id ?? get_current_user_id();
		$col     = '' !== $alias ? $alias . '.' : '';

		if ( $user_id > 0 && user_can( $user_id, 'manage_options' ) ) {
			return array( '1=1', array() );
		}

		if ( $user_id <= 0 ) {
			return array( "{$col}visibility = 'public'" . self::parent_category_and( $user_id, $col ), array() );
		}

		$members_table = \Jetonomy\table( 'space_members' );
		$parent        = self::parent_category_clause( $user_id, $col );
		$readable      = "{$col}visibility = 'public'";
		if ( '' !== $parent ) {
			$readable = "({$readable} AND {$parent})";
		}
		$restrictions = \Jetonomy\table( 'restrictions' );
		// A space ban never removes the roster row, so the ban is subtracted here.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are trusted prefixed names.
		$fragment = "(({$readable} OR {$col}id IN (SELECT space_id FROM {$members_table} WHERE user_id = %d)) AND {$col}id NOT IN (SELECT space_id FROM {$restrictions} WHERE user_id = %d AND type = 'space_ban' AND space_id IS NOT NULL AND (expires_at IS NULL OR expires_at > %s)))";
		return array( $fragment, array( $user_id, $user_id, now() ) );
	}

	/**
	 * {@see self::content_visibility_sql()} plus the spaces a rule admits the
	 * member to without a roster row. For lists of rows that outlive access
	 * (follows, bookmarks), where dropping a rule-admitted member's rows is wrong.
	 *
	 * @param int|null $user_id Viewer ID. Null = current user.
	 * @param string   $alias   Spaces-table alias without trailing dot.
	 * @return array{0:string,1:array} [SQL fragment, bind values]
	 */
	public static function readable_with_rules_sql( ?int $user_id, string $alias = '' ): array {
		$user_id                    = $user_id ?? get_current_user_id();
		[ $space_sql, $space_vals ] = self::content_visibility_sql( $user_id, $alias );
		$admitted                   = AccessRule::admitted_space_ids( (int) $user_id );
		if ( ! $admitted ) {
			return array( $space_sql, $space_vals );
		}
		$col = '' !== $alias ? $alias . '.' : '';
		return array(
			"({$space_sql} OR {$col}id IN (" . implode( ',', array_fill( 0, count( $admitted ), '%d' ) ) . '))',
			array_merge( $space_vals, $admitted ),
		);
	}

	/**
	 * The next page of space ids a member may read, by id (a cursor, not an offset): non-archived spaces after
	 * `$after_id`, optionally in one category. Feeds the follow-all-spaces job.
	 *
	 * @param int $user_id     Member.
	 * @param int $after_id    Cursor: only ids above this.
	 * @param int $category_id 0 for every category.
	 * @param int $limit       Page size.
	 * @return int[]
	 */
	public static function readable_ids_after( int $user_id, int $after_id, int $category_id, int $limit ): array {
		[ $read_sql, $read_vals ] = self::readable_with_rules_sql( $user_id, 's' );
		$spaces                   = static::table();
		$cat_sql                  = $category_id > 0 ? ' AND s.category_id = %d' : '';
		$vals                     = array_merge( array( max( 0, $after_id ) ), $category_id > 0 ? array( $category_id ) : array(), $read_vals, array( max( 1, $limit ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $read_sql's placeholders are spread through $vals.
		return array_map( 'intval', static::db()->get_col( static::db()->prepare( "SELECT s.id FROM {$spaces} s WHERE s.id > %d{$cat_sql} AND s.status <> 'archived' AND {$read_sql} ORDER BY s.id ASC LIMIT %d", ...$vals ) ) );
	}

	/**
	 * Canonical LISTING-visibility predicate — "should this space appear in a directory."
	 *
	 * Deliberately BROADER than {@see self::content_visibility_sql()}: a
	 * `private` space is DISCOVERABLE — its card shows in listings (with a
	 * Join / Request / Invite-only call to action) while its content stays
	 * gated behind membership. That discoverability is exactly what separates
	 * `private` from `hidden`; only `hidden` spaces are withheld from
	 * non-members:
	 *   - WP admin: every space.
	 *   - Guest: public spaces only (no anonymous exposure of private names).
	 *   - Logged-in: public + private spaces, plus any HIDDEN space they belong to.
	 *
	 * Private and hidden are distinct visibility states: collapsing them would make
	 * "Private+open" spaces invisible.
	 *
	 * Site owners can widen (e.g. show private to guests) or narrow (e.g. hide
	 * invite-only) per site via the `jetonomy_space_listing_visibility_sql`
	 * filter without forking the query.
	 *
	 * @param int|null $user_id Viewer ID. Null = current user; pass 0 to force guest.
	 * @param string   $alias   Spaces-table alias without trailing dot (e.g. 's'); '' if unaliased.
	 * @return array{0:string,1:array} [SQL fragment, bind values]
	 */
	public static function listing_visibility_sql( ?int $user_id, string $alias = '' ): array {
		$user_id = $user_id ?? get_current_user_id();
		$col     = '' !== $alias ? $alias . '.' : '';

		if ( $user_id > 0 && user_can( $user_id, 'manage_options' ) ) {
			$result = array( '1=1', array() );
		} elseif ( $user_id <= 0 ) {
			// Settings -> Access Control can list private spaces to guests as
			// locked teasers; their topics stay behind can( 'read' ).
			$guest_vis = self::guest_teasers_on() ? "IN ('public','private')" : "= 'public'";
			$result    = array( "{$col}visibility {$guest_vis}" . self::parent_category_and( $user_id, $col ), array() );
		} else {
			$members_table = \Jetonomy\table( 'space_members' );
			$parent        = self::parent_category_clause( $user_id, $col );
			$discoverable  = "{$col}visibility IN ('public','private')";
			if ( '' !== $parent ) {
				$discoverable = "({$discoverable} AND {$parent})";
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $members_table is a trusted prefixed name.
			$fragment = "({$discoverable} OR {$col}id IN (SELECT space_id FROM {$members_table} WHERE user_id = %d))";
			$result   = array( $fragment, array( $user_id ) );
		}

		/**
		 * Filter the space-listing visibility SQL predicate.
		 *
		 * @param array{0:string,1:array} $result  [ SQL fragment, bind values ].
		 * @param int|null                $user_id Viewer ID (resolved; 0 for guest).
		 * @param string                  $alias   Spaces-table alias without trailing dot.
		 */
		return apply_filters( 'jetonomy_space_listing_visibility_sql', $result, $user_id, $alias );
	}

	/**
	 * Back-compat shim for the former listing predicate.
	 *
	 * Historically this returned the "public OR member" fragment and was used
	 * by every list surface — which is why `private` spaces were wrongly
	 * hidden. It now delegates to {@see self::listing_visibility_sql()} so the
	 * listing surfaces gain `private` discoverability. Kept private and thin to
	 * avoid churning every caller in one commit.
	 *
	 * @param int|null $user_id Viewer ID.
	 * @return array{0:string,1:array}
	 */
	private static function visibility_predicate_for( ?int $user_id ): array {
		return self::listing_visibility_sql( $user_id );
	}

	/**
	 * Effective-visibility clause: a space is no more visible than its category.
	 *
	 * An owner who marks a category `hidden` reasonably reads that as covering
	 * what is inside it — nothing in the admin UI says otherwise — but a space
	 * carries its own `visibility` column and nothing ever consulted the
	 * parent, so a `public` space in a `hidden` category was served to
	 * anonymous visitors.
	 *
	 * Resolved at READ time rather than cascaded onto rows on save: the value
	 * then stays correct when a category's visibility changes later, and we
	 * never rewrite a `visibility` the owner did not edit. The cost is this
	 * clause on listing queries; `category_id` is indexed and the subquery is
	 * over a table with tens of rows, not thousands.
	 *
	 * Uncategorised spaces (`category_id` NULL or 0) are unaffected — there is
	 * no parent to inherit from.
	 *
	 * MEMBERSHIP OVERRIDES IT. `hidden` means the same thing on a category as
	 * it has always meant on a space: only members can find this. A hidden
	 * SPACE stays listed for its own members, so a space inside a hidden
	 * CATEGORY must too — otherwise the two states the owner reads as one word
	 * behave differently, and a member of a private space loses it from their
	 * own directory because the owner tidied the category it sits in. That is
	 * why callers compose this into the public/private disjunct rather than
	 * ANDing it across the whole predicate; the membership disjunct is not
	 * subject to it. {@see self::concealed_by_category()} exempts the same
	 * viewers on the read side, so a card in a listing always opens.
	 *
	 * @param int|null $user_id Viewer ID (0/null for guests).
	 * @param string   $col     Spaces-table alias prefix, including trailing dot, or ''.
	 * @return string Bare SQL condition, or '' when unrestricted.
	 */
	private static function parent_category_clause( ?int $user_id, string $col ): string {
		[ $cat_where ] = \Jetonomy\Models\Category::listing_visibility_sql( $user_id );

		if ( '1=1' === $cat_where ) {
			return '';
		}

		$categories_table = \Jetonomy\table( 'categories' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $categories_table is a trusted prefixed name; $cat_where is literal SQL from Category::listing_visibility_sql() (no placeholders in the guest/member branches).
		return "({$col}category_id IS NULL OR {$col}category_id = 0 OR {$col}category_id IN (SELECT id FROM {$categories_table} WHERE {$cat_where}))";
	}

	/**
	 * `AND <clause>` form of {@see self::parent_category_clause()}, for a
	 * predicate with no membership disjunct to keep outside it (a guest).
	 *
	 * @param int|null $user_id Viewer ID.
	 * @param string   $col     Alias prefix including trailing dot, or ''.
	 * @return string
	 */
	private static function parent_category_and( ?int $user_id, string $col ): string {
		$clause = self::parent_category_clause( $user_id, $col );

		return '' === $clause ? '' : ' AND ' . $clause;
	}

	/**
	 * Should this space's EXISTENCE be concealed from the viewer?
	 *
	 * A `hidden` space promises "only members can find this space". Listings
	 * already honour that (listing_visibility_sql), but a direct URL would
	 * answer HTTP 200 with the space's title — disclosing that the space
	 * exists and what it is called (product decision:
	 * a non-member gets a 404, the stronger reading of "hidden").
	 *
	 * Semantics deliberately mirror the single-post space gate
	 * (templates/views/single-post.php): visible to members and
	 * `manage_options` only. `private` spaces stay discoverable by design —
	 * this concerns `hidden` exclusively.
	 *
	 * @param object   $space   Space row (needs ->id and ->visibility).
	 * @param int|null $user_id Viewer ID (0/null for guests).
	 * @return bool True when the viewer must see a 404, not a gate page.
	 */
	public static function concealed_from_viewer( object $space, ?int $user_id ): bool {
		if ( user_can( (int) $user_id, 'manage_options' ) ) {
			return false;
		}

		// A space inside a category the viewer cannot see is concealed whatever
		// the space's OWN visibility says. A public space in a `hidden`
		// category answered HTTP 200 with its title to anyone holding the URL,
		// which made a hidden category cosmetic - the owner staged content in
		// it and it was publicly reachable the whole time. Members of the space
		// itself are exempt (concealed_by_category() checks admitted() first);
		// everyone else gets the hidden category's answer.
		if ( self::concealed_by_category( $space, $user_id ) ) {
			return true;
		}

		if ( 'hidden' !== ( $space->visibility ?? '' ) ) {
			return false;
		}
		if ( ! $user_id ) {
			return true;
		}
		// A viewer admitted by an access rule (e.g. a paid tier) is not a
		// stranger - concealing the space from them would 404 the very people
		// the rule exists to let in.
		return ! self::admitted( (int) $space->id, (int) $user_id );
	}

	/**
	 * Must this viewer be kept from the space's NAME (tab title, <head>)?
	 *
	 * Wider than concealed_from_viewer(): a private space answers 200 with a
	 * gate, but a guest is only shown its name where the owner lists private
	 * spaces to guests (Settings - Access Control - locked preview). With the
	 * preview off the body says only "This space is private", so the title
	 * must not say more.
	 *
	 * @param object   $space   Space row.
	 * @param int|null $user_id Viewer ID (0/null for guests).
	 */
	public static function name_withheld_from_viewer( object $space, ?int $user_id ): bool {
		if ( self::concealed_from_viewer( $space, $user_id ) ) {
			return true;
		}
		return ! $user_id && 'private' === ( $space->visibility ?? '' ) && ! self::guest_teasers_on();
	}

	/**
	 * The name a gate page (403 / ban / join prompt) may show this viewer:
	 * the title, or "Private space" for a hidden space or a withheld name.
	 * Every gate's breadcrumb and button read this, so none can leak the title.
	 *
	 * @param object   $space   Space row.
	 * @param int|null $user_id Viewer ID (0/null for guests).
	 */
	public static function gate_name( object $space, ?int $user_id ): string {
		if ( 'hidden' === ( $space->visibility ?? '' ) || self::name_withheld_from_viewer( $space, $user_id ) ) {
			/* translators: %s: a singular label, lowercase (space, group or reply). */
			return sprintf( __( 'Private %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
		}
		return (string) $space->title;
	}

	/**
	 * Whether the owner lists private spaces to guests as locked cards.
	 */
	private static function guest_teasers_on(): bool {
		return ! empty( get_option( 'jetonomy_settings', array() )['guest_private_teasers'] );
	}

	/**
	 * Does this space's parent category conceal it from the viewer?
	 *
	 * Same predicate the category's own listing uses, asked about one row, so
	 * the rule lives in exactly one place ({@see
	 * Category::listing_visibility_sql()}). Uncategorised spaces have no parent
	 * to inherit from and are never concealed this way.
	 *
	 * @param object   $space   Space row (needs ->category_id).
	 * @param int|null $user_id Viewer ID (0/null for guests).
	 * @return bool
	 */
	public static function concealed_by_category( object $space, ?int $user_id ): bool {
		$category_id = (int) ( $space->category_id ?? 0 );

		if ( $category_id <= 0 ) {
			return false;
		}

		$user_id = $user_id ?? get_current_user_id();

		// Membership overrides the parent, exactly as it does in the listing
		// predicate: a hidden category withholds its spaces from strangers, not
		// from the members of a space inside it. Checked before the memo
		// because the answer is per space, not per category.
		if ( $user_id > 0 && self::admitted( (int) ( $space->id ?? 0 ), (int) $user_id ) ) {
			return false;
		}

		$memo = (int) $user_id . ':' . $category_id;

		// Memoised for the request. Permission_Engine::can( 'read', $space )
		// asks this once per space on a topic list, and the answer for one
		// (viewer, category) pair cannot change inside a request - without the
		// memo a 50-row list that spans 6 categories runs 50 queries where 6
		// would do.
		if ( isset( self::$category_conceal_memo[ $memo ] ) ) {
			return self::$category_conceal_memo[ $memo ];
		}

		[ $cat_where, $cat_values ] = Category::listing_visibility_sql( $user_id );

		if ( '1=1' === $cat_where ) {
			self::$category_conceal_memo[ $memo ] = false;
			return false;
		}

		$categories_table = \Jetonomy\table( 'categories' );
		$sql              = "SELECT id FROM {$categories_table} WHERE id = %d AND {$cat_where}";
		$values           = array_merge( array( $category_id ), $cat_values );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $categories_table is a trusted prefixed name; $cat_where is literal SQL from Category::listing_visibility_sql().
		$visible = (bool) static::db()->get_var( static::db()->prepare( $sql, ...$values ) );

		self::$category_conceal_memo[ $memo ] = ! $visible;

		return ! $visible;
	}

	/**
	 * Per-request memo for {@see self::concealed_by_category()}.
	 *
	 * Keyed "{user_id}:{category_id}". Request-scoped on purpose: a category's
	 * visibility change lands on the next request, and nothing here is worth a
	 * cache key to invalidate.
	 *
	 * @var array<string, bool>
	 */
	private static array $category_conceal_memo = array();

	/**
	 * Is this viewer admitted to this space?
	 *
	 * THE admission question, and the only place the answer is spelled out.
	 *
	 * Jetonomy derives access from the rule at read time and deliberately keeps
	 * no copy of the roster - that is why a rule added later works
	 * retroactively, and why a roster row is not the test. A learner enrolled
	 * BEFORE a course got its space has no membership row and never will, yet
	 * the rule admits them and the space itself lets them straight in.
	 *
	 * @param int $space_id Space.
	 * @param int $user_id  Viewer; 0 for anonymous.
	 * @return bool
	 */
	public static function admitted( int $space_id, int $user_id ): bool {
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		return SpaceMember::is_member( $space_id, $user_id )
			|| AccessRule::grants_access( $user_id, $space_id );
	}

	/**
	 * May this viewer READ this space and the things that describe it?
	 *
	 * Public spaces are readable by anyone. Private and hidden ones require
	 * admission - which is membership OR a rule, never membership alone.
	 *
	 * It exists because the REST layer answered this question in its own words
	 * and got it wrong in the direction that matters: a learner holding the
	 * course's access rule was admitted by the web page and refused a 403 by
	 * the API for the same space, so the app could not show a room the browser
	 * could. Two surfaces disagreeing about one viewer is the defect, and one
	 * predicate is what stops a third surface inventing a third answer.
	 *
	 * NOT for roster questions. "Are you already a member", "is this user on
	 * the roster to remove or promote" are about the membership row itself and
	 * must keep asking SpaceMember directly - a rule-admitted viewer has no row
	 * to remove, and answering those with admission would be wrong.
	 *
	 * @param object $space   Space row (needs ->id and ->visibility).
	 * @param int    $user_id Viewer; 0 for anonymous.
	 * @return bool
	 */
	public static function readable_by_viewer( object $space, int $user_id ): bool {
		// The parent category is asked FIRST and is not overridable by
		// admission: a public space inside a `hidden` category must not answer
		// GET /spaces/{id} with 200 to a stranger holding the id, or the category's promise
		// would be cosmetic on the API while the browser path (concealed_from_viewer)
		// honours it. Same question, one answer.
		if ( self::concealed_by_category( $space, $user_id ) ) {
			return false;
		}

		if ( ! in_array( (string) ( $space->visibility ?? '' ), array( 'private', 'hidden' ), true ) ) {
			return true;
		}

		// The owner reads every space. admitted() deliberately does NOT say
		// this - it answers "is this viewer admitted", and an administrator who
		// is not a member is not admitted; that method also backs roster
		// decisions where claiming otherwise would be wrong. So the bypass
		// belongs here, on the READ question. Without it GET /spaces/{id}
		// answered 403 to an administrator for a private space they were not a
		// member of, while the space page in the browser (which checks
		// manage_options directly) let the same person straight in - the app
		// could not open a space the owner was already looking at.
		if ( $user_id > 0 && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		return self::admitted( (int) ( $space->id ?? 0 ), $user_id );
	}

	/**
	 * How many spaces a category preview shows before "View all".
	 *
	 * The one place the number lives: the grid slices to it and the home and
	 * REST tree ask the model for exactly that many, so no view loads rows it
	 * will not render.
	 *
	 * @since 2.2.0
	 *
	 * @return int
	 */
	public static function preview_limit(): int {
		/**
		 * Filter how many spaces a category preview shows before "View all".
		 *
		 * @param int $limit Default 6.
		 */
		return max( 1, (int) apply_filters( 'jetonomy_space_preview_limit', 6 ) );
	}

	/**
	 * The first $per_category spaces of EVERY category the viewer can see, plus
	 * the viewer's true space count per category.
	 *
	 * Replaces visible_by_category(), which read every visible space (SELECT *,
	 * no LIMIT) and grouped them in PHP. Rows loaded here are bounded by
	 * $per_category x categories, whatever the community holds:
	 *  1. one grouped COUNT(*) (category_id, visibility) for the counts;
	 *  2. one UNION ALL of per-category `ORDER BY sort_order, title LIMIT n`
	 *     branches (portable: no window functions, each branch walks the
	 *     category_sort index), chunked so the statement stays small.
	 *
	 * Cached 600s per viewer bucket and $per_category under a generation key:
	 * guest and admin are shared classes, every other viewer gets a per-user
	 * key (the membership subquery binds their id). The key embeds
	 * cat_tree_gen, bumped by bump_tree_generation() from Space writes and the
	 * Category admin CRUD - the tree holds row COPIES, so a rename would
	 * otherwise be served stale. Caching is SKIPPED when a third party
	 * filters jetonomy_space_listing_visibility_sql.
	 *
	 * @since 2.2.0
	 *
	 * @param int      $per_category Max spaces per category (>= 1).
	 * @param int|null $user_id      Viewer ID; null = current user.
	 * @return array{spaces: array<int, object[]>, counts: array<int, int>} Both keyed by category_id (0 = uncategorized).
	 */
	public static function top_by_category( int $per_category, ?int $user_id = null ): array {
		$per_category = max( 1, $per_category );
		$user_id      = $user_id ?? get_current_user_id();
		$cacheable    = ! has_filter( 'jetonomy_space_listing_visibility_sql' );

		[ $vis_where, $vis_values ] = self::visibility_predicate_for( $user_id );

		$key = '';
		if ( $cacheable ) {
			$bucket = 'guest';
			if ( $user_id > 0 ) {
				$bucket = ( '1=1' === $vis_where ) ? 'admin' : "u{$user_id}";
			}
			$key    = 'cat_top:' . (int) Cache::get( 'cat_tree_gen' ) . ":{$per_category}:{$bucket}";
			$cached = Cache::get( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$db     = static::db();
		$table  = static::table();
		$counts = array();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where comes from visibility_predicate_for() with literal SQL + %d placeholders.
		$count_sql = "SELECT category_id, COUNT(*) AS n FROM {$table} WHERE {$vis_where} GROUP BY category_id";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$count_rows = $db->get_results( empty( $vis_values ) ? $count_sql : $db->prepare( $count_sql, ...$vis_values ) );
		foreach ( $count_rows ?: array() as $row ) {
			$counts[ (int) $row->category_id ] = (int) $row->n;
		}

		$spaces = array();
		// ponytail: ordered by sort_order then title like the category page; chunk keeps each statement under ~50 branches.
		foreach ( array_chunk( array_keys( $counts ), 50 ) as $chunk ) {
			$branches = array();
			foreach ( $chunk as $category_id ) {
				// A derived table, not a bracketed SELECT: SQLite sites refuse the brackets.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- literal SQL, every value bound.
				$branches[] = 'SELECT * FROM (' . $db->prepare( "SELECT * FROM {$table} WHERE category_id = %d AND {$vis_where} ORDER BY sort_order ASC, title ASC LIMIT %d", $category_id, ...array_merge( $vis_values, array( $per_category ) ) ) . ') c' . (int) $category_id;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- each branch prepared above.
			foreach ( $db->get_results( implode( ' UNION ALL ', $branches ) ) ?: array() as $row ) {
				$spaces[ (int) $row->category_id ][] = $row;
			}
		}

		$tree = array(
			'spaces' => $spaces,
			'counts' => $counts,
		);
		if ( $cacheable ) {
			Cache::set( $key, $tree, 600 );
		}

		return $tree;
	}

	/**
	 * Bump the tree generation so every cat_top:{gen}:{n}:{bucket} key goes
	 * cold — the per-user bucket set is unenumerable, so a
	 * generation bump is the sanctioned versioned-key invalidation. A
	 * missing/evicted gen re-seeds at 1; a lingering old key under a reused
	 * gen is bounded by the 600s data TTL (documented, same worst case as
	 * TTL-only).
	 */
	public static function bump_tree_generation(): void {
		$gen = (int) Cache::get( 'cat_tree_gen' );
		Cache::set( 'cat_tree_gen', $gen + 1, 0 );
	}

	/**
	 * Top-level spaces in one category, visible to the viewer.
	 *
	 * $limit defaults to 0 (no bound) so existing callers are unchanged, but
	 * every VIEW should pass one: a category page rendered every space it held,
	 * which is fine at five and unusable at two thousand.
	 *
	 * A CHILD space is listed here too, under the category it was assigned.
	 * The query does not filter on `parent_id`, so a child space is listed under its own
	 * category and an imported sub-forum is reachable from the directory (nothing else
	 * nests children: `list_children()` has no callers in free, Pro or the templates).
	 *
	 * A child therefore appears exactly ONCE, under its own category. It is
	 * deliberately not also nested under its parent: the same space listed
	 * twice on one page reads as a bug.
	 *
	 * @param int      $category_id Category id.
	 * @param int|null $user_id     Viewer; null = current user.
	 * @param int      $limit       0 = all.
	 * @param int      $offset      Rows to skip.
	 * @return object[]
	 */
	public static function list_by_category( int $category_id, ?int $user_id = null, int $limit = 0, int $offset = 0 ): array {
		[ $vis_where, $vis_values ] = self::visibility_predicate_for( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where comes from visibility_predicate_for() with literal SQL + %d placeholders.
		$sql    = 'SELECT * FROM ' . static::table() . " WHERE category_id = %d AND {$vis_where} ORDER BY sort_order ASC, title ASC";
		$values = array_merge( array( $category_id ), $vis_values );

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$values[] = $limit;
			$values[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above with bound %d values.
		return static::db()->get_results( static::db()->prepare( $sql, ...$values ) ) ?: array();
	}

	/**
	 * Count top-level spaces in a category, for pagination totals.
	 *
	 * @param int      $category_id Category id.
	 * @param int|null $user_id     Viewer; null = current user.
	 * @return int
	 */
	public static function count_by_category( int $category_id, ?int $user_id = null ): int {
		[ $vis_where, $vis_values ] = self::visibility_predicate_for( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where comes from visibility_predicate_for().
		$sql    = 'SELECT COUNT(*) FROM ' . static::table() . " WHERE category_id = %d AND {$vis_where}";
		$values = array_merge( array( $category_id ), $vis_values );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return (int) static::db()->get_var( static::db()->prepare( $sql, ...$values ) );
	}

	/**
	 * List uncategorized top-level spaces visible to a given viewer.
	 *
	 * @param int|null $user_id Viewer ID; null = current user.
	 * @return object[]
	 */
	public static function list_uncategorized( ?int $user_id = null, int $limit = 0, int $offset = 0 ): array {
		[ $vis_where, $vis_values ] = self::visibility_predicate_for( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where comes from visibility_predicate_for() with literal SQL + %d placeholders.
		$sql = 'SELECT * FROM ' . static::table() . " WHERE (category_id IS NULL OR category_id = 0) AND {$vis_where} ORDER BY sort_order ASC, title ASC";

		$values = $vis_values;
		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$values[] = $limit;
			$values[] = max( 0, $offset );
		}

		if ( empty( $values ) ) {
			return static::db()->get_results( $sql ) ?: array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared with bound %d values.
		return static::db()->get_results( static::db()->prepare( $sql, ...$values ) ) ?: array();
	}

	/**
	 * Count uncategorized top-level spaces, for pagination totals.
	 *
	 * @param int|null $user_id Viewer; null = current user.
	 * @return int
	 */
	public static function count_uncategorized( ?int $user_id = null ): int {
		[ $vis_where, $vis_values ] = self::visibility_predicate_for( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where comes from visibility_predicate_for().
		$sql = 'SELECT COUNT(*) FROM ' . static::table() . " WHERE (category_id IS NULL OR category_id = 0) AND {$vis_where}";

		if ( empty( $vis_values ) ) {
			return (int) static::db()->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return (int) static::db()->get_var( static::db()->prepare( $sql, ...$vis_values ) );
	}

	/**
	 * List child spaces for a given parent space.
	 *
	 * @param int $parent_id
	 * @return object[]
	 */
	public static function list_children( int $parent_id, ?int $user_id = null ): array {
		if ( $parent_id <= 0 ) {
			return array();
		}

		// Visibility-filtered, like every other listing. This method had no
		// callers at all until the sub-space strip was built on it, so it had
		// never had to answer the question - and shipping the first caller
		// against an unfiltered query is how a private sub-forum would have
		// appeared under a public parent.
		[ $vis_sql, $vis_params ] = self::listing_visibility_sql( $user_id );

		$params = array_merge( array( $parent_id ), $vis_params );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_sql is literal SQL from listing_visibility_sql().
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT * FROM ' . static::table()
					. " WHERE parent_id = %d AND status = 'active' AND {$vis_sql}"
					. ' ORDER BY sort_order ASC, title ASC',
				$params
			)
		) ?: array();
	}

	/**
	 * Increment the post_count and update activity timestamps.
	 *
	 * @param int $id Space ID.
	 * @param int $by Amount to add (use negative value to decrement).
	 */
	public static function increment_post_count( int $id, int $by = 1 ): void {
		$now = now();
		// Only a new topic is activity: removing one (delete, trash, move out)
		// must not make a quiet space jump up the "active" listings.
		$activity = $by > 0 ? 'last_activity_at = %s, ' : '';
		$args     = $by > 0 ? array( $by, $now, $now, $id ) : array( $by, $now, $id );
		static::db()->query(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $activity is one of two fixed fragments.
				'UPDATE ' . static::table() . " SET post_count = GREATEST(post_count + %d, 0), {$activity}updated_at = %s WHERE id = %d",
				...$args
			)
		);
		self::bust_cache( $id );
		// The space's cached JSON-LD lists its recent posts + post_count —
		// every publish transition and move lands here with the space id in
		// hand, making this the single bust point for it.
		Cache::delete( "schema:space:{$id}" );
		// The home pulse sums these counters; without this its topic count
		// stayed stale for the transient's full hour.
		delete_transient( 'jetonomy_community_pulse' );
	}

	/**
	 * Increment the member_count and update updated_at.
	 *
	 * @param int $id Space ID.
	 * @param int $by Amount to add (use negative value to decrement).
	 */
	public static function increment_member_count( int $id, int $by = 1 ): void {
		$now = now();
		static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET member_count = GREATEST(member_count + %d, 0), updated_at = %s WHERE id = %d',
				$by,
				$now,
				$id
			)
		);
		self::bust_cache( $id );
	}

	/**
	 * List all spaces filtered by status.
	 *
	 * @param string $status Row status value to filter by (e.g. 'active', 'archived').
	 * @param int    $limit  Max rows to return. 0 = unbounded (default,
	 *                       preserves pre-1.4.3 behaviour for every caller
	 *                       that did not opt in to pagination).
	 * @param int    $offset Row offset. Ignored when $limit = 0.
	 * @return object[]
	 */
	public static function list_all( string $status = 'active', int $limit = 0, int $offset = 0 ): array {
		$base = 'SELECT * FROM ' . static::table() . ' WHERE status = %s ORDER BY title ASC';
		if ( $limit > 0 ) {
			return static::db()->get_results(
				static::db()->prepare( $base . ' LIMIT %d OFFSET %d', $status, $limit, max( 0, $offset ) )
			) ?: array();
		}
		return static::db()->get_results(
			static::db()->prepare( $base, $status )
		) ?: array();
	}

	/**
	 * Hydrate space rows for a given set of IDs.
	 *
	 * Single indexed query — used by paths that already know which spaces they
	 * want (e.g. postable_by_me starts from `space_members`, then needs the
	 * row data). Keeps the order of the input IDs so callers can preserve their
	 * own ranking.
	 *
	 * @param int[] $ids
	 * @return object[] Sparse — only IDs that exist + are active are returned.
	 */
	public static function list_by_ids( array $ids ): array {
		$ids = array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 );
		if ( empty( $ids ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = static::db()->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . " WHERE id IN ({$placeholders})",
				...$ids
			)
		) ?: array();

		// Re-order to match input.
		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (int) $row->id ] = $row;
		}
		$ordered = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$ordered[] = $by_id[ $id ];
			}
		}
		return $ordered;
	}

	/**
	 * List spaces visible to a given user, with pagination.
	 *
	 * Visibility rules (all resolved in SQL — no PHP-side filtering):
	 * - Logged-out users: only public spaces.
	 * - Logged-in non-admins: public spaces + private/hidden spaces where the user
	 *   is a member (LEFT JOIN on space_members).
	 * - WP admins (manage_options): all spaces regardless of visibility.
	 *
	 * @param int         $user_id     Current user ID (0 for guests).
	 * @param int|null    $category_id Optional category filter.
	 * @param string|null $type        Optional type filter (e.g. 'forum', 'qa').
	 * @param string|null $visibility  Optional explicit visibility filter.
	 * @param int         $per_page    Items per page.
	 * @param int         $offset      SQL OFFSET.
	 * @param string      $order_by    ORDER BY clause (pre-sanitised).
	 * @return array{spaces: object[], total: int}
	 */
	public static function list_visible(
		int $user_id,
		?int $category_id = null,
		?string $type = null,
		?string $visibility = null,
		int $per_page = 20,
		int $offset = 0,
		string $order_by = 'sort_order ASC, title ASC'
	): array {
		$db           = static::db();
		$spaces_table = static::table();

		// $members_table and $is_admin are gone with the membership JOIN and the
		// hand-rolled gate: listing_visibility_sql() resolves the admin case ("1=1")
		// and the membership subquery itself.

		$where  = array();
		$values = array();

		// Category filter.
		if ( $category_id ) {
			$where[]  = 's.category_id = %d';
			$values[] = $category_id;
		}

		// Type filter.
		if ( $type ) {
			$where[]  = 's.type = %s';
			$values[] = $type;
		}

		// Explicit visibility filter — NARROWS the result set within what the
		// viewer is already allowed to see. It must never stand in for the
		// viewer gate below: passing visibility=hidden|private must not skip the gate, or
		// every such space is exposed to guests.
		if ( $visibility ) {
			$where[]  = 's.visibility = %s';
			$values[] = $visibility;
		}

		// Viewer visibility gate — ALWAYS applied, regardless of any explicit
		// visibility filter, so the filter can only ever return a subset of the
		// caller's visible spaces (fail closed).
		//
		// One predicate, listing_visibility_sql(), serves every listing surface - the
		// community home, search, fulltext, REST and the app - so they cannot disagree.
		// `private` spaces are deliberately DISCOVERABLE (see that method's contract), and
		// the jetonomy_space_listing_visibility_sql filter reaches REST too.
		//
		// Content stays gated by content_visibility_sql(): a private space's CARD
		// is discoverable, its posts are not.
		[ $vis_where, $vis_values ] = self::listing_visibility_sql( $user_id, 's' );

		$where[] = $vis_where;
		$values  = array_merge( $values, $vis_values );

		/**
		 * Filter space query parameters before execution.
		 *
		 * @param array    $args    Query parameters: where (clauses), values, order_by, per_page, offset.
		 * @param int      $user_id Current user ID (0 for guests).
		 */
		$args = apply_filters(
			'jetonomy_spaces_query_args',
			array(
				'where'    => $where,
				'values'   => $values,
				'order_by' => $order_by,
				'per_page' => $per_page,
				'offset'   => $offset,
			),
			$user_id
		);

		$where    = $args['where'];
		$values   = $args['values'];
		$order_by = $args['order_by'];
		$per_page = (int) $args['per_page'];
		$offset   = (int) $args['offset'];

		$where_sql = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		// No membership JOIN: listing_visibility_sql() expresses membership as a
		// subquery, so there is no LEFT JOIN and no DISTINCT to guard its fan-out: one
		// fewer join and no de-duplication pass on the space listing, which matters on
		// installs with thousands of spaces.

		// Count query.
		$count_sql = "SELECT COUNT(s.id) FROM {$spaces_table} s {$where_sql}";

		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $db->get_var( $db->prepare( $count_sql, ...$values ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $db->get_var( $count_sql );
		}

		// Data query.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data_sql = "SELECT s.* FROM {$spaces_table} s {$where_sql} ORDER BY s.{$order_by} LIMIT %d OFFSET %d";

		$all_values   = $values;
		$all_values[] = $per_page;
		$all_values[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$spaces = $db->get_results( $db->prepare( $data_sql, ...$all_values ) ) ?: array();

		return array(
			'spaces' => $spaces,
			'total'  => $total,
		);
	}

	/**
	 * Per-request memo of DECODED settings arrays, keyed by space id.
	 *
	 * The row itself rides the space:{id} cache; this only avoids
	 * re-json_decode-ing the same blob 20x per space page (one per card).
	 * Reset inside bust_cache() — merge_settings() is read-modify-write, so
	 * a memo the existing bust cannot reach would silently revert the first
	 * of two settings writes in one process.
	 *
	 * @var array<int, array>
	 */
	private static array $settings_memo = array();

	/**
	 * Whether the memo reset is registered with Cache::flush().
	 *
	 * @var bool
	 */
	private static bool $settings_memo_registered = false;

	/**
	 * Return the decoded settings array for a space.
	 *
	 * @param int $id Space ID.
	 * @return array Settings key/value pairs, or empty array if none.
	 */
	public static function get_settings( int $id ): array {
		if ( ! self::$settings_memo_registered ) {
			self::$settings_memo_registered = true;
			Cache::register_memo_reset(
				static function (): void {
					self::$settings_memo = array();
				}
			);
		}

		if ( array_key_exists( $id, self::$settings_memo ) ) {
			return self::$settings_memo[ $id ];
		}

		$row = static::find( $id );
		if ( ! $row || empty( $row->settings ) ) {
			$decoded = array();
		} else {
			$decoded = json_decode( $row->settings, true );
			$decoded = is_array( $decoded ) ? $decoded : array();
		}

		self::$settings_memo[ $id ] = $decoded;
		return $decoded;
	}

	/**
	 * Has the owner marked this space as mature?
	 *
	 * A per-space setting (`mature`, saved like every other space setting). The
	 * mobile app hides mature spaces and their posts until a member chooses to
	 * see them (store policy); the website itself does not filter on it.
	 *
	 * @param int $id Space ID.
	 */
	public static function is_mature( int $id ): bool {
		return ! empty( self::get_settings( $id )['mature'] );
	}

	/**
	 * Resolve posts_per_page for a space: space setting → global setting → 20.
	 *
	 * @param int $space_id Space ID.
	 * @return int Resolved posts per page.
	 */
	public static function get_posts_per_page( int $space_id ): int {
		$space_settings = self::get_settings( $space_id );
		if ( ! empty( $space_settings['posts_per_page'] ) ) {
			return (int) $space_settings['posts_per_page'];
		}

		$global = get_option( 'jetonomy_settings', array() );
		return (int) ( $global['posts_per_page'] ?? 20 );
	}

	/**
	 * Merge incoming settings into a space's stored settings, normalized.
	 *
	 * Every writer (wp-admin AJAX, REST PATCH, CLI) goes through here so the
	 * stored JSON has one shape. Two rules it enforces, both learned the hard
	 * way:
	 *
	 * - MERGE, never replace. A caller sending one key must not wipe prefixes,
	 *   SEO overrides, or feature toggles it never mentioned.
	 * - A cleared `posts_per_page` DROPS the key instead of storing `""` or 0.
	 *   The front-end edit form sends `""` for "use the default"; storing that
	 *   left a phantom per-space value that read back as a limit of 1 on any
	 *   surface resolving it with `??`. Absent means
	 *   "fall through to global", and only absent says it unambiguously.
	 *
	 * @param int   $space_id Space ID.
	 * @param array $incoming Settings keys the caller wants to change.
	 * @return array Merged, normalized settings ready to encode.
	 */
	public static function merge_settings( int $space_id, array $incoming ): array {
		// Keys starting with '_' are written by the plugin itself, never by an editor.
		foreach ( array_keys( $incoming ) as $key ) {
			if ( str_starts_with( (string) $key, '_' ) ) {
				unset( $incoming[ $key ] );
			}
		}

		if ( isset( $incoming['prefixes'] ) && is_array( $incoming['prefixes'] ) ) {
			$clean_prefixes = array();
			foreach ( $incoming['prefixes'] as $prefix ) {
				$name  = sanitize_text_field( $prefix['name'] ?? '' );
				$color = sanitize_hex_color( $prefix['color'] ?? '' );
				if ( $name && $color ) {
					$clean_prefixes[] = array(
						'name'  => $name,
						'color' => $color,
					);
				}
			}
			$incoming['prefixes'] = $clean_prefixes;
		}

		// An explicitly empty restriction means "no per-space restriction", so the
		// key has to be REMOVED, not stored as ''. Permission_Engine Layer 4 uses
		// ! empty() so '' would behave correctly today, but a stored '' is a
		// phantom value that reads as configured, and the same merge carries it
		// forward forever.
		$clear_restrictions = array();
		foreach ( array( 'who_can_post', 'who_can_reply' ) as $restriction_key ) {
			if ( array_key_exists( $restriction_key, $incoming ) && '' === (string) $incoming[ $restriction_key ] ) {
				unset( $incoming[ $restriction_key ] );
				$clear_restrictions[] = $restriction_key;
			}
		}

		$clear_per_page = false;
		if ( array_key_exists( 'posts_per_page', $incoming ) ) {
			$per_page = $incoming['posts_per_page'];
			if ( null === $per_page || '' === $per_page || (int) $per_page <= 0 ) {
				unset( $incoming['posts_per_page'] );
				$clear_per_page = true;
			} else {
				$incoming['posts_per_page'] = max( 1, min( 100, (int) $per_page ) );
			}
		}

		$merged = array_merge( self::get_settings( $space_id ), $incoming );

		foreach ( $clear_restrictions as $restriction_key ) {
			unset( $merged[ $restriction_key ] );
		}

		// The key was cleared, so strip what the merge carried over from the
		// previously stored value — otherwise "clear this" silently no-ops.
		if ( $clear_per_page ) {
			unset( $merged['posts_per_page'] );
		}

		return $merged;
	}

	/**
	 * Just the valid `visibility` values, for validation and REST/ability enums.
	 *
	 * Derived from visibility_levels() so a level can never be offerable in a
	 * form but rejected by a validator, or the reverse.
	 *
	 * @return string[]
	 */
	public static function visibility_values(): array {
		return array_keys( self::visibility_levels() );
	}

	/**
	 * The visibility levels a space can have, with the copy shown to whoever
	 * picks one.
	 *
	 * The single source for every surface that offers the choice. This list was
	 * hand-written in three places (wp-admin, the front-end space form, and the
	 * new-space form) and two of them had drifted: they offered only public and
	 * private. That drift was not cosmetic — it silently published hidden
	 * spaces. A form that cannot represent `hidden` renders no selected option,
	 * so the browser falls back to the first one (public), and saving anything
	 * at all PATCHed visibility to public. Deriving the list from one place is
	 * what stops a fourth surface from drifting the same way.
	 *
	 * The descriptions carry the distinction the levels are named for: private
	 * is discoverable but unreadable, hidden is neither. Owners were asking
	 * support which one hides a space; the form should answer that itself.
	 *
	 * @return array<string,array{label:string,description:string}> Keyed by the
	 *         `visibility` enum in jt_spaces (schema: public|private|hidden).
	 */
	public static function visibility_levels(): array {
		return array(
			'public'  => array(
				'label'       => __( 'Public', 'jetonomy' ),
				'description' => __( 'Anyone can find it and read it.', 'jetonomy' ),
			),
			'private' => array(
				'label'       => __( 'Private', 'jetonomy' ),
				'description' => sprintf( /* translators: %s: the plural member label, lowercase (e.g. members). */ __( 'Anyone can find it, but only %s can read it.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) ),
			),
			'hidden'  => array(
				'label'       => __( 'Hidden', 'jetonomy' ),
				'description' => sprintf( /* translators: %s: the plural member label, lowercase (e.g. members). */ __( 'Only %s can find it. It is invite-only.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) ),
			),
		);
	}

	/**
	 * Space types a space can be. Mirrors the `type` ENUM in class-schema.php;
	 * MySQL silently stores '' for anything else, so every writer validates
	 * against this list rather than a local copy.
	 *
	 * @return string[]
	 */
	public static function valid_types(): array {
		return array( 'forum', 'qa', 'ideas', 'feed' );
	}

	/**
	 * Refuse a write whose `type` is not a valid space type.
	 *
	 * The one gate for every writer (REST, admin AJAX, CLI, Abilities,
	 * importers, integrations): without it MySQL coerces an unknown value to
	 * '' and the space loses every type-driven view.
	 *
	 * @param array $data Column data about to be written.
	 * @return \WP_Error|null Null when `type` is absent or valid.
	 */
	private static function check_type( array $data ): ?\WP_Error {
		if ( ! array_key_exists( 'type', $data ) || in_array( $data['type'], self::valid_types(), true ) ) {
			return null;
		}
		return new \WP_Error(
			'jetonomy_invalid_space_type',
			sprintf(
				/* translators: 1: the singular Space label, lowercase, 2: rejected type, 3: comma-separated list of valid types. */
				__( 'Invalid %1$s type "%2$s". Use one of: %3$s.', 'jetonomy' ),
				\Jetonomy\space_label( false, true ),
				is_scalar( $data['type'] ) ? (string) $data['type'] : gettype( $data['type'] ),
				implode( ', ', self::valid_types() )
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * How a non-member gets into a space, from its visibility + join_policy.
	 *
	 * - 'invite'  : hidden, or invite-only - only an invite link admits.
	 * - 'request' : approval policy, or a private space - joining files a
	 *               JoinRequest for an admin to review.
	 * - 'open'    : anyone may join directly.
	 *
	 * The single statement of the rule SpaceMember::join() enforces, so the
	 * join gate and the request-queue cleanup in update() cannot disagree.
	 *
	 * @param string $visibility  'public' | 'private' | 'hidden'.
	 * @param string $join_policy 'open' | 'approval' | 'invite'.
	 * @return string 'invite' | 'request' | 'open'
	 */
	public static function join_mode( string $visibility, string $join_policy ): string {
		// shortcut: 'private' => request also covers rows saved before 2.0.2
		// normalised private+open to approval; drop it once no such rows can exist.
		if ( 'invite' === $join_policy || 'hidden' === $visibility ) {
			return 'invite';
		}
		if ( 'approval' === $join_policy || 'private' === $visibility ) {
			return 'request';
		}
		return 'open';
	}

	/**
	 * The join policy a viewer actually meets on this space: 'invite' |
	 * 'approval' | 'open', derived from join_mode() so templates, badges and the
	 * join endpoint can never disagree (a hidden space is invite-only, a private
	 * one never open).
	 *
	 * @param object $space Space row.
	 * @return string
	 */
	public static function effective_join_policy( object $space ): string {
		$mode = self::join_mode( (string) ( $space->visibility ?? 'public' ), (string) ( $space->join_policy ?? 'open' ) );
		return 'request' === $mode ? 'approval' : $mode;
	}

	/**
	 * Validate the cross-field rule between visibility and join_policy.
	 *
	 * Hidden spaces must be invite-only. A hidden space with an "open" or
	 * "approval" join_policy is a contract contradiction: the listing
	 * pretends the space does not exist, while the gate happily lets any
	 * logged-in user with the slug self-join. Logged-in users can discover
	 * hidden slugs via shared links, browser history, or the admin area,
	 * so the only sane combination is hidden + invite.
	 *
	 * Each individual enum is still validated by the caller. This helper
	 * focuses purely on the cross-field rule so callers can run it after
	 * their own enum normalization without re-implementing it six times.
	 *
	 * @param string $visibility  'public' | 'private' | 'hidden'.
	 * @param string $join_policy 'open' | 'approval' | 'invite'.
	 * @return true|\WP_Error True when valid; WP_Error with status 400
	 *                        and code 'jetonomy_invalid_combo' otherwise.
	 */
	public static function validate_visibility_join_policy( string $visibility, string $join_policy ) {
		if ( 'hidden' === $visibility && 'invite' !== $join_policy ) {
			return new \WP_Error(
				'jetonomy_invalid_combo',
				sprintf( /* translators: %s: the plural Space label, lowercase. */ __( 'Hidden %s must use the invite-only join policy.', 'jetonomy' ), \Jetonomy\space_label( true, true ) ),
				array( 'status' => 400 )
			);
		}
		return true;
	}


	// ── wp-admin listings ──

	/**
	 * The wp-admin Spaces screen. A column sort (orderby: title, post_count,
	 * member_count) wins; otherwise, inside one category with no
	 * other filter, the order is the manual one members see; otherwise A to Z.
	 *
	 * @param array{category_id?:int,type?:string,status?:string,search?:string,orderby?:string,order?:string} $filters Filters.
	 * @param int                                                                                              $limit   Max rows.
	 * @param int                                                                                              $offset  Offset.
	 * @return object[]
	 */
	public static function list_for_admin( array $filters, int $limit, int $offset ): array {
		[ $where, $args ] = self::admin_where( $filters );
		$sortable         = array( 'title', 'post_count', 'member_count' );
		$manual           = ! empty( $filters['category_id'] ) && empty( $filters['type'] ) && empty( $filters['status'] ) && empty( $filters['search'] );
		if ( in_array( $filters['orderby'] ?? '', $sortable, true ) ) {
			$dir   = 'DESC' === strtoupper( (string) ( $filters['order'] ?? '' ) ) ? 'DESC' : 'ASC';
			$order = "{$filters['orderby']} {$dir}, id {$dir}";
		} else {
			$order = $manual ? 'sort_order ASC, title ASC' : 'title ASC';
		}
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . " WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $order is built from an allow-listed column and ASC/DESC.
				...array_merge( $args, array( $limit, $offset ) )
			)
		) ?: array();
	}

	/**
	 * How many spaces list_for_admin() pages through.
	 *
	 * @param array{category_id?:int,type?:string,status?:string} $filters Filters.
	 * @return int
	 */
	public static function count_for_admin( array $filters ): int {
		[ $where, $args ] = self::admin_where( $filters );
		$sql              = 'SELECT COUNT(*) FROM ' . static::table() . " WHERE {$where}";
		return (int) ( $args ? static::db()->get_var( static::db()->prepare( $sql, ...$args ) ) : static::db()->get_var( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only when $args.
	}

	/**
	 * A space with exactly this title in a category, so an admin writer (the
	 * setup wizard) reuses it instead of adding a twin.
	 *
	 * @param string $title       Space title.
	 * @param int    $category_id Category id.
	 * @return object|null
	 */
	public static function find_by_title_in_category( string $title, int $category_id ): ?object {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . ' WHERE category_id = %d AND title = %s ORDER BY id ASC LIMIT 1',
				$category_id,
				$title
			)
		);
		return $row ?: null;
	}

	/**
	 * Every space's id and title, A to Z, for filter dropdowns.
	 *
	 * @return object[]
	 */
	public static function list_titles(): array {
		return static::db()->get_results( 'SELECT id, title FROM ' . static::table() . ' ORDER BY title ASC' ) ?: array();
	}

	/**
	 * WHERE for the wp-admin Spaces screen. Unknown types or statuses are ignored.
	 *
	 * @param array{category_id?:int,type?:string,status?:string,search?:string} $f Filters.
	 * @return array{0:string,1:array}
	 */
	private static function admin_where( array $f ): array {
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $f['category_id'] ) ) {
			$where[] = 'category_id = %d';
			$args[]  = (int) $f['category_id'];
		}
		if ( ! empty( $f['type'] ) && in_array( $f['type'], self::valid_types(), true ) ) {
			$where[] = 'type = %s';
			$args[]  = (string) $f['type'];
		}
		if ( ! empty( $f['status'] ) && in_array( $f['status'], array( 'active', 'archived', 'locked' ), true ) ) {
			$where[] = 'status = %s';
			$args[]  = (string) $f['status'];
		}
		if ( isset( $f['search'] ) && '' !== (string) $f['search'] ) {
			$where[] = '(title LIKE %s OR slug LIKE %s)';
			$like    = '%' . static::db()->esc_like( (string) $f['search'] ) . '%';
			$args[]  = $like;
			$args[]  = $like;
		}
		return array( implode( ' AND ', $where ), $args );
	}


	/**
	 * Spaces a user may link to something else (a BuddyPress group): every
	 * space for a site admin, otherwise the spaces they are admin of. A to Z.
	 * Moderators do not qualify: a linked group's admins become space admins.
	 *
	 * @param int[] $exclude    Space ids to leave out (already linked).
	 * @param int   $manager_id User who must be a space admin, or 0 for all spaces.
	 * @return object[] Rows with id, title, slug.
	 */
	public static function list_linkable( array $exclude, int $manager_id = 0 ): array {
		$exclude = $exclude ? array_map( 'absint', $exclude ) : array( 0 );
		$in      = implode( ',', $exclude );
		if ( $manager_id <= 0 ) {
			return static::db()->get_results( 'SELECT id, title, slug FROM ' . static::table() . " WHERE id NOT IN ({$in}) ORDER BY title ASC" ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		}
		$members = \Jetonomy\table( 'space_members' );
		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list and table names.
				'SELECT s.id, s.title, s.slug FROM ' . static::table() . " s
				 INNER JOIN {$members} sm ON sm.space_id = s.id AND sm.user_id = %d AND sm.role = 'admin'
				 WHERE s.id NOT IN ({$in})
				 ORDER BY s.title ASC",
				$manager_id
			)
		) ?: array();
	}

	/**
	 * Spaces whose cover or icon contains a text fragment (e.g. an upload's file path).
	 *
	 * @param string $fragment Literal text, LIKE-escaped here.
	 * @return int
	 */
	public static function count_images_containing( string $fragment ): int {
		$like = '%' . static::db()->esc_like( $fragment ) . '%';
		return (int) static::db()->get_var(
			static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . ' WHERE cover_image LIKE %s OR icon LIKE %s', $like, $like )
		);
	}

	/**
	 * Ids of every space a guest cannot read, any status.
	 *
	 * Private and hidden spaces, plus public spaces concealed by a private or
	 * hidden category - the same guest predicate content_visibility_sql()
	 * applies. These are the candidates for "a site moderator may not be able
	 * to read this" (Moderation_Permissions::unreadable_space_ids()); every
	 * other space is readable by any signed-in member, so the list stays short.
	 *
	 * @param bool $all Return every space id instead (a globally banned viewer).
	 * @return int[]
	 */
	public static function guest_unreadable_ids( bool $all = false ): array {
		[ $guest_sql ] = self::content_visibility_sql( 0 );
		$where         = $all ? '1=1' : "NOT ({$guest_sql})";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the guest predicate has no bind values.
		return array_map( 'intval', (array) static::db()->get_col( 'SELECT id FROM ' . static::table() . " WHERE {$where}" ) );
	}

	/**
	 * Every sitemap space id (active spaces a guest can list), ascending.
	 *
	 * @return int[]
	 */
	public static function sitemap_ids(): array {
		// visibility = 'public' stays explicit in all three sitemap queries: the
		// guest listing predicate also admits private spaces when guest teasers
		// are on, and a teaser card is not an invitation for crawlers.
		[ $vis ] = self::listing_visibility_sql( 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', (array) static::db()->get_col( 'SELECT id FROM ' . static::table() . " WHERE {$vis} AND visibility = 'public' AND status = 'active' ORDER BY id ASC" ) );
	}

	/**
	 * Newest activity or edit across sitemap spaces.
	 *
	 * @return string UTC MySQL datetime, or '' when there are none.
	 */
	public static function sitemap_lastmod(): string {
		[ $vis ] = self::listing_visibility_sql( 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (string) static::db()->get_var( "SELECT MAX(GREATEST(COALESCE(last_activity_at,'1970-01-01'), COALESCE(updated_at,'1970-01-01'))) FROM " . static::table() . " WHERE {$vis} AND visibility = 'public' AND status = 'active'" );
	}

	/**
	 * One keyset page of sitemap spaces after an id.
	 *
	 * @param int $start_after Last id of the previous page.
	 * @param int $limit       Page size.
	 * @return object[] Rows with id, slug, last_activity_at, updated_at.
	 */
	public static function list_sitemap_page( int $start_after, int $limit ): array {
		[ $vis ] = self::listing_visibility_sql( 0 );
		return (array) static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT id, slug, last_activity_at, updated_at FROM ' . static::table() . " WHERE {$vis} AND visibility = 'public' AND status = 'active' AND id > %d ORDER BY id ASC LIMIT %d",
				$start_after,
				$limit
			)
		);
	}

	/**
	 * Title and slug of active public spaces, A to Z, for the nav-menu picker.
	 *
	 * @param int $limit Max rows.
	 * @return object[]
	 */
	public static function list_public_titles( int $limit = 50 ): array {
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT title, slug FROM ' . static::table() . " WHERE visibility = 'public' AND status = 'active' ORDER BY title ASC LIMIT %d",
				$limit
			)
		) ?: array();
	}

	/**
	 * The topic count to show the current visitor: the stored counter without the private topics they cannot read, so
	 * it matches the list under it. Admin screens show the stored counter.
	 *
	 * @since 2.2.3
	 * @param object $space Space row.
	 * @return int
	 */
	public static function visible_post_count( object $space ): int {
		$stored = (int) ( $space->post_count ?? 0 );
		return $stored > 0 ? max( 0, $stored - Post::hidden_count( (int) $space->id ) ) : 0;
	}

	/**
	 * Sum of the denormalised topic counters (cheaper than counting topics).
	 *
	 * @param int|null $viewer Null = every space; a user id (0 = guest) counts
	 *                         only the spaces whose topics that viewer can read.
	 * @return int
	 */
	public static function sum_post_counts( ?int $viewer = null ): int {
		if ( null === $viewer ) {
			return (int) static::db()->get_var( 'SELECT COALESCE(SUM(post_count),0) FROM ' . static::table() );
		}
		[ $where, $values ] = self::content_visibility_sql( $viewer, 's' );
		$sql                = 'SELECT COALESCE(SUM(s.post_count),0) FROM ' . static::table() . " s WHERE {$where}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is literal SQL plus %d placeholders from content_visibility_sql().
		$total = (int) static::db()->get_var( $values ? static::db()->prepare( $sql, ...$values ) : $sql );

		// The counters include private topics; take off the ones this viewer cannot read.
		[ $read, $read_values ] = Post::private_reader_sql( $viewer );
		$values                 = array_merge( $values, $read_values );
		$sql                    = 'SELECT COUNT(*) FROM ' . \Jetonomy\table( 'posts' ) . ' p INNER JOIN ' . static::table() . " s ON s.id = p.space_id WHERE p.is_private = 1 AND p.status = 'publish' AND {$where} AND NOT ({$read})";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal SQL plus bound %d values, as above.
		return max( 0, $total - (int) static::db()->get_var( $values ? static::db()->prepare( $sql, ...$values ) : $sql ) );
	}
}
