<?php
/**
 * Space RSS feeds.
 *
 * Serves /{base}/s/{slug}/feed/ as an RSS 2.0 document of the space's
 * latest published posts. Feeds are consumed by readers that cannot
 * authenticate, so a feed renders only when a logged-out visitor could
 * read the space: the community must be in public mode AND the space
 * visibility must grant anonymous read. Private/hidden spaces 404 —
 * never leak titles through a feed URL.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Permissions\Permission_Engine;

class Feed {

	/**
	 * Number of items in a feed. Bounded — feeds never paginate.
	 */
	private const ITEMS = 20;

	/**
	 * Render the RSS document for a space and exit.
	 *
	 * @param string $space_slug Space slug from the rewrite rule.
	 */
	public static function render( string $space_slug ): void {
		$space = Space::find_by_slug( $space_slug );

		// Gate on what an ANONYMOUS visitor may read, regardless of who is
		// asking — feed URLs get shared and cached by readers/aggregators,
		// so a member's cookie must never widen what the URL exposes.
		if ( ! $space || 'public' !== Visibility::get_mode() || ! Permission_Engine::can( 0, 'read', (int) $space->id ) ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		// viewer_id = 0 (guest) always — RSS is logged-out/cacheable, so this
		// deliberately never applies a per-viewer block filter (Post::exclusion_sql()
		// already no-ops for guests); a per-viewer feed would poison page caches.
		$posts = Post::list_by_space_visible( (int) $space->id, 0, false, 'latest', self::ITEMS, 0 );

		/**
		 * Filters the posts included in a space RSS feed.
		 *
		 * @since 1.5.0
		 * @param array  $posts Post rows (newest first, max 20).
		 * @param object $space Space row.
		 */
		$posts = (array) apply_filters( 'jetonomy_space_feed_posts', $posts, $space );

		// Users and profiles for every item's author in one query each, not one per row.
		$author_ids = array_map( static fn( $p ) => (int) $p->author_id, $posts );
		cache_users( $author_ids );
		Models\UserProfile::prime( $author_ids );

		$space_url = route_url( 'space', rawurlencode( (string) $space->slug ) );
		$self_url  = route_url( 'space-feed', rawurlencode( (string) $space->slug ) );
		$newest    = ! empty( $posts ) ? (string) $posts[0]->created_at : (string) ( $space->created_at ?? now() );

		status_header( 200 );
		header( 'Content-Type: application/rss+xml; charset=' . esc_attr( get_option( 'blog_charset' ) ) );
		header( 'Last-Modified: ' . self::http_date( $newest ) );

		echo '<?xml version="1.0" encoding="' . esc_attr( get_option( 'blog_charset' ) ) . '"?>' . "\n";
		?>
<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:atom="http://www.w3.org/2005/Atom">
<channel>
	<title><?php echo self::xml( wp_specialchars_decode( (string) $space->title, ENT_QUOTES ) . ' – ' . get_bloginfo( 'name' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). decode-ok: plain title for RSS, printed through xml() (esc_xml). ?></title>
	<link><?php echo esc_url( $space_url ); ?></link>
	<atom:link href="<?php echo esc_url( $self_url ); ?>" rel="self" type="application/rss+xml" />
	<description><?php echo self::xml( wp_strip_all_tags( (string) ( $space->description ?? '' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></description>
	<language><?php echo self::xml( get_bloginfo( 'language' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></language>
	<lastBuildDate><?php echo self::xml( self::rss_date( $newest ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></lastBuildDate>
	<generator>Jetonomy <?php echo self::xml( JETONOMY_VERSION ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></generator>
		<?php foreach ( $posts as $post ) : ?>
			<?php
			$post_url = route_url( 'post', rawurlencode( (string) $space->slug ), rawurlencode( (string) $post->slug ) );
			$display  = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
			$excerpt  = wp_trim_words( (string) ( $post->content_plain ?? \jetonomy_content_to_plain( (string) $post->content ) ), 55 );
			?>
	<item>
		<title><?php echo self::xml( wp_specialchars_decode( (string) $post->title, ENT_QUOTES ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). decode-ok: plain title for RSS, printed through xml() (esc_xml). ?></title>
		<link><?php echo esc_url( $post_url ); ?></link>
		<guid isPermaLink="true"><?php echo esc_url( $post_url ); ?></guid>
		<pubDate><?php echo self::xml( self::rss_date( (string) $post->created_at ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></pubDate>
		<dc:creator><?php echo self::xml( '' !== $display['name'] ? $display['name'] : \Jetonomy\jetonomy_label( 'member' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></dc:creator>
		<description><?php echo self::xml( $excerpt ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml() returns esc_xml(). ?></description>
	</item>
<?php endforeach; ?>
</channel>
</rss>
		<?php
		exit;
	}

	/**
	 * A stored UTC time as an RFC 2822 date for an RSS element.
	 *
	 * The feed states its dates in UTC from the stored value. mysql2date() read the stored UTC time as the site's local
	 * time and labelled it with the site's offset, so on any site outside UTC every date in the feed was wrong.
	 *
	 * @param string $utc Stored UTC time.
	 * @return string
	 */
	private static function rss_date( string $utc ): string {
		$timestamp = strtotime( $utc . ' UTC' );
		return false === $timestamp ? '' : gmdate( 'r', $timestamp );
	}

	/**
	 * A stored UTC time as an HTTP Last-Modified header value.
	 *
	 * @param string $utc Stored UTC time.
	 * @return string
	 */
	private static function http_date( string $utc ): string {
		$timestamp = strtotime( $utc . ' UTC' );
		return false === $timestamp ? '' : gmdate( 'D, d M Y H:i:s', $timestamp ) . ' GMT';
	}

	/**
	 * Text for an XML node. esc_xml() escapes markup but keeps control
	 * characters (a backspace or vertical tab pasted from Word or a PDF), and
	 * XML 1.0 forbids those: one such title made the whole feed unreadable.
	 * Vertical tab and form feed become spaces; invalid UTF-8 and every other
	 * character XML cannot hold are dropped; then escape.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function xml( string $text ): string {
		$text = str_replace( array( "\v", "\f" ), ' ', wp_check_invalid_utf8( $text, true ) );
		$text = (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text );
		return esc_xml( $text );
	}

	/**
	 * Print the feed discovery <link> for space pages.
	 *
	 * Hooked from Template_Loader head output when the current route is a
	 * public space — readers and browsers auto-detect the feed from it.
	 *
	 * @param object $space Space row.
	 */
	public static function discovery_link( object $space ): void {
		if ( 'public' !== Visibility::get_mode() || ! Permission_Engine::can( 0, 'read', (int) $space->id ) ) {
			return;
		}
		printf(
			'<link rel="alternate" type="application/rss+xml" title="%s" href="%s" />' . "\n",
			esc_attr( wp_specialchars_decode( (string) $space->title, ENT_QUOTES ) . ' – RSS' ), // decode-ok: plain title, then esc_attr().
			esc_url( route_url( 'space-feed', rawurlencode( (string) $space->slug ) ) )
		);
	}
}
