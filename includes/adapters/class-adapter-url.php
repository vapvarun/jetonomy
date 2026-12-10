<?php
/**
 * Shared helpers for resolving a membership level to a purchase URL.
 *
 * `Membership_Adapter::get_level_url()` is optional (see
 * `Adapter_Registry::membership_level_url()`), and most of the LMS adapters
 * answer it the same way: strip a known prefix, treat the remainder as a WP
 * post id, and return that post's permalink - the page where somebody enrols
 * or buys. Six adapters doing that inline would be six copies of the same
 * five lines, so it lives here once.
 *
 * The contract these helpers keep: return '' rather than a guess. The gate
 * renders the requirement without a button when no URL resolves, and a wrong
 * button is worse than no button - it sends a would-be customer to the wrong
 * checkout.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Adapters;

defined( 'ABSPATH' ) || exit;

class Adapter_Url {

	/**
	 * Permalink of the post a `{prefix}{post_id}` level refers to.
	 *
	 * Used by the LMS adapters, where "buy this level" means "open the course
	 * and enrol". Returns '' when the level does not carry this prefix, the id
	 * is not a real post, or the post is not published - linking somebody to a
	 * draft or a trashed course is the wrong-button case.
	 *
	 * @param string $level_id Stored rule value, e.g. `ld_course_42`.
	 * @param string $prefix   Expected prefix, e.g. `ld_course_`.
	 * @return string Absolute URL, or '' when it cannot be resolved.
	 */
	public static function post_permalink( string $level_id, string $prefix ): string {
		if ( '' === $level_id || ! str_starts_with( $level_id, $prefix ) ) {
			return '';
		}

		$post_id = (int) str_replace( $prefix, '', $level_id );
		if ( $post_id <= 0 ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return '';
		}

		$url = get_permalink( $post_id );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * First matching permalink from a list of prefixes.
	 *
	 * LearnDash levels can be a course OR a group; the same idea applies to any
	 * adapter that maps more than one object type into one level namespace.
	 *
	 * @param string   $level_id Stored rule value.
	 * @param string[] $prefixes Prefixes to try, in order.
	 * @return string
	 */
	public static function post_permalink_any( string $level_id, array $prefixes ): string {
		foreach ( $prefixes as $prefix ) {
			$url = self::post_permalink( $level_id, (string) $prefix );
			if ( '' !== $url ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Whether the post behind a `{prefix}{post_id}` level still exists and is
	 * published. A level that carries none of the prefixes is not ours to judge
	 * and counts as available.
	 *
	 * @param string   $level_id Stored rule value.
	 * @param string[] $prefixes Prefixes this adapter stores as post ids.
	 * @return bool
	 */
	public static function post_live( string $level_id, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $level_id, (string) $prefix ) ) {
				$post = get_post( (int) substr( $level_id, strlen( (string) $prefix ) ) );
				return $post && 'publish' === $post->post_status;
			}
		}
		return true;
	}
}
