<?php
/**
 * Prints text in our blocks and shortcodes exactly as it was typed.
 *
 * @package Jetonomy
 * @since   2.2.3
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps "[" in our blocks and shortcodes as a plain character.
 *
 * WordPress prints blocks at the_content priority 9 and reads shortcodes in the
 * finished page at 11. What our blocks print is final, so "[" becomes "&#x5B;"
 * there, which browsers show and read back as "[" (WordPress turns "&#91;", not
 * "&#x5B;", back into "[" after each shortcode pass). The page's own shortcodes
 * are outside our blocks and work as before.
 *
 * Blocks are only marked first: WordPress fills in Interactivity API data after
 * the render_block filters, so an earlier replacement would be undone. Shortcode
 * output has no such step and is cleaned at once: a page builder runs shortcodes
 * before WordPress reads the whole page again.
 *
 * Same guard as BuddyNext BlockOutput and WP Career Board.
 *
 * @since 2.2.3
 */
final class Block_Output {

	private const PREFIX  = 'jetonomy/';
	private const TAG     = 'jetonomy_'; // Every Jetonomy shortcode.
	private const FILTERS = array( 'the_content', 'widget_block_content' );

	/**
	 * Name of the marks, random per request so typed text can never match it.
	 *
	 * @var string
	 */
	private static string $mark = '';

	/**
	 * Hook the block, shortcode and content filters.
	 */
	public static function boot(): void {
		self::$mark = bin2hex( random_bytes( 16 ) );
		add_filter( 'render_block', array( self::class, 'mark' ), PHP_INT_MAX, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'shortcode' ), PHP_INT_MAX, 2 );
		// Late, so it runs after every filter that adds a block at priority 10.
		add_action( 'wp_loaded', array( self::class, 'hook_content' ), PHP_INT_MAX );
	}

	/**
	 * Clean the content before shortcodes run, and again after: a block printed
	 * by a shortcode is marked too.
	 */
	public static function hook_content(): void {
		foreach ( self::FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'clean' ), 10 );
			add_filter( $filter, array( self::class, 'clean' ), 12 );
		}
	}

	/**
	 * Mark where one of our blocks starts and ends.
	 *
	 * @param mixed $html  Block HTML.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function mark( $html, $block ) {
		if ( ! is_string( $html ) || ! array_filter( self::FILTERS, 'doing_filter' ) ) {
			return $html;
		}
		if ( ! str_starts_with( (string) ( $block['blockName'] ?? '' ), self::PREFIX ) ) {
			return $html;
		}
		return '<!--' . self::$mark . '-->' . $html . '<!--/' . self::$mark . '-->';
	}

	/**
	 * Replace "[" in what one of our shortcodes prints, and return it unmarked.
	 *
	 * @param mixed $html Shortcode output.
	 * @param mixed $tag  Shortcode name.
	 * @return mixed
	 */
	public static function shortcode( $html, $tag ) {
		if ( ! is_string( $html ) || ! str_starts_with( (string) $tag, self::TAG ) || ! str_contains( $html, '[' ) ) {
			return $html;
		}
		return self::clean( '<!--' . self::$mark . '-->' . $html . '<!--/' . self::$mark . '-->' );
	}

	/**
	 * Replace "[" between the marks and remove the marks.
	 *
	 * Scripts and styles stay as they are: "[" is code there. Never print typed
	 * text inside a script or style in a block.
	 *
	 * @param mixed $content Page or widget content.
	 * @return mixed
	 */
	public static function clean( $content ) {
		if ( ! is_string( $content ) || '' === self::$mark || ! str_contains( $content, self::$mark ) ) {
			return $content;
		}
		$open  = '<!--' . self::$mark . '-->';
		$close = '<!--/' . self::$mark . '-->';
		$depth = 0;
		$out   = '';
		$parts = preg_split( '#(<!--/?' . self::$mark . '-->|<(?:script|style)\b.*?</(?:script|style)>)#is', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( false === $parts ? array( $open, str_replace( array( $open, $close ), '', $content ) ) : $parts as $part ) {
			if ( $open === $part ) {
				++$depth;
			} elseif ( $close === $part ) {
				--$depth;
			} else {
				$out .= $depth > 0 && ! preg_match( '#^<(?:script|style)\b#i', $part ) ? str_replace( '[', '&#x5B;', $part ) : $part;
			}
		}
		return $out;
	}
}
