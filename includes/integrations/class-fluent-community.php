<?php
/**
 * FluentCommunity integration.
 *
 * Navigational + add-only sync bridge between Jetonomy and FluentCommunity
 * (FC) so both plugins feel like one product when installed together.
 *
 * Design notes:
 * - Loads only when FluentCommunity is active (class_exists gate).
 * - Keys everything on user_id. FC `xprofile.username` and WP `user_login`
 *   can diverge (e.g. this dev site has `admin` vs `admin2`) so username
 *   is never used as a join key.
 * - Member sync is add-only. Joins propagate both ways; leaves do NOT.
 *   This avoids the "leave one side, silently lose the other" footgun.
 *   Members must leave each side explicitly.
 * - Loop prevention: a static $syncing flag is set while we cross-call
 *   the other plugin's join API, so the join hook on that side sees it
 *   and no-ops.
 * - Activity broadcast is one-way: new Jetonomy topics post an
 *   announcement feed item in the paired FC space. FC feeds do NOT
 *   auto-create Jetonomy topics (too invasive; JT topics have structured
 *   metadata FC feed posts don't carry).
 * - Writes to FC tables happen only through FC's own `Helper::addToSpace`
 *   helper and the public `Feed` model, not direct SQL. Deactivating FC
 *   leaves Jetonomy untouched.
 * - Stale pair handling: at render time and at sync time, if either side
 *   of a pair no longer resolves, the action silently skips. No admin
 *   cleanup required.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Integrations;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Space;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Bookmark;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;

/**
 * FluentCommunity integration.
 */
class Fluent_Community {

	/**
	 * Option key storing the FC space ID -> Jetonomy space ID map.
	 */
	const OPT_PAIRS = 'jetonomy_fc_space_pairs';

	/**
	 * Option key storing the tab label used on both sides.
	 */
	const OPT_LABEL = 'jetonomy_fc_tab_label';

	/**
	 * Option key: enable member sync on join events (both directions).
	 * Values: '1' (on, default), '0' (off).
	 */
	const OPT_SYNC_MEMBERS = 'jetonomy_fc_sync_members';

	/**
	 * Option key: broadcast new Jetonomy topics to the paired FC space feed.
	 * Values: '1' (on, default), '0' (off).
	 */
	const OPT_BROADCAST = 'jetonomy_fc_broadcast';

	/**
	 * Loop-prevention flag set while we cross-call the other plugin's
	 * join API so the reciprocal hook no-ops on the return trip.
	 *
	 * @var bool
	 */
	private static bool $syncing = false;

	/**
	 * Runtime cache of the pair map, keyed by FC space ID (int).
	 *
	 * @var array<int,int>|null
	 */
	private ?array $pair_map = null;

	public function __construct() {
		// Stylesheet: loads on both JT template pages and FC portal pages so
		// every render surface (back banner, sidebar card, profile block) is
		// styled by a single token-based stylesheet, not inline attributes.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );

		// Avatar: use FC's xprofile avatar everywhere if set.
		add_filter( 'get_avatar_url', array( $this, 'filter_avatar_url' ), 20, 2 );

		// Admin settings tab (sidebar link + body), plus its save handler.
		add_action( 'jetonomy_admin_settings_tabs', array( $this, 'register_settings_tab' ) );
		add_action( 'jetonomy_admin_settings_tab_content', array( $this, 'render_settings_tab' ) );
		add_action( 'admin_post_jetonomy_fc_save', array( $this, 'handle_settings_save' ) );
		add_filter( 'jetonomy_ability_settings_groups', array( $this, 'ability_settings_group' ) );
		add_filter( 'jetonomy_abilities_rest_table', array( $this, 'backfill_ability_row' ) );

		// FC space header: append a tab linking to the paired Jetonomy space.
		add_filter( 'fluent_community/space_header_links', array( $this, 'filter_fc_space_header_links' ), 20, 2 );

		// Jetonomy space sidebar: render a card linking to the paired FC space.
		// `jetonomy_sidebar_after_about` fires inside the sidebar About card on
		// space views and receives the space object (or null on non-space pages).
		add_action( 'jetonomy_sidebar_after_about', array( $this, 'render_sidebar_fc_link' ) );

		// Jetonomy space/topic pages: render a "back to FC" banner when the
		// space is paired. Mirrors the BuddyPress back-to-group pattern so
		// users keep a visible path back to where they came from.
		add_action( 'jetonomy_before_content', array( $this, 'render_back_to_fc_banner' ) );

		// FC profile page: append a Discussions block to the user's activity view
		// showing topics started + topics followed on the Jetonomy side.
		add_filter( 'fluent_community/activity/after_contents_user', array( $this, 'filter_fc_profile_after_contents_user' ), 20, 3 );

		// Jetonomy profile page: render a "View on FluentCommunity" link so
		// members can jump from the forum profile to their FC profile.
		add_action( 'jetonomy_profile_after_stats', array( $this, 'render_jt_profile_fc_link' ) );

		// Member sync (add-only, both directions). Idempotent at both
		// sides' `::add` helpers; loop-prevented by self::$syncing.
		if ( $this->member_sync_enabled() ) {
			add_action( 'fluent_community/space/joined', array( $this, 'on_fc_space_joined' ), 20, 2 );
			add_action( 'jetonomy_user_joined_space', array( $this, 'on_jt_space_joined' ), 20, 3 );
		}

		// Activity broadcast — new Jetonomy topic posts an announcement
		// in the paired FC space's feed.
		if ( $this->broadcast_enabled() ) {
			add_action( 'jetonomy_after_create_post', array( $this, 'on_jt_post_created' ), 20, 3 );
			// Comment bridge — FC comments on a broadcast feed post round-trip
			// back to the original Jetonomy topic as a reply. One-way only;
			// JT replies do not post FC comments (the broadcast is an
			// announcement, not a shared message thread).
			add_action( 'fluent_community/comment_added', array( $this, 'on_fc_comment_added' ), 20, 3 );
		}
	}

	/**
	 * Enqueue the integration stylesheet on the frontend.
	 *
	 * Loads the single `jetonomy-fluent-community` stylesheet that drives
	 * every surface shared between Jetonomy and FluentCommunity: the back
	 * banner on JT pages, the "Also on" sidebar card, the profile CTA, and
	 * the Discussions block rendered inside FC's REST responses. The file
	 * supplies hex fallbacks so it stands alone on FC portal pages where
	 * the main `jetonomy.css` is not enqueued.
	 */
	public function enqueue_styles(): void {
		wp_enqueue_style(
			'jetonomy-fluent-community',
			JETONOMY_URL . 'assets/css/fluent-community.css',
			array(),
			JETONOMY_VERSION
		);
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Feature Toggles
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Whether member sync is enabled. Defaults to on.
	 */
	public function member_sync_enabled(): bool {
		return '0' !== (string) get_option( self::OPT_SYNC_MEMBERS, '1' );
	}

	/**
	 * Whether activity broadcast is enabled. Defaults to on.
	 */
	public function broadcast_enabled(): bool {
		return '0' !== (string) get_option( self::OPT_BROADCAST, '1' );
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Member Sync  (add-only, both directions)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * FC join event handler: mirror the join into the paired Jetonomy space.
	 *
	 * Signature per FC: do_action('fluent_community/space/joined', $space, $userId, $by, $created?).
	 *
	 * @param mixed $space   FC space model.
	 * @param mixed $user_id User ID.
	 */
	public function on_fc_space_joined( $space, $user_id ): void {
		if ( self::$syncing ) {
			return;
		}
		if ( ! is_object( $space ) || empty( $space->id ) ) {
			return;
		}
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}

		$pairs = $this->get_pair_map();
		$jt_id = $pairs[ (int) $space->id ] ?? 0;
		if ( $jt_id <= 0 ) {
			return;
		}

		$jt_space = Space::find( $jt_id );
		if ( ! $jt_space ) {
			return;
		}

		// Idempotent: skip if already a member.
		if ( SpaceMember::is_member( $jt_id, $user_id ) ) {
			return;
		}

		self::$syncing = true;
		SpaceMember::add_unless_blocked( $jt_id, $user_id );
		self::$syncing = false;
	}

	/**
	 * Jetonomy join event handler: mirror the join into the paired FC space.
	 *
	 * Signature per Jetonomy: do_action('jetonomy_user_joined_space', $space_id, $user_id, $role).
	 *
	 * @param int|mixed $space_id Jetonomy space ID.
	 * @param int|mixed $user_id  User ID.
	 * @param mixed     $role     Role assigned on the Jetonomy side (unused here; FC adds as 'member').
	 */
	public function on_jt_space_joined( $space_id, $user_id, $role ): void {
		unset( $role );
		if ( self::$syncing ) {
			return;
		}
		$space_id = (int) $space_id;
		$user_id  = (int) $user_id;
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return;
		}

		$fc_id = $this->fc_id_for_jt_id( $space_id );
		if ( $fc_id <= 0 ) {
			return;
		}

		// FC space must exist. Use a lightweight DB check (no autoload dance).
		if ( ! $this->fc_space_by_id( $fc_id ) ) {
			return;
		}

		$helper = '\\FluentCommunity\\App\\Services\\Helper';
		if ( ! class_exists( $helper ) || ! is_callable( array( $helper, 'addToSpace' ) ) ) {
			return;
		}

		self::$syncing = true;
		// FC's addToSpace is idempotent and fires `fluent_community/space/joined`
		// internally if it actually enrolls the user. The self::$syncing guard
		// above keeps that fired hook from bouncing back.
		call_user_func( array( $helper, 'addToSpace' ), $fc_id, $user_id, 'member', 'jetonomy_sync' );
		self::$syncing = false;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Activity Broadcast  (JT topic → FC feed)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Jetonomy post-created handler: broadcast an announcement feed in
	 * the paired FC space.
	 *
	 * @param int|mixed $post_id  New Jetonomy post ID.
	 * @param int|mixed $space_id Space the post was created in.
	 * @param mixed     $request  Unused request context.
	 */
	public function on_jt_post_created( $post_id, $space_id, $request ): void {
		unset( $request );
		$post_id  = (int) $post_id;
		$space_id = (int) $space_id;
		if ( $post_id <= 0 || $space_id <= 0 ) {
			return;
		}

		$fc_id = $this->fc_id_for_jt_id( $space_id );
		if ( $fc_id <= 0 ) {
			return;
		}

		$post = Post::find( $post_id );
		if ( ! $post || empty( $post->slug ) || empty( $post->title ) ) {
			return;
		}
		if ( isset( $post->status ) && 'publish' !== $post->status ) {
			return;
		}
		// Private topics must never leak into the FC feed. FC feed rows are
		// visible to anyone who can see the FC space, which may be a wider
		// audience than the private-topic scope on the Jetonomy side.
		if ( ! empty( $post->is_private ) ) {
			return;
		}

		$jt_space = Space::find( $space_id );
		if ( ! $jt_space || empty( $jt_space->slug ) ) {
			return;
		}

		// FC space must exist.
		if ( ! $this->fc_space_by_id( $fc_id ) ) {
			return;
		}

		$topic_url = \Jetonomy\route_url( 'post', $jt_space->slug, $post->slug );

		// Generous excerpt — we want the FC feed post to read as a
		// standalone preview, not a bait-and-switch that forces a click.
		// Jetonomy stores content as sanitized HTML (wp_kses_post). Convert
		// block-level boundaries to double newlines BEFORE stripping tags
		// so paragraph shape survives into the plain-text excerpt.
		$excerpt = '';
		if ( ! empty( $post->content ) ) {
			$html    = (string) $post->content;
			$html    = preg_replace( '#</(p|div|blockquote|li|h[1-6])\s*>\s*<\1[^>]*>#i', "\n\n", $html );
			$html    = preg_replace( '#</(p|div|blockquote|h[1-6])\s*>#i', "\n\n", $html );
			$html    = preg_replace( '#<br\s*/?>#i', "\n", $html );
			$clean   = wp_strip_all_tags( $html );
			$clean   = preg_replace( '/[ \t]+/', ' ', $clean );
			$clean   = preg_replace( "/\n[ \t]+/", "\n", $clean );
			$clean   = preg_replace( "/\n{3,}/", "\n\n", $clean );
			$excerpt = trim( $clean );
		}

		// Plain-text message: used by FC for search, activity log, email
		// digests. No title — FC renders $feed->title as the post heading.
		$message = $excerpt ? $excerpt . "\n\n" . $topic_url : $topic_url;

		// Rendered HTML body. Excerpt first, then a discreet attribution
		// line at the end that reads as a byline rather than a hard CTA.
		$rendered = '';
		if ( $excerpt ) {
			// Split on double newlines to preserve paragraph structure.
			$paras = preg_split( '/\n{2,}/', $excerpt );
			foreach ( $paras as $para ) {
				$para = trim( $para );
				if ( '' !== $para ) {
					$rendered .= '<p>' . esc_html( $para ) . '</p>';
				}
			}
		}
		$rendered .= '<p style="margin-top:16px;color:var(--fcom-text-2,#6b7280);font-size:14px;">';
		$rendered .= esc_html__( 'Shared from the forum', 'jetonomy' ) . ' &middot; ';
		$rendered .= '<a href="' . esc_url( $topic_url ) . '" rel="noopener" style="color:inherit;text-decoration:underline;">';
		$rendered .= esc_html__( 'View discussion', 'jetonomy' );
		$rendered .= '</a></p>';

		$feed_class = '\\FluentCommunity\\App\\Models\\Feed';
		if ( ! class_exists( $feed_class ) ) {
			return;
		}

		$author_id = isset( $post->author_id ) ? (int) $post->author_id : 0;

		// Feed::$scopeType = 'text' — FC's Feed model applies a global
		// scope filtering all queries to type='text', so every visible
		// feed row must use that value (confirmed at
		// app/Http/Controllers/FeedsController.php line 829 where FC's
		// own store() sets $data['type'] = 'text').
		$feed                   = new $feed_class();
		$feed->user_id          = $author_id;
		$feed->space_id         = $fc_id;
		$feed->type             = 'text';
		$feed->content_type     = 'text';
		$feed->title            = (string) $post->title;
		$feed->message          = $message;
		$feed->message_rendered = $rendered;
		$feed->status           = 'published';
		$feed->privacy          = 'public';
		$feed->meta             = wp_json_encode(
			array(
				'jetonomy_post_id' => $post_id,
				'source'           => 'jetonomy',
			)
		);
		try {
			$feed->save();
		} catch ( \Throwable $e ) {
			return;
		}

		// Fire FC's downstream hooks so notifications / activity log / search
		// pick the row up just as if a user had posted it via FC's UI.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- FC hook names, not ours.
		do_action( 'fluent_community/feed/created', $feed );
		do_action( 'fluent_community/space_feed/created', $feed );
		// phpcs:enable
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Comment-to-Reply Bridge  (FC comment → JT reply)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * FC comment-added handler: mirror the comment into the Jetonomy topic
	 * that produced the broadcast feed post.
	 *
	 * Only fires when the parent FC feed carries our broadcast marker
	 * (meta.source = 'jetonomy' + meta.jetonomy_post_id). Unrelated FC
	 * comments are untouched.
	 *
	 * One-way: JT replies do NOT post FC comments. We already broadcast
	 * JT topics as announcements; rebroadcasting every reply would
	 * flood the feed and the comment threads would fork.
	 *
	 * Add-only: edits and deletes on the FC side do not propagate. If
	 * someone deletes the FC comment the JT reply stays, preserving the
	 * forum thread. This is the same add-only principle that governs
	 * member sync.
	 *
	 * Signature per FC: do_action('fluent_community/comment_added', $comment, $feed, $mentions).
	 *
	 * @param mixed $comment FC comment model.
	 * @param mixed $feed    FC feed the comment was posted on.
	 * @param mixed $mentions Unused mentions context.
	 */
	public function on_fc_comment_added( $comment, $feed, $mentions ): void {
		unset( $mentions );
		if ( self::$syncing ) {
			return;
		}
		if ( ! is_object( $comment ) || ! is_object( $feed ) ) {
			return;
		}

		// The feed has to be one of our broadcast announcements. Anything
		// else is an FC-native comment that belongs only on FC.
		$jt_post_id = $this->jetonomy_post_id_from_feed( $feed );
		if ( $jt_post_id <= 0 ) {
			return;
		}

		$parent_post = Post::find( $jt_post_id );
		if ( ! $parent_post ) {
			return;
		}

		$author_id = isset( $comment->user_id ) ? (int) $comment->user_id : 0;
		if ( $author_id <= 0 ) {
			return;
		}

		$message = isset( $comment->message ) ? (string) $comment->message : '';
		$message = trim( $message );
		if ( '' === $message ) {
			return;
		}

		// Prefer FC's pre-rendered HTML; fall back to wpautop for plain input.
		$rendered = isset( $comment->message_rendered ) ? (string) $comment->message_rendered : '';
		$rendered = trim( $rendered );
		if ( '' === $rendered ) {
			$rendered = wpautop( wp_kses_post( $message ) );
		} else {
			$rendered = wp_kses_post( $rendered );
		}

		if ( '' === trim( wp_strip_all_tags( $rendered ) ) ) {
			return;
		}

		// Same gate, content rules and approval as a reply posted on the topic itself.
		self::$syncing = true;
		\Jetonomy\Permissions\Content_Gate::create_reply( $author_id, $parent_post, $rendered );
		self::$syncing = false;
	}

	/**
	 * Extract the Jetonomy post ID from a FC feed's meta, if this feed
	 * was created by our broadcast path. Returns 0 when the feed is not
	 * one of ours.
	 *
	 * @param object $feed FC feed model.
	 * @return int
	 */
	private function jetonomy_post_id_from_feed( $feed ): int {
		if ( ! is_object( $feed ) || empty( $feed->meta ) ) {
			return 0;
		}
		$meta = $feed->meta;
		if ( is_string( $meta ) ) {
			$decoded = json_decode( $meta, true );
			$meta    = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $meta ) ) {
			return 0;
		}
		if ( ( $meta['source'] ?? '' ) !== 'jetonomy' ) {
			return 0;
		}
		return isset( $meta['jetonomy_post_id'] ) ? (int) $meta['jetonomy_post_id'] : 0;
	}

	/**
	 * Reverse-lookup: Jetonomy space ID -> FC space ID.
	 *
	 * @param int $jt_id Jetonomy space ID.
	 * @return int FC space ID, or 0 if not paired.
	 */
	private function fc_id_for_jt_id( int $jt_id ): int {
		if ( $jt_id <= 0 ) {
			return 0;
		}
		foreach ( $this->get_pair_map() as $fc_id => $jt_sid ) {
			if ( (int) $jt_sid === $jt_id ) {
				return (int) $fc_id;
			}
		}
		return 0;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Backfill Tool  (sync existing members)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * One-click backfill: enroll each side's existing members into the paired side.
	 *
	 * Capped at 5000 members per pair per run to keep synchronous request
	 * times bounded. Admins can re-run to continue.
	 *
	 * @return array{pairs:int, added_to_jt:int, added_to_fc:int, capped:bool}
	 */
	public function run_backfill(): array {
		$stats = array(
			'pairs'       => 0,
			'added_to_jt' => 0,
			'added_to_fc' => 0,
			'capped'      => false,
		);
		$pairs = $this->get_pair_map();
		if ( empty( $pairs ) ) {
			return $stats;
		}

		global $wpdb;
		$cap    = 5000;
		$helper = '\\FluentCommunity\\App\\Services\\Helper';

		foreach ( $pairs as $fc_id => $jt_id ) {
			$fc_id = (int) $fc_id;
			$jt_id = (int) $jt_id;
			if ( $fc_id <= 0 || $jt_id <= 0 ) {
				continue;
			}
			if ( ! Space::find( $jt_id ) || ! $this->fc_space_by_id( $fc_id ) ) {
				continue;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$fc_members = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->prefix}fcom_space_user WHERE space_id = %d AND status = 'active' LIMIT %d",
					$fc_id,
					$cap + 1
				)
			);
			$jt_members = \Jetonomy\Models\SpaceMember::user_ids_for_space( (int) $jt_id, $cap + 1 );
			// phpcs:enable

			if ( count( $fc_members ) > $cap || count( $jt_members ) > $cap ) {
				$stats['capped'] = true;
			}
			$fc_members = array_slice( array_map( 'intval', (array) $fc_members ), 0, $cap );
			$jt_members = array_slice( array_map( 'intval', (array) $jt_members ), 0, $cap );

			$only_in_fc = array_diff( $fc_members, $jt_members );
			$only_in_jt = array_diff( $jt_members, $fc_members );

			self::$syncing = true;
			foreach ( $only_in_fc as $uid ) {
				if ( $uid > 0 && ! SpaceMember::is_member( $jt_id, $uid ) && true === SpaceMember::add_unless_blocked( $jt_id, $uid ) ) {
					++$stats['added_to_jt'];
				}
			}
			if ( class_exists( $helper ) && is_callable( array( $helper, 'addToSpace' ) ) ) {
				foreach ( $only_in_jt as $uid ) {
					if ( $uid > 0 ) {
						call_user_func( array( $helper, 'addToSpace' ), $fc_id, $uid, 'member', 'backfill' );
						++$stats['added_to_fc'];
					}
				}
			}
			self::$syncing = false;

			++$stats['pairs'];
		}
		return $stats;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Render: Jetonomy-side surfaces
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Render a link on the Jetonomy profile page pointing to the user's FC profile.
	 *
	 * Resolved by user_id -> xprofile.username. Silently skips when the user
	 * has no FC xprofile row (keeps existing Jetonomy-only users undisturbed).
	 *
	 * @param int $profile_user_id Target user ID.
	 */
	public function render_jt_profile_fc_link( $profile_user_id ): void {
		$profile_user_id = (int) $profile_user_id;
		if ( $profile_user_id <= 0 ) {
			return;
		}
		$fc_username = $this->fc_username_for_user( $profile_user_id );
		if ( ! $fc_username ) {
			return;
		}
		$fc_url = home_url( '/portal/u/' . $fc_username . '/' );
		$title  = $this->fc_site_title();
		?>
		<p class="jt-fc-profile-cta">
			<a href="<?php echo esc_url( $fc_url ); ?>" class="jt-btn jt-btn-sm jt-btn-ghost">
				<?php
				/* translators: %s: FluentCommunity-configured site title (e.g. "Acme Community"). */
				printf( esc_html__( 'View on %s', 'jetonomy' ), esc_html( $title ) );
				?>
				&rarr;
			</a>
		</p>
		<?php
	}

	/**
	 * Look up an FC xprofile username by WP user ID.
	 *
	 * Request-scoped cache to avoid repeated queries when the same user's
	 * profile block renders alongside other integration surfaces.
	 *
	 * @param int $user_id WP user ID.
	 * @return string|null Username or null if user has no FC xprofile.
	 */
	private function fc_username_for_user( int $user_id ): ?string {
		static $cache = array();
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( array_key_exists( $user_id, $cache ) ) {
			return $cache[ $user_id ];
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$username          = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT username FROM {$wpdb->prefix}fcom_xprofile WHERE user_id = %d AND status = 'active' LIMIT 1",
				$user_id
			)
		);
		$username          = is_string( $username ) && '' !== $username ? $username : null;
		$cache[ $user_id ] = $username;
		return $username;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Render: FluentCommunity-side surfaces
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Append a "Discussions" tab to a paired FC space's header.
	 *
	 * Called during FC's REST response assembly (BaseSpace::getHeaderLinks).
	 * The tab carries both a plain `url` for static render paths and a
	 * null `route` so FC's Vue tab component can distinguish an external
	 * link from an internal SPA route.
	 *
	 * Stale pair handling: if the paired Jetonomy space no longer resolves,
	 * the tab is not appended.
	 *
	 * @param array $links Existing header link entries.
	 * @param mixed $space FC space model instance (has id and slug).
	 * @return array
	 */
	public function filter_fc_space_header_links( $links, $space ): array {
		if ( ! is_array( $links ) ) {
			$links = array();
		}
		if ( ! is_object( $space ) || empty( $space->id ) ) {
			return $links;
		}
		$pairs = $this->get_pair_map();
		$jt_id = $pairs[ (int) $space->id ] ?? 0;
		if ( $jt_id <= 0 ) {
			return $links;
		}
		$jt_space = Space::find( $jt_id );
		if ( ! $jt_space || empty( $jt_space->slug ) ) {
			return $links;
		}

		$url     = \Jetonomy\route_url( 'space', $jt_space->slug );
		$links[] = array(
			'title'    => $this->get_tab_label(),
			'url'      => esc_url_raw( $url ),
			'external' => true,
			'icon'     => 'fcom-icon-chat',
			'route'    => null,
		);
		return $links;
	}

	/**
	 * Render a sidebar card on a Jetonomy space view linking to the paired FC space.
	 *
	 * Stale pair handling: if the paired FC space no longer resolves, no
	 * card renders. If the current context is not a space view ($space is
	 * null), nothing renders either.
	 *
	 * @param mixed $space Jetonomy space object (or null if not on a space view).
	 */
	public function render_sidebar_fc_link( $space ): void {
		if ( ! is_object( $space ) || empty( $space->id ) ) {
			return;
		}
		// Reverse-lookup Jetonomy space ID -> FC space ID.
		$pairs = $this->get_pair_map();
		$fc_id = 0;
		foreach ( $pairs as $fc_space_id => $jt_space_id ) {
			if ( (int) $jt_space_id === (int) $space->id ) {
				$fc_id = (int) $fc_space_id;
				break;
			}
		}
		if ( $fc_id <= 0 ) {
			return;
		}
		$fc_space = $this->fc_space_by_id( $fc_id );
		if ( ! $fc_space ) {
			return;
		}

		$fc_url     = home_url( '/portal/space/' . $fc_space->slug );
		$bn_active  = did_action( 'buddynext_loaded' );
		$wrap_class = $bn_active ? 'bn-sidebar-card' : 'jt-card jt-mb-md';
		$head_class = $bn_active ? 'bn-sidebar-card__header' : '';
		$body_class = $bn_active ? 'bn-sidebar-card__body' : '';
		$fc_title   = $this->fc_site_title();
		/* translators: %s: FluentCommunity-configured site title. */
		$head_label = sprintf( __( 'Also on %s', 'jetonomy' ), $fc_title );
		/* translators: %s: the FluentCommunity site title. */
		$desc_label = sprintf( __( 'It has a matching feed on %s.', 'jetonomy' ), $fc_title );
		?>
		<div class="<?php echo esc_attr( $wrap_class ); ?>">
			<div class="<?php echo esc_attr( $head_class ); ?>">
				<?php if ( ! $bn_active ) : ?>
					<h4><?php echo esc_html( $head_label ); ?></h4>
				<?php else : ?>
					<?php echo esc_html( $head_label ); ?>
				<?php endif; ?>
			</div>
			<div class="<?php echo esc_attr( $body_class ); ?>">
				<p class="jt-fc-side-desc">
					<strong><?php echo esc_html( $fc_space->title ); ?></strong><br>
					<?php echo esc_html( $desc_label ); ?>
				</p>
				<a href="<?php echo esc_url( $fc_url ); ?>" class="jt-btn jt-btn-sm jt-btn-fill jt-fc-open-feed">
					<?php esc_html_e( 'Open Feed', 'jetonomy' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a "back to {community}" banner at the top of Jetonomy space and
	 * topic pages when the viewed space is paired with a FluentCommunity
	 * space. Keeps users oriented when they click through from the FC side.
	 *
	 * Fired by `jetonomy_before_content`. Receives a `$data` array with a
	 * 'slug' key for the current space (mirrors the BuddyPress banner).
	 *
	 * @param array<string,mixed> $data Template context.
	 */
	public function render_back_to_fc_banner( $data = array() ): void {
		$slug = is_array( $data ) && ! empty( $data['slug'] ) ? (string) $data['slug'] : '';
		if ( '' === $slug ) {
			return;
		}

		$jt_space = Space::find_by_slug( $slug );
		if ( ! $jt_space || empty( $jt_space->id ) ) {
			return;
		}

		$pairs = $this->get_pair_map();
		$fc_id = 0;
		foreach ( $pairs as $fc_space_id => $jt_space_id ) {
			if ( (int) $jt_space_id === (int) $jt_space->id ) {
				$fc_id = (int) $fc_space_id;
				break;
			}
		}
		if ( $fc_id <= 0 ) {
			return;
		}

		$fc_space = $this->fc_space_by_id( $fc_id );
		if ( ! $fc_space ) {
			return;
		}

		$fc_url  = home_url( '/portal/space/' . $fc_space->slug );
		$fc_name = ! empty( $fc_space->title ) ? (string) $fc_space->title : $this->fc_site_title();
		?>
		<div class="jt-fc-back-banner">
			<a href="<?php echo esc_url( $fc_url ); ?>">
				&larr;
				<?php
				/* translators: %s: where the link returns to - the configured space label, or a specific space title. */
				printf( esc_html__( 'Back to %s', 'jetonomy' ), esc_html( $fc_name ) );
				?>
			</a>
		</div>
		<?php
	}

	/**
	 * Append a "Discussions" block to FC's user-activity view with
	 * topics the user started and topics they follow on Jetonomy.
	 *
	 * The filter signature (verified at `app/Http/Controllers/ActivityController.php:97`):
	 *   apply_filters( 'fluent_community/activity/after_contents_user', '', $userId, $context );
	 *
	 * @param string $html    Upstream HTML (usually empty).
	 * @param mixed  $user_id Target user ID.
	 * @param mixed  $context FC-supplied context (unused here).
	 * @return string
	 */
	public function filter_fc_profile_after_contents_user( $html, $user_id, $context ): string {
		$html    = (string) $html;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return $html;
		}

		$started = Post::list_by_author( $user_id, 5, 0 );
		$replies = Reply::list_by_user( $user_id, 5, 0 );
		$is_own  = (int) get_current_user_id() === $user_id;
		// Follows are the member's own list: other viewers could see private topic titles.
		$followed  = $is_own ? \Jetonomy\Models\Subscription::list_followed_posts( $user_id, 5 ) : array();
		$bookmarks = $is_own ? Bookmark::list_by_user( $user_id, 5, 0 ) : array();

		if ( empty( $started ) && empty( $followed ) && empty( $replies ) && empty( $bookmarks ) ) {
			return $html;
		}

		$label       = $this->get_tab_label();
		$user        = get_userdata( $user_id );
		$profile_url = $user ? \Jetonomy\get_profile_url( (int) $user->ID ) : '';

		ob_start();
		?>
		<div class="jt-fc-profile-disc">
			<h3><?php echo esc_html( $label ); ?></h3>

			<?php if ( ! empty( $started ) ) : ?>
				<h4><?php echo esc_html( sprintf( /* translators: %s: plural topic label. */ __( '%s started', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ) ) ); ?></h4>
				<ul>
					<?php foreach ( $started as $p ) : ?>
						<?php
						$space = isset( $p->space_id ) ? Space::find( (int) $p->space_id ) : null;
						$purl  = $space ? \Jetonomy\route_url( 'post', $space->slug, $p->slug ) : '';
						?>
						<li>
							<?php if ( $purl ) : ?>
								<a href="<?php echo esc_url( $purl ); ?>"><?php echo esc_html( $p->title ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $p->title ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $replies ) ) : ?>
				<h4><?php printf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ esc_html__( 'Recent %s', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'reply', true, true ) ) ); ?></h4>
				<ul>
					<?php foreach ( $replies as $r ) : ?>
						<?php
						$slug_space = isset( $r->space_slug ) ? (string) $r->space_slug : '';
						$slug_post  = isset( $r->post_slug ) ? (string) $r->post_slug : '';
						$title_post = isset( $r->post_title ) && '' !== $r->post_title ? (string) $r->post_title : sprintf( /* translators: %s: singular topic label. */ __( 'Untitled %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) );
						$reply_id   = isset( $r->id ) ? (int) $r->id : 0;
						$purl       = ( '' !== $slug_space && '' !== $slug_post && $reply_id )
							? \Jetonomy\reply_permalink( $slug_space, $slug_post, $reply_id )
							: '';
						?>
						<li>
							<?php if ( '' !== $purl ) : ?>
								<a href="<?php echo esc_url( $purl ); ?>"><?php echo esc_html( $title_post ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $title_post ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $followed ) ) : ?>
				<h4><?php echo esc_html( sprintf( /* translators: %s: plural topic label. */ __( '%s followed', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ) ) ); ?></h4>
				<ul>
					<?php foreach ( $followed as $p ) : ?>
						<?php
						$space = isset( $p->space_id ) ? Space::find( (int) $p->space_id ) : null;
						$purl  = $space ? \Jetonomy\route_url( 'post', $space->slug, $p->slug ) : '';
						?>
						<li>
							<?php if ( $purl ) : ?>
								<a href="<?php echo esc_url( $purl ); ?>"><?php echo esc_html( $p->title ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $p->title ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $bookmarks ) ) : ?>
				<h4><?php esc_html_e( 'Bookmarks', 'jetonomy' ); ?></h4>
				<ul>
					<?php foreach ( $bookmarks as $p ) : ?>
						<?php
						$space = isset( $p->space_id ) ? Space::find( (int) $p->space_id ) : null;
						$purl  = $space ? \Jetonomy\route_url( 'post', $space->slug, $p->slug ) : '';
						?>
						<li>
							<?php if ( $purl ) : ?>
								<a href="<?php echo esc_url( $purl ); ?>"><?php echo esc_html( $p->title ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $p->title ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( $profile_url ) : ?>
				<p class="jt-fc-viewall">
					<a href="<?php echo esc_url( $profile_url ); ?>">
						<?php esc_html_e( 'View all on forum', 'jetonomy' ); ?> &rarr;
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
		return $html . (string) ob_get_clean();
	}

	/**
	 * Fetch a minimal FC space by ID (id, slug, title). Returns null when missing.
	 *
	 * @param int $id FC space ID.
	 * @return object|null
	 */
	private function fc_space_by_id( int $id ): ?object {
		if ( $id <= 0 ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, slug, title FROM {$wpdb->prefix}fcom_spaces WHERE id = %d AND status = 'published' LIMIT 1",
				$id
			)
		);
		return $row ?: null;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Helpers  (pair map, URL/slug, space lookups)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Current configured tab label (defaults to "Discussions").
	 *
	 * @return string
	 */
	public function get_tab_label(): string {
		$label = get_option( self::OPT_LABEL, '' );
		$label = is_string( $label ) ? trim( $label ) : '';
		return '' !== $label ? $label : __( 'Discussions', 'jetonomy' );
	}

	/**
	 * FC-configured community title, used for user-facing labels.
	 *
	 * Reads `site_title` from FC's `fluent_community_settings` option so
	 * the cross-link labels match the name the FC admin has branded the
	 * community with ("Also on Acme Community" instead of the generic
	 * "FluentCommunity"). Falls back to the WP site name, then to the
	 * translated string "Community".
	 *
	 * @return string
	 */
	public function fc_site_title(): string {
		$settings = get_option( 'fluent_community_settings', array() );
		if ( is_array( $settings ) && ! empty( $settings['site_title'] ) && is_string( $settings['site_title'] ) ) {
			$title = trim( $settings['site_title'] );
			if ( '' !== $title ) {
				return $title;
			}
		}
		$wp_title = get_bloginfo( 'name' );
		if ( is_string( $wp_title ) && '' !== trim( $wp_title ) ) {
			return trim( $wp_title );
		}
		return __( 'Community', 'jetonomy' );
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Admin Settings  (Integrations > FluentCommunity tab)
	 * ══════════════════════════════════════════════
	 */

	/**
	 * Add the FluentCommunity tab to the Jetonomy settings sidebar.
	 *
	 * @param string $active_tab Currently active tab slug.
	 */
	public function register_settings_tab( $active_tab ): void {
		\Jetonomy\settings_tab_link( 'fluent-community', __( 'FluentCommunity', 'jetonomy' ), 'dashicons-groups', (string) $active_tab );
	}

	/**
	 * Render the tab body when the tab is active.
	 *
	 * @param string $active_tab Currently active tab slug.
	 */
	public function render_settings_tab( $active_tab ): void {
		if ( 'fluent-community' !== $active_tab ) {
			return;
		}

		$pairs = $this->get_pair_map();
		// Explicit cap: this feeds the pairing <select>; a site
		// with 500+ active spaces has outgrown a dropdown anyway, and the
		// unbounded default materialized every row on each settings render.
		$jt_spaces   = Space::list_all( 'active', 500 );
		$fc_spaces   = $this->list_fc_spaces();
		$label       = $this->get_tab_label();
		$sync_on     = $this->member_sync_enabled();
		$broadcast   = $this->broadcast_enabled();
		$saved_flash = isset( $_GET['fc_saved'] ) && '1' === $_GET['fc_saved']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bf_stats    = null;
		if ( isset( $_GET['fc_backfill'] ) && '1' === $_GET['fc_backfill'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$bf_stats = array(
				'pairs'       => isset( $_GET['bf_p'] ) ? (int) $_GET['bf_p'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'added_to_jt' => isset( $_GET['bf_jt'] ) ? (int) $_GET['bf_jt'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'added_to_fc' => isset( $_GET['bf_fc'] ) ? (int) $_GET['bf_fc'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'capped'      => isset( $_GET['bf_c'] ) && '1' === $_GET['bf_c'], // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			);
		}
		$action_url = admin_url( 'admin-post.php' );
		?>
		<?php if ( $saved_flash ) : ?>
			<div class="notice notice-success is-dismissible jt-fc-admin-notice">
				<p><?php esc_html_e( 'FluentCommunity settings saved.', 'jetonomy' ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( $bf_stats ) : ?>
			<div class="notice notice-success is-dismissible jt-fc-admin-notice">
				<p>
					<?php
					printf(
						/* translators: 1: pair count, 2: members added to Jetonomy, 3: members added to FluentCommunity, 4: the plural Member label, lowercase */
						esc_html__( 'Backfill complete. Pairs processed: %1$d, %4$s added to Jetonomy: %2$d, %4$s added to FluentCommunity: %3$d.', 'jetonomy' ),
						(int) $bf_stats['pairs'],
						(int) $bf_stats['added_to_jt'],
						(int) $bf_stats['added_to_fc'],
						esc_html( \Jetonomy\jetonomy_label( 'member', true, true ) )
					);
					?>
					<?php if ( ! empty( $bf_stats['capped'] ) ) : ?>
						<br><em><?php printf( /* translators: 1: the plural Space label, lowercase, 2: the plural Member label, lowercase. */ esc_html__( 'Some %1$s had more than 5,000 %2$s. Re-run the backfill to continue.', 'jetonomy' ), esc_html( \Jetonomy\space_label( true, true ) ), esc_html( \Jetonomy\jetonomy_label( 'member', true, true ) ) ); ?></em>
					<?php endif; ?>
				</p>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<?php wp_nonce_field( 'jetonomy_fc_save', '_jt_fc_nonce' ); ?>
			<input type="hidden" name="action" value="jetonomy_fc_save">

			<div class="jt-settings-card">
				<div class="jt-settings-card__head">
					<p class="jt-settings-card__title"><?php esc_html_e( 'FluentCommunity Integration', 'jetonomy' ); ?></p>
					<p class="jt-settings-card__desc">
						<?php
						// jt-terms-ok: "FluentCommunity space" is FluentCommunity's own space term.
						printf( /* translators: 1: the plural Space label, lowercase, 2: the plural Member label, lowercase. */ esc_html__( 'Pair FluentCommunity spaces with Jetonomy %1$s so %2$s can jump between the feed and the discussions in one click.', 'jetonomy' ), esc_html( \Jetonomy\space_label( true, true ) ), esc_html( \Jetonomy\jetonomy_label( 'member', true, true ) ) );
						?>
					</p>
				</div>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="jt_fc_tab_label"><?php esc_html_e( 'Tab Label', 'jetonomy' ); ?></label>
						</th>
						<td>
							<input type="text" id="jt_fc_tab_label" name="jt_fc_tab_label"
								value="<?php echo esc_attr( $label ); ?>"
								placeholder="<?php esc_attr_e( 'Discussions', 'jetonomy' ); ?>"
								class="regular-text" maxlength="40">
							<p class="description">
								<?php
								// jt-terms-ok: "FluentCommunity space" is FluentCommunity's own space term.
								printf( /* translators: %s: the singular Space label, lowercase. */ esc_html__( 'Shown on the FluentCommunity space header, the Jetonomy %s header, and the profile section. Leave blank to reset to "Discussions".', 'jetonomy' ), esc_html( \Jetonomy\space_label( false, true ) ) );
								?>
							</p>
						</td>
					</tr>
				</table>
			</div>

			<div class="jt-settings-card">
				<div class="jt-settings-card__head">
					<p class="jt-settings-card__title"><?php printf( /* translators: %s: the singular Space label. */ esc_html__( '%s Pairings', 'jetonomy' ), esc_html( \Jetonomy\space_label() ) ); ?></p>
					<p class="jt-settings-card__desc">
						<?php
						// jt-terms-ok: "FluentCommunity space" is FluentCommunity's own space term.
						printf( /* translators: %s: the singular Space label, lowercase. */ esc_html__( 'Each row pairs one FluentCommunity space with one Jetonomy %s. A tab linking between the two appears on both sides. Leave the Jetonomy column set to "Not paired" to disable a row.', 'jetonomy' ), esc_html( \Jetonomy\space_label( false, true ) ) );
						?>
					</p>
				</div>
				<?php if ( empty( $fc_spaces ) ) : ?>
					<p class="jt-fc-admin-hint">
						<?php
						// jt-terms-ok: FluentCommunity's own space term.
						esc_html_e( 'No FluentCommunity spaces found. Create a space in FluentCommunity first.', 'jetonomy' );
						?>
					</p>
				<?php else : ?>
					<table class="wp-list-table widefat striped jt-fc-admin-table">
						<thead>
							<tr>
								<th scope="col">
								<?php
								// jt-terms-ok: FluentCommunity's own space term.
								esc_html_e( 'FluentCommunity Space', 'jetonomy' );
								?>
								</th>
								<th scope="col"><?php printf( /* translators: %s: the singular Space label. */ esc_html__( 'Paired Jetonomy %s', 'jetonomy' ), esc_html( \Jetonomy\space_label() ) ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $fc_spaces as $fc ) : ?>
								<?php $current = isset( $pairs[ (int) $fc->id ] ) ? (int) $pairs[ (int) $fc->id ] : 0; ?>
								<tr>
									<td>
										<strong><?php echo esc_html( $fc->title ); ?></strong><br>
										<code class="jt-fc-admin-slug">/<?php echo esc_html( $fc->slug ); ?>/</code>
									</td>
									<td>
										<select name="jt_fc_pairs[<?php echo esc_attr( (string) (int) $fc->id ); ?>]" class="regular-text">
											<option value="0"><?php esc_html_e( '(Not paired)', 'jetonomy' ); ?></option>
											<?php foreach ( $jt_spaces as $jt ) : ?>
												<option value="<?php echo esc_attr( (string) (int) $jt->id ); ?>"
													<?php selected( $current, (int) $jt->id ); ?>>
													<?php echo esc_html( $jt->title ); ?>
													<?php
													// Show slug for disambiguation.
													echo ' (/' . esc_html( $jt->slug ) . '/)';
													?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

			<div class="jt-settings-card">
				<div class="jt-settings-card__head">
					<p class="jt-settings-card__title"><?php esc_html_e( 'Sync Behavior', 'jetonomy' ); ?></p>
					<p class="jt-settings-card__desc">
						<?php printf( /* translators: 1: the plural Space label, lowercase, 2: the singular Member label, 3: the singular Member label, lowercase. */ esc_html__( 'Controls what happens across paired %1$s. %2$s sync is add-only: joins on either side add the %3$s to both; leaves stay on the side they happened. This keeps behavior predictable and prevents accidental removal from both at once.', 'jetonomy' ), esc_html( \Jetonomy\space_label( true, true ) ), esc_html( \Jetonomy\jetonomy_label( 'member' ) ), esc_html( \Jetonomy\jetonomy_label( 'member', false, true ) ) ); ?>
					</p>
				</div>
				<table class="form-table">
					<tr>
						<th scope="row"><?php printf( /* translators: %s: the singular Member label. */ esc_html__( '%s sync', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'member' ) ) ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="jt_fc_sync_members" value="1" <?php checked( $sync_on ); ?>>
								<?php printf( /* translators: %s: the singular Space label, lowercase. */ esc_html__( 'When someone joins one side, add them to the paired %s on the other side.', 'jetonomy' ), esc_html( \Jetonomy\space_label( false, true ) ) ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Activity broadcast', 'jetonomy' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="jt_fc_broadcast" value="1" <?php checked( $broadcast ); ?>>
								<?php printf( /* translators: %s: the singular space label, lowercase (e.g. space, group). */ esc_html__( 'When something is posted in a paired Jetonomy %s, post an announcement in the paired FluentCommunity feed with a link back to it.', 'jetonomy' ), esc_html( \Jetonomy\space_label( false, true ) ) ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>

			<div class="jt-settings-card">
				<div class="jt-settings-card__head">
					<p class="jt-settings-card__title"><?php printf( /* translators: %s: the plural Member label, lowercase. */ esc_html__( 'Backfill existing %s', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'member', true, true ) ) ); ?></p>
					<p class="jt-settings-card__desc">
						<?php printf( /* translators: 1: the plural Space label, lowercase, 2: the plural Member label, lowercase. */ esc_html__( 'After pairing %1$s, run this once to sync %2$s who already belong to one side but not the other. Safe to run multiple times; %2$s already in both sides are skipped. Large %1$s are capped at 5,000 %2$s per run; re-run to continue.', 'jetonomy' ), esc_html( \Jetonomy\space_label( true, true ) ), esc_html( \Jetonomy\jetonomy_label( 'member', true, true ) ) ); ?>
					</p>
				</div>
				<p class="submit jt-fc-admin-submit">
					<button type="submit" name="jt_fc_run_backfill" value="1" class="button">
						<?php printf( /* translators: %s: the plural Member label, lowercase. */ esc_html__( 'Sync existing %s now', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'member', true, true ) ) ); ?>
					</button>
				</p>
			</div>

			<p class="submit">
				<?php submit_button( __( 'Save FluentCommunity Settings', 'jetonomy' ), 'primary', 'submit', false ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Handle the settings form submit.
	 *
	 * Validates nonce + capability, then writes the label and the
	 * (fc_id => jt_id) pair map to two options. Invalid selections are
	 * dropped silently on save; stale pairs handled at render time.
	 */
	public function handle_settings_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'jetonomy' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'jetonomy_fc_save', '_jt_fc_nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in save_settings().
		$raw_pairs = isset( $_POST['jt_fc_pairs'] ) && is_array( $_POST['jt_fc_pairs'] ) ? wp_unslash( $_POST['jt_fc_pairs'] ) : array();
		$this->save_settings(
			array(
				'tab_label'    => isset( $_POST['jt_fc_tab_label'] ) ? sanitize_text_field( wp_unslash( $_POST['jt_fc_tab_label'] ) ) : '',
				// Checkbox absence = off.
				'sync_members' => isset( $_POST['jt_fc_sync_members'] ),
				'broadcast'    => isset( $_POST['jt_fc_broadcast'] ),
				'space_pairs'  => $raw_pairs,
			)
		);

		$query_args = array(
			'page' => 'jetonomy-settings',
			'tab'  => 'fluent-community',
		);

		// Backfill button — runs synchronously, caps at 5000 per pair per run.
		$run_backfill = isset( $_POST['jt_fc_run_backfill'] ) ? sanitize_text_field( wp_unslash( $_POST['jt_fc_run_backfill'] ) ) : '';
		if ( '1' === $run_backfill ) {
			$stats                     = $this->run_backfill();
			$query_args['fc_backfill'] = '1';
			$query_args['bf_p']        = (int) $stats['pairs'];
			$query_args['bf_jt']       = (int) $stats['added_to_jt'];
			$query_args['bf_fc']       = (int) $stats['added_to_fc'];
			$query_args['bf_c']        = $stats['capped'] ? '1' : '0';
		} else {
			$query_args['fc_saved'] = '1';
		}

		wp_safe_redirect( add_query_arg( $query_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Lightweight list of FC spaces (id, slug, title) for the pair dropdown.
	 *
	 * Direct query on purpose: FC's models are not on Jetonomy's autoload
	 * path and we only need three columns. Query returns quickly even at
	 * a few hundred spaces; capped at 500 defensively.
	 *
	 * @return object[]
	 */
	private function list_fc_spaces(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT id, slug, title, type
			 FROM {$wpdb->prefix}fcom_spaces
			 WHERE status = 'published' AND type != 'space_group'
			 ORDER BY title ASC
			 LIMIT 500"
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Load the pair map from options, cached per request.
	 *
	 * @return array<int,int> Map of FC space ID => Jetonomy space ID.
	 */
	private function get_pair_map(): array {
		if ( null !== $this->pair_map ) {
			return $this->pair_map;
		}
		$raw            = get_option( self::OPT_PAIRS, array() );
		$this->pair_map = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $fc_id => $jt_id ) {
				$fc_id = (int) $fc_id;
				$jt_id = (int) $jt_id;
				if ( $fc_id > 0 && $jt_id > 0 ) {
					$this->pair_map[ $fc_id ] = $jt_id;
				}
			}
		}
		return $this->pair_map;
	}

	/*
	 * ══════════════════════════════════════════════
	 *  Avatar Unification
	 * ══════════════════════════════════════════════
	 */

	/**
	 * FC avatar URL for a given WP user, or null if none.
	 *
	 * Uses a short request-scoped static cache to avoid repeated queries
	 * when the same user's avatar renders multiple times on a page.
	 *
	 * @param int $user_id WP user ID.
	 * @return string|null
	 */
	private function fc_avatar_for_user( int $user_id ): ?string {
		static $cache = array();
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( array_key_exists( $user_id, $cache ) ) {
			return $cache[ $user_id ];
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$avatar = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT avatar FROM {$wpdb->prefix}fcom_xprofile WHERE user_id = %d LIMIT 1",
				$user_id
			)
		);
		$avatar = is_string( $avatar ) && '' !== trim( $avatar ) ? $avatar : null;
		if ( null !== $avatar && ! preg_match( '#^https?://#i', $avatar ) ) {
			// FC stores bare URLs in avatar column; guard against stored garbage.
			$avatar = null;
		}
		$cache[ $user_id ] = $avatar;
		return $avatar;
	}

	/**
	 * Filter WordPress avatar URL to prefer FC's custom avatar when present.
	 *
	 * @param string           $url         Default avatar URL.
	 * @param int|string|mixed $id_or_email User identifier (id, email, WP_User, etc).
	 * @return string
	 */
	public function filter_avatar_url( $url, $id_or_email ): string {
		// Shared resolver — Avatar owns the id/email/object disambiguation
		// for every avatar filter in the plugin (1.5.0 consolidation).
		$user_id = \Jetonomy\Avatar::resolve_user_id( $id_or_email );
		if ( $user_id <= 0 ) {
			return (string) $url;
		}
		$fc = $this->fc_avatar_for_user( $user_id );
		return $fc ? $fc : (string) $url;
	}

	/**
	 * Save the FluentCommunity tab's settings. The tab's form and the abilities' update-settings both save
	 * through here; a field left out of $fields is left as it is.
	 *
	 * @since 2.2.2
	 *
	 * @param array<string, mixed> $fields  tab_label, sync_members, broadcast, space_pairs (FluentCommunity space id => Jetonomy space id).
	 * @param bool                 $dry_run Clean and answer without saving.
	 * @return array<string, mixed> The fields as stored.
	 */
	public function save_settings( array $fields, bool $dry_run = false ): array {
		$saved = array();
		if ( array_key_exists( 'tab_label', $fields ) ) {
			$label              = mb_substr( trim( sanitize_text_field( (string) $fields['tab_label'] ) ), 0, 40 );
			$saved['tab_label'] = $label;
			if ( ! $dry_run ) {
				'' === $label ? delete_option( self::OPT_LABEL ) : update_option( self::OPT_LABEL, $label );
			}
		}
		// Each option written by name, so the contract audit can see the write.
		if ( array_key_exists( 'sync_members', $fields ) ) {
			$saved['sync_members'] = (bool) $fields['sync_members'];
			if ( ! $dry_run ) {
				update_option( self::OPT_SYNC_MEMBERS, $saved['sync_members'] ? '1' : '0' );
			}
		}
		if ( array_key_exists( 'broadcast', $fields ) ) {
			$saved['broadcast'] = (bool) $fields['broadcast'];
			if ( ! $dry_run ) {
				update_option( self::OPT_BROADCAST, $saved['broadcast'] ? '1' : '0' );
			}
		}
		if ( array_key_exists( 'space_pairs', $fields ) ) {
			// Both sides cast to int; zero and negative ids are dropped.
			$clean = array();
			foreach ( (array) $fields['space_pairs'] as $fc_id => $jt_id ) {
				$fc_id = absint( $fc_id );
				$jt_id = is_scalar( $jt_id ) ? absint( $jt_id ) : 0;
				if ( $fc_id > 0 && $jt_id > 0 ) {
					$clean[ $fc_id ] = $jt_id;
				}
			}
			$saved['space_pairs'] = $clean;
			if ( ! $dry_run ) {
				update_option( self::OPT_PAIRS, $clean );
				$this->pair_map = null; // Force re-read on next access.
			}
		}
		return $saved;
	}

	/**
	 * The FluentCommunity tab as an abilities settings group.
	 *
	 * @since 2.2.2
	 *
	 * @param array<string, array<string, mixed>> $groups Group id => group.
	 * @return array<string, array<string, mixed>>
	 */
	public function ability_settings_group( $groups ): array {
		$groups                     = (array) $groups;
		$groups['fluent_community'] = array(
			'label'  => __( 'FluentCommunity', 'jetonomy' ),
			'where'  => admin_url( 'admin.php?page=jetonomy-settings&tab=fluent-community' ),
			'fields' => array(
				'tab_label'    => array(
					'type'        => 'string',
					'maxLength'   => 40,
					/* translators: %s: space label, lowercase. */
					'description' => sprintf( __( 'Label of the FluentCommunity tab that links to the paired %s. Empty for the default.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'space', false, true ) ),
				),
				'sync_members' => array(
					'type'        => 'boolean',
					/* translators: %s: space label, lowercase. */
					'description' => sprintf( __( 'Joining or leaving one side of a paired %s does the same on the other.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'space', false, true ) ),
				),
				'broadcast'    => array(
					'type'        => 'boolean',
					/* translators: %s: topic label, lowercase. */
					'description' => sprintf( __( 'Share each %s started here in the paired FluentCommunity feed.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
				),
				'space_pairs'  => array(
					'type'                 => 'object',
					/* translators: %s: space label, lowercase. */
					'description'          => sprintf( __( 'FluentCommunity id => Jetonomy %s id. Sending it replaces every pair.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'space', false, true ) ),
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'confirm'              => true,
				),
			),
			'read'   => fn(): array => array(
				'tab_label'    => (string) get_option( self::OPT_LABEL, '' ),
				'sync_members' => '0' !== (string) get_option( self::OPT_SYNC_MEMBERS, '1' ),
				'broadcast'    => '0' !== (string) get_option( self::OPT_BROADCAST, '1' ),
				'space_pairs'  => (object) $this->get_pair_map(),
			),
			'write'  => fn( array $patch, bool $dry_run ): array => array( 'saved' => $this->save_settings( $patch, $dry_run ) ),
		);
		return $groups;
	}

	/**
	 * The tab's Backfill button as an ability row: add each paired side's existing members to the other side.
	 *
	 * @since 2.2.2
	 *
	 * @param array<string, array<string, mixed>> $rows Ability name => row.
	 * @return array<string, array<string, mixed>>
	 */
	public function backfill_ability_row( $rows ): array {
		$rows = (array) $rows;
		$rows['jetonomy/run-fluent-community-backfill'] = array(
			/* translators: %s: member label, plural. */
			'label'       => sprintf( __( 'Backfill FluentCommunity %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true ) ),
			/* translators: 1: member label, plural, lowercase. 2: space label, lowercase. */
			'description' => sprintf( __( 'Add the existing %1$s of each paired %2$s to the other side, as Backfill on the FluentCommunity tab does. Nobody is removed. Up to 5000 per pair per run; run it again when capped is true.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ), \Jetonomy\jetonomy_label( 'space', false, true ) ),
			'category'    => 'jetonomy-admin',
			'method'      => 'POST',
			'idempotent'  => true,
			'confirm'     => 'member',
			'output'      => array(
				'type'       => 'object',
				'properties' => array(
					'pairs'       => array( 'type' => 'integer' ),
					'added_to_jt' => array( 'type' => 'integer' ),
					'added_to_fc' => array( 'type' => 'integer' ),
					'capped'      => array( 'type' => 'boolean' ),
				),
			),
			'callback'    => fn(): array => $this->run_backfill(),
		);
		return $rows;
	}
}
