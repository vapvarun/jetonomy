<?php
/**
 * Template loader.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

class Template_Loader {

	/**
	 * True when this request fell back to views/not-found.php (title + view agree).
	 *
	 * @var bool
	 */
	private static bool $not_found = false;

	public static function render( array $data ): void {
		// ── /u/me/ redirect to actual user profile ──
		if ( 'profile' === $data['route'] && 'me' === $data['slug'] ) {
			if ( is_user_logged_in() ) {
				wp_safe_redirect( \Jetonomy\get_profile_url( get_current_user_id() ) );
			} else {
				wp_safe_redirect( wp_login_url( current_url() ) );
			}
			exit;
		}

		// ── Global access control from settings ──
		// Public community (guest_read on, or unset — defaults public): anyone can read, writes
		// still require login via the REST permission layer. Private community (guest_read off):
		// redirect anonymous visitors to the login page.
		// Visibility helper centralizes the guest_read check; the same predicate
		// gates the REST API in private mode (see Jetonomy\Visibility::rest_check).
		$settings = get_option( 'jetonomy_settings', array() );
		if ( ! \Jetonomy\Visibility::can_view_community() ) {
			if ( ! is_user_logged_in() ) {
				wp_safe_redirect( wp_login_url( current_url() ) );
				exit;
			}
			// Signed in but held back: the login page would send them straight back here.
			wp_die(
				esc_html__( 'Your account cannot open this community yet.', 'jetonomy' ),
				esc_html__( 'Community', 'jetonomy' ),
				array( 'response' => 403 )
			);
		}

		// ── Old address of a merged topic: on to the topic that was kept ──
		$merged_url = 'post' === $data['route'] ? self::merged_topic_url( (string) ( $data['slug'] ?? '' ) ) : '';
		if ( '' !== $merged_url ) {
			wp_safe_redirect( $merged_url, 301 );
			exit;
		}

		// ── Auth redirect for protected routes (BEFORE any output) ──
		$auth_required_routes = array( 'notifications', 'messages', 'conversation', 'edit-profile', 'new-post', 'my-spaces', 'subscriptions', 'new-space', 'edit-space', 'moderation', 'space-moderation', 'drafts', 'bookmarks', 'connect-app' );
		if ( in_array( $data['route'], $auth_required_routes, true ) && ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( current_url() ) );
			exit;
		}

		// ── /mod/ route: route space-level mods to the right surface ──
		// A user who moderates exactly one space is sent straight to that
		// space's queue (one less click for the common case). A user who
		// moderates two or more spaces falls through to the aggregate
		// dashboard so they can see every queue they own with pending
		// counts at a glance.
		if ( 'moderation' === $data['route'] && is_user_logged_in() ) {
			$mod_user_id = get_current_user_id();
			if (
				! \Jetonomy\Moderation\Moderation_Permissions::can_view_admin_dashboard( $mod_user_id )
				&& \Jetonomy\Moderation\Moderation_Permissions::can_view_any_queue( $mod_user_id )
			) {
				$mod_space_ids = \Jetonomy\Models\SpaceMember::moderated_space_ids( $mod_user_id );
				if ( count( $mod_space_ids ) === 1 ) {
					$mod_first = \Jetonomy\Models\Space::find( (int) $mod_space_ids[0] );
					if ( $mod_first ) {
						// Keep the tab a link asked for (?view=approvals from a notice or the header badge).
						$mod_keep = array_intersect_key( wp_unslash( $_GET ), array_flip( array( 'view', 'status' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						wp_safe_redirect( add_query_arg( array_map( 'sanitize_key', $mod_keep ), route_url( 'space-moderation', $mod_first->slug ) ) );
						exit;
					}
				}
				// 0 spaces (somehow) or 2+ spaces: fall through and let
				// templates/views/moderation.php render the aggregate
				// dashboard scoped to the user's moderated spaces.
			}
		}

		// ── /new/ route membership guard ──
		// REST POST /posts returns 403 for non-members on invite/approval spaces, but
		// without this guard the user still reaches the composer, fills it, submits, and
		// sees a silent failure. Redirect to the space page where the invite-only /
		// request-to-join empty state surfaces the correct next action.
		if ( 'new-post' === $data['route'] && ! empty( $data['slug'] ) && ! current_user_can( 'manage_options' ) ) {
			$jt_space = \Jetonomy\Models\Space::find_by_slug( (string) $data['slug'] );
			if ( $jt_space ) {
				$jt_join_policy = $jt_space->join_policy ?? 'open';
				// An access rule that admits this user counts as access here too,
				// or a paid subscriber gated in by a membership rule would be
				// bounced off the composer of the space they just paid for.
				$jt_is_member = \Jetonomy\Models\SpaceMember::is_member( (int) $jt_space->id, get_current_user_id() )
					|| \Jetonomy\Models\AccessRule::grants_access( get_current_user_id(), (int) $jt_space->id );
				if ( ! $jt_is_member && in_array( $jt_join_policy, array( 'invite', 'approval' ), true ) ) {
					wp_safe_redirect( route_url( 'space', $jt_space->slug ) );
					exit;
				}
			}
		}

		// Update last_seen_at for online status tracking.
		$current_user_id = get_current_user_id();
		if ( $current_user_id ) {
			\Jetonomy\Models\UserProfile::update_last_seen( $current_user_id );
		}

		// Allow theme overrides: theme/jetonomy/views/home.php
		$theme_dir  = get_stylesheet_directory() . '/jetonomy/';
		$plugin_dir = JETONOMY_DIR . 'templates/';

		// Map routes to template files
		$template_map = array(
			'home'             => 'views/home.php',
			'category'         => 'views/category.php',
			'space'            => 'views/space.php',
			'space-members'    => 'views/space-members.php',
			'space-roadmap'    => 'views/space-roadmap.php',
			'space-moderation' => 'views/space-moderation.php',
			'post'             => 'views/single-post.php',
			'profile'          => 'views/user-profile.php',
			'notifications'    => 'views/notifications.php',
			'connect-app'      => 'views/connect-app.php',
			'search'           => 'views/search.php',
			'leaderboard'      => 'views/leaderboard.php',
			'moderation'       => 'views/moderation.php',
			'tag'              => 'views/tag.php',
			'new-post'         => 'views/new-post.php',
			'edit-profile'     => 'views/edit-profile.php',
			'invite'           => 'views/invite.php',
			'my-spaces'        => 'views/my-spaces.php',
			'subscriptions'    => 'views/subscriptions.php',
			'new-space'        => 'views/new-space.php',
			'edit-space'       => 'views/space-edit.php',
			'drafts'           => 'views/drafts.php',
			'bookmarks'        => 'views/bookmarks.php',
		);

		/**
		 * Filter the template map so Pro (or other plugins) can register
		 * additional routes or override existing template paths.
		 *
		 * Values may be relative (resolved against plugin_dir/theme_dir)
		 * or absolute paths (starting with /).
		 *
		 * @param array $template_map Route => template file map.
		 */
		$template_map = apply_filters( 'jetonomy_template_map', $template_map );

		$route         = $data['route'];
		$template_file = $template_map[ $route ] ?? null;

		// An unknown route, or one whose feature is switched off, renders the
		// themed not-found view inside the shell rather than an empty body.
		if ( ! $template_file ) {
			status_header( 404 );
			$template_file   = 'views/not-found.php';
			self::$not_found = true;
		}

		// Absolute paths (Pro registers its own) are used as-is. The old
		// leading-slash test treated Windows drive paths as relative, so Messages
		// 404'd on Windows hosts. path_is_absolute() knows C:\ but not the C:/
		// form wp_normalize_path() produces, hence the second test.
		if ( path_is_absolute( $template_file ) || preg_match( '#^[a-zA-Z]:/#', $template_file ) ) {
			$template_path = $template_file;
		} else {
			$template_path = file_exists( $theme_dir . $template_file )
				? $theme_dir . $template_file
				: $plugin_dir . $template_file;
		}

		if ( ! file_exists( $template_path ) ) {
			status_header( 404 );
			$template_path   = $plugin_dir . 'views/not-found.php';
			self::$not_found = true;
		}

		// Enqueue styles. The --jt-* token layer is its own handle: blocks render
		// on pages this stylesheet never loads on, so the tokens cannot live in
		// it (see the header of jetonomy-tokens.css). jetonomy.css consumes
		// tokens it does not declare, so the dependency below is load-bearing.
		// {@see jetonomy_register_token_style()} - the one registration point.
		wp_enqueue_style(
			'jetonomy',
			JETONOMY_URL . 'assets/css/jetonomy.css',
			array( jetonomy_register_token_style() ),
			JETONOMY_VERSION
		);

		// ── Inject dynamic CSS from settings (accent color, custom CSS, etc.) ──
		$dynamic_css = '';

		// Detect the theme's container width and set --jt-container-width.
		// 1. Read from theme.json via wp_get_global_settings()
		// 2. Read WP's $content_width global (classic themes set this in functions.php)
		// 3. Fallback to 1200px
		//
		// The `container_width` SETTING is deliberately not read here: it stores the enum
		// theme / full / custom (see Admin::sanitize_settings), never a length, and a
		// non-length value makes `max-width: var(--jt-container-width, 1200px)` resolve to
		// `none` instead of the fallback.
		//
		// `theme` means exactly this detection chain. `full` and `custom` are
		// applied by Integrations\Layout_CSS::build_rules(), whose
		// `body.jt-page .jt-container` selector outranks the rule emitted here.
		// One reader per key.
		$global_settings = wp_get_global_settings( array( 'layout' ) );
		// wideSize is the wider container (for layouts with sidebars).
		$container_width = $global_settings['wideSize'] ?? '';
		// If no wideSize, try contentSize.
		if ( ! $container_width ) {
			$container_width = $global_settings['contentSize'] ?? '';
		}
		if ( ! $container_width ) {
			global $content_width;
			if ( ! empty( $content_width ) ) {
				$container_width = $content_width . 'px';
			}
		}
		if ( ! $container_width ) {
			$container_width = '1200px';
		}
		$dynamic_css .= '.jt-container{--jt-container-width:' . esc_attr( $container_width ) . ';}';

		// Color palette overrides (accent + text/background/subtle/border).
		$dynamic_css .= self::palette_css( $settings );

		// Theme adoption is unconditional and lives in jetonomy.css - see the
		// --jt-accent / --jt-font chains there. No setting gates it: an owner-picked accent
		// always applies, and the #0073aa default means "not set, adopt the theme".

		// Layout density. Comfortable is the baseline (theme defaults, no override);
		// compact tightens spacing/type, spacious loosens it. Rules are keyed to the
		// data-jt-density attribute set on the .jt-app wrapper below, matching the
		// documented mechanism (docs/website/admin-settings/04-appearance.md). All
		// values reference --jt-* tokens so density inherits theme + dark-mode scaling.
		$density = $settings['layout_density'] ?? 'comfortable';
		if ( 'compact' === $density ) {
			$dynamic_css .= '.jt-app[data-jt-density="compact"]{font-size:var(--jt-text-sm);line-height:var(--jt-leading-normal);}'
				. '.jt-app[data-jt-density="compact"] .jt-row{padding:var(--jt-space-2) var(--jt-space-3);}'
				. '.jt-app[data-jt-density="compact"] .jt-reply-body{padding:var(--jt-space-3) var(--jt-space-4);}'
				. '.jt-app[data-jt-density="compact"] .jt-post-body{padding:var(--jt-space-4);}';
		} elseif ( 'spacious' === $density ) {
			$dynamic_css .= '.jt-app[data-jt-density="spacious"]{font-size:var(--jt-text-lg);line-height:1.8;}'
				. '.jt-app[data-jt-density="spacious"] .jt-row{padding:var(--jt-space-5) var(--jt-space-6);}'
				. '.jt-app[data-jt-density="spacious"] .jt-reply-body{padding:var(--jt-space-6) var(--jt-space-8);}'
				. '.jt-app[data-jt-density="spacious"] .jt-post-body{padding:var(--jt-space-8);}';
		}

		// Custom CSS from settings.
		if ( ! empty( $settings['custom_css'] ) ) {
			$dynamic_css .= wp_strip_all_tags( $settings['custom_css'] );
		}

		/**
		 * Filters the Jetonomy dynamic inline CSS before it is attached.
		 *
		 * The string already contains the container width, palette tokens,
		 * font-inherit rules, the host-theme colour-adoption chain, density
		 * rules and the admin Custom CSS. Append your own `--jt-*` token
		 * overrides or scoped rules here from a plugin without a child theme.
		 *
		 * @since 1.5.0
		 *
		 * @param string $dynamic_css The assembled inline CSS.
		 * @param array  $settings    The jetonomy_settings option array.
		 */
		$dynamic_css = (string) apply_filters( 'jetonomy_dynamic_css', $dynamic_css, $settings );

		wp_add_inline_style( 'jetonomy', $dynamic_css );

		// Set up Interactivity API state
		wp_interactivity_state(
			'jetonomy',
			array(
				'apiBase'        => rest_url( 'jetonomy/v1' ),
				'_nonce'         => wp_create_nonce( 'wp_rest' ),
				'nonce'          => wp_create_nonce( 'wp_rest' ),
				'communityBase'  => home_url( '/' . \Jetonomy\base_slug() ),
				'currentPostId'  => 0,
				'postScores'     => new \stdClass(),
				'replyScores'    => new \stdClass(),
				'isLoggedIn'     => is_user_logged_in(),
				'loginUrl'       => wp_login_url( current_url() ),
				'isSubmitting'   => false,
				/* translators: %s: the label of the item (the configured noun); "Post" is the verb. */
				'submitLabel'    => sprintf( __( 'Post %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
				// The Publish-now label; new-post.php overrides it per space type.
				/* translators: %s: the label of the item (the configured noun); "Post" is the verb. */
				'publishLabel'   => sprintf( __( 'Post %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
				'submitError'    => '',
				'msgComposeOpen' => false,
				'i18n'           => self::app_i18n(),
				// Topic Share menu rows (filter: jetonomy_share_networks).
				'shareNetworks'  => \Jetonomy\share_networks(),
				// The app's own translations (all plural forms of the site language)
				// for wp.i18n._n() in view.js; null when no translation is installed.
				'localeData'     => self::app_locale_data(),
				// Owner-renamed reply noun: the two forms they typed, else null.
				'replyNoun'      => \Jetonomy\noun_is_renamed( 'reply' ) ? array( \Jetonomy\jetonomy_label( 'reply', false, true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ) : null,
			)
		);

		// Enqueue Interactivity API module. Every Jetonomy asset URL is
		// versioned by file mtime in one place - see
		// \Jetonomy\version_assets_by_mtime() - so enqueues pass the plain
		// plugin version.

		// Primitives (1.4.3): shared optimistic-action helper and smart
		// dropdown positioner. Registered as classic scripts so window globals
		// (jetonomyOptimistic, jetonomySmartDropdown) exist before any
		// downstream consumer evaluates. Depend on jetonomy-data so they share
		// its enqueue context; the script-module below loads after them in
		// document order.
		wp_enqueue_script( 'jetonomy-optimistic', JETONOMY_URL . 'assets/js/lib/optimistic.min.js', array( 'jetonomy-data', 'wp-i18n' ), JETONOMY_VERSION, true );
		\Jetonomy\script_translations( 'jetonomy-optimistic' );
		wp_enqueue_script( 'jetonomy-smart-dropdown', JETONOMY_URL . 'assets/js/lib/smart-dropdown.min.js', array( 'jetonomy-data' ), JETONOMY_VERSION, true );

		// Shared Pro custom-field collector (window.jetonomyCollectCustomFields).
		// Single implementation consumed by the post composer + inline editor
		// (view.js module) and the create/edit space forms (classic scripts), so
		// the jt_cf -> custom_fields mapping lives in exactly one place. Loaded as
		// a classic script so it is defined before any consumer runs.
		wp_enqueue_script( 'jetonomy-custom-fields', JETONOMY_URL . 'assets/js/lib/custom-fields.min.js', array( 'jetonomy-data' ), JETONOMY_VERSION, true );

		wp_enqueue_script_module(
			'jetonomy-view',
			JETONOMY_URL . 'assets/js/view.js',
			array(
				array( 'id' => '@wordpress/interactivity' ),
				// iAPI client-side router, dynamically imported by the `navigate`
				// action so it only loads the first time a client nav fires.
				array(
					'id'     => '@wordpress/interactivity-router',
					'import' => 'dynamic',
				),
			),
			JETONOMY_VERSION
		);

		// Pagination hydrator: re-wires data-wp-on--click directives on reply
		// cards appended by the classic Load More fetch. Must be a script
		// module so it can pull the live IA store ref via the @wordpress/
		// interactivity import. See pagination-hydrator.js header for the
		// fallback strategy.
		wp_enqueue_script_module(
			'jetonomy-pagination-hydrator',
			JETONOMY_URL . 'assets/js/pagination-hydrator.js',
			array( '@wordpress/interactivity', 'jetonomy-view' ),
			JETONOMY_VERSION
		);

		// Shared global for non-Interactivity JS on community pages (link preview
		// cards, similar-topics typeahead). Keeps the REST nonce + base URL in
		// one place so the same contract works for the future native app.
		// Shared modal toolkit - registers window.jetonomyConfirm / jetonomyAlert /
		// jetonomyPrompt globally; every JS callsite that needs a confirm, alert or prompt
		// depends on this handle. Loaded BEFORE composer / space-members / etc.
		if ( ! wp_script_is( 'jetonomy-modals', 'registered' ) ) {
			wp_register_script(
				'jetonomy-modals',
				JETONOMY_URL . 'assets/js/jetonomy-modals.js',
				array( 'wp-i18n' ),
				JETONOMY_VERSION,
				true
			);
			\Jetonomy\script_translations( 'jetonomy-modals' );
		}
		wp_enqueue_script( 'jetonomy-modals' );

		// The dummy `jetonomy-data` handle exists solely to give wp_localize_script
		// a target — actual behaviour lives in view.js.
		if ( ! wp_script_is( 'jetonomy-data', 'registered' ) ) {
			wp_register_script( 'jetonomy-data', '', array(), JETONOMY_VERSION, false );
		}
		wp_enqueue_script( 'jetonomy-data' );
		wp_localize_script(
			'jetonomy-data',
			'jetonomyData',
			array(
				'restBase'      => esc_url_raw( rest_url( 'jetonomy/v1' ) ),
				'restNonce'     => wp_create_nonce( 'wp_rest' ),
				'communityBase' => \Jetonomy\base_url(),
				// Plain __(): the scripts insert these with textContent, where an
				// escaped apostrophe would show as &#039; in many languages.
				'i18n'          => array(
					'resolveFailed'          => __( 'Could not resolve flag. Please try again.', 'jetonomy' ),
					'approvalFailed'         => __( 'Could not update this submission. It may have been handled by another moderator.', 'jetonomy' ),
					'approvalsClean'         => __( 'Nothing left awaiting approval.', 'jetonomy' ),
					'roleUpdateFailed'       => __( 'Could not update role. Please try again.', 'jetonomy' ),
					'uploading'              => __( 'Uploading...', 'jetonomy' ),
					'uploaded'               => __( 'Uploaded.', 'jetonomy' ),
					'uploadFailed'           => __( 'Upload failed.', 'jetonomy' ),
					'networkError'           => __( 'Network error.', 'jetonomy' ),
					'networkErrorRetry'      => __( 'Network error. Please try again.', 'jetonomy' ),
					/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
					'createSpaceFailed'      => esc_html( sprintf( __( 'Could not create the %s. Please try again.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ) ),
					'saveFailed'             => __( 'Could not save changes.', 'jetonomy' ),
					'prefixLabel'            => __( 'Label', 'jetonomy' ),
					'removePrefix'           => __( 'Remove prefix', 'jetonomy' ),
					// Space danger zone (actions.deleteSpace).
					'purgeConfirmLabel'      => __( 'Delete permanently', 'jetonomy' ),
					'deleteFailed'           => __( 'Could not delete. Please try again.', 'jetonomy' ),
					'unarchiveFailed'        => __( 'Could not unarchive. Please try again.', 'jetonomy' ),
					// Join-Space failure toast (composer.js); carries the owner's space noun.
					/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
					'joinSpaceFailed'        => esc_html( sprintf( __( 'Could not join %s.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ) ),
					'banFailed'              => esc_html__( 'Could not ban them. Please try again.', 'jetonomy' ),
					// Modal helpers in view.js (jetonomyConfirm / jetonomyPrompt /
					// jetonomySpacePicker / jetonomyPostPicker). These live OUTSIDE the
					// Interactivity store so they read window.jetonomyData.i18n, not
					// state.i18n, so the strings stay translatable.
					'modalCancel'            => __( 'Cancel', 'jetonomy' ),
					'modalConfirm'           => __( 'Confirm', 'jetonomy' ),
					'modalSubmit'            => __( 'Submit', 'jetonomy' ),
					'modalMove'              => __( 'Move', 'jetonomy' ),
					'modalMerge'             => __( 'Merge', 'jetonomy' ),
					/* translators: %s: the plural space label the site owner configured (e.g. spaces, groups). */
					'loadingSpaces'          => esc_html( sprintf( __( 'Loading %s…', 'jetonomy' ), \Jetonomy\space_label( true, true ) ) ),
					/* translators: %s: the plural space label the site owner configured (e.g. spaces, groups). */
					'noOtherSpaces'          => esc_html( sprintf( __( 'No other %s available', 'jetonomy' ), \Jetonomy\space_label( true, true ) ) ),
					/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
					'chooseSpaceOption'      => esc_html( sprintf( __( 'Select %s…', 'jetonomy' ), \Jetonomy\space_label( false, true ) ) ),
					/* translators: %s: plural space label. */
					'failedLoadSpaces'       => esc_html( sprintf( __( 'Failed to load %s', 'jetonomy' ), \Jetonomy\space_label( true, true ) ) ),
					/* translators: %s: the singular topic label the site owner configured. */
					'searchTopicPlaceholder' => esc_html( sprintf( __( 'Search %s...', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ),
					/* translators: %s: the plural topic label the site owner configured. */
					'noTopicsFound'          => esc_html( sprintf( __( 'No %s found', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ),
					'searchFailed'           => __( 'Search failed', 'jetonomy' ),
					// Merge-picker copy. `mergeFromLabel` heads the "From <topic>"
					// banner. The hint is shown until the visitor types enough
					// to trigger a search; the reply placeholders use %d so the
					// translator picks singular/plural per their locale.
					'mergeFromLabel'         => __( 'From', 'jetonomy' ),
					'pickerHintTwoChars'     => __( 'Type at least 2 characters to search.', 'jetonomy' ),
					/* translators: %d: number of replies; %s: the reply label (substituted server-side). */
					'pickerReplySingular'    => esc_html( sprintf( __( '%%d %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ) ),
					/* translators: %d: number of replies; %s: the reply label (substituted server-side). */
					'pickerReplyPlural'      => esc_html( sprintf( __( '%%d %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ) ),
					'roleLabels'             => \Jetonomy\space_role_labels(),
					'failedSaveProfile'      => __( 'Failed to save profile.', 'jetonomy' ),
					// space-members ban dialog (translator placeholders).
					/* translators: 1: member display name (substituted client-side); 2: plural topic label; 3: plural reply label. */
					'banConfirmFormat'       => sprintf( __( 'Ban %1$s? They will lose access to %2$s and %3$s here until you lift the ban.', 'jetonomy' ), '%s', \Jetonomy\jetonomy_label( 'topic', true, true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
					/* translators: %s: a member's display name, or the member label the site owner configured. */
					'banMemberTitle'         => esc_html( sprintf( __( 'Ban %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', false, true ) ) ),
					'banLabel'               => __( 'Ban', 'jetonomy' ),
					// Frontend member moderation from a profile (site ban / silence / lift).
					/* translators: %s: member display name. */
					'banSiteConfirmFormat'   => __( 'Ban %s from the whole community? They can no longer post, reply, or vote anywhere until you lift the ban.', 'jetonomy' ), // jt-terms-ok: verbs.
					/* translators: %s: a member's display name, or the member label the site owner configured. */
					'banSiteTitle'           => esc_html( sprintf( __( 'Ban %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', false, true ) ) ),
					/* translators: 1: member display name (substituted client-side). "post, reply, file" stay verbs on purpose. */
					'silenceConfirmFormat'   => esc_html( sprintf( __( 'Silence %1$s? They stay in the community but cannot post, reply, or file reports until you lift it.', 'jetonomy' ), '%s' ) ), // jt-terms-ok: verbs; the noun is a label.
					/* translators: %s: the singular member label the site owner configured. */
					'silenceTitle'           => esc_html( sprintf( __( 'Silence %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', false, true ) ) ),
					'silenceLabel'           => __( 'Silence', 'jetonomy' ),
					/* translators: %s: member display name. */
					'liftConfirmFormat'      => __( 'Lift the restriction on %s? They regain full access right away.', 'jetonomy' ),
					'liftTitle'              => __( 'Lift restriction', 'jetonomy' ),
					'liftLabel'              => __( 'Lift restriction', 'jetonomy' ),
					/* translators: %s: member display name. */
					'bannedFormat'           => __( '%s has been banned.', 'jetonomy' ),
					/* translators: %s: member display name. */
					'silencedFormat'         => __( '%s has been silenced.', 'jetonomy' ),
					/* translators: %s: member display name. */
					'liftedFormat'           => __( 'The restriction on %s has been lifted.', 'jetonomy' ),
					'liftFailed'             => __( 'Could not lift the restriction. Please try again.', 'jetonomy' ),
					// 1.6.1 i18n sweep - role-change + deny-join confirm dialogs (view.js reads
					// window.jetonomyData.i18n outside the IA store; these were never injected).
					/* translators: %name%, %from%, %to% are replaced client-side. */
					'confirmRoleChange'      => __( 'Change %name% from %from% to %to%?', 'jetonomy' ),
					'confirmRoleChangeTitle' => __( 'Change role', 'jetonomy' ),
					'confirmLabel'           => __( 'Change role', 'jetonomy' ),
					'cancelLabel'            => __( 'Cancel', 'jetonomy' ),
					/* translators: %s: the singular member label the site owner configured (lowercase). */
					'denyJoinBody'           => esc_html( sprintf( __( 'Deny this join request? The %s can request again later.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', false, true ) ) ),
					'denyJoinTitle'          => __( 'Deny request', 'jetonomy' ),
					'denyLabel'              => __( 'Deny', 'jetonomy' ),
				),
			)
		);

		// Unified REST fetch client (1.4.3). Exposes window.jetonomyRest.restFetch
		// for every mutation/read; centralises nonce handling + auto-retry on
		// rest_cookie_invalid_nonce. Depends on `jetonomy-data` for restBase
		// + restNonce. See includes/api/class-rest-auth.php for the matching
		// server-side permission helper.
		self::enqueue_rest_client();

		// Pagination "Load More" auto-scroll handler. Self-discovers all
		// .jt-pagination containers on the page; safe to always enqueue.
		wp_enqueue_script(
			'jetonomy-pagination',
			JETONOMY_URL . 'assets/js/pagination-frontend.js',
			array( 'jetonomy-data', 'wp-i18n' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-pagination' );

		// Icon picker wiring. Self-discovers every [data-jt-icon-picker] on
		// the page so any template (frontend new-space, space-edit, or a
		// future surface) gets search + show-more behaviour for free.
		wp_enqueue_script(
			'jetonomy-icon-picker',
			JETONOMY_URL . 'assets/js/jetonomy-icon-picker.js',
			array( 'jetonomy-data', 'wp-i18n' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-icon-picker' );

		// Per-route page scripts: NONE remain. Every former per-route surface
		// (new-space, edit-space, space-members, notifications, moderation) is now
		// a declarative action in the global jetonomy store, so the iAPI router
		// re-hydrates them on client navigation. The only non-global asset left is
		// vendor Prism on the post route (still full-loaded by the route guard).

		// Enqueue composer enhancement script (depends on the shared modal
		// toolkit for the link-insert prompt).
		wp_enqueue_script(
			'jetonomy-composer',
			JETONOMY_URL . 'assets/js/composer.js',
			array( 'jetonomy-modals', 'jetonomy-rest', 'wp-i18n' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-composer' );

		// Localize REST data for composer.js (image upload + instant search).
		// 1.4.0 A.1 commit 3: legacy `ajaxUrl` + `nonce` keys removed; the
		// wp_ajax_jetonomy_upload_image handler they fed has been deleted.
		wp_localize_script(
			'jetonomy-composer',
			'jetonomyUpload',
			array(
				'apiBase'       => rest_url( 'jetonomy/v1' ),
				'restNonce'     => wp_create_nonce( 'wp_rest' ),
				'communityBase' => \Jetonomy\base_url(),
			)
		);

		// Space-members role change + ban are now declarative actions in the
		// global jetonomy store (actions.changeMemberRole / actions.banMember),
		// so no per-route script is enqueued — the router re-hydrates the
		// directives on client navigation. (Was assets/js/space-members.js.)

		// Moderation queue resolve is now a declarative action in the global
		// jetonomy store (actions.resolveFlag, used by moderation/flag-card.php),
		// so the router re-hydrates it on client navigation — no per-route script.
		// (Was assets/js/moderation.js.)

		// Enqueue Prism.js for code syntax highlighting on post pages (only if files exist).
		$prism_dir = JETONOMY_DIR . 'assets/vendor/prismjs/';
		if ( in_array( $data['route'], array( 'post', 'new-post' ), true ) && file_exists( $prism_dir . 'prism.min.js' ) ) {
			wp_enqueue_style( 'prismjs', JETONOMY_URL . 'assets/vendor/prismjs/prism.min.css', array(), '1.29.0' );
			wp_enqueue_script( 'prismjs', JETONOMY_URL . 'assets/vendor/prismjs/prism.min.js', array(), '1.29.0', true );
			if ( file_exists( $prism_dir . 'prism-autoloader.min.js' ) ) {
				wp_enqueue_script( 'prismjs-autoloader', JETONOMY_URL . 'assets/vendor/prismjs/prism-autoloader.min.js', array( 'prismjs' ), '1.29.0', true );
			}
		}

		// Pre-flight 404 detection: check before get_header() sends HTTP headers.
		self::maybe_set_404( $data );

		// Mark the topic read for a logged-in viewer. Views are NOT counted
		// here: the topic page's view beacon (view.js -> POST /posts/{id}/view)
		// counts them, so this response sets no cookie and stays page-cacheable.
		self::maybe_mark_post_read( $data );

		// Set up SEO
		self::set_seo_meta( $data );

		// Signal to the active theme that this is a Jetonomy community page.
		// Themes check for 'jt-page' in body_class to skip container/sidebar wrappers
		// and render Jetonomy's layout at full viewport width.
		add_filter(
			'body_class',
			static function ( array $classes ): array {
				$classes[] = 'jt-page';
				// Community pages never render the theme's sidebar, but a theme that
				// sees widgets in its sidebar area still marks the body as having one
				// (BuddyX: has-sidebar-right), and its content wrapper then reserves an
				// empty sidebar column beside the community.
				return array_values( preg_grep( '/^has-([a-z]+-)?sidebar-(left|right|both)$/', $classes, PREG_GREP_INVERT ) );
			},
			99
		);

		// Use WP's get_header/get_footer for theme integration.
		// Block themes (FSE) have no header.php — use block_header_area() to avoid
		// the "Theme without header.php is deprecated" notice introduced in WP 3.0.
		$block_footer = '';
		if ( wp_is_block_theme() ) {
			// Render the header and footer parts BEFORE wp_head(), as core's
			// template canvas does: blocks queue their layout and element styles
			// while they render, and styles queued after the head is printed are
			// never output (the header lost its layout on every community page).
			// Same markup core gives a template part: a <header>/<footer> wrapper,
			// all inside .wp-site-blocks, so global spacing matches other pages.
			$block_header = do_blocks( '<!-- wp:template-part {"slug":"header","area":"header","tagName":"header"} /-->' );
			$block_footer = do_blocks( '<!-- wp:template-part {"slug":"footer","area":"footer","tagName":"footer"} /-->' );
			?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
			<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
			<?php
			wp_body_open();
			echo '<div class="wp-site-blocks">';
			echo $block_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup, as core prints it.
			?>
			<?php
		} else {
			get_header();
		}

		/**
		 * Filters the theme hooks fired around the community app, so a theme
		 * that wraps its own page content wraps ours the same way. BuddyX and
		 * BuddyX Pro open a full-height .site-wrapper there; without it a short
		 * community page ends with the footer floating mid-screen.
		 *
		 * @since 2.0.2
		 *
		 * @param string[] $hooks Two hook names, before and after, or none.
		 */
		$theme_wrap = (array) apply_filters(
			'jetonomy_theme_content_hooks',
			has_action( 'buddyx_before_content' ) ? array( 'buddyx_before_content', 'buddyx_after_content' ) : array()
		);
		if ( 2 === count( $theme_wrap ) ) {
			do_action( (string) $theme_wrap[0] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the theme's own hook.
		}

		// data-wp-on--click on the app wrapper delegates every internal link
		// click to actions.navigate (Phase 2 client-side routing). The action
		// route-guards which targets are safe to swap vs. full-load, and always
		// preserves the real <a href> as the fallback.
		echo '<div id="jetonomy-app" class="jt-app" data-jt-density="' . esc_attr( $density ) . '" data-wp-interactive="jetonomy" data-wp-on--click="actions.navigate">';

		/**
		 * Fires inside the Jetonomy app wrapper, before the header partial and
		 * content container. Bridge plugins use this hook to inject a unified
		 * community nav (e.g. BuddyNext subnav) in place of the default
		 * Jetonomy community nav.
		 *
		 * @param array $data Route data array: ['route' => string, 'slug' => string].
		 */
		do_action( 'jetonomy_before_content', $data );

		// Open content container (jt-container avoids collisions with theme/framework .container classes).
		echo '<div class="jt-container">';

		// Load the Jetonomy header partial inside the container so nav aligns with content.
		$header_path = file_exists( $theme_dir . 'partials/header.php' )
			? $theme_dir . 'partials/header.php'
			: $plugin_dir . 'partials/header.php';
		if ( file_exists( $header_path ) ) {
			include $header_path;
		}

		// Load the main template, wrapped in an iAPI router region so client-side
		// navigation swaps only the view content while the header/nav above stays
		// put. The region element carries BOTH data-wp-interactive and
		// data-wp-router-region (the router only recognises a region when both are
		// present). The grid lives on the view's inner .jt-two-col, so this plain
		// wrapper does not affect layout. Region id must match across every route.
		echo '<div data-wp-interactive="jetonomy" data-wp-router-region="jetonomy/main">';
		include $template_path;
		echo '</div>'; // [data-wp-router-region]

		echo '</div>'; // .jt-container

		/**
		 * Fires after the main content container closes, before the app wrapper
		 * closes. Bridge plugins use this to close their own shell wrapper
		 * (e.g. BuddyNext hub shell + community sidebar).
		 *
		 * @param array $data Route data array.
		 */
		do_action( 'jetonomy_after_content', $data );

		echo '</div>'; // #jetonomy-app

		// The inline topic/reply editors clone this toolbar (view.js editPost/editReply),
		// so Edit offers the same Bold, Italic, Link, Image and Emoji as a new post.
		if ( is_user_logged_in() ) {
			echo '<template id="jt-editor-bar-template">';
			self::partial( 'editor-toolbar' );
			echo '</template>';
		}

		if ( 2 === count( $theme_wrap ) ) {
			do_action( (string) $theme_wrap[1] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the theme's own hook.
		}

		if ( wp_is_block_theme() ) {
			echo $block_footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup, as core prints it.
			echo '</div>'; // .wp-site-blocks
			wp_footer();
			?>
			</body></html>
			<?php
		} else {
			get_footer();
		}
	}

	/**
	 * Build the root token overrides for the admin-chosen color palette
	 * (Settings → Appearance → Color Palette).
	 *
	 * Emits one `:root,.jt-app{...}` block containing only the colors the
	 * site owner actually set — an empty field means "keep the default", so
	 * a site with no palette saved gets an empty string and zero behaviour
	 * change. Derived tokens (text-secondary/tertiary, bg-hover, hover
	 * accents) recompute automatically because they are color-mix()
	 * expressions over these root tokens. Dark mode is unaffected: the
	 * `.jt-dark .jt-app` token block outranks `:root,.jt-app` by
	 * specificity, so the palette only restyles light mode.
	 *
	 * The legacy accent default `#0073aa` is treated as "unset" — it was the
	 * pre-palette field default and was never emitted as an override.
	 *
	 * @since 1.5.0
	 *
	 * @param array $settings The jetonomy_settings option array.
	 * @return string CSS block, or '' when no palette color is set.
	 */
	public static function palette_css( array $settings ): string {
		$vars = '';
		foreach ( self::palette_tokens( $settings ) as $token => $hex ) {
			$vars .= $token . ':' . $hex . ';';
		}

		// `:root` only, never `:root,.jt-app`. The dark tokens are reassigned on
		// the <body> class and reach .jt-app by inheritance; a declaration made
		// directly ON .jt-app beats an inherited one no matter its specificity,
		// so listing .jt-app here would pin every app surface light in dark mode
		// the moment an owner sets a palette colour. :root is an ancestor of
		// .jt-app anyway, so the extra selector never bought any reach.
		$css = '' !== $vars ? ':root{' . $vars . '}' : '';

		$tokens = self::palette_tokens( $settings );
		if ( isset( $tokens['--jt-accent'] ) ) {
			$ink = '';
			foreach ( self::accent_ink_tokens( $tokens['--jt-accent'] ) as $token => $hex ) {
				$ink .= $token . ':' . $hex . ';';
			}
			$css .= '' !== $ink ? self::LIGHT_ROOT . '{' . $ink . '}' : '';
		}

		return $css;
	}

	/**
	 * Selector for light-mode-only tokens: the root while no dark signal is
	 * on it. A dark signal on <body> re-declares the tokens there, so it wins
	 * by inheritance; this keeps a light value off a dark <html>.
	 */
	const LIGHT_ROOT = ':root:not(.jt-dark):not([data-theme="dark"]):not([data-bx-mode="dark"])';

	/**
	 * A #rrggbb / #rgb hex as [r, g, b] 0-255, or null when it is not a hex.
	 *
	 * @param string $hex Colour.
	 * @return int[]|null
	 */
	private static function hex_rgb( string $hex ): ?array {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return preg_match( '/^[0-9a-f]{6}$/i', $hex ) ? array_map( 'hexdec', str_split( $hex, 2 ) ) : null;
	}

	/**
	 * Linear-sRGB channels (0-1) of a 0-255 colour.
	 *
	 * @param array $c [r, g, b] 0-255.
	 * @return float[]
	 */
	private static function linear( array $c ): array {
		return array_map( static fn( $v ): float => ( $v /= 255 ) <= 0.04045 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 ), $c );
	}

	/**
	 * Server-computed light-mode accent ink for an accent hex the server knows.
	 *
	 * Same rule as the light guard in jetonomy-tokens.css: the colour scaled in
	 * linear sRGB to a relative luminance of at most 0.17 (4.5:1 on white and the subtle surfaces),
	 * so a light accent such as #ffd34d gets a readable ink of the same hue and
	 * an accent already that dark (#0073aa) keeps its exact colour.
	 * Emitted under LIGHT_ROOT only: dark mode lifts the ink instead.
	 *
	 * @param string      $accent A #rrggbb / #rgb accent colour.
	 * @param string|null $hover  The hover colour, when the caller sets its own.
	 * @return array<string,string> --jt-accent-ink and --jt-accent-ink-hover; empty when $accent is not a hex.
	 */
	public static function accent_ink_tokens( string $accent, ?string $hover = null ): array {
		$fill = self::hex_rgb( $accent );
		if ( null === $fill ) {
			return array();
		}
		$over = ( null !== $hover ? self::hex_rgb( $hover ) : null ) ?? array_map( static fn( $v ) => $v * 0.85, $fill );
		$ink  = static function ( array $c ): string {
			$lin = self::linear( $c );
			$lum = 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
			$k   = $lum > 0.17 ? 0.17 / $lum : 1.0;
			$out = '#';
			foreach ( $lin as $v ) {
				$v   *= $k;
				$g    = $v <= 0.0031308 ? 12.92 * $v : 1.055 * pow( $v, 1 / 2.4 ) - 0.055;
				$out .= sprintf( '%02x', (int) floor( max( 0.0, min( 1.0, $g ) ) * 255 + 1e-6 ) ); // Down, so rounding never lifts it past the limit.
			}
			return $out;
		};

		return array(
			'--jt-accent-ink'       => $ink( $fill ),
			'--jt-accent-ink-hover' => $ink( $over ),
		);
	}

	/**
	 * Server-computed label colours for an accent hex the server knows (a
	 * picked palette accent, or a theme accent the theme bridge reads).
	 *
	 * Same rule as the relative-colour guard in jetonomy-tokens.css: white
	 * while white reaches 4.5:1 on the fill (relative luminance 0.1833 or
	 * less), else black (4.67:1 or more). Hover gets the same rule on the
	 * hover fill, which defaults to the CSS hover (the accent 15% toward
	 * black). A concrete hex works in every browser, including those without
	 * relative colour syntax, where the CSS guard falls back to white.
	 *
	 * @param string      $accent A #rrggbb / #rgb accent colour.
	 * @param string|null $hover  The hover fill, when the caller sets its own.
	 * @return array<string,string> --jt-accent-fg and --jt-accent-hover-fg; empty when $accent is not a hex.
	 */
	public static function accent_fg_tokens( string $accent, ?string $hover = null ): array {
		$label = static function ( ?array $c ): string {
			if ( null === $c ) {
				return '#ffffff';
			}
			$lin = self::linear( $c );
			$lum = 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
			return $lum <= 0.1833 ? '#ffffff' : '#000000';
		};
		$fill  = self::hex_rgb( $accent );
		if ( null === $fill ) {
			return array(); // Not a hex (a var() or rgb() from a theme): leave the CSS derivation in charge.
		}
		$over = null !== $hover ? self::hex_rgb( $hover ) : array_map( static fn( $v ) => $v * 0.85, $fill );

		return array(
			'--jt-accent-fg'       => $label( $fill ),
			'--jt-accent-hover-fg' => $label( $over ),
		);
	}

	/**
	 * Resolve the admin-chosen palette as a `--jt-*` token => hex map.
	 *
	 * Shared by palette_css() (frontend emission) and by
	 * Theme_Integration::output_color_bridge(), which subtracts these
	 * tokens from its automatic theme bridge so an explicit owner choice
	 * always outranks inherited theme colors.
	 *
	 * Empty when no palette field is set — which is the normal case, and is
	 * what makes theme adoption the default: emit nothing, and the chains in
	 * jetonomy.css resolve to the active theme's own tokens. The accent field
	 * treats its #0073aa default as "not set" for the same reason, so an owner
	 * who never touches it keeps matching their theme.
	 *
	 * @since 1.5.0
	 *
	 * @param array $settings The jetonomy_settings option array.
	 * @return array<string,string> Token name => sanitized hex color.
	 */
	public static function palette_tokens( array $settings ): array {
		$map = array(
			'accent_color'    => '--jt-accent',
			'text_color'      => '--jt-text',
			'bg_color'        => '--jt-bg',
			'bg_subtle_color' => '--jt-bg-subtle',
			'border_color'    => '--jt-border',
		);

		$tokens = array();
		foreach ( $map as $key => $token ) {
			if ( empty( $settings[ $key ] ) ) {
				continue;
			}
			if ( 'accent_color' === $key && \Jetonomy\Settings::DEFAULT_ACCENT === $settings[ $key ] ) {
				continue;
			}
			$hex = sanitize_hex_color( (string) $settings[ $key ] );
			if ( $hex ) {
				$tokens[ $token ] = $hex;
			}
		}

		// A picked accent gets a server-computed readable foreground, so every
		// accent-backed surface (buttons, the follow pill, level tags, banners)
		// stays legible on a light accent in ALL browsers — not only those the
		// oklch guard covers.
		if ( isset( $tokens['--jt-accent'] ) ) {
			$tokens += self::accent_fg_tokens( $tokens['--jt-accent'] );
		}

		return $tokens;
	}

	/**
	 * Enqueue the unified REST fetch client (window.jetonomyRest) plus the
	 * minimal `jetonomyData` payload it reads (restBase + restNonce).
	 *
	 * Idempotent and additive. On community routes render() has already
	 * registered + localized the full jetonomyData payload, so the minimal
	 * localize only fires on embed surfaces (compose-topic shortcode/block
	 * on a regular WP page) where no other Jetonomy script has run. Without
	 * this, view.js actions that go through restFetch fail before the
	 * request is made.
	 *
	 * @since 1.5.0
	 */
	public static function enqueue_rest_client(): void {
		if ( ! wp_script_is( 'jetonomy-data', 'registered' ) ) {
			wp_register_script( 'jetonomy-data', '', array(), JETONOMY_VERSION, false );
			wp_localize_script(
				'jetonomy-data',
				'jetonomyData',
				array(
					'restBase'  => esc_url_raw( rest_url( 'jetonomy/v1' ) ),
					'restNonce' => wp_create_nonce( 'wp_rest' ),
				)
			);
		}
		wp_enqueue_script( 'jetonomy-data' );

		wp_enqueue_script(
			'jetonomy-rest',
			JETONOMY_URL . 'assets/js/jetonomy-rest.js',
			array( 'jetonomy-data' ),
			JETONOMY_VERSION,
			true
		);
	}

	/**
	 * Resolve the owner's SEO title pattern for a content route.
	 *
	 * Ported from Schema_Markup::filter_title(), which is now deleted — it was a
	 * second document_title_parts producer and this one always overwrote it.
	 *
	 * Two behaviours are deliberately preserved from it. `{site_name}` is stripped
	 * out of the pattern (with any adjacent separator) because WordPress appends
	 * the site name itself via the title separator; leaving the placeholder in
	 * would render it twice. And an unresolvable object returns '' rather than a
	 * half-substituted string, so the caller falls back to the generic label —
	 * that path is live, since 404s render through here too.
	 *
	 * One behaviour is deliberately fixed: this reads \Jetonomy\seo_settings(),
	 * not get_option() raw. filter_title() gated on `! empty( $settings[...] )`
	 * against the raw option, so on any install where the owner had not explicitly
	 * saved a pattern the documented defaults never applied and the whole feature
	 * silently no-opped.
	 *
	 * THE TITLE IS ITS OWN FETCH. This resolves the post independently of
	 * set_seo_meta()'s $post — which is exactly how the <title> ended up being
	 * the one thing in the <head> with no permission gate on it at all, while
	 * og:*, meta description and article:* beside it had been gated since 1.4.0.
	 * Verified at runtime on 1.8.0: a logged-out crawler on an is_private topic
	 * got a body reading "Post not found" and a <title> reading the private
	 * topic's real title, and a viewer who had blocked the author got their
	 * post title in their browser tab beside a "you blocked this user" body.
	 * That gate is now title_withheld(), asked by the caller before this runs.
	 *
	 * @param string              $route 'post' | 'space'.
	 * @param string              $slug  Object slug from the route.
	 * @param array<string,mixed> $seo   Resolved seo_settings().
	 * @return string Title fragment; '' when the object cannot be resolved
	 *                (caller falls back to the slug label).
	 */
	private static function seo_title_from_pattern( string $route, string $slug, array $seo ): string {
		$key     = 'post' === $route ? 'seo_post_title' : 'seo_space_title';
		$pattern = (string) ( $seo[ $key ] ?? '' );
		if ( '' === $pattern || '' === $slug ) {
			return '';
		}

		// WP appends ' – {site_name}' itself; drop the placeholder and any
		// separator hugging it so the site name is not printed twice.
		$pattern = (string) preg_replace( '/\s*[\|\-–—]?\s*\{site_name\}\s*[\|\-–—]?\s*/u', ' ', $pattern );
		$pattern = trim( (string) preg_replace( '/\s+/u', ' ', $pattern ) );
		if ( '' === $pattern ) {
			return '';
		}

		if ( 'post' === $route ) {
			$post = \Jetonomy\Models\Post::find_by_slug( $slug );
			if ( ! $post ) {
				return '';
			}
			$space = \Jetonomy\Models\Space::find( (int) $post->space_id );
			return str_replace(
				array( '{post_title}', '{space_name}' ),
				array( (string) $post->title, (string) ( $space->title ?? '' ) ),
				$pattern
			);
		}

		$space = \Jetonomy\Models\Space::find_by_slug( $slug );
		if ( ! $space ) {
			return '';
		}
		return str_replace( '{space_name}', (string) $space->title, $pattern );
	}

	/**
	 * Where the address of a merged-away topic leads this viewer, or '' to answer it as usual.
	 *
	 * Moderators of its space stay on the trashed topic, where Restore and Delete permanently are. A viewer who may not
	 * read the kept topic gets the ordinary not-found page.
	 *
	 * @param string $slug Topic slug.
	 */
	public static function merged_topic_url( string $slug ): string {
		$post = '' !== $slug ? \Jetonomy\Models\Post::find_by_slug( $slug ) : null;
		if ( ! $post || 'trash' !== $post->status ) {
			return '';
		}
		$viewer = get_current_user_id();
		if ( $viewer && \Jetonomy\Permissions\Permission_Engine::can( $viewer, 'moderate', (int) $post->space_id ) ) {
			return '';
		}
		$kept = \Jetonomy\Models\Post::merged_into( $post );
		if ( ! $kept || 'publish' !== $kept->status || ! \Jetonomy\Permissions\Permission_Engine::can_read_post( $viewer, $kept ) ) {
			return '';
		}
		$space = \Jetonomy\Models\Space::find( (int) $kept->space_id );
		return $space ? route_url( 'post', $space->slug, $kept->slug ) : '';
	}

	/**
	 * Must this route's title leave out the object it names?
	 *
	 * True when the topic or space exists but the viewer may not be shown its
	 * words: a gated or blocked-author topic, a hidden space, or a private space
	 * a guest is not shown (Space::name_withheld_from_viewer()). Asked once, up
	 * front, for every route that names a space or topic, because each title
	 * below (pattern, display name, slug fallback) is built from those words -
	 * the slug included, so falling back to it would re-leak them in hyphens.
	 *
	 * @param array $data Route data (route, slug).
	 */
	private static function title_withheld( array $data ): bool {
		$slug    = (string) ( $data['slug'] ?? '' );
		$user_id = get_current_user_id();
		if ( '' === $slug ) {
			return false;
		}
		if ( 'post' === $data['route'] ) {
			$post = \Jetonomy\Models\Post::find_by_slug( $slug );
			return $post && ! \Jetonomy\Permissions\Permission_Engine::can_render_post_text( $user_id, $post );
		}
		if ( in_array( $data['route'], array( 'space', 'space-members', 'space-roadmap', 'space-moderation', 'new-post' ), true ) ) {
			$space = \Jetonomy\Models\Space::find_by_slug( $slug );
			return $space && \Jetonomy\Models\Space::name_withheld_from_viewer( $space, $user_id );
		}
		return false;
	}

	/**
	 * The display name for a virtual route's SEO title/OG, resolved from the
	 * object rather than the slug.
	 *
	 * The slug loses punctuation and capitalization ("Help & Support" ->
	 * "help-support"), so prettifying it back gives "Help support" in the
	 * <title> and OG tags while the on-page <h1> shows the real name. Resolve
	 * the space/category object and use its stored name; fall back to the
	 * prettified slug only when the object is missing (404s render here too).
	 *
	 * @param string $route    Virtual route key.
	 * @param string $slug     Route slug.
	 * @param string $fallback Prettified-slug fallback.
	 * @return string
	 */
	private static function seo_display_name( string $route, string $slug, string $fallback ): string {
		if ( in_array( $route, array( 'space', 'space-members', 'space-roadmap', 'space-moderation', 'new-post' ), true ) ) {
			$sp = \Jetonomy\Models\Space::find_by_slug( $slug );
			// Asked here as well as in title_withheld(): the composer's og/meta
			// reaches this without the title gate. Neutral name, not the slug,
			// which is built from the withheld title.
			if ( $sp && \Jetonomy\Models\Space::name_withheld_from_viewer( $sp, get_current_user_id() ) ) {
				return community_title();
			}
			if ( $sp && ! empty( $sp->title ) ) {
				return (string) $sp->title;
			}
		} elseif ( 'category' === $route ) {
			$ct = \Jetonomy\Models\Category::find_by_slug( $slug );
			if ( $ct && ! empty( $ct->name ) ) {
				return (string) $ct->name;
			}
		} elseif ( 'tag' === $route ) {
			$tag = \Jetonomy\Models\Tag::find_by_slug( $slug );
			if ( $tag && ! empty( $tag->name ) ) {
				return (string) $tag->name;
			}
		}
		return $fallback;
	}

	/**
	 * Title for the composer route: the space's own compose verb, plus the
	 * space it posts into. Shares \Jetonomy\compose_label() with the composer
	 * heading, the space CTA and the BuddyPress tab CTA, and resolves the space
	 * name through seo_display_name() so a concealed space never leaks.
	 *
	 * @param string $slug        Space slug from the route.
	 * @param string $slug_pretty Prettified slug, used when the space is
	 *                            missing or concealed.
	 * @return string
	 */
	private static function compose_route_title( string $slug, string $slug_pretty ): string {
		$space = '' !== $slug ? \Jetonomy\Models\Space::find_by_slug( $slug ) : null;
		// A withheld space's type ("Ask a Question") says something about it too.
		$shown = $space && ! \Jetonomy\Models\Space::name_withheld_from_viewer( $space, get_current_user_id() );
		$label = \Jetonomy\compose_label( $shown ? (string) $space->type : '' );

		if ( '' === $slug ) {
			return $label;
		}

		/* translators: 1: compose action (e.g. "Ask a Question") or plural space label (e.g. Spaces), 2: space or sub-category name. */
		return sprintf( __( '%1$s in %2$s', 'jetonomy' ), $label, self::seo_display_name( 'new-post', $slug, $slug_pretty ) );
	}

	private static function set_seo_meta( array $data ): void {
		// On a mapped front page the community is rendered over a real WP page.
		// That page has its own object, its own permalink, and its own SEO fields
		// in whatever SEO plugin the owner runs — so it owns the title, canonical
		// and OG, and we emit nothing. Jetonomy supplies SEO only where no other
		// party can: its virtual routes, which have no WP object to attach to.
		if ( ! empty( $data['mapped'] ) ) {
			return;
		}

		add_filter(
			'document_title_parts',
			function ( $parts ) use ( $data ) {
				// WP appends ' – {site_name}' via the default separator + tagline,
				// so we only set the route-specific title fragment here. Don't
				// concatenate the site name yourself — it doubles up.
				if ( self::$not_found ) {
					$parts['title'] = __( 'Page not available', 'jetonomy' );
					return $parts;
				}
				// The topic or space exists but this viewer may not be shown its
				// words: the neutral community title, as on the refusal page.
				if ( self::title_withheld( $data ) ) {
					$parts['title'] = community_title();
					return $parts;
				}
				$slug_pretty = ucfirst( str_replace( '-', ' ', (string) $data['slug'] ) );

				// Owner-configurable title patterns (Settings → SEO). These are the
				// documented contract for the two routes that represent real content,
				// and until now they did nothing at all: Schema_Markup::filter_title
				// implemented them but read the option raw, so its own defaults never
				// applied, and this closure ran later and overwrote its result anyway.
				// Two producers of document_title_parts, and the wrong one won — which
				// is why every topic's title was its SLUG rather than its title.
				// One producer now; filter_title is gone.
				$seo = \Jetonomy\seo_settings();
				if ( 'post' === $data['route'] || 'space' === $data['route'] ) {
					$patterned = self::seo_title_from_pattern( $data['route'], (string) $data['slug'], $seo );
					if ( '' !== $patterned ) {
						$parts['title'] = $patterned;
						return $parts;
					}
					// Fall through to the generic labels below when the object is
					// missing (404s render through this same path).
				}

				switch ( $data['route'] ) {
					case 'home':
						$parts['title'] = community_title();
						break;
					case 'space':
						$parts['title'] = self::seo_display_name( 'space', (string) $data['slug'], $slug_pretty ) . ' — ' . community_title();
						break;
					case 'space-members':
						$parts['title'] = self::seo_display_name( 'space-members', (string) $data['slug'], $slug_pretty ) . ' — ' . \Jetonomy\jetonomy_label( 'member', true );
						break;
					case 'space-roadmap':
						$parts['title'] = self::seo_display_name( 'space-roadmap', (string) $data['slug'], $slug_pretty ) . ' — ' . __( 'Roadmap', 'jetonomy' );
						break;
					case 'space-moderation':
						$parts['title'] = self::seo_display_name( 'space-moderation', (string) $data['slug'], $slug_pretty ) . ' — ' . __( 'Moderation', 'jetonomy' );
						break;
					case 'post':
						$parts['title'] = $slug_pretty;
						break;
					case 'profile':
						// Resolve the slug to the member's real handle rather
						// than echoing whatever the URL was hit with, so the
						// title agrees with the typeahead and the schema.
						$jt_pu          = \Jetonomy\profile_user( (string) $data['slug'] );
						$parts['title'] = '@' . ( $jt_pu ? \Jetonomy\user_handle( $jt_pu ) : (string) $data['slug'] );
						break;
					case 'tag':
						$parts['title'] = '#' . self::seo_display_name( 'tag', (string) $data['slug'], (string) $data['slug'] );
						break;
					case 'category':
						$parts['title'] = self::seo_display_name( 'category', (string) $data['slug'], $slug_pretty ) . ' — ' . community_title();
						break;
					case 'leaderboard':
						/* translators: %s: plural member label. */
						$parts['title'] = sprintf( __( 'Top %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) );
						break;
					case 'search':
						$parts['title'] = __( 'Search', 'jetonomy' );
						break;
					case 'moderation':
						$parts['title'] = __( 'Moderation Queue', 'jetonomy' );
						break;
					case 'new-post':
						// Match the heading the page actually renders. A fixed
						// "Start a discussion" was wrong on every Q&A, ideas and
						// feed space, where the composer says "Ask a Question",
						// "Share an Idea" or "New Status".
						$parts['title'] = self::compose_route_title( (string) $data['slug'], $slug_pretty );
						break;
					case 'notifications':
						$parts['title'] = __( 'Notifications', 'jetonomy' );
						break;
					case 'edit-profile':
						$parts['title'] = __( 'Edit profile', 'jetonomy' );
						break;
					case 'invite':
						$parts['title'] = __( 'You are invited', 'jetonomy' );
						break;
					case 'my-spaces':
						$parts['title'] = __( 'Memberships', 'jetonomy' );
						break;
					case 'subscriptions':
						$parts['title'] = __( 'My Subscriptions', 'jetonomy' );
						break;
					case 'new-space':
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						$parts['title'] = sprintf( __( 'Create %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
						break;
					case 'edit-space':
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						$parts['title'] = sprintf( __( 'Edit %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
						break;
					case 'drafts':
						$parts['title'] = __( 'My drafts', 'jetonomy' );
						break;
					case 'bookmarks':
						$parts['title'] = __( 'My bookmarks', 'jetonomy' );
						break;
				}
				return $parts;
			}
		);

		// Meta description + canonical + OG/Twitter + robots — emitted on EVERY
		// public route. The free plugin alone is SEO-complete. The Pro `seo-pro`
		// extension layers per-space overrides at priority 0 but only owns the routes it
		// explicitly handles (currently `space` + `post`); free owns all other routes, so
		// home / profile / leaderboard / search / tag / etc. stay visible to crawlers.
		add_action(
			'wp_head',
			function () use ( $data ) {
				// Two checks gate the "Pro owns this route" branch:
				// (1) the seo-pro extension is enabled in the option array,
				// AND (2) the Pro plugin is actually loaded — without #2 we
				// can hit a state where the option still says "enabled" but
				// Pro itself was deactivated or removed, and free silently
				// skips emit while no one fills in for it. Result: the post
				// route ships zero meta. Belt-and-suspenders here is cheap.
				$seo_pro_active = defined( 'JETONOMY_PRO_VERSION' ) && in_array( 'seo-pro', \Jetonomy\enabled_extensions(), true );

				// Routes seo-pro emits its own OG/meta for. Its
				// get_current_context() resolves the post-detail route plus the
				// whole space family (it remaps the space slug for the bare
				// listing, members, roadmap, moderation, edit and new-post
				// surfaces). Free must defer on every one of those or the page
				// gets a duplicate og:title/og:url set — the space-page dupe
				// reported in 1.5.0. Any route NOT in this list (home, category,
				// tag, search, leaderboard, …) has no Pro emitter, so free stays
				// the single source there.
				$seo_pro_handles = array( 'post', 'space', 'space-members', 'space-roadmap', 'space-moderation', 'edit-space', 'new-post' );
				$skip_baseline   = $seo_pro_active && in_array( $data['route'], $seo_pro_handles, true );

				$site_name    = get_bloginfo( 'name' );
				$base         = \Jetonomy\base_url();
				$desc         = '';
				$title        = '';
				$url          = '';
				$image        = '';
				$image_alt    = '';
				$og_type      = 'website';
				$twitter_card = 'summary';
				$article_meta = array(); // author / published_time / section — only for post route.
				$oembed_url   = '';
				$noindex      = false; // Thin / private / auth-required surface.

				switch ( $data['route'] ) {
					case 'home':
						$title     = community_home_name();
						$desc      = __( 'Join our community discussions, Q&A, and more.', 'jetonomy' );
						$url       = $base . '/';
						$image_alt = $site_name;
						break;
					case 'category':
						$title = self::seo_display_name( 'category', (string) $data['slug'], ucfirst( str_replace( '-', ' ', (string) $data['slug'] ) ) );
						/* translators: 1: plural space label, 2: category name, 3: site title, 4: singular category label. */
						$desc      = sprintf( __( '%1$s in the %2$s %4$s on %3$s.', 'jetonomy' ), \Jetonomy\space_label( true ), $title, $site_name, \Jetonomy\jetonomy_label( 'category', false, true ) );
						$url       = route_url( 'category', (string) $data['slug'] );
						$image_alt = $title;
						break;
					case 'space':
					case 'space-members':
					case 'space-roadmap':
					case 'space-moderation':
						$space = \Jetonomy\Models\Space::find_by_slug( (string) $data['slug'] );
						// A space the viewer may not see by name gets the <head>
						// of a missing space: no title/desc/og/image.
						if ( $space && \Jetonomy\Models\Space::name_withheld_from_viewer( $space, get_current_user_id() ) ) {
							$space = null;
						}
						if ( $space ) {
							$is_private = ! empty( $space->visibility ) && 'public' !== $space->visibility;

							// Feed auto-discovery for readers/browsers (1.5.0).
							if ( 'space' === $data['route'] ) {
								\Jetonomy\Feed::discovery_link( $space );
							}
							$title     = $space->title;
							$desc      = wp_strip_all_tags( $space->description ?? '' );
							$image     = $space->cover_image ?? '';
							$image_alt = $space->title;

							switch ( $data['route'] ) {
								case 'space-members':
									$title = $space->title . ' — ' . \Jetonomy\jetonomy_label( 'member', true );
									/* translators: 1: plural member label, 2: space title, 3: singular space label, 4: site title. */
									$desc = sprintf( __( '%1$s of the %2$s %3$s on %4$s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true ), $space->title, \Jetonomy\space_label( false, true ), $site_name );
									$url  = route_url( 'space-members', $space->slug );
									break;
								case 'space-roadmap':
									$title = $space->title . ' — ' . __( 'Roadmap', 'jetonomy' );
									/* translators: 1: space title, 2: singular space label, 3: site title. */
									$desc = sprintf( __( 'Roadmap for the %1$s %2$s on %3$s.', 'jetonomy' ), $space->title, \Jetonomy\space_label( false, true ), $site_name );
									$url  = route_url( 'space-roadmap', $space->slug );
									break;
								case 'space-moderation':
									$title = $space->title . ' — ' . __( 'Moderation', 'jetonomy' );
									/* translators: %s: site title. */
									$desc    = sprintf( __( 'Moderation queue for %s.', 'jetonomy' ), $space->title );
									$url     = route_url( 'space-moderation', $space->slug );
									$noindex = true; // Mod tools never indexed.
									break;
								default:
									$url = route_url( 'space', $space->slug );
							}

							if ( $is_private ) {
								$noindex = true; // Private space — no public crawl.
							}
						}
						break;
					case 'post':
						$post = \Jetonomy\Models\Post::find_by_slug( (string) $data['slug'] );
						// Same permission gate as single-post.php — without this, the meta
						// description, OG tags, article:* metadata, and oEmbed discovery URL
						// for a private topic leak into every non-author response's <head>
						//
						// can_render_post_text() (not can_read_post()) because the <head> is
						// also where a BLOCKED author's words were still arriving: the body
						// read "Content hidden — you blocked this user" while <title>,
						// og:title and — worst — meta description (the whole post body) sat
						// in the same response. Nulling $post falls through to the generic
						// community title, which is what a viewer who blocked the author
						// should get. A guest/crawler blocks nobody, so their <head> is
						// byte-identical to before (1.8.0).
						if ( $post && ! \Jetonomy\Permissions\Permission_Engine::can_render_post_text( get_current_user_id(), $post ) ) {
							$post = null;
						}
						if ( $post ) {
							$space        = \Jetonomy\Models\Space::find( (int) $post->space_id );
							$title        = $post->title;
							$desc         = ! empty( $post->content_plain )
								? wp_strip_all_tags( (string) $post->content_plain )
								: wp_strip_all_tags( (string) $post->content );
							$desc         = trim( preg_replace( '/\s+/', ' ', $desc ) );
							$url          = route_url( 'post', ( $space->slug ?? '' ), $post->slug );
							$og_type      = 'article';
							$twitter_card = 'summary_large_image';
							$image_alt    = $post->title;

							if ( preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/i', (string) $post->content, $m ) ) {
								$image = html_entity_decode( $m[1] ); // decode-ok: an image URL, printed only through esc_url() in og:image.
							}

							// jt_user_profiles.display_name is never written by free or
							// Pro, so the branch that preferred it was dead and only
							// made this read disagree with every other byline.
							// Author::for_display() masks an anonymous topic the same way the
							// byline does; a masked author (id 0) emits no author meta at all.
							$jt_display                             = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
							$author_name                            = $jt_display['id'] > 0 ? $jt_display['name'] : '';
							$article_meta['article:author']         = $author_name;
							$article_meta['article:published_time'] = ! empty( $post->created_at )
								? gmdate( 'c', strtotime( (string) $post->created_at ) )
								: '';
							$article_meta['article:modified_time']  = ! empty( $post->updated_at )
								? gmdate( 'c', strtotime( (string) $post->updated_at ) )
								: '';
							$article_meta['article:section']        = $space->title ?? '';

							$oembed_url = add_query_arg(
								array(
									'url'    => rawurlencode( $url ),
									'format' => 'json',
								),
								rest_url( 'jetonomy/v1/oembed' )
							);

							if ( $space && ! empty( $space->visibility ) && 'public' !== $space->visibility ) {
								$noindex = true;
							}
						}
						break;
					case 'profile':
						$user = \Jetonomy\profile_user( (string) $data['slug'] );
						if ( $user ) {
							$profile = \Jetonomy\Models\UserProfile::find_by_user( (int) $user->ID );
							$bio     = $profile && ! empty( $profile->bio ) ? (string) $profile->bio : ''; // Plain text; esc_attr() at emit time.
							$title   = user_display_name( $user );
							/* translators: 1: user login, 2: site title. */
							$desc      = $bio !== '' ? $bio : sprintf( __( 'Community profile for @%1$s on %2$s.', 'jetonomy' ), \Jetonomy\user_handle( $user ), $site_name );
							$url       = \Jetonomy\get_profile_url( (int) $user->ID );
							$image     = (string) get_avatar_url( $user->ID, array( 'size' => 256 ) );
							$image_alt = user_display_name( $user );
						}
						// Settings > SEO > "Noindex member profiles". This branch
						// never read the setting: Schema_Markup emitted the tag
						// for profiles instead, so the two SEO surfaces owned half
						// the decision each. Now both robots decisions live here,
						// beside every other route's.
						$noindex = ! empty( \Jetonomy\seo_settings()['seo_noindex_profiles'] );
						break;
					case 'tag':
						$title = '#' . self::seo_display_name( 'tag', (string) $data['slug'], (string) $data['slug'] );
						/* translators: 1: tag name, 2: site title. */
						$desc      = sprintf( __( 'Discussions tagged %1$s on %2$s.', 'jetonomy' ), $title, $site_name );
						$url       = route_url( 'tag', (string) $data['slug'] );
						$image_alt = $title;
						break;
					case 'leaderboard':
						/* translators: %s: plural member label. */
						$title = sprintf( __( 'Top %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) );
						/* translators: 1: site title, 2: plural member label, lowercase. */
						$desc      = sprintf( __( 'Top contributors and most-helpful %2$s on %1$s.', 'jetonomy' ), $site_name, \Jetonomy\jetonomy_label( 'member', true, true ) );
						$url       = route_url( 'leaderboard' );
						$image_alt = $site_name;
						break;
					case 'search':
						$title = __( 'Search the community', 'jetonomy' );
						/* translators: 1: site title, 2: plural reply label, lowercase, 3: plural member label, lowercase. */
						$desc      = sprintf( __( 'Search discussions, %2$s, %3$s, and tags on %1$s.', 'jetonomy' ), $site_name, \Jetonomy\jetonomy_label( 'reply', true, true ), \Jetonomy\jetonomy_label( 'member', true, true ) );
						$url       = route_url( 'search' );
						$image_alt = $site_name;
						// Honour the owner's choice. This was hard-coded true, so
						// Settings > SEO > "Noindex search pages" visibly saved and
						// changed nothing - the tag stayed in the head either way.
						// Schema_Markup::…:56 already read the setting, so the two
						// SEO surfaces disagreed about the same key. Default stays
						// ON (search results are thin/duplicate); seo_settings()
						// supplies that default, so an owner who never touched the
						// box is unaffected.
						$noindex = ! empty( \Jetonomy\seo_settings()['seo_noindex_search'] );
						break;
					case 'moderation':
						$title = __( 'Moderation Queue', 'jetonomy' );
						/* translators: %s: site title. */
						$desc      = sprintf( __( 'Moderation queue for %s.', 'jetonomy' ), $site_name );
						$url       = route_url( 'moderation' );
						$image_alt = $site_name;
						$noindex   = true; // Admin tooling.
						break;
					case 'new-post':
						$slug = (string) $data['slug'];
						// Same title the <title> tag uses — and the space's real
						// name via seo_display_name(), not a slug the owner may
						// have renamed away from.
						$title = self::compose_route_title( $slug, ucfirst( str_replace( '-', ' ', $slug ) ) );
						/* translators: %s: site title. */
						$desc      = sprintf( __( 'Compose a new discussion on %s.', 'jetonomy' ), $site_name );
						$url       = '' !== $slug ? route_url( 'new-post', $slug ) : $base . '/new/';
						$image_alt = $site_name;
						$noindex   = true; // Composer page.
						break;
					case 'notifications':
						$title     = __( 'Notifications', 'jetonomy' );
						$desc      = __( 'Your community notifications.', 'jetonomy' );
						$url       = route_url( 'notifications' );
						$image_alt = $site_name;
						$noindex   = true; // Personal logged-in view.
						break;
					case 'edit-profile':
						$title     = __( 'Edit profile', 'jetonomy' );
						$desc      = __( 'Edit your community profile.', 'jetonomy' );
						$url       = route_url( 'edit-profile', 'me' );
						$image_alt = $site_name;
						$noindex   = true; // Logged-in form.
						break;
					case 'invite':
						$title = __( 'You are invited', 'jetonomy' );
						/* translators: %s: site title. */
						$desc      = sprintf( __( 'Accept your community invite to %s.', 'jetonomy' ), $site_name );
						$url       = route_url( 'invite', (string) $data['slug'] );
						$image_alt = $site_name;
						$noindex   = true; // One-shot landing.
						break;
					case 'my-spaces':
						$title = __( 'Memberships', 'jetonomy' );
						/* translators: 1: plural space label, 2: plural space label, 3: site title. */
						$desc      = sprintf( __( '%1$s you run and %2$s you are part of on %3$s.', 'jetonomy' ), \Jetonomy\space_label( true ), \Jetonomy\space_label( true, true ), $site_name );
						$url       = route_url( 'my-spaces' );
						$image_alt = $site_name;
						$noindex   = true; // Logged-in personal view.
						break;
					case 'subscriptions':
						$title = __( 'My Subscriptions', 'jetonomy' );
						/* translators: 1: plural topic label, 2: plural space label (e.g. Spaces), 3: site name */
						$desc      = sprintf( __( '%1$s and %2$s you follow on %3$s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ), \Jetonomy\space_label( true, true ), $site_name );
						$url       = route_url( 'subscriptions' );
						$image_alt = $site_name;
						$noindex   = true; // Logged-in personal view.
						break;
					case 'new-space':
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						$title = sprintf( __( 'Create %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
						/* translators: 1: singular space label, 2: site title. */
						$desc      = sprintf( __( 'Start a new community %1$s on %2$s.', 'jetonomy' ), \Jetonomy\space_label( false, true ), $site_name );
						$url       = route_url( 'new-space' );
						$image_alt = $site_name;
						$noindex   = true; // Composer page.
						break;
					case 'edit-space':
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						$title = sprintf( __( 'Edit %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
						/* translators: %s: singular space label. */
						$desc      = sprintf( __( 'Edit your community %s settings.', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
						$url       = route_url( 'edit-space', (string) $data['slug'] );
						$image_alt = $site_name;
						$noindex   = true; // Logged-in editor view.
						break;
					case 'drafts':
						$title     = __( 'My drafts', 'jetonomy' );
						$desc      = __( 'Your saved drafts on the community.', 'jetonomy' );
						$url       = route_url( 'drafts' );
						$image_alt = $site_name;
						$noindex   = true; // Personal logged-in view.
						break;
					case 'bookmarks':
						$title     = __( 'My bookmarks', 'jetonomy' );
						$desc      = sprintf( /* translators: %s: plural topic label. */ __( '%s you have bookmarked on the community.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ) );
						$url       = route_url( 'bookmarks' );
						$image_alt = $site_name;
						$noindex   = true; // Personal logged-in view.
						break;
				}

				$jt_seo_settings = get_option( 'jetonomy_settings', array() );
				$image           = \Jetonomy\share_image( $image );
				if ( '' === $image_alt && '' !== $title ) {
					$image_alt = $title;
				}

				/**
				 * Filter the SEO meta payload — lets Pro extensions or themes
				 * mutate any value before emission, e.g. swap in a per-space
				 * og:image, force a noindex on a paginated tail, or rewrite
				 * the canonical for sort/filter param normalisation.
				 *
				 * @param array $payload {
				 *     @type string $title         OG/Twitter title.
				 *     @type string $desc          Meta description (≤160 char clip applied at emit time).
				 *     @type string $url           Canonical / og:url.
				 *     @type string $image         og:image URL.
				 *     @type string $image_alt     og:image:alt text.
				 *     @type string $og_type       og:type (default 'website').
				 *     @type string $twitter_card  twitter:card (default 'summary').
				 *     @type bool   $noindex       Whether to emit robots noindex.
				 *     @type array  $article_meta  article:* meta keyed by property.
				 * }
				 * @param array $data Route data (route, slug, etc.).
				 */
				$payload      = apply_filters(
					'jetonomy_seo_meta',
					compact( 'title', 'desc', 'url', 'image', 'image_alt', 'og_type', 'twitter_card', 'noindex', 'article_meta' ),
					$data
				);
				$title        = (string) ( $payload['title'] ?? '' );
				$desc         = (string) ( $payload['desc'] ?? '' );
				$url          = (string) ( $payload['url'] ?? '' );
				$image        = (string) ( $payload['image'] ?? '' );
				$image_alt    = (string) ( $payload['image_alt'] ?? '' );
				$og_type      = (string) ( $payload['og_type'] ?? 'website' );
				$twitter_card = (string) ( $payload['twitter_card'] ?? 'summary' );
				$noindex      = (bool) ( $payload['noindex'] ?? false );
				$article_meta = (array) ( $payload['article_meta'] ?? array() );

				// Robots goes through core's wp_robots filter, not a hand-rolled
				// <meta> echo. Two places printed that tag - here and
				// Schema_Markup - so a noindexed route emitted it TWICE, which
				// every site-audit tool flags as a warning the owner then asks
				// support about. The filter also MERGES with core's own
				// directives (max-image-preview:large) into one tag instead of
				// competing with them, and lets an SEO plugin or a site owner
				// adjust the value the normal way.
				//
				// Registered from here rather than at boot because the decision
				// is per route and lives in this payload. render() runs during
				// template_include, well before wp_head fires wp_robots(), so the
				// filter is always in place in time.
				if ( $noindex ) {
					add_filter(
						'wp_robots',
						static function ( array $robots ): array {
							$robots['noindex'] = true;
							$robots['follow']  = true;
							return $robots;
						}
					);
				}

				if ( ! $skip_baseline ) {
					if ( '' !== $desc ) {
						echo '<meta name="description" content="' . esc_attr( mb_substr( $desc, 0, 160 ) ) . '">' . "\n";
					}
					if ( '' !== $title ) {
						echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . "\n";
						echo '<meta property="og:description" content="' . esc_attr( mb_substr( $desc, 0, 200 ) ) . '">' . "\n";
						echo '<meta property="og:url" content="' . esc_url( $url ) . '">' . "\n";
						echo '<meta property="og:type" content="' . esc_attr( $og_type ) . '">' . "\n";
						echo '<meta property="og:site_name" content="' . esc_attr( $site_name ) . '">' . "\n";
						if ( '' !== $image ) {
							echo '<meta property="og:image" content="' . esc_url( $image ) . '">' . "\n";
							echo '<meta property="og:image:alt" content="' . esc_attr( $image_alt ) . '">' . "\n";
						}
						foreach ( $article_meta as $prop => $value ) {
							if ( '' !== (string) $value ) {
								echo '<meta property="' . esc_attr( (string) $prop ) . '" content="' . esc_attr( (string) $value ) . '">' . "\n";
							}
						}
						echo '<meta name="twitter:card" content="' . esc_attr( $twitter_card ) . '">' . "\n";
						$jt_twitter_handle = isset( $jt_seo_settings['seo_twitter_handle'] ) ? trim( (string) $jt_seo_settings['seo_twitter_handle'] ) : '';
						if ( '' !== $jt_twitter_handle ) {
							if ( '@' !== substr( $jt_twitter_handle, 0, 1 ) ) {
								$jt_twitter_handle = '@' . $jt_twitter_handle;
							}
							echo '<meta name="twitter:site" content="' . esc_attr( $jt_twitter_handle ) . '">' . "\n";
						}
						echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '">' . "\n";
						echo '<meta name="twitter:description" content="' . esc_attr( mb_substr( $desc, 0, 200 ) ) . '">' . "\n";
						if ( '' !== $image ) {
							echo '<meta name="twitter:image" content="' . esc_url( $image ) . '">' . "\n";
							echo '<meta name="twitter:image:alt" content="' . esc_attr( $image_alt ) . '">' . "\n";
						}
					}
					if ( '' !== $url ) {
						echo '<link rel="canonical" href="' . esc_url( $url ) . '">' . "\n";
					}
				}

				if ( $oembed_url ) {
					echo '<link rel="alternate" type="application/json+oembed" href="' . esc_url( $oembed_url ) . '" title="' . esc_attr( $title ) . '">' . "\n";
				}
			},
			// Priority 0, not 1. The route's noindex decision is expressed by
			// adding a wp_robots filter, and core runs wp_robots() on wp_head at
			// priority 1 - registered in default-filters.php at load time, so at
			// equal priority core wins and our filter arrives after the tag has
			// already been printed. 0 is the only value that lets the decision
			// reach the tag core emits.
			0
		);
	}

	/**
	 * Clear a topic's "new replies" pill for the logged-in viewer.
	 *
	 * 1.4.0 C.5: records the latest reply id (or 0 if no replies yet), so the
	 * space view stops flagging the thread. Guests have no read state.
	 */
	private static function maybe_mark_post_read( array $data ): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || 'post' !== $data['route'] || empty( $data['slug'] ) ) {
			return;
		}

		$post = \Jetonomy\Models\Post::find_by_slug( $data['slug'] );
		if ( ! $post ) {
			return;
		}

		$latest_reply_id = (int) ( $post->last_reply_id ?? 0 );
		if ( 0 === $latest_reply_id && (int) $post->reply_count > 0 ) {
			$latest_reply_id = (int) \Jetonomy\Models\Reply::latest_id_for_post( (int) $post->id );
		}
		\Jetonomy\Models\ReadStatus::mark_read( $user_id, (int) $post->id, $latest_reply_id );
	}

	/**
	 * The ban that keeps a member out of a topic everyone else may read.
	 *
	 * A member banned from a public space cannot read its topics, but the
	 * topic itself is public, so answering "not found" only confuses them. The
	 * topic route answers 403 and the view shows this message instead, the
	 * same one the space page shows. Null when the viewer is not space-banned
	 * or the topic would stay unreadable to them without the ban (private
	 * space, private or unpublished topic, concealed category): those keep
	 * the 404.
	 *
	 * @param object $post    Topic row.
	 * @param int    $user_id Viewer.
	 * @return \WP_Error|null
	 */
	public static function topic_ban_error( object $post, int $user_id ): ?\WP_Error {
		$space_id = (int) $post->space_id;
		if ( $user_id <= 0 || ! \Jetonomy\Models\Restriction::is_space_banned( $user_id, $space_id ) ) {
			return null;
		}
		$space = \Jetonomy\Models\Space::find( $space_id );
		if ( ! $space || 'public' !== ( $space->visibility ?? '' ) || 'publish' !== (string) ( $post->status ?? 'publish' ) || ! empty( $post->is_private ) || \Jetonomy\Models\Space::concealed_from_viewer( $space, $user_id ) ) {
			return null;
		}
		return \Jetonomy\Permissions\Permission_Engine::restriction_error( $user_id, 'read', $space_id );
	}

	/**
	 * Pre-flight 404 check — runs BEFORE get_header() sends HTTP headers.
	 *
	 * This ensures that non-existent spaces, posts, users, and tags return
	 * a proper 404 HTTP status code rather than 200.
	 */
	private static function maybe_set_404( array $data ): void {
		$slug    = $data['slug'] ?? '';
		$missing = false;

		switch ( $data['route'] ) {
			case 'moderation':
				// The view also says "no permission", but only after the theme has started output, when a classic theme
				// has already sent a 200. Decide the status here, before any output, so every theme answers 403.
				$mod_viewer = get_current_user_id();
				if ( $mod_viewer > 0
					&& ! \Jetonomy\Moderation\Moderation_Permissions::can_view_admin_dashboard( $mod_viewer )
					&& ! \Jetonomy\Moderation\Moderation_Permissions::can_view_any_queue( $mod_viewer ) ) {
					status_header( 403 );
				}
				break;

			case 'space':
			case 'space-members':
			case 'space-roadmap':
			case 'space-moderation':
				if ( $slug ) {
					$space = \Jetonomy\Models\Space::find_by_slug( $slug );
					// A hidden space answers 404 to non-members — its existence
					// is concealed, same as the view templates render. Missing and concealed are indistinguishable.
					if ( ! $space || \Jetonomy\Models\Space::concealed_from_viewer( $space, get_current_user_id() ) ) {
						$missing = true;
					}
					// The view also refuses a viewer who may not moderate this space, but only after the theme has
					// started output (a 200 on block themes): decide the status before output, as for /mod/.
					if ( ! $missing && 'space-moderation' === $data['route'] && get_current_user_id() > 0
						&& ! \Jetonomy\Moderation\Moderation_Permissions::can_view_space_queue( get_current_user_id(), (int) $space->id ) ) {
						status_header( 403 );
					}
				}
				break;

			case 'post':
				if ( $slug ) {
					$post = \Jetonomy\Models\Post::find_by_slug( $slug );
					// can_read_post() is the authoritative read decision: it owns the status gate, the
					// per-post privacy gate and the space gate, including a space concealed by its
					// category. Deciding the status here keeps an unreadable post from rendering
					// "Post not found" under HTTP 200 (a soft 404 search engines index); the
					// in-template gates run after the theme has begun output, which is why the
					// status is decided here.
					if ( ! $post || ! \Jetonomy\Permissions\Permission_Engine::can_read_post( get_current_user_id(), $post ) ) {
						if ( $post && self::topic_ban_error( $post, get_current_user_id() ) ) {
							// A public topic is no secret: say it is a ban, not that it is gone.
							status_header( 403 );
							break;
						}
						$missing = true;
					}
				}
				break;

			case 'profile':
				if ( $slug && ! \Jetonomy\profile_user( $slug ) ) {
					$missing = true;
				}
				break;

			case 'tag':
				if ( $slug && ! \Jetonomy\Models\Tag::find_by_slug( $slug ) ) {
					$missing = true;
				}
				break;

			case 'category':
				if ( $slug && ! \Jetonomy\Models\Category::find_by_slug( $slug ) ) {
					$missing = true;
				}
				break;

			case 'invite':
				// The landing page explains an unknown or used-up link; the status
				// tells crawlers and link checkers the same (404 unknown, 410 expired).
				$invite = '' !== $slug ? \Jetonomy\Models\InviteLink::find_by_token( $slug ) : null;
				if ( ! $invite || ! \Jetonomy\Models\Space::find( (int) $invite->space_id ) ) {
					status_header( 404 );
				} elseif ( ! \Jetonomy\Models\InviteLink::is_valid( $invite ) ) {
					status_header( 410 );
				}
				break;
		}

		// The flag gives a concealed page the same title as a missing one; a title
		// built from the slug, or a neutral label only for real-but-hidden content,
		// would tell a visitor which is which.
		if ( $missing ) {
			status_header( 404 );
			self::$not_found = true;
		}
	}

	/**
	 * Crumbs held back until the view opens <main> (inside_main placement).
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private static ?array $deferred_crumbs = null;

	/**
	 * Print the breadcrumb trail where the view calls this (just before
	 * <main>), or hold it for breadcrumb_in_main() when the site moved it
	 * inside the main landmark.
	 *
	 * @param array<int,array<string,mixed>> $crumbs Crumbs, each with label and optional url.
	 */
	public static function breadcrumb( array $crumbs ): void {
		/**
		 * Where the community breadcrumb trail renders.
		 *
		 * 'before_main' (default) prints it above the page's <main> landmark;
		 * 'inside_main' prints it as the first thing inside <main>, for themes
		 * whose layout styles the main region. Deliberately a filter, not a
		 * setting: it is a per-theme layout choice.
		 *
		 * @since 2.0.1
		 *
		 * @param string                         $placement 'before_main' or 'inside_main'.
		 * @param array<int,array<string,mixed>> $crumbs    The trail for this page.
		 */
		if ( 'inside_main' === apply_filters( 'jetonomy_breadcrumb_placement', 'before_main', $crumbs ) ) {
			self::$deferred_crumbs = $crumbs;
			return;
		}
		self::partial( 'breadcrumb', array( 'crumbs' => $crumbs ) );
	}

	/**
	 * Print a trail breadcrumb() held back; called right after <main> opens.
	 */
	public static function breadcrumb_in_main(): void {
		if ( null === self::$deferred_crumbs ) {
			return;
		}
		$crumbs                = self::$deferred_crumbs;
		self::$deferred_crumbs = null;
		self::partial( 'breadcrumb', array( 'crumbs' => $crumbs ) );
	}

	/**
	 * Helper to load a partial template.
	 */
	public static function partial( string $name, array $args = array() ): void {
		$theme_path  = get_stylesheet_directory() . '/jetonomy/partials/' . $name . '.php';
		$plugin_path = JETONOMY_DIR . 'templates/partials/' . $name . '.php';

		$path = file_exists( $theme_path ) ? $theme_path : $plugin_path;

		if ( file_exists( $path ) ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Template rendering: expose $args as locals to the included template.
			extract( $args, EXTR_SKIP );
			include $path;
		}
	}

	/**
	 * Translated strings for the community app (view.js), shared by the full
	 * community pages and every embed that loads the same module (the compose
	 * block and shortcode), so an embed never falls back to English.
	 *
	 * @return array<string, string|array<string, string>>
	 */
	public static function app_i18n(): array {
		return array(
			'voteRecorded'          => __( 'Vote added', 'jetonomy' ),
			'voteRemoved'           => __( 'Vote removed', 'jetonomy' ),
			'statusUpdated'         => __( 'Roadmap status updated', 'jetonomy' ),
			'accepted'              => __( 'Accepted', 'jetonomy' ),
			'reply'                 => \Jetonomy\jetonomy_label( 'reply' ),
			'cancel'                => __( 'Cancel', 'jetonomy' ),
			'save'                  => __( 'Save', 'jetonomy' ),
			'saving'                => __( 'Saving...', 'jetonomy' ),
			'failedSave'            => __( 'Failed to save.', 'jetonomy' ),
			'networkError'          => __( 'Network error. Please try again.', 'jetonomy' ),
			'follow'                => __( 'Follow', 'jetonomy' ),
			'following'             => __( 'Following', 'jetonomy' ),
			/* translators: %s: the name of what is followed: a space or category name, or the space label. */
			'followingSpace'        => sprintf( __( 'Following %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
			/* translators: %s: the unfollowed space or topic title. */
			'unfollowedSpace'       => sprintf( __( 'Unfollowed %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
			'followingCategory'     => __( 'Following', 'jetonomy' ),
			'unfollowedCategory'    => __( 'Unfollowed', 'jetonomy' ),
			/* translators: 1: the singular category label, lowercase. */
			'followedViaCategory'   => sprintf( __( 'You follow this through its %1$s. Unfollow the %1$s to stop.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) ),
			// Leave-space confirm (actions.leaveSpace).
			/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
			'leaveSpace'            => sprintf( __( 'Leave %s', 'jetonomy' ), \Jetonomy\space_label() ),
			'confirmLeaveSpace'     => __( 'Leave?', 'jetonomy' ),
			/* translators: %s: the title of the space being left. */
			'confirmLeaveNamed'     => __( 'Leave %s?', 'jetonomy' ),
			// The second sentence follows the space's join policy, so a member
			// leaving an approval or invite-only space is not told they can
			// walk back in.
			'leaveRejoin'           => array(
				'open'     => __( 'You can rejoin at any time.', 'jetonomy' ),
				'approval' => __( 'To rejoin, you will need to request again.', 'jetonomy' ),
				'invite'   => __( 'You will need a new invitation to rejoin.', 'jetonomy' ),
			),
			'leave'                 => __( 'Leave', 'jetonomy' ),
			'leaveSpaceFailed'      => __( 'Could not leave. Please try again.', 'jetonomy' ),
			'copyLink'              => __( 'Copy link', 'jetonomy' ),
			'bookmark'              => __( 'Bookmark', 'jetonomy' ),
			'bookmarked'            => __( 'Bookmarked', 'jetonomy' ),
			'bookmarkRemoved'       => __( 'Bookmark removed', 'jetonomy' ),
			'reportPrompt'          => __( 'Why are you reporting it?', 'jetonomy' ),
			'reportedThankYou'      => __( 'Reported. Thank you.', 'jetonomy' ),
			// The report dialog's reasons: the moderation queue's own list.
			'reportReasons'         => \Jetonomy\Models\Flag::reason_labels(),
			/* translators: %s: maximum number of characters. */
			'reportDetails'         => sprintf( __( 'Add details (optional, up to %s characters)', 'jetonomy' ), number_format_i18n( \Jetonomy\Models\Flag::DESCRIPTION_MAX ) ),
			'reportDetailsMax'      => \Jetonomy\Models\Flag::DESCRIPTION_MAX,
			'reportSubmit'          => __( 'Report', 'jetonomy' ),
			'reportChooseReason'    => __( 'Choose a reason.', 'jetonomy' ),
			'failedReport'          => __( 'Failed to submit report.', 'jetonomy' ),
			// Scoped, to match the "Pin to space" control. Pro can pin to
			// the whole community, so an unqualified "Post pinned" leaves
			// a moderator unsure which of the two just happened.
			'postPinned'            => __( 'Pinned here', 'jetonomy' ),
			'postUnpinned'          => __( 'Unpinned', 'jetonomy' ),
			'failedPin'             => __( 'Failed to toggle pin.', 'jetonomy' ),
			'confirmDeletePost'     => __( 'Are you sure you want to delete it?', 'jetonomy' ),
			'confirmDeleteReply'    => __( 'Are you sure you want to delete it?', 'jetonomy' ),
			'failedDelete'          => __( 'Failed to delete.', 'jetonomy' ),
			/* translators: 1: singular topic label, 2: singular space label the site owner configured. */
			'moveTopicTitle'        => sprintf( __( 'Move %1$s to another %2$s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ), \Jetonomy\space_label( false, true ) ),
			/* translators: %s: the singular topic label the site owner configured. */
			'topicMoved'            => sprintf( __( '%s moved successfully.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
			/* translators: %s: the singular topic label the site owner configured. */
			'moveFailed'            => sprintf( __( 'Failed to move %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			/* translators: %s: the singular topic label the site owner configured. */
			'mergeTopicTitle'       => sprintf( __( 'Merge into another %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			/* translators: %s: the plural reply label, lowercase (e.g. replies). */
			'confirmMerge'          => sprintf( __( 'Merge it into the selected one? Its post, %s, votes and followers move there and it goes to the trash.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
			/* translators: %s: the plural topic label the site owner configured. */
			'topicMerged'           => sprintf( __( '%s merged successfully.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ) ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'mergeFailed'           => sprintf( __( 'Failed to merge %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ),
			// Says what the action DOES, not just what it needs. Split is a
			// MOVE: the reply is removed from this thread and becomes the
			// opening post of a new one. The prompt asked only for a title,
			// so moderators used it expecting a copy and members watched a
			// reply vanish. Merge has warned about its own destructiveness
			// since 1.4.0; this is the same courtesy.
			'splitReplyTitle'       => __( 'It will be MOVED out and become the first post of a new one. Title:', 'jetonomy' ),
			/* translators: %s: the singular reply label (e.g. Reply). */
			'replySplit'            => sprintf( __( '%s moved to a new discussion.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
			/* translators: %s: the singular reply label the site owner configured. */
			'splitFailed'           => sprintf( __( 'Failed to split %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
			/* translators: %s: name of the member being replied to. */
			'replyingTo'            => __( 'Replying to %s', 'jetonomy' ), // jt-terms-ok: verb.
			'thisMember'            => __( 'this person', 'jetonomy' ),
			/* translators: %s: what to show: a sidebar widget name (e.g. Trending), or a count with the reply label (e.g. "3 answers"). */
			'showCount'             => __( 'Show %s', 'jetonomy' ),
			/* translators: %s: the singular reply label the site owner configured (lowercase). */
			'cancelReply'           => sprintf( __( 'Cancel %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
			'posting'               => __( 'Posting...', 'jetonomy' ),
			/* translators: %s: the plural reply label the site owner renamed, lowercase. */
			'newRepliesRenamed'     => sprintf( __( 'More %s. Click to refresh.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
			'linkCopied'            => __( 'Link copied', 'jetonomy' ),
			/* translators: %s: the singular Space label, lowercase. jt-terms-ok: translator note, not shown */
			'followAllConfirm'      => sprintf( __( 'Follow every %s you can read? You will get notifications for new topics in each. You can unfollow any of them later.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
			/* translators: %s: the plural Space label, lowercase. jt-terms-ok: translator note, not shown */
			'followAllQueued'       => sprintf( __( 'Following your %s. This takes a moment; reload to see the list.', 'jetonomy' ), \Jetonomy\space_label( true, true ) ),
			'followAllFailed'       => __( 'Could not follow them. Please try again.', 'jetonomy' ),
			'linkCopyFailed'        => __( 'Could not copy the link. Copy it from the address bar.', 'jetonomy' ),
			/* translators: %s: the singular topic label the site owner configured. */
			'titleRequired'         => sprintf( __( 'Please enter a title for your %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			'bodyRequired'          => __( 'Please add some details before posting.', 'jetonomy' ),
			'editEmpty'             => __( 'Add some text before saving.', 'jetonomy' ),
			'loginRequired'         => __( 'Please sign in to use this.', 'jetonomy' ),
			// Pro Private Messaging composer (consumed by jetonomy-pro/assets/js/pro-view.js).
			'messageSending'        => __( 'Sending...', 'jetonomy' ),
			'messageSend'           => __( 'Send', 'jetonomy' ),
			'messageSendFailed'     => __( 'Failed to send. Please try again.', 'jetonomy' ),
			/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
			'noMessageMatches'      => sprintf( __( 'No matches. You can only message people who share at least one %s with you.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
			'recipientRequired'     => __( 'Please enter a recipient.', 'jetonomy' ),
			/* translators: %s: the username that was not found. */
			'userNotFound'          => __( 'User not found: %s', 'jetonomy' ),
			// Pro Private Messaging — conversation actions (kebab menu).
			'muteFailed'            => __( 'Could not update mute setting.', 'jetonomy' ),
			'archiveFailed'         => __( 'Could not archive the conversation.', 'jetonomy' ),
			'leaveFailed'           => __( 'Could not leave the conversation.', 'jetonomy' ),
			'blockFailed'           => __( 'Could not update block setting.', 'jetonomy' ),
			'confirmLeave'          => __( 'Leave this conversation? You will not receive new messages.', 'jetonomy' ),
			'confirmBlock'          => __( 'Block this user? They will no longer be able to message you here.', 'jetonomy' ),
			// moderation flag toasts + profile-save failure (consumed by view.js via state.i18n).
			'contentRemoved'        => __( 'Content removed', 'jetonomy' ),
			'flagDismissed'         => __( 'Flag dismissed', 'jetonomy' ),
			'failed'                => __( 'Failed', 'jetonomy' ),
			'failedSaveProfile'     => __( 'Failed to save profile.', 'jetonomy' ),
			'markReadFailed'        => __( 'Could not mark notifications as read. Check your connection and try again.', 'jetonomy' ),
			'schedule'              => __( 'Schedule', 'jetonomy' ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'editPost'              => sprintf( __( 'Edit %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'editReply'             => sprintf( __( 'Edit %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
			'unaccepted'            => __( 'Marked as unanswered', 'jetonomy' ),
			// 1.4.4 i18n sweep — keys view.js reads via state.i18n that were
			// missing here, so they always rendered the English fallback even
			// on a translated locale.
			'voteFailed'            => __( 'Vote failed.', 'jetonomy' ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'chooseSpace'           => sprintf( __( 'Choose the %s first.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
			'draftSaved'            => __( 'Draft saved. You can find it in your profile under Drafts.', 'jetonomy' ),
			'saveDraft'             => __( 'Save Draft', 'jetonomy' ),
			'scheduleDateRequired'  => __( 'Please choose a publish date and time.', 'jetonomy' ),
			'failedTogglePrivate'   => __( 'Failed to change visibility.', 'jetonomy' ),
			/* translators: %s: the singular topic label the site owner configured. */
			'madePrivate'           => sprintf( __( '%s is now private', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
			/* translators: %s: the singular topic label the site owner configured. */
			'madePublic'            => sprintf( __( '%s is now public', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
			/* translators: %s: singular topic or reply label. */
			'pendingNotice'         => sprintf( __( 'Your %s is awaiting moderation and will appear once approved.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			/* translators: %s: singular topic or reply label. */
			'pendingReplyNotice'    => sprintf( __( 'Your %s is awaiting moderation and will appear once approved.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
			'reportPlaceholder'     => __( 'Describe the issue...', 'jetonomy' ),
			'reportReplyPrompt'     => __( 'Why are you reporting it?', 'jetonomy' ),
			'reportUserPrompt'      => __( 'Why are you reporting this user?', 'jetonomy' ),
			'reportUserPlaceholder' => __( 'Describe the issue...', 'jetonomy' ),
			/* translators: %s: the singular topic label the site owner configured. */
			'topicClosed'           => sprintf( __( '%s closed', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
			/* translators: %s: the singular topic label the site owner configured. */
			'topicReopened'         => sprintf( __( '%s reopened', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'failedClose'           => sprintf( __( 'Failed to update %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
			// Pro Polls strings consumed via state.i18n in pro-view.js.
			'failedSubmitVote'      => __( 'Failed to submit vote. Please try again.', 'jetonomy' ),
			// 1.6.1 i18n sweep - keys view.js reads via state.i18n that were
			// never injected, so they rendered the English fallback on every locale.
			'alreadyReported'       => __( 'You already reported this.', 'jetonomy' ),
			'draftPublished'        => __( 'Published.', 'jetonomy' ),
			'genericError'          => __( 'Could not publish.', 'jetonomy' ),
			// Threaded-reply toggle label (single-post.php); the count is
			// substituted client-side in the state.threadToggleLabel getter.
			/* translators: %s: the plural label of the item (the configured noun). */
			'hideReplies'           => sprintf( __( 'Hide %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
		);
	}

	/**
	 * The community app's translations as wp.i18n locale data.
	 *
	 * The app (view.js) is a script module and cannot take wp_set_script_translations(),
	 * so core's loader is pointed at the same file through a classic handle
	 * that is registered, never enqueued, and the result is passed in the
	 * page state; view.js hands it to wp.i18n.setLocaleData(). That gives
	 * _n() every plural form of the site's language (Polish, Russian, Arabic).
	 *
	 * @return array|null Locale data for the 'jetonomy' domain, or null.
	 */
	public static function app_locale_data(): ?array {
		if ( ! wp_script_is( 'jetonomy-view-l10n', 'registered' ) ) {
			wp_register_script( 'jetonomy-view-l10n', JETONOMY_URL . 'assets/js/view.js', array(), JETONOMY_VERSION, true );
		}
		$json = load_script_textdomain( 'jetonomy-view-l10n', 'jetonomy', JETONOMY_DIR . 'languages' );
		$data = $json ? json_decode( $json, true ) : null;
		return is_array( $data['locale_data']['messages'] ?? null ) ? $data['locale_data']['messages'] : null;
	}
}
