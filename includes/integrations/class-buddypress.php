<?php
/**
 * BuddyPress integration.
 *
 * Links BP Groups to Jetonomy Spaces with member sync,
 * a Forum tab inside groups, and a summary on member profiles.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Integrations;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\ActivityLog;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\Post;
use Jetonomy\Models\UserProfile;
use Jetonomy\Permissions\Capabilities;
use Jetonomy\Permissions\Permission_Engine;
use Jetonomy\Queue;

/**
 * BuddyPress integration — Groups ↔ Spaces.
 */
class BuddyPress {

	/** @var array<int,string> Group id => its stored status before the save in progress (remember_group_status()). */
	private array $status_before = array();

	/**
	 * Group meta key for the linked Jetonomy space ID.
	 */
	const META_KEY = 'jetonomy_space_id';

	/** BuddyPress group status => Jetonomy space visibility. */
	private const VISIBILITY = array(
		'public'  => 'public',
		'private' => 'private',
		'hidden'  => 'hidden',
	);

	/** Background job that adds a linked group's existing members to its space, one page at a time. */
	public const SYNC_HOOK = 'jetonomy_bp_sync_group_members';

	/** Group members read per job run. */
	private const SYNC_PAGE = 200;

	/** One-time job (the 2.2.2 update) that queues SYNC_HOOK for every group paired before linking backfilled. */
	public const PAIRS_HOOK = 'jetonomy_bp_backfill_pairs';

	/** One-time job (the 2.2.2 update) that makes forums created with a private or hidden group, but left public, follow it. */
	public const PRIVACY_HOOK = 'jetonomy_bp_restore_forum_privacy';

	/** Paired groups read per PAIRS_HOOK and PRIVACY_HOOK run. */
	private const PAIRS_PAGE = 100;

	/**
	 * Option key controlling whether new Jetonomy topics broadcast to the
	 * paired BuddyPress group's activity stream. Defaults to '1' (on).
	 */
	const OPT_BROADCAST = 'jetonomy_bp_broadcast';

	/**
	 * Option key controlling whether BuddyPress activity comments on a
	 * broadcast item round-trip back to the Jetonomy topic as replies.
	 * Defaults to '1' (on).
	 */
	const OPT_COMMENT_BRIDGE = 'jetonomy_bp_comment_bridge';

	/**
	 * BP activity meta key used to tag broadcast activities with their
	 * originating Jetonomy post ID. The comment bridge reads this to
	 * decide which activity comments should round-trip as JT replies.
	 */
	const ACTIVITY_META_POST = 'jetonomy_post_id';

	/**
	 * BP activity type for broadcast items. Custom so existing BP themes
	 * and integrations can filter or style these rows distinctly.
	 */
	const ACTIVITY_TYPE = 'jetonomy_topic';

	/**
	 * Loop guard shared between the JT->BP broadcast and the BP->JT reply
	 * bridge so a write on one side cannot trigger a boomerang write back.
	 *
	 * @var bool
	 */
	private static bool $syncing = false;

	/**
	 * Get the URL for a BP group, compatible with all BP versions.
	 *
	 * @param \BP_Groups_Group $group Group object.
	 * @return string Group URL or empty string.
	 */
	public static function get_group_url( $group ): string {
		if ( function_exists( 'bp_get_group_url' ) ) {
			return (string) bp_get_group_url( $group );
		}
		if ( function_exists( 'bp_get_group_permalink' ) ) {
			return (string) bp_get_group_permalink( $group );
		}
		return '';
	}

	/**
	 * Get the profile URL for a BP member, compatible with all BP versions.
	 *
	 * @param int $user_id User ID.
	 * @return string Member profile URL or empty string.
	 */
	public static function get_member_url( int $user_id ): string {
		if ( function_exists( 'bp_members_get_user_url' ) ) {
			return (string) bp_members_get_user_url( $user_id );
		}
		if ( function_exists( 'bp_core_get_user_domain' ) ) {
			return (string) bp_core_get_user_domain( $user_id );
		}
		return '';
	}

	/**
	 * Boot the integration.
	 */
	public function __construct() {
		// Its two Integrations-tab toggles, for the abilities' get-settings and update-settings.
		add_filter( 'jetonomy_ability_settings_groups', array( $this, 'ability_settings_group' ) );

		// Group lifecycle.
		add_action( 'groups_created_group', array( $this, 'on_group_created' ), 10, 2 );
		add_action( 'groups_delete_group', array( $this, 'on_group_deleted' ), 10, 1 );
		add_action( 'groups_details_updated', array( $this, 'on_group_updated' ), 10, 2 );
		add_action( 'groups_group_before_save', array( $this, 'remember_group_status' ) );
		// Privacy is saved on the group's Settings screen, which fires this and not groups_details_updated.
		add_action( 'groups_settings_updated', array( $this, 'on_group_settings_updated' ), 10, 1 );

		// Member sync.
		add_action( 'groups_join_group', array( $this, 'on_member_join' ), 10, 2 );
		add_action( 'groups_leave_group', array( $this, 'on_member_leave' ), 10, 2 );
		add_action( 'groups_remove_member', array( $this, 'on_member_leave' ), 10, 2 );
		add_action( 'groups_ban_member', array( $this, 'on_member_leave' ), 10, 2 );
		add_action( 'groups_unban_member', array( $this, 'on_member_join' ), 10, 2 );
		// An accepted invite or membership request adds the member without groups_join_group (user first, then group).
		add_action( 'groups_accept_invite', array( $this, 'on_member_accepted' ), 10, 2 );
		add_action( 'groups_membership_accepted', array( $this, 'on_member_accepted' ), 10, 2 );
		add_action( self::SYNC_HOOK, array( $this, 'sync_group_members' ), 10, 4 );
		add_action( self::PAIRS_HOOK, array( $this, 'backfill_existing_pairs' ), 10, 1 );
		add_action( self::PRIVACY_HOOK, array( $this, 'restore_forum_privacy' ), 10, 1 );
		add_action( 'groups_promote_member', array( $this, 'on_member_promote' ), 10, 3 );
		add_action( 'groups_demote_member', array( $this, 'on_member_demote' ), 10, 2 );

		// Enqueue BP-specific styles on frontend.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );

		// "Back to Group" link on Jetonomy pages when space is linked to a BP group.
		add_action( 'jetonomy_before_content', array( $this, 'render_back_to_group_banner' ) );

		// Show linked group in sidebar About section.
		add_action( 'jetonomy_sidebar_about_after_meta', array( $this, 'render_sidebar_group_link' ) );

		// BP Group nav: Forum tab.
		add_action( 'bp_setup_nav', array( $this, 'register_group_forum_tab' ), 20 );

		// BP Member profile: Forum summary tab.
		add_action( 'bp_setup_nav', array( $this, 'register_profile_forum_tab' ), 20 );

		// Forum settings in group manage screen (Manage > Details).
		add_action( 'groups_custom_group_fields_editable', array( $this, 'render_group_forum_settings' ) );
		add_action( 'groups_group_details_edited', array( $this, 'save_group_forum_settings' ), 10, 1 );

		// Forum settings in group creation wizard (Details step).
		add_action( 'bp_after_group_details_creation_step', array( $this, 'render_group_forum_settings' ) );
		add_action( 'groups_created_group', array( $this, 'save_group_forum_settings_on_create' ), 20, 1 );

		// Register our custom activity type so BP renders it in group streams.
		add_action( 'bp_register_activity_actions', array( $this, 'register_activity_type' ) );

		// Broadcast: new JT topic -> activity item in the paired BP group.
		if ( $this->broadcast_enabled() ) {
			add_action( 'jetonomy_after_create_post', array( $this, 'on_jt_post_created_for_bp' ), 20, 3 );

			// BP strips <br>/<p> from activity content via kses both on save
			// AND on display, so paragraph breaks in our broadcast would
			// collapse when rendered. Whitelist these two tags (no XSS
			// surface) so broadcast rows keep their paragraph shape in the
			// group activity stream.
			add_filter( 'bp_activity_allowed_tags', array( $this, 'filter_broadcast_allowed_tags' ) );
		}

		// Comment bridge: BP activity comment on a broadcast item -> JT reply.
		if ( $this->comment_bridge_enabled() ) {
			add_action( 'bp_activity_comment_posted', array( $this, 'on_bp_activity_comment_posted' ), 20, 3 );
		}

		// Deep-link fix: a broadcast row is owned by the topic author, so BP
		// fires its own "commented on one of your updates" notification whose
		// link resolves to the activity permalink (the feed) — not the forum
		// topic the reader expects. Point that notification at the originating
		// Jetonomy topic instead. Registered unconditionally so existing
		// broadcast activities keep deep-linking correctly even if the
		// broadcast toggle is later turned off. Non-broadcast activities are
		// left untouched by the handler.
		add_filter( 'bp_activity_single_update_reply_notification', array( $this, 'filter_broadcast_reply_notification' ), 20, 5 );
		add_filter( 'bp_activity_single_comment_reply_notification', array( $this, 'filter_broadcast_reply_notification' ), 20, 5 );
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Feature Toggles
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Whether JT topics broadcast to the paired BP group activity stream.
	 * Defaults on.
	 */
	public function broadcast_enabled(): bool {
		return '0' !== (string) get_option( self::OPT_BROADCAST, '1' );
	}

	/**
	 * Whether BP activity comments on broadcast items round-trip as JT
	 * replies. Defaults on.
	 */
	public function comment_bridge_enabled(): bool {
		return '0' !== (string) get_option( self::OPT_COMMENT_BRIDGE, '1' );
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Activity Broadcast  (JT topic → BP group stream)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Register the `jetonomy_topic` activity type with BuddyPress so the
	 * activity stream renders our broadcast rows with a meaningful label
	 * and filters them alongside native BP activity types.
	 */
	public function register_activity_type(): void {
		if ( ! function_exists( 'bp_activity_set_action' ) ) {
			return;
		}
		bp_activity_set_action(
			'groups',
			self::ACTIVITY_TYPE,
			/* translators: %s: singular topic label. */
			sprintf( __( 'New forum %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			array( $this, 'format_activity_action' ),
			/* translators: %s: plural topic label. */
			sprintf( __( 'Forum %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ) ),
			array( 'activity', 'group', 'member', 'member_groups' )
		);
	}

	/**
	 * Render the human-readable action string for a broadcast activity
	 * row. Called by BuddyPress when listing the activity stream.
	 *
	 * @param string $action   Default action string.
	 * @param object $activity BP activity item.
	 * @return string
	 */
	public function format_activity_action( $action, $activity ): string {
		unset( $action );
		$user_link = bp_core_get_userlink( (int) $activity->user_id );

		// Defensive mask: an anonymous post's activity is never created (see
		// on_jt_post_created_for_bp), but if a legacy row or a third-party
		// caller ever produces one, fall back to a non-identifying actor
		// rather than resolving the real user link above.
		$jt_post = Post::find( (int) ( $activity->secondary_item_id ?? 0 ) );
		if ( $jt_post && ! empty( $jt_post->is_anonymous ) ) {
			$user_link = esc_html__( 'Anonymous', 'jetonomy' );
		}

		$group      = groups_get_group( (int) $activity->item_id );
		$group_name = is_object( $group ) && ! empty( $group->name ) ? (string) $group->name : '';
		$group_link = '' !== $group_name
			? '<a href="' . esc_url( self::get_group_url( $group ) ) . '">' . esc_html( $group_name ) . '</a>'
			: '';

		if ( '' === $group_link ) {
			/* translators: 1: user link, 2: singular topic label. */
			return sprintf( esc_html__( '%1$s started a new forum %2$s', 'jetonomy' ), $user_link, esc_html( \Jetonomy\jetonomy_label( 'topic', false, true ) ) );
		}
		/* translators: 1: user link, 2: singular topic label, 3: group link. */
		return sprintf( esc_html__( '%1$s started a new forum %2$s in %3$s', 'jetonomy' ), $user_link, esc_html( \Jetonomy\jetonomy_label( 'topic', false, true ) ), $group_link );
	}

	/**
	 * Broadcast a new Jetonomy topic into the paired BP group's activity
	 * stream. Skips private topics and unpaired spaces. Tags the activity
	 * row with `jetonomy_post_id` meta so the comment bridge can detect
	 * ours and round-trip replies back.
	 *
	 * Signature: do_action('jetonomy_after_create_post', $post_id, $space_id, $request).
	 *
	 * @param int|mixed $post_id  Jetonomy post ID.
	 * @param int|mixed $space_id Jetonomy space ID.
	 * @param mixed     $request  REST request (unused).
	 */
	public function on_jt_post_created_for_bp( $post_id, $space_id, $request ): void {
		unset( $request );
		if ( self::$syncing ) {
			return;
		}
		if ( ! function_exists( 'bp_activity_add' ) || ! bp_is_active( 'activity' ) ) {
			return;
		}

		$post_id  = (int) $post_id;
		$space_id = (int) $space_id;
		if ( $post_id <= 0 || $space_id <= 0 ) {
			return;
		}

		$group_id = self::find_group_by_space( $space_id );
		if ( ! $group_id ) {
			return;
		}

		$post = Post::find( $post_id );
		if ( ! $post || 'publish' !== ( $post->status ?? '' ) ) {
			return;
		}

		// Privacy guard: private topics never broadcast. Group audience
		// can be broader than the private-topic scope.
		if ( ! empty( $post->is_private ) ) {
			return;
		}

		// Anonymous posts are never broadcast to the BP activity stream — a BP
		// activity row's user_id natively drives avatar/permalink/notifications
		// and cannot be masked after the fact. No activity = no leak.
		if ( ! empty( $post->is_anonymous ) ) {
			return;
		}

		$space = Space::find( $space_id );
		$group = groups_get_group( $group_id );
		if ( ! $group ) {
			return;
		}

		$topic_url = $space ? \Jetonomy\route_url( 'post', $space->slug, $post->slug ) : '';

		// Jetonomy stores `content_plain` with block-level breaks already
		// stripped, so paragraphs run together. Re-derive a paragraph-aware
		// excerpt from the raw HTML (same approach as the FC broadcast) by
		// converting block-level tag boundaries to double newlines BEFORE
		// stripping tags.
		$excerpt = '';
		if ( ! empty( $post->content ) ) {
			$html    = (string) $post->content;
			$html    = (string) preg_replace( '#</(p|div|blockquote|li|h[1-6])\s*>\s*<\1[^>]*>#i', "\n\n", $html );
			$html    = (string) preg_replace( '#</(p|div|blockquote|h[1-6])\s*>#i', "\n\n", $html );
			$html    = (string) preg_replace( '#<br\s*/?>#i', "\n", $html );
			$clean   = wp_strip_all_tags( $html );
			$clean   = (string) preg_replace( '/[ \t]+/', ' ', $clean );
			$clean   = (string) preg_replace( "/\n[ \t]+/", "\n", $clean );
			$clean   = (string) preg_replace( "/\n{3,}/", "\n\n", $clean );
			$excerpt = trim( $clean );
		}

		// Build the rendered body with real <p> tags per paragraph plus a
		// discreet attribution line at the end (reads as a byline, not a
		// shouty CTA). The `bp_activity_allowed_tags` filter registered in
		// the constructor keeps <p> + <br> on BP's kses whitelist during
		// both save and display so paragraph shape survives.
		$rendered = '';
		if ( '' !== $excerpt ) {
			$paras = (array) preg_split( '/\n{2,}/', $excerpt );
			foreach ( $paras as $para ) {
				$para = trim( (string) $para );
				if ( '' !== $para ) {
					$rendered .= '<p>' . esc_html( $para ) . '</p>';
				}
			}
		}
		if ( '' !== $topic_url ) {
			// Attribution line: reads as a discreet byline rather than a
			// hard CTA. BP's kses strips `class` / `id` from activity
			// tags, so no custom styling class here. Theme paragraph
			// margins are enough to separate the attribution line from
			// the preceding excerpt.
			$rendered .= '<p>';
			$rendered .= esc_html__( 'Shared from the forum', 'jetonomy' ) . ' &middot; ';
			$rendered .= '<a href="' . esc_url( $topic_url ) . '" rel="noopener">';
			$rendered .= esc_html__( 'View discussion', 'jetonomy' );
			$rendered .= '</a></p>';
		}

		self::$syncing = true;
		$activity_id   = bp_activity_add(
			array(
				'user_id'           => (int) $post->author_id,
				'component'         => 'groups',
				'type'              => self::ACTIVITY_TYPE,
				'item_id'           => $group_id,
				'secondary_item_id' => $post_id,
				'content'           => $rendered,
				'primary_link'      => $topic_url,
				'hide_sitewide'     => ( 'public' !== (string) ( $group->status ?? 'public' ) ),
			)
		);
		if ( $activity_id && function_exists( 'bp_activity_update_meta' ) ) {
			bp_activity_update_meta( (int) $activity_id, self::ACTIVITY_META_POST, $post_id );
		}
		self::$syncing = false;
	}

	/**
	 * Add `<br>` and `<p>` to BuddyPress's activity content allowedtags
	 * map so our broadcast row can keep its paragraph breaks. Only added
	 * for the duration of a single `bp_activity_add` call; removed again
	 * right after so other activities stay on BP's strict default.
	 *
	 * @param array $tags Allowed tags map passed by `bp_activity_allowed_tags`.
	 * @return array
	 */
	public function filter_broadcast_allowed_tags( $tags ): array {
		if ( ! is_array( $tags ) ) {
			$tags = array();
		}
		if ( ! isset( $tags['br'] ) ) {
			$tags['br'] = array();
		}
		if ( ! isset( $tags['p'] ) ) {
			$tags['p'] = array();
		}
		return $tags;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Comment-to-Reply Bridge  (BP comment → JT reply)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Mirror a BP activity comment back to the originating Jetonomy topic
	 * as a reply, but only when the top-level activity was one of our
	 * broadcast rows (identified by `jetonomy_post_id` activity meta).
	 * Native BP activity comments are untouched.
	 *
	 * Signature: do_action('bp_activity_comment_posted', $comment_id, $r, $activity).
	 *
	 * @param int   $comment_id Newly created BP activity comment ID (unused).
	 * @param array $r          Comment args: content, user_id, activity_id, parent_id, skip_notification.
	 * @param mixed $activity   Top-level BP_Activity_Activity being commented on.
	 */
	public function on_bp_activity_comment_posted( $comment_id, $r, $activity ): void {
		unset( $comment_id );
		if ( self::$syncing ) {
			return;
		}
		if ( ! function_exists( 'bp_activity_get_meta' ) ) {
			return;
		}

		$top_activity_id = is_object( $activity ) && isset( $activity->id ) ? (int) $activity->id : 0;
		if ( $top_activity_id <= 0 ) {
			return;
		}

		$jt_post_id = (int) bp_activity_get_meta( $top_activity_id, self::ACTIVITY_META_POST, true );
		if ( $jt_post_id <= 0 ) {
			return;
		}

		$jt_post = Post::find( $jt_post_id );
		if ( ! $jt_post || 'publish' !== ( $jt_post->status ?? '' ) ) {
			return;
		}

		$content = isset( $r['content'] ) ? (string) $r['content'] : '';
		$user_id = isset( $r['user_id'] ) ? (int) $r['user_id'] : 0;
		if ( '' === trim( $content ) || $user_id <= 0 ) {
			return;
		}

		$html  = wp_kses_post( $content );
		$plain = trim( wp_strip_all_tags( $content ) );
		if ( '' === $plain ) {
			return;
		}

		// Same gate, content rules and approval as a reply posted on the topic itself.
		self::$syncing = true;
		\Jetonomy\Permissions\Content_Gate::create_reply( $user_id, $jt_post, $html );
		self::$syncing = false;
	}

	/**
	 * Point BuddyPress's activity-reply notification at the Jetonomy topic.
	 *
	 * When a topic is broadcast to a paired group's activity stream, the
	 * broadcast row is owned by the topic author, so BuddyPress fires its own
	 * "commented on one of your updates" notification whose link resolves to
	 * the activity permalink (the feed) — not the forum topic the reader
	 * expects. For broadcast activities (tagged with ACTIVITY_META_POST) we
	 * rewrite that link to the originating Jetonomy topic. Any other activity
	 * is returned untouched.
	 *
	 * Fires on both the string and array variants of BP's
	 * `bp_activity_single_{update|comment}_reply_notification` filter.
	 *
	 * @param string|array $formatted   BP's formatted notification (HTML anchor or ['text','link']).
	 * @param string       $link        BP's original permalink for the interaction.
	 * @param int          $total_items Number of items being notified about.
	 * @param int          $activity_id Activity ID BP is formatting (a comment for update_reply).
	 * @param int          $user_id     ID of the user who left the comment.
	 * @return string|array The notification with its link rewritten to the topic, or unchanged.
	 */
	public function filter_broadcast_reply_notification( $formatted, $link, $total_items, $activity_id, $user_id ) {
		unset( $total_items, $user_id );

		$topic_url = $this->topic_url_for_activity( (int) $activity_id );
		if ( '' === $topic_url ) {
			return $formatted; // Not one of our broadcast activities.
		}

		if ( is_array( $formatted ) ) {
			$formatted['link'] = $topic_url;
			return $formatted;
		}

		// String format: swap BP's permalink for the topic URL inside the anchor.
		return str_replace( esc_url( (string) $link ), esc_url( $topic_url ), (string) $formatted );
	}

	/**
	 * Resolve the Jetonomy topic URL for a BP activity that belongs to a
	 * broadcast topic, walking up from an activity comment to its root row.
	 *
	 * BP formats update_reply / comment_reply notifications against the
	 * comment activity; the ACTIVITY_META_POST tag lives on the root
	 * broadcast row, so we climb one level when handed a comment.
	 *
	 * @param int $activity_id Activity or activity-comment ID.
	 * @return string Topic URL, or '' when the activity is not a broadcast row.
	 */
	private function topic_url_for_activity( int $activity_id ): string {
		if ( $activity_id <= 0 || ! function_exists( 'bp_activity_get_meta' ) ) {
			return '';
		}

		$activity = new \BP_Activity_Activity( $activity_id );
		$root_id  = ( 'activity_comment' === $activity->type && ! empty( $activity->item_id ) )
			? (int) $activity->item_id
			: $activity_id;

		$post_id = (int) bp_activity_get_meta( $root_id, self::ACTIVITY_META_POST, true );
		if ( $post_id <= 0 ) {
			return '';
		}

		$post = Post::find( $post_id );
		if ( ! $post || 'publish' !== ( $post->status ?? '' ) ) {
			return '';
		}

		$space = Space::find( (int) $post->space_id );
		if ( ! $space ) {
			return '';
		}

		return \Jetonomy\route_url( 'post', $space->slug, $post->slug );
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Assets
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Enqueue BuddyPress integration stylesheet on BP pages.
	 */
	public function enqueue_styles(): void {
		if ( ! is_buddypress() ) {
			return;
		}
		// The token layer is a DEPENDENCY, not an optional extra. buddypress.css
		// consumes `--jt-*` and declares none of them, so without this the whole
		// set resolves to nothing on every BuddyPress page: the member "Forum"
		// tab rendered light inside a dark theme, with body text at 1.12:1
		// against the background. This is the same omission
		// jetonomy_register_token_style()'s docblock was written about after the
		// 1.9.3 space-delete dialog shipped invisible.
		wp_enqueue_style(
			'jetonomy-buddypress',
			JETONOMY_URL . 'assets/css/buddypress.css',
			array( jetonomy_register_token_style() ),
			JETONOMY_VERSION
		);
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Group Lifecycle
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Auto-create a Jetonomy space when a BP group is created.
	 *
	 * BuddyPress fires groups_created_group for every saved creation step and for a REST update too, not only once.
	 *
	 * @param int    $group_id Group ID.
	 * @param object $group    BP_Groups_Group object.
	 */
	public function on_group_created( int $group_id, object $group ): void {
		// Only create a forum space when explicitly requested via the form.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$action = isset( $_POST['jt_bp_forum_action'] )
			? sanitize_text_field( wp_unslash( $_POST['jt_bp_forum_action'] ) )
			: 'none';

		$linked = $this->get_linked_space( $group_id );
		$own    = $linked && self::made_with_group( $linked, $group );
		if ( $linked && ( $own || 'create' !== $action ) ) {
			$this->follow_saved_group( $group_id, $group, $own );
			return;
		}

		if ( 'create' !== $action ) {
			// 'none', 'link_*', or no form data — don't auto-create.
			// The save_group_forum_settings_on_create handler at priority 20 handles linking.
			return;
		}

		// A silenced or banned member gets the group, not a forum space: the
		// same refusal as every other create_space path.
		$creator_id = (int) ( (int) $group->creator_id ?: get_current_user_id() );
		if ( ! self::may_create_space( $creator_id ) ) {
			return;
		}

		// Explicitly requested: create a linked space for the new group.
		$visibility = self::VISIBILITY[ $group->status ?? 'public' ] ?? 'public';

		$space_id = Space::create(
			array(
				'title'       => $group->name ?? '',
				'slug'        => $group->name ?? 'bp-group-' . $group_id,
				'description' => $group->description,
				'visibility'  => $visibility,
				'author_id'   => $creator_id,
			)
		);

		if ( $space_id && ! is_wp_error( $space_id ) ) {
			groups_update_groupmeta( $group_id, self::META_KEY, $space_id );

			// Add group creator as space admin.
			if ( $creator_id ) {
				$result = SpaceMember::add( $space_id, $creator_id, 'admin' );
				if ( is_wp_error( $result ) ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( '[Jetonomy] BP group sync: failed to add creator to space — ' . $result->get_error_message() );
				}
			}
		}
	}

	/**
	 * Whether the linked space was made while this group was being created, not an existing space that was linked.
	 *
	 * The creator's own membership dates from the first step; the group's date_created is reset when step 1 is saved again.
	 *
	 * @param int    $space_id Linked space.
	 * @param object $group    The group.
	 */
	private static function made_with_group( int $space_id, object $group ): bool {
		$space   = Space::find( $space_id );
		$creator = new \BP_Groups_Member( (int) $group->creator_id, (int) $group->id );
		return $space && ! empty( $creator->date_modified )
			&& (int) $space->author_id === (int) $group->creator_id
			&& (string) $space->created_at >= (string) $creator->date_modified;
	}

	/**
	 * Bring the linked space in line after a creation step or a REST update saved the group.
	 *
	 * @param int    $group_id Group ID.
	 * @param object $group    The saved group.
	 * @param bool   $own      The space was made with the group.
	 */
	private function follow_saved_group( int $group_id, object $group, bool $own ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- BuddyPress checked its step nonce; only presence is read.
		$privacy_step = isset( $_POST['group-status'] );
		$details_step = ! $privacy_step && isset( $_POST['jt_bp_forum_action'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$before = $this->status_before[ $group_id ] ?? null;
		unset( $this->status_before[ $group_id ] );

		if ( ! $privacy_step && ! $details_step ) {
			$this->on_group_updated( $group_id, null === $before ? null : (object) array( 'status' => $before ) ); // REST update.
		} elseif ( $own && ( $details_step || Permission_Engine::is_space_admin( get_current_user_id(), (int) $this->get_linked_space( $group_id ) ) ) ) {
			// BuddyPress lets the creator reopen the steps later, demoted or not: only a space admin may open the space.
			// The privacy step decides ('' differs from every status). The details step always saves the group as public,
			// which nobody chose, so there the privacy stays as it is.
			$this->on_group_updated( $group_id, (object) array( 'status' => $privacy_step ? '' : $group->status ) );
		} elseif ( $privacy_step ) {
			$this->on_group_settings_updated( $group_id ); // Status before unknown, so only stricter.
		}
	}

	/**
	 * Unlink space when group is deleted. Space is preserved, just unlinked.
	 *
	 * @param int $group_id Group ID.
	 */
	public function on_group_deleted( int $group_id ): void {
		groups_delete_groupmeta( $group_id, self::META_KEY );
	}

	/**
	 * Sync group name/description changes to the linked space (and its privacy, only when that changed).
	 *
	 * @param int         $group_id  Group ID.
	 * @param object|null $old_group The group before the edit (BuddyPress passes it).
	 */
	public function on_group_updated( int $group_id, $old_group = null ): void {
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		$group = groups_get_group( $group_id );
		if ( ! $group ) {
			return;
		}

		$data = array();
		if ( ! empty( $group->name ) ) {
			$data['title'] = $group->name;
		}
		if ( isset( $group->description ) ) {
			$data['description'] = $group->description;
		}
		$old_status = is_object( $old_group ) ? (string) ( $old_group->status ?? '' ) : null;
		$visibility = $this->visibility_to_apply( $space_id, (string) ( $group->status ?? '' ), $old_status );
		if ( null !== $visibility ) {
			$data['visibility'] = $visibility;
		}

		if ( ! empty( $data ) ) {
			Space::update( $space_id, $data );
		}
	}

	/**
	 * groups_group_before_save: note a linked group's stored status before the settings screen changes it, so
	 * on_group_settings_updated() can tell a privacy change from a save that changed something else.
	 *
	 * @param object $group The group being saved (already carrying the new values).
	 */
	public function remember_group_status( $group ): void {
		$id = (int) ( $group->id ?? 0 );
		if ( $id > 0 && $this->get_linked_space( $id ) ) {
			$stored                     = groups_get_group( $id ); // Read before the save, so still the old row.
			$this->status_before[ $id ] = (string) $stored->status;
		}
	}

	/**
	 * The visibility a group save should give its linked space, or null to leave the space alone.
	 *
	 * A group's privacy reaches the space only when the group's privacy changed: a save of something else (who can
	 * invite, the name) must not undo a space admin making the forum private or hidden. When the old status is not
	 * known, only a stricter status is applied (public < private < hidden).
	 *
	 * @param int         $space_id   Linked space.
	 * @param string      $new_status The group's status now.
	 * @param string|null $old_status Its status before the save, or null when unknown.
	 */
	private function visibility_to_apply( int $space_id, string $new_status, ?string $old_status ): ?string {
		if ( ! isset( self::VISIBILITY[ $new_status ] ) ) {
			return null;
		}
		$want = self::VISIBILITY[ $new_status ];
		if ( null !== $old_status ) {
			return $old_status !== $new_status ? $want : null;
		}
		$rank = array(
			'public'  => 0,
			'private' => 1,
			'hidden'  => 2,
		);
		$now  = (string) ( Space::find( $space_id )->visibility ?? 'public' );
		return $rank[ $want ] > ( $rank[ $now ] ?? 0 ) ? $want : null;
	}

	/**
	 * Keep the linked space's visibility in step with the group's privacy setting.
	 *
	 * @param int $group_id Group ID.
	 */
	public function on_group_settings_updated( int $group_id ): void {
		$space_id = $this->get_linked_space( $group_id );
		$group    = $space_id ? groups_get_group( $group_id ) : null;
		if ( ! $group ) {
			return;
		}
		$old        = $this->status_before[ $group_id ] ?? null;
		$visibility = $this->visibility_to_apply( $space_id, (string) $group->status, $old );
		unset( $this->status_before[ $group_id ] );
		if ( null !== $visibility ) {
			Space::update( $space_id, array( 'visibility' => $visibility ) );
		}
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Member Sync
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Add user to linked space when they join the BP group.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 */
	public function on_member_join( int $group_id, int $user_id ): void {
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		// Joining the group is asking to join the space: an archived or locked
		// space, or a space ban, still says no.
		if ( ! SpaceMember::is_member( $space_id, $user_id ) ) {
			$result = SpaceMember::add_unless_blocked( $space_id, $user_id );
			if ( is_wp_error( $result ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[Jetonomy] BP member join sync: ' . $result->get_error_message() );
			}
		}
	}

	/**
	 * An accepted invite or membership request is a join.
	 *
	 * @param int $user_id  User ID.
	 * @param int $group_id Group ID.
	 */
	public function on_member_accepted( $user_id, $group_id ): void {
		$this->on_member_join( (int) $group_id, (int) $user_id );
	}

	/**
	 * Remove user from linked space when they leave/are removed/banned.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 */
	public function on_member_leave( int $group_id, int $user_id ): void {
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		SpaceMember::remove( $space_id, $user_id );
	}

	/**
	 * Whether a space admin holds that role apart from the group, so a lower group role must not take it.
	 *
	 * Only for groups_promote_member and groups_demote_member: BuddyPress fires both before it saves, so the group role
	 * read here is still the old one.
	 *
	 * @param int $group_id Group ID.
	 * @param int $space_id Linked space.
	 * @param int $user_id  User ID.
	 */
	private static function is_admin_by_appointment( int $group_id, int $space_id, int $user_id ): bool {
		return 'admin' === SpaceMember::get_role( $space_id, $user_id ) && ! groups_is_user_admin( $user_id, $group_id );
	}

	/**
	 * Promote user role in linked space when promoted in BP group.
	 *
	 * @param int    $group_id Group ID.
	 * @param int    $user_id  User ID.
	 * @param string $status   New BP status: 'admin' or 'mod'.
	 */
	public function on_member_promote( int $group_id, int $user_id, string $status ): void {
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		$role_map = array(
			'admin' => 'admin',
			'mod'   => 'moderator',
		);
		$role     = $role_map[ $status ] ?? 'member';

		// Admin to moderator arrives here as a "promotion" and lowers the role.
		if ( 'admin' !== $role && self::is_admin_by_appointment( $group_id, $space_id, $user_id ) ) {
			return;
		}

		// add() never lowers a role, so someone in the space goes through set_role(); for someone who is not,
		// this is a join and the archived/locked/ban gate applies.
		$result = SpaceMember::is_member( $space_id, $user_id )
			? SpaceMember::set_role( $space_id, $user_id, $role )
			: SpaceMember::add_unless_blocked( $space_id, $user_id, $role );
		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[Jetonomy] BP member promote sync: ' . $result->get_error_message() );
		}
	}

	/**
	 * Demote user role in linked space when demoted in BP group.
	 *
	 * A group admin who is the space's owner or last admin loses the role too: group sync revokes (see
	 * SpaceMember::set_role()).
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 */
	public function on_member_demote( int $group_id, int $user_id ): void {
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		if ( self::is_admin_by_appointment( $group_id, $space_id, $user_id ) ) {
			return;
		}

		$result = SpaceMember::is_member( $space_id, $user_id )
			? SpaceMember::set_role( $space_id, $user_id, 'member' )
			: SpaceMember::add_unless_blocked( $space_id, $user_id );
		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[Jetonomy] BP member demote sync: ' . $result->get_error_message() );
		}
	}

	/*
	 * ══════════════════════════════════════════════
	 *  BP Group: Forum Tab
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Register a "Forum" sub-nav inside BP Group pages.
	 */
	public function register_group_forum_tab(): void {
		if ( ! bp_is_active( 'groups' ) || ! bp_is_group() ) {
			return;
		}

		$group_id = bp_get_current_group_id();
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		bp_core_new_subnav_item(
			array(
				'name'            => __( 'Forum', 'jetonomy' ),
				'slug'            => 'forum',
				'parent_slug'     => bp_get_current_group_slug(),
				'parent_url'      => self::get_group_url( groups_get_current_group() ),
				'position'        => 30,
				'screen_function' => array( $this, 'group_forum_screen' ),
				'user_has_access' => true,
			),
			'groups'
		);
	}

	/**
	 * Screen callback for the group Forum tab.
	 */
	public function group_forum_screen(): void {
		add_action( 'bp_template_content', array( $this, 'group_forum_content' ) );
		bp_core_load_template( array( 'groups/single/plugins' ) );
	}

	/**
	 * Render the forum topics list inside the BP group.
	 */
	public function group_forum_content(): void {
		$group_id = bp_get_current_group_id();
		$space_id = $this->get_linked_space( $group_id );
		if ( ! $space_id ) {
			return;
		}

		$space = Space::find( $space_id );
		if ( ! $space ) {
			return;
		}

		// The group tab is not a way around the space's own read rule.
		if ( ! Space::readable_by_viewer( $space, (int) get_current_user_id() ) ) {
			echo '<p class="jt-bp-empty">' . esc_html__( 'This forum is private.', 'jetonomy' ) . '</p>';
			return;
		}

		// Visibility-aware listing so BuddyPress activity-stream widgets don't
		// surface private topics to non-author, non-privileged viewers
		// Uses the same gate as the space template.
		$bp_user_id       = get_current_user_id();
		$bp_is_privileged = $bp_user_id
			&& ( user_can( $bp_user_id, 'manage_options' )
				|| \Jetonomy\Permissions\Permission_Engine::is_space_privileged( $bp_user_id, $space_id ) );
		$posts            = Post::list_by_space_visible( $space_id, (int) $bp_user_id, (bool) $bp_is_privileged, 'latest', 20 );
		$space_url        = \Jetonomy\route_url( 'space', $space->slug );
		$new_post_url     = \Jetonomy\route_url( 'new-post', $space->slug );
		$post_count       = count( $posts );

		echo '<div class="jt-bp-forum">';

		// Header + action bar.
		echo '<div class="jt-bp-forum-head">';
		echo '<strong>' . esc_html( $space->title ) . '</strong>';
		if ( is_user_logged_in() ) {
			/* translators: %s: the compose action for this space type, e.g. "Ask a Question". */
			$jt_cta = sprintf( __( '+ %s', 'jetonomy' ), \Jetonomy\compose_label( (string) ( $space->type ?? '' ) ) );
			echo ' <a href="' . esc_url( $new_post_url ) . '" class="button bp-primary-action">' . esc_html( $jt_cta ) . '</a>';
		}
		echo '</div>';

		if ( empty( $posts ) ) {
			echo '<p class="jt-bp-empty">' . esc_html( sprintf( /* translators: %s: plural topic label. */ __( 'No %s yet. Start a discussion!', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) . '</p>';
		} else {
			// Users and profiles for every byline in one query each, not one per row.
			$jt_author_ids = array_map( static fn( $p ) => (int) $p->author_id, $posts );
			cache_users( $jt_author_ids );
			\Jetonomy\Models\UserProfile::prime( $jt_author_ids );

			echo '<ul class="jt-bp-recent">';
			foreach ( $posts as $post ) {
				$post_url   = \Jetonomy\route_url( 'post', $space->slug, $post->slug );
				$jt_display = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
				$time_ago   = human_time_diff( strtotime( $post->last_reply_at ?? $post->created_at ), time() );
				$replies    = (int) $post->reply_count;

				echo '<li>';
				echo '<div class="jt-bp-topic-row">';
				echo '<a href="' . esc_url( $post_url ) . '">' . esc_html( $post->title ) . '</a>';
				if ( $replies > 0 ) {
					echo ' <span class="jt-bp-space-tag">' . esc_html( \Jetonomy\count_label( (int) $replies, 'reply' ) ) . '</span>';
				}
				echo '</div>';
				echo '<div class="jt-bp-topic-meta">';
				echo '<span>' . esc_html( '' !== $jt_display['name'] ? $jt_display['name'] : __( 'Anonymous', 'jetonomy' ) ) . '</span>';
				// translators: %s: human-readable time difference.
				echo ' <span class="jt-bp-time">' . esc_html( sprintf( __( '%s ago', 'jetonomy' ), $time_ago ) ) . '</span>';
				echo '</div>';
				echo '</li>';
			}
			echo '</ul>';

			echo '<p class="jt-bp-view-all"><a href="' . esc_url( $space_url ) . '">' . esc_html( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'View %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) . ' &rarr;</a></p>';
		}

		echo '</div>';
	}

	/*
	 * ══════════════════════════════════════════════
	 *  BP Member Profile: Forum Summary Tab
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Register the "Forum" nav item with sub-tabs on BP member profiles.
	 */
	public function register_profile_forum_tab(): void {
		if ( ! bp_is_active( 'groups' ) ) {
			return;
		}

		$user    = bp_is_my_profile() ? wp_get_current_user() : get_userdata( bp_displayed_user_id() );
		$bp_url  = $user ? self::get_member_url( $user->ID ) : '';
		$jt_base = \Jetonomy\base_url();
		$jt_url  = $user ? \Jetonomy\get_profile_url( (int) $user->ID ) : $jt_base;

		bp_core_new_nav_item(
			array(
				'name'                    => __( 'Forum', 'jetonomy' ),
				'slug'                    => 'forum',
				'position'                => 80,
				'screen_function'         => array( $this, 'profile_posts_screen' ),
				'show_for_displayed_user' => true,
				'default_subnav_slug'     => 'posts',
			)
		);

		// Sub-tab: Posts (default).
		bp_core_new_subnav_item(
			array(
				'name'            => \Jetonomy\jetonomy_label( 'topic', true ),
				'slug'            => 'posts',
				'parent_slug'     => 'forum',
				'parent_url'      => $bp_url . 'forum/',
				'position'        => 10,
				'screen_function' => array( $this, 'profile_posts_screen' ),
			)
		);

		// Sub-tab: Replies.
		bp_core_new_subnav_item(
			array(
				'name'            => \Jetonomy\jetonomy_label( 'reply', true ),
				'slug'            => 'replies',
				'parent_slug'     => 'forum',
				'parent_url'      => $bp_url . 'forum/',
				'position'        => 20,
				'screen_function' => array( $this, 'profile_replies_screen' ),
			)
		);

		// Sub-tab: Bookmarks (own profile only).
		if ( bp_is_my_profile() ) {
			bp_core_new_subnav_item(
				array(
					'name'            => __( 'Bookmarks', 'jetonomy' ),
					'slug'            => 'bookmarks',
					'parent_slug'     => 'forum',
					'parent_url'      => $bp_url . 'forum/',
					'position'        => 30,
					'screen_function' => array( $this, 'profile_bookmarks_screen' ),
					'user_has_access' => bp_is_my_profile(),
				)
			);
		}
	}

	/* Screen callbacks */

	public function profile_posts_screen(): void {
		add_action( 'bp_template_content', array( $this, 'render_profile_posts' ) );
		bp_core_load_template( array( 'members/single/plugins' ) );
	}

	public function profile_replies_screen(): void {
		add_action( 'bp_template_content', array( $this, 'render_profile_replies' ) );
		bp_core_load_template( array( 'members/single/plugins' ) );
	}

	public function profile_bookmarks_screen(): void {
		add_action( 'bp_template_content', array( $this, 'render_profile_bookmarks' ) );
		bp_core_load_template( array( 'members/single/plugins' ) );
	}

	/* ── Profile Sub-Tab: Posts ── */

	public function render_profile_posts(): void {
		$user_id = bp_displayed_user_id();
		$this->render_profile_stats( $user_id );

		$posts = Post::list_by_author( $user_id, 10 );

		// Own-profile leak guard: a "Posts" tab on the AUTHOR's own profile
		// would otherwise deanonymize their anonymous topics by correlating
		// them to this identity, defeating the anonymity that the space/
		// activity views already mask. Anonymous rows are never listed here.
		$posts = array_values( array_filter( $posts, static fn( $post ) => empty( $post->is_anonymous ) ) );

		if ( ! empty( $posts ) ) {
			echo '<ul class="jt-bp-recent">';
			foreach ( $posts as $post ) {
				$space    = Space::find( (int) $post->space_id );
				$post_url = \Jetonomy\route_url( 'post', ( $space ? $space->slug : '' ), $post->slug );
				$time_ago = human_time_diff( strtotime( $post->created_at ), time() );
				echo '<li>';
				echo '<a href="' . esc_url( $post_url ) . '">' . esc_html( $post->title ) . '</a>';
				if ( $space ) {
					echo ' <span class="jt-bp-space-tag">' . esc_html( $space->title ) . '</span>';
				}
				// translators: %s: human-readable time difference.
				echo ' <span class="jt-bp-time">' . esc_html( sprintf( __( '%s ago', 'jetonomy' ), $time_ago ) ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p class="jt-bp-empty">' . esc_html( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'No forum %s yet.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) . '</p>';
		}

		$this->render_profile_link( $user_id );
	}

	/* ── Profile Sub-Tab: Replies ── */

	public function render_profile_replies(): void {
		$user_id = bp_displayed_user_id();
		$this->render_profile_stats( $user_id );

		// Same gate as the community profile: space access, private topics,
		// blocked authors, no anonymous replies, private replies as a label.
		$replies = \Jetonomy\Models\Reply::list_by_user( (int) $user_id, 10 );

		if ( ! empty( $replies ) ) {
			echo '<ul class="jt-bp-recent">';
			foreach ( $replies as $reply ) {
				$post_url = \Jetonomy\route_url( 'post', $reply->space_slug, $reply->post_slug );
				$time_ago = human_time_diff( strtotime( $reply->created_at ), time() );
				$snippet  = ! empty( $reply->is_private_hidden )
					? sprintf( /* translators: %s: a singular label, lowercase (space, group or reply). */ __( 'Private %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) )
					: wp_trim_words( $reply->content_plain, 15, '...' );
				echo '<li>';
				echo '<a href="' . esc_url( $post_url ) . '">' . esc_html( $snippet ) . '</a>';
				echo ' <span class="jt-bp-space-tag">' . esc_html( $reply->post_title ) . '</span>';
				// translators: %s: human-readable time difference.
				echo ' <span class="jt-bp-time">' . esc_html( sprintf( __( '%s ago', 'jetonomy' ), $time_ago ) ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p class="jt-bp-empty">' . esc_html( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'No forum %s yet.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ) ) . '</p>';
		}

		$this->render_profile_link( $user_id );
	}

	/* ── Profile Sub-Tab: Bookmarks ── */

	public function render_profile_bookmarks(): void {
		$user_id = bp_displayed_user_id();
		$this->render_profile_stats( $user_id );

		$bookmarks = \Jetonomy\Models\Bookmark::list_by_user( $user_id, 10 );

		if ( ! empty( $bookmarks ) ) {
			echo '<ul class="jt-bp-recent">';
			foreach ( $bookmarks as $post ) {
				$space    = Space::find( (int) $post->space_id );
				$post_url = \Jetonomy\route_url( 'post', ( $space ? $space->slug : '' ), $post->slug );
				$time_ago = human_time_diff( strtotime( $post->bookmarked_at ?? $post->created_at ), time() );
				echo '<li>';
				echo '<a href="' . esc_url( $post_url ) . '">' . esc_html( $post->title ) . '</a>';
				if ( $space ) {
					echo ' <span class="jt-bp-space-tag">' . esc_html( $space->title ) . '</span>';
				}
				// translators: %s: human-readable time difference.
				echo ' <span class="jt-bp-time">' . esc_html( sprintf( __( '%s ago', 'jetonomy' ), $time_ago ) ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p class="jt-bp-empty">' . esc_html( sprintf( /* translators: %s: plural topic label. */ __( 'No bookmarked %s yet.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) . '</p>';
		}

		$this->render_profile_link( $user_id );
	}

	/* ── Profile Shared Helpers ── */

	private function render_profile_stats( int $user_id ): void {
		$profile     = UserProfile::find_public( $user_id );
		$post_count  = $profile ? (int) $profile->post_count : 0;
		$reply_count = $profile ? (int) $profile->reply_count : 0;
		$reputation  = $profile ? (int) $profile->reputation : 0;
		$trust_level = $profile ? (int) $profile->trust_level : 0;

		echo '<div class="jt-bp-stats">';
		echo '<div class="jt-bp-stat"><strong>' . esc_html( (string) $post_count ) . '</strong> ' . esc_html( \Jetonomy\jetonomy_label( 'topic', true ) ) . '</div>';
		echo '<div class="jt-bp-stat"><strong>' . esc_html( (string) $reply_count ) . '</strong> ' . esc_html( \Jetonomy\jetonomy_label( 'reply', true ) ) . '</div>';
		echo '<div class="jt-bp-stat"><strong>' . esc_html( (string) $reputation ) . '</strong> ' . esc_html__( 'Reputation', 'jetonomy' ) . '</div>';
		echo '<div class="jt-bp-stat"><strong>' . esc_html__( 'Level', 'jetonomy' ) . ' ' . esc_html( (string) $trust_level ) . '</strong> ' . esc_html__( 'Trust', 'jetonomy' ) . '</div>';
		echo '</div>';
	}

	private function render_profile_link( int $user_id ): void {
		$user   = get_userdata( $user_id );
		$base   = \Jetonomy\base_url();
		$jt_url = $user ? \Jetonomy\get_profile_url( (int) $user->ID ) : $base;

		echo '<p class="jt-bp-profile-link"><a href="' . esc_url( $jt_url ) . '" class="button">' . esc_html__( 'View Full Forum Profile', 'jetonomy' ) . ' &rarr;</a></p>';
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Group Create/Manage — Forum Settings
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Render forum settings in group creation wizard and group manage screen.
	 *
	 * Fires via groups_custom_group_fields_editable (creation step + manage > details).
	 */
	public function render_group_forum_settings(): void {
		$group_id       = bp_get_current_group_id();
		$linked_space   = $group_id ? $this->get_linked_space( $group_id ) : null;
		$existing_space = $linked_space ? Space::find( $linked_space ) : null;

		// Get unlinked spaces that the current user owns or moderates.
		global $wpdb;
		$bp      = buddypress();
		$user_id = get_current_user_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- BuddyPress's own group meta table.
		$linked_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$bp->groups->table_name_groupmeta} WHERE meta_key = %s AND meta_value != ''",
				self::META_KEY
			)
		);
		// Site admins may link any space; anyone else, the spaces they run.
		$available_spaces = \Jetonomy\Models\Space::list_linkable( (array) $linked_ids, current_user_can( 'manage_options' ) ? 0 : (int) $user_id );

		// Re-include the currently linked space so it shows as selected.
		if ( $existing_space && ! in_array( (int) $existing_space->id, array_column( $available_spaces, 'id' ), true ) ) {
			array_unshift( $available_spaces, $existing_space );
		}
		?>
		<div class="jt-bp-forum-settings">
			<h4><?php esc_html_e( 'Discussion Forum', 'jetonomy' ); ?></h4>
			<p class="description">
				<?php
				// jt-terms-ok: BuddyPress group members, BuddyPress's own vocabulary.
				esc_html_e( 'Add a discussion forum to this group. Members will be synced automatically.', 'jetonomy' );
				?>
			</p>

			<label for="jt-bp-forum-action">
				<?php esc_html_e( 'Discussion Forum', 'jetonomy' ); ?>
			</label>
			<select name="jt_bp_forum_action" id="jt-bp-forum-action">
				<option value="none" <?php selected( ! $linked_space ); ?>><?php esc_html_e( 'No forum', 'jetonomy' ); ?></option>
				<?php if ( self::may_create_space( (int) $user_id ) ) : ?>
					<option value="create"><?php esc_html_e( 'Create new discussion forum', 'jetonomy' ); ?></option>
				<?php endif; ?>
				<?php if ( ! empty( $available_spaces ) ) : ?>
					<optgroup label="<?php esc_attr_e( 'Link existing forum', 'jetonomy' ); ?>">
						<?php foreach ( $available_spaces as $space ) : ?>
							<option value="link_<?php echo absint( $space->id ); ?>" <?php selected( $linked_space, (int) $space->id ); ?>>
								<?php echo esc_html( $space->title ); ?>
							</option>
						<?php endforeach; ?>
					</optgroup>
				<?php endif; ?>
			</select>
		</div>
		<?php
	}

	/**
	 * Save forum settings when group details are edited (manage screen).
	 *
	 * @param int $group_id Group ID.
	 */
	public function save_group_forum_settings( int $group_id ): void {
		if ( ! isset( $_POST['jt_bp_forum_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- BP handles nonce
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['jt_bp_forum_action'] ) );
		$this->process_forum_action( $group_id, $action );
	}

	/**
	 * Save forum settings during group creation (after group is saved).
	 *
	 * @param int $group_id Group ID.
	 */
	public function save_group_forum_settings_on_create( int $group_id ): void {
		if ( ! isset( $_POST['jt_bp_forum_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- BP handles nonce
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['jt_bp_forum_action'] ) );

		// During creation, if action is "create", the on_group_created handler
		// at priority 10 already created a space. Only handle "link" and "none".
		if ( 'create' === $action ) {
			return; // Already handled by on_group_created at priority 10.
		}

		$this->process_forum_action( $group_id, $action );
	}

	/**
	 * Process forum link/unlink/create action for a group.
	 *
	 * @param int    $group_id Group ID.
	 * @param string $action   'none', 'create', or 'link_{space_id}'.
	 */
	private function process_forum_action( int $group_id, string $action ): void {
		$current_space = $this->get_linked_space( $group_id );

		if ( 'none' === $action ) {
			if ( $current_space ) {
				self::unlink_group( $group_id );
			}
			return;
		}

		if ( 'create' === $action ) {
			if ( ! self::may_create_space( get_current_user_id() ) ) {
				return;
			}
			// Unlink old space first.
			if ( $current_space ) {
				self::unlink_group( $group_id );
			}

			$group    = groups_get_group( $group_id );
			$space_id = Space::create(
				array(
					'title'       => $group->name ?? __( 'Group Forum', 'jetonomy' ),
					'slug'        => ( $group->name ?? 'group' ) . '-forum',
					'description' => $group->description,
					'visibility'  => self::VISIBILITY[ $group->status ] ?? 'public',
					'author_id'   => (int) $group->creator_id ?: get_current_user_id(),
				)
			);

			if ( $space_id && ! is_wp_error( $space_id ) ) {
				self::link_group_to_space( $group_id, $space_id );
				$creator = (int) ( (int) $group->creator_id ?: get_current_user_id() );
				if ( $creator ) {
					$add_res = SpaceMember::add( $space_id, $creator, 'admin' );
					if ( is_wp_error( $add_res ) ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
						error_log( '[Jetonomy] BP group link: failed to add creator — ' . $add_res->get_error_message() );
					}
				}
			}
			return;
		}

		// Link existing space: action = "link_{space_id}".
		if ( 0 === strpos( $action, 'link_' ) ) {
			$target_space = absint( substr( $action, 5 ) );
			// Only a space the member is admin of, the same rule as the dropdown (list_linkable): the posted value is not
			// trusted, and a moderator may not link, since the group's admins then become space admins.
			if ( $target_space && $target_space !== $current_space && Space::find( $target_space )
				&& Permission_Engine::is_space_admin( get_current_user_id(), $target_space ) ) {
				// Prevent linking a space already linked to another group.
				$already_linked = self::find_group_by_space( $target_space );
				if ( $already_linked && $already_linked !== $group_id ) {
					return;
				}
				if ( $current_space && $current_space !== $target_space ) {
					self::unlink_group( $group_id );
				}
				self::link_group_to_space( $group_id, $target_space );
			}
		}
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Sidebar — Linked Group
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Show the linked BP group in the sidebar About card.
	 *
	 * @param object $space The current space object.
	 */
	public function render_sidebar_group_link( $space ): void {
		if ( ! isset( $space->id ) ) {
			return;
		}

		$group_id = self::find_group_by_space( (int) $space->id );
		if ( ! $group_id ) {
			return;
		}

		$group = groups_get_group( $group_id );
		if ( ! $group || empty( $group->name ) ) {
			return;
		}

		$group_url = self::get_group_url( $group );
		?>
		<div class="jt-sidebar-meta" style="margin-top: 8px;">
			<a href="<?php echo esc_url( $group_url ); ?>" class="jt-tag" style="text-decoration: none;">
				<?php echo esc_html( $group->name ); ?> &rarr;
			</a>
		</div>
		<?php
	}

	/*
	 * ══════════════════════════════════════════════
	 *  "Back to Group" Banner
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Show a "Back to Group" banner on Jetonomy pages when the space is linked to a BP group.
	 *
	 * @param array $data Template data with 'slug' key for the current space.
	 */
	public function render_back_to_group_banner( $data = array() ): void {
		$slug = $data['slug'] ?? '';
		if ( ! $slug ) {
			return;
		}

		$space = Space::find_by_slug( $slug );
		if ( ! $space ) {
			return;
		}

		$group_id = self::find_group_by_space( (int) $space->id );
		if ( ! $group_id ) {
			return;
		}

		$group = groups_get_group( $group_id );
		if ( ! $group || empty( $group->name ) ) {
			return;
		}

		$group_url = self::get_group_url( $group );
		?>
		<div class="jt-bp-back-banner">
			<a href="<?php echo esc_url( $group_url ); ?>">
				&larr; <?php echo esc_html( $group->name ); ?>
			</a>
		</div>
		<?php
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Helpers
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Get the linked Jetonomy space ID for a BP group.
	 *
	 * @param int $group_id BP Group ID.
	 * @return int|null Space ID or null if not linked.
	 */
	public function get_linked_space( int $group_id ): ?int {
		$space_id = groups_get_groupmeta( $group_id, self::META_KEY, true );
		return $space_id ? (int) $space_id : null;
	}

	/**
	 * Manually link a BP group to a Jetonomy space.
	 *
	 * @param int $group_id BP Group ID.
	 * @param int $space_id Jetonomy Space ID.
	 */
	public static function link_group_to_space( int $group_id, int $space_id ): void {
		// Re-saving an unchanged link (every space save sends it) must not re-run the backfill: it would add back
		// members who left the space but stayed in the group.
		if ( (int) groups_get_groupmeta( $group_id, self::META_KEY, true ) === $space_id ) {
			return;
		}
		groups_update_groupmeta( $group_id, self::META_KEY, $space_id );
		Queue::async_once( self::SYNC_HOOK, array( $group_id, $space_id, 1 ) );
	}

	/**
	 * Add one page of a linked group's members to its space, then queue the next page.
	 *
	 * Add-only: a member already in the space keeps their role, and bans, archived and
	 * locked spaces still refuse (add_unless_blocked). Group admins become space admins,
	 * group moderators space moderators.
	 *
	 * @param int  $group_id    BP Group ID.
	 * @param int  $space_id    Space the group was linked to when the job was queued.
	 * @param int  $page        1-based page of group members.
	 * @param bool $from_update Queued by the 2.2.2 update, not by someone linking the group: people who left the space
	 *                          stay out, and the joins are quiet (no webhook, no customer tag).
	 */
	public function sync_group_members( $group_id, $space_id, $page = 1, $from_update = false ): void {
		$group_id = (int) $group_id;
		$space_id = (int) $space_id;
		$page     = max( 1, (int) $page );
		if ( $this->get_linked_space( $group_id ) !== $space_id ) {
			return; // Unlinked or relinked since it was queued.
		}

		$result  = groups_get_group_members(
			array(
				'group_id'            => $group_id,
				'per_page'            => self::SYNC_PAGE,
				'page'                => $page,
				'exclude_admins_mods' => false,
				'exclude_banned'      => true,
				// Oldest first, so members joining during the run land on later pages instead of shifting this one.
				// shortcut: a member who leaves during the run (minutes) shifts later pages by one, so one member can be
				// missed; BuddyPress pages by number only, move to a keyset query if that ever matters.
				'type'                => 'first_joined',
			)
		);
		$members = array_values( (array) ( $result['members'] ?? array() ) );
		// Queue the next page first, so a join listener that fails on one member cannot end the whole backfill.
		if ( count( $members ) === self::SYNC_PAGE ) {
			Queue::async( self::SYNC_HOOK, $from_update ? array( $group_id, $space_id, $page + 1, true ) : array( $group_id, $space_id, $page + 1 ) );
		}
		$ids  = array_map( static fn( $m ) => (int) ( $m->ID ?? $m->id ?? 0 ), $members );
		$skip = array_flip( SpaceMember::members_among( $space_id, $ids ) );
		if ( $from_update ) {
			// Joined once and not a member now: they left, or were removed.
			// shortcut: joins are kept as long as the activity log is (90 days by default), so an older leaver is not
			// recognised; record leaves if that ever matters.
			$skip += array_flip( ActivityLog::users_among( $ids, 'joined_space', 'space', $space_id ) );
			add_filter( 'jetonomy_quiet_space_join', '__return_true' );
		}
		$failed = 0;
		try {
			foreach ( $members as $i => $member ) {
				if ( $ids[ $i ] <= 0 || isset( $skip[ $ids[ $i ] ] ) ) {
					continue;
				}
				$role = ! empty( $member->is_admin ) ? 'admin' : ( ! empty( $member->is_mod ) ? 'moderator' : 'member' );
				if ( is_wp_error( SpaceMember::add_unless_blocked( $space_id, $ids[ $i ], $role ) ) ) {
					++$failed;
				}
			}
		} finally {
			if ( $from_update ) {
				remove_filter( 'jetonomy_quiet_space_join', '__return_true' );
			}
		}
		if ( $failed ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( "[Jetonomy] BP member backfill: {$failed} of group {$group_id}'s members could not join space {$space_id} (banned, or the space is closed)." );
		}
	}

	/**
	 * Queue the member backfill for the next page of paired groups, then the page after.
	 *
	 * @param int $after Last group id handled (0 to start).
	 */
	public function backfill_existing_pairs( $after = 0 ): void {
		$rows = \Jetonomy\BP_Pairs_Backfill::page( self::META_KEY, (int) $after, self::PAIRS_PAGE );
		foreach ( $rows as $row ) {
			Queue::async_once( self::SYNC_HOOK, array( (int) $row->group_id, (int) $row->meta_value, 1, true ) );
		}
		$last = end( $rows );
		if ( $last && count( $rows ) === self::PAIRS_PAGE ) {
			Queue::async( self::PAIRS_HOOK, array( (int) $last->group_id ) );
		}
	}

	/**
	 * Give a forum that was created with its group, and stayed public when the group became private or hidden, the
	 * group's privacy. An existing space linked to a group later keeps what its admin chose.
	 *
	 * @param int $after Last group id handled (0 to start).
	 */
	public function restore_forum_privacy( $after = 0 ): void {
		$rows = \Jetonomy\BP_Pairs_Backfill::page( self::META_KEY, (int) $after, self::PAIRS_PAGE );
		$last = end( $rows );
		if ( $last && count( $rows ) === self::PAIRS_PAGE ) {
			Queue::async( self::PRIVACY_HOOK, array( (int) $last->group_id ) ); // First, so one failing space cannot end the walk.
		}
		foreach ( $rows as $row ) {
			$space_id = (int) $row->meta_value;
			$group    = groups_get_group( (int) $row->group_id );
			$status   = (string) $group->status;
			if ( in_array( $status, array( 'private', 'hidden' ), true )
				&& 'public' === (string) ( Space::find( $space_id )->visibility ?? '' )
				&& self::made_with_group( $space_id, $group ) ) {
				Space::update( $space_id, array( 'visibility' => self::VISIBILITY[ $status ] ) );
			}
		}
	}

	/**
	 * Whether a member may get a new forum space from a group screen: the site's
	 * "Who can create spaces" setting, and no silence or ban.
	 *
	 * @param int $user_id User ID.
	 */
	private static function may_create_space( int $user_id ): bool {
		return Capabilities::can_create_space_frontend( $user_id )
			&& null === Permission_Engine::restriction_error( $user_id, 'create_space' );
	}

	/**
	 * Unlink a BP group from its Jetonomy space.
	 *
	 * @param int $group_id BP Group ID.
	 */
	public static function unlink_group( int $group_id ): void {
		groups_delete_groupmeta( $group_id, self::META_KEY );
	}

	/**
	 * Find the BP group linked to a given space ID.
	 *
	 * @param int $space_id Jetonomy Space ID.
	 * @return int|null BP Group ID or null.
	 */
	public static function find_group_by_space( int $space_id ): ?int {
		global $wpdb;

		$bp = buddypress();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$group_id = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT group_id FROM {$bp->groups->table_name_groupmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				self::META_KEY,
				(string) $space_id
			)
		);

		return $group_id ? (int) $group_id : null;
	}

	/**
	 * The Integrations tab's BuddyPress toggles as an abilities settings group.
	 *
	 * @since 2.2.2
	 *
	 * @param array<string, array<string, mixed>> $groups Group id => group.
	 * @return array<string, array<string, mixed>>
	 */
	public function ability_settings_group( $groups ): array {
		$groups               = (array) $groups;
		$groups['buddypress'] = array(
			'label'  => __( 'BuddyPress', 'jetonomy' ),
			'where'  => admin_url( 'admin.php?page=jetonomy-settings&tab=integrations' ),
			'fields' => array(
				'broadcast'      => array(
					'type'        => 'boolean',
					/* translators: %s: topic label, lowercase. */
					'description' => sprintf( __( 'Share each %s started here in the paired group\'s activity stream.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
				),
				'comment_bridge' => array(
					'type'        => 'boolean',
					/* translators: 1: reply label, lowercase. 2: topic label, lowercase. */
					'description' => sprintf( __( 'A comment on that activity becomes a %1$s on the %2$s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
				),
			),
			'read'   => static fn(): array => array(
				'broadcast'      => '0' !== (string) get_option( self::OPT_BROADCAST, '1' ),
				'comment_bridge' => '0' !== (string) get_option( self::OPT_COMMENT_BRIDGE, '1' ),
			),
			'write'  => static function ( array $patch, bool $dry_run ): array {
				$options = array(
					'broadcast'      => self::OPT_BROADCAST,
					'comment_bridge' => self::OPT_COMMENT_BRIDGE,
				);
				$saved   = array();
				foreach ( array_intersect_key( $patch, $options ) as $field => $value ) {
					$saved[ $field ] = (bool) $value;
					if ( ! $dry_run ) {
						update_option( $options[ $field ], $value ? '1' : '0' );
					}
				}
				return array( 'saved' => $saved );
			},
		);
		return $groups;
	}
}
