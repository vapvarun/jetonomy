<?php
/**
 * Schema.org markup output.
 *
 * @package Jetonomy
 */

namespace Jetonomy\SEO;

defined( 'ABSPATH' ) || exit;

class Schema_Markup {

	public function __construct() {
		add_action( 'wp_head', array( $this, 'output_schema' ) );
		// Title patterns are owned by Template_Loader::set_seo_meta — the comment
		// here has said so since 1.4.0, but the filter stayed registered right
		// below it and the two fought. Template_Loader registers on
		// template_redirect, i.e. later, so it won every time and replaced the
		// patterned title with the route's generic label. That is why every
		// topic's <title> was its SLUG rather than its title. The pattern logic
		// now lives in Template_Loader::seo_title_from_pattern(); this filter and
		// its filter_title() method are gone.
		//
		// Customers wanting the configured title untouched can still filter
		// `jetonomy_seo_meta` to override `title` directly.
	}

	public function output_schema(): void {
		$route = get_query_var( 'jetonomy_route' );
		if ( empty( $route ) ) {
			return;
		}

		// Shared defaults union so the admin checkboxes (Default: On) and these
		// consumers agree - an absent seo_noindex_* / seo_sitemap key reads as the UI default.
		// read as OFF despite the UI. See Jetonomy\seo_settings().
		$settings = \Jetonomy\seo_settings();

		// Schema emission defaults to ON (already correct pre-defaults-helper via
		// array_key_exists; kept for clarity). Customers set seo_schema=>false to disable.
		$seo_schema_enabled = ! empty( $settings['seo_schema'] );
		if ( ! $seo_schema_enabled ) {
			return;
		}

		// No robots tag here. Template_Loader::set_seo_meta() owns that decision
		// for every route and now expresses it through core's wp_robots filter.
		// These two echoes were kept as an "idempotent" fallback on the theory
		// that browsers de-duplicate identical metas - but the tag is read by
		// crawlers and audit tools, not browsers, and printing it twice is what
		// Ahrefs, Semrush and Site Health flag. One emitter, one tag.

		$schema = null;

		switch ( $route ) {
			case 'post':
				$schema = $this->get_post_schema();
				break;
			case 'space':
				$schema = $this->get_space_schema();
				break;
			case 'home':
				$schema = $this->get_home_schema();
				break;
			case 'profile':
				$schema = $this->get_profile_schema();
				break;
			case 'tag':
				$schema = $this->get_tag_schema();
				break;
		}

		$breadcrumb = $this->get_breadcrumb_schema();
		if ( $breadcrumb ) {
			$this->print_jsonld( $breadcrumb );
		}

		/**
		 * Filter the primary schema entity for a Jetonomy route.
		 *
		 * A page gets ONE primary entity. This filter exists so an extension can
		 * adjust that entity rather than emit a competing one (a Q&A topic carrying both
		 * QAPage and DiscussionForumPosting tells Google two different things about the
		 * same page).
		 *
		 * Return null to suppress emission entirely.
		 *
		 * @since 1.9.3
		 *
		 * @param array|null $schema Schema array, or null when the route has none.
		 * @param string     $route  Jetonomy route: post, space, home, profile, tag.
		 */
		$schema = apply_filters( 'jetonomy_schema', $schema, $route );

		if ( $schema ) {
			$this->print_jsonld( $schema );
		}
	}

	private function get_post_schema(): ?array {
		$slug       = get_query_var( 'jetonomy_slug' );
		$space_slug = get_query_var( 'jetonomy_space_slug' );
		if ( ! $slug || ! $space_slug ) {
			return null;
		}

		$post = \Jetonomy\Models\Post::find_by_slug( $slug );
		if ( ! $post ) {
			return null;
		}

		// 1.4.0 fix: gate the schema emit on the same check Template_Loader
		// applies to og:* / meta description / article:* metadata. Without
		// this, JSON-LD leaks the full content of a private post to
		// logged-out crawlers even though the HTML view returns 403/404
		//
		// 1.8.0: that shared check is now can_render_post_text(), so this
		// emit inherits the blocked-author gate too — `headline` and `text`
		// were shipping a blocked author's title and body verbatim to the
		// viewer who blocked them. Crawlers are unaffected (they block
		// nobody), so public topics keep their structured data intact.
		if ( ! \Jetonomy\Permissions\Permission_Engine::can_render_post_text( get_current_user_id(), $post ) ) {
			return null;
		}

		// Same resolver the page byline uses, so the schema never disagrees
		// with the visible author and never names an anonymous one.
		$author_name = \Jetonomy\Author::for_display( (int) $post->author_id, $post )['name'];
		$base        = \Jetonomy\route_url( 'post', $space_slug, $slug );

		if ( 'question' === $post->type && $post->accepted_reply_id ) {
			$accepted = \Jetonomy\Models\Reply::find( (int) $post->accepted_reply_id );
			// A private accepted answer is for the asker and staff only, never public structured data; nor is one whose
			// author's account is paused for deletion.
			if ( $accepted && ( ! empty( $accepted->is_private ) || ! \Jetonomy\Permissions\Permission_Engine::can_read_reply( get_current_user_id(), $accepted, $post ) ) ) {
				$accepted = null;
			}
			$answer_name = $accepted ? \Jetonomy\Author::for_display( (int) $accepted->author_id, $accepted )['name'] : '';

			return array(
				'@context'   => 'https://schema.org',
				'@type'      => 'QAPage',
				'mainEntity' => array(
					'@type'          => 'Question',
					'name'           => $post->title,
					'text'           => wp_strip_all_tags( $post->content ),
					'dateCreated'    => $this->to_iso8601( $post->created_at ),
					'answerCount'    => (int) $post->reply_count,
					'upvoteCount'    => max( 0, (int) $post->vote_score ),
					'author'         => array(
						'@type' => 'Person',
						'name'  => $author_name,
					),
					'acceptedAnswer' => $accepted ? array(
						'@type'       => 'Answer',
						'text'        => wp_strip_all_tags( $accepted->content ),
						'dateCreated' => $this->to_iso8601( $accepted->created_at ),
						'upvoteCount' => max( 0, (int) $accepted->vote_score ),
						'author'      => array(
							'@type' => 'Person',
							'name'  => $answer_name,
						),
						'url'         => \Jetonomy\reply_permalink( $space_slug, $slug, (int) $accepted->id ),
					) : null,
				),
			);
		}

		return array(
			'@context'             => 'https://schema.org',
			'@type'                => 'DiscussionForumPosting',
			'headline'             => $post->title,
			'text'                 => wp_strip_all_tags( mb_substr( $post->content, 0, 500 ) ),
			'url'                  => $base,
			'datePublished'        => $this->to_iso8601( $post->created_at ),
			'dateModified'         => $this->to_iso8601( $post->updated_at ?: $post->created_at ),
			'author'               => array(
				'@type' => 'Person',
				'name'  => $author_name,
			),
			'interactionStatistic' => array(
				array(
					'@type'                => 'InteractionCounter',
					'interactionType'      => 'https://schema.org/CommentAction',
					'userInteractionCount' => (int) $post->reply_count,
				),
				array(
					'@type'                => 'InteractionCounter',
					'interactionType'      => 'https://schema.org/LikeAction',
					'userInteractionCount' => max( 0, (int) $post->vote_score ),
				),
			),
		);
	}

	/**
	 * Space → CollectionPage with mainEntity → ItemList of recent threads.
	 *
	 * 1.4.0 D.4: switched from DiscussionForumPosting (which is for a single
	 * thread, not a forum index) to CollectionPage so search engines model
	 * the page as a list of discussions, not as one giant post.
	 */
	private function get_space_schema(): ?array {
		$slug = get_query_var( 'jetonomy_slug' );
		if ( ! $slug ) {
			return null;
		}

		$space = \Jetonomy\Models\Space::find_by_slug( $slug );
		if ( ! $space ) {
			return null;
		}

		// Private/hidden spaces emit NO schema. Head output is crawler-facing
		// (Googlebot is an anonymous visitor), so emitting CollectionPage here
		// would expose a gated space's title, description, and post titles/URLs
		// to any guest — the same leak the sitemap providers already avoid.
		// Fail closed: only public spaces get structured data.
		if ( 'public' !== ( $space->visibility ?? 'public' ) ) {
			return null;
		}

		// A PUBLIC space inside a category the crawler cannot see is just as
		// gated, and this gate asked only about the space's own field — so a
		// public space in a `hidden` category emitted its title and every topic
		// title + URL into the <head> of a page that answered 404. Asked as the
		// guest the payload is built for, not as the current viewer, because the
		// result is cached once and served to everyone.
		if ( \Jetonomy\Models\Space::concealed_by_category( $space, 0 ) ) {
			return null;
		}

		$space_url = \Jetonomy\route_url( 'space', $space->slug );

		// Cached 900s per space. The viewer is hard-coded to the
		// guest path below (crawler-facing payload), so the whole schema is
		// globally shareable — yet it re-ran a full post listing on every
		// space view purely for JSON-LD humans never see. Busted from
		// Space::increment_post_count() — every publish transition and move
		// lands there with the space id in hand (schema:space:{id}).
		$cached = \Jetonomy\Cache::get( 'schema:space:' . (int) $space->id );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// Top 10 recent posts in this space — gives the schema a real
		// mainEntity ItemList rather than an empty container. Stays well
		// inside the extreme-scale rule because of the LIMIT 10. Uses the
		// guest/non-privileged visibility path so per-post private ideas
		// (is_private = 1) never surface in the public schema either.
		$posts        = \Jetonomy\Models\Post::list_by_space_visible( (int) $space->id, 0, false, 'latest', 10 );
		$item_entries = array();
		foreach ( $posts as $post ) {
			// Only this space's own topics. The list arrives through the
			// jetonomy_post_list_results_for_space filter, which Pro's
			// site-announcements extension uses to inject a cross-space pinned
			// topic into every space — and this loop minted its URL under the
			// CURRENT space's slug, publishing a canonical-looking address for a
			// topic that lives somewhere else. A space's CollectionPage must
			// list that space's collection.
			if ( (int) ( $post->space_id ?? 0 ) !== (int) $space->id ) {
				continue;
			}
			$item_entries[] = array(
				'@type'    => 'ListItem',
				// Positions are 1..n over the entries KEPT, not the rows read —
				// $i skipped a number whenever an injected row was dropped, and
				// an ItemList with a gap in its positions is invalid.
				'position' => count( $item_entries ) + 1,
				'url'      => \Jetonomy\route_url( 'post', $space->slug, $post->slug ),
				'name'     => $post->title,
			);
		}

		$schema = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'CollectionPage',
			'name'        => $space->title,
			'description' => wp_strip_all_tags( $space->description ?? '' ),
			'url'         => $space_url,
			'mainEntity'  => array(
				'@type'           => 'ItemList',
				'numberOfItems'   => \Jetonomy\Models\Space::visible_post_count( $space ),
				'itemListElement' => $item_entries,
			),
		);

		\Jetonomy\Cache::set( 'schema:space:' . (int) $space->id, $schema, 900 );
		return $schema;
	}

	/**
	 * Home → WebSite + SearchAction (Sitelinks Searchbox eligibility).
	 *
	 * 1.4.0 D.4: added the `potentialAction` block pointing at
	 * /community/search/?q={search_term_string} so Google's Sitelinks
	 * Searchbox can surface our search directly in the SERP.
	 */
	private function get_home_schema(): array {
		$base = \Jetonomy\base_url();

		return array(
			'@context'        => 'https://schema.org',
			'@type'           => 'WebSite',
			'name'            => \Jetonomy\community_home_name(),
			'description'     => __( 'Community discussion forum', 'jetonomy' ),
			'url'             => $base . '/',
			'inLanguage'      => str_replace( '_', '-', get_locale() ),
			'potentialAction' => array(
				'@type'       => 'SearchAction',
				'target'      => array(
					'@type'       => 'EntryPoint',
					'urlTemplate' => \Jetonomy\route_url( 'search' ) . '?q={search_term_string}',
				),
				'query-input' => 'required name=search_term_string',
			),
		);
	}

	/**
	 * Profile → Person schema with avatar, bio, profile URL, social links.
	 *
	 * 1.4.0 D.4: lets search engines pull the right person card / image /
	 * description for the profile, and links out via `sameAs` so social
	 * presences resolve back to the community profile.
	 */
	private function get_profile_schema(): ?array {
		$login = get_query_var( 'jetonomy_slug' );
		if ( ! $login ) {
			return null;
		}

		$user = \Jetonomy\profile_user( (string) $login );
		if ( ! $user ) {
			return null;
		}

		$profile     = \Jetonomy\Models\UserProfile::find_by_user( (int) $user->ID );
		$bio         = $profile && ! empty( $profile->bio ) ? (string) $profile->bio : ''; // Plain text; print_jsonld() escapes < and >.
		$profile_url = \Jetonomy\get_profile_url( (int) $user->ID );
		$avatar_url  = (string) get_avatar_url( $user->ID, array( 'size' => 256 ) );

		$same_as = array();
		if ( $profile && ! empty( $profile->social_links ) ) {
			$social = is_array( $profile->social_links )
				? $profile->social_links
				: ( json_decode( (string) $profile->social_links, true ) ?: array() );
			foreach ( (array) $social as $link ) {
				$url = is_array( $link ) ? ( $link['url'] ?? '' ) : (string) $link;
				if ( $url && filter_var( $url, FILTER_VALIDATE_URL ) ) {
					$same_as[] = $url;
				}
			}
		}

		$schema = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Person',
			'name'     => \Jetonomy\user_display_name( $user ),
			'url'      => $profile_url,
			'image'    => $avatar_url,
		);
		if ( '' !== $bio ) {
			$schema['description'] = $bio;
		}
		if ( ! empty( $same_as ) ) {
			$schema['sameAs'] = array_values( array_unique( $same_as ) );
		}
		return $schema;
	}

	/**
	 * Tag → CollectionPage (mainEntity → ItemList of tagged threads).
	 *
	 * 1.4.0 D.4: same pattern as space schema — search engines see the tag
	 * page as a curated index, not a single document.
	 */
	private function get_tag_schema(): ?array {
		$slug = get_query_var( 'jetonomy_slug' );
		if ( ! $slug ) {
			return null;
		}

		$tag = \Jetonomy\Models\Tag::find_by_slug( $slug );
		if ( ! $tag ) {
			return null;
		}

		$tag_url = \Jetonomy\route_url( 'tag', rawurlencode( $tag->slug ) );

		// Top 10 recent posts under this tag — gives the schema a real
		// itemListElement instead of an empty container. Capped at 10 so a
		// 50k-post tag still serializes to a reasonable JSON-LD payload.
		$posts = \Jetonomy\Models\Tag::list_by_tag( $tag->slug, 10 );
		// wp_head runs before the page primes its cards: load the spaces once.
		\Jetonomy\Models\Space::prime( array_map( static fn( $p ) => (int) $p->space_id, $posts ) );
		$item_entries = array();
		foreach ( $posts as $i => $post ) {
			$space = \Jetonomy\Models\Space::find( (int) $post->space_id );
			if ( ! $space ) {
				continue;
			}
			$item_entries[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'url'      => \Jetonomy\route_url( 'post', $space->slug, $post->post_slug ),
				'name'     => $post->title,
			);
		}

		return array(
			'@context'    => 'https://schema.org',
			'@type'       => 'CollectionPage',
			'name'        => '#' . $tag->name,
			'description' => sprintf(
				/* translators: 1: tag name, 2: site title. */
				__( 'Discussions tagged %1$s on %2$s.', 'jetonomy' ),
				$tag->name,
				get_bloginfo( 'name' )
			),
			'url'         => $tag_url,
			'mainEntity'  => array(
				'@type'           => 'ItemList',
				// Use the serialized count, not $tag->post_count — the
				// denormalized counter doesn't decrement when a tagged
				// post's space is deleted, so trusting it leaves
				// `numberOfItems` higher than the entries we actually
				// emit. Schema validators flag the mismatch.
				'numberOfItems'   => count( $item_entries ),
				'itemListElement' => $item_entries,
			),
		);
	}

	private function get_breadcrumb_schema(): ?array {
		$route      = get_query_var( 'jetonomy_route' );
		$slug       = get_query_var( 'jetonomy_slug' );
		$space_slug = get_query_var( 'jetonomy_space_slug' );
		$base       = \Jetonomy\base_url() . '/';

		$items = array(
			array(
				'name' => \Jetonomy\community_title(),
				'url'  => $base,
			),
		);

		if ( 'space' === $route && $slug ) {
			$space = \Jetonomy\Models\Space::find_by_slug( $slug );
			// Gate on read access — the space-route breadcrumb was ungated, so a
			// guest on a private/hidden space URL got its title in BreadcrumbList
			// JSON-LD (the post-route branch below was already gated; this one was
			// missed). Same read check.
			if ( $space && \Jetonomy\Permissions\Permission_Engine::can( get_current_user_id(), 'read', (int) $space->id ) ) {
				$items[] = array(
					'name' => $space->title,
					'url'  => \Jetonomy\route_url( 'space', $slug ),
				);
			}
		}

		if ( 'post' === $route && $space_slug && $slug ) {
			$space = \Jetonomy\Models\Space::find_by_slug( $space_slug );
			$post  = \Jetonomy\Models\Post::find_by_slug( $slug );
			// Gate each crumb on what THIS viewer may see. Head output is
			// crawler-facing (Googlebot is a guest), so an ungated post/space
			// title here leaks a private/hidden space's name and a private
			// topic's title into BreadcrumbList JSON-LD even though the HTML
			// view 403s. Mirror the get_post_schema() read gate.
			if ( $space && \Jetonomy\Permissions\Permission_Engine::can( get_current_user_id(), 'read', (int) $space->id ) ) {
				$items[] = array(
					'name' => $space->title,
					'url'  => \Jetonomy\route_url( 'space', $space_slug ),
				);
			}
			// can_render_post_text(): the crumb's `name` IS the post title, so a
			// blocked author's title rode into BreadcrumbList even though the
			// page body beside it was tombstoned (1.8.0). Dropping the crumb
			// leaves a valid shorter chain (Community → Space).
			if ( $post && \Jetonomy\Permissions\Permission_Engine::can_render_post_text( get_current_user_id(), $post ) ) {
				$items[] = array(
					'name' => $post->title,
					'url'  => \Jetonomy\route_url( 'post', $space_slug, $slug ),
				);
			}
		}

		// 1.4.0 D.4: extended breadcrumb coverage to profile / tag /
		// leaderboard / search / moderation. Each route produces a 2-item
		// chain (Community → page-name) so crawlers see proper hierarchy.
		if ( 'profile' === $route && $slug ) {
			$user = \Jetonomy\profile_user( (string) $slug );
			if ( $user ) {
				$items[] = array(
					// The handle, not the login - this is the name a crawler
					// shows, and it must match what the product calls them.
					'name' => '@' . \Jetonomy\user_handle( $user ),
					'url'  => \Jetonomy\get_profile_url( (int) $user->ID ),
				);
			}
		}
		if ( 'tag' === $route && $slug ) {
			$tag = \Jetonomy\Models\Tag::find_by_slug( $slug );
			if ( $tag ) {
				$items[] = array(
					'name' => '#' . $tag->name,
					'url'  => \Jetonomy\route_url( 'tag', rawurlencode( $tag->slug ) ),
				);
			}
		}
		if ( 'leaderboard' === $route ) {
			$items[] = array(
				'name' => __( 'Leaderboard', 'jetonomy' ),
				'url'  => \Jetonomy\route_url( 'leaderboard' ),
			);
		}
		if ( 'search' === $route ) {
			$items[] = array(
				'name' => __( 'Search', 'jetonomy' ),
				'url'  => \Jetonomy\route_url( 'search' ),
			);
		}
		if ( 'moderation' === $route ) {
			$items[] = array(
				'name' => __( 'Moderation', 'jetonomy' ),
				'url'  => \Jetonomy\route_url( 'moderation' ),
			);
		}

		if ( count( $items ) <= 1 ) {
			return null;
		}

		$list = array();
		foreach ( $items as $i => $item ) {
			$list[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $item['name'],
				'item'     => $item['url'],
			);
		}

		return array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $list,
		);
	}

	private function print_jsonld( array $data ): void {
		$data = $this->array_filter_recursive( $data );
		wp_print_inline_script_tag(
			// JSON_HEX_TAG: a "</script>" in any member text cannot close the tag.
			wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ),
			array( 'type' => 'application/ld+json' )
		);
	}

	private function to_iso8601( ?string $mysql_date ): string {
		if ( ! $mysql_date ) {
			return '';
		}
		return gmdate( 'c', strtotime( $mysql_date ) );
	}

	private function array_filter_recursive( array $array ): array {
		foreach ( $array as $key => &$value ) {
			if ( is_array( $value ) ) {
				$value = $this->array_filter_recursive( $value );
			}
			if ( null === $value ) {
				unset( $array[ $key ] );
			}
		}
		return $array;
	}
}
