<?php
/**
 * Permission engine.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Permissions;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Cache;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\Post;
use Jetonomy\Models\Restriction;
use Jetonomy\Models\AccessRule;
use Jetonomy\Models\UserProfile;

/**
 * Three-layer permission resolver.
 *
 * Layer 0 — Global ban check (via Restriction model).
 * Layer 1 — WordPress capability check (jetonomy_{action}).
 * Layer 2 — Space visibility + space-role permission check.
 *
 * WP admins (manage_options) bypass layers 1 and 2.
 */
class Permission_Engine {

	/**
	 * Per-request verdict memo, keyed "{user}:{action}:{space}".
	 *
	 * A request-scope memo, not a persistent cache: a persistent verdict cache would keep
	 * granting after a ban, silence or role demotion across every web node. What a verdict
	 * costs to recompute is a handful of single-row indexed lookups, and the shared
	 * Restriction primitives are themselves memoized per request, so a request-scope memo
	 * is as fast on the pages that matter and is instantly correct on the next request.
	 * Writers that change a verdict mid-request (Restriction::ban/remove_ban, SpaceMember
	 * role changes, Space::bust_cache, UserProfile::update_profile) call reset_memo().
	 *
	 * @var array<string, bool>
	 */
	private static array $memo = array();

	/**
	 * Whether the reset is registered with Cache::flush().
	 *
	 * @var bool
	 */
	private static bool $memo_registered = false;

	/**
	 * Empty the verdict memo. Called from every write path that can change a
	 * verdict, and from Cache::flush() via the memo registry.
	 */
	public static function reset_memo(): void {
		self::$memo = array();
		// Rule-admitted space lists are built from these verdicts.
		\Jetonomy\Models\AccessRule::reset_memo();
	}

	/**
	 * Moderation actions a space-level admin / moderator can perform on
	 * content in their space, regardless of the WordPress capability map.
	 * Used by the Layer 0d short-circuit so subscribers promoted to the
	 * mod role from the front-end members page actually get the tools.
	 */
	private const SPACE_MOD_ACTIONS = array(
		'moderate',
		'edit_others_posts',
		'edit_others_replies',
		'delete_others_posts',
		'delete_others_replies',
		'close_posts',
		'pin_posts',
		'move_posts',
		'merge_posts',
		'split_replies',
	);

	/**
	 * Actions a space-scoped claim may stand in for when the viewer's
	 * WordPress role carries no matching `jetonomy_*` capability.
	 *
	 * Capabilities::ROLE_MAP maps five core roles. A role registered by any
	 * other plugin — an LMS student, a membership tier, a marketplace vendor —
	 * holds ZERO Jetonomy caps, so Layer 1 rejected those users before Layer 2
	 * could consider their roster row or a matching access rule. An owner could
	 * put someone on a space roster, or gate a space on a paid tier, and the
	 * people who matched still could not take part.
	 *
	 * Deliberately member-grade ONLY. Every moderation action is absent and
	 * must stay absent: a rule stored with space_role=admin, or a roster row
	 * carrying an elevated role, must never reach `moderate` or
	 * `edit_others_*` through this path. SPACE_MOD_ACTIONS above is the
	 * separate, deliberate route for that, and it requires a real mod role.
	 */
	public const MEMBER_GRADE_ACTIONS = array(
		'read',
		'create_posts',
		'create_replies',
		'vote',
		'flag',
		'edit_own_posts',
		'delete_own_posts',
	);

	/**
	 * Actions permitted per space role.
	 *
	 * Each higher role includes all actions of the roles below it.
	 */
	private const SPACE_ROLE_PERMS = array(
		// Read rules promise "read and report" (space-edit.php, admin-common.js).
		'viewer'    => array( 'read', 'flag' ),
		'member'    => array( 'read', 'create_posts', 'create_replies', 'vote', 'flag', 'edit_own_posts', 'delete_own_posts' ),
		'moderator' => array(
			'read',
			'create_posts',
			'create_replies',
			'vote',
			'flag',
			'edit_own_posts',
			'delete_own_posts',
			'edit_others_posts',
			'delete_others_posts',
			'close_posts',
			'pin_posts',
			'move_posts',
		),
		'admin'     => array(
			'read',
			'create_posts',
			'create_replies',
			'vote',
			'flag',
			'edit_own_posts',
			'delete_own_posts',
			'edit_others_posts',
			'delete_others_posts',
			'close_posts',
			'pin_posts',
			'move_posts',
			'manage_spaces',
		),
	);

	/**
	 * Determine whether a user is allowed to perform an action.
	 *
	 * Memoized per (user, action, space) for the duration of the request.
	 *
	 * @param int      $user_id  WP user ID to check.
	 * @param string   $action   Action name (without 'jetonomy_' prefix for WP cap check).
	 * @param int|null $space_id Optional space context.
	 * @return bool
	 */
	public static function can( int $user_id, string $action, ?int $space_id = null ): bool {
		if ( ! self::$memo_registered ) {
			self::$memo_registered = true;
			Cache::register_memo_reset(
				static function (): void {
					self::$memo = array();
				}
			);
		}

		$key = "{$user_id}:{$action}:" . ( $space_id ?? 0 );
		if ( ! array_key_exists( $key, self::$memo ) ) {
			self::$memo[ $key ] = self::resolve( $user_id, $action, $space_id );
		}
		return self::$memo[ $key ];
	}

	/** Actions a silenced member loses; reading continues. Every space-mod action is included, so a new one cannot escape the silence. */
	private const SILENCED_WRITE_ACTIONS = array( 'create_posts', 'create_replies', 'vote', 'flag', 'edit_own_posts', 'delete_own_posts', 'create_space', ...self::SPACE_MOD_ACTIONS );

	/**
	 * The account restriction that refuses this action, as the error to show the
	 * member, or null when none applies. One source for the wording, so every
	 * surface says "silenced" or "banned" instead of a generic permission error.
	 *
	 * @param int      $user_id  Member.
	 * @param string   $action   Permission slug.
	 * @param int|null $space_id Space the action is in, so a ban from that space is named too.
	 * @return \WP_Error|null
	 */
	public static function restriction_error( int $user_id, string $action, ?int $space_id = null ): ?\WP_Error {
		if ( ! $user_id ) {
			return null;
		}
		if ( Restriction::is_banned( $user_id ) ) {
			return new \WP_Error( 'jetonomy_user_banned', __( 'Your account has been banned from this community.', 'jetonomy' ), array( 'status' => 403 ) );
		}
		if ( 'read' !== $action && \Jetonomy\Privacy::is_paused( $user_id ) ) {
			return \Jetonomy\Privacy::paused_error();
		}
		if ( in_array( $action, self::SILENCED_WRITE_ACTIONS, true ) && Restriction::is_silenced( $user_id ) ) {
			return new \WP_Error( 'jetonomy_user_silenced', __( 'Your account is currently silenced and cannot post.', 'jetonomy' ), array( 'status' => 403 ) );
		}
		if ( $space_id && Restriction::is_space_banned( $user_id, $space_id ) ) {
			return new \WP_Error(
				'jetonomy_user_space_banned',
				__( 'You have been banned here and cannot take part.', 'jetonomy' ),
				array( 'status' => 403 )
			);
		}
		return null;
	}

	/**
	 * Internal uncached resolution — called by can().
	 */
	private static function resolve( int $user_id, string $action, ?int $space_id ): bool {
		// Layer 0: a private community admits no signed-out visitor, and no member
		// the site holds back, to anything. Routes that check this themselves were
		// safe; poll, reaction and attachment reads that only asked can_read_post() were not.
		if ( ! \Jetonomy\Visibility::can_view( $user_id ) ) {
			return false;
		}

		// Layer 0: every write route and wp-admin need WordPress read. A role
		// without it, ticked boxes or not, may only read; offering more shows
		// buttons whose request is refused.
		if ( $user_id && 'read' !== $action && ! user_can( $user_id, 'read' ) ) {
			return false;
		}

		// Layer 0: IP ban check.
		$ip = \Jetonomy\client_ip();
		if ( $ip && Restriction::is_ip_banned( $ip ) ) {
			return false;
		}

		// Layer 0: Global ban.
		if ( $user_id && Restriction::is_banned( $user_id ) ) {
			return false;
		}

		// Layer 0: an account paused for deletion reads but changes nothing (2.2.3).
		if ( $user_id && 'read' !== $action && \Jetonomy\Privacy::is_paused( $user_id ) ) {
			return false;
		}

		// Layer 0b: Silence check — can read but not write.
		if ( $user_id && Restriction::is_silenced( $user_id ) ) {
			if ( in_array( $action, self::SILENCED_WRITE_ACTIONS, true ) ) {
				return false;
			}
			// Allow read actions to continue through the normal flow.
		}

		// Layer 0c: Space-level ban.
		if ( $user_id && $space_id && Restriction::is_space_banned( $user_id, $space_id ) ) {
			return false;
		}

		// WP admin bypass — skip all further checks.
		if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		// Layer 0d: Space-level mod role bypass for moderation actions.
		// Without this, a Subscriber promoted to space admin / moderator hits
		// Layer 1's `user_can( jetonomy_moderate )` check, fails, and is
		// denied — the space-level role never gets a chance to grant access.
		// Customer impact: the space owner promotes a member to moderator
		// from the front-end members page, the inline edit / pin / move /
		// merge / delete tools never appear on that user's screen.
		if ( $user_id && $space_id && in_array( $action, self::SPACE_MOD_ACTIONS, true ) ) {
			$mod_role = SpaceMember::get_role( $space_id, $user_id );
			if ( in_array( $mod_role, array( 'admin', 'moderator' ), true ) ) {
				return true;
			}
			// A role holding jetonomy_moderate (Editor by default) is site-wide
			// staff: in every space it can READ, it may use each moderation
			// action its role carries, with no membership and no trust floor.
			// The moderation queue already treats it this way
			// (Moderation_Permissions); without this a new moderator could clear
			// flags but pin or edit nothing. The read check keeps a private or
			// hidden space the moderator is not in out of reach: the write
			// endpoints return the post, so acting there would also leak it.
			if ( user_can( $user_id, 'jetonomy_moderate' )
				&& ( 'moderate' === $action || user_can( $user_id, 'jetonomy_' . $action ) )
				&& self::can( $user_id, 'read', $space_id ) ) {
				return true;
			}
		}

		// Layer 1: WordPress capability.
		// Guest users (user_id=0) skip the WP cap check for 'read' actions;
		// public space visibility is evaluated in Layer 2 instead.
		//
		// A logged-in viewer whose role carries no `jetonomy_*` cap is not
		// rejected outright when the question is scoped to a space and the
		// action is member-grade. See MEMBER_GRADE_ACTIONS for why: only the
		// five core roles are mapped, so every other plugin's role failed here
		// and Layer 2 never got to read the roster row or the access rule that
		// was supposed to let them in. It also left a logged-in member worse
		// off than a logged-out guest, who skips this check entirely.
		//
		// Falling through GRANTS NOTHING. Layer 2 still applies space
		// visibility, per-space who_can_* settings, bans and trust gates; this
		// only stops the answer being decided before they run.
		$jt_access          = null;
		$jt_access_resolved = false;

		if ( $user_id && ! user_can( $user_id, 'jetonomy_' . $action ) ) {
			$jt_has_claim = false;

			if ( null !== $space_id
				&& in_array( $action, self::MEMBER_GRADE_ACTIONS, true )
				&& ! Capabilities::has_explicit_role_mapping( $user_id )
			) {
				if ( 'read' === $action || SpaceMember::is_member( $space_id, $user_id ) ) {
					// Read is decided by visibility in Layer 2, exactly as it
					// is for a guest. Membership is the cheap memoised claim.
					$jt_has_claim = true;
				} else {
					// Resolved here and reused by Layer 2 below. The membership
					// adapter fan-out must not run twice for one check
					$jt_access          = AccessRule::resolve_access( $user_id, $space_id );
					$jt_access_resolved = true;
					$jt_has_claim       = null !== $jt_access;
				}
			}

			if ( ! $jt_has_claim ) {
				return false;
			}
		}

		// Guests may only read — reject any non-read action immediately.
		if ( ! $user_id && 'read' !== $action ) {
			return false;
		}

		// No space context — WP cap is sufficient (logged-in), or deny guests.
		if ( null === $space_id ) {
			return (bool) $user_id;
		}

		// Layer 2: Space visibility + membership.
		$space = Space::find( $space_id );
		if ( ! $space ) {
			return false;
		}

		// A space inside a category this viewer cannot see is off-limits for
		// every action, whatever the space's OWN visibility says. This is the
		// chokepoint the leak came through: a public space in a `hidden`
		// category answered can( 'read' ) true, so can_read_post() -> GET
		// /posts/{id}, oEmbed, JSON-LD, the updates poller and four Pro
		// extensions all served its topics to strangers while every listing
		// correctly withheld the space itself. Admins are exempt inside the
		// helper.
		if ( Space::concealed_by_category( $space, $user_id ) ) {
			return false;
		}

		// Private / hidden spaces require membership OR an access rule that
		// admits this user.
		//
		// The rule check is the load-bearing half. Without it this returned
		// false before the access-rule block below ever ran, so a membership /
		// role / trust-level rule could only upgrade someone already on the
		// roster - it could never let anyone in. An owner who gated a space on
		// a paid tier got a space their subscribers could not enter, and the
		// only workaround (the per-rule "Sync Members" button) wrote roster
		// rows that nothing ever removed when the subscription lapsed.
		// Resolve access rules ONCE. grants_access() is just
		// resolve_access() !== null, and calling both re-ran the membership
		// adapter fan-out (LearnDash/Woo/MemberPress lookups) twice for every
		// non-member view of a private space.
		$access = $jt_access_resolved ? $jt_access : AccessRule::resolve_access( $user_id, $space_id );

		if ( in_array( $space->visibility, array( 'private', 'hidden' ), true ) ) {
			if ( ! SpaceMember::is_member( $space_id, $user_id )
				&& null === $access ) {
				return false;
			}
		}
		if ( $access ) {
			// Access rule grants access — check if sufficient for the action.
			// Member-grade only: moderation comes from a real space mod role.
			// Read promises "read and report", the same as a roster viewer.
			$grants_map      = array(
				'read'        => array( 'read', 'flag' ),
				'participate' => self::MEMBER_GRADE_ACTIONS,
			);
			$allowed_actions = $grants_map[ $access['grants'] ] ?? array( 'read' );
			if ( in_array( $action, $allowed_actions, true ) ) {
				return true;
			}
		}

		// Resolve space role (needed for restriction checks below).
		$role = SpaceMember::get_role( $space_id, $user_id );

		// Layer 4: Per-space settings (who_can_post, who_can_reply, allow_voting).
		// Checked BEFORE the public+open shortcut so restrictions are enforced.
		$space_settings = Space::get_settings( $space_id );

		if ( 'create_posts' === $action && ! empty( $space_settings['who_can_post'] ) ) {
			$check_role = $role ?: 'viewer';
			if ( ! self::role_meets_restriction( $check_role, $space_settings['who_can_post'] ) ) {
				return false;
			}
		}

		if ( 'create_replies' === $action && ! empty( $space_settings['who_can_reply'] ) ) {
			$check_role = $role ?: 'viewer';
			if ( ! self::role_meets_restriction( $check_role, $space_settings['who_can_reply'] ) ) {
				return false;
			}
		}

		if ( 'vote' === $action && isset( $space_settings['allow_voting'] ) && '1' !== (string) $space_settings['allow_voting'] ) {
			return false;
		}

		// Public space — no membership required for read.
		// Public + open join_policy — logged-in users may also participate.
		if ( 'public' === $space->visibility ) {
			if ( 'read' === $action ) {
				return true;
			}
			$is_open = 'open' === ( $space->join_policy ?? 'open' );
			if ( $is_open && $user_id ) {
				$open_actions = array( 'create_posts', 'create_replies', 'vote', 'flag', 'edit_own_posts', 'delete_own_posts' );
				if ( in_array( $action, $open_actions, true ) ) {
					return true;
				}
			}
		}

		if ( ! $role ) {
			// Non-member — only read is allowed (private/hidden already blocked above).
			return 'read' === $action;
		}

		// Layer 3: Trust level gates.
		//
		// This is a CEILING on a capability the role already granted, not a
		// second path INTO one it did not. Layer 1 above already rejected a
		// user whose role lacks the underlying jetonomy_<action> capability
		// (default roles: Subscriber through Contributor lack all five
		// moderation actions below) before this code ever runs, so raising a
		// member's trust level cannot hand them edit/delete/move/close/pin on
		// a default install. Site-wide staff (jetonomy_moderate, Editor by
		// default) and space moderators/admins never reach here: Layer 0d
		// granted them already. What this table DOES do: a non-staff role a
		// site owner mapped one of these capabilities onto is additionally
		// held to a trust-level floor.
		// Trust-threshold UI and docs describe only what the default roles
		// unlock (Trust_Levels::LEVELS), which correctly omits these five -
		// keep it that way; don't add them there on the strength of this
		// array alone.
		$profile     = UserProfile::find_by_user( $user_id );
		$trust_level = $profile ? (int) $profile->trust_level : 0;

		$trust_requirements = array(
			'edit_others_posts'   => 3,
			'delete_others_posts' => 3,
			'move_posts'          => 3,
			'close_posts'         => 3,
			'pin_posts'           => 3,
		);

		if ( isset( $trust_requirements[ $action ] ) ) {
			if ( $trust_level >= $trust_requirements[ $action ] ) {
				// Trust level met — grant the action regardless of space role.
				return true;
			}
			// Trust level not met — only space moderators/admins bypass.
			if ( ! in_array( $role, array( 'moderator', 'admin' ), true ) ) {
				return false;
			}
		}

		/**
		 * Filter the permissions granted to a space role.
		 *
		 * @param array  $permissions Default permissions for the role.
		 * @param string $role        Space role (viewer, member, moderator, admin).
		 * @param int    $space_id    Space ID.
		 */
		$role_perms = apply_filters( 'jetonomy_space_role_permissions', self::SPACE_ROLE_PERMS[ $role ] ?? array(), $role, $space_id );

		return in_array( $action, $role_perms, true );
	}

	/**
	 * May this post's AUTHORED TEXT be emitted to this viewer out-of-band?
	 *
	 * Adds the blocked-author check on top of can_read_post(), for surfaces that
	 * broadcast a post's title/body somewhere the viewer cannot be shown a
	 * tombstone: the <head> (title / og:* / meta description), JSON-LD, and the
	 * oEmbed unfurl. Those three asked can_read_post() — which knows about
	 * visibility and status but not blocks — so a blocked author's title and
	 * (via meta description) their entire body still reached the very person who
	 * blocked them, beside a body that correctly read "Content hidden — you
	 * blocked this user" (1.8.0).
	 *
	 * DELIBERATELY NOT FOLDED INTO can_read_post(). The two questions differ in
	 * their negative outcome, and conflating them regresses the tombstone
	 * shipped earlier in 1.8.0:
	 *
	 *   can_read_post() === false  -> 404, the row is not yours to reach.
	 *   blocked author            -> the row IS yours to reach; we owe you a
	 *                                "you blocked this user" state and an
	 *                                Unblock affordance, and we owe the innocent
	 *                                repliers on that topic their replies.
	 *
	 * Teaching can_read_post() about blocks would 404 single-post.php, collapse
	 * GET /posts/{id}'s blocked_author payload, and orphan every innocent reply
	 * under a blocked author's topic via the replies-controller parent gate —
	 * breaking three surfaces to fix three. Surfaces that render a viewer-facing
	 * state keep can_read_post() + Post::apply_block_tombstone(). Surfaces that
	 * emit text with no room for a state call this.
	 *
	 * DIRECTION IS NOT DECIDED HERE. It comes from BlockedUser::blocked_ids(),
	 * the one primitive every read surface already shares, so whichever way that
	 * set is defined this method agrees with the tombstone beside it by
	 * construction rather than by two places remembering to match.
	 *
	 * NO-VIEWER DEFAULT IS "EMIT", explicitly: blocked_ids( 0 ) is [] because a
	 * guest has blocked nobody. A crawler, cron run, or warm cache therefore
	 * sees byte-identical output to today — blocking must never deindex a public
	 * topic. Cost for that path is zero queries; for a member it is one, memoized
	 * per request and cached for 5 minutes by blocked_ids().
	 *
	 * @since 1.8.0
	 * @param int    $user_id WP user ID (0 for guest).
	 * @param object $post    Post row object.
	 * @return bool
	 */
	public static function can_render_post_text( int $user_id, object $post ): bool {
		if ( ! self::can_read_post( $user_id, $post ) ) {
			return false;
		}

		if ( $user_id <= 0 ) {
			return true;
		}

		return ! in_array(
			(int) ( $post->author_id ?? 0 ),
			\Jetonomy\Models\BlockedUser::blocked_ids( $user_id ),
			true
		);
	}

	/**
	 * Of these members, the ones who may read this topic: the set-based form of
	 * can_read_post() for notification fan-outs, two queries at most however many
	 * ids are passed. A private or hidden space keeps its members; a private topic
	 * keeps its author and the space's admins and moderators.
	 *
	 * Shortcut: bans, role caps and membership-plugin access rules are not applied
	 * here (no set-based form yet); the member meets them when opening the link.
	 *
	 * @param \stdClass $post     Post row (space_id, is_private, author_id).
	 * @param int[]     $user_ids Candidate recipients.
	 * @return int[]
	 */
	// phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- \stdClass for PHPStan, `object` hint as in can_read_post().
	public static function readers_among( object $post, array $user_ids ): array {
		$user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
		$space_id = (int) $post->space_id;
		if ( ! $user_ids || ! $space_id ) {
			return $user_ids;
		}
		$space = Space::find( $space_id );
		if ( ! $space ) {
			return array();
		}
		if ( in_array( $space->visibility, array( 'private', 'hidden' ), true ) ) {
			$user_ids = array_values( array_intersect( $user_ids, SpaceMember::members_among( $space_id, $user_ids ) ) );
		}
		if ( ! empty( $post->is_private ) && $user_ids ) {
			$allowed  = array_merge( array_keys( SpaceMember::roles_for_users( $space_id, $user_ids ) ), array( (int) $post->author_id ) );
			$user_ids = array_values( array_intersect( $user_ids, $allowed ) );
		}
		return $user_ids;
	}

	/**
	 * Check if a user can read a specific post, considering status and private visibility.
	 *
	 * @param int       $user_id WP user ID (0 for guest).
	 * @param \stdClass $post    Post row (must have status, is_private, author_id, space_id).
	 * @return bool
	 */
	// phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- docblock is deliberately \stdClass (PHPStan reads the row's properties from it) while the hint stays `object`, matching Model::find()'s ?object return.
	public static function can_read_post( int $user_id, object $post ): bool {
		$space_id = (int) $post->space_id;

		// Space-level check first.
		if ( ! self::can( $user_id, 'read', $space_id ) ) {
			return false;
		}

		// Status gate (1.8.0). Deleting a post is a SOFT delete — the REST
		// DELETE route and the admin/moderation handlers all set status='trash'
		// and the row stays in the table — so without this, "deleted" content
		// stayed fully readable to anyone who knew the id, as did every post
		// sitting in the moderation queue.
		//
		// The rule is not new: single-post.php has enforced exactly this since
		// before 1.4.0. It just lived inline in one template, so the REST route,
		// oEmbed, JSON-LD, the updates poller and four Pro extensions — all of
		// which already call this method for the private-post gate below — never
		// received it. Hoisted here so there is one status gate, not one per
		// surface that remembers to ask.
		//
		// Author-visible on purpose, matching that established contract: a
		// pending post is not gone (its author is waiting on moderation and must
		// still be able to open it), and an author who deletes their own topic
		// keeps the link working rather than 404-ing on their own words. Anyone
		// who is neither the author nor a moderator gets a flat false, guests
		// included.
		if ( 'publish' !== (string) ( $post->status ?? 'publish' ) ) {
			if ( ! $user_id ) {
				return false;
			}
			$is_author = (int) $post->author_id === $user_id;
			if ( ! $is_author && ! self::can( $user_id, 'moderate', $space_id ) ) {
				return false;
			}
		}

		// The author's account is paused for deletion (2.2.3): hidden from all but them and site admins.
		if ( in_array( (int) $post->author_id, \Jetonomy\Privacy::hidden_author_ids( $user_id ), true ) ) {
			return false;
		}

		// Public posts are readable by anyone with space access.
		if ( empty( $post->is_private ) ) {
			return true;
		}

		// Private post: author always sees it.
		if ( $user_id > 0 && (int) $post->author_id === $user_id ) {
			return true;
		}

		// WP admin bypass.
		if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		// Space moderators/admins can see all private posts.
		return self::is_space_privileged( $user_id, $space_id );
	}

	/**
	 * May this viewer read a PRIVATE reply's text?
	 *
	 * Companion to {@see self::can_read_post()}'s private-post branch, with one
	 * addition: the PARENT TOPIC's author always sees private replies on their
	 * own thread — it is their conversation, and "share the sensitive detail
	 * privately with the person who asked" is the entire use case.
	 *
	 * Callers pass the parent post so no surface re-fetches it per reply. A
	 * non-private reply is always readable (the thread's space/status gating
	 * happened at the post level before any reply rendered).
	 *
	 * The read surfaces TOMBSTONE on false (Reply::apply_private_tombstone) —
	 * they never row-filter — so reply counts and reply_permalink() page
	 * math stay identical for every viewer, same as the blocked-author rule.
	 *
	 * @param int       $user_id Viewer ID (0 for guests).
	 * @param \stdClass $reply   Reply row (is_private, author_id).
	 * @param \stdClass $post    Parent post row (author_id, space_id).
	 * @return bool
	 */
	// phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- see can_read_post(): \stdClass docblock, `object` hint, on purpose.
	public static function can_read_reply( int $user_id, object $reply, object $post ): bool {
		// The author's account is paused for deletion (2.2.3): hidden from all but them and site admins, private or not.
		if ( in_array( (int) ( $reply->author_id ?? 0 ), \Jetonomy\Privacy::hidden_author_ids( $user_id ), true ) ) {
			return false;
		}
		if ( empty( $reply->is_private ) ) {
			return true;
		}
		if ( ! $user_id ) {
			return false;
		}
		if ( (int) $reply->author_id === $user_id ) {
			return true;
		}
		if ( (int) $post->author_id === $user_id ) {
			return true;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		// An answer to my private reply: my conversation continues under it.
		if ( ! empty( $reply->parent_id ) && in_array( $user_id, \Jetonomy\Models\Reply::private_ancestor_authors( $reply ), true ) ) {
			return true;
		}
		return self::is_space_privileged( $user_id, (int) $post->space_id );
	}

	/**
	 * Check if a user has moderator or admin role in a space.
	 *
	 * @param int $user_id  WP user ID.
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public static function is_space_privileged( int $user_id, int $space_id ): bool {
		if ( ! $user_id || ! \Jetonomy\Visibility::can_view( $user_id ) ) {
			return false; // A member the private community holds back keeps no space role.
		}

		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$role = SpaceMember::get_role( $space_id, $user_id );
		return in_array( $role, array( 'moderator', 'admin' ), true );
	}

	/**
	 * Check if a user is a space admin (role='admin' on this space) or WP admin.
	 *
	 * Narrower than is_space_privileged — mods do not qualify. Gates actions
	 * that manage the space itself (role changes, settings, invite links).
	 *
	 * @param int $user_id  WP user ID.
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public static function is_space_admin( int $user_id, int $space_id ): bool {
		if ( ! $user_id || ! \Jetonomy\Visibility::can_view( $user_id ) ) {
			return false; // A member the private community holds back keeps no space role.
		}

		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		return 'admin' === SpaceMember::get_role( $space_id, $user_id );
	}

	/**
	 * Whether the owner lets space moderators ban members of their own space
	 * (Settings > Permissions, off by default).
	 *
	 * @since 2.1.0
	 */
	public static function moderators_can_ban(): bool {
		$settings = get_option( 'jetonomy_settings', array() );
		return is_array( $settings ) && ! empty( $settings['moderators_can_ban'] );
	}

	/**
	 * Whether this user may issue or lift a ban from this space through their
	 * place on its roster: a space admin always, a space moderator when
	 * moderators_can_ban() is on. Site moderation caps are checked by the caller;
	 * who may be TARGETED is Restriction::actor_may_restrict().
	 *
	 * @since 2.1.0
	 *
	 * @param int $user_id  Acting user.
	 * @param int $space_id Space.
	 */
	public static function can_space_ban( int $user_id, int $space_id ): bool {
		return self::is_space_admin( $user_id, $space_id )
			|| ( self::moderators_can_ban() && self::is_space_privileged( $user_id, $space_id ) && 'moderator' === SpaceMember::get_role( $space_id, $user_id ) );
	}

	/**
	 * Check if a space role meets a restriction level.
	 *
	 * @param string $role        User's space role (viewer/member/moderator/admin).
	 * @param string $restriction Required level (members/moderators/admins).
	 * @return bool
	 */
	private static function role_meets_restriction( string $role, string $restriction ): bool {
		$hierarchy = array(
			'viewer'    => 0,
			'member'    => 1,
			'moderator' => 2,
			'admin'     => 3,
		);
		$required  = array(
			'members'    => 1,
			'moderators' => 2,
			'admins'     => 3,
		);

		$user_level = $hierarchy[ $role ] ?? 0;
		$req_level  = $required[ $restriction ] ?? 1;

		return $user_level >= $req_level;
	}
}
