<?php
/**
 * Gutenberg blocks registration.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

use Jetonomy\Models\Category;
use Jetonomy\Models\Space;

defined( 'ABSPATH' ) || exit;

/**
 * Register Gutenberg blocks (server-side rendered).
 *
 * Each block renders via a shortcode callback — keeps logic DRY.
 * Block settings (count, space_id, etc.) map to shortcode attributes.
 */
class Blocks {

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_filter( 'pre_render_block', array( __CLASS__, 'close_for_outsiders' ), 10, 2 );
		// Register the login-block script once; the render callback enqueues
		// it only on pages that actually contain the block.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_block_assets' ) );
		// Also register on the editor side so `editor_script` handles
		// resolve inside /wp-admin/ (otherwise the inserter never learns
		// about our blocks).
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'register_block_assets' ) );

		// Auto-inject Login / User Panel at the top of the community sidebar
		// so every theme gets a first-class auth + profile jump point
		// without the admin having to add the block manually. Integrators
		// can disable with `add_filter( 'jetonomy_sidebar_auth_card', '__return_false' )`.
		add_action( 'jetonomy_sidebar_before', array( __CLASS__, 'render_sidebar_auth_card' ), 5 );
	}

	/**
	 * Every Jetonomy block, header included, shows nothing to a viewer a private
	 * community keeps out, except the sign-in and account blocks they need to get in.
	 * A new block is closed unless it is added to the open list.
	 *
	 * @param string|null $pre   Output so far; null lets the block render.
	 * @param array       $block Parsed block.
	 * @return string|null
	 */
	public static function close_for_outsiders( $pre, $block ) {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( null !== $pre || ! str_starts_with( $name, 'jetonomy/' ) || in_array( $name, array( 'jetonomy/login', 'jetonomy/user-panel' ), true ) ) {
			return $pre;
		}
		return Visibility::can_view_community() ? $pre : '';
	}

	public static function register_block_assets(): void {
		// The shared --jt-* token layer. Blocks render on pages the community
		// stylesheet never loads on — a page-builder canvas, a widget area, a
		// landing page — and this handle is what makes a block correct there. It
		// is deliberately a separate, tiny file rather than a dependency on
		// `jetonomy`: a landing page with one login widget should not download
		// the whole ~90KB community stylesheet to get its colours.
		//
		// Dedicated, compact stylesheet for the Navigation and Login blocks.
		// Declares no tokens of its own — it consumes `jetonomy-tokens`, so the
		// dependency below is load-bearing, not cosmetic.
		// {@see jetonomy_register_token_style()} - the one registration point.
		wp_register_style(
			'jetonomy-blocks',
			JETONOMY_URL . 'assets/css/blocks.css',
			array( jetonomy_register_token_style() ),
			JETONOMY_VERSION
		);

		wp_register_script(
			'jetonomy-login-block',
			JETONOMY_URL . 'assets/js/login-block.js',
			array( 'wp-i18n' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-login-block' );

		// Compose-topic block/shortcode piggybacks on the main view bundle —
		// that's where the Interactivity API `jetonomy` store lives. Registering
		// it here (not on community routes only) lets the block/shortcode work
		// on any page or page-builder canvas.
		//
		// NOTE: view.js uses ES module imports (`import { store } from
		// '@wordpress/interactivity'`) so it MUST be registered as a JS module,
		// not a traditional script — otherwise the browser rejects the file.
		// The main template loader also enqueues this module on community
		// routes; WordPress dedupes by handle so registering here is safe.
		if ( function_exists( 'wp_register_script_module' ) ) {
			// Versioned by file mtime via \Jetonomy\version_assets_by_mtime().
			wp_register_script_module(
				'jetonomy-compose-topic',
				JETONOMY_URL . 'assets/js/view.js',
				array( '@wordpress/interactivity' ),
				JETONOMY_VERSION
			);
		}

		// Block-editor preview (no live REST — pure static mock so dropping
		// the block is safe and fast inside the editor).
		wp_register_script(
			'jetonomy-compose-topic-block',
			JETONOMY_URL . 'assets/js/compose-topic-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-compose-topic-block' );

		// One editor script registers all the server-rendered blocks
		// (forum-feed, trending, space-list, leaderboard, navigation,
		// user-panel, login). Without a JS-side `registerBlockType()` the
		// inserter never lists them, even though the PHP side registers
		// them just fine — fixed 2026-04-28 after a customer report that
		// only Compose Topic appeared in the inserter.
		wp_register_script(
			'jetonomy-blocks-editor',
			JETONOMY_URL . 'assets/js/blocks-editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ),
			JETONOMY_VERSION,
			true
		);
		\Jetonomy\script_translations( 'jetonomy-blocks-editor' );

		// Editor-only stylesheet — frames the preview cards + harmonises the
		// Compose Topic mock so the family reads as one Jetonomy set in the
		// inserter and on the canvas.
		wp_register_style(
			'jetonomy-blocks-editor',
			JETONOMY_URL . 'assets/css/blocks-editor.css',
			array( 'jetonomy-blocks' ), // The list blocks show the real block in the editor.
			JETONOMY_VERSION
		);
	}

	public static function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		register_block_type(
			'jetonomy/forum-feed',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'count'      => array(
						'type'    => 'number',
						'default' => 5,
					),
					'spaceId'    => array(
						'type'    => 'number',
						'default' => 0,
					),
					'sort'       => array(
						'type'    => 'string',
						'default' => 'latest',
					),
					'showFaces'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'showHeader' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'title'      => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_forum_feed' ),
				'category'        => 'widgets',
				'title'           => __( 'Forum Feed', 'jetonomy' ),
				'description'     => __( 'Display recent forum discussions. Optionally scope to a single space with a header.', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'icon'            => 'format-chat',
				'keywords'        => array( 'forum', 'posts', 'discussions', 'space', 'topics', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/trending',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'count'      => array(
						'type'    => 'number',
						'default' => 5,
					),
					'spaceId'    => array(
						'type'    => 'number',
						'default' => 0,
					),
					'window'     => array(
						'type'    => 'number',
						'default' => 7,
					),
					'showHeader' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'title'      => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_trending' ),
				'category'        => 'widgets',
				'title'           => __( 'Trending Topics', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'description'     => __( 'Display trending forum topics ranked by recent engagement (votes + replies over the last 7 days).', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'icon'            => 'chart-line',
				'keywords'        => array( 'trending', 'hot', 'popular', 'topics', 'posts', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/space-list',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'count'      => array(
						'type'    => 'number',
						'default' => 6,
					),
					'categoryId' => array(
						'type'    => 'number',
						'default' => 0,
					),
					'columns'    => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render_callback' => array( __CLASS__, 'render_space_list' ),
				'category'        => 'widgets',
				'title'           => __( 'Space List', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'description'     => __( 'Display forum spaces as a grid.', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'icon'            => 'groups',
				'keywords'        => array( 'spaces', 'categories', 'forum', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/leaderboard',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'count'      => array(
						'type'    => 'number',
						'default' => 10,
					),
					'period'     => array(
						'type'    => 'string',
						'default' => 'all',
						'enum'    => array( 'all', 'month', 'week' ),
					),
					'showHeader' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'title'      => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_leaderboard' ),
				'category'        => 'widgets',
				'title'           => __( 'Leaderboard', 'jetonomy' ),
				'description'     => __( 'Display top community members by reputation.', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'icon'            => 'awards',
				'keywords'        => array( 'leaderboard', 'ranking', 'reputation', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/navigation',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'showCategoryHeadings' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'collapsible'          => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'showPostCount'        => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'hideEmptyCategories'  => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'title'                => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_navigation' ),
				'category'        => 'widgets',
				'title'           => __( 'Jetonomy Navigation', 'jetonomy' ),
				'description'     => __( 'Sidebar navigation for categories and spaces, permission-aware.', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'icon'            => 'menu-alt3',
				'keywords'        => array( 'navigation', 'sidebar', 'spaces', 'categories', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/user-panel',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'title' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_user_panel' ),
				'category'        => 'widgets',
				'title'           => __( 'Jetonomy User Panel', 'jetonomy' ),
				'description'     => __( 'Logged-in profile card for the sidebar: avatar, notifications, profile, and logout. Empty for logged-out viewers.', 'jetonomy' ),
				'icon'            => 'id',
				'keywords'        => array( 'profile', 'user', 'sidebar', 'notifications', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/login',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'title'        => array(
						'type'    => 'string',
						'default' => '',
					),
					'showRegister' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
				'render_callback' => array( __CLASS__, 'render_login' ),
				'category'        => 'widgets',
				'title'           => __( 'Jetonomy Login', 'jetonomy' ),
				'description'     => __( 'Login and register form. Signed-in viewers see a greeting with links to the community, their profile and log out; in the sidebar it renders empty.', 'jetonomy' ),
				'icon'            => 'admin-users',
				'keywords'        => array( 'login', 'register', 'signin', 'jetonomy' ),
				'editor_script'   => 'jetonomy-blocks-editor',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);

		register_block_type(
			'jetonomy/compose-topic',
			array(
				'api_version'     => '3',
				'attributes'      => array(
					'mode'    => array(
						'type'    => 'string',
						'enum'    => array( 'picker', 'fixed' ),
						'default' => 'picker',
					),
					'spaceId' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render_callback' => array( __CLASS__, 'render_compose_topic' ),
				'category'        => 'widgets',
				'title'           => __( 'Jetonomy Compose Topic', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'description'     => __( 'Let signed-in members start a new topic from any page. Fixed-space mode or member-only picker.', 'jetonomy' ), // jt-terms-ok: block name/description, mirrors static block.json.
				'icon'            => 'edit-page',
				'keywords'        => array( 'compose', 'topic', 'post', 'form', 'new', 'jetonomy' ),
				'editor_script'   => 'jetonomy-compose-topic-block',
				'editor_style'    => 'jetonomy-blocks-editor',
			)
		);
	}

	public static function render_forum_feed( array $attributes ): string {
		wp_enqueue_style( 'jetonomy-blocks' );

		$space_id   = isset( $attributes['spaceId'] ) ? absint( $attributes['spaceId'] ) : 0;
		$show_hdr   = ! empty( $attributes['showHeader'] );
		$title_attr = isset( $attributes['title'] ) ? (string) $attributes['title'] : '';

		$atts = 'count="' . absint( $attributes['count'] ) . '"';
		if ( $space_id ) {
			$atts .= ' space_id="' . $space_id . '"';
		}
		$atts .= ' sort="' . esc_attr( $attributes['sort'] ?? 'latest' ) . '"';
		if ( ! empty( $attributes['showFaces'] ) ) {
			$atts .= ' faces="yes"';
		}

		$header = $show_hdr ? self::render_space_header( $space_id, $title_attr, sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Recent %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) : '';

		return '<div class="wp-block-jetonomy-forum-feed jt-feed-block jt-app">'
			. $header
			. do_shortcode( '[jetonomy_recent_posts ' . $atts . ']' )
			. '</div>';
	}

	/**
	 * Render the Trending Topics block.
	 *
	 * Self-contained — enqueues jetonomy-blocks styles so it works on any
	 * page without depending on the main community stylesheet.
	 */
	public static function render_trending( array $attributes ): string {
		wp_enqueue_style( 'jetonomy-blocks' );

		$space_id   = isset( $attributes['spaceId'] ) ? absint( $attributes['spaceId'] ) : 0;
		$show_hdr   = ! empty( $attributes['showHeader'] );
		$title_attr = isset( $attributes['title'] ) ? (string) $attributes['title'] : '';
		$window     = isset( $attributes['window'] ) ? absint( $attributes['window'] ) : 7;

		$atts = 'count="' . absint( $attributes['count'] ) . '"';
		if ( $space_id ) {
			$atts .= ' space_id="' . $space_id . '"';
		}
		if ( $window ) {
			$atts .= ' window="' . $window . '"';
		}

		$header = $show_hdr ? self::render_space_header( $space_id, $title_attr, sprintf( /* translators: %s: plural topic label the site owner configured. */ __( 'Trending %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) : '';

		return '<div class="wp-block-jetonomy-trending jt-feed-block jt-trending-block jt-app">'
			. $header
			. do_shortcode( '[jetonomy_trending_posts ' . $atts . ']' )
			. '</div>';
	}

	/**
	 * Render a block header — space-aware when a space_id is set, generic title otherwise.
	 * Output includes a "View all" link back to the space or community home.
	 */
	private static function render_space_header( int $space_id, string $custom_title, string $default_title ): string {
		$base         = \Jetonomy\base_url();
		$link         = $base;
		$heading_text = '' !== $custom_title ? $custom_title : $default_title;

		if ( $space_id > 0 && class_exists( Space::class ) ) {
			$space = Space::find( $space_id );
			if ( $space && ! empty( $space->slug ) ) {
				$link = route_url( 'space', (string) $space->slug );
				if ( '' === $custom_title ) {
					$heading_text = sprintf( /* translators: 1: space title, 2: plural topic label. */ __( '%1$s · %2$s', 'jetonomy' ), (string) ( $space->title ?? '' ), \Jetonomy\jetonomy_label( 'topic', true ) );
				}
			}
		}

		return self::block_header( $heading_text, $link );
	}

	/**
	 * A block's title with a "View all" link beside it.
	 *
	 * @param string $title Title text.
	 * @param string $link  Where "View all" goes.
	 */
	private static function block_header( string $title, string $link ): string {
		return sprintf(
			'<header class="jt-feed-header"><h3 class="jt-feed-title">%1$s</h3><a class="jt-feed-viewall" href="%2$s">%3$s<span aria-hidden="true"> →</span></a></header>',
			esc_html( $title ),
			esc_url( $link ),
			esc_html__( 'View all', 'jetonomy' )
		);
	}

	public static function render_space_list( array $attributes ): string {
		wp_enqueue_style( 'jetonomy-blocks' );

		$atts = 'count="' . absint( $attributes['count'] ) . '"';
		if ( ! empty( $attributes['categoryId'] ) ) {
			$atts .= ' category_id="' . absint( $attributes['categoryId'] ) . '"';
		}
		if ( ! empty( $attributes['columns'] ) ) {
			$atts .= ' columns="' . absint( $attributes['columns'] ) . '"';
		}

		return '<div class="wp-block-jetonomy-space-list">' . do_shortcode( '[jetonomy_spaces ' . $atts . ']' ) . '</div>';
	}

	public static function render_leaderboard( array $attributes ): string {
		wp_enqueue_style( 'jetonomy-blocks' );

		$list = do_shortcode( '[jetonomy_leaderboard count="' . absint( $attributes['count'] ?? 10 ) . '" period="' . esc_attr( (string) ( $attributes['period'] ?? 'all' ) ) . '"]' );
		if ( empty( $attributes['showHeader'] ) ) {
			return '<div class="wp-block-jetonomy-leaderboard">' . $list . '</div>';
		}

		$title = (string) ( $attributes['title'] ?? '' );
		return '<div class="wp-block-jetonomy-leaderboard jt-feed-block jt-app">'
			. self::block_header( '' !== $title ? $title : __( 'Leaderboard', 'jetonomy' ), route_url( 'leaderboard' ) )
			. $list
			. '</div>';
	}

	/**
	 * Resolve the currently active space slug from the URL, if any, so the
	 * Navigation block can mark the active row with aria-current.
	 */
	private static function current_space_slug(): string {
		$slug = get_query_var( 'jetonomy_space' );
		if ( is_string( $slug ) && '' !== $slug ) {
			return $slug;
		}
		// Fallback for early requests where query vars aren't populated.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : '';
		if ( ! $uri || ! preg_match( '#/s/([^/]+)/#', (string) $uri, $m ) ) {
			return '';
		}
		return sanitize_title( $m[1] );
	}

	/**
	 * Build one <li> for a space. Accepts either object or array shape because
	 * Space::list_visible() hydrates rows as associative arrays when callers
	 * have filtered through jetonomy_spaces_query_args.
	 */
	private static function render_space_item( $space, string $active_slug, bool $show_count ): string {
		$space = is_object( $space ) ? $space : (object) ( is_array( $space ) ? $space : array() );
		$slug  = isset( $space->slug ) ? (string) $space->slug : '';
		$title = isset( $space->title ) ? (string) $space->title : '';
		if ( '' === $slug || '' === $title ) {
			return '';
		}
		$url        = route_url( 'space', $slug );
		$is_active  = $slug === $active_slug;
		$aria_attr  = $is_active ? ' aria-current="page"' : '';
		$active_cls = $is_active ? ' is-active' : '';
		$count_html = '';
		if ( $show_count && isset( $space->post_count ) ) {
			$count_html = ' <span class="jt-nav-count">' . Space::visible_post_count( $space ) . '</span>';
		}
		return sprintf(
			'<li class="jt-nav-space%s"><a href="%s"%s>%s%s</a></li>',
			esc_attr( $active_cls ),
			esc_url( $url ),
			$aria_attr,
			esc_html( $title ),
			$count_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — assembled from escaped parts above.
		);
	}

	/**
	 * Render the Navigation block — categories → spaces tree.
	 */
	public static function render_navigation( array $attributes ): string {
		if ( ! class_exists( Category::class ) || ! class_exists( Space::class ) ) {
			return '';
		}

		wp_enqueue_style( 'jetonomy-blocks' );

		$user_id       = get_current_user_id();
		$show_headings = ! empty( $attributes['showCategoryHeadings'] );
		$collapsible   = ! empty( $attributes['collapsible'] );
		$show_count    = ! empty( $attributes['showPostCount'] ) && $user_id > 0;
		$hide_empty    = ! empty( $attributes['hideEmptyCategories'] );
		$title         = isset( $attributes['title'] ) ? (string) $attributes['title'] : '';
		$active_slug   = self::current_space_slug();

		$categories = Category::list_top_level();

		// One grouped, tree-cached query for the whole block.
		// A per-category list_visible() would run one query PER CATEGORY, each of
		// which also runs a COUNT this block never reads (2N+2 queries).
		// Same visibility predicate as list_visible() (both paths resolve to
		// listing_visibility_sql). The active-space highlight is applied
		// per render below, AFTER the cache — the cache holds space DATA,
		// never per-page HTML.
		$spaces_by_cat = Space::top_by_category( 200, $user_id )['spaces'];
		$children      = Category::children_by_parent( $user_id );
		if ( $show_count ) {
			\Jetonomy\Models\Post::warm_hidden_counts( array_column( array_merge( ...array_values( $spaces_by_cat ) ), 'id' ), $user_id );
		}

		$sections = array();

		foreach ( $categories as $category ) {
			$category_id = (int) ( $category->id ?? 0 );
			if ( ! $category_id ) {
				continue;
			}
			// Per-category runaway cap (200) lives in the model query.
			$spaces = $spaces_by_cat[ $category_id ] ?? array();
			$subs   = $children[ $category_id ] ?? array();
			if ( $hide_empty ) {
				$subs = array_filter( $subs, fn( $sub ) => ! empty( $spaces_by_cat[ (int) $sub->id ] ) );
			}
			if ( $hide_empty && empty( $spaces ) && empty( $subs ) ) {
				continue;
			}

			$items_html = '';
			foreach ( $spaces as $space ) {
				$items_html .= self::render_space_item( $space, $active_slug, $show_count );
			}
			// Sub-categories link to their own page, as on the community home;
			// their spaces were missing from this block entirely.
			foreach ( $subs as $sub ) {
				$items_html .= sprintf(
					'<li class="jt-nav-space jt-nav-subcategory"><a href="%1$s">%2$s</a></li>',
					esc_url( \Jetonomy\route_url( 'category', $sub->slug ) ),
					esc_html( (string) $sub->name )
				);
			}

			$category_name = (string) ( $category->name ?? '' );

			if ( $show_headings ) {
				$heading_tag = $collapsible ? 'details' : 'div';
				$summary_tag = $collapsible ? 'summary' : 'h3';
				$open_attr   = $collapsible ? ' open' : '';
				$sections[]  = sprintf(
					'<%1$s class="jt-nav-category"%2$s><%3$s class="jt-nav-category-title">%4$s</%3$s><ul class="jt-nav-spaces">%5$s</ul></%1$s>',
					$heading_tag,
					$open_attr,
					$summary_tag,
					esc_html( $category_name ),
					$items_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — per-item HTML escaped in render_space_item().
				);
			} else {
				$sections[] = '<ul class="jt-nav-spaces">' . $items_html . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		// "Uncategorized" bucket — any spaces with category_id = 0 that the
		// viewer can see. Renders last, un-headed, so site owners who
		// don't use categories still get a flat tree. Group 0 of the same
		// grouped fetch, so no second full list_visible runs just to filter category_id = 0 in PHP.
		$orphans = array_slice( $spaces_by_cat[0] ?? array(), 0, 200 );
		if ( ! empty( $orphans ) ) {
			$orphan_items = '';
			foreach ( $orphans as $space ) {
				$orphan_items .= self::render_space_item( $space, $active_slug, $show_count );
			}
			if ( '' !== $orphan_items ) {
				$sections[] = '<ul class="jt-nav-spaces jt-nav-spaces-uncategorized">' . $orphan_items . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}

		if ( empty( $sections ) ) {
			return '';
		}

		$title_html = '' !== $title ? '<h2 class="jt-nav-title">' . esc_html( $title ) . '</h2>' : '';

		return '<nav class="wp-block-jetonomy-navigation jt-nav-block jt-app" aria-label="' . esc_attr__( 'Community', 'jetonomy' ) . '">'
			. $title_html
			. implode( '', $sections ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — sections escaped above.
			. '</nav>';
	}

	/**
	 * Render the User Panel block — avatar, profile/notifications/logout.
	 * Companion to the Login block; returns empty when the viewer is
	 * logged-out so the two blocks can sit side-by-side and self-switch.
	 */
	public static function render_user_panel( array $attributes ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		wp_enqueue_style( 'jetonomy-blocks' );

		$user_id = get_current_user_id();
		$user    = wp_get_current_user();
		$avatar  = get_avatar( $user_id, 48, '', user_display_name( $user ), array( 'class' => 'jt-userpanel-avatar' ) );

		// Trust level (cheap read from user_profiles).
		$profile     = \Jetonomy\Models\UserProfile::find_by_user( $user_id );
		$trust_level = $profile ? (int) ( $profile->trust_level ?? 0 ) : 0;

		// Unread notifications count — through the model, not raw SQL. The
		// hand-rolled query here skipped the blocked-actor exclusion the model
		// applies, so this badge and the header badge could disagree for any
		// viewer with blocks. One implementation, one
		// future cache/bust point.
		$unread = \Jetonomy\Models\Notification::unread_count( $user_id );

		$profile_url   = \Jetonomy\get_profile_url( $user_id );
		$edit_url      = \Jetonomy\get_profile_action_url( 'edit', (int) $user->ID );
		$notifs_url    = route_url( 'notifications' );
		$messages_url  = route_url( 'messages' );
		$my_spaces_url = route_url( 'my-spaces' );
		$subs_url      = route_url( 'subscriptions' );
		$new_space_url = route_url( 'new-space' );

		// 1.4.0 G6 — show "Create space" link only to viewers who could
		// actually complete the flow. Same gate as the /new-space/ form and
		// REST POST /spaces, so the link never leads to an empty state.
		$can_create_space = \Jetonomy\Permissions\Capabilities::can_create_space_frontend();
		// Only show the Messages (DM) link when the private-messaging extension is
		// actually active (route registered) - Pro merely being installed is not
		// enough, or the link 404s. See \Jetonomy\messaging_active().
		$show_messages = \Jetonomy\messaging_active();
		$logout_url    = wp_logout_url( (string) home_url( add_query_arg( array(), (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) ) );
		// Mark the link for the page being viewed: the longest path that
		// contains the request wins, so Edit Profile beats My Profile, and only
		// paths are compared, so a profile URL rewritten elsewhere still matches.
		$jt_path    = static fn( string $url ): string => untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$jt_request = $jt_path( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
		$jt_current = '';
		$jt_best    = 0;
		foreach ( compact( 'profile_url', 'notifs_url', 'messages_url', 'my_spaces_url', 'subs_url', 'new_space_url', 'edit_url' ) as $jt_key => $jt_url ) {
			$jt_link = $jt_path( (string) $jt_url );
			if ( '' !== $jt_link && strlen( $jt_link ) > $jt_best && str_starts_with( $jt_request . '/', $jt_link . '/' ) ) {
				$jt_best    = strlen( $jt_link );
				$jt_current = $jt_key;
			}
		}
		$jt_link_attrs = static fn( string $key ): string => $key === $jt_current
			? 'class="jt-userpanel-link is-active" aria-current="page"'
			: 'class="jt-userpanel-link"';
		$title         = isset( $attributes['title'] ) && '' !== $attributes['title']
			? (string) $attributes['title']
			: sprintf( /* translators: %s: user display name */ __( 'Hi, %s', 'jetonomy' ), user_display_name( $user ) );

		ob_start();
		?>
		<div class="wp-block-jetonomy-user-panel jt-user-panel jt-app">
			<div class="jt-userpanel-head">
				<?php echo $avatar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — get_avatar returns sanitized HTML. ?>
				<div class="jt-userpanel-heading">
					<h2 class="jt-userpanel-title"><?php echo esc_html( $title ); ?></h2>
					<div class="jt-userpanel-meta">
						<span class="jt-userpanel-username">@<?php echo esc_html( \Jetonomy\user_handle( $user ) ); ?></span>
						<?php if ( $trust_level > 0 ) : ?>
							<span class="jt-userpanel-tl" data-jt-tl="<?php echo (int) $trust_level; ?>" title="<?php echo esc_attr( sprintf( /* translators: %d: trust level number (0-5). */ __( 'Trust Level %d', 'jetonomy' ), $trust_level ) ); ?>">
								<?php
								echo esc_html( \Jetonomy\Trust\Trust_Levels::label( (int) $trust_level ) );
								?>
							</span>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<nav class="jt-userpanel-links" aria-label="<?php esc_attr_e( 'Account', 'jetonomy' ); ?>">
				<a href="<?php echo esc_url( $profile_url ); ?>" <?php echo $jt_link_attrs( 'profile_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
					<span class="jt-userpanel-link-label"><?php esc_html_e( 'My Profile', 'jetonomy' ); ?></span>
				</a>
				<a href="<?php echo esc_url( $notifs_url ); ?>" data-jt-unread-host="jt-userpanel-badge" <?php echo $jt_link_attrs( 'notifs_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
					<span class="jt-userpanel-link-label"><?php esc_html_e( 'Notifications', 'jetonomy' ); ?></span>
					<?php if ( $unread > 0 ) : ?>
						<span class="jt-userpanel-badge"><?php echo esc_html( (string) $unread ); ?></span>
					<?php endif; ?>
				</a>
				<?php if ( $show_messages ) : ?>
					<a href="<?php echo esc_url( $messages_url ); ?>" <?php echo $jt_link_attrs( 'messages_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
						<span class="jt-userpanel-link-label"><?php esc_html_e( 'Messages', 'jetonomy' ); ?></span>
					</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $my_spaces_url ); ?>" <?php echo $jt_link_attrs( 'my_spaces_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
					<span class="jt-userpanel-link-label"><?php esc_html_e( 'Memberships', 'jetonomy' ); ?></span>
				</a>
				<a href="<?php echo esc_url( $subs_url ); ?>" <?php echo $jt_link_attrs( 'subs_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
					<span class="jt-userpanel-link-label"><?php esc_html_e( 'My Subscriptions', 'jetonomy' ); ?></span>
				</a>
				<?php if ( $can_create_space ) : ?>
					<a href="<?php echo esc_url( $new_space_url ); ?>" <?php echo $jt_link_attrs( 'new_space_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
						<?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ ?>
						<span class="jt-userpanel-link-label"><?php echo esc_html( sprintf( __( 'Create %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) ) ); ?></span>
					</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $edit_url ); ?>" <?php echo $jt_link_attrs( 'edit_url' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute strings. ?>>
					<span class="jt-userpanel-link-label"><?php esc_html_e( 'Edit Profile', 'jetonomy' ); ?></span>
				</a>
				<a href="<?php echo esc_url( $logout_url ); ?>" class="jt-userpanel-link jt-userpanel-link--logout">
					<span class="jt-userpanel-link-label"><?php esc_html_e( 'Log out', 'jetonomy' ); ?></span>
				</a>
			</nav>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render the matching auth card (login OR user panel) at the top of the
	 * community sidebar. Hooks `jetonomy_sidebar_before` so every theme
	 * gets auth + profile navigation without the admin editing the
	 * sidebar template. Returns early if an integrator opts out via the
	 * `jetonomy_sidebar_auth_card` filter.
	 */
	public static function render_sidebar_auth_card(): void {
		/**
		 * Allow integrations to suppress the auto-rendered auth card.
		 *
		 * @param bool $show Whether to render the auth card. Default true.
		 */
		if ( ! apply_filters( 'jetonomy_sidebar_auth_card', true ) ) {
			return;
		}
		if ( is_user_logged_in() ) {
			echo self::render_user_panel( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — method returns escaped HTML.
		} else {
			echo self::render_login( array( 'context' => 'sidebar' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — method returns escaped HTML.
		}
	}

	/**
	 * Render the Login block — quick login/register for the Jetonomy sidebar.
	 * Returns empty output for logged-in viewers so the sidebar has no
	 * layout shift after login.
	 */
	public static function render_login( array $attributes ): string {
		if ( is_user_logged_in() ) {
			// In the sidebar the user panel replaces this card. Placed on its own
			// (a "Sign in" page), a blank block looked broken: say who is signed in.
			if ( 'sidebar' === ( $attributes['context'] ?? '' ) ) {
				return '';
			}
			wp_enqueue_style( 'jetonomy-blocks' );
			$jt_user = wp_get_current_user();
			return '<div class="jt-block jt-login-signed-in"><p>'
				/* translators: %s: the signed-in member's display name. */
				. esc_html( sprintf( __( 'You are signed in as %s.', 'jetonomy' ), \Jetonomy\user_display_name( $jt_user ) ) )
				. '</p><p class="jt-login-signed-in-links">'
				. '<a class="jt-login-submit" href="' . esc_url( \Jetonomy\base_url() ) . '">' . esc_html__( 'Go to the community', 'jetonomy' ) . '</a> '
				. '<a class="jt-login-secondary" href="' . esc_url( \Jetonomy\get_profile_url( (int) $jt_user->ID ) ) . '">' . esc_html__( 'My profile', 'jetonomy' ) . '</a> '
				. '<a class="jt-login-secondary" href="' . esc_url( wp_logout_url( \Jetonomy\current_url() ) ) . '">' . esc_html__( 'Log out', 'jetonomy' ) . '</a>'
				. '</p></div>';
		}

		// A host that owns sign-in (BuddyNext) has its own login and sign-up: this card becomes two links to them, with
		// no form, no script and no REST call to a route that is not registered.
		if ( \Jetonomy\host_owns( 'auth' ) ) {
			wp_enqueue_style( 'jetonomy-blocks' );
			$jt_title    = isset( $attributes['title'] ) && '' !== $attributes['title'] ? (string) $attributes['title'] : __( 'Join the conversation', 'jetonomy' );
			$jt_register = (bool) get_option( 'users_can_register' ) ? wp_registration_url() : '';
			return '<div class="wp-block-jetonomy-login jt-login-block jt-app jt-login-hosted"><h2 class="jt-login-title">' . esc_html( $jt_title ) . '</h2><p class="jt-login-signed-in-links">'
				. '<a class="jt-btn jt-btn-fill jt-login-submit" href="' . esc_url( wp_login_url( \Jetonomy\current_url() ) ) . '">' . esc_html__( 'Log in', 'jetonomy' ) . '</a>'
				. ( '' !== $jt_register ? ' <a class="jt-login-secondary" href="' . esc_url( $jt_register ) . '">' . esc_html__( 'Register', 'jetonomy' ) . '</a>' : '' )
				. '</p></div>';
		}

		// Enqueue only when this block is actually rendered. Safe from duplicate
		// enqueues: WordPress dedupes by handle.
		wp_enqueue_style( 'jetonomy-blocks' );
		wp_enqueue_script( 'jetonomy-login-block' );

		$title = isset( $attributes['title'] ) && '' !== $attributes['title']
			? (string) $attributes['title']
			: __( 'Join the conversation', 'jetonomy' );

		// Default the Sign-up tab to whatever the WP "Anyone can register"
		// setting says. The auto-rendered sidebar Login card calls this with
		// an empty $attributes array, so a site owner who turns on
		// users_can_register and visits /community/ would otherwise see only
		// the Log-in form — no way to sign up from the community surface.
		// Block authors can still pin the attribute explicitly to override.
		$wp_can_register = (bool) get_option( 'users_can_register' );
		if ( array_key_exists( 'showRegister', $attributes ) ) {
			$show_register_tab = (bool) $attributes['showRegister'] && $wp_can_register;
		} else {
			$show_register_tab = $wp_can_register;
		}
		// A registration plugin or a register_url filter means the owner runs
		// their own sign-up page (extra fields, terms, names). Register then
		// links there, as every other Jetonomy sign-up link already does;
		// only a default site keeps the inline form. Login stays inline.
		$register_link = $show_register_tab ? \Jetonomy\external_registration_url() : '';
		// 1.4.0 A.3 commit 3: both Login and Register tabs use REST. Block
		// only exposes the REST endpoint base; no nonce — the auth endpoints
		// are public (REST_Auth::auth_public_write) and sending X-WP-Nonce
		// from cached pages made core's rest_cookie_check_errors() fail with
		// "Cookie check failed" for logged-out visitors.
		$rest_url = esc_url_raw( rest_url( 'jetonomy/v1' ) );

		// One widget per form — Turnstile auto-renders every container and
		// scopes its hidden response input to it, so each panel reads its
		// own token at submit. Empty string when CAPTCHA is off or the
		// provider is invisible (reCAPTCHA v3).
		$captcha_widget = \Jetonomy\Captcha\Captcha_Manager::render_widget();

		ob_start();
		?>
		<div class="wp-block-jetonomy-login jt-login-block jt-app"
			<?php
			// The sidebar card is the community's own login surface: "Log in"
			// links on the page (data-jt-login) bring the visitor here instead
			// of sending them off to wp-login.php (header.js).
			echo ( $attributes['context'] ?? '' ) === 'sidebar' ? ' id="jt-login"' : '';
			?>
			data-rest-url="<?php echo esc_attr( $rest_url ); ?>">
			<h2 class="jt-login-title"><?php echo esc_html( $title ); ?></h2>

			<?php if ( '' !== $register_link ) : ?>
				<div class="jt-login-tabs">
					<span class="jt-login-tab is-active" data-jt-tab="login"><?php esc_html_e( 'Log in', 'jetonomy' ); ?></span>
					<a class="jt-login-tab" href="<?php echo esc_url( $register_link ); ?>"><?php esc_html_e( 'Register', 'jetonomy' ); ?></a>
				</div>
			<?php elseif ( $show_register_tab ) : ?>
				<div class="jt-login-tabs" role="tablist">
					<button type="button" class="jt-login-tab is-active" data-jt-tab="login" role="tab" aria-selected="true">
						<?php esc_html_e( 'Log in', 'jetonomy' ); ?>
					</button>
					<button type="button" class="jt-login-tab" data-jt-tab="register" role="tab" aria-selected="false" tabindex="-1">
						<?php esc_html_e( 'Register', 'jetonomy' ); ?>
					</button>
				</div>
			<?php endif; ?>

			<form class="jt-login-form is-active" data-jt-panel="login" novalidate>
				<label class="jt-login-label">
					<span><?php esc_html_e( 'Username or Email', 'jetonomy' ); ?></span>
					<input type="text" name="login" autocomplete="username" required />
				</label>
				<label class="jt-login-label">
					<span><?php esc_html_e( 'Password', 'jetonomy' ); ?></span>
					<input type="password" name="password" autocomplete="current-password" required />
				</label>
				<label class="jt-login-remember">
					<input type="checkbox" name="remember" value="1" />
					<span><?php esc_html_e( 'Remember me', 'jetonomy' ); ?></span>
				</label>
				<?php echo $captcha_widget; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- adapter builds the HTML with esc_attr. ?>
				<p class="jt-login-message" role="alert" aria-live="polite"></p>
				<button type="submit" class="jt-btn jt-btn-fill jt-login-submit">
					<?php esc_html_e( 'Log in', 'jetonomy' ); ?>
				</button>
				<button type="button" class="jt-login-lostpw" data-jt-tab="forgot">
					<?php esc_html_e( 'Forgot password?', 'jetonomy' ); ?>
				</button>
			</form>

			<?php if ( $show_register_tab && '' === $register_link ) : ?>
				<form class="jt-login-form" data-jt-panel="register" novalidate>
					<label class="jt-login-label">
						<span><?php esc_html_e( 'Username', 'jetonomy' ); ?></span>
						<input type="text" name="username" autocomplete="username" required minlength="3" />
					</label>
					<label class="jt-login-label">
						<span><?php esc_html_e( 'Email', 'jetonomy' ); ?></span>
						<input type="email" name="email" autocomplete="email" required />
					</label>
					<label class="jt-login-label">
						<span><?php esc_html_e( 'Password', 'jetonomy' ); ?></span>
						<input type="password" name="password" autocomplete="new-password" required minlength="8" />
					</label>
					<?php
					/**
					 * Anti-spam honeypot. Real users never see this field
					 * (display:none + tabindex=-1 + aria-hidden) but bots
					 * that auto-fill every input populate it. The register
					 * REST handler rejects any submission where it isn't empty.
					 *
					 * Paired with a server-side time-on-form gate via the
					 * loaded_at hidden input below; both layers run before
					 * captcha so they are cheap and don't burn captcha quotas
					 * on obvious bots.
					 */
					?>
					<label class="jt-login-honeypot" aria-hidden="true" tabindex="-1" style="position:absolute;left:-9999px;top:-9999px;height:0;width:0;overflow:hidden;">
						<span><?php esc_html_e( 'Website', 'jetonomy' ); ?></span>
						<input type="text" name="website" autocomplete="off" tabindex="-1" />
					</label>
					<input type="hidden" name="loaded_at" value="<?php echo esc_attr( (string) time() ); ?>" />
					<?php echo $captcha_widget; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- adapter builds the HTML with esc_attr. ?>
					<p class="jt-login-message" role="alert" aria-live="polite"></p>
					<button type="submit" class="jt-btn jt-btn-fill jt-login-submit">
						<?php esc_html_e( 'Create account', 'jetonomy' ); ?>
					</button>
				</form>
			<?php endif; ?>

			<?php if ( ! $wp_can_register ) : ?>
				<?php // Registration is closed: say how to get an account instead of leaving a dead end. ?>
				<p class="jt-login-note"><?php esc_html_e( 'No account yet? Ask an administrator for one.', 'jetonomy' ); ?></p>
			<?php endif; ?>

			<form class="jt-login-form" data-jt-panel="forgot" novalidate>
				<p class="jt-login-forgot-intro">
					<?php esc_html_e( 'Enter your username or email and we will send a reset link if an account matches.', 'jetonomy' ); ?>
				</p>
				<label class="jt-login-label">
					<span><?php esc_html_e( 'Username or Email', 'jetonomy' ); ?></span>
					<input type="text" name="user_login" autocomplete="username" required />
				</label>
				<?php echo $captcha_widget; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- adapter builds the HTML with esc_attr. ?>
				<p class="jt-login-message" role="alert" aria-live="polite"></p>
				<button type="submit" class="jt-btn jt-btn-fill jt-login-submit">
					<?php esc_html_e( 'Send reset link', 'jetonomy' ); ?>
				</button>
				<button type="button" class="jt-login-lostpw" data-jt-tab="login">
					<?php esc_html_e( 'Back to login', 'jetonomy' ); ?>
				</button>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// 1.4.0 A.3 commit 3: ajax_quick_register and the per-IP rate-limit
	// helper were both removed. The rate-limiter now lives in
	// Jetonomy\API\Auth_Controller as a private static method so the only
	// auth surface that needs it (REST) carries it.

	/**
	 * Render the Compose Topic block.
	 *
	 * Delegates straight to the shortcode so both entry points share one
	 * codepath and stay in lockstep — the shortcode owns the partial render,
	 * asset enqueue, and logged-out CTA.
	 */
	public static function render_compose_topic( array $attributes ): string {
		$mode     = isset( $attributes['mode'] ) && in_array( $attributes['mode'], array( 'picker', 'fixed' ), true )
			? $attributes['mode']
			: 'picker';
		$space_id = isset( $attributes['spaceId'] ) ? absint( $attributes['spaceId'] ) : 0;

		$sc = '[jetonomy_compose_topic'
			. ' mode="' . esc_attr( $mode ) . '"'
			. ' space_id="' . $space_id . '"'
			. ']';

		return '<div class="wp-block-jetonomy-compose-topic">' . do_shortcode( $sc ) . '</div>';
	}
}
