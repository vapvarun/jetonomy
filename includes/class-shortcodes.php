<?php
/**
 * Shortcodes registration.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Shortcodes for embedding Jetonomy content anywhere.
 *
 * [jetonomy_recent_posts]   — Recent forum posts.
 * [jetonomy_trending_posts] — Trending posts (time-decayed hot score).
 * [jetonomy_spaces]         — Space directory grid.
 * [jetonomy_leaderboard]    — Top members by reputation.
 * [jetonomy_user_profile]   — Single user profile card.
 * [jetonomy_space_members]  — Member list for a space.
 * [jetonomy_compose_topic]  — Inline topic composer (fixed space or member picker).
 * [jetonomy_widget]         — Render a registered Jetonomy widget anywhere.
 */
class Shortcodes {

	/**
	 * Shortcodes that show community content. The blocks and widgets that list
	 * topics, spaces or members render through these.
	 */
	private const CONTENT_TAGS = array( 'jetonomy_recent_posts', 'jetonomy_trending_posts', 'jetonomy_spaces', 'jetonomy_leaderboard', 'jetonomy_user_profile', 'jetonomy_space_members', 'jetonomy_compose_topic', 'jetonomy_widget' );

	public static function register(): void {
		add_filter( 'pre_do_shortcode_tag', array( __CLASS__, 'close_for_outsiders' ), 10, 2 );
		add_shortcode( 'jetonomy_recent_posts', array( __CLASS__, 'recent_posts' ) );
		add_shortcode( 'jetonomy_trending_posts', array( __CLASS__, 'trending_posts' ) );
		add_shortcode( 'jetonomy_spaces', array( __CLASS__, 'spaces' ) );
		add_shortcode( 'jetonomy_leaderboard', array( __CLASS__, 'leaderboard' ) );
		add_shortcode( 'jetonomy_user_profile', array( __CLASS__, 'user_profile' ) );
		add_shortcode( 'jetonomy_space_members', array( __CLASS__, 'space_members' ) );
		add_shortcode( 'jetonomy_compose_topic', array( __CLASS__, 'compose_topic' ) );
		add_shortcode( 'jetonomy_widget', array( __CLASS__, 'widget_embed' ) );
	}

	/**
	 * A content shortcode shows nothing to a viewer a private community keeps out.
	 *
	 * @param false|string $output Output so far; false lets the shortcode run.
	 * @param string       $tag    Shortcode tag.
	 * @return false|string
	 */
	public static function close_for_outsiders( $output, $tag ) {
		if ( false !== $output || ! in_array( $tag, self::CONTENT_TAGS, true ) ) {
			return $output;
		}
		return Visibility::can_view_community() ? $output : '';
	}

	/**
	 * Resolve a space reference (numeric id or slug) to a row, or null.
	 *
	 * Shared so every shortcode answers the same question. A numeric ref is looked up
	 * like a slug, so a non-existent id yields null (a notice) rather than an EMPTY
	 * state that looks like a real empty space.
	 *
	 * @param string $ref Numeric id or slug. '' and '0' mean "not supplied".
	 * @return object|null
	 */
	private static function resolve_space_ref( string $ref ): ?object {
		$ref = trim( $ref );
		if ( '' === $ref || '0' === $ref ) {
			return null;
		}

		$space = is_digits( $ref )
			? Models\Space::find( absint( $ref ) )
			: Models\Space::find_by_slug( $ref );

		// The PAGE VIEWER decides, never the shortcode author: a hidden space
		// (or one in a hidden category) answers exactly like a missing one, so
		// the notice cannot confirm it exists. Private spaces stay resolvable
		// (discoverable by design); rosters add readable_by_viewer() below.
		if ( $space && Models\Space::concealed_from_viewer( $space, get_current_user_id() ) ) {
			return null;
		}

		return $space;
	}

	/**
	 * The notice shown when a supplied reference does not name anything.
	 *
	 * @param string $tag   Shortcode tag, so the editor knows which one to edit.
	 * @param string $thing What the reference was meant to name ('space', 'category').
	 * @param string $ref   What the author actually wrote.
	 */
	private static function missing_ref_notice( string $tag, string $thing, string $ref ): string {
		return self::config_notice(
			sprintf(
				/* translators: 1: shortcode tag, 2: the kind of thing referenced, 3: the value written. */
				__( '%1$s: no %2$s matching "%3$s".', 'jetonomy' ),
				$tag,
				$thing,
				$ref
			)
		);
	}

	/**
	 * Explain a misconfigured shortcode to whoever can fix it.
	 *
	 * A blank region would hide a mistyped attribute from the owner, so these paths
	 * explain it (genuinely empty data renders `jt-shortcode-empty`). Only users who
	 * can edit see this: visitors keep the silent output, so editor guidance never
	 * surfaces on a public page.
	 *
	 * @param string $message What the author needs to change.
	 * @return string
	 */
	private static function config_notice( string $message ): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		return '<div class="jt-shortcode-empty jt-shortcode-notice">' . esc_html( $message ) . '</div>';
	}

	/**
	 * [jetonomy_widget id="jetonomy_recent_posts" title="..." count="5"]
	 *
	 * Render a registered Jetonomy widget inline. Lets a site owner embed
	 * "Active Spaces" / "User Stats" / etc. in a page or page-builder canvas
	 * without dropping into the Customizer. Anything beyond `id` becomes
	 * the widget instance settings, so per-widget options are accepted as
	 * shortcode attributes.
	 */
	public static function widget_embed( $atts ): string {
		// shortcode_atts would strip every key except those in defaults — but
		// each widget has its own instance keys (count, title, etc.), so we
		// take the raw user atts and only validate the dispatch key here.
		$user_atts = is_array( $atts ) ? $atts : array();
		$id_base   = isset( $user_atts['id'] ) ? (string) $user_atts['id'] : '';
		if ( '' === $id_base ) {
			return self::config_notice(
				__( 'jetonomy_widget needs an id attribute, e.g. [jetonomy_widget id="jetonomy_recent_posts"].', 'jetonomy' )
			);
		}

		// Class names match what `register_widget()` was called with — leading
		// backslash would mismatch the WP_Widget_Factory key.
		$class_map = array(
			'jetonomy_recent_posts'  => Widgets\Recent_Posts_Widget::class,
			'jetonomy_leaderboard'   => Widgets\Leaderboard_Widget::class,
			'jetonomy_active_spaces' => Widgets\Active_Spaces_Widget::class,
			'jetonomy_user_stats'    => Widgets\User_Stats_Widget::class,
		);
		// The prefix check belongs here, not on the empty-id branch: an id that is
		// present but wrong ("bogus_widget") is an unknown id, and the editor needs
		// the valid-ids list, not "needs an id attribute" for one they did supply.
		if ( 0 !== strpos( $id_base, 'jetonomy_' ) || ! isset( $class_map[ $id_base ] ) || ! class_exists( $class_map[ $id_base ] ) ) {
			return self::config_notice(
				sprintf(
					/* translators: 1: the id that was passed, 2: comma-separated list of valid ids. */
					__( 'jetonomy_widget: unknown id "%1$s". Valid ids are %2$s.', 'jetonomy' ),
					$id_base,
					implode( ', ', array_keys( $class_map ) )
				)
			);
		}

		// Pass everything except `id` straight through as the widget instance.
		$instance = $user_atts;
		unset( $instance['id'] );

		self::enqueue_styles();

		ob_start();
		the_widget(
			$class_map[ $id_base ],
			$instance,
			array(
				'before_widget' => '<div class="jt-widget jt-widget--shortcode">',
				'after_widget'  => '</div>',
				'before_title'  => '<h4 class="jt-widget-title">',
				'after_title'   => '</h4>',
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * The member avatar partial (real avatar or initials), captured for the
	 * string-built shortcodes so they match the profile page.
	 *
	 * @param int $user_id User ID.
	 * @param int $size    Pixel size.
	 * @return string
	 */
	private static function avatar_html( int $user_id, int $size ): string {
		ob_start();
		Template_Loader::partial(
			'avatar',
			array(
				'user_id' => $user_id,
				'size'    => $size,
				'class'   => 'jt-sc-avatar',
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Register + enqueue the shared blocks/shortcode stylesheet.
	 *
	 * Shortcodes can render in any context (page, page-builder canvas, widget),
	 * including pages that never run `wp_enqueue_scripts` for our handles. We
	 * register defensively in case we beat Blocks::register_block_assets(),
	 * then enqueue. WordPress dedupes by handle.
	 */
	private static function enqueue_styles(): void {
		if ( ! wp_style_is( 'jetonomy-blocks', 'registered' ) ) {
			// blocks.css declares no tokens of its own, so this fallback has to
			// carry the same dependency Blocks::register_block_assets() does or
			// the shortcode renders with every --jt-* unresolved.
			wp_register_style( 'jetonomy-blocks', JETONOMY_URL . 'assets/css/blocks.css', array( jetonomy_register_token_style() ), JETONOMY_VERSION );
		}
		wp_enqueue_style( 'jetonomy-blocks' );
	}

	/**
	 * [jetonomy_recent_posts count="5" space_id="" sort="latest" faces="no"]
	 */
	public static function recent_posts( $atts ): string {
		$atts = shortcode_atts(
			array(
				'count'    => 5,
				'space_id' => 0,
				'sort'     => 'latest',
				'faces'    => 'no', // 'yes' adds the author's photo and marks answered topics.
			),
			$atts,
			'jetonomy_recent_posts'
		);

		self::enqueue_styles();

		$limit = min( 50, absint( $atts['count'] ) ?: 5 ); // Capped: a huge count would render every row per page view.

		// A supplied space reference must name something. Without this the query
		// matches nothing and the owner sees "No posts yet." for a space that
		// does not exist - identical to a genuinely empty one.
		$space_ref = trim( (string) $atts['space_id'] );
		$space_id  = 0;
		if ( '' !== $space_ref && '0' !== $space_ref ) {
			$space = self::resolve_space_ref( $space_ref );
			if ( ! $space ) {
				return self::missing_ref_notice( 'jetonomy_recent_posts', 'space', $space_ref );
			}
			// Filter on the RESOLVED id. absint() on a slug yields 0, which
			// silently queried space 0 and returned nothing.
			$space_id = absint( $space->id );
		}

		// Viewer-gated (space access, private topics, blocked authors) so the
		// shortcode, and the forum-feed / trending blocks and recent-posts
		// widget that delegate to it, never leak private or hidden-space posts.
		$posts = Models\Post::list_recent_visible( $limit, $space_id, (string) $atts['sort'] );

		if ( empty( $posts ) ) {
			return '<div class="jt-shortcode-empty">' . esc_html( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'No %s yet.', 'jetonomy' ), jetonomy_label( 'topic', true, true ) ) ) . '</div>';
		}

		// Users and profiles for every byline in one query each, not one per row.
		$author_ids = array_map( static fn( $p ) => (int) $p->author_id, $posts );
		cache_users( $author_ids );
		Models\UserProfile::prime( $author_ids );

		$faces = 'yes' === $atts['faces'];
		$out   = '<div class="jt-shortcode jt-shortcode-recent-posts">';
		foreach ( $posts as $post ) {
			$url    = route_url( 'post', $post->space_slug, $post->slug );
			$author = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
			$out   .= $faces
				? '<div class="jt-shortcode-post jt-shortcode-post--faces">' . self::avatar_html( (int) $author['id'], 36 ) . '<div class="jt-shortcode-post-body">'
				: '<div class="jt-shortcode-post">';
			$out   .= '<a href="' . esc_url( $url ) . '" class="jt-shortcode-post-title">' . esc_html( $post->title ) . '</a>';
			$out   .= '<div class="jt-shortcode-post-meta">';
			$out   .= esc_html( $author['name'] );
			$out   .= ' · ' . esc_html( $post->space_title ?? '' );
			$out   .= ' · ' . esc_html( \Jetonomy\time_ago( (string) $post->created_at ) );
			$out   .= '</div>';
			$out   .= '<div class="jt-shortcode-post-stats">';
			/* translators: %s: number of votes. */
			$out .= '<span>' . esc_html( sprintf( _n( '%s vote', '%s votes', (int) $post->vote_score, 'jetonomy' ), number_format_i18n( (int) $post->vote_score ) ) ) . '</span>';
			$out .= '<span>' . esc_html( count_label( (int) $post->reply_count, 'reply' ) ) . '</span>';
			if ( $faces && ! empty( $post->accepted_reply_id ) ) {
				$out .= '<span class="jt-sc-answered">' . esc_html__( 'Answered', 'jetonomy' ) . '</span>';
			}
			$out .= $faces ? '</div></div></div>' : '</div></div>';
		}
		$out .= '</div>';

		return $out;
	}

	/**
	 * [jetonomy_trending_posts count="5" space_id="" window="7"]
	 *
	 * Trending = time-decayed hot score over the last N days (default 7).
	 * Recent engagement outranks lifetime score.
	 */
	public static function trending_posts( $atts ): string {
		$atts = shortcode_atts(
			array(
				'count'    => 5,
				'space_id' => 0,
				'window'   => 7,
			),
			$atts,
			'jetonomy_trending_posts'
		);

		self::enqueue_styles();

		$limit = min( 50, absint( $atts['count'] ) ?: 5 ); // Capped: a huge count would render every row per page view.

		// See jetonomy_recent_posts: a reference that names nothing must say so
		// rather than render the empty state.
		$space_ref = trim( (string) $atts['space_id'] );
		$space_id  = 0;
		if ( '' !== $space_ref && '0' !== $space_ref ) {
			$space = self::resolve_space_ref( $space_ref );
			if ( ! $space ) {
				return self::missing_ref_notice( 'jetonomy_trending_posts', 'space', $space_ref );
			}
			$space_id = absint( $space->id );
		}
		$window = absint( $atts['window'] ) ?: 7;

		$posts = Models\Post::list_trending( $limit, $space_id ?: null, $window );

		if ( empty( $posts ) ) {
			return '<div class="jt-shortcode-empty">' . esc_html( sprintf( /* translators: %s: plural topic label, lowercase. */ __( 'No trending %s yet. Check back soon.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ) . '</div>';
		}

		// Users and profiles for every byline in one query each, not one per row.
		$author_ids = array_map( static fn( $p ) => (int) $p->author_id, $posts );
		cache_users( $author_ids );
		Models\UserProfile::prime( $author_ids );

		$rank = 0;
		$out  = '<div class="jt-shortcode jt-shortcode-trending-posts">';
		foreach ( $posts as $post ) {
			++$rank;
			$url    = route_url( 'post', $post->space_slug, $post->slug );
			$author = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
			$out   .= '<div class="jt-shortcode-post jt-shortcode-trending-post">';
			$out   .= '<span class="jt-shortcode-trending-rank" aria-hidden="true">' . (int) $rank . '</span>';
			$out   .= '<div class="jt-shortcode-trending-body">';
			$out   .= '<a href="' . esc_url( $url ) . '" class="jt-shortcode-post-title">' . esc_html( $post->title ) . '</a>';
			$out   .= '<div class="jt-shortcode-post-meta">';
			$out   .= esc_html( $author['name'] );
			if ( ! empty( $post->space_title ) ) {
				$out .= ' · ' . esc_html( $post->space_title );
			}
			$out .= '</div>';
			$out .= '<div class="jt-shortcode-post-stats">';
			/* translators: %s: number of votes. */
			$out .= '<span>' . esc_html( sprintf( _n( '%s vote', '%s votes', (int) $post->vote_score, 'jetonomy' ), number_format_i18n( (int) $post->vote_score ) ) ) . '</span>';
			$out .= '<span>' . esc_html( count_label( (int) $post->reply_count, 'reply' ) ) . '</span>';
			$out .= '</div></div></div>';
		}
		$out .= '</div>';

		return $out;
	}

	/**
	 * [jetonomy_spaces count="6" category_id="" columns=""]
	 */
	public static function spaces( $atts ): string {
		$atts = shortcode_atts(
			array(
				'count'       => 6,
				'category_id' => 0,
				'columns'     => 0, // The most columns (1-4); 0 = as many as fit.
			),
			$atts,
			'jetonomy_spaces'
		);

		self::enqueue_styles();

		$limit = min( 50, absint( $atts['count'] ) ?: 6 ); // Capped: a huge count would render every row per page view.

		// Same contract for the category reference.
		$category_ref = trim( (string) $atts['category_id'] );
		$category_id  = 0;
		if ( '' !== $category_ref && '0' !== $category_ref ) {
			// Both branches resolve through the viewer's visibility, so a
			// shortcode cannot surface a category (or the spaces inside it)
			// that the community listing withholds from the same viewer.
			$category = is_digits( $category_ref )
				? Models\Category::find_visible( absint( $category_ref ) )
				: Models\Category::find_by_slug( $category_ref );
			if ( ! $category ) {
				return self::missing_ref_notice( 'jetonomy_spaces', 'category', $category_ref );
			}
			$category_id = absint( $category->id );
		}

		// Same viewer-aware listing as the Navigation block and GET /spaces, so a
		// member sees the private spaces they belong to and a guest never sees
		// one the owner keeps from guests.
		$spaces = Models\Space::list_visible( get_current_user_id(), $category_id ?: null, null, null, $limit, 0, 'post_count DESC, id ASC' )['spaces'];

		if ( empty( $spaces ) ) {
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			return '<div class="jt-shortcode-empty">' . esc_html( sprintf( __( 'No %s yet.', 'jetonomy' ), \Jetonomy\space_label( true, true ) ) ) . '</div>';
		}

		$columns = min( 4, absint( $atts['columns'] ) );
		Models\Post::warm_hidden_counts( array_column( $spaces, 'id' ) );
		$out = '<div class="jt-shortcode jt-shortcode-spaces"' . ( $columns ? ' style="--jt-sc-cols:' . $columns . '"' : '' ) . '>';
		foreach ( $spaces as $space ) {
			$url  = route_url( 'space', $space->slug );
			$out .= '<a href="' . esc_url( $url ) . '" class="jt-shortcode-space">';
			$out .= '<strong>' . esc_html( $space->title ) . '</strong>';
			if ( ! empty( $space->description ) ) {
				$out .= '<span class="jt-shortcode-space-desc">' . esc_html( wp_trim_words( $space->description, 12 ) ) . '</span>';
			}
			$out .= '<span class="jt-shortcode-space-stats">' . esc_html( \Jetonomy\count_label( Models\Space::visible_post_count( $space ), 'topic' ) ) . '</span>';
			$out .= '</a>';
		}
		$out .= '</div>';

		return $out;
	}

	/**
	 * [jetonomy_leaderboard count="10"]
	 */
	public static function leaderboard( $atts ): string {
		$atts = shortcode_atts(
			array(
				'count'  => 10,
				'period' => 'all',
			),
			$atts,
			'jetonomy_leaderboard'
		);

		self::enqueue_styles();

		$limit = min( 50, absint( $atts['count'] ) ?: 10 ); // Capped: a huge count would render every row per page view.
		// Same periods as the Leaderboard page: all time, this month, this week.
		$period = in_array( $atts['period'], array( 'all', 'month', 'week' ), true ) ? $atts['period'] : 'all';

		// The Leaderboard page's own model query (same eligible population:
		// real members with reputation > 0, same tie order). Also backs the
		// leaderboard block and the classic widget, which render this shortcode.
		// Same 5-minute TTL as GET /leaderboards: the ranking is shared by every
		// viewer, and a sidebar widget would otherwise sort on every page view.
		$leaders = (array) \Jetonomy\Cache::remember(
			"lb:sc:{$period}:{$limit}",
			static fn() => Models\UserProfile::list_for_leaderboard( $period, $limit, 0 ),
			300
		);

		if ( empty( $leaders ) ) {
			return '<div class="jt-shortcode-empty">' . esc_html( leaderboard_empty_state( $period )['message'] ) . '</div>';
		}

		cache_users( array_map( static fn( $l ) => (int) $l->user_id, $leaders ) ); // Users + meta for names and avatars in one go.
		Models\UserProfile::prime( array_map( static fn( $l ) => (int) $l->user_id, $leaders ) );

		$out = '<div class="jt-shortcode jt-shortcode-leaderboard"><ol>';
		foreach ( $leaders as $leader ) {
			$user = get_userdata( (int) $leader->user_id );
			if ( ! $user ) {
				continue;
			}
			$url  = get_profile_url( (int) $leader->user_id );
			$out .= '<li><a href="' . esc_url( $url ) . '">' . self::avatar_html( (int) $leader->user_id, 28 ) . '<span>' . esc_html( user_display_name( $user ) ) . '</span></a>';
			$out .= ' <span class="jt-shortcode-rep">' . esc_html( sprintf( /* translators: %s: reputation points. */ _n( '%s rep', '%s rep', (int) $leader->reputation, 'jetonomy' ), number_format_i18n( (int) $leader->reputation ) ) ) . '</span></li>';
		}
		$out .= '</ol></div>';

		return $out;
	}

	/**
	 * [jetonomy_user_profile user_id="1"]
	 */
	public static function user_profile( $atts ): string {
		$atts = shortcode_atts( array( 'user_id' => 0 ), $atts, 'jetonomy_user_profile' );

		$user_id = absint( $atts['user_id'] ) ?: get_current_user_id();
		if ( ! $user_id ) {
			return self::config_notice(
				__( 'jetonomy_user_profile needs a user_id attribute when nobody is logged in, e.g. [jetonomy_user_profile user_id="1"].', 'jetonomy' )
			);
		}

		self::enqueue_styles();

		$user    = get_userdata( $user_id );
		$profile = Models\UserProfile::find_public( $user_id );
		if ( ! $user ) {
			return self::config_notice(
				sprintf(
					/* translators: %d: the user ID that was passed. */
					__( 'jetonomy_user_profile: no user with ID %d.', 'jetonomy' ),
					$user_id
				)
			);
		}

		$trust = (int) ( $profile->trust_level ?? 0 );
		$url   = get_profile_url( $user_id );

		$out  = '<div class="jt-shortcode jt-shortcode-profile-card">';
		$out .= '<a href="' . esc_url( $url ) . '">';
		$out .= self::avatar_html( $user_id, 48 );
		$out .= '<strong>' . esc_html( user_display_name( $user ) ) . '</strong>';
		/* translators: %d: trust level number (0-5). */
		$out .= '<span class="jt-tl jt-tl-named" data-jt-tl="' . $trust . '" title="' . esc_attr( sprintf( __( 'Trust level %d', 'jetonomy' ), $trust ) ) . '">' . esc_html( Trust\Trust_Levels::label( $trust ) ) . '</span>';
		$out .= '</a>';
		if ( ! empty( $profile->bio ) ) {
			// Shorten the stored form (no "<" in it, so wp_trim_words() strips nothing), then decode and escape.
			$out .= '<p>' . esc_html( plain_text( wp_trim_words( (string) get_user_meta( $user_id, 'description', true ), 20 ) ) ) . '</p>';
		}
		$out .= '<div class="jt-shortcode-profile-stats">';
		/* translators: %s: reputation points. */
		$out .= '<span>' . esc_html( sprintf( _n( '%s point', '%s points', (int) ( $profile->reputation ?? 0 ), 'jetonomy' ), number_format_i18n( (int) ( $profile->reputation ?? 0 ) ) ) ) . '</span>';
		$out .= '<span>' . esc_html( \Jetonomy\count_label( (int) ( $profile->post_count ?? 0 ), 'topic' ) ) . '</span>';
		$out .= '</div></div>';

		return $out;
	}

	/**
	 * [jetonomy_space_members space_id="1" count="10"]
	 */
	public static function space_members( $atts ): string {
		$atts = shortcode_atts(
			array(
				'space_id' => '',
				'count'    => 10,
			),
			$atts,
			'jetonomy_space_members'
		);

		// Accept a slug as well as a numeric id. Nothing in the admin UI ever
		// shows a space's numeric ID, so requiring one asked the site owner for
		// a value they had no way to look up; the slug is what Jetonomy > Spaces
		// and every community URL already display.
		//
		// BOTH branches resolve to a real row. The first version only verified
		// the slug: a numeric ref was cast and trusted, so space_id="99999" kept
		// a truthy id, the members query matched nothing, and the owner was shown
		// "No members yet." for a space that does not exist - the exact confusion
		// this was meant to end, surviving in the one branch nobody probed.
		$space_ref = trim( (string) $atts['space_id'] );
		$space     = null;

		if ( '' !== $space_ref ) {
			$space = self::resolve_space_ref( $space_ref );

			// A roster is members-only content: same test as GET /spaces/{id}/members.
			if ( $space && ! Models\Space::readable_by_viewer( $space, get_current_user_id() ) ) {
				$space = null;
			}

			if ( ! $space ) {
				return self::config_notice(
					sprintf(
						/* translators: %s: the space slug or id that was passed. */
						__( 'jetonomy_space_members: no space matching "%s".', 'jetonomy' ), // jt-terms-ok: shortcode config notice for the site builder; names the attribute.
						$space_ref
					)
				);
			}
		}

		$space_id = $space ? absint( $space->id ) : 0;
		if ( ! $space_id ) {
			return self::config_notice(
				__( 'jetonomy_space_members needs a space_id attribute - the space slug or its numeric id, e.g. [jetonomy_space_members space_id="announcements"].', 'jetonomy' ) // jt-terms-ok: shortcode attribute docs.
			);
		}

		self::enqueue_styles();

		$limit = min( 50, absint( $atts['count'] ) ?: 10 ); // Capped: a huge count would render every row per page view.

		// Deliberately NOT block-filtered — a member roster/ranking, not a
		// content feed. Per-viewer filtering would re-rank the list and leak
		// "you blocked someone" via a missing row.
		$members = Models\SpaceMember::list_top_by_reputation( $space_id, $limit );

		if ( empty( $members ) ) {
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			return '<div class="jt-shortcode-empty">' . esc_html( sprintf( __( 'No %s yet.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) ) ) . '</div>';
		}

		$out = '<div class="jt-shortcode jt-shortcode-members">';
		foreach ( $members as $m ) {
			$user = get_userdata( (int) $m->user_id );
			if ( ! $user ) {
				continue;
			}
			$url  = get_profile_url( (int) $m->user_id );
			$out .= '<div class="jt-shortcode-member">';
			$out .= '<a href="' . esc_url( $url ) . '">' . esc_html( user_display_name( $user ) ) . '</a>';
			$out .= ' <span class="jt-shortcode-rep">' . esc_html( sprintf( /* translators: %s: reputation points. */ _n( '%s rep', '%s rep', (int) $m->reputation, 'jetonomy' ), number_format_i18n( (int) $m->reputation ) ) ) . '</span>';
			$out .= '</div>';
		}
		$out .= '</div>';

		return $out;
	}

	/**
	 * [jetonomy_compose_topic mode="picker|fixed" space_id=""]
	 *
	 * Inline topic composer usable on any WordPress page or page-builder canvas.
	 * In `picker` mode shows a <select> of spaces the current user is a member
	 * of and can post in. In `fixed` mode posts directly to the given space;
	 * invalid/missing space IDs degrade to picker so the block never silently
	 * breaks when a space is renumbered or deleted.
	 */
	public static function compose_topic( $atts ): string {
		$atts = shortcode_atts(
			array(
				'mode'     => 'picker',
				'space_id' => 0,
			),
			$atts,
			'jetonomy_compose_topic'
		);

		$mode     = in_array( $atts['mode'], array( 'fixed', 'picker' ), true ) ? $atts['mode'] : 'picker';
		$space_id = absint( $atts['space_id'] );
		$space    = null;
		$postable = array();

		// A supplied space that does not exist is an authoring mistake in EVERY mode, so
		// the owner gets a notice instead of a working compose form aimed at nothing
		// (fixed mode would otherwise degrade silently to a picker).
		$space_ref = trim( (string) $atts['space_id'] );
		if ( '' !== $space_ref && '0' !== $space_ref ) {
			$space = self::resolve_space_ref( $space_ref );
			if ( ! $space ) {
				return self::missing_ref_notice( 'jetonomy_compose_topic', 'space', $space_ref );
			}
			$space_id = absint( $space->id );
		}

		if ( 'picker' !== $mode && ! $space ) {
			$mode = 'picker';
		}

		if ( 'picker' === $mode ) {
			$postable = self::postable_spaces_for_current_user();
		}

		// A banned or silenced member has no postable space; say why instead of
		// "you have not joined any space". Fixed mode also names a space ban.
		$restricted  = \Jetonomy\Permissions\Permission_Engine::restriction_error( get_current_user_id(), 'create_posts', $space ? (int) $space->id : null );
		$restriction = $restricted ? $restricted->get_error_message() : '';

		self::enqueue_styles();
		if ( function_exists( 'wp_enqueue_script_module' ) ) {
			wp_enqueue_script_module( 'jetonomy-compose-topic' );
		}

		// composePost submits through window.jetonomyRest.restFetch, which is
		// only enqueued on community routes by Template_Loader::render(). The
		// embed can land on any WP page, so pull in the client (plus the
		// minimal jetonomyData payload) here too.
		Template_Loader::enqueue_rest_client();

		// Seed the Interactivity API state with the REST base + nonce.
		// Template_Loader seeds the full state on community pages; here we
		// need the minimum needed for submit (apiBase, nonce, communityBase,
		// i18n.*) so the embed works on any WP page. wp_interactivity_state
		// merges keys across callers, so this is additive.
		if ( function_exists( 'wp_interactivity_state' ) ) {
			wp_interactivity_state(
				'jetonomy',
				array(
					'apiBase'       => rest_url( 'jetonomy/v1' ),
					'_nonce'        => wp_create_nonce( 'wp_rest' ),
					'nonce'         => wp_create_nonce( 'wp_rest' ),
					'communityBase' => base_url(),
					// The same strings as community pages, so the composer never shows English fallbacks here.
					'i18n'          => array_merge(
						Template_Loader::app_i18n(),
						array(
							/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
							'chooseSpace'   => sprintf( __( 'Choose the %s first.', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
							'titleRequired' => __( 'Title is required.', 'jetonomy' ),
						)
					),
					'localeData'    => Template_Loader::app_locale_data(),
					/* translators: %s: the label of the item (the configured noun); "Post" is the verb. */
					'publishLabel'  => sprintf( __( 'Post %s', 'jetonomy' ), jetonomy_label( 'topic' ) ),
				)
			);
			wp_enqueue_script( 'wp-i18n' );
		}

		ob_start();
		Template_Loader::partial(
			'compose-topic-embed',
			array(
				'mode'        => $mode,
				'space_id'    => $space_id,
				'space'       => $space,
				'postable'    => $postable,
				'restriction' => $restriction,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Spaces the current user is a member of AND can create posts in.
	 *
	 * @return \stdClass[] Space rows (id, slug, title, visibility, etc.).
	 */
	private static function postable_spaces_for_current_user(): array {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}

		$memberships = \Jetonomy\Models\SpaceMember::list_user_spaces( $user_id );
		if ( empty( $memberships ) ) {
			return array();
		}

		$spaces = array();
		foreach ( $memberships as $m ) {
			$sid = (int) $m->space_id;
			// Same rule as REST postable_by_me: archived and locked spaces take no topics.
			if ( ! \Jetonomy\Permissions\Permission_Engine::can( $user_id, 'create_posts', $sid ) || true !== \Jetonomy\Permissions\Content_Gate::space_accepts_content( $sid ) ) {
				continue;
			}
			$space = \Jetonomy\Models\Space::find( $sid );
			if ( $space ) {
				$spaces[] = $space;
			}
		}

		usort(
			$spaces,
			static function ( $a, $b ) {
				return strcasecmp( (string) $a->title, (string) $b->title );
			}
		);

		return $spaces;
	}
}
