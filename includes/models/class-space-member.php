<?php
/**
 * Space member model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;
use function Jetonomy\table;

class SpaceMember extends Model {

	/**
	 * Canonical space-role set. Single source of truth for role validation
	 * across the REST controller, admin AJAX, and set_role().
	 */
	public const VALID_ROLES = array( 'viewer', 'member', 'moderator', 'admin' );

	protected static function table_name(): string {
		return 'space_members';
	}

	/**
	 * Where a role sits on the ladder, for "never lower an existing role".
	 *
	 * VALID_ROLES is already ordered viewer < member < moderator < admin, so
	 * its index IS the rank - no second ladder to drift out of step with it.
	 * An unknown role ranks lowest, so a bad value can never win a comparison
	 * and silently promote someone.
	 *
	 * @param string $role Role slug.
	 * @return int Rank; 0 when unrecognised.
	 */
	private static function role_rank( string $role ): int {
		$pos = array_search( $role, self::VALID_ROLES, true );

		return false === $pos ? 0 : (int) $pos + 1;
	}

	/**
	 * Add a user to a space, or raise their role if they are already a member.
	 *
	 * This is the JOIN-OR-GRANT path. It never LOWERS an existing role: an
	 * adapter re-firing its enrolment sync on a renewal or a payment retry must
	 * not undo a promotion an owner made by hand. For a deliberate change,
	 * including a demotion, use set_role() - it validates, fires its own veto
	 * filter, and leaves an audit trail, none of which this method does.
	 *
	 * An existing row is UPDATED in place, so joined_at keeps the date the
	 * person actually joined. member_count is incremented only on a real
	 * insert, never on a re-add.
	 *
	 * @param int    $space_id Space to add them to.
	 * @param int    $user_id  User being added.
	 * @param string $role     Role to grant; ignored if they already hold a higher one.
	 * @return \WP_Error|bool  WP_Error if a filter vetoed the join, true otherwise.
	 */
	public static function add( int $space_id, int $user_id, string $role = 'member', string $source = 'manual' ): \WP_Error|bool {
		// A membership plugin, automation or access rule can still name a space the
		// owner deleted; joining it would store an orphan row on every enrolment.
		if ( $space_id <= 0 || ! Space::find( $space_id ) ) {
			return Space::missing_error();
		}
		/**
		 * Filter whether a user should be allowed to join a space. Return WP_Error to abort.
		 *
		 * @param bool   $proceed  Whether to proceed (default true).
		 * @param int    $user_id  User ID.
		 * @param int    $space_id Space ID.
		 * @param string $role     Role being assigned.
		 */
		/** @var \WP_Error|true $proceed A veto filter may return WP_Error to abort. */
		$proceed = apply_filters( 'jetonomy_before_join_space', true, $user_id, $space_id, $role );
		if ( is_wp_error( $proceed ) ) {
			return $proceed;
		}

		$current = self::get_role( $space_id, $user_id );
		$exists  = null !== $current;

		if ( $exists ) {
			/*
			 * A grant must never LOWER a role somebody was deliberately given.
			 *
			 * An existing row keeps its role: an unconditional REPLACE INTO would let any adapter
			 * re-firing its enrolment sync - a renewal, a payment retry, a subscription status
			 * change - silently put a hand-promoted moderator back to 'member' (the row exists,
			 * so no join hook fires and set_role()'s logging is never reached).
			 *
			 * This does not block a deliberate demotion. set_role() is the
			 * intentional path and writes directly, with its own validation,
			 * veto filter and audit trail. add() is join-or-grant only.
			 */
			if ( self::role_rank( (string) $current ) > self::role_rank( $role ) ) {
				$role = (string) $current;
			}

			/*
			 * Role only. REPLACE INTO also reset joined_at on every re-sync,
			 * losing the date the person actually joined.
			 *
			 * `source` is deliberately NOT updated either, and for a sharper
			 * reason than joined_at: it is what the deactivation listener
			 * deletes on. Someone who joined this space themselves and LATER
			 * bought a plan would have their row relabelled 'tier' by the
			 * activation sync, and then be evicted from a space they joined
			 * under their own steam the day that plan lapsed. First write
			 * wins, so provenance records how the row was actually created.
			 */
			static::db()->update(
				static::table(),
				array( 'role' => $role ),
				array(
					'space_id' => $space_id,
					'user_id'  => $user_id,
				)
			);
		} else {
			$source = in_array( $source, array( 'manual', 'invite', 'rule', 'tier' ), true ) ? $source : 'manual';

			// A 'tier' row no rule grants any more reads as no membership (see
			// live_role()) but is still in the table, so this grant takes it
			// over: otherwise a person added by hand keeps the 'tier' label and
			// the next roster sweep removes them.
			$written = static::db()->update(
				static::table(),
				array(
					'role'   => $role,
					'source' => $source,
				),
				array(
					'space_id' => $space_id,
					'user_id'  => $user_id,
					'source'   => 'tier',
				)
			);
			if ( $written ) {
				self::bust_privileged_cache( $space_id );
				return true;
			}

			// IGNORE + the (space_id, user_id) key: when two requests join at
			// once, only the one whose row lands counts the member and fires
			// the join hooks; the other is a no-op, not a second join.
			$written = static::db()->query(
				static::db()->prepare(
					'INSERT IGNORE INTO ' . static::table() . ' (space_id, user_id, role, joined_at, source) VALUES (%d, %d, %s, %s, %s)',
					$space_id,
					$user_id,
					$role,
					now(),
					$source
				)
			);
			if ( false === $written ) {
				return new \WP_Error( 'jetonomy_join_failed', __( 'The membership could not be saved. Please try again.', 'jetonomy' ), array( 'status' => 500 ) );
			}
			$exists = 0 === (int) $written;
		}

		if ( ! $exists ) {
			Space::increment_member_count( $space_id );
			/**
			 * Fires after a user joins a space.
			 *
			 * @since 1.0.0
			 *
			 * @param int    $space_id Space ID.
			 * @param int    $user_id  User ID.
			 * @param string $role     Membership role.
			 */
			do_action( 'jetonomy_user_joined_space', $space_id, $user_id, $role );

			/**
			 * Alias of `jetonomy_user_joined_space` without the role arg —
			 * matches the Pro webhooks listener contract.
			 *
			 * @since 1.4.1
			 * @param int $space_id Space ID.
			 * @param int $user_id  Joined user ID.
			 */
			do_action( 'jetonomy_space_member_joined', $space_id, $user_id );
		}

		// 1.4.0 G1: every member-row write may change the privileged set
		// (admin / moderator role assignment OR a member promoted via add()
		// with role='admin'). Bust the cache unconditionally — the read path
		// rebuilds in 60s anyway, this just makes the refresh immediate when
		// the action is taken from wp-admin / REST.
		self::bust_privileged_cache( $space_id );

		return true;
	}

	/**
	 * Remove a user from a space and decrement the space's member_count.
	 *
	 * @param int  $space_id        Space ID.
	 * @param int  $user_id         User ID.
	 * @param bool $keep_last_admin Refuse when this would remove the space's
	 *                              last admin. Pass true from manual
	 *                              management (wp-admin, REST leave/remove).
	 * @return \WP_Error|bool WP_Error when refused, else whether a row went.
	 */
	public static function remove( int $space_id, int $user_id, bool $keep_last_admin = false ): \WP_Error|bool {
		// Only a person managing the space opts into the last-admin rule.
		// Revocations (membership expiry, group leave, automations) must
		// always remove, or a lapsed last admin keeps access.
		if ( $keep_last_admin ) {
			$last_admin = self::last_admin_error( $space_id, self::get_role( $space_id, $user_id ), null )
				?? self::owner_change_error( $space_id, $user_id );
			if ( $last_admin ) {
				return $last_admin;
			}
		}

		$deleted = static::db()->delete(
			static::table(),
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			)
		);

		if ( $deleted ) {
			Space::increment_member_count( $space_id, -1 );

			/**
			 * Fires when a user is removed from a space.
			 *
			 * @since 1.4.1
			 * @param int $space_id Space ID.
			 * @param int $user_id  Removed user ID.
			 */
			do_action( 'jetonomy_user_left_space', $space_id, $user_id );

			/**
			 * Alias matching the Pro webhooks listener contract.
			 *
			 * @since 1.4.1
			 * @param int $space_id Space ID.
			 * @param int $user_id  Removed user ID.
			 */
			do_action( 'jetonomy_space_member_left', $space_id, $user_id );
		}

		// G1 cache invalidation — see add() comment.
		self::bust_privileged_cache( $space_id );
		return (bool) $deleted;
	}

	/**
	 * The owner's "Join spaces" capability. A role the owner never mapped
	 * (another plugin's) keeps the engine's open fallback, as everywhere else.
	 * The one check behind join(), auto-join and the Join button. The join
	 * route also needs WordPress `read`, so a role without it is never shown
	 * a Join button the route then refuses.
	 *
	 * @param int $user_id User ID.
	 */
	public static function may_join_spaces( int $user_id ): bool {
		if ( ! user_can( $user_id, 'read' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- registered via Capabilities::ROLE_MAP.
		return user_can( $user_id, 'jetonomy_join_spaces' ) || ! \Jetonomy\Permissions\Capabilities::has_explicit_role_mapping( $user_id );
	}

	/**
	 * Add an author to an open space on their first topic or reply. Other join
	 * policies run their own workflows, an existing member is never demoted, and
	 * a role without the "Join spaces" capability is not joined.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  Author ID.
	 */
	public static function auto_join( int $space_id, int $user_id ): void {
		if ( $space_id <= 0 || $user_id <= 0 || self::is_member( $space_id, $user_id ) || ! self::may_join_spaces( $user_id ) ) {
			return;
		}
		$space = Space::find( $space_id );
		if ( $space && 'open' === ( $space->join_policy ?? 'open' ) ) {
			self::add( $space_id, $user_id, 'member' );
		}
	}

	/**
	 * Why a member may not join this space on their own (join, request or
	 * invite), or null. An archived or locked space takes no one new, and a
	 * member banned from the space cannot walk back in. Staff grants through
	 * add() are a separate, deliberate path and do not ask this.
	 *
	 * @param object $space   Space row.
	 * @param int    $user_id Joining user.
	 */
	public static function join_blocked( object $space, int $user_id ): ?\WP_Error {
		if ( \Jetonomy\Privacy::is_paused( $user_id ) ) {
			return \Jetonomy\Privacy::paused_error();
		}
		if ( in_array( (string) ( $space->status ?? 'active' ), array( 'archived', 'locked' ), true ) ) {
			return new \WP_Error( 'jetonomy_space_restricted', sprintf( /* translators: %s: the plural member label, lowercase (e.g. members). */ __( 'Archived or locked: not taking more %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) ), array( 'status' => 403 ) );
		}
		if ( Restriction::is_space_banned( $user_id, (int) $space->id ) ) {
			return new \WP_Error( 'jetonomy_space_banned', __( 'You cannot join.', 'jetonomy' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Admit someone who asked to join somewhere else - a linked BuddyPress
	 * or FluentCommunity group, or an approved join request - unless the
	 * space is archived, locked, or bans them.
	 *
	 * Unlike join(), the space's own join policy does not apply: the group
	 * or the reviewer already decided entry. Staff grants (wp-admin, hand-over,
	 * tier sync) call add() directly and are not gated here.
	 *
	 * @param int    $space_id Space ID.
	 * @param int    $user_id  User ID.
	 * @param string $role     Role to grant.
	 * @return \WP_Error|bool
	 */
	public static function add_unless_blocked( int $space_id, int $user_id, string $role = 'member' ): \WP_Error|bool {
		$space = Space::find( $space_id );
		if ( $space ) {
			$blocked = self::join_blocked( $space, $user_id );
			if ( $blocked ) {
				return $blocked;
			}
		}
		return self::add( $space_id, $user_id, $role );
	}

	/**
	 * Self-service join (facade — the single "a user asks to join" path).
	 *
	 * Distinct from add(): add() is the low-level primitive used by invite
	 * redemption, admin screens, tier sync and auto-join-on-post, all of which
	 * have already established that the user is entitled to be there. This
	 * method is for the opposite case — an unprivileged user asking for
	 * themselves — so it is the one place the join_policy and visibility rules
	 * are applied.
	 *
	 * It exists so the join_policy and visibility rules are applied in one place instead
	 * of being duplicated at the callers: a caller that branched only on
	 * `visibility === 'private'` and called SpaceMember::add() would let a subscriber join
	 * a HIDDEN or INVITE-ONLY space and read every post in it.
	 *
	 * Visibility is checked here even though Space::validate_visibility_join_policy()
	 * already rejects hidden+open and hidden+approval, because that validator
	 * runs at the CALLERS of Space::create() and not inside the model — so a row
	 * written by any path that skips it (or by a direct query, or by an older
	 * install) is not guaranteed to satisfy the invariant. A guard that depends
	 * on an invariant nothing enforces is not a guard.
	 *
	 * @param int    $space_id Space ID.
	 * @param int    $user_id  User asking to join.
	 * @param string $message  Optional note attached to an approval request.
	 * @return array{status:string,already_pending?:bool}|\WP_Error
	 *         status is 'joined' or 'pending'.
	 */
	public static function join( int $space_id, int $user_id, string $message = '' ): array|\WP_Error {
		if ( $user_id <= 0 ) {
			return new \WP_Error(
				'jetonomy_not_logged_in',
				__( 'You must be logged in to join.', 'jetonomy' ),
				array( 'status' => 401 )
			);
		}

		if ( ! \Jetonomy\Visibility::can_view( $user_id ) ) {
			return \Jetonomy\Visibility::forbidden();
		}

		// A hidden space this member was not let into answers like a missing
		// one: an invite-only refusal would confirm the id exists.
		$space = Space::find( $space_id );
		if ( ! $space || Space::concealed_from_viewer( $space, $user_id ) ) {
			return new \WP_Error(
				'jetonomy_space_not_found',
				/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
				sprintf( __( '%s not found.', 'jetonomy' ), \Jetonomy\space_label() ),
				array( 'status' => 404 )
			);
		}

		$blocked = self::join_blocked( $space, $user_id );
		if ( $blocked ) {
			return $blocked;
		}

		if ( ! self::may_join_spaces( $user_id ) ) {
			return new \WP_Error( 'jetonomy_forbidden', sprintf( /* translators: %s: the singular Space label, lowercase. */ __( 'You are not allowed to join a %s.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ), array( 'status' => 403 ) );
		}

		if ( self::is_member( $space_id, $user_id ) ) {
			return new \WP_Error(
				'jetonomy_already_member',
				__( 'You are already in.', 'jetonomy' ),
				array( 'status' => 409 )
			);
		}

		$mode = Space::join_mode( (string) ( $space->visibility ?? 'public' ), (string) ( $space->join_policy ?? 'open' ) );

		/*
		 * A hidden space is not discoverable, so there is no such thing as
		 * asking it for entry - the only way in is an invite, redeemed through
		 * InviteLink::redeem(). A stranger got the 404 above; a viewer who may
		 * see it (an access rule admits them) gets the invite-only refusal.
		 */
		if ( 'invite' === $mode ) {
			return new \WP_Error(
				'jetonomy_invite_only',
				__( 'Invite-only.', 'jetonomy' ),
				array( 'status' => 403 )
			);
		}

		if ( 'request' === $mode ) {
			if ( JoinRequest::find_pending( $space_id, $user_id ) ) {
				return array(
					'status'          => 'pending',
					'already_pending' => true,
				);
			}

			// Only the request that stored the row announces it. One that lost to a parallel request from the same member
			// answers as the pending one does, and the admins are told once, not once per request.
			if ( JoinRequest::create_request( $space_id, $user_id, $message ) <= 0 ) {
				if ( JoinRequest::find_pending( $space_id, $user_id ) ) {
					return array(
						'status'          => 'pending',
						'already_pending' => true,
					);
				}
				return new \WP_Error( 'jetonomy_join_request_failed', __( 'The request could not be sent. Please try again.', 'jetonomy' ), array( 'status' => 500 ) );
			}

			/**
			 * Fires after a user submits a request to join an approval-only space.
			 *
			 * @since 1.0.0
			 *
			 * @param int    $space_id Space ID.
			 * @param int    $user_id  Requesting user ID.
			 * @param string $message  Optional message from the requester.
			 */
			do_action( 'jetonomy_join_request_created', $space_id, $user_id, $message );

			return array(
				'status'          => 'pending',
				'already_pending' => false,
			);
		}

		$added = self::add( $space_id, $user_id, 'member' );
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		return array( 'status' => 'joined' );
	}

	/**
	 * Change an existing member's role (facade — the single role-update path).
	 *
	 * Distinct from add(): this only re-roles an EXISTING member and fires the
	 * role-changed event, so a role change is never silent. Idempotent — a no-op
	 * success when the member is already at that role. Policy guards
	 * (permission, last-admin, self-demotion) live at the caller, not here.
	 *
	 * @param int    $space_id Space ID.
	 * @param int    $user_id  User ID.
	 * @param string $role     Target role (one of self::VALID_ROLES).
	 * @param bool   $keep_last_admin Refuse demoting the space's last admin.
	 *                                Pass true from manual management only.
	 * @return \WP_Error|bool True on success (incl. no-op), WP_Error otherwise.
	 */
	public static function set_role( int $space_id, int $user_id, string $role, bool $keep_last_admin = false ): \WP_Error|bool {
		if ( ! in_array( $role, self::VALID_ROLES, true ) ) {
			return new \WP_Error(
				'jetonomy_invalid_role',
				/* translators: %s: comma-separated list of valid space roles. */
				sprintf( __( 'Invalid role. Allowed: %s.', 'jetonomy' ), implode( ', ', self::VALID_ROLES ) ),
				array( 'status' => 400 )
			);
		}

		$old_role = self::get_role( $space_id, $user_id );
		if ( null === $old_role ) {
			return new \WP_Error(
				'jetonomy_not_a_member',
				__( 'That user does not belong here.', 'jetonomy' ),
				array( 'status' => 404 )
			);
		}

		if ( $old_role === $role ) {
			return true; // Idempotent — nothing to change.
		}

		// Opt-in, as in remove(): automations that demote on a plan change
		// must not leave someone holding admin rights they lost.
		$last_admin = $keep_last_admin
			? ( self::last_admin_error( $space_id, $old_role, $role ) ?? ( 'admin' === $old_role ? self::owner_change_error( $space_id, $user_id ) : null ) )
			: null;
		if ( $last_admin ) {
			return $last_admin;
		}

		/**
		 * Filter whether a programmatic role change should proceed. Return
		 * WP_Error to abort (symmetry with jetonomy_before_join_space).
		 *
		 * @param bool   $proceed  Whether to proceed (default true).
		 * @param int    $user_id  User ID.
		 * @param int    $space_id Space ID.
		 * @param string $role     Target role.
		 */
		/** @var \WP_Error|true $proceed A veto filter may return WP_Error to abort. */
		$proceed = apply_filters( 'jetonomy_before_set_role', true, $user_id, $space_id, $role );
		if ( is_wp_error( $proceed ) ) {
			return $proceed;
		}

		// No rule grants more than Member, and live_role() caps a 'tier' row at
		// what its rule grants. A promotion above that is a per-person
		// appointment, so the row becomes 'manual' and keeps the role; a
		// demotion keeps 'tier', so access still ends with the plan.
		$data = array( 'role' => $role );
		if ( self::role_rank( $role ) > self::role_rank( 'member' ) && 'tier' === self::find_source( $space_id, $user_id ) ) {
			$data['source'] = 'manual';
		}

		static::db()->update(
			static::table(),
			$data,
			array(
				'space_id' => $space_id,
				'user_id'  => $user_id,
			)
		);

		self::bust_privileged_cache( $space_id );

		/**
		 * Fires after an existing member's role changes. The "user's role
		 * changed" trigger (e.g. Uncanny Automator) listens here. Not fired on a
		 * brand-new add() or a no-op same-role call.
		 *
		 * @since 1.6.0
		 * @param int    $space_id Space ID.
		 * @param int    $user_id  User ID.
		 * @param string $role     New role.
		 * @param string $old_role Previous role.
		 */
		do_action( 'jetonomy_space_member_role_changed', $space_id, $user_id, $role, $old_role );

		return true;
	}

	/**
	 * Per-request memo of TRUE roles, keyed `{space_id}|{user_id}`.
	 *
	 * Distinct from $role_label_cache on purpose: that map collapses
	 * member/viewer to null for the role-pill template, so sharing it here
	 * would make is_member() deny real members of private spaces after a
	 * warm_role_cache() pass seeded the viewer's own id.
	 * This map stores the exact role ('admin'/'moderator'/'member'/'viewer')
	 * and null only for genuine non-members. get_role() is called 5-10x per
	 * space-scoped page with identical args (is_member, Permission_Engine
	 * layers, templates) — one query now serves them all.
	 *
	 * Both maps reset together in bust_privileged_cache() (fired by
	 * add/remove/set_role after their writes) and via Cache::flush() (U1).
	 *
	 * @var array<string, ?string>
	 */
	private static array $role_cache = array();

	/**
	 * Whether the memo reset is registered with Cache::flush().
	 *
	 * @var bool
	 */
	private static bool $memo_registered = false;

	/**
	 * Bulk-fill the get_role() memo for ONE viewer across many spaces
	 * — the inverse axis of warm_role_cache(), which warms
	 * many users in one space. One IN-query, negatives included, so the
	 * spaces-list serializer's per-row is_member()/get_role() pair costs
	 * zero further queries.
	 *
	 * @param int   $user_id   Viewer.
	 * @param int[] $space_ids Space ids about to be serialized.
	 */
	public static function warm_viewer_roles( int $user_id, array $space_ids ): void {
		$space_ids = array_values( array_unique( array_filter( array_map( 'intval', $space_ids ) ) ) );
		if ( $user_id <= 0 || empty( $space_ids ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = static::db()->get_results(
			static::db()->prepare(
				'SELECT space_id, role, source FROM ' . static::table() . " WHERE user_id = %d AND space_id IN ({$placeholders})",
				array_merge( array( $user_id ), $space_ids )
			)
		) ?: array();

		// shortcut: live_role() resolves the rules once per 'tier' row (one memoized
		// rule query per such space); fine for the handful of plan spaces a member
		// holds, batch the rule lists if a viewer ever holds hundreds.
		$found = array();
		foreach ( $rows as $row ) {
			$found[ (int) $row->space_id ] = self::live_role( $row, $user_id );
		}
		foreach ( $space_ids as $sid ) {
			self::$role_cache[ $sid . '|' . $user_id ] = $found[ $sid ] ?? null;
		}
	}

	/**
	 * Return the role of a user in a space, or null if they are not a member.
	 *
	 * Memoized per request — see $role_cache.
	 *
	 * @param int $space_id
	 * @param int $user_id
	 * @return string|null
	 */
	public static function get_role( int $space_id, int $user_id ): ?string {
		self::register_memo();

		$key = $space_id . '|' . $user_id;
		if ( ! array_key_exists( $key, self::$role_cache ) ) {
			$row = static::db()->get_row(
				static::db()->prepare(
					'SELECT space_id, role, source FROM ' . static::table() . ' WHERE space_id = %d AND user_id = %d',
					$space_id,
					$user_id
				)
			);

			self::$role_cache[ $key ] = $row ? self::live_role( $row, $user_id ) : null;
		}

		return self::$role_cache[ $key ];
	}

	/**
	 * Seed get_role() from roster rows the caller already fetched (list_by_space),
	 * so per-row permission checks on a members page run no query of their own.
	 *
	 * @param object[] $rows Rows with space_id, user_id, role and source.
	 */
	public static function prime_roles_from_rows( array $rows ): void {
		self::register_memo();
		foreach ( $rows as $row ) {
			self::$role_cache[ (int) $row->space_id . '|' . (int) $row->user_id ] = self::live_role( $row, (int) $row->user_id );
		}
	}

	/**
	 * Clear the role memos whenever Cache resets request memos (once per request).
	 */
	private static function register_memo(): void {
		if ( self::$memo_registered ) {
			return;
		}
		self::$memo_registered = true;
		\Jetonomy\Cache::register_memo_reset(
			static function (): void {
				self::$role_cache       = array();
				self::$role_label_cache = array();
			}
		);
	}

	/**
	 * The role a roster row stands for right now.
	 *
	 * A 'tier' row was written by Sync Members or a membership event on the
	 * strength of an access rule, so it counts only while a rule still admits
	 * the person, and for no more than that rule grants. Without this a deleted
	 * or narrowed rule kept every synced person posting until the hourly
	 * reconcile removed the row.
	 *
	 * @param object $row     Row with space_id, role and source.
	 * @param int    $user_id Member.
	 */
	private static function live_role( object $row, int $user_id ): ?string {
		if ( 'tier' !== ( $row->source ?? '' ) ) {
			return (string) $row->role;
		}
		$access = AccessRule::resolve_access( $user_id, (int) $row->space_id );
		return $access ? AccessRule::cap_space_role( (string) $access['grants'], (string) $row->role, (string) $access['rule_type'] ) : null;
	}

	/**
	 * Check whether a user is a member of a space.
	 *
	 * @param int $space_id
	 * @param int $user_id
	 * @return bool
	 *
	 * @phpstan-impure Hooks on a join may take the person out again.
	 */
	public static function is_member( int $space_id, int $user_id ): bool {
		return null !== static::get_role( $space_id, $user_id );
	}

	/**
	 * List all members of a space ordered by role (DESC) then joined_at (ASC).
	 *
	 * @param int    $space_id
	 * @param int    $limit    Max rows to return. 0 = unbounded (default,
	 *                         preserves pre-1.4.3 behaviour for every caller
	 *                         that did not opt in to pagination).
	 * @param int    $offset   Row offset. Ignored when $limit = 0.
	 * @param string $search     Optional name, login or email fragment.
	 * @param bool   $names_only Match the display name only (public roster: a
	 *                           login can be an email address).
	 * @return object[]
	 */
	public static function list_by_space( int $space_id, int $limit = 0, int $offset = 0, string $search = '', bool $names_only = false ): array {
		[ $where, $args ] = self::space_where( $space_id, $search, $names_only );
		$base             = 'SELECT * FROM ' . static::table() . " WHERE {$where} ORDER BY role DESC, joined_at ASC";
		if ( $limit > 0 ) {
			$base  .= ' LIMIT %d OFFSET %d';
			$args[] = $limit;
			$args[] = max( 0, $offset );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where holds only placeholders.
		return static::db()->get_results( static::db()->prepare( $base, ...$args ) ) ?: array();
	}

	/**
	 * Cheap COUNT(*) partner for {@see self::list_by_space()}. Used by
	 * paginated callers (the space members admin / template) without
	 * materialising every row.
	 *
	 * @param int    $space_id
	 * @param string $search     Same filter as list_by_space().
	 * @param bool   $names_only Same as list_by_space().
	 * @return int
	 */
	public static function count_by_space( int $space_id, string $search = '', bool $names_only = false ): int {
		[ $where, $args ] = self::space_where( $space_id, $search, $names_only );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where holds only placeholders.
		return (int) static::db()->get_var( static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . " WHERE {$where}", ...$args ) );
	}

	/**
	 * WHERE clause and values for one space's roster, optionally narrowed to
	 * members whose display name, login or email contains $search.
	 *
	 * @return array{0:string,1:array}
	 */
	private static function space_where( int $space_id, string $search, bool $names_only = false ): array {
		[ $where, $args ] = self::space_search_where( $space_id, $search, $names_only );
		// Members whose account is paused for deletion are left out of the roster, as from every other list.
		$hidden = \Jetonomy\Privacy::hidden_author_ids( get_current_user_id() );
		if ( $hidden ) {
			$where .= ' AND user_id NOT IN (' . implode( ',', array_fill( 0, count( $hidden ), '%d' ) ) . ')';
			$args   = array_merge( $args, $hidden );
		}
		return array( $where, $args );
	}

	/**
	 * space_where() before the viewer-dependent part.
	 *
	 * @return array{0:string,1:array}
	 */
	private static function space_search_where( int $space_id, string $search, bool $names_only ): array {
		if ( '' === $search ) {
			return array( 'space_id = %d', array( $space_id ) );
		}
		$users = static::db()->users;
		$like  = '%' . static::db()->esc_like( $search ) . '%';
		if ( $names_only ) {
			return array(
				"space_id = %d AND user_id IN ( SELECT ID FROM {$users} WHERE display_name LIKE %s )",
				array( $space_id, $like ),
			);
		}
		return array(
			"space_id = %d AND user_id IN ( SELECT ID FROM {$users} WHERE display_name LIKE %s OR user_login LIKE %s OR user_email LIKE %s )",
			array( $space_id, $like, $like, $like ),
		);
	}

	/**
	 * List space admins + moderators, ordered admins-first then by join time.
	 *
	 * Powers the "Managed by" sidebar card (1.4.0 G1) so a visitor knows
	 * who runs a space without clicking around. Result is hydrated with
	 * `display_name` from `wp_users` and `avatar_url` so the template can
	 * render directly without a per-row WP_User lookup.
	 *
	 * Cached per space for 60s in the object cache (key `priv_members_{id}`).
	 * This is a hot recomputable read (a query result re-hit on every space-page
	 * view), so it belongs in the object cache, not a transient — a transient
	 * would write two wp_options rows per cold read on a site without a
	 * persistent cache (Caching Standard §3). Busted automatically by `add()`,
	 * `remove()`, and role updates via `static::bust_privileged_cache()`.
	 *
	 * @param int $space_id
	 * @param int $limit Max rows (defaults to 20 — high enough for any real
	 *                   moderation team, low enough to keep the sidebar card
	 *                   visually scannable).
	 * @return array<int, object> List of objects with user_id, role, joined_at,
	 *                            display_name, avatar_url.
	 */
	public static function list_privileged( int $space_id, int $limit = 20 ): array {
		$cache_key = 'priv_members_' . $space_id;
		$cached    = \Jetonomy\Cache::get( $cache_key );
		if ( false !== $cached ) {
			return self::without_hidden( (array) $cached );
		}

		global $wpdb;
		$members_table = static::table();
		$users_table   = $wpdb->users;

		// FIELD() puts admins before moderators deterministically (MySQL
		// otherwise sorts the role ENUM lexicographically: admin, moderator,
		// member, viewer — which happens to put admin first too, but only by
		// accident; we make it explicit to survive an ENUM reorder).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.user_id, m.role, m.joined_at, u.display_name
				FROM {$members_table} m
				INNER JOIN {$users_table} u ON u.ID = m.user_id
				WHERE m.space_id = %d AND m.role IN ('admin','moderator')
				ORDER BY FIELD(m.role,'admin','moderator'), m.joined_at ASC
				LIMIT %d",
				$space_id,
				$limit
			)
		) ?: array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $rows as $row ) {
			$row->avatar_url = \Jetonomy\Avatar::display_url( (int) $row->user_id, 64 ); // '' = no real picture: the card draws initials.
		}

		\Jetonomy\Cache::set( $cache_key, $rows, MINUTE_IN_SECONDS );
		return self::without_hidden( $rows );
	}

	/**
	 * Drop rows of members whose account is paused for deletion, for this viewer. Runs after a shared cache read, so
	 * the cached set stays the same for every viewer.
	 *
	 * @param object[] $rows Rows with user_id.
	 * @return object[]
	 */
	private static function without_hidden( array $rows ): array {
		$hidden = \Jetonomy\Privacy::hidden_author_ids( get_current_user_id() );
		return $hidden ? array_values( array_filter( $rows, static fn( $r ) => ! in_array( (int) $r->user_id, $hidden, true ) ) ) : $rows;
	}

	/**
	 * Bust the list_privileged object cache for a space. Called from add(),
	 * remove(), and role-update paths.
	 */
	public static function bust_privileged_cache( int $space_id ): void {
		\Jetonomy\Cache::delete( 'priv_members_' . $space_id );
		// A role change also changes permission verdicts (Layer 0d mod bypass
		// + Layer 2 space-role perms) — clear the request-scope verdict memo
		// so a promotion/demotion applies within the same request,
		// and both role memos so get_role()/role_label() re-read.
		// Full-map reset, not per-key: add() reads is_member() BEFORE its
		// write, and the callers of this method don't all know which user
		// changed.
		self::$role_cache       = array();
		self::$role_label_cache = array();
		\Jetonomy\Permissions\Permission_Engine::reset_memo();
	}

	/**
	 * Per-request cache of role lookups, keyed `{space_id}|{user_id}`.
	 * Holds 'admin' / 'moderator' / null. Populated via warm_role_cache()
	 * (bulk loader) and read via role_label() (single lookup with lazy
	 * fallback). Lifetime is one PHP request — exactly the right scope
	 * for rendering a single page.
	 *
	 * @var array<string, ?string>
	 */
	private static array $role_label_cache = array();

	/**
	 * Bulk-fetch privileged roles for a set of users in a space.
	 *
	 * Powers the role-pill rendering on post / reply listings (1.4.0 G3).
	 * One indexed query, regardless of list length — caller passes the
	 * full set of author IDs visible on the page so the partial loop
	 * never issues a per-row query.
	 *
	 * Returns ONLY admins and moderators. Members and viewers are not in
	 * the result map (the pill template renders nothing for them, so
	 * including them would just bloat the cache).
	 *
	 * @param int   $space_id
	 * @param int[] $user_ids
	 * @return array<int,string>  user_id => 'admin'|'moderator'
	 */
	public static function roles_for_users( int $space_id, array $user_ids ): array {
		$user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
		if ( $space_id <= 0 || empty( $user_ids ) ) {
			return array();
		}

		$db           = static::db();
		$table        = static::table();
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $db->get_results(
			$db->prepare(
				"SELECT user_id, role FROM {$table}
				WHERE space_id = %d
					AND user_id IN ({$placeholders})
					AND role IN ('admin','moderator')",
				array_merge( array( $space_id ), $user_ids )
			)
		) ?: array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->user_id ] = (string) $row->role;
		}
		return $out;
	}

	/**
	 * The next page of a space's member ids, by keyset on the primary key (space_id, user_id): one indexed read per
	 * batch, so a broadcast to a large space never deep-OFFSETs.
	 *
	 * @param int $space_id Space.
	 * @param int $after    Last user id already handled (0 to start).
	 * @param int $limit    Page size.
	 * @return int[] User ids, ascending.
	 */
	public static function user_ids_after( int $space_id, int $after, int $limit ): array {
		if ( $space_id <= 0 ) {
			return array();
		}
		$db    = static::db();
		$table = static::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', $db->get_col( $db->prepare( "SELECT user_id FROM {$table} WHERE space_id = %d AND user_id > %d ORDER BY user_id ASC LIMIT %d", $space_id, $after, max( 1, $limit ) ) ) ?: array() );
	}

	/**
	 * Of the given user IDs, return the subset that are members of the space.
	 *
	 * One index-covered batch query (space_members PK is (space_id, user_id)),
	 * NOT a per-user membership check — used to filter mention recipients for a
	 * gated space without an N+1. Mirrors roles_for_users() without the role
	 * filter.
	 *
	 * @param int   $space_id Space to check membership in.
	 * @param int[] $user_ids Candidate user IDs.
	 * @return int[] Subset of $user_ids that are members.
	 */
	public static function members_among( int $space_id, array $user_ids ): array {
		$user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
		if ( $space_id <= 0 || empty( $user_ids ) ) {
			return array();
		}

		$db           = static::db();
		$table        = static::table();
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $db->get_col(
			$db->prepare(
				"SELECT user_id FROM {$table} WHERE space_id = %d AND user_id IN ({$placeholders})",
				array_merge( array( $space_id ), $user_ids )
			)
		) ?: array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', $rows );
	}

	/**
	 * Pre-populate the per-request role cache for a list of users in a
	 * space. Call BEFORE rendering a list of posts / replies so each
	 * partial's role_label() lookup is O(1) — without this, a 200-reply
	 * page would issue 200 separate queries.
	 *
	 * Users absent from the bulk-loader result are seeded as null in
	 * the cache so subsequent role_label() calls still avoid the DB.
	 *
	 * @param int   $space_id
	 * @param int[] $user_ids
	 * @return void
	 */
	public static function warm_role_cache( int $space_id, array $user_ids ): void {
		self::warm_role_cache_many( array( $space_id => $user_ids ) );
	}

	/**
	 * warm_role_cache() for several spaces in ONE query.
	 *
	 * A tag page, drafts or search lists topics from many spaces; warming one
	 * space at a time cost a query per distinct space.
	 * Pairs the query does not return are cached as null (no role), exactly as
	 * the single-space path does.
	 *
	 * @param array<int,int[]> $by_space Space id => author ids in that space.
	 */
	public static function warm_role_cache_many( array $by_space ): void {
		$pairs = array();
		foreach ( $by_space as $space_id => $user_ids ) {
			$space_id = (int) $space_id;
			foreach ( array_unique( array_map( 'intval', (array) $user_ids ) ) as $uid ) {
				if ( $space_id > 0 && $uid > 0 && ! array_key_exists( $space_id . '|' . $uid, self::$role_label_cache ) ) {
					$pairs[ $space_id . '|' . $uid ] = array( $space_id, $uid );
				}
			}
		}
		if ( ! $pairs ) {
			return;
		}

		$space_ids = array_values( array_unique( array_column( $pairs, 0 ) ) );
		$user_ids  = array_values( array_unique( array_column( $pairs, 1 ) ) );
		$db        = static::db();
		$table     = static::table();
		$space_ph  = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
		$user_ph   = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $db->get_results(
			$db->prepare(
				"SELECT space_id, user_id, role FROM {$table}
				WHERE space_id IN ({$space_ph})
					AND user_id IN ({$user_ph})
					AND role IN ('admin','moderator')",
				array_merge( $space_ids, $user_ids )
			)
		) ?: array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$found = array();
		foreach ( $rows as $row ) {
			$found[ (int) $row->space_id . '|' . (int) $row->user_id ] = (string) $row->role;
		}
		foreach ( array_keys( $pairs ) as $key ) {
			self::$role_label_cache[ $key ] = $found[ $key ] ?? null;
		}
	}

	/**
	 * Return 'admin' / 'moderator' / null for a user in a space, hitting
	 * the warmed cache when available and falling back to a single
	 * indexed query when not. Same per-request lifetime as
	 * warm_role_cache.
	 *
	 * @param int $space_id
	 * @param int $user_id
	 * @return ?string
	 */
	public static function role_label( int $space_id, int $user_id ): ?string {
		$key = $space_id . '|' . $user_id;
		if ( ! array_key_exists( $key, self::$role_label_cache ) ) {
			$role                           = self::get_role( $space_id, $user_id );
			self::$role_label_cache[ $key ] = ( 'admin' === $role || 'moderator' === $role ) ? $role : null;
		}
		return self::$role_label_cache[ $key ];
	}

	/**
	 * The one last-admin rule every entry point shares (front end, wp-admin,
	 * REST, integrations): a space never loses its final admin by demotion
	 * or removal.
	 *
	 * @param int         $space_id Space ID.
	 * @param string|null $old_role The member's current role.
	 * @param string|null $new_role Target role, or null when removing.
	 * @return \WP_Error|null Error when the change would leave no admin.
	 */
	private static function last_admin_error( int $space_id, ?string $old_role, ?string $new_role ): ?\WP_Error {
		if ( 'admin' !== $old_role || 'admin' === $new_role || self::count_admins( $space_id ) > 1 ) {
			return null;
		}
		return new \WP_Error(
			'jetonomy_last_admin_required',
			__( 'At least one admin must stay. Promote someone else first.', 'jetonomy' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Refuse a manual demotion or removal of the space owner by someone else.
	 *
	 * The owner (spaces.author_id) needs their admin row to hand the space over
	 * or undo their own archive, so a co-admin removing it would lock them out
	 * of their own space (owner decision 2026-10-15). The owner may step down
	 * themselves, and a site administrator - or WP-CLI, which runs as no user -
	 * can always change it. Same opt-in as the last-admin rule: automations
	 * (membership expiry, group sync) still revoke.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  Member being demoted or removed.
	 * @return \WP_Error|null
	 */
	private static function owner_change_error( int $space_id, int $user_id ): ?\WP_Error {
		$actor = get_current_user_id();
		if ( 0 === $actor || $actor === $user_id || user_can( $actor, 'manage_options' ) ) {
			return null;
		}
		$space = Space::find( $space_id );
		if ( ! $space || (int) $space->author_id !== $user_id ) {
			return null;
		}
		return new \WP_Error(
			'jetonomy_owner_protected',
			__( 'Only the owner or a site administrator can change the owner\'s role.', 'jetonomy' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Count how many users currently hold the 'admin' role for a space.
	 *
	 * Single COUNT(*) query against the existing `(space_id, role)` index.
	 * Used by the role-update guards (1.4.0 G4) to refuse demotion of the
	 * last admin so a space can never end up admin-less.
	 *
	 * @param int $space_id
	 * @return int
	 */
	public static function count_admins( int $space_id ): int {
		$db    = static::db();
		$table = static::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $db->get_var(
			$db->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE space_id = %d AND role = 'admin'",
				$space_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * List all spaces a user has joined.
	 *
	 * @param int $user_id
	 * @return object[]
	 */
	public static function list_user_spaces( int $user_id ): array {
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . ' WHERE user_id = %d ORDER BY joined_at ASC',
				$user_id
			)
		) ?: array();
	}

	/**
	 * Cheap COUNT(*) partner for {@see self::list_user_spaces()}. Mirrors
	 * its scoping (every space row the user holds any role in) so callers
	 * needing only the number — `/users/me` `spaces_joined_count`, profile
	 * cards — never have to materialise the full row set just to PHP-count
	 * it. Backed by the existing `user_joined (user_id, joined_at)` index.
	 *
	 * @param int $user_id
	 * @return int
	 */
	public static function count_user_spaces( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		return (int) static::db()->get_var(
			static::db()->prepare(
				'SELECT COUNT(*) FROM ' . static::table() . ' WHERE user_id = %d',
				$user_id
			)
		);
	}

	/**
	 * Return the space IDs where the user holds a privileged role (moderator or admin).
	 *
	 * Used by the moderation queue scope: a space mod only sees flags in spaces
	 * they moderate. Single indexed query.
	 *
	 * @param int $user_id
	 * @return int[]
	 */
	public static function moderated_space_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$rows = static::db()->get_col(
			static::db()->prepare(
				'SELECT space_id FROM ' . static::table() . " WHERE user_id = %d AND role IN ('moderator','admin')",
				$user_id
			)
		);

		return array_map( 'intval', $rows ?: array() );
	}

	/**
	 * Return space ids the user is part of, optionally filtered by role.
	 *
	 * Used by the My Spaces landing (G7) to render two stacked sections —
	 * "Spaces I run" (admin / moderator) above "Spaces I'm in" (member only).
	 * One indexed query per call; the caller hydrates Space rows from the ids.
	 *
	 * @param int         $user_id
	 * @param string|null $role_filter Optional. 'admin', 'moderator', 'member',
	 *                                 or 'privileged' (admin OR moderator).
	 *                                 null returns every space the user is in.
	 * @return int[]
	 */
	public static function spaces_for_user( int $user_id, ?string $role_filter = null ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$where = 'user_id = %d';
		$args  = array( $user_id );
		if ( 'privileged' === $role_filter ) {
			$where .= " AND role IN ('admin','moderator')";
		} elseif ( in_array( $role_filter, array( 'admin', 'moderator', 'member' ), true ) ) {
			$where .= ' AND role = %s';
			$args[] = $role_filter;
		}

		$rows = static::db()->get_col(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT space_id FROM ' . static::table() . ' WHERE ' . $where . ' ORDER BY joined_at DESC',
				...$args
			)
		);
		return array_map( 'intval', $rows ?: array() );
	}

	/**
	 * Does the user hold a privileged role (moderator or admin) in at least one space?
	 *
	 * Cheap existence check used by the main nav to decide whether to render
	 * a Moderation link for a non-cap user.
	 *
	 * @param int $user_id
	 * @return bool
	 */
	public static function has_privileged_membership( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		return (bool) static::db()->get_var(
			static::db()->prepare(
				'SELECT 1 FROM ' . static::table() . " WHERE user_id = %d AND role IN ('moderator','admin') LIMIT 1",
				$user_id
			)
		);
	}


	/**
	 * User ids on a space's roster, up to a limit (callers pass limit + 1 to
	 * tell "exactly at the cap" from "over it").
	 *
	 * @param int $space_id Space.
	 * @param int $limit    Max ids.
	 * @return int[]
	 */
	public static function user_ids_for_space( int $space_id, int $limit ): array {
		return array_map(
			'intval',
			(array) static::db()->get_col(
				static::db()->prepare( 'SELECT user_id FROM ' . static::table() . ' WHERE space_id = %d LIMIT %d', $space_id, $limit )
			)
		);
	}

	/**
	 * User ids of a space's admins and moderators (uncached, unbounded).
	 *
	 * @param int $space_id Space.
	 * @return int[]
	 */
	public static function staff_user_ids( int $space_id ): array {
		return array_map(
			'intval',
			(array) static::db()->get_col(
				static::db()->prepare( 'SELECT user_id FROM ' . static::table() . " WHERE space_id = %d AND role IN ('admin', 'moderator')", $space_id )
			)
		);
	}

	/**
	 * A space's members ranked by reputation (highest first), with role and
	 * trust level. Not block-filtered: it is a roster, not a content feed.
	 *
	 * @param int $space_id Space.
	 * @param int $limit    Max rows.
	 * @return object[] Rows with user_id, role, reputation, trust_level.
	 */
	public static function list_top_by_reputation( int $space_id, int $limit ): array {
		$profiles_tbl = \Jetonomy\table( 'user_profiles' );
		// Members paused for deletion are left out before the LIMIT, so the list stays full (ints only).
		$hidden = array_map( 'intval', \Jetonomy\Privacy::hidden_author_ids( get_current_user_id() ) );
		$skip   = $hidden ? ' AND sm.user_id NOT IN (' . implode( ',', $hidden ) . ')' : '';
		return static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT sm.user_id, sm.role, up.reputation, up.trust_level
				 FROM ' . static::table() . " sm
				 LEFT JOIN {$profiles_tbl} up ON up.user_id = sm.user_id
				 WHERE sm.space_id = %d{$skip}
				 ORDER BY up.reputation DESC, sm.user_id ASC
				 LIMIT %d",
				$space_id,
				$limit
			)
		) ?: array();
	}

	/**
	 * One keyset page of roster rows granted by a membership tier, in
	 * (space_id, user_id) order after the given position.
	 *
	 * @param int $last_space Space id of the previous page's last row.
	 * @param int $last_user  User id of the previous page's last row.
	 * @param int $limit      Page size.
	 * @param int $only_space Limit to one space; 0 for every space.
	 * @return object[] Rows with space_id, user_id.
	 */
	public static function list_tier_rows_after( int $last_space, int $last_user, int $limit, int $only_space = 0 ): array {
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT space_id, user_id FROM ' . static::table() . "
				 WHERE source = 'tier'
				   AND ( %d = 0 OR space_id = %d )
				   AND ( space_id > %d OR ( space_id = %d AND user_id > %d ) )
				 ORDER BY space_id ASC, user_id ASC
				 LIMIT %d",
				$only_space,
				$only_space,
				$last_space,
				$last_space,
				$last_user,
				$limit
			)
		) ?: array();
	}

	/**
	 * How a member came to be on a space's roster (the source column).
	 *
	 * @param int $space_id Space.
	 * @param int $user_id  Member.
	 * @return string|null Null when there is no roster row.
	 */
	public static function find_source( int $space_id, int $user_id ): ?string {
		$source = static::db()->get_var(
			static::db()->prepare( 'SELECT source FROM ' . static::table() . ' WHERE space_id = %d AND user_id = %d', $space_id, $user_id )
		);
		return null === $source ? null : (string) $source;
	}
}
