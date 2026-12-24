<?php
/**
 * URL router.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

class Router {

	/**
	 * `template_redirect` priority the route renders at.
	 *
	 * Late on purpose - see the note on the hook registration below. Kept well
	 * under PHP_INT_MAX so a site with a genuine reason to run after us still
	 * can.
	 */
	private const RENDER_PRIORITY = 9999;

	public function __construct() {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
		add_filter( 'request', array( $this, 'suppress_default_query' ) );
		// Claim our sitemap URLs before ANY other plugin can. The rewrite table
		// is not enough: an SEO plugin that answers at request time never
		// consults it. AIOSEO matches `^(.+)-sitemap\.xml$` on `parse_request`
		// at priority 10, so `community-sitemap.xml` looked to it like an object
		// type called "community" and it served its own 404 XML over ours
		// Priority 0 puts us ahead of that and of
		// anything else hooking parse_request or template_redirect.
		add_action( 'parse_request', array( $this, 'redirect_case_variant' ), 0 );
		add_action( 'parse_request', array( $this, 'claim_sitemap_request' ), 0 );
		add_action( 'parse_query', array( $this, 'correct_query_state' ), 1 );
		// The SEO Framework titles a page from its WP object. Our virtual routes
		// have none, so it printed "Untitled" plus a second og: set over ours
		// Jetonomy is the SEO source on its own routes;
		// a mapped front page (no jetonomy_route) stays with the SEO plugin.
		// Read early on purpose: TSF memoises this before template_include.
		add_filter(
			'the_seo_framework_query_supports_seo',
			static fn( $supported ) => '' !== (string) get_query_var( 'jetonomy_route' ) ? false : $supported
		);
		// Divi 5 builds its core CSS per queried post, and our routes have none,
		// so the theme header renders unstyled. Full static CSS on our routes only.
		add_filter(
			'divi_frontend_assets_dynamic_assets_utils_use_dynamic_assets',
			fn( $use ) => $this->is_route_request() ? false : $use
		);
		// Keep core off its 404 path for a resolved route. Our routes are
		// virtual, so the main query finds no posts and WP::handle_404() would
		// queue nocache_headers() - which assert_route_state() cannot take
		// back - and every page cache would skip the forum for logged-out
		// visitors. Logged-in requests still get no-cache from WP::send_headers().
		add_filter( 'pre_handle_404', array( $this, 'preempt_route_404' ), 10, 1 );

		// Announce "this URL is a real page" BEFORE any other handler looks.
		//
		// correct_query_state() already clears is_404 on parse_query, but
		// WP_Query::handle_404() runs after that and can set it again - e.g.
		// `?paged=2` on a route whose underlying main object is a single page.
		// While rendering happened at priority 10 the stale flag was harmless,
		// because the render cleared it on its way past. Now that the render
		// render last, every 404 handler in the 0-9998 window sees the flag
		// first: BuddyX Pro's buddyx_404_redirect() (priority 10) would 301 a
		// paginated Jetonomy URL straight to the theme's custom 404 page.
		//
		// So the not-404 assertion has to lead, and the render has to trail.
		add_action( 'template_redirect', array( $this, 'assert_route_state' ), 0 );
		add_action( 'template_redirect', array( $this, 'redirect_old_base_slug' ), 5 );

		// Rendering is a `template_include` FILTER, not a render-and-exit on
		// `template_redirect`.
		//
		// This is what core's own comment above the template_redirect hook tells
		// you to do: "if you use exit() or die(), no subsequent
		// template_redirect hooks will be run ... Instead, use the
		// template_include filter hook."
		//
		// A late template_redirect priority (say 9999) lets later callbacks on THAT
		// hook still refuse the request, but it cannot help a plugin that enforces
		// on `template_include` (e.g. at 999999).
		// WordPress fires template_redirect BEFORE template_include, so exiting
		// anywhere on the earlier hook means the later one never runs at all. No
		// priority on template_redirect can fix that; only moving hooks can.
		//
		// As a filter we return a template path and then get out of the way, so
		// every later template_include callback still runs and any of them can
		// replace our template with a maintenance page, a paywall or a
		// coming-soon screen. A higher-priority filter wins simply by returning
		// something else, which is the contract those plugins are written
		// against.
		add_filter( 'template_include', array( $this, 'maybe_render_route' ), self::RENDER_PRIORITY );

		// Feeds and the XML sitemap still emit on template_redirect: they are
		// not templates, they write their own content type and exit, and
		// template_include is never reached for them anyway. Core's own feeds
		// bypass template_include for the same reason.
		add_action( 'template_redirect', array( $this, 'handle_non_template_routes' ), self::RENDER_PRIORITY );
		// WP's canonical redirect would append a trailing slash to the extension-
		// less-looking /…-sitemap.xml URL (301 -> …/) before the sitemap emits.
		// Skip it for the sitemap route so the XML is served directly.
		add_filter( 'redirect_canonical', array( $this, 'skip_canonical_for_sitemap' ) );
		add_filter( 'redirect_canonical', array( $this, 'keep_unknown_address_in_community' ), 10, 2 );
		// Before core's redirect_canonical() (10): core returns before its filter when it has no page to guess.
		add_action( 'template_redirect', array( $this, 'open_community_for_half_address' ), 9 );

		// `add_rewrite_rule( …, 'top' )` only prepends against the rules that
		// exist WHEN IT RUNS, so 'top' is a last-writer-wins race, not a
		// guarantee. Yoast registers a catch-all `([^/]+?)-sitemap([0-9]+)?.xml$`
		// after our init:10, which landed ahead of ours and swallowed
		// /community-sitemap.xml into Yoast's own (non-existent) `community`
		// sitemap - a hard 404 on every site running an SEO plugin. Rank Math
		// and AIOSEO register the same shape. `rewrite_rules_array` sees the
		// fully assembled set after every registrant has had its turn, so
		// reordering here is the only placement that actually wins.
		add_filter( 'rewrite_rules_array', array( $this, 'prioritize_rules' ), 99 );
		// Yoast does not use rewrite_rules_array at all - it filters
		// `option_rewrite_rules`, injecting its dynamic rules every time the
		// option is READ, which is after any generation-time ordering we do.
		// So the read filter is the one that decides, and we have to run
		// later than its default priority to land in front.
		add_filter( 'option_rewrite_rules', array( $this, 'prioritize_rules' ), 99 );
	}

	/**
	 * Disable WordPress canonical redirects on the custom sitemap route.
	 *
	 * @param string|false $redirect_url The URL WP wants to redirect to.
	 * @return string|false
	 */
	public function skip_canonical_for_sitemap( $redirect_url ) {
		return 'sitemap' === get_query_var( 'jetonomy_route' ) ? false : $redirect_url;
	}

	/**
	 * Keep an unknown community address in the community.
	 *
	 * Core answers a 404 by guessing a page whose slug starts with the last segment, so /community/s/ opened
	 * a page beginning with "s". An address that is only the first half of a real one (/s/, /u/, /tag/,
	 * /category/, /invite/) goes to the community home, which lists the Spaces; anything else stays a 404.
	 *
	 * @param string|false $redirect_url  The URL WP wants to redirect to.
	 * @param string       $requested_url The requested URL.
	 * @return string|false
	 */
	public function keep_unknown_address_in_community( $redirect_url, $requested_url ) {
		$home = home_url( '/' . base_slug() . '/' );
		if ( ! is_404() || ! str_starts_with( (string) $requested_url, $home ) ) {
			return $redirect_url;
		}

		$rest = trim( (string) strtok( substr( $requested_url, strlen( $home ) ), '?' ), '/' );

		return in_array( $rest, array( 's', 'u', 'tag', 'category', 'invite' ), true ) ? $home : false;
	}

	/**
	 * Send an address that is only the first half of a real one to the community home, guess or no guess.
	 */
	public function open_community_for_half_address(): void {
		$home = $this->keep_unknown_address_in_community( false, home_url( '/' . ( $GLOBALS['wp']->request ?? '' ) ) );
		if ( $home ) {
			wp_safe_redirect( $home, 301 );
			exit;
		}
	}

	/**
	 * Is the community rendered on top of the site's real front page?
	 *
	 * True only for the "Community as homepage" setting on the front-page
	 * request itself. In that case a real WP page object backs the URL, so
	 * WordPress — and any SEO plugin — already owns its title/canonical/OG,
	 * and Jetonomy defers (see Template_Loader::set_seo_meta()).
	 */
	public function is_mapped_front_page(): bool {
		$settings = get_option( 'jetonomy_settings', array() );
		return ! empty( $settings['front_page'] ) && is_front_page();
	}

	/**
	 * Stop WP_Query resolving a Jetonomy route to somebody else's content.
	 *
	 * Every Jetonomy URL is virtual: the rewrite sets `jetonomy_route`, which
	 * WP_Query does not recognise as a "which content" var. With nothing
	 * recognised, WP_Query falls back to `is_home = true`, and on a site with a
	 * static front page that resolves to whatever is set as Settings → Reading →
	 * "Posts page". Jetonomy then renders the right content at template_redirect
	 * but never corrects the query, so core's query state stays wrong for the
	 * whole request — and everything downstream reads that lie: core's
	 * wp_get_document_title(), themes, breadcrumbs, and SEO plugins.
	 *
	 * That is the root cause of Yoast reading `is_home` and
	 * publishing the Posts page's title AND a canonical pointing at it, on every
	 * Space and topic. Rank Math escapes only because it omits tags it cannot
	 * confidently build. The fix is not to argue with either plugin — it is to
	 * stop lying about the query. Doing so is vendor-neutral: it fixes Yoast,
	 * Rank Math, AIOSEO, SEOPress and core in one move, with no SEO-plugin code.
	 *
	 * Mirrors BuddyNext's PageRouter::suppress_default_query().
	 *
	 * @param array $query_vars Parsed request vars from WP::parse_request().
	 * @return array
	 */
	public function suppress_default_query( array $query_vars ): array {
		if ( empty( $query_vars['jetonomy_route'] ) ) {
			return $query_vars;
		}

		// Strip slug-based lookups: no backing post exists, so leaving these
		// lets WP_Query try (and fail) to resolve one.
		unset( $query_vars['pagename'], $query_vars['name'], $query_vars['page'] );

		// Return an empty result set — the template_include canvas renders the output.
		$query_vars['post__in'] = array( 0 );

		return $query_vars;
	}

	/**
	 * Tell the main query what a Jetonomy route actually is: none of the things
	 * WordPress would otherwise guess.
	 *
	 * Deliberately clears rather than impersonates. Presenting a virtual route as
	 * singular (BuddyNext does this for its hubs, to make themes render a
	 * full-width layout) would need a stubbed WP_Post to keep body_class() and the
	 * theme's singular path from reading a null $post. Jetonomy renders its own
	 * full template and exits, so it needs no such stub — and claiming to be a
	 * page we are not is how this bug started.
	 *
	 * The front page is intentionally NOT handled here: when the community is
	 * mapped onto it, a real page backs the URL and WP's own resolution is
	 * correct. See is_mapped_front_page().
	 */
	public function correct_query_state( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( ! $query->get( 'jetonomy_route' ) ) {
			return;
		}

		// is_front_page is NOT cleared here: WP_Query has no such property (it is a
		// method that derives from is_home + show_on_front), so is_home = false
		// above already makes is_front_page() return false. Assigning it would only
		// create a dynamic property nothing reads.
		$query->is_home           = false;
		$query->is_archive        = false;
		$query->is_singular       = false;
		$query->is_page           = false;
		$query->is_single         = false;
		$query->is_404            = false;
		$query->queried_object    = null;
		$query->queried_object_id = 0;
	}

	/**
	 * Force every Jetonomy route ahead of third-party rules.
	 *
	 * Ordering is preserved within our own set, so the more specific rules
	 * registered first in add_rewrite_rules() keep their precedence over the
	 * looser ones. Everything else follows in its original order.
	 *
	 * No return type declaration on purpose: `option_rewrite_rules` fires on
	 * every read of the option, including before any rules exist, when the
	 * stored value is an empty string rather than an array. A filter must hand
	 * back whatever it was given in that case, so declaring `: array` turned an
	 * ordinary empty-option read into a TypeError during flush_rewrite_rules().
	 *
	 * @param array<string,string>|mixed $rules Assembled rewrite rules, or whatever the option currently holds.
	 * @return array<string,string>|mixed
	 */
	public function prioritize_rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}

		$ours   = array();
		$others = array();
		foreach ( $rules as $pattern => $query ) {
			if ( is_string( $query ) && false !== strpos( $query, 'jetonomy_route=' ) ) {
				$ours[ $pattern ] = $query;
			} else {
				$others[ $pattern ] = $query;
			}
		}

		return $ours + $others;
	}

	/**
	 * Whether this request is a Jetonomy route, usable before the query is parsed.
	 *
	 * Divi memoises its dynamic-assets answer on first call, and with SiteGround
	 * Optimizer active that call happens on init, before jetonomy_route exists.
	 * There the community base slug in the request path is the only signal.
	 */
	private function is_route_request(): bool {
		if ( '' !== (string) get_query_var( 'jetonomy_route' ) ) {
			return true;
		}
		if ( did_action( 'parse_request' ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}
		$path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$slug = trim( substr( $path, strlen( rtrim( $home, '/' ) ) ), '/' );
		return base_slug() === $slug || str_starts_with( $slug, base_slug() . '/' );
	}

	public function add_rewrite_rules(): void {
		// Segments below must match the route map in \Jetonomy\route_url() (includes/functions.php).
		$base = base_slug();

		// Community home
		add_rewrite_rule( "^{$base}/?$", 'index.php?jetonomy_route=home', 'top' );

		// Native-app connect bridge (Wbcom App Auth standard): the mobile app
		// opens this in a browser auth session; the approve screen mints a WP
		// Application Password and deep-links it back to the app.
		add_rewrite_rule( "^{$base}/connect-app/?$", 'index.php?jetonomy_route=connect-app', 'top' );

		// Custom XML sitemap (index + paginated children) — replaces the WP-core
		// providers so we can emit <priority>/<changefreq>. Handled by
		// Sitemap_Emitter, which echoes XML and exits (see handle_non_template_routes).
		add_rewrite_rule( "^{$base}-sitemap\\.xml$", 'index.php?jetonomy_route=sitemap', 'top' );
		add_rewrite_rule( "^{$base}-sitemap-(spaces|posts)-([0-9]+)\\.xml$", 'index.php?jetonomy_route=sitemap&jetonomy_tab=$matches[1]&jetonomy_slug=$matches[2]', 'top' );

		// Category view
		add_rewrite_rule( "^{$base}/category/([^/]+)/?$", 'index.php?jetonomy_route=category&jetonomy_slug=$matches[1]', 'top' );

		// Space view
		add_rewrite_rule( "^{$base}/s/([^/]+)/?$", 'index.php?jetonomy_route=space&jetonomy_slug=$matches[1]', 'top' );

		// Space members
		add_rewrite_rule( "^{$base}/s/([^/]+)/members/?$", 'index.php?jetonomy_route=space-members&jetonomy_slug=$matches[1]', 'top' );

		// Space roadmap (ideas)
		add_rewrite_rule( "^{$base}/s/([^/]+)/roadmap/?$", 'index.php?jetonomy_route=space-roadmap&jetonomy_slug=$matches[1]', 'top' );

		// Space moderation queue (per-space, for space moderators and admins)
		add_rewrite_rule( "^{$base}/s/([^/]+)/mod/?$", 'index.php?jetonomy_route=space-moderation&jetonomy_slug=$matches[1]', 'top' );

		// New post in space
		add_rewrite_rule( "^{$base}/s/([^/]+)/new/?$", 'index.php?jetonomy_route=new-post&jetonomy_slug=$matches[1]', 'top' );

		// Single post
		add_rewrite_rule( "^{$base}/s/([^/]+)/t/([^/]+)/?$", 'index.php?jetonomy_route=post&jetonomy_space_slug=$matches[1]&jetonomy_slug=$matches[2]', 'top' );

		// User profile
		add_rewrite_rule( "^{$base}/u/([^/]+)/?$", 'index.php?jetonomy_route=profile&jetonomy_slug=$matches[1]', 'top' );

		// User profile edit
		add_rewrite_rule( "^{$base}/u/([^/]+)/edit/?$", 'index.php?jetonomy_route=edit-profile&jetonomy_slug=$matches[1]', 'top' );

		// User sub-pages
		add_rewrite_rule( "^{$base}/u/([^/]+)/(posts|badges|activity|bookmarks|replies|votes|drafts)/?$", 'index.php?jetonomy_route=profile&jetonomy_slug=$matches[1]&jetonomy_tab=$matches[2]', 'top' );

		// Notifications
		add_rewrite_rule( "^{$base}/notifications/?$", 'index.php?jetonomy_route=notifications', 'top' );

		// Search
		add_rewrite_rule( "^{$base}/search/?$", 'index.php?jetonomy_route=search', 'top' );

		// Leaderboard
		add_rewrite_rule( "^{$base}/leaderboard/?$", 'index.php?jetonomy_route=leaderboard', 'top' );

		// Moderation
		add_rewrite_rule( "^{$base}/mod/?$", 'index.php?jetonomy_route=moderation', 'top' );

		// My spaces (G7) — landing for "Spaces I run" + "Spaces I'm in"
		add_rewrite_rule( "^{$base}/my-spaces/?$", 'index.php?jetonomy_route=my-spaces', 'top' );
		add_rewrite_rule( "^{$base}/subscriptions/?$", 'index.php?jetonomy_route=subscriptions', 'top' );

		// My drafts (1.4.1 A9) — top-level standalone view, current user's drafts.
		// Distinct from /u/:slug/drafts/ on the profile page; this URL is the
		// canonical "go to my drafts" entry point that can be linked from header
		// menus, emails, etc., without needing to know the user's login slug.
		add_rewrite_rule( "^{$base}/drafts/?$", 'index.php?jetonomy_route=drafts', 'top' );

		// My bookmarks (1.4.1 A9) — top-level standalone view, current user's
		// bookmarks. Same rationale as /drafts/ above — canonical login-agnostic
		// entry point for the current user's bookmark list.
		add_rewrite_rule( "^{$base}/bookmarks/?$", 'index.php?jetonomy_route=bookmarks', 'top' );

		// Front-end create space (G6) — gated by admin toggle + trust level
		add_rewrite_rule( "^{$base}/new-space/?$", 'index.php?jetonomy_route=new-space', 'top' );

		// Front-end edit space (G5) — /community/s/:slug/edit/
		add_rewrite_rule( "^{$base}/s/([^/]+)/edit/?$", 'index.php?jetonomy_route=edit-space&jetonomy_slug=$matches[1]', 'top' );

		// Space RSS feed (1.5.0) — /community/s/:slug/feed/
		add_rewrite_rule( "^{$base}/s/([^/]+)/feed/?$", 'index.php?jetonomy_route=space-feed&jetonomy_slug=$matches[1]', 'top' );

		// Tags
		add_rewrite_rule( "^{$base}/tag/([^/]+)/?$", 'index.php?jetonomy_route=tag&jetonomy_slug=$matches[1]', 'top' );

		// Invite link
		add_rewrite_rule( "^{$base}/invite/([^/]+)/?$", 'index.php?jetonomy_route=invite&jetonomy_slug=$matches[1]', 'top' );
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = 'jetonomy_route';
		$vars[] = 'jetonomy_slug';
		$vars[] = 'jetonomy_space_slug';
		$vars[] = 'jetonomy_tab';
		return $vars;
	}

	/**
	 * 301-redirect requests from the old base slug to the current one.
	 *
	 * When an admin changes the base slug (e.g. "community" → "forum"),
	 * the old URL is stored in the `jetonomy_old_base_slug` option.
	 * This handler performs a permanent redirect so search engines and
	 * bookmarks update.
	 *
	 * Only a request nothing else answered is redirected: once the old slug is
	 * free, a real page or another plugin may own that path, and a cached 301
	 * would make it unreachable.
	 */
	public function redirect_old_base_slug(): void {
		$old_slug = (string) get_option( 'jetonomy_old_base_slug', '' );
		if ( '' === $old_slug || $old_slug === base_slug() || ! is_404() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$request_uri = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
		$path        = wp_parse_url( $request_uri, PHP_URL_PATH ) ?? '';

		// Match /old-slug or /old-slug/anything.
		if ( strpos( $path, '/' . $old_slug . '/' ) === 0 || $path === '/' . $old_slug ) {
			$new_slug = base_slug();
			$new_uri  = str_replace( '/' . $old_slug, '/' . $new_slug, $request_uri );
			wp_safe_redirect( home_url( $new_uri ), 301 );
			exit;
		}
	}

	/**
	 * Skip core's 404 handling for a resolved Jetonomy route.
	 *
	 * Filters `pre_handle_404`. A missing space or post is still a 404: the
	 * template sends status_header( 404 ) itself.
	 *
	 * @param bool|mixed $preempt Whether another callback already short-circuited.
	 * @return bool|mixed
	 */
	public function preempt_route_404( $preempt ) {
		return '' === $this->current_route() ? $preempt : true;
	}

	/**
	 * Assert that a resolved Jetonomy route is a real 200 page.
	 *
	 * Runs at `template_redirect` priority 0, ahead of every other handler, so
	 * that 404-driven behaviour elsewhere (themes redirecting to a custom 404
	 * page, SEO plugins adding noindex) reads the corrected state rather than
	 * the flag WP_Query::handle_404() may have left behind on a paginated
	 * route. Rendering itself happens at self::RENDER_PRIORITY.
	 *
	 * Templates still call status_header( 404 ) themselves for genuinely
	 * missing content (unknown space / post), which is why this only clears an
	 * inherited 404 and never asserts one.
	 */
	public function assert_route_state(): void {
		if ( '' === $this->current_route() ) {
			return;
		}

		global $wp_query;
		if ( $wp_query instanceof \WP_Query && $wp_query->is_404() ) {
			$wp_query->is_404 = false;
		}
		status_header( 200 );
	}

	/**
	 * The Jetonomy route this request resolves to, or '' for a non-Jetonomy URL.
	 *
	 * Shared by assert_route_state() and maybe_render_route() so the two can never
	 * disagree about whether a request is ours - they run at opposite ends of
	 * template_redirect, and a split verdict would either leave a stale 404 on
	 * a page we render or clear a 404 on a page we do not.
	 */
	private function current_route(): string {
		$route = (string) get_query_var( 'jetonomy_route' );

		if ( '' === $route && $this->is_mapped_front_page() ) {
			return 'home';
		}

		return $route;
	}

	/**
	 * Route data resolved for this request, handed to the template canvas.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $render_data = null;

	/**
	 * The route data the canvas file should render.
	 *
	 * Static because the canvas is a plain file WordPress includes, with no
	 * handle on the Router object; this class is constructed once at boot and
	 * has no instance registry to reach for.
	 *
	 * @return array<string, mixed>
	 */
	public static function rendered_route_data(): array {
		return self::$render_data ?? array();
	}

	/**
	 * Emit the routes that are NOT templates: the space RSS feed and the XML
	 * sitemap. Both write their own content type and exit, so they stay on
	 * template_redirect where they have always been.
	 *
	 * @return void
	 */
	public function handle_non_template_routes(): void {
		$route = $this->current_route();

		if ( 'space-feed' !== $route && 'sitemap' !== $route ) {
			return;
		}

		if ( 'space-feed' === $route ) {
			Feed::render( (string) get_query_var( 'jetonomy_slug', '' ) );
		}

		// Empty tab = the sitemap index; tab+slug = a child page.
		SEO\Sitemap_Emitter::render( (string) get_query_var( 'jetonomy_tab', '' ), (int) get_query_var( 'jetonomy_slug', 0 ) );
	}


	/**
	 * `template_include` filter: hand back the community canvas for our routes.
	 *
	 * Returning a path instead of rendering-and-exiting is the whole point. Every
	 * template_include callback registered after this one still runs and can
	 * return a different template, which is how maintenance-mode, membership and
	 * coming-soon plugins are designed to intervene.
	 *
	 * "Community as homepage" resolves here rather than by injecting a fake query
	 * var during `request`: that put jetonomy_route=home into an otherwise-empty
	 * front-page query, which made the vars non-empty and broke WP's own
	 * front-page resolution, so is_front_page() went false and the owner's
	 * per-page SEO on that page became unreachable.
	 *
	 * @param string $template Template WordPress resolved.
	 * @return string
	 */
	public function maybe_render_route( $template ) {
		$route = $this->current_route();

		if ( '' === $route ) {
			return $template;
		}

		self::$render_data = array(
			'route'      => $route,
			'slug'       => get_query_var( 'jetonomy_slug', '' ),
			'space_slug' => get_query_var( 'jetonomy_space_slug', '' ),
			'tab'        => get_query_var( 'jetonomy_tab', '' ),
			// Mapped = the route came from the front-page mapping rather than
			// from a rewrite rule, i.e. a real WP page backs this URL and owns
			// its SEO.
			'mapped'     => '' === (string) get_query_var( 'jetonomy_route' ),
		);

		return JETONOMY_DIR . 'includes/template-canvas.php';
	}

	/**
	 * 301 a case variant of a community address to its lower-case form.
	 *
	 * WordPress matches rewrite rules case-sensitively, so /COMMUNITY/ missed every
	 * route: a 404, or the WordPress page that shares the slug (page lookup is not
	 * case-sensitive). Slugs are stored lower-case, so the lower-cased path is the
	 * address Jetonomy itself prints. Runs on parse_request at priority 0, before
	 * any page or 404 is resolved.
	 *
	 * Only GET and HEAD: a 301 turns a POST into a GET and drops its body.
	 * Invite tokens are mixed-case, so /invite/ addresses are left as typed.
	 * Percent-escapes keep their case, so a non-ASCII address (%C3%BC) is not
	 * sent round once just to lower-case its hex.
	 *
	 * @param \WP $wp The main WordPress environment instance.
	 */
	public function redirect_case_variant( $wp ): void {
		$method = strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() cleans it.
		if ( is_admin() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		$path  = (string) $wp->request;
		$lower = (string) preg_replace_callback( '/%[0-9A-Fa-f]{2}|[^%]+/', static fn( $m ) => '%' === $m[0][0] ? $m[0] : strtolower( $m[0] ), $path );
		$base  = base_slug();
		if ( $path === $lower || ( $lower !== $base && ! str_starts_with( $lower, $base . '/' ) ) || str_starts_with( $lower, $base . '/invite/' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the query string is reused, and wp_safe_redirect() validates the target.
		$query = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY );
		wp_safe_redirect( home_url( user_trailingslashit( $lower ) ) . ( '' !== $query ? '?' . $query : '' ), 301 );
		exit;
	}

	/**
	 * Serve our sitemap directly when the request is one of ours.
	 *
	 * Runs on `parse_request` at priority 0 - earlier than any SEO plugin's
	 * own handler - and renders + exits, so ordering in the rewrite table stops
	 * being the thing that decides who wins. `Router::prioritize_rules()` still
	 * handles competitors that DO go through the rewrite layer (Yoast, Rank
	 * Math); this covers the ones that do not (AIOSEO).
	 *
	 * The patterns mirror add_rewrite_rules() exactly and are deliberately
	 * anchored: `shop-sitemap.xml` belongs to whichever plugin owns "shop", and
	 * claiming it would make us the bug we are fixing.
	 *
	 * @param \WP $wp The main WordPress environment instance.
	 */
	public function claim_sitemap_request( $wp ): void {
		if ( is_admin() ) {
			return;
		}

		$slug = (string) $wp->request;
		if ( '' === $slug && isset( $_SERVER['REQUEST_URI'] ) ) {
			// Plain permalinks: $wp->request is empty, so fall back to the path.
			$path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
			$slug = trim( $path, '/' );
		}

		if ( '' === $slug ) {
			return;
		}

		$base = preg_quote( base_slug(), '#' );

		if ( preg_match( '#^' . $base . '-sitemap\\.xml$#', $slug ) ) {
			SEO\Sitemap_Emitter::render( '', 0 );
		}

		if ( preg_match( '#^' . $base . '-sitemap-(spaces|posts)-([0-9]+)\\.xml$#', $slug, $m ) ) {
			SEO\Sitemap_Emitter::render( $m[1], (int) $m[2] );
		}
	}
}
