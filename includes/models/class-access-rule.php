<?php
/**
 * Access rule model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;
use function Jetonomy\table;

class AccessRule extends Model {

	/**
	 * Rule types that gate who gets in, so they only bite on a non-public space.
	 */
	public const RESTRICTIVE_TYPES = array( 'membership', 'role', 'capability', 'trust_level' );

	protected static function table_name(): string {
		return 'access_rules';
	}

	/**
	 * Create a new access rule.
	 *
	 * Automatically sets created_at if absent.
	 *
	 * @param array $data Column data (space_id, rule_type, rule_value, grants, priority, etc.).
	 * @return int Inserted row ID.
	 */
	public static function create( array $data ): int {
		$data = array_merge(
			array(
				'created_at' => now(),
			),
			$data
		);
		// "Full" was removed in 2.0.7: it never gave a member more than
		// Participate, so an old API client creating a rule with "full" gets
		// Participate. Migration_2_0_7 rewrote stored rows, so readers never see
		// "full", and edits (new in 2.0.7) refuse it.
		// The roster role is derived from the grant, never chosen, for every
		// writer (REST, wp-admin, Pro provisioners): read is Viewer, participate
		// is Member.
		$grants             = (string) ( $data['grants'] ?? 'read' );
		$data['grants']     = 'full' === $grants ? 'participate' : $grants;
		$data['space_role'] = self::role_for_grants( $data['grants'] );

		$id = static::insert( $data );

		// A rule written mid-request must be visible to the next
		// list_for_space() in the same process — the Pro course provisioner
		// creates a rule and the integration reads the list in one flow
		self::reset_memo();
		self::announce( (int) ( $data['space_id'] ?? 0 ), $id, 'created' );

		return $id;
	}

	/**
	 * Tell hosts a space's access rules changed.
	 *
	 * Every writer (REST, wp-admin, Pro provisioners, WP-CLI) funnels through create(), update_grants() and delete(), so
	 * this one action covers them all. Rules decide who may enter a space with no write to the space row, which is why
	 * `jetonomy_space_updated` cannot carry it.
	 *
	 * @since 2.2.0
	 *
	 * @param int    $space_id Space the rule belongs to.
	 * @param int    $rule_id  Rule row ID.
	 * @param string $change   created|updated|deleted.
	 */
	private static function announce( int $space_id, int $rule_id, string $change ): void {
		/**
		 * Fires after an access rule was created, had its grant changed, or was deleted.
		 *
		 * @since 2.2.0
		 *
		 * @param int    $space_id Space the rule belongs to.
		 * @param int    $rule_id  Rule row ID.
		 * @param string $change   created|updated|deleted.
		 */
		do_action( 'jetonomy_access_rule_changed', $space_id, $rule_id, $change );
	}

	/**
	 * Make a restrictive rule actually bite, by privatising a public space.
	 *
	 * A public space is always readable, and Permission_Engine stops non-members
	 * on private/hidden spaces BEFORE rules are consulted. So a membership /
	 * role / capability / trust-level rule attached to a PUBLIC space silently
	 * does nothing - the owner configures a gate, sees no error, and the content
	 * stays open. That is the "configured but content still accessible" report
	 *
	 * Rather than fail the save, flip the space to Private so the rule means what
	 * the owner clearly intended, and let the caller tell them it happened.
	 *
	 * Extracted to the model in 1.9.4 because the REST path added that release
	 * would otherwise have reimplemented - or, more likely, omitted - it, and
	 * recreated the exact bug the guard exists to prevent. One implementation,
	 * two callers.
	 *
	 * @param int    $space_id  Space the rule was attached to.
	 * @param string $rule_type Rule type just created.
	 * @return bool True when the space was switched to Private.
	 */
	public static function enforce_gate_on_public_space( int $space_id, string $rule_type ): bool {
		return true === self::ensure_gate( $space_id, $rule_type );
	}

	/**
	 * Make a restrictive rule bite, and say so when it cannot.
	 *
	 * Same job as enforce_gate_on_public_space(), but a space that cannot be made Private (a plugin that owns the space's
	 * visibility refuses the change through jetonomy_before_update_space, as BuddyNext does for a forum linked to a Space)
	 * answers with that refusal instead of false. The rule is inert on a public space, so the caller must not keep it and
	 * tell the owner it was added.
	 *
	 * @param int    $space_id  Space the rule was attached to.
	 * @param string $rule_type Rule type just created.
	 * @return bool|\WP_Error True when the space was switched to Private, false when nothing was needed, a WP_Error when
	 *                        it was needed and refused.
	 */
	public static function ensure_gate( int $space_id, string $rule_type ): bool|\WP_Error {
		if ( ! in_array( $rule_type, self::RESTRICTIVE_TYPES, true ) ) {
			return false;
		}

		$space = \Jetonomy\Models\Space::find( $space_id );
		if ( ! $space || 'public' !== $space->visibility ) {
			return false;
		}

		// A refused update is a WP_Error, which a (bool) cast would read as done.
		$written = \Jetonomy\Models\Space::update( $space_id, array( 'visibility' => 'private' ) );
		return is_wp_error( $written ) ? $written : true === $written;
	}

	/**
	 * Whether an Everyone / Logged In rule gives nobody anything on this space.
	 *
	 * Rules only ever let people in. A Public space is already readable by
	 * everyone, and a Public + Open space already lets every signed-in user
	 * post, so on those a Read rule (or, when Open, any such rule) changes
	 * nothing. Owners added "Logged In - Read" expecting signed-in visitors to
	 * become read-only and saw no effect; Who Can Post / Who Can Reply is the
	 * setting that does that.
	 *
	 * @param object $space     Space row (visibility, join_policy).
	 * @param string $rule_type Rule type.
	 * @param string $grants    read | participate.
	 */
	public static function is_noop_on_space( object $space, string $rule_type, string $grants ): bool {
		if ( ! in_array( $rule_type, array( 'everyone', 'logged_in' ), true ) || 'public' !== ( $space->visibility ?? '' ) ) {
			return false;
		}
		return 'read' === $grants || 'open' === ( $space->join_policy ?? 'open' );
	}

	/**
	 * The sentence that explains a rule is_noop_on_space() flagged, and what to
	 * change instead. Shared by the save messages and the Access Rules tab.
	 *
	 * @param object $space Space row.
	 */
	public static function noop_explanation( object $space ): string {
		$label = \Jetonomy\space_label( false, true );
		return 'open' === ( $space->join_policy ?? 'open' )
			? sprintf(
				/* translators: 1: the singular space label, lowercase (e.g. "space"). 2: the Who Can Post option for members, as the dropdown shows it (e.g. "Members Only"). */
				__( 'This %1$s is Public with an Open join policy, so everyone can already read it and anyone signed in can already post and reply. To make signed-in visitors read-only until they join, set Who Can Post and Who Can Reply to %2$s on the General tab.', 'jetonomy' ), // jt-terms-ok: "post" and "reply" are verbs; "Who Can Reply" is the field label.
				$label,
				/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
				sprintf( __( '%s Only', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true ) )
			)
			/* translators: %s: the singular space label, lowercase (e.g. "space"). */
			: sprintf( __( 'This %s is Public, so everyone can already read it.', 'jetonomy' ), $label );
	}

	/**
	 * Save message for a rule that changes nothing, or '' when it does something.
	 *
	 * @param int    $space_id  Space the rule belongs to.
	 * @param string $rule_type Rule type.
	 * @param string $grants    read | participate.
	 */
	public static function noop_notice( int $space_id, string $rule_type, string $grants ): string {
		$space = Space::find( $space_id );
		return ( $space && self::is_noop_on_space( $space, $rule_type, $grants ) ) ? self::noop_explanation( $space ) : '';
	}

	/**
	 * The notice both rule-create paths (wp-admin AJAX, REST) show. When the
	 * space was switched to Private it also names the join policy that now
	 * applies, since Private is never open to join. When the rule changes
	 * nothing (is_noop_on_space()) it says so and names the setting to use.
	 *
	 * @param int    $space_id     Space the rule was attached to.
	 * @param bool   $made_private What enforce_gate_on_public_space() returned.
	 * @param string $rule_type    Rule type just created.
	 * @param string $grants       What it grants.
	 * @return string
	 */
	public static function added_message( int $space_id, bool $made_private, string $rule_type = '', string $grants = '' ): string {
		$space = $made_private ? Space::find( $space_id ) : null;
		if ( ! $space ) {
			$noop = $made_private ? '' : self::noop_notice( $space_id, $rule_type, $grants );
			/* translators: %s: why the rule changes nothing and what to change instead. */
			return '' !== $noop ? sprintf( __( 'Access rule added, but it changes nothing. %s', 'jetonomy' ), $noop ) : __( 'Access rule added.', 'jetonomy' );
		}
		return sprintf(
			/* translators: 1: space label, lowercase (e.g. "space"). 2: join policy label (e.g. "Requires Approval"). */
			__( 'Access rule added. This %1$s was switched to Private so the rule can restrict access, and its join policy is now %2$s. A rule cannot gate a public %1$s.', 'jetonomy' ),
			\Jetonomy\space_label( false, true ),
			\Jetonomy\space_join_policy_label( Space::effective_join_policy( $space ) )
		);
	}

	/**
	 * Save message for a grant edit (wp-admin AJAX and REST PATCH share it).
	 *
	 * @param int $rule_id Rule just updated.
	 */
	public static function updated_message( int $rule_id ): string {
		$rule = static::find( $rule_id );
		$noop = $rule ? self::noop_notice( (int) $rule->space_id, (string) $rule->rule_type, (string) $rule->grants ) : '';
		/* translators: %s: why the rule changes nothing and what to change instead. */
		return '' !== $noop ? sprintf( __( 'Access rule updated, but it changes nothing. %s', 'jetonomy' ), $noop ) : __( 'Access rule updated.', 'jetonomy' );
	}

	/**
	 * The roster role a grant records: Viewer for read, Member for participate.
	 *
	 * @param string $grants read | participate.
	 */
	public static function role_for_grants( string $grants ): string {
		return self::cap_space_role( $grants, 'admin' );
	}

	/**
	 * Change what an existing rule grants, keeping its type and value.
	 *
	 * Editing in place keeps the rule's members on the roster; delete and
	 * re-add would sweep them off and make the owner press Sync again. A tier
	 * member's role needs no rewrite: SpaceMember caps it by the live grant.
	 *
	 * @param int    $id     Rule row ID.
	 * @param string $grants read | participate.
	 * @return bool|\WP_Error True on success.
	 */
	public static function update_grants( int $id, string $grants ): bool|\WP_Error {
		$rule = static::find( $id );
		if ( ! $rule ) {
			return new \WP_Error( 'jetonomy_rule_not_found', __( 'Access rule not found.', 'jetonomy' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $grants, array( 'read', 'participate' ), true ) ) {
			return new \WP_Error( 'jetonomy_invalid_grants', __( 'Invalid grants value.', 'jetonomy' ), array( 'status' => 400 ) );
		}
		$saved = parent::update(
			$id,
			array(
				'grants'     => $grants,
				'space_role' => self::role_for_grants( $grants ),
			)
		);
		self::reset_memo();
		if ( $saved ) {
			self::announce( (int) $rule->space_id, $id, 'updated' );
		}
		return $saved ? true : new \WP_Error( 'jetonomy_rule_update_failed', __( 'Failed to update access rule.', 'jetonomy' ), array( 'status' => 500 ) );
	}

	/**
	 * Delete a rule and clear the per-request rule-list memo.
	 *
	 * @param int $id Rule row ID.
	 * @return bool|\WP_Error
	 */
	public static function delete( int $id ): bool|\WP_Error {
		$rule   = static::find( $id );
		$result = parent::delete( $id );
		self::reset_memo();
		if ( $rule && true === $result ) {
			self::announce( (int) $rule->space_id, $id, 'deleted' );
			\Jetonomy\Membership_Roster_Sync::queue_space_sweep( (int) $rule->space_id );
		}
		return $result;
	}

	/**
	 * Per-request memo of rule lists per space.
	 *
	 * A space page resolves the rules ~5x (grants_access,
	 * unmet_membership_requirements, concealed_from_viewer — each from
	 * several call sites), and every pass re-fans-out to the membership
	 * adapters. Only the DB list is memoized; resolve_access() itself stays
	 * live so third-party entitlements granted mid-request (a checkout
	 * completing) are never frozen.
	 *
	 * Also holds 'admitted:{user}' => space ids from admitted_space_ids(). Those
	 * are Permission_Engine::can() verdicts, already memoized per request, so
	 * this adds no staleness: Permission_Engine::reset_memo() empties both.
	 *
	 * @var array<int|string, array<int, object|int>>
	 */
	private static array $memo = array();

	/**
	 * Whether the memo reset is registered with Cache::flush().
	 *
	 * @var bool
	 */
	private static bool $memo_registered = false;

	/**
	 * Empty the rule-list memo. Called from create()/delete() and
	 * Cache::flush().
	 */
	public static function reset_memo(): void {
		self::$memo = array();
	}

	/**
	 * Fill the list_for_space() memo for several spaces with one query, so a
	 * grid that checks read access per card does not query rules per card.
	 *
	 * @since 2.1.0
	 *
	 * @param int[] $space_ids Space ids.
	 */
	public static function prime_for_spaces( array $space_ids ): void {
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $space_ids ) ), static fn( int $id ): bool => $id > 0 && ! array_key_exists( $id, self::$memo ) ) );
		if ( ! $ids ) {
			return;
		}
		self::list_for_space( 0 ); // Registers the memo reset once; space 0 holds no rules.
		$ph   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = static::db()->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			static::db()->prepare( 'SELECT * FROM ' . static::table() . " WHERE space_id IN ({$ph}) ORDER BY priority DESC, id ASC", ...$ids )
		) ?: array();
		foreach ( $ids as $id ) {
			self::$memo[ $id ] = array();
		}
		foreach ( $rows as $row ) {
			self::$memo[ (int) $row->space_id ][] = $row;
		}
	}

	/**
	 * List all access rules for a space, ordered by priority descending.
	 *
	 * Memoized per request — see $memo.
	 *
	 * @param int $space_id
	 * @return object[]
	 */
	public static function list_for_space( int $space_id ): array {
		if ( ! self::$memo_registered ) {
			self::$memo_registered = true;
			\Jetonomy\Cache::register_memo_reset(
				static function (): void {
					self::$memo = array();
				}
			);
		}

		if ( ! array_key_exists( $space_id, self::$memo ) ) {
			self::$memo[ $space_id ] = static::db()->get_results(
				static::db()->prepare(
					'SELECT * FROM ' . static::table() . ' WHERE space_id = %d ORDER BY priority DESC, id ASC',
					$space_id
				)
			) ?: array();
		}

		return self::$memo[ $space_id ];
	}

	/**
	 * Why a rule's value cannot work for its type, or null. A rule with a
	 * missing value must not save: a trust_level rule with no level read as
	 * "trust >= 0" and admitted every logged-in member to a private space.
	 *
	 * @param string $rule_type  Rule type.
	 * @param string $rule_value Submitted value (sanitized).
	 */
	public static function value_error( string $rule_type, string $rule_value ): ?\WP_Error {
		$ok = match ( $rule_type ) {
			'trust_level'               => \Jetonomy\is_digits( (string) $rule_value ) && (int) $rule_value >= 1 && (int) $rule_value <= 5,
			'role'                      => '' !== $rule_value && wp_roles()->is_role( $rule_value ),
			'capability', 'membership'  => '' !== $rule_value,
			default                     => true,
		};
		if ( $ok ) {
			return null;
		}
		$message = match ( $rule_type ) {
			'trust_level' => __( 'Choose a trust level from 1 to 5.', 'jetonomy' ),
			'role'        => __( 'Choose a role that exists on this site.', 'jetonomy' ),
			default       => __( 'Enter a value for this rule.', 'jetonomy' ),
		};
		return new \WP_Error( 'jetonomy_invalid_rule_value', $message, array( 'status' => 400 ) );
	}

	/**
	 * Full rule rows for a level, not just the space ids.
	 *
	 * Callers that only need to point at the spaces should use
	 * spaces_for_level(); that answers "which spaces" and is right for them.
	 * only need to point at them. The roster sync also needs `grants` and
	 * `space_role` to work out what role to write, and fetching the ids then
	 * re-reading each space's rules to find them again would be the per-row
	 * lookup this model exists to avoid.
	 *
	 * Reads the same indexed `(rule_type, rule_value)` key.
	 *
	 * @param string $rule_value Level identifier, e.g. 'pmpro_3'.
	 * @param string $rule_type  Rule type. Defaults to the membership adapters' type.
	 * @return object[] Rule rows, ascending by space id.
	 */
	public static function rules_for_level( string $rule_value, string $rule_type = 'membership' ): array {
		if ( '' === $rule_value ) {
			return array();
		}

		return static::db()->get_results(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . ' WHERE rule_type = %s AND rule_value = %s ORDER BY space_id ASC',
				$rule_type,
				$rule_value
			)
		) ?: array();
	}

	/**
	 * Space IDs gated by one membership level.
	 *
	 * The inverse of list_for_space(): given "lrn_course_42", which spaces does
	 * holding it open? Every consumer that wants to link FROM the product TO the
	 * community needs this - a course page asking "is there a discussion for
	 * me?", a space page asking "which course is this attached to?", the
	 * auto-create path asking "does one already exist?".
	 *
	 * It also replaces thirteen hand-written copies of this query living inside
	 * the adapters, which is a plain violation of the models-only rule and drifts
	 * the moment one of them learns something the others do not.
	 *
	 * Reads `(rule_type, rule_value)`, which is indexed - the lookup runs on
	 * course and account pageviews, so an unindexed scan here is a scan on every
	 * request a logged-in student makes.
	 *
	 * @param string $rule_value Level identifier, e.g. 'lrn_course_42'.
	 * @param string $rule_type  Rule type. Defaults to the membership adapters' type.
	 * @return int[] Space IDs, ascending, unique.
	 */
	public static function spaces_for_level( string $rule_value, string $rule_type = 'membership' ): array {
		if ( '' === $rule_value ) {
			return array();
		}

		$ids = static::db()->get_col(
			static::db()->prepare(
				'SELECT DISTINCT space_id FROM ' . static::table() . ' WHERE rule_type = %s AND rule_value = %s ORDER BY space_id ASC',
				$rule_type,
				$rule_value
			)
		);

		return array_map( 'intval', $ids ?: array() );
	}

	/**
	 * Spaces a user belongs to that some product's entitlement unlocked.
	 *
	 * Powers the "your discussions" list. Deliberately NOT "every space the user
	 * is in" - that is the community's own My Spaces, and duplicating it adds
	 * nothing. What earns a place in the product's account area is the set the
	 * user could not have found on their own: a hidden space has no directory
	 * entry, no search result and no URL they were ever shown, so without a list
	 * like this their only route back is a link somebody sent them once.
	 *
	 * Matches by level PREFIX so one call covers everything a single product
	 * grants - courses, plans, teams, departments - rather than one query per
	 * entitlement type. Membership is required, so a rule the user does not
	 * satisfy contributes nothing.
	 *
	 * @param int    $user_id   Member.
	 * @param string $prefix    Level prefix, e.g. 'lrn_'. Must be non-empty.
	 * @param string $rule_type Rule type. Defaults to the membership adapters' type.
	 * @return object[] Space rows, each with the `rule_value` that granted it.
	 */
	public static function member_spaces_for_level_prefix( int $user_id, string $prefix, string $rule_type = 'membership' ): array {
		if ( $user_id <= 0 || '' === $prefix ) {
			return array();
		}

		$spaces  = table( 'spaces' );
		$members = table( 'space_members' );

		$rows = static::db()->get_results(
			static::db()->prepare(
				'SELECT s.*, r.rule_value
				 FROM ' . $members . ' m
				 INNER JOIN ' . $spaces . ' s ON s.id = m.space_id
				 INNER JOIN ' . static::table() . ' r ON r.space_id = s.id
				 WHERE m.user_id = %d
				   AND r.rule_type = %s
				   AND r.rule_value LIKE %s
				   AND s.status = %s
				 GROUP BY s.id
				 ORDER BY s.title ASC',
				$user_id,
				$rule_type,
				static::db()->esc_like( $prefix ) . '%',
				'active'
			)
		);

		return $rows ?: array();
	}

	/**
	 * Every ACTIVE space gated on a rule whose level starts with $prefix,
	 * regardless of roster membership — the access-based companion to
	 * {@see member_spaces_for_level_prefix()}.
	 *
	 * Access is derived from the rule at read time (a learner enrolled before
	 * the space existed has no roster row but IS admitted), so a caller that
	 * wants "the course spaces this viewer can reach" must enumerate by the rule
	 * and test grants_access() per row — not filter by the roster, which drops
	 * the pre-enrolled. Returns s.* plus r.rule_value (the level).
	 *
	 * @param string $prefix    Level-value prefix, e.g. 'lrn_course_'.
	 * @param string $rule_type Rule type (default 'membership').
	 * @return object[] Space rows, each carrying rule_value.
	 */
	public static function spaces_with_level_prefix( string $prefix, string $rule_type = 'membership' ): array {
		if ( '' === $prefix ) {
			return array();
		}

		$spaces = table( 'spaces' );

		$rows = static::db()->get_results(
			static::db()->prepare(
				'SELECT s.*, r.rule_value
				 FROM ' . static::table() . ' r
				 INNER JOIN ' . $spaces . ' s ON s.id = r.space_id
				 WHERE r.rule_type = %s
				   AND r.rule_value LIKE %s
				   AND s.status = %s
				 GROUP BY s.id
				 ORDER BY s.title ASC',
				$rule_type,
				static::db()->esc_like( $prefix ) . '%',
				'active'
			)
		);

		return $rows ?: array();
	}

	/**
	 * The roster role a rule's grants can justify.
	 *
	 * A rule stores BOTH what someone may do (`grants`) and what role they are
	 * recorded as when "Sync Members" materialises them (`space_role`). Those
	 * were independent, which allowed a privilege escalation: a rule labelled "Read -
	 * view posts and replies, cannot take part" with space_role=admin would give every
	 * matched person `delete_others_posts` and `moderate` when an owner presses Sync
	 * Members, because Permission_Engine's space-moderator bypass reads the ROSTER role
	 * and never looks at the rule's grants.
	 *
	 * Capping here covers every site, including rules already stored on installs that
	 * upgrade - the stored value is left alone, but it cannot buy more power than the
	 * rule advertises.
	 *
	 * No rule ever records anyone above `member`, whatever its type or grants
	 * (owner decision 2026-10-17): a rule grants participation, never moderation.
	 * Moderators and admins are appointed per person on the Members tab.
	 *
	 * @param string $grants     read | participate (legacy full = participate).
	 * @param string $space_role Requested roster role.
	 * @param string $rule_type  Rule type. Unused since every type shares one
	 *                           ladder; kept because adapters pass it.
	 * @return string The requested role, or the highest the rule justifies.
	 */
	public static function cap_space_role( string $grants, string $space_role, string $rule_type = '' ): string {
		unset( $rule_type );
		$ladder  = array(
			'viewer'    => 1,
			'member'    => 2,
			'moderator' => 3,
			'admin'     => 4,
		);
		$ceiling = array(
			'read'        => 'viewer',
			'participate' => 'member',
		);

		$max  = $ceiling[ $grants ] ?? 'viewer';
		$want = $ladder[ $space_role ] ?? 1;

		return $want > $ladder[ $max ] ? $max : $space_role;
	}

	/**
	 * Does any access rule admit this user to this space?
	 *
	 * The question a GATE asks, as opposed to `is_member()`, which asks whether
	 * someone is on the roster. Before 1.9.0 the two were conflated: private and
	 * hidden spaces demanded roster membership BEFORE access rules were read, so
	 * a rule could only ever upgrade an existing member's grants and could never
	 * admit anyone. A site owner who pointed a space at a membership tier got a
	 * space nobody could enter, and the only way in was the manual "Sync Members"
	 * button materialising roster rows - which then never came off when the
	 * subscription lapsed, because nothing listens for deactivation.
	 *
	 * Resolving the rule at request time instead means access follows the
	 * subscription in both directions with no roster row, no sync step and
	 * nothing to drift out of date.
	 *
	 * @param int $user_id  WP user ID (0 = guest).
	 * @param int $space_id Space ID.
	 * @return bool True when a rule grants this user access to the space.
	 */
	public static function grants_access( int $user_id, int $space_id ): bool {
		if ( $space_id <= 0 ) {
			return false;
		}
		return null !== static::resolve_access( $user_id, $space_id );
	}

	/**
	 * Spaces a member is admitted to by a rule alone (no roster row).
	 *
	 * Space::content_visibility_sql() models the roster only, so a list built
	 * on it hides the follows and bookmarks of a member who got in through a
	 * Role, Capability, Trust Level, Logged In or membership rule. Spaces with
	 * rules are few, so asking the engine about each stays cheap, and it keeps
	 * bans and category concealment in force.
	 *
	 * @param int $user_id WP user ID (0 = guest).
	 * @return int[] Space IDs.
	 */
	public static function admitted_space_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		// Notifications, follows and search each ask several times per request;
		// the memo is emptied with the permission memo and on every rule write.
		$key = 'admitted:' . $user_id;
		if ( ! isset( self::$memo[ $key ] ) ) {
			$ids = array_map( 'intval', static::db()->get_col( 'SELECT DISTINCT space_id FROM ' . static::table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name, no input.
			// One query each for the spaces, their rules, the member's roles and bans, so the read check below runs
			// none per space (the bell recomputes this on every page). Membership rules still ask their adapter.
			\Jetonomy\Models\Space::prime( $ids );
			self::prime_for_spaces( $ids );
			\Jetonomy\Models\SpaceMember::warm_viewer_roles( $user_id, $ids );
			\Jetonomy\Models\Restriction::prime_space_bans( $user_id, $ids );
			self::$memo[ $key ] = array_values( array_filter( $ids, static fn( int $id ): bool => \Jetonomy\Permissions\Permission_Engine::can( $user_id, 'read', $id ) ) );
		}
		return self::$memo[ $key ];
	}

	/**
	 * Evaluate access rules for a user in a space.
	 *
	 * Iterates rules in priority order (highest first) and returns the first
	 * rule whose conditions match the user, as an array containing the rule's
	 * decoded grants and the space_role (if set).
	 *
	 * Rule types evaluated:
	 *   - 'everyone'    - always matches
	 *   - 'logged_in'   - matches if $user_id > 0
	 *   - 'role'        - matches if the WP user has the given WP role
	 *   - 'capability'  - matches if user_can( $user_id, $rule_value )
	 *   - 'trust_level' - matches if the user's trust_level >= (int) $rule_value
	 *   - 'membership'  - matches if any active membership adapter confirms the user has the level
	 *
	 * @param int $user_id WP user ID (0 = guest).
	 * @param int $space_id
	 * @return array|null Matched rule's resolved data, or null if no rule matched.
	 */
	public static function resolve_access( int $user_id, int $space_id ): ?array {
		$rules = static::list_for_space( $space_id );

		if ( empty( $rules ) ) {
			return null;
		}

		$wp_user = $user_id > 0 ? get_userdata( $user_id ) : null;

		// Among the matching rules with the highest priority, the most
		// permissive grant wins; equal grants fall to the oldest rule.
		$rank = array(
			'read'        => 1,
			'participate' => 2,
		);
		$best = null;

		foreach ( $rules as $rule ) {
			if ( $best && (int) $rule->priority < (int) $best->priority ) {
				break;
			}

			$matched = false;

			switch ( $rule->rule_type ) {
				case 'everyone':
					$matched = true;
					break;

				case 'logged_in':
					$matched = $user_id > 0;
					break;

				case 'role':
					if ( $wp_user && in_array( $rule->rule_value, (array) $wp_user->roles, true ) ) {
						$matched = true;
					}
					break;

				case 'capability':
					if ( $user_id > 0 && user_can( $user_id, $rule->rule_value ) ) {
						$matched = true;
					}
					break;

				case 'trust_level':
					if ( $user_id > 0 ) {
						$profile = UserProfile::find_by_user( $user_id );
						if ( $profile && isset( $profile->trust_level ) && (int) $profile->trust_level >= (int) $rule->rule_value ) {
							$matched = true;
						}
					}
					break;

				case 'membership':
					$adapters = \Jetonomy\Adapters\Adapter_Registry::get_all_membership();
					$matched  = false;
					foreach ( $adapters as $adapter ) {
						if ( $adapter->is_active() && $adapter->user_has_level( $user_id, $rule->rule_value ) ) {
							$matched = true;
							break;
						}
					}
					if ( ! $matched ) {
						continue 2;
					}
					break;
			}

			if ( $matched && ( ! $best || ( $rank[ $rule->grants ] ?? 0 ) > ( $rank[ $best->grants ] ?? 0 ) ) ) {
				$best = $rule;
			}
		}

		if ( ! $best ) {
			return null;
		}

		return array(
			'grants'     => $best->grants, // 'read' or 'participate'
			'space_role' => $best->space_role,
			'rule_id'    => (int) $best->id,
			'rule_type'  => $best->rule_type,
		);
	}

	/**
	 * Why this rule would duplicate one the space already has, or null.
	 *
	 * Two rules on the same type and value cannot both mean something: one
	 * always outranks the other. Change the existing rule's access instead.
	 *
	 * @param int    $space_id   Space.
	 * @param string $rule_type  Rule type.
	 * @param string $rule_value Rule value (sanitized).
	 */
	public static function duplicate_error( int $space_id, string $rule_type, string $rule_value ): ?\WP_Error {
		foreach ( static::list_for_space( $space_id ) as $rule ) {
			if ( $rule->rule_type === $rule_type && (string) $rule->rule_value === $rule_value ) {
				return new \WP_Error(
					'jetonomy_duplicate_rule',
					/* translators: %s: the singular space label, lowercase (e.g. space, group). */
					sprintf( __( 'This %s already has a rule for that. Change what the existing rule grants instead.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
					array( 'status' => 409 )
				);
			}
		}

		return null;
	}

	/**
	 * The membership levels this space asks for that this viewer does not hold.
	 *
	 * Powers the gate's "this needs the VIP tier, here is where to get it"
	 * state. Without it a non-subscriber hitting a tier-gated space saw the
	 * generic "this space is private" copy and a Join button that could not
	 * help them — the one thing they needed to know (which plan opens this,
	 * and where to buy it) was the one thing nothing told them.
	 *
	 * Only `membership` rules are considered: a role, capability or
	 * trust-level requirement is not something a visitor can go and purchase,
	 * so surfacing it as a call to action would be misleading.
	 *
	 * @param int $user_id  Viewer ID (0 = guest).
	 * @param int $space_id Space ID.
	 * @return array<int, array{level_id:string, name:string, type:string, kind:string, label:string, url:string}>
	 */
	public static function unmet_membership_requirements( int $user_id, int $space_id ): array {
		if ( $space_id <= 0 ) {
			return array();
		}

		$unmet = array();

		foreach ( static::list_for_space( $space_id ) as $rule ) {
			if ( 'membership' !== $rule->rule_type || '' === (string) $rule->rule_value ) {
				continue;
			}

			$held = false;
			foreach ( \Jetonomy\Adapters\Adapter_Registry::get_all_membership() as $adapter ) {
				if ( $adapter->is_active() && $adapter->user_has_level( $user_id, $rule->rule_value ) ) {
					$held = true;
					break;
				}
			}
			if ( $held ) {
				continue;
			}

			$unmet[ (string) $rule->rule_value ] = self::describe_requirement( (string) $rule->rule_value );
		}

		return array_values( $unmet );
	}

	/**
	 * The membership level that lets this viewer in, when a membership rule is
	 * what admits them, so the space can say "You have access through Course X".
	 *
	 * @param int $user_id  Viewer ID.
	 * @param int $space_id Space ID.
	 * @return array{level_id:string, name:string, type:string, kind:string, label:string, url:string}|null
	 */
	public static function admitting_membership( int $user_id, int $space_id ): ?array {
		$access = $user_id > 0 ? self::resolve_access( $user_id, $space_id ) : null;
		if ( ! $access || 'membership' !== $access['rule_type'] ) {
			return null;
		}
		$rule = static::find( $access['rule_id'] );
		return $rule && '' !== (string) $rule->rule_value ? self::describe_requirement( (string) $rule->rule_value ) : null;
	}

	/**
	 * One membership level as the gate and the space header show it.
	 *
	 * @param string $level_id Stored rule_value.
	 * @return array{level_id:string, name:string, type:string, kind:string, label:string, url:string}
	 */
	private static function describe_requirement( string $level_id ): array {
		$described = \Jetonomy\Adapters\Adapter_Registry::describe_membership_level( $level_id );
		$purchase  = \Jetonomy\Adapters\Adapter_Registry::membership_level_is_purchase( $level_id );
		return array(
			'level_id'  => $level_id,
			'name'      => $described['value'],
			'type'      => $described['type'],
			'kind'      => $described['kind'],
			// "Gold (Level)" is noise; "(Course)" / "(Group)" tells two ways in apart.
			'label'     => '' !== $described['kind'] && ! $purchase
				/* translators: 1: a name (a PHP extension or a membership level). 2: what it limits, or what kind of level it is (e.g. Course, Group). */
				? sprintf( __( '%1$s (%2$s)', 'jetonomy' ), $described['value'], $described['kind'] )
				: $described['value'],
			'url'       => \Jetonomy\Adapters\Adapter_Registry::membership_level_url( $level_id ),
			'purchase'  => $purchase,
			'available' => \Jetonomy\Adapters\Adapter_Registry::membership_level_available( $level_id ),
		);
	}
}
