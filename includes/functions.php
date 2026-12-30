<?php
/**
 * Global helper functions.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Typed plain text with its line breaks, ready to store: nothing typed is lost and no tag can hide in it.
 *
 * WordPress cleaning (sanitize_textarea_field()) alone removes everything between a typed "<" and ">". So "<" is stored as
 * "&lt;", and "&" as "&amp;" only where it would read as a code, so a typed "&lt;" comes back as typed.
 * The same stored form as Career Board and the Listora app, which write the same WordPress bio.
 * Read it back with plain_text(). Pass typed text, never stored text.
 *
 * @since 2.2.2
 *
 * @param string $typed Plain text from a request.
 * @return string
 */
function plain_text_to_save( string $typed ): string {
	return sanitize_textarea_field( str_replace( '<', '&lt;', (string) preg_replace( '/&(?=#?[a-z0-9]+;)/i', '&amp;', $typed ) ) );
}

/**
 * Stored plain text (see plain_text_to_save()) as the text that was typed: "&lt;3" is "<3".
 *
 * Only decodes: escape the result wherever it is printed as HTML, never strip tags from it.
 *
 * @since 2.2.2
 *
 * @param string $stored Text as stored.
 * @return string Plain text, not safe as HTML.
 */
function plain_text( string $stored ): string {
	return html_entity_decode( $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: returned as text; every caller escapes it or sends it as text.
}

function table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'jt_' . $name;
}

/**
 * The community's display name: the Community Title setting, or "Community".
 *
 * Every member-facing label for the community as a whole reads it (nav,
 * browser titles, breadcrumbs, admin bar), so renaming it in Settings renames
 * it everywhere.
 *
 * @return string
 */
function community_title(): string {
	$settings = get_option( 'jetonomy_settings', array() );
	$title    = trim( (string) ( $settings['community_title'] ?? '' ) );
	return '' !== $title ? $title : __( 'Community', 'jetonomy' );
}

/**
 * The Community Title the owner set, or '' when none is set. Before 2.2.3 the field came pre-filled with
 * "Community", so any General save stored it untouched: that exact word is the default, not a chosen name
 * (community_home_name() reads it the same way). Nothing is rewritten in the database.
 *
 * @since 2.2.3
 */
function community_title_setting(): string {
	$settings = get_option( 'jetonomy_settings', array() );
	$title    = trim( (string) ( is_array( $settings ) ? ( $settings['community_title'] ?? '' ) : '' ) );
	return in_array( $title, array( 'Community', __( 'Community', 'jetonomy' ) ), true ) ? '' : $title;
}

/**
 * How a category shows its sub-categories: 'compact' (chips, the default, as before 2.2.2) or 'cards' (cover cards
 * that open their spaces in place, and a banner on category pages). Settings > Appearance > Subcategory layout.
 *
 * @since 2.2.2
 */
function subcategory_layout(): string {
	$settings = get_option( 'jetonomy_settings', array() );
	return 'cards' === ( is_array( $settings ) ? ( $settings['subcategory_layout'] ?? '' ) : '' ) ? 'cards' : 'compact';
}

/**
 * The community's full name for search engines and the home page title: the
 * owner's Community Title when set, otherwise "{Site} Community" (just the
 * site name when it already ends in that word).
 */
function community_home_name(): string {
	$title = community_title();
	if ( __( 'Community', 'jetonomy' ) !== $title ) {
		return $title;
	}
	$site = trim( (string) get_bloginfo( 'name' ) );
	if ( '' === $site || 0 === strcasecmp( substr( $site, -strlen( $title ) ), $title ) ) {
		return '' !== $site ? $site : $title;
	}
	return $site . ' ' . $title;
}

/**
 * Print one link in the Settings screen's sidebar.
 *
 * Free's own tabs, integrations and Pro extensions all render their entry
 * through here, so every row has the same icon, spacing and active state.
 *
 * @param string $slug       Tab slug (the ?tab= value).
 * @param string $label      Visible, already translated label.
 * @param string $icon       Dashicon class, e.g. 'dashicons-heart'.
 * @param string $active_tab Slug of the tab being viewed.
 */
function settings_tab_link( string $slug, string $label, string $icon, string $active_tab ): void {
	printf(
		'<a href="%1$s" class="jt-snav-link%2$s"%3$s><span class="dashicons %4$s" aria-hidden="true"></span>%5$s</a>',
		esc_url( admin_url( 'admin.php?page=jetonomy-settings&tab=' . rawurlencode( $slug ) ) ),
		$slug === $active_tab ? ' jt-snav-link--active' : '',
		$slug === $active_tab ? ' aria-current="page"' : '',
		esc_attr( $icon ),
		esc_html( $label )
	);
}

/**
 * Get the community base URL (e.g. http://forums.local/discussion).
 *
 * Reads the `base_slug` from jetonomy_settings (default: 'community').
 * Every template and PHP class should call this instead of hardcoding /community/.
 *
 * @return string Base URL without trailing slash.
 */
function base_url(): string {
	return home_url( '/' . base_slug() );
}

/**
 * Get the community base slug (e.g. 'discussion'), default 'community'.
 *
 * The one resolver for the setting: every URL, rewrite rule and admin label
 * reads it here so a renamed base can never show up in one place and not
 * another.
 *
 * An empty stored value also means 'community': a blank base would mount the
 * community on the site root and every community URL would 404.
 *
 * @return string Base slug without slashes.
 */
function base_slug(): string {
	$settings = get_option( 'jetonomy_settings', array() );
	$slug     = (string) ( $settings['base_slug'] ?? '' );
	return '' !== $slug ? $slug : 'community';
}

/**
 * URL of a community route, e.g. route_url( 'post', $space_slug, $post_slug ).
 *
 * THE map of the segments after the base slug. They are fixed English and not
 * translatable or filterable by design - labels are display-only. Keys are the router's jetonomy_route values; Router::add_rewrite_rules()
 * holds the matching regexes, so a segment changed here must change there.
 *
 * Arguments are substituted verbatim - encode them at the call site where the
 * caller already did (rawurlencode for logins / tag slugs), so URLs stay
 * byte-identical to the hand-built ones this replaced.
 *
 * @param string                $route   Route key (see the map below).
 * @param string|int|float|null ...$args Values for the %s placeholders, in order.
 * @return string Absolute URL with a trailing slash, or '' for an unknown route.
 */
function route_url( string $route, ...$args ): string {
	static $routes = array(
		'connect-app'      => 'connect-app',
		'category'         => 'category/%s',
		'space'            => 's/%s',
		'space-members'    => 's/%s/members',
		'space-roadmap'    => 's/%s/roadmap',
		'space-moderation' => 's/%s/mod',
		'new-post'         => 's/%s/new',
		'edit-space'       => 's/%s/edit',
		'space-feed'       => 's/%s/feed',
		'post'             => 's/%s/t/%s',
		'profile'          => 'u/%s',
		'edit-profile'     => 'u/%s/edit',
		'notifications'    => 'notifications',
		'search'           => 'search',
		'leaderboard'      => 'leaderboard',
		'moderation'       => 'mod',
		'my-spaces'        => 'my-spaces',
		'subscriptions'    => 'subscriptions',
		'drafts'           => 'drafts',
		'bookmarks'        => 'bookmarks',
		'new-space'        => 'new-space',
		'tag'              => 'tag/%s',
		'invite'           => 'invite/%s',
		'messages'         => 'messages',
		'conversation'     => 'messages/%s',
	);

	if ( ! isset( $routes[ $route ] ) ) {
		_doing_it_wrong( __FUNCTION__, esc_html( "Unknown Jetonomy route '{$route}'." ), '2.0.1' );
		return '';
	}

	return base_url() . '/' . vsprintf( $routes[ $route ], $args ) . '/';
}

/**
 * Empty-state copy for a leaderboard period with nobody ranked.
 *
 * A quiet week is not an empty community: when All time still ranks members,
 * the empty week or month says there was no activity and points at All time,
 * instead of "No members yet."
 *
 * @param string $period 'week', 'month' or 'all'.
 * @return array{message:string,description:string,cta_label:string,cta_url:string} Empty-state partial args.
 */
function leaderboard_empty_state( string $period ): array {
	if ( 'all' !== $period && Models\UserProfile::count_for_leaderboard( 'all' ) > 0 ) {
		return array(
			'message'     => 'week' === $period ? __( 'No points earned this week.', 'jetonomy' ) : __( 'No points earned this month.', 'jetonomy' ),
			'description' => __( 'Join in and get votes to be the first on this board.', 'jetonomy' ),
			'cta_label'   => __( 'See all time', 'jetonomy' ),
			'cta_url'     => route_url( 'leaderboard' ),
		);
	}
	return array(
		/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
		'message'     => sprintf( __( 'No %s yet.', 'jetonomy' ), jetonomy_label( 'member', true, true ) ),
		/* translators: %s: plural reply label. */
		'description' => sprintf( __( 'Reputation is earned by posting, getting %s, having answers accepted, and receiving votes. Be the first to start.', 'jetonomy' ), jetonomy_label( 'reply', true, true ) ),
		'cta_label'   => __( 'Browse the community', 'jetonomy' ),
		'cta_url'     => base_url() . '/',
	);
}

/**
 * The page number a front-end list is on, from Jetonomy's own `pg` param.
 *
 * Not WordPress's `paged`: some sites (and plugins) redirect ?paged=N to
 * /page/N/, a path no community route has, so Next landed on a 404. `paged`
 * is still read so links shared before 2.0.2 open the right page.
 *
 * @return int 1 or more.
 */
function list_page(): int {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.
	return page_number( $_GET['pg'] ?? $_GET['paged'] ?? 1 );
}

/**
 * A page number from a request value: 1 or more, whatever the value.
 *
 * Never `max( 1, absint( $v ) )`: absint() drops the sign, so `?paged=-3` opened page 3. A negative, zero,
 * non-numeric or array value is page 1. Every list that pages from the URL reads it through here.
 *
 * @param mixed $raw The raw request value (an unslashed or slashed string, an int, or junk).
 * @return int 1 or more.
 */
function page_number( $raw ): int {
	return max( 1, is_scalar( $raw ) ? (int) wp_unslash( (string) $raw ) : 1 );
}

/**
 * Cache-busting version for one asset file: "<version>+<mtime>".
 *
 * A fix shipped under an unchanged plugin version (a hotfix, a QA build, a
 * site that pulled the branch) keeps the same ?ver=x.y.z, so browsers and CDNs
 * keep serving the old file - the owner sees stale CSS after the fix landed.
 * Appending the file's mtime changes the URL whenever the file changes. Falls
 * back to the plain version when the file cannot be read.
 *
 * @param string $file    Absolute path to the asset.
 * @param string $version Plugin version to prefix.
 * @return string
 */
function asset_version( string $file, string $version ): string {
	$mtime = is_readable( $file ) ? filemtime( $file ) : false;
	return false !== $mtime ? $version . '+' . $mtime : $version;
}

/**
 * Serve the minified build and version it by mtime, for every style, script
 * and script module a plugin enqueues.
 *
 * Hooks the three loader-src filters once, so no enqueue site has to remember
 * to do it. Only URLs under $base_url whose ?ver= is exactly $version are
 * rewritten; an enqueue that passes its own explicit version is left alone.
 * Pro calls this with its own URL, directory and version.
 *
 * Enqueues name the readable source (foo.js); the build ships foo.min.js
 * beside it, and this swaps to it - about 55% less CSS and JS on every
 * community page. The source is kept when SCRIPT_DEBUG is on, when no .min
 * exists, or when the .min is older than its source (an edit not yet rebuilt),
 * so a stale build can never hide a change. Script translations still match:
 * WordPress strips ".min" when it maps a script to its JSON file.
 *
 * On RTL sites a stylesheet with a foo-rtl.css sibling (the whole sheet,
 * mirrored by `grunt rtlcss`) is served instead of foo.css, then minified the
 * same way. It replaces the LTR sheet: loaded on top, every physical rule
 * applied on both sides (right:0 and left:0 together put the notification
 * panel off-screen).
 *
 * @param string $base_url Plugin URL (trailing slash).
 * @param string $base_dir Plugin directory (trailing slash).
 * @param string $version  Plugin version passed to the enqueues.
 */
function version_assets_by_mtime( string $base_url, string $base_dir, string $version ): void {
	$rewrite = static function ( $src ) use ( $base_url, $base_dir, $version ) {
		if ( ! is_string( $src ) || 0 !== strpos( $src, $base_url ) ) {
			return $src;
		}
		$query = (string) wp_parse_url( $src, PHP_URL_QUERY );
		parse_str( $query, $args );
		if ( ( $args['ver'] ?? '' ) !== $version ) {
			return $src;
		}
		$path = strtok( substr( $src, strlen( $base_url ) ), '?' );
		if ( is_rtl() && preg_match( '/(?<!-rtl)(?<!\.min)\.css$/', $path ) && is_readable( $base_dir . substr( $path, 0, -4 ) . '-rtl.css' ) ) {
			$rtl  = substr( $path, 0, -4 ) . '-rtl.css';
			$src  = $base_url . $rtl . substr( $src, strlen( $base_url ) + strlen( $path ) );
			$path = $rtl;
		}
		if ( ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) && preg_match( '/(?<!\.min)\.(css|js)$/', $path ) ) {
			$min = preg_replace( '/\.(css|js)$/', '.min.$1', $path );
			if ( is_readable( $base_dir . $min ) && filemtime( $base_dir . $min ) >= ( is_readable( $base_dir . $path ) ? filemtime( $base_dir . $path ) : 0 ) ) {
				$src  = $base_url . $min . substr( $src, strlen( $base_url ) + strlen( $path ) );
				$path = $min;
			}
		}
		return add_query_arg( 'ver', asset_version( $base_dir . $path, $version ), $src );
	};
	add_filter( 'style_loader_src', $rewrite );
	add_filter( 'script_loader_src', $rewrite );
	add_filter( 'script_module_loader_src', $rewrite );
}

/**
 * Load Jetonomy's JS translations for classic script handles that use wp.i18n.
 *
 * The one place that knows the text domain and languages path for
 * wp_set_script_translations(), so no enqueue site can drift from it. Call it
 * after the handle is registered or enqueued. Script modules (view.js,
 * compose-topic) cannot take script translations; they read PHP-localized
 * state.i18n instead.
 *
 * @param string ...$handles Registered script handles.
 */
function script_translations( string ...$handles ): void {
	foreach ( $handles as $handle ) {
		wp_set_script_translations( $handle, 'jetonomy', JETONOMY_DIR . 'languages' );
	}
}

/**
 * Get the URL of the page currently being requested.
 *
 * Jetonomy routes are virtual (rendered by the Router without a real WP post),
 * so `get_permalink()` inside a route template does NOT return the current URL -
 * it resolves to whatever stray `$post` the main query left behind (typically
 * the site's front page or first post). Any "return here after X" URL - most
 * importantly the login redirect on a logged-out topic/reply - must be built
 * from the actual request URI instead. This is the single source of truth for
 * "where am I", mirroring the expression already used in Template_Loader's
 * auth-gate redirects.
 *
 * @return string Absolute URL of the current request.
 */
function current_url(): string {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw sanitizes.
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
	return home_url( esc_url_raw( $request_uri ) );
}

/**
 * The renamable product nouns and their translated defaults [singular, plural].
 *
 * Product NOUNS only - never verbs like Save/Delete. Called at runtime (not a
 * static const) so __() resolves after the textdomain is loaded.
 *
 * @return array<string, array{0:string,1:string}>
 */
function label_defaults(): array {
	return array(
		'space'    => array( __( 'Space', 'jetonomy' ), __( 'Spaces', 'jetonomy' ) ), // jt-terms-ok: the default labels themselves.
		'topic'    => array( __( 'Topic', 'jetonomy' ), __( 'Topics', 'jetonomy' ) ), // jt-terms-ok: the default labels themselves.
		'reply'    => array( __( 'Reply', 'jetonomy' ), __( 'Replies', 'jetonomy' ) ), // jt-terms-ok: the default labels themselves.
		'member'   => array( __( 'Member', 'jetonomy' ), __( 'Members', 'jetonomy' ) ), // jt-terms-ok: the default labels themselves.
		'category' => array( __( 'Category', 'jetonomy' ), __( 'Categories', 'jetonomy' ) ), // jt-terms-ok: the default labels themselves.
	);
}

/**
 * The site owner's label for a product noun (Space, Topic, Reply, Member,
 * Category), e.g. Space -> Forum/Channel, Topic -> Thread, Member -> Player.
 *
 * Single source of truth for the nouns so an owner can rename them everywhere
 * from Settings → General. Reads {noun}_label_singular / {noun}_label_plural
 * from jetonomy_settings and falls back to the translated default. Both forms
 * are stored explicitly - we never auto-pluralise, because that breaks the
 * moment an owner types an irregular noun ("Person" -> "Persons").
 *
 * A custom label bypasses translation (a German site with an English custom
 * label renders mixed language). That trade is inherent to the feature and is
 * called out in the settings field help.
 *
 * @param string $noun   One of: space, topic, reply, member, category. Unknown
 *                        nouns fall back to 'space' rather than fatal.
 * @param bool   $plural True for the plural form.
 * @param bool   $lower  True to lowercase (mid-sentence use, e.g. "join this space").
 * @return string
 */
function jetonomy_label( string $noun, bool $plural = false, bool $lower = false ): string {
	$defaults = label_defaults();
	$noun     = strtolower( $noun );
	if ( ! isset( $defaults[ $noun ] ) ) {
		$noun = 'space';
	}

	$settings = get_option( 'jetonomy_settings', array() );
	$key      = $noun . ( $plural ? '_label_plural' : '_label_singular' );
	$custom   = isset( $settings[ $key ] ) ? trim( (string) $settings[ $key ] ) : '';

	$label = '' !== $custom ? $custom : $defaults[ $noun ][ $plural ? 1 : 0 ];

	/**
	 * Filter any product-noun label.
	 *
	 * @param string $label  Resolved label.
	 * @param string $noun   The noun key (space|topic|reply|member|category).
	 * @param bool   $plural Plural form requested.
	 * @param bool   $lower  Lowercase requested.
	 */
	$label = (string) apply_filters( 'jetonomy_label', $label, $noun, $plural, $lower );

	// Back-compat: the Space label predates the generic filter and shipped its
	// own. Keep it firing so existing jetonomy_space_label consumers still work.
	if ( 'space' === $noun ) {
		/**
		 * Filter the Space label. $plural/$lower give context for per-surface tweaks.
		 *
		 * @param string $label  Resolved label.
		 * @param bool   $plural Plural form requested.
		 * @param bool   $lower  Lowercase requested.
		 */
		$label = (string) apply_filters( 'jetonomy_space_label', $label, $plural, $lower );
	}

	return $lower ? mid_sentence( $label ) : $label;
}

/**
 * A noun as it reads mid-sentence: lowercased, except in locales that
 * capitalise every noun.
 *
 * @param string $noun Noun as written ("Course", "Kurs").
 */
function mid_sentence( string $noun ): string {
	/**
	 * Whether a mid-sentence label is lowercased. German and Luxembourgish
	 * capitalise every noun ("Mitglieder", never "mitglieder"), so they keep the
	 * label as written; add any other such locale here.
	 *
	 * @param bool   $lowercase True to lowercase.
	 * @param string $locale    The locale the label renders in.
	 */
	$locale = determine_locale();
	if ( ! apply_filters( 'jetonomy_label_lowercase', ! in_array( strtok( $locale, '_' ), array( 'de', 'lb' ), true ), $locale ) ) {
		return $noun;
	}
	return lower( $noun );
}

/**
 * Every terminology noun in all four forms, for scripts.
 *
 * Exposed to wp-admin scripts as window.jetonomyLabels so script-built
 * strings use the owner's words exactly like PHP does with jetonomy_label():
 * labels.space.one, .many, .one_lower, .many_lower. Frontend scripts get
 * finished strings in their localized i18n state instead, so they need no map.
 *
 * @return array<string, array{one:string, many:string, one_lower:string, many_lower:string}>
 */
function label_map(): array {
	$map = array();
	foreach ( array_keys( label_defaults() ) as $noun ) {
		$map[ $noun ] = array(
			'one'        => jetonomy_label( $noun ),
			'many'       => jetonomy_label( $noun, true ),
			'one_lower'  => jetonomy_label( $noun, false, true ),
			'many_lower' => jetonomy_label( $noun, true, true ),
		);
	}
	return $map;
}

/**
 * The request's set of topics with replies the viewer has not seen, filled by
 * prime_post_cards(). Pass the set to store it; call bare to read it.
 *
 * @param array<int,true>|null $set Post ids to store, or null to read.
 * @return array<int,true>
 */
function unread_post_registry( ?array $set = null ): array {
	static $unread = array();
	if ( null !== $set ) {
		$unread = $unread + $set;
	}
	return $unread;
}

/**
 * Whether the viewer has a reply they have not seen on this topic (the "New" pill).
 * Needs prime_post_cards() to have run for the list; answers false otherwise.
 *
 * @param object $post Topic row.
 */
function post_is_unread( object $post ): bool {
	return isset( unread_post_registry()[ (int) $post->id ] );
}

/**
 * Batch-load everything a list of topic cards reads, so each card costs no
 * per-row queries: author role labels (per space, since a tag or drafts list
 * mixes spaces), author profiles, tag pills, and the viewer's votes. Every
 * page that renders post-card / feed-card rows calls this once first; the
 * models keep a per-row fallback for theme-overridden partials.
 *
 * It also records which of the rows carry a reply the viewer has not seen,
 * for post_is_unread() (the "New" pill). Guests have no read state.
 *
 * @param object[] $posts Topic rows about to render.
 */
function prime_post_cards( array $posts ): void {
	if ( ! $posts ) {
		return;
	}
	$ids        = array_map( static fn( $p ) => (int) $p->id, $posts );
	$author_ids = array_map( static fn( $p ) => (int) $p->author_id, $posts );
	$authors    = array();
	foreach ( $posts as $p ) {
		$authors[ (int) $p->space_id ][] = (int) $p->author_id;
	}
	// One query each for every space's author roles, the space rows, and the
	// authors' WordPress user rows + meta: each card reads all three, and a
	// list spanning many spaces (tag page) paid ~3 queries per topic for them.
	Models\SpaceMember::warm_role_cache_many( $authors );
	Models\Space::prime( array_keys( $authors ) );
	cache_users( array_values( array_unique( array_filter( $author_ids ) ) ) );
	Models\UserProfile::prime( $author_ids );
	Models\Tag::for_posts( $ids );

	$viewer = get_current_user_id();
	if ( $viewer <= 0 ) {
		return;
	}
	// Each card's vote button asks the permission engine, which checks the
	// viewer's ban in that topic's space.
	Models\Restriction::prime_space_bans( $viewer, array_keys( $authors ) );
	Models\Vote::user_votes_map( $viewer, 'post', $ids );
	unread_post_registry( Models\ReadStatus::unread_post_ids( $viewer, $posts ) );
}

/**
 * A translatable "N nouns" phrase as a sprintf format with %s for the number,
 * e.g. "%s topics", so callers can style the number (wrap it in <strong>).
 *
 * Built-in nouns go through _n(), so languages with three or more plural
 * forms (Polish, Russian, Arabic) get every form from their translation. A
 * label the owner renamed (or one a filter changes) only has the singular and
 * plural the owner typed, so it falls back to "number + label" in the
 * owner's words - the best that is possible with two forms.
 *
 * @param int    $count Number being counted.
 * @param string $noun  One of: space, topic, reply, member, category.
 * @return string Format containing one %s.
 */
function count_label_format( int $count, string $noun ): string {
	$noun = strtolower( $noun );
	$noun = isset( label_defaults()[ $noun ] ) ? $noun : 'space';

	if ( noun_is_renamed( $noun ) ) {
		return '%s ' . str_replace( '%', '%%', jetonomy_label( $noun, 1 !== $count, true ) );
	}

	switch ( $noun ) {
		case 'topic':
			/* translators: %s: number of topics. */
			return _n( '%s topic', '%s topics', $count, 'jetonomy' ); // jt-terms-ok: plural forms for a noun that was not renamed.
		case 'reply':
			/* translators: %s: number of replies. */
			return _n( '%s reply', '%s replies', $count, 'jetonomy' ); // jt-terms-ok: plural forms for a noun that was not renamed.
		case 'member':
			/* translators: %s: number of members. */
			return _n( '%s member', '%s members', $count, 'jetonomy' ); // jt-terms-ok: plural forms for a noun that was not renamed.
		case 'category':
			/* translators: %s: number of categories. */
			return _n( '%s category', '%s categories', $count, 'jetonomy' ); // jt-terms-ok: plural forms for a noun that was not renamed.
		default:
			/* translators: %s: number of spaces. */
			return _n( '%s space', '%s spaces', $count, 'jetonomy' ); // jt-terms-ok: plural forms for a noun that was not renamed.
	}
}

/**
 * "N nouns" with the number formatted for the locale, plural-correct in every
 * language. See count_label_format().
 *
 * @param int    $count Number being counted.
 * @param string $noun  One of: space, topic, reply, member, category.
 * @return string Unescaped.
 */
function count_label( int $count, string $noun ): string {
	return sprintf( count_label_format( $count, $noun ), number_format_i18n( $count ) );
}

/**
 * Whether the owner (or a filter) renamed a built-in noun. A renamed noun has
 * only the two forms the owner typed, so counts fall back to "number + label";
 * built-in nouns get every plural form of the site's language.
 *
 * @param string $noun space, topic, reply, member or category.
 */
function noun_is_renamed( string $noun ): bool {
	$settings = get_option( 'jetonomy_settings', array() );
	return '' !== trim( (string) ( $settings[ $noun . '_label_singular' ] ?? '' ) . (string) ( $settings[ $noun . '_label_plural' ] ?? '' ) )
		|| has_filter( 'jetonomy_label' )
		|| ( 'space' === $noun && has_filter( 'jetonomy_space_label' ) );
}

/**
 * The noun alone, in the plural form that fits $count - for stats that print
 * the number and its label as separate elements ("2" above "replies").
 *
 * @param int    $count Number the noun describes.
 * @param string $noun  topic, reply, member, category or space.
 * @return string
 */
function count_noun( int $count, string $noun ): string {
	return trim( sprintf( count_label_format( $count, $noun ), '' ) );
}

/**
 * The "x ago" a topic card shows: when the topic was created, unless the site filters it (for example to the latest
 * reply, which is what list sorting follows).
 *
 * @since 2.2.2
 *
 * @param object $post    Topic row.
 * @param string $context 'list' (forum, Q&A and ideas cards) or 'feed' (feed cards).
 * @return string Human "x ago" text.
 */
function post_card_time( object $post, string $context = 'list' ): string {
	/**
	 * Filters the time a topic card shows, as a MySQL datetime in UTC. Return `$post->last_reply_at` to show the
	 * latest activity, the time the "Latest" sort follows.
	 *
	 * @since 2.2.2
	 *
	 * @param string $time    Default: the topic's created_at.
	 * @param object $post    Topic row.
	 * @param string $context 'list' or 'feed'.
	 */
	$time = (string) apply_filters( 'jetonomy_post_card_time', (string) $post->created_at, $post, $context );
	return time_ago( '' !== $time ? $time : (string) $post->created_at );
}

/**
 * A published topic's stored view count on a list row (topic row and feed card).
 *
 * Reads the stored number only: it carries no data-jt-view-post, so a list page never counts a view.
 *
 * @param object $post Topic row.
 */
function echo_topic_views( object $post ): void {
	/**
	 * Whether topic lists show each topic's view count. The topic page always shows it.
	 *
	 * @since 2.2.2
	 * @param bool   $show Default true.
	 * @param object $post Topic row.
	 */
	if ( 'publish' !== ( $post->status ?? '' ) || ! apply_filters( 'jetonomy_show_topic_views_in_lists', true, $post ) ) {
		return;
	}
	$views = (int) ( $post->view_count ?? 0 );
	/* translators: %s: number of views. */
	$label = sprintf( _n( '%s view', '%s views', $views, 'jetonomy' ), number_format_i18n( $views ) );
	?>
	<span class="jt-view-count jt-list-views" title="<?php echo esc_attr( $label ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
		<?php jetonomy_echo_icon( 'eye', 14 ); ?>
		<span class="n" aria-hidden="true"><?php echo esc_html( number_format_i18n( $views ) ); ?></span>
	</span>
	<?php
}

/**
 * The site owner's label for a "Space". Back-compat wrapper over jetonomy_label()
 * kept so all existing space_label() call sites (150+) keep working untouched.
 *
 * @param bool $plural True for the plural form.
 * @param bool $lower  True to lowercase (for mid-sentence use, e.g. "join this space").
 * @return string
 */
function space_label( bool $plural = false, bool $lower = false ): string {
	return jetonomy_label( 'space', $plural, $lower );
}

function now(): string {
	return current_time( 'mysql', true );
}

/**
 * The verb a space type uses for "create something here".
 *
 * Single source of truth for the compose label, used by the composer heading,
 * the space CTA button, the BuddyPress tab CTA and the browser tab title, so a
 * Q&A space says "Ask a Question" everywhere.
 *
 * @param string $space_type Space type: qa, ideas, feed, or anything else (forum).
 * @return string
 */
function compose_label( string $space_type ): string {
	switch ( $space_type ) {
		case 'qa':
			$label = __( 'Ask a Question', 'jetonomy' );
			break;
		case 'ideas':
			$label = __( 'Share an Idea', 'jetonomy' );
			break;
		case 'feed':
			$label = __( 'New Status', 'jetonomy' );
			break;
		default:
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			$label = sprintf( __( 'Create %s', 'jetonomy' ), jetonomy_label( 'topic' ) );
			break;
	}

	/**
	 * Filter the compose label for a space type.
	 *
	 * @param string $label      Resolved label.
	 * @param string $space_type The space type it was resolved for.
	 */
	return (string) apply_filters( 'jetonomy_compose_label', $label, $space_type );
}

/**
 * The post type a space type creates.
 *
 * Paired with {@see compose_label()} so the two never drift apart.
 *
 * @param string $space_type Space type: qa, ideas, feed, or anything else (forum).
 * @return string
 */
function compose_post_type( string $space_type ): string {
	$map = array(
		'qa'    => 'question',
		'ideas' => 'idea',
		'feed'  => 'status',
	);
	return $map[ $space_type ] ?? 'topic';
}

/**
 * Format a stored UTC MySQL datetime as a UTC ISO-8601 instant with a literal `Z`.
 *
 * All Jetonomy datetime columns are written via {@see now()} (`current_time('mysql', true)`),
 * i.e. already GMT/UTC. This is therefore a pure reformat with no offset math: the value
 * is reinterpreted as UTC and rendered as `Y-m-d\TH:i:s\Z` (e.g. `2026-06-13T05:17:42Z`).
 *
 * Serializers emit this as an additive `*_gmt` field so the app can format relative-then-
 * absolute time in the site owner's WordPress timezone client-side. The transport contract is
 * UTC ISO-8601 with `Z`; do NOT convert to site-local here (that is the display layer's job,
 * per docs/standards/datetime-timezone.md).
 *
 * `gmdate('c')` is deliberately avoided because it emits `+00:00` rather than the `Z` the
 * cross-plugin timestamp standard specifies.
 *
 * @param string|null $utc_mysql Stored UTC datetime (`Y-m-d H:i:s`), or null/empty/zero-date.
 * @return string|null ISO-8601 UTC string ending in `Z`, or null when the input is empty.
 */
function to_iso8601_z( ?string $utc_mysql ): ?string {
	if ( empty( $utc_mysql ) || '0000-00-00 00:00:00' === $utc_mysql ) {
		return null;
	}
	$ts = strtotime( $utc_mysql . ' UTC' );
	return $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : null;
}

/**
 * Whether the private-messaging (DM) feature is available on this request.
 *
 * The Pro private-messaging extension registers its `/messages/` route via the
 * `jetonomy_template_map` filter only when the extension is enabled AND licensed
 * (its boot() ran). Gate every Messages / DM link on this so it never points at a
 * 404 when Pro is installed but messaging is off. Result is cached per request.
 *
 * @return bool True when the messages route is registered.
 */
function messaging_active(): bool {
	static $active = null;
	if ( null === $active ) {
		$active = array_key_exists( 'messages', (array) apply_filters( 'jetonomy_template_map', array() ) );
	}
	return (bool) $active;
}

/**
 * Where "Message" on a member's profile leads, or '' for no button.
 *
 * Jetonomy Pro's own messaging when it is active; otherwise whichever
 * messenger the site runs (WPMediaVerse, BuddyNext...) supplies its link
 * through the filter. Jetonomy renders the button; the messenger owns the
 * conversation.
 *
 * @param \WP_User $member The member being viewed.
 */
function member_message_url( \WP_User $member ): string {
	$url = messaging_active() ? route_url( 'messages' ) . '?to=' . rawurlencode( user_handle( $member ) ) : '';

	/**
	 * Filter the link behind a profile's Message button ('' hides it).
	 *
	 * A messenger that is not Jetonomy's own (Pro messaging stands down while
	 * WPMediaVerse is active) returns a link that opens a conversation with
	 * this member.
	 *
	 * @since 2.0.2
	 *
	 * @param string   $url    Link, or '' for no button.
	 * @param \WP_User $member The member being viewed.
	 */
	return (string) apply_filters( 'jetonomy_member_message_url', $url, $member );
}

/**
 * The DOM event a profile's Message button fires, or '' for none.
 *
 * For a messenger that opens in the page rather than at a URL (WPMediaVerse's
 * chat panel listens for `mvs-open-conversation`). The button dispatches the
 * event on `document` with `detail.userId`; the messenger does the rest. Only
 * consulted when member_message_url() is ''.
 *
 * @param \WP_User $member The member being viewed.
 */
function member_message_event( \WP_User $member ): string {
	/**
	 * Filter the DOM event a profile's Message button dispatches ('' hides it).
	 *
	 * @since 2.0.3
	 *
	 * @param string   $event  Event name, or '' for no button.
	 * @param \WP_User $member The member being viewed.
	 */
	return (string) apply_filters( 'jetonomy_member_message_event', '', $member );
}

/**
 * Resolve the requesting client's IP, honouring a trusted reverse-proxy chain.
 *
 * Single source of truth for "who is this request from" — used by IP-bans and
 * rate limiting. Defaults to REMOTE_ADDR, the only value an attacker cannot
 * forge. X-Forwarded-For is honoured ONLY when the request demonstrably arrived
 * through a proxy the site owner declared via `jetonomy_trusted_proxies`;
 * otherwise the header is attacker-controlled and trusting it would let anyone
 * spoof their IP to dodge a ban or reset a rate-limit bucket. Behind a CDN /
 * reverse proxy the owner adds the edge IP(s) to the filter and bans/limits then
 * see the real visitor. `jetonomy_client_ip` allows a full override.
 *
 * @return string Client IP (may be empty if REMOTE_ADDR is unset, e.g. CLI).
 */
function client_ip(): string {
	$remote = isset( $_SERVER['REMOTE_ADDR'] )
		? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) )
		: '';

	$ip = $remote;

	/**
	 * Trusted reverse-proxy / CDN addresses (exact REMOTE_ADDR match). Empty by
	 * default so X-Forwarded-For is ignored unless the request really came from
	 * a declared proxy.
	 *
	 * @param string[] $proxies Trusted proxy IPs.
	 */
	$trusted = (array) apply_filters( 'jetonomy_trusted_proxies', array() );

	if ( '' !== $remote && ! empty( $trusted ) && in_array( $remote, $trusted, true ) ) {
		$xff = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_FORWARDED_FOR'] ) )
			: '';
		if ( '' !== $xff ) {
			// XFF is "client, proxy1, proxy2…". Walk right-to-left, skip our own
			// trusted proxies, and take the first remaining address — the real
			// client as seen at our edge. A spoofed left-hand entry can't promote
			// itself past a trusted hop.
			foreach ( array_reverse( array_map( 'trim', explode( ',', $xff ) ) ) as $candidate ) {
				if ( '' === $candidate || in_array( $candidate, $trusted, true ) ) {
					continue;
				}
				if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
					$ip = $candidate;
				}
				break;
			}
		}
	}

	/**
	 * Final resolved client IP. Override for setups the trusted-proxy logic
	 * above does not cover.
	 *
	 * @param string $ip     Resolved IP.
	 * @param string $remote Raw REMOTE_ADDR.
	 */
	return (string) apply_filters( 'jetonomy_client_ip', $ip, $remote );
}

/**
 * Whether a name impersonates the site or its staff.
 *
 * Compared case-insensitively after trimming and collapsing whitespace, so
 * "  ADMIN  " and "Admin" are both caught. Substring matching is deliberately
 * NOT used: "Adminah" and "Support Sarah" are legitimate names, and blocking
 * them would be a worse failure than the one this prevents.
 *
 * The site title is included because impersonating the community itself is the
 * same attack with a different word.
 *
 * @param string $name Candidate name.
 * @return bool
 */
function is_reserved_display_name( string $name ): bool {
	// Compared as it reads on screen: "&#65;dmin" is "Admin".
	$normalized = strtolower( trim( preg_replace( '/\s+/', ' ', plain_text( $name ) ) ?? '' ) );
	if ( '' === $normalized ) {
		return false;
	}

	$reserved = array(
		'admin',
		'administrator',
		'moderator',
		'mod',
		'staff',
		'support',
		'owner',
		'root',
		'system',
		'webmaster',
		'official',
	);

	$site_title = strtolower( trim( plain_text( (string) get_bloginfo( 'name' ) ) ) );
	if ( '' !== $site_title ) {
		$reserved[] = $site_title;
	}

	/**
	 * Filter the reserved names members may not publish as.
	 *
	 * Security boundary: PATCH /users/me rejects anything matching this list,
	 * so entries are enforced server-side. Values are compared lowercased and
	 * whitespace-collapsed.
	 *
	 * @since 1.9.3
	 *
	 * @param string[] $reserved   Reserved names, lowercase.
	 * @param string   $normalized The name being checked, normalized.
	 */
	$reserved = (array) apply_filters( 'jetonomy_reserved_display_names', $reserved, $normalized );

	return in_array( $normalized, array_map( 'strtolower', $reserved ), true );
}

/**
 * The @handle to show for a member.
 *
 * The EMIT half of the mention contract. `jetonomy_resolve_mention_handles`
 * turns a typed handle back into a user; this decides what handle we put in
 * front of them in the first place - the composer typeahead, the profile page
 * title, schema alternateName.
 *
 * Both halves are needed and they must agree. Jetonomy shipped only the resolve
 * half, so a member whose partner plugin gives them a custom slug was offered
 * as `@their-nicename` here and `@their-slug` there. Mentions still resolved,
 * because resolution was already filterable - but the two products showed a
 * different handle for the same person, which is the split the nicename work
 * was meant to close.
 *
 * Default is `user_nicename`: WordPress's own public slug, and the field
 * BuddyNext documents as the shared contract. Falls back to `user_login` only
 * when nicename is somehow empty.
 *
 * Distinct from user_display_name(): the handle is an IDENTIFIER people type
 * after an `@`, the display name is a label. A site may well show real names
 * and still mention by handle.
 *
 * @param int|\WP_User|object $user User ID, WP_User, or a row carrying user_id.
 * @return string Handle without the leading `@`, or '' when unresolvable.
 */
function user_handle( $user ): string {
	if ( ! $user instanceof \WP_User ) {
		$user_id = is_object( $user )
			? (int) ( $user->user_id ?? $user->ID ?? 0 )
			: (int) $user;

		$user = $user_id > 0 ? get_userdata( $user_id ) : null;
	}
	if ( ! $user instanceof \WP_User ) {
		return '';
	}

	$handle = (string) $user->user_nicename;
	if ( '' === trim( $handle ) ) {
		$handle = (string) $user->user_login;
	}

	/**
	 * Filter the @handle shown for a member.
	 *
	 * MUST be paired with `jetonomy_resolve_mention_handles`. Anything returned
	 * here will be typed back at us by members, so whatever claims a handle on
	 * emit has to claim it on resolve too - otherwise the composer offers a
	 * mention the parser cannot resolve, which is the exact failure BuddyNext's
	 * Handle contract warns about.
	 *
	 * @since 1.9.3
	 *
	 * @param string   $handle Resolved handle, no leading '@'.
	 * @param \WP_User $user   The user.
	 */
	return (string) apply_filters( 'jetonomy_user_handle', $handle, $user );
}

/**
 * The set of names a member is allowed to publish as.
 *
 * WordPress does not let a member author an arbitrary display name: wp-admin
 * offers a "Display name publicly as" select built from permutations of fields
 * they already own. The front-end editor offers the same set, so a member cannot
 * publish as "Administrator", take another member's exact name, or store a name
 * that matches none of core's own options.
 *
 * Shared by the form that renders the select and the endpoint that validates the
 * submission, so the two cannot disagree about what is allowed.
 *
 * The member's CURRENT display_name is always included, exactly as core does.
 * A stored name that is not a permutation of anything is kept; excluding it would
 * make saving the form fail or silently rename the member. New arbitrary values
 * still cannot be introduced.
 *
 * @param \WP_User $user    User to build choices for.
 * @param array    $pending Name parts being saved in the same request
 *                          (first_name, last_name, nickname), used instead of
 *                          the stored ones so a save can be checked before it
 *                          writes anything.
 * @return string[] Unique, non-empty candidate names.
 */
function display_name_choices( \WP_User $user, array $pending = array() ): array {
	$first = (string) ( $pending['first_name'] ?? get_user_meta( $user->ID, 'first_name', true ) );
	$last  = (string) ( $pending['last_name'] ?? get_user_meta( $user->ID, 'last_name', true ) );
	$nick  = (string) ( $pending['nickname'] ?? get_user_meta( $user->ID, 'nickname', true ) );

	$choices = array(
		(string) $user->display_name,
		(string) $user->user_login,
		$nick,
		$first,
		$last,
		trim( $first . ' ' . $last ),
		trim( $last . ' ' . $first ),
	);

	// Strip names that impersonate the site or its staff. This is applied to the
	// CHOICES, not just to the submitted value, so the select never offers one
	// and PATCH /users/me - which validates against this same list - rejects it.
	//
	// It has to live here rather than on display_name alone, because the parts
	// are member-writable through the same endpoint: setting
	// nickname="Administrator" and then selecting it was a two-call
	// impersonation that the first version of this check missed entirely
	$choices = array_filter(
		$choices,
		static fn( $name ) => ! is_reserved_display_name( (string) $name )
	);
	// The current name stays selectable even when reserved (an account literally
	// named "admin"): keeping it changes nothing, while dropping it emptied the
	// required select and blocked every profile save. Only NEW reserved values
	// are refused.
	array_unshift( $choices, (string) $user->display_name );

	/**
	 * Filter the names a member may publish as.
	 *
	 * Add to this to offer another form (e.g. a pseudonym field); remove from it
	 * to stop offering the raw username. Anything not in the returned list is
	 * rejected by PATCH /users/me, so this is a security boundary, not a
	 * cosmetic one - do not add unvalidated user input.
	 *
	 * @since 1.9.3
	 *
	 * @param string[] $choices Candidate names.
	 * @param \WP_User $user    The user.
	 */
	$choices = (array) apply_filters( 'jetonomy_display_name_choices', $choices, $user );

	return array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $choices ) ) ) ) );
}

/**
 * How members are identified across the community.
 *
 * One reader for the setting so the templates, REST and CLI cannot disagree -
 * which is exactly what happened with the jetonomy_user_display_name filter,
 * whose own docblock admits it "does not affect REST/CLI payloads". A site
 * using that filter shows handles on the web and display names in the app.
 *
 * @return string 'display_name' | 'handle' | 'both'.
 */
function name_display_mode(): string {
	$settings = get_option( 'jetonomy_settings', array() );
	$mode     = isset( $settings['member_name_display'] ) ? (string) $settings['member_name_display'] : 'display_name';

	return in_array( $mode, array( 'display_name', 'handle', 'both' ), true ) ? $mode : 'display_name';
}

/**
 * The name to show for a member on any display surface.
 *
 * THE single source of truth for "what do we call this person on screen",
 * paired with get_profile_url() for "where does their name link to". Every
 * byline, member row, mention chip, moderation card AND the REST/CLI payloads
 * resolve through here, so the site-wide member_name_display setting and the
 * jetonomy_user_display_name filter apply once, uniformly - web and app cannot
 * disagree.
 *
 * Default chain is display_name -> user_nicename -> user_login. The fallbacks
 * matter: display_name can be empty on users created by an importer or a raw
 * SQL insert, and an empty byline reads as a broken row.
 *
 * @param int|\WP_User|object $user User ID, WP_User, or a row from one of our own
 *                                  tables carrying user_id (or ID).
 * @return string Display name, or '' when the user does not exist.
 */
function user_display_name( $user ): string {
	if ( ! $user instanceof \WP_User ) {
		// Callers legitimately hold three different things: a user ID, a WP_User,
		// or a row from one of Jetonomy's own tables (space_members joins, member
		// lists) which is a stdClass carrying user_id. Casting a stdClass to int
		// emits a warning and yields 0, so a member row rendered an EMPTY name -
		// which is how the managed-by card lost its names. Resolve by id and let
		// get_userdata()'s cache absorb the lookup.
		$user_id = is_object( $user )
			? (int) ( $user->user_id ?? $user->ID ?? 0 )
			: (int) $user;

		$user = $user_id > 0 ? get_userdata( $user_id ) : null;
	}
	if ( ! $user instanceof \WP_User ) {
		return '';
	}

	$name = (string) $user->display_name;
	if ( '' === trim( $name ) ) {
		$name = (string) $user->user_nicename;
	}
	if ( '' === trim( $name ) ) {
		$name = (string) $user->user_login;
	}

	/*
	 * Site-owner choice of how members are identified.
	 *
	 * display_name is NOT unique - WordPress lets any number of accounts share
	 * one, and a community with two "Alex Rivera" bylines gives a reader
	 * nothing to tell them apart. user_nicename is unique (WP enforces it) and
	 * is already the handle @mentions resolve against, so it is the honest
	 * identifier; it is just never shown outside the mention picker.
	 *
	 * Default stays 'display_name' so nothing changes on update. Applied here,
	 * BEFORE the filter below, so a developer override still wins over the
	 * setting rather than the other way round.
	 */
	$handle = (string) $user->user_nicename;
	switch ( name_display_mode() ) {
		case 'handle':
			if ( '' !== trim( $handle ) ) {
				$name = '@' . $handle;
			}
			break;
		case 'both':
			// Skip the suffix when it would just repeat the name - a member
			// whose display_name IS their nicename does not need "bob @bob".
			if ( '' !== trim( $handle ) && strcasecmp( $name, $handle ) !== 0 ) {
				$name = $name . ' @' . $handle;
			}
			break;
		default:
			// 'display_name' mode (the default). WordPress does not make
			// display_name unique, so two accounts can both read "Alex
			// Rivera" and leave a reader nothing to tell them apart. Append
			// the unique handle ONLY when this name is actually shared on the
			// site - names that collide with no one are left untouched, so
			// most communities never see an @handle they did not ask for.
			if (
				'' !== trim( $handle )
				&& strcasecmp( $name, $handle ) !== 0
				&& '' !== trim( (string) $user->display_name )
				&& $name === (string) $user->display_name
				&& display_name_is_shared( $name )
			) {
				$name = $name . ' @' . $handle;
			}
			break;
	}

	/**
	 * Filter the name shown for a member on display surfaces.
	 *
	 * Return $user->user_nicename to show handles, $user->user_login to show
	 * usernames, or compose anything else. Applies uniformly across web, REST
	 * and CLI - every surface routes through user_display_name().
	 *
	 * @since 1.9.3
	 *
	 * @param string   $name Resolved display name.
	 * @param \WP_User $user The user.
	 */
	return (string) apply_filters( 'jetonomy_user_display_name', $name, $user );
}

/**
 * Whether a member's display_name is shared by another account on this site.
 *
 * WordPress does not make display_name unique; user_display_name() appends the
 * unique @handle for the members whose name actually collides. Backed by a
 * cached set (see colliding_display_names()) so a member list of N rows costs
 * one lookup, not N queries.
 *
 * @param string $display_name The name being rendered.
 * @return bool True when 2+ accounts share this display_name.
 */
function display_name_is_shared( string $display_name ): bool {
	$key = strtolower( trim( $display_name ) );

	return '' !== $key && isset( colliding_display_names()[ $key ] );
}

/**
 * The set of display_names shared by 2+ accounts, keyed lower-cased for O(1)
 * lookup. Cached in a transient (object-cache-backed when a persistent drop-in
 * is present, DB-backed otherwise) and busted whenever a user is registered,
 * renamed or removed - see the $bust_user_row hook in class-jetonomy.php.
 *
 * @return array<string,bool> Map of lower-cased colliding display_name => true.
 */
function colliding_display_names(): array {
	$cached = get_transient( 'jetonomy_display_name_collisions' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	global $wpdb;
	// ponytail: one unindexed GROUP BY scan of wp_users, cached until a user is
	// added/renamed/removed. Fine at community scale; if a site ever reaches
	// millions of users, maintain a collisions table on the user-write path.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$rows = $wpdb->get_col(
		"SELECT LOWER(TRIM(display_name)) FROM {$wpdb->users}
		 WHERE display_name <> ''
		 GROUP BY LOWER(TRIM(display_name)) HAVING COUNT(*) > 1"
	);

	$set = array_fill_keys( array_map( 'strval', (array) $rows ), true );
	set_transient( 'jetonomy_display_name_collisions', $set, DAY_IN_SECONDS );

	return $set;
}

/**
 * Jetonomy's OWN community profile URL for a user - the internal
 * /{base}/u/{login}/ route, NEVER routed off-site.
 *
 * This is the base for Jetonomy-owned surfaces (the edit form, notification
 * settings, the badges section, digest preferences). To LINK TO a member's
 * profile - which a site may deliberately route to BuddyPress / BuddyNext /
 * Ultimate Member - use get_profile_url() instead.
 *
 * @param int $user_id The user ID.
 * @return string The URL, or '' when the user does not exist.
 */
function community_profile_url( int $user_id ): string {
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return '';
	}

	// The nicename, not the login: it is WordPress's URL-safe public slug. A login
	// with "@" (email-as-username), a space or non-ASCII never survives the
	// rewrite round trip, because WP_MatchesMapRegex re-encodes the match.
	return route_url( 'profile', $user->user_nicename );
}

/**
 * The member a /u/{slug}/ route names, or null.
 *
 * Profile links carry the nicename; links shared before 2.0.2 carried the
 * login, so that still resolves - except an email-shaped slug, which is never
 * looked up as a login: on an email-as-username site that would let anyone
 * confirm an address belongs to a member.
 *
 * @param string $slug The route slug.
 * @return \WP_User|null
 */
function profile_user( string $slug ): ?\WP_User {
	if ( '' === $slug ) {
		return null;
	}
	$user = get_user_by( 'slug', $slug );
	if ( ! $user ) {
		$login = rawurldecode( $slug );
		$user  = is_email( $login ) ? false : get_user_by( 'login', $login );
	}
	// A profile whose account is paused for deletion is not found by others (2.2.3).
	if ( $user && in_array( (int) $user->ID, Privacy::hidden_author_ids( get_current_user_id() ), true ) ) {
		return null;
	}
	return $user ?: null;
}

/**
 * Get the profile URL for a user - i.e. where this member's PROFILE lives.
 *
 * Returns Jetonomy's own profile URL by default, but is filterable to point at
 * BuddyPress, BuddyBoss, Ultimate Member or any other profile system. Use this
 * to LINK TO a member (byline, avatar, "view profile"). For Jetonomy's OWN
 * edit/settings/badges/digest screens use get_profile_action_url() - those must
 * not follow this filter off-site.
 *
 * @param int $user_id The user ID.
 * @return string The profile URL.
 */
function get_profile_url( int $user_id ): string {
	$default = community_profile_url( $user_id );
	if ( '' === $default ) {
		return '';
	}
	$user = get_userdata( $user_id );

	/**
	 * Filter the user profile URL.
	 *
	 * Allows third-party plugins (BuddyPress, BuddyBoss, Ultimate Member)
	 * to override where user profile links point to.
	 *
	 * @param string $url     The default Jetonomy profile URL.
	 * @param int    $user_id The user ID.
	 * @param object $user    The WP_User object.
	 */
	return (string) apply_filters( 'jetonomy_profile_url', $default, $user_id, $user );
}

/**
 * URL of a Jetonomy-OWNED profile action screen (edit, notification settings,
 * badges, digest preferences).
 *
 * These live on Jetonomy's own community route, so they are built on the
 * UNFILTERED community_profile_url() and never break when a site routes member
 * profiles off-site via jetonomy_profile_url (a foreign profile page has no
 * /edit/ or notification-preferences screen).
 *
 * Each action is INDEPENDENTLY remappable via the jetonomy_profile_action_url
 * filter, so an integration (BuddyNext, BuddyPress, Ultimate Member) can later
 * route, say, notification settings to its own screen while leaving the rest on
 * Jetonomy - per action, not all-or-nothing.
 *
 * @param string $action  One of: profile, edit, notification-settings, my-topics, badges, digest.
 * @param int    $user_id The user ID.
 * @return string The URL, or '' when the user does not exist.
 */
function get_profile_action_url( string $action, int $user_id ): string {
	$base = community_profile_url( $user_id );
	if ( '' === $base ) {
		return '';
	}
	$edit = route_url( 'edit-profile', get_userdata( $user_id )->user_nicename );

	$urls = array(
		'profile'               => $base,
		'edit'                  => $edit,
		'notification-settings' => $edit . '#notification-preferences',
		'my-topics'             => trailingslashit( $base ) . 'posts/',
		'badges'                => $base . '#jt-badges',
		'digest'                => $edit . '#digest-preferences',
	);
	$url  = $urls[ $action ] ?? $base;

	/**
	 * Filter a Jetonomy-owned profile-action deep-link.
	 *
	 * Return your own URL to route a specific action to a foreign profile system
	 * (BuddyNext, BuddyPress, Ultimate Member). $action is a stable key - branch
	 * on it to remap only the screens your integration provides and let the rest
	 * stay on Jetonomy.
	 *
	 * @since 1.9.4
	 * @param string $url     Default Jetonomy-owned action URL.
	 * @param string $action  Action key (profile|edit|notification-settings|my-topics|badges|digest; my-topics added in 2.2.0).
	 * @param int    $user_id The user ID.
	 */
	return (string) apply_filters( 'jetonomy_profile_action_url', $url, $action, $user_id );
}

/**
 * Top-level replies rendered per page on a topic.
 *
 * Single source of truth for the `replies_per_page` setting, shared by the
 * view that paginates the thread and by reply_permalink(), which has to
 * compute the SAME page the view would render or every deep link lands on
 * the wrong one.
 *
 * @return int Always >= 1.
 */
function replies_per_page(): int {
	$settings = get_option( 'jetonomy_settings', array() );
	return max( 1, (int) ( $settings['replies_per_page'] ?? 30 ) );
}

/**
 * A space's front URL.
 *
 * Kept as a public entry point for integrations in other plugins; it is a
 * thin wrapper over route_url( 'space', ... ) with an empty-slug guard.
 *
 * @param string $space_slug Space slug.
 * @return string Front URL, or '' when the slug is unusable.
 */
function space_permalink( string $space_slug ): string {
	$space_slug = trim( $space_slug, '/' );

	return '' === $space_slug ? '' : route_url( 'space', $space_slug );
}

/**
 * Permalink to a single reply, paged to where the reply actually renders.
 *
 * THE single producer of reply deep links. Every surface that points at a
 * reply — notifications (web, REST, email), the profile's reply list, JSON-LD
 * accepted answers, the FluentCommunity profile block — routes through here.
 * Callers must not build '#reply-' . $id themselves: that anchor targets an element
 * that is usually not on the rendered page, because the thread paginates.
 *
 * Slugs are passed in rather than resolved here: most callers already hold
 * them from a JOIN, and re-querying Post + Space per link would put two
 * queries on every row of a notification list.
 *
 * ?rpg is omitted for page 1 so the canonical topic URL stays clean — that is
 * the page a bare topic URL already renders, and adding ?rpg=1 would fork one
 * page into two URLs for crawlers.
 *
 * No ?rsort is emitted, deliberately. Reply::page_of() computes the page under
 * Reply::DEFAULT_SORT, so the link must let the view fall back to that same
 * default — inheriting the linking reader's sort would put the anchor on a
 * different page, and 'best' would make the link rot as votes move. See the
 * ordering contract on Reply::page_of().
 *
 * $page is an optimisation for callers that ALREADY know which page the reply
 * is on and would otherwise pay a COUNT to re-derive it. The single-post view
 * is the reason it exists: every reply it renders is on the page it just
 * fetched, so passing $reply_page turns a per-card query into zero. A 30-reply
 * thread would otherwise issue 30+ COUNTs to render 30 permalinks — the N+1
 * the repo's big-site rule exists to prevent. Callers that genuinely don't
 * know (notifications, the profile reply list, the off-page accepted-answer
 * callout) omit it and let page_of() resolve.
 *
 * @param string   $space_slug Space slug.
 * @param string   $post_slug  Post (topic) slug.
 * @param int      $reply_id   Reply ID.
 * @param int|null $page       Known 1-based page, or null to compute it.
 * @return string Deep-link URL, or '' when the slugs are unusable.
 */
function reply_permalink( string $space_slug, string $post_slug, int $reply_id, ?int $page = null ): string {
	if ( '' === $space_slug || '' === $post_slug || $reply_id < 1 ) {
		return '';
	}

	$url  = route_url( 'post', $space_slug, $post_slug );
	$page = null !== $page ? max( 1, $page ) : Models\Reply::page_of( $reply_id, replies_per_page() );

	if ( $page > 1 ) {
		$url = add_query_arg( 'rpg', $page, $url );
	}

	return $url . '#reply-' . $reply_id;
}

/**
 * Shorten text to at most $len characters at a word boundary, with an ellipsis
 * when anything was cut. The one way titles are shortened in notices and emails,
 * so a title never ends mid-word ("...knowledge ba").
 *
 * @param string $text Plain text (a title or excerpt).
 * @param int    $len  Maximum characters kept before the ellipsis.
 * @return string
 */
function short_title( string $text, int $len = 50 ): string {
	$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	if ( mb_strlen( $text ) <= $len ) {
		return $text;
	}
	$cut = mb_substr( $text, 0, $len );
	// Byte offset of an ASCII space, so substr() never splits a multibyte character.
	// One long word (or a language without spaces) is cut at the length instead.
	$space = strrpos( $cut, ' ' );
	if ( $space ) {
		$cut = substr( $cut, 0, $space );
	}
	return rtrim( $cut, " \t,.;:-" ) . '…';
}

/**
 * The bare span "5 minutes" for a UTC MySQL datetime, for phrases that carry their own words ("voted %s ago").
 *
 * @param string $gmt UTC datetime from the database.
 * @return string Empty when the datetime is empty, invalid, or in the future beyond a few minutes of clock skew.
 */
function time_span( string $gmt ): string {
	$ts = ( '' === $gmt || str_starts_with( $gmt, '0000' ) ) ? false : strtotime( $gmt . ' UTC' );
	// A future date is not "ago": say nothing rather than claim the past.
	if ( ! $ts || $ts > time() + 300 ) {
		return '';
	}
	return human_time_diff( min( $ts, time() ), time() );
}

/**
 * "5 minutes ago" for a UTC MySQL datetime. One translatable string, so a language can place the number and the word
 * where it needs them (concatenating "ago" onto the number cannot be reordered).
 *
 * @param string $gmt UTC datetime from the database.
 * @return string Empty when time_span() is empty.
 */
function time_ago( string $gmt ): string {
	$span = time_span( $gmt );
	/* translators: %s: human-readable time difference. */
	return '' === $span ? '' : sprintf( __( '%s ago', 'jetonomy' ), $span );
}

/**
 * The one timezone a stored time is shown in.
 *
 * Every time is stored in UTC and shown through date_label(), which asks here, so an admin screen, a member page and an
 * email never disagree about which day a moment falls on. The default is the site's timezone; the filter lets a site show
 * each member their own.
 *
 * @since 2.1.0
 *
 * @param int $user_id Member the time is shown to, 0 for the current context.
 * @return \DateTimeZone
 */
function display_timezone( int $user_id = 0 ): \DateTimeZone {
	/**
	 * Filter the timezone Jetonomy shows times in.
	 *
	 * @since 2.1.0
	 *
	 * @param \DateTimeZone $timezone The site timezone.
	 * @param int           $user_id  Member the time is shown to, 0 when not known.
	 */
	return apply_filters( 'jetonomy_display_timezone', wp_timezone(), $user_id );
}

/**
 * Format a stored UTC time for display, in display_timezone(). The one formatter for every time Jetonomy shows.
 *
 * @since 2.1.0
 *
 * @param string|int|null $utc      UTC 'Y-m-d H:i:s' (a string with its own offset is honoured), or a Unix timestamp.
 * @param string          $fallback Returned for a blank, zero or unparseable time.
 * @param string|null     $format   PHP date format; the site's date format when null.
 * @param int             $user_id  Member the time is shown to, for the display_timezone filter.
 * @return string
 */
function date_label( $utc, string $fallback = '', ?string $format = null, int $user_id = 0 ): string {
	if ( is_int( $utc ) ) {
		$timestamp = $utc;
	} else {
		$utc = trim( (string) $utc );
		if ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) {
			return $fallback;
		}
		try {
			$timestamp = ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return $fallback;
		}
	}
	$label = (string) wp_date( $format ?? (string) get_option( 'date_format' ), $timestamp, display_timezone( $user_id ) );
	return '' === $label ? $fallback : $label;
}

/**
 * A stored UTC time as the value of a datetime-local input, in display_timezone(): `Y-m-dTH:i`.
 *
 * The inverse of the parse the save routes already do (typed time in display_timezone() to UTC), so a time never moves
 * on save. Take substr( 0, 10 ) for a date input.
 *
 * @since 2.1.0
 *
 * @param string|null $utc Stored UTC time.
 * @return string Empty for a blank or unparseable time.
 */
function datetime_local_input( ?string $utc ): string {
	return date_label( (string) $utc, '', 'Y-m-d\TH:i' );
}

/**
 * UTC datetime bounds of one calendar day in display_timezone().
 *
 * "The 5th" starts and ends at the display timezone's midnight, not at 00:00 UTC. Rows stay stored in UTC.
 *
 * @since 2.2.0
 *
 * @param string $ymd Calendar day (YYYY-MM-DD) in display_timezone(); today when blank.
 * @return array{0:string,1:string} UTC start and end (Y-m-d H:i:s).
 */
function day_bounds_utc( string $ymd = '' ): array {
	$utc = new \DateTimeZone( 'UTC' );
	$ymd = '' === $ymd ? date_label( time(), '', 'Y-m-d' ) : $ymd;
	try {
		$start = new \DateTimeImmutable( $ymd . ' 00:00:00', display_timezone() );
	} catch ( \Exception $e ) {
		return array( '1970-01-01 00:00:00', '1970-01-01 00:00:00' ); // An unreadable day matches nothing.
	}
	return array(
		$start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		$start->modify( '+1 day' )->modify( '-1 second' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
	);
}

/**
 * SQL expression for the display_timezone() calendar day of a UTC datetime column, for DATE() / GROUP BY buckets.
 *
 * The offset is an integer, so the fragment is safe to interpolate; $column is trusted, never user input.
 *
 * ponytail: one offset (today's) for the whole range, so rows within an hour of midnight in a week with a DST change can
 * land on the neighbouring day; group in PHP with date_label() where a report needs exact days.
 *
 * @since 2.2.0
 *
 * @param string $column Column name.
 * @return string
 */
function display_time_sql( string $column ): string {
	$offset = (int) display_timezone()->getOffset( new \DateTimeImmutable( 'now' ) );
	return 0 === $offset ? "DATE({$column})" : "DATE(DATE_ADD({$column}, INTERVAL {$offset} SECOND))";
}

/**
 * Lower-case a string without requiring the mbstring extension (a host without it must not fatal a community page).
 * Without mbstring the fallback is strtolower(), which is ASCII-only: "Élite" stays "Élite".
 *
 * @param string $text Text.
 * @return string
 */
function lower( string $text ): string {
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
}

/**
 * Upper-case the first character of a translated or owner-labelled phrase, in any alphabet.
 *
 * The PHP function ucfirst() works on bytes: it does nothing for "élite" or "über" and is wrong for any phrase a translator or the
 * site owner started with a lowercase word. Without mbstring it falls back to ucfirst().
 *
 * @since 2.2.0
 * @param string $text Phrase.
 * @return string
 */
function upper_first( string $text ): string {
	if ( ! function_exists( 'mb_strtoupper' ) ) {
		return ucfirst( $text );
	}
	return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
}

/**
 * Run a callback in a member's own language and put the language back afterwards.
 *
 * The one place that decides "this text is for that member": notification sentences, instant emails, digests and
 * push bodies all go through it, so a row written while the site (or the actor) was in one language reads in the
 * recipient's. A member with no language of their own, or one that is not installed, gets the current language.
 *
 * @since 2.2.0
 * @param int      $user_id Member whose language to use (0 = leave the language alone).
 * @param callable $fn      Callback; its return value is returned.
 * @return mixed
 */
function in_user_locale( int $user_id, callable $fn ) {
	// switch_to_user_locale() returns false when nothing changed, and then pushes nothing to restore.
	$switched = $user_id > 0 && switch_to_user_locale( $user_id );
	try {
		return $fn();
	} finally {
		if ( $switched ) {
			restore_previous_locale();
		}
	}
}

/**
 * Whether a string is only ASCII digits, without requiring the ctype extension.
 *
 * @param string $text Text.
 * @return bool
 */
function is_digits( string $text ): bool {
	return 1 === preg_match( '/^[0-9]+$/D', $text );
}

/**
 * PHP extensions Jetonomy needs for every feature but degrades without (it never fatals on their absence).
 *
 * @return string[] Names of the missing extensions.
 */
function missing_php_extensions(): array {
	$missing = array();
	foreach ( array( 'mbstring', 'dom', 'ctype' ) as $ext ) {
		if ( ! extension_loaded( $ext ) ) {
			$missing[] = $ext;
		}
	}
	return $missing;
}

/**
 * Resolve a deep-link URL for a notification's target object.
 *
 * Single source of truth for notification deep links. Used by the notifier,
 * the mentions dispatcher, and the notifications REST controller, and passed
 * as the `$link` argument of the `jetonomy_notification_created` action so
 * consumers (e.g. BuddyNext's central notification center) can mirror the
 * notification 1:1 without re-deriving the URL from object IDs.
 *
 * @param string $object_type 'post', 'reply', or 'user'.
 * @param int    $object_id   The target object ID.
 * @return string Deep-link URL, or '' if unresolvable.
 */
function notification_deep_link( string $object_type, int $object_id ): string {
	if ( 'post' === $object_type ) {
		$post = Models\Post::find( $object_id );
		if ( ! $post ) {
			return '';
		}
		$space = Models\Space::find( (int) $post->space_id );
		if ( ! $space ) {
			return '';
		}
		return route_url( 'post', $space->slug, $post->slug );
	}

	if ( 'reply' === $object_type ) {
		$reply = Models\Reply::find( $object_id );
		if ( ! $reply ) {
			return '';
		}
		$post = Models\Post::find( (int) $reply->post_id );
		if ( ! $post ) {
			return '';
		}
		$space = Models\Space::find( (int) $post->space_id );
		if ( ! $space ) {
			return '';
		}
		return reply_permalink( (string) $space->slug, (string) $post->slug, $object_id );
	}

	if ( 'user' === $object_type ) {
		return get_profile_url( $object_id );
	}

	if ( 'space' === $object_type ) {
		$space = Models\Space::find( $object_id );
		return $space ? route_url( 'space', $space->slug ) : '';
	}

	/**
	 * Resolve a deep link for an object type free doesn't know about (e.g. Pro's
	 * 'message'/'conversation'). Lets Pro map its own object types to URLs
	 * without free hardcoding a Pro route. Existing types return above, so this
	 * only fires for unknown types — zero behavior change for them.
	 *
	 * @param string $url         Default ('').
	 * @param string $object_type Notification object type.
	 * @param int    $object_id   Notification object id.
	 */
	return (string) apply_filters( 'jetonomy_notification_deep_link', '', $object_type, $object_id );
}

/**
 * Where a given recipient should land to act on a pending join request.
 *
 * Single source of truth for the three surfaces that link a `join_request`
 * notification: the email (Notifier), the /notifications/ page, and the REST
 * bell dropdown. All three build the URL here, so the bell never resolves a join
 * request to an empty URL.
 *
 * Recipient-dependent by necessity: wp-admin cap-holders get the Join
 * Requests tab, everyone else (space admins and moderators who own the space
 * but not wp-admin) gets the front-end members page. It must NOT be the
 * space-mod queue at /s/{slug}/mod/, which renders pending FLAGS only — the
 * approve / reject UI for join requests lives on the members page.
 *
 * @param int         $recipient_id WP user id of the notification recipient.
 * @param object|null $space        Space row.
 * @return string URL, or '' when the space is gone.
 */
function join_request_url_for( int $recipient_id, $space ): string {
	if ( ! $space ) {
		return '';
	}

	// EVERY recipient lands on the frontend pending-requests anchor - admins
	// included. The capability branch that sent jetonomy_manage_spaces /
	// manage_options holders to the wp-admin Join Requests tab meant the same
	// notification promised one destination and delivered two, and QA kept
	// reproducing "empty moderation screen" for the admin audience. The frontend members page approves/rejects for both
	// audiences, and the wp-admin tab remains reachable through Spaces > Edit
	// for owners who prefer it. $recipient_id stays in the signature: the
	// notifier passes it per-recipient and a filter may re-branch on it.
	unset( $recipient_id );

	// #jt-pending-requests anchors the pending list on the members page, so a
	// space with many members doesn't land the reader above the fold and away
	// from the thing the notification was about.
	return route_url( 'space-members', $space->slug ) . '#jt-pending-requests';
}

/**
 * Get a linked avatar + name for a user.
 *
 * Returns HTML with avatar and display name wrapped in a profile link.
 *
 * @param int    $user_id    The user ID.
 * @param string $avatar_class CSS class for avatar size (jt-avatar-sm, jt-avatar-md).
 * @param int    $avatar_size  Avatar pixel size.
 * @param bool   $show_name   Whether to show the display name.
 * @return string HTML output.
 */
function get_user_link( int $user_id, string $avatar_class = 'jt-avatar-sm', int $avatar_size = 30, bool $show_name = true ): string {
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		// Unknown / anonymous author: show a generic user-silhouette icon rather
		// than a "??" placeholder, so the avatar reads as a real (if nameless)
		// person instead of looking broken.
		return '<span class="jt-avatar jt-avatar-anon ' . esc_attr( $avatar_class ) . '">'
			. jetonomy_icon( 'user', max( 14, (int) round( $avatar_size * 0.6 ) ) )
			. '</span>';
	}

	$url  = get_profile_url( $user_id );
	$name = user_display_name( $user );
	// Resolve through Avatar::display_url() so a real uploaded avatar (local /
	// BuddyPress / Gravatar-that-exists) is shown, and members with no real
	// avatar fall back to initials instead of Gravatar's generic mystery-person.
	$avatar_url = Avatar::display_url( $user_id, $avatar_size * 2 );
	$initials   = strtoupper( mb_substr( $name, 0, 2 ) );

	// The hidden .jt-avatar-fallback sibling is the initials the reader sees
	// if the image URL is dead - view.js swaps the pair on the img's error
	// event. Same contract as templates/partials/avatar.php: an <img> with no fallback renders as broken-image alt
	// text in Firefox when the upload behind it has been deleted.
	$avatar_html = $avatar_url
		? '<img src="' . esc_url( $avatar_url ) . '" alt="' . esc_attr( $name ) . '" class="jt-avatar ' . esc_attr( $avatar_class ) . '" width="' . (int) $avatar_size . '" height="' . (int) $avatar_size . '" loading="lazy">'
			. '<span class="jt-avatar ' . esc_attr( $avatar_class ) . ' jt-avatar-fallback" hidden>' . esc_html( $initials ) . '</span>'
		: '<span class="jt-avatar ' . esc_attr( $avatar_class ) . '">' . esc_html( $initials ) . '</span>';

	$name_html = $show_name ? ' <span class="jt-user-name">' . esc_html( $name ) . '</span>' : '';

	if ( $url ) {
		// Avatar-only links would otherwise be announced as the initials.
		$label = $show_name ? '' : ' aria-label="' . esc_attr( $name ) . '"';
		return '<a href="' . esc_url( $url ) . '" class="jt-user-link"' . $label . '>' . $avatar_html . $name_html . '</a>';
	}

	return $avatar_html . $name_html;
}

/**
 * Return the URL where a space admin should land to edit a space.
 *
 * 1.4.0 G5 shipped the front-end edit view at /community/s/:slug/edit/, so
 * this now defaults to that URL. Integrators can flip the filter back to
 * false to send admins to wp-admin instead, e.g. for a custom workflow.
 *
 * @param object $space Space row (must have `slug` and `id`).
 * @return string Absolute URL.
 */
function get_space_edit_url( $space ): string {
	$slug = isset( $space->slug ) ? (string) $space->slug : '';
	$id   = isset( $space->id ) ? (int) $space->id : 0;

	/**
	 * Filter whether to use the front-end space-edit URL (G5).
	 *
	 * Default true since G5 shipped in 1.4.0. Set false to route the
	 * sidebar Edit-space link to wp-admin instead.
	 *
	 * @param bool   $use_frontend Whether to return the front-end URL.
	 * @param object $space        Space row.
	 */
	$use_frontend = (bool) apply_filters( 'jetonomy_use_frontend_space_edit', true, $space );

	if ( $use_frontend && '' !== $slug ) {
		return route_url( 'edit-space', rawurlencode( $slug ) );
	}

	if ( $id > 0 ) {
		return admin_url( 'admin.php?page=jetonomy-spaces&edit=' . $id );
	}

	return admin_url( 'admin.php?page=jetonomy-spaces' );
}

/**
 * Return 'admin' / 'moderator' / null for a user in a space.
 *
 * Thin namespaced wrapper around `Models\SpaceMember::role_label()` so
 * templates can write `\Jetonomy\get_space_role_label( $author_id, $space_id )`
 * without a long-form class reference. The model method is the source
 * of truth for the per-request cache; this helper only exists for
 * template ergonomics (1.4.0 G3).
 *
 * Templates that render a list of authors should call
 * `Models\SpaceMember::warm_role_cache($space_id, $author_ids)` BEFORE
 * the loop so each per-row call here is O(1) instead of O(N).
 *
 * @param int $user_id
 * @param int $space_id
 * @return ?string  'admin' | 'moderator' | null
 */
function get_space_role_label( int $user_id, int $space_id ): ?string {
	if ( $user_id <= 0 || $space_id <= 0 ) {
		return null;
	}
	return \Jetonomy\Models\SpaceMember::role_label( $space_id, $user_id );
}

/**
 * Header logo URL for Jetonomy-rendered surfaces (emails, blocks, shortcodes).
 *
 * Themes own the site header — this helper exists for surfaces Jetonomy
 * renders itself. Filterable via `jetonomy_header_logo` so extensions
 * (e.g. Pro white-label) can override the default with a custom URL.
 *
 * @since 1.4.1
 *
 * @param string $default Default logo URL when no override is set.
 * @return string Filtered logo URL (may be empty for "no logo, use site name").
 */
function header_logo( string $default = '' ): string {
	/**
	 * Filter the header logo URL used by Jetonomy-rendered surfaces.
	 *
	 * @param string $url The current logo URL. Empty string means "no logo set".
	 */
	return (string) apply_filters( 'jetonomy_header_logo', $default );
}

/**
 * Footer text for Jetonomy-rendered surfaces (emails, blocks, shortcodes).
 *
 * Filterable via `jetonomy_footer_text` so extensions (e.g. Pro white-label)
 * can replace the default copy with their own.
 *
 * @since 1.4.1
 *
 * @param string $default Default footer text.
 * @return string Filtered footer text (may be empty).
 */
function footer_text( string $default = '' ): string {
	/**
	 * Filter the footer text used by Jetonomy-rendered surfaces.
	 *
	 * @param string $text The current footer text. May be empty.
	 */
	return (string) apply_filters( 'jetonomy_footer_text', $default );
}

/**
 * jetonomy_settings option merged with SEO defaults (single source of truth).
 *
 * The admin SEO checkboxes render "Default: On" via `?? true`, but the
 * consumers used `empty($settings['seo_x'])` which treats an absent key as OFF
 * — so a fresh install had the sitemap/noindex features silently disabled
 * despite the UI. Routing BOTH the render and the consumers through this
 * defaults union makes them agree, and it applies to existing installs on the
 * next page load (an activation seed would never re-fire on a plugin update).
 *
 * Uses the `+` union (stored values win, only absent keys fall to defaults) so
 * an admin's explicit `false`/`0` is preserved.
 *
 * @return array
 */
function seo_settings(): array {
	$defaults = array(
		'seo_schema'           => true,
		'seo_sitemap'          => true,
		'seo_noindex_profiles' => true,
		'seo_noindex_search'   => true,
		'seo_post_title'       => '{post_title} - {space_name} | {site_name}',
		'seo_space_title'      => '{space_name} | {site_name}',
		'seo_twitter_handle'   => '',
		'seo_default_og_image' => '',
	);
	$stored   = get_option( 'jetonomy_settings', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	return $stored + $defaults;
}

/**
 * Echo the <option> list for a space's visibility, from the one source of truth.
 *
 * Every form that offers the choice calls this, so none of them can drift out of
 * step with the `visibility` enum again — which is what let a hidden space be
 * silently republished as public (see Space::visibility_levels()).
 *
 * `$current` matters more than it looks: passing the space's real value is what
 * makes selected() mark it. A form that offers no option matching the stored
 * value does not fail loudly — it quietly shows the first one and saves that.
 *
 * @param string $current The space's stored visibility, '' when creating.
 */
function space_visibility_options( string $current = '' ): void {
	$options = array();
	foreach ( \Jetonomy\Models\Space::visibility_levels() as $value => $level ) {
		/* translators: 1: visibility level, e.g. "Private". 2: what it means. */
		$options[ $value ] = sprintf( _x( '%1$s: %2$s', 'space visibility option', 'jetonomy' ), $level['label'], $level['description'] );
	}
	echo_space_options( $options, $current );
}

/**
 * Echo the <option> list for a space's type, with what each one is for.
 *
 * @param string $current The space's stored type.
 */
function space_type_options( string $current = 'forum' ): void {
	echo_space_options(
		array(
			/* translators: %s: plural reply label. */
			'forum' => sprintf( __( 'Forum: discussions and %s', 'jetonomy' ), jetonomy_label( 'reply', true, true ) ),
			'qa'    => __( 'Q&A: questions with accepted answers', 'jetonomy' ),
			/* translators: %s: plural member label. */
			'ideas' => sprintf( __( 'Ideas: feedback voted by %s', 'jetonomy' ), jetonomy_label( 'member', true, true ) ),
			'feed'  => __( 'Feed: short-form posts', 'jetonomy' ),
		),
		$current
	);
}

/**
 * Echo the <option> list for a space's join policy, with how people get in.
 *
 * @param string $current The space's stored join policy.
 */
function space_join_policy_options( string $current = 'open' ): void {
	echo_space_options(
		array(
			'open'     => __( 'Open: anyone can join', 'jetonomy' ),
			'approval' => __( 'Requires Approval: a moderator accepts each request', 'jetonomy' ),
			'invite'   => __( 'Invite Only: only people you invite can join', 'jetonomy' ),
		),
		$current
	);
}

/**
 * Echo the <option> list for a space's status, with what still works in it.
 *
 * @param string $current The space's stored status.
 */
function space_status_options( string $current = 'active' ): void {
	echo_space_options(
		array(
			'active'   => __( 'Active: open for reading and posting', 'jetonomy' ),
			'archived' => __( 'Archived: finished, kept for reading only', 'jetonomy' ),
			'locked'   => __( 'Locked: paused, reading only until you make it active again', 'jetonomy' ),
		),
		$current
	);
}

/**
 * Echo <option> tags and mark the stored value.
 *
 * @param array<string,string> $options Labels keyed by stored value.
 * @param string               $current The stored value.
 */
function echo_space_options( array $options, string $current ): void {
	foreach ( $options as $value => $label ) {
		printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
	}
}

/**
 * Human label for a space's stored `visibility` enum.
 *
 * Reads Space::visibility_levels(), the same source space_visibility_options()
 * uses, so a listing badge and the form that set it always agree.
 *
 * @param string $visibility Stored enum value.
 * @return string
 */
function space_visibility_label( string $visibility ): string {
	$levels = \Jetonomy\Models\Space::visibility_levels();
	return isset( $levels[ $visibility ]['label'] )
		? (string) $levels[ $visibility ]['label']
		: ucfirst( $visibility );
}

/**
 * Translated name per space role, keyed by the stored role. The one map for the members page, the admin access
 * rules and the client-side role labels, so a role is never shown as ucfirst() of its raw value.
 *
 * @return array<string, string>
 */
function space_role_labels(): array {
	return array(
		'viewer'    => __( 'Viewer', 'jetonomy' ),
		'member'    => __( 'Member', 'jetonomy' ), // jt-terms-ok: space role name.
		'moderator' => __( 'Moderator', 'jetonomy' ),
		'admin'     => __( 'Admin', 'jetonomy' ),
	);
}

/**
 * Translated name per roadmap idea status (Post::valid_idea_statuses()), for the roadmap columns and the activity log.
 *
 * @since 2.1.0
 *
 * @return array<string, string>
 */
function idea_status_labels(): array {
	return array(
		'planned'     => __( 'Planned', 'jetonomy' ),
		'in_progress' => __( 'In Progress', 'jetonomy' ),
		'shipped'     => __( 'Shipped', 'jetonomy' ),
		'declined'    => __( 'Declined', 'jetonomy' ),
	);
}

/**
 * Translated name per access-rule type (role, capability, trust level, membership).
 *
 * @since 2.1.0
 *
 * @return array<string, string>
 */
function access_rule_type_labels(): array {
	return array(
		'role'        => __( 'Role', 'jetonomy' ),
		'capability'  => __( 'Capability', 'jetonomy' ),
		'trust_level' => __( 'Trust level', 'jetonomy' ),
		'membership'  => __( 'Membership', 'jetonomy' ),
	);
}

/**
 * Human labels for the post/reply `status` enum, keyed by stored value.
 *
 * One map for the Content and Replies screens, which each carried their own
 * copy for the filter tabs while their status badge printed ucfirst() of the
 * raw enum instead — so the tab said "Published" and the badge said "Publish",
 * and neither badge could be translated at all.
 *
 * @param bool $with_all Include the 'all' pseudo-status the filter tabs use.
 * @return array<string, string>
 */
function content_status_labels( bool $with_all = false ): array {
	$labels = array(
		'publish' => __( 'Published', 'jetonomy' ),
		'pending' => __( 'Pending', 'jetonomy' ),
		'spam'    => __( 'Spam', 'jetonomy' ),
		'trash'   => __( 'Trash', 'jetonomy' ),
	);

	return $with_all ? array( 'all' => __( 'All', 'jetonomy' ) ) + $labels : $labels;
}

/**
 * Human label for a single post/reply status.
 *
 * @param string $status Stored enum value.
 * @return string
 */
function content_status_label( string $status ): string {
	$labels = content_status_labels();
	return $labels[ $status ] ?? ucfirst( $status );
}

/**
 * Human label for a space's stored `status` enum.
 *
 * The raw enum is a machine value - untranslatable, and wrong in any language that
 * does not capitalise like English - so the label is translated here.
 *
 * @param string $status Stored enum value.
 * @return string
 */
function space_status_label( string $status ): string {
	switch ( $status ) {
		case 'active':
			return __( 'Active', 'jetonomy' );
		case 'archived':
			return __( 'Archived', 'jetonomy' );
		case 'locked':
			return __( 'Locked', 'jetonomy' );
		default:
			return ucfirst( $status );
	}
}

/**
 * Human label for a space's stored `join_policy` enum.
 *
 * Same reasoning as space_status_label(). Casing is fixed here once instead
 * of drifting between forms ("Invite Only" in wp-admin, "Invite only" on the
 * front end).
 *
 * @param string $policy Stored enum value.
 * @return string
 */
function space_join_policy_label( string $policy ): string {
	switch ( $policy ) {
		case 'open':
			return __( 'Open', 'jetonomy' );
		case 'approval':
			return __( 'Requires Approval', 'jetonomy' );
		case 'invite':
			return __( 'Invite Only', 'jetonomy' );
		default:
			return ucfirst( $policy );
	}
}

/**
 * A web address typed into a setting, checked as typed.
 *
 * On its own, esc_url_raw() turns "not a url" into a plausible http://not%20a%20url,
 * so a save that relied on it said "saved" over a broken value. Accepts an
 * http(s) address with a real host name (localhost included) or a
 * site-relative path.
 *
 * @param string $raw Value as typed.
 * @return string|null The cleaned address, '' for empty, or null when it is not an address.
 */
function http_url( string $raw ): ?string {
	$raw = trim( $raw );
	if ( '' === $raw ) {
		return '';
	}
	if ( '/' === $raw[0] && ! str_starts_with( $raw, '//' ) ) {
		return esc_url_raw( $raw );
	}
	$parts = wp_parse_url( $raw );
	$host  = (string) ( $parts['host'] ?? '' );
	// Browsers take HTTPS:// and Unicode domain names (bücher.de); check the
	// host in its ASCII form, or with letters standing in when intl is missing.
	$ascii = $host;
	if ( preg_match( '/[^\x00-\x7F]/', $host ) ) {
		$ascii = function_exists( 'idn_to_ascii' ) ? (string) idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 ) : (string) preg_replace( '/[^\x00-\x7F]/u', 'a', $host );
	}
	$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
	if ( in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $ascii && false !== filter_var( $ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
		return esc_url_raw( $raw, array( 'http', 'https' ) );
	}
	return null;
}

/**
 * A full web address typed into a setting, or null. For addresses used off the
 * site, where a relative path cannot resolve: the app's links and logo, email
 * images, share images, canonicals and API endpoints.
 *
 * @param string $raw Value as typed.
 * @return string|null '' for empty, the cleaned address, or null.
 */
function absolute_url( string $raw ): ?string {
	$url = http_url( $raw );
	return null === $url || str_starts_with( $url, '/' ) ? null : $url;
}

/**
 * The networks in a topic's Share menu, after the "Copy link" row.
 *
 * Each entry is `[ 'id' => slug, 'label' => text, 'url' => https template, 'icon' => glyph slug ]`.
 * The template carries `{url}` and `{title}`, which the browser fills with the
 * encoded topic address and title. `icon` names a glyph the app ships (x,
 * facebook, linkedin, bluesky); anything else shows the link glyph.
 *
 * @return array<int, array{id: string, label: string, url: string, icon: string}>
 */
function share_networks(): array {
	$networks = array(
		array(
			'id'    => 'x',
			'label' => 'Twitter / X',
			'url'   => 'https://twitter.com/intent/tweet?url={url}&text={title}',
			'icon'  => 'x',
		),
		array(
			'id'    => 'facebook',
			'label' => 'Facebook',
			'url'   => 'https://www.facebook.com/sharer/sharer.php?u={url}',
			'icon'  => 'facebook',
		),
		array(
			'id'    => 'linkedin',
			'label' => 'LinkedIn',
			'url'   => 'https://www.linkedin.com/sharing/share-offsite/?url={url}',
			'icon'  => 'linkedin',
		),
		array(
			'id'    => 'bluesky',
			'label' => 'Bluesky',
			'url'   => 'https://bsky.app/intent/compose?text={title}%20{url}',
			'icon'  => 'bluesky',
		),
	);

	/**
	 * Filters the networks offered in the topic Share menu.
	 *
	 * Add, remove or reorder entries. Entries without an id, a label or an
	 * https:// URL template are dropped.
	 *
	 * @param array $networks Each `[ id, label, url, icon ]`.
	 */
	$networks = apply_filters( 'jetonomy_share_networks', $networks );

	$clean = array();
	foreach ( (array) $networks as $network ) {
		if ( ! is_array( $network ) || empty( $network['id'] ) || empty( $network['label'] ) || empty( $network['url'] ) ) {
			continue;
		}
		if ( ! preg_match( '#^https://#i', (string) $network['url'] ) ) {
			continue;
		}
		$clean[] = array(
			'id'    => sanitize_key( (string) $network['id'] ),
			'label' => wp_strip_all_tags( (string) $network['label'] ),
			'url'   => (string) $network['url'],
			'icon'  => sanitize_key( (string) ( $network['icon'] ?? '' ) ),
		);
	}
	return $clean;
}

/**
 * The image a share card shows: the page's own image when it resolves to a
 * full address, else the Default share image, the site logo, then the site icon.
 * One chain for Free's head and Pro's SEO extension, so the two cannot drift.
 *
 * @param string $route_image The page's own image (space cover, SEO image, first inline image), may be site-relative.
 * @return string A full address, or '' when the site has no image at all.
 */
function share_image( string $route_image = '' ): string {
	if ( str_starts_with( $route_image, '/' ) && ! str_starts_with( $route_image, '//' ) ) {
		$route_image = home_url( $route_image );
	}
	$image = absolute_url( $route_image ) ?? '';
	if ( '' === $image ) {
		$image = absolute_url( (string) ( get_option( 'jetonomy_settings', array() )['seo_default_og_image'] ?? '' ) ) ?? '';
	}
	if ( '' === $image ) {
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		$image   = $logo_id > 0 ? (string) wp_get_attachment_image_url( $logo_id, 'full' ) : '';
	}
	return '' !== $image ? $image : (string) get_site_icon_url( 512 );
}

/**
 * The refusal for an address field that is not a web address, worded once.
 *
 * @param string $label What the owner or member calls the field, e.g. "Cover image".
 * @return \WP_Error 400 jetonomy_invalid_url.
 */
function invalid_url_error( string $label ): \WP_Error {
	return new \WP_Error(
		'jetonomy_invalid_url',
		/* translators: %s: field label, e.g. "Cover image". */
		sprintf( __( '%s must be a full address starting with http:// or https://.', 'jetonomy' ), $label ),
		array( 'status' => 400 )
	);
}

/**
 * Whether a host plugin (BuddyNext) has taken over a surface Jetonomy would otherwise run itself.
 *
 * Jetonomy works alone and is fully wired when a host is active, and never depends on it: the host answers this
 * filter, Jetonomy yields. Surfaces:
 *
 * - `auth`: sign-in, sign-up, lost password and email verification. Jetonomy's `/auth/*` account routes are not
 *   registered and its login block links to the host's pages (`wp_login_url()`, `wp_registration_url()`).
 * - `notification_prefs`: the Web and Email notification choices. The member's profile shows one link to the host's
 *   settings in place of Jetonomy's matrix; the digest choice stays when the host has none.
 * - `digest_prefs`: the email digest choice, for a host that carries it too. Off by default: the digest row stays on the
 *   member's settings while only Web and Email are the host's.
 * - `setup`: first-run onboarding. The activation redirect does not send the owner to Jetonomy's setup wizard.
 *
 * @since 2.2.0
 *
 * @param string $surface auth|notification_prefs|digest_prefs|setup.
 */
function host_owns( string $surface ): bool {
	/**
	 * Filter whether a host plugin owns a Jetonomy surface.
	 *
	 * @since 2.2.0
	 *
	 * @param bool   $owns    Default false: Jetonomy runs the surface itself.
	 * @param string $surface auth|notification_prefs|digest_prefs|setup.
	 */
	return (bool) apply_filters( 'jetonomy_host_owns', false, $surface );
}

/**
 * The notification choices a member can switch on or off, with what each is set to now.
 *
 * One list for the profile screen and the REST API (GET /users/me), so the website and the app offer the same rows
 * with the same words. "web" is the bell row and the push that goes with it; "email" is the email.
 *
 * @since 2.2.2
 *
 * @param int $user_id Member.
 * @return array<int,array{type:string,label:string,web:bool,email:bool}>
 */
function member_notification_prefs( int $user_id ): array {
	$profile  = Models\UserProfile::find_by_user( $user_id );
	$settings = $profile ? json_decode( $profile->settings ?? '{}', true ) : array();
	$prefs    = is_array( $settings['notifications'] ?? null ) ? $settings['notifications'] : array();
	$defaults = get_option( 'jetonomy_settings', array() )['notification_defaults'] ?? array();
	$replies  = jetonomy_label( 'reply', true, true );
	$types    = array(
		/* translators: 1: reply label (e.g. "Reply"). 2: the item replied to, lowercase (e.g. "topic" or "reply"). */
		'reply_to_post'       => upper_first( sprintf( __( '%1$s to your %2$s', 'jetonomy' ), $replies, jetonomy_label( 'topic', true, true ) ) ),
		/* translators: 1: reply label (e.g. "Reply"). 2: the item replied to, lowercase (e.g. "topic" or "reply"). */
		'reply_to_reply'      => upper_first( sprintf( __( '%1$s to your %2$s', 'jetonomy' ), $replies, $replies ) ),
		'mention'             => __( 'Mention (@username)', 'jetonomy' ),
		/* translators: %s: plural topic label. */
		'vote_on_post'        => sprintf( __( 'Votes on your %s', 'jetonomy' ), jetonomy_label( 'topic', true, true ) ),
		'accepted_answer'     => __( 'Your answer accepted', 'jetonomy' ),
		'idea_status_changed' => __( 'Status changes on your ideas', 'jetonomy' ),
		'new_post_in_sub'     => __( 'New activity where you follow', 'jetonomy' ),
		'badge_earned'        => __( 'Badge earned', 'jetonomy' ),
		'join_request_result' => __( 'Your join request was answered', 'jetonomy' ),
	);
	if ( messaging_active() ) {
		$types['message'] = __( 'Private message', 'jetonomy' );
	}
	/**
	 * Notification types the member can switch on or off here. Jetonomy Pro adds 'announcement' while Site
	 * announcements is enabled, so a Free-only site never shows a switch that does nothing.
	 *
	 * @since 2.1.0
	 * @param array<string,string> $notif_types Type slug => label.
	 */
	$types = (array) apply_filters( 'jetonomy_profile_notification_types', $types );

	$rows = array();
	foreach ( $types as $key => $label ) {
		$rows[] = array(
			'type'  => (string) $key,
			'label' => (string) $label,
			'web'   => isset( $prefs[ $key ]['web'] ) ? ! empty( $prefs[ $key ]['web'] ) : (bool) ( $defaults[ $key ]['web'] ?? true ),
			'email' => isset( $prefs[ $key ]['email'] ) ? ! empty( $prefs[ $key ]['email'] ) : Notifications\Notifier::default_email( (string) $key, (array) $defaults ),
		);
	}
	return $rows;
}

/**
 * Whether BuddyNext is running next to Jetonomy. For presentation only (a link, a note, a hint): never gate behaviour
 * on it, ask `host_owns()` instead so any host can answer the same way.
 *
 * @since 2.2.0
 */
function buddynext_active(): bool {
	return defined( 'BUDDYNEXT_VERSION' );
}

/**
 * The site's own registration page, when it has one.
 *
 * Returns its URL when the owner runs their own sign-up (extra fields, terms, names), so the login card's Register tab
 * can link there like every other Jetonomy sign-up link, and '' when the default form applies and Jetonomy's short inline
 * form can be used. A plugin can change the register_url filter (caught by wp_registration_url()) or redirect
 * wp-login.php?action=register instead; the second kind never touches wp_registration_url(), so User Registration &
 * Membership is recognised by its own member-registration-page setting (only while the plugin is active), and the
 * jetonomy_external_registration_url filter lets any other plugin say the same.
 *
 * @since 2.1.0
 *
 * @return string URL of the site's registration page, or '' for the default form.
 */
function external_registration_url(): string {
	$url = '';

	if ( wp_registration_url() !== site_url( 'wp-login.php?action=register', 'login' ) ) {
		$url = wp_registration_url();
	} elseif ( class_exists( 'UserRegistration' ) ) {
		$page_id = (int) get_option( 'user_registration_member_registration_page_id', 0 );
		if ( $page_id > 0 && 'publish' === get_post_status( $page_id ) ) {
			$url = (string) get_permalink( $page_id );
		}
	}

	/**
	 * Filter the URL of the site's own registration page. Return '' to keep Jetonomy's inline form.
	 *
	 * @since 2.1.0
	 *
	 * @param string $url The detected registration page URL, or '' for the default form.
	 */
	return (string) apply_filters( 'jetonomy_external_registration_url', $url );
}

/**
 * Read a yes/no value strictly: true/false, 1/0, or the strings true/false, 1/0,
 * yes/no, on/off in any case. Anything else answers null, so a caller refuses it
 * instead of guessing ("false" is a non-empty string, which a cast reads as true).
 *
 * @since 2.1.0
 *
 * @param mixed $raw Value from a CLI flag or a loosely typed input.
 * @return bool|null
 */
function strict_bool( $raw ): ?bool {
	if ( is_bool( $raw ) ) {
		return $raw;
	}
	if ( 1 === $raw || 0 === $raw ) {
		return 1 === $raw;
	}
	if ( is_string( $raw ) ) {
		$value = strtolower( trim( $raw ) );
		if ( in_array( $value, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}
	}
	return null;
}

/**
 * Read a whole number strictly: an int, or a string of digits with an optional
 * minus sign. Anything else ("abc", "5abc", "0x1A", "1.5", "") answers null, where
 * a cast would have read 0 or 5.
 *
 * @since 2.1.0
 *
 * @param mixed $raw Value from a CLI argument or a form field.
 * @return int|null
 */
function strict_int( $raw ): ?int {
	if ( is_int( $raw ) ) {
		return $raw;
	}
	if ( is_string( $raw ) && preg_match( '/^\s*-?[0-9]{1,18}\s*$/', $raw ) ) {
		return (int) $raw;
	}
	return null;
}

/**
 * Fire a template render action so one extension's failure cannot take the page down.
 *
 * Templates fire dozens of `jetonomy_*` actions that other plugins print into
 * (post actions, sidebar slots, composer toolbar...). A callback that throws
 * mid-page truncated the whole community page; here the failure stays inside
 * its own region: that region's partial output is discarded, the error is
 * logged and `jetonomy_render_action_failed` fires, and the page carries on.
 * Same arguments and hook name as `do_action()`, so every existing listener
 * keeps working and `did_action()` still counts it.
 *
 * Use it for hooks fired while a template renders. Hooks fired from models,
 * controllers and background jobs keep plain `do_action()`.
 *
 * @since 2.2.0
 *
 * @param string $hook    Action name.
 * @param mixed  ...$args Arguments passed to the listeners.
 */
function render_action( string $hook, ...$args ): void {
	global $wp_current_filter;

	$depth = is_array( $wp_current_filter ) ? count( $wp_current_filter ) : 0;
	ob_start();
	try {
		do_action( $hook, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the caller passes a literal jetonomy_ name.
		echo ob_get_clean(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of the listeners, escaped by each.
	} catch ( \Throwable $e ) {
		ob_end_clean();
		// do_action() pushed its name onto the filter stack and never popped it.
		if ( is_array( $wp_current_filter ) ) {
			array_splice( $wp_current_filter, $depth );
		}
		error_log( sprintf( 'Jetonomy: a listener on "%s" threw and was skipped: %s in %s:%d', $hook, $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		/**
		 * A render-action listener threw. The region was skipped, the page continued.
		 *
		 * @since 2.2.0
		 *
		 * @param string     $hook The action that was being fired.
		 * @param \Throwable $e    What the listener threw.
		 */
		do_action( 'jetonomy_render_action_failed', $hook, $e );
	}
}

/**
 * Whether the app is on for this site; see the filter below.
 *
 * @since 2.2.2
 */
function app_enabled(): bool {
	/**
	 * Whether the Jetonomy mobile app may sign in to this site.
	 *
	 * Off by default: the app is a Jetonomy Pro benefit, and Pro turns it on while its licence is valid. `/app/config` (`app_enabled`) and every
	 * door that issues an app credential (password sign-in, the app-connect exchange, the core authorize screen for the
	 * app's scheme, the scheme handed to BuddyNext's bridge) read this one answer, so a site the app is off for can
	 * never be signed in to by it.
	 *
	 * @since 2.2.2
	 *
	 * @param bool $enabled Default false.
	 */
	return (bool) apply_filters( 'jetonomy_app_enabled', false );
}

/**
 * The one refusal every app-credential door returns while the app is off for this site.
 *
 * @since 2.2.2
 */
function app_disabled_error(): \WP_Error {
	return new \WP_Error(
		'jetonomy_app_disabled',
		__( 'The app is not available for this community. Ask the site owner, or use the website.', 'jetonomy' ),
		array( 'status' => 403 )
	);
}

/**
 * Run a callback under a MySQL named lock, so two requests cannot interleave a read-change-write.
 *
 * The one lock helper for Free and Pro (slug claims, enabled-extension list, idempotent writes). The name is scoped to
 * this site's table prefix, so a multisite network or two installs sharing a server never block each other. If the lock
 * cannot be had within `$wait` seconds the callback still runs, un-serialised: a stuck lock must never lose the
 * owner's click or a member's post. The lock is always released, even when the callback throws.
 *
 * @since 2.2.0
 *
 * @param string   $name Short lock name, e.g. 'space_slug'.
 * @param callable $fn   Work to run while holding the lock; its return value is returned.
 * @param int      $wait Seconds to wait for the lock.
 * @return mixed Whatever `$fn` returns.
 */
function with_lock( string $name, callable $fn, int $wait = 5 ) {
	return DB\Lock::run( $name, $fn, $wait );
}

/**
 * Is the bundled EDD licensing SDK complete enough to load?
 *
 * A partial build or extract that keeps the entry file but drops `src/` would fatal the moment the SDK instantiates one
 * of its classes. The one check for Free and Pro; both load the SDK only when it answers true.
 *
 * @since 2.2.0
 */
function edd_sdk_complete(): bool {
	$dir = JETONOMY_DIR . 'libs/edd-sl-sdk/';
	return file_exists( $dir . 'edd-sl-sdk.php' ) && file_exists( $dir . 'src/Versions.php' );
}

/**
 * Ids of the Pro extensions that are switched on.
 *
 * Free never reads Pro's option: Pro answers through the `jetonomy_enabled_extensions` filter, so the storage can change
 * without touching Free. Empty without Pro.
 *
 * @since 2.2.0
 *
 * @return string[]
 */
function enabled_extensions(): array {
	/**
	 * Ids of the enabled extensions. Jetonomy Pro fills this.
	 *
	 * @since 2.2.0
	 *
	 * @param string[] $ids Extension ids. Default empty.
	 */
	return array_values( array_filter( (array) apply_filters( 'jetonomy_enabled_extensions', array() ), 'is_string' ) );
}

/**
 * The product name wp-admin shows in headings, banners and help text.
 *
 * The one source for Free and Pro: White Label fills `jetonomy_brand_name` from its Brand Name setting.
 *
 * @since 2.2.0
 *
 * @return string Unescaped.
 */
function brand_name(): string {
	/**
	 * Filters the product name shown in wp-admin headings and help text.
	 *
	 * @since 2.0.2
	 *
	 * @param string $name Product name. Default "Jetonomy".
	 */
	return (string) apply_filters( 'jetonomy_brand_name', __( 'Jetonomy', 'jetonomy' ) );
}
