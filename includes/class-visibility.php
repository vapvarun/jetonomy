<?php
/**
 * Community Visibility helper.
 *
 * Centralizes the `jetonomy_settings.guest_read` ("Community Access") check so
 * the same gate can be applied uniformly to the front-end template loader and
 * to every public-read REST endpoint. Public mode (`guest_read = true`, the
 * default) lets anyone read forum content; private mode (`guest_read = false`)
 * requires the caller to be logged in.
 *
 * Auth endpoints (/auth/*) and admin / moderation endpoints intentionally do
 * NOT route through this helper — locking /auth/* would lock users out
 * forever, and admin / mod surfaces have their own capability gates.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Visibility helper — single source of truth for the public/private community
 * mode flag. Used by both the front-end template loader and the REST API.
 */
final class Visibility {

	/**
	 * Whether the current caller is allowed to view ANY community content.
	 *
	 * The check is global, not per-resource: per-resource visibility filters
	 * still run inside individual REST handlers.
	 */
	public static function can_view_community(): bool {
		return self::can_view( get_current_user_id() );
	}

	/**
	 * Whether a user may view any community content.
	 *
	 * Open community: everyone. Private community: signed-in users, unless a
	 * plugin that closed the site (a membership or private-community plugin)
	 * holds this one back through `jetonomy_content_can_access`.
	 *
	 * @param int $user_id User ID, 0 for a signed-out visitor.
	 */
	public static function can_view( int $user_id ): bool {
		if ( 'public' === self::get_mode() ) {
			return true;
		}

		/**
		 * Filter whether a user gets past the private community's login wall.
		 *
		 * @since 2.2.2
		 *
		 * @param bool $allowed Default: whether the user is signed in.
		 * @param int  $user_id User ID, 0 for a signed-out visitor.
		 */
		return (bool) apply_filters( 'jetonomy_content_can_access', $user_id > 0, $user_id );
	}

	/**
	 * The effective visibility mode: 'public' or 'private'.
	 *
	 * Private when the owner chose it in Community Access, or when another
	 * plugin closes the whole site (for example a private community) through
	 * `jetonomy_require_login_for_content`.
	 */
	public static function get_mode(): string {
		/**
		 * Filter whether community content needs a login.
		 *
		 * A plugin that makes the whole site private returns true. Return false
		 * at a later priority to keep the forums open on a private site.
		 *
		 * @since 2.2.2
		 *
		 * @param bool $required Default: the Community Access setting is private.
		 */
		$private = (bool) apply_filters( 'jetonomy_require_login_for_content', 'private' === self::stored_mode() );
		return $private ? 'private' : 'public';
	}

	/**
	 * The mode the owner chose in Community Access, before any plugin's say.
	 *
	 * `guest_read` defaults to true (public) on a fresh install: an unset,
	 * null or true value all mean public, only an explicit false is private.
	 * The settings screen shows and saves this value, never get_mode(), so a
	 * save never writes another plugin's answer into Jetonomy.
	 */
	public static function stored_mode(): string {
		$settings = get_option( 'jetonomy_settings', array() );
		$public   = ! isset( $settings['guest_read'] ) || ! empty( $settings['guest_read'] );
		return $public ? 'public' : 'private';
	}

	/**
	 * REST `permission_callback` helper.
	 *
	 * Returns `true` when the caller may proceed. On a private community a
	 * signed-out caller gets 401, and a signed-in member who is held back gets
	 * 403 with its own code, so an app keeps the member signed in. Wrap every
	 * existing public-read `permission_callback` so the chain becomes:
	 *
	 *     'permission_callback' => static function ( $req ) {
	 *         $vis = \Jetonomy\Visibility::rest_check( $req );
	 *         if ( is_wp_error( $vis ) ) {
	 *             return $vis;
	 *         }
	 *         return $existing_callback( $req );
	 *     },
	 *
	 * @param \WP_REST_Request $request The incoming request (unused; param
	 *                                  kept for permission_callback signature
	 *                                  compatibility).
	 * @return true|\WP_Error
	 */
	public static function rest_check( \WP_REST_Request $request ) {
		unset( $request ); // Signature compat — community visibility is global, not per-request.
		if ( self::can_view_community() ) {
			return true;
		}
		if ( is_user_logged_in() ) {
			return self::forbidden();
		}
		return new \WP_Error(
			'community_private',
			__( 'This community is private. Please log in to view content.', 'jetonomy' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * The refusal for a signed-in member the private community holds back.
	 *
	 * @since 2.2.2
	 */
	public static function forbidden(): \WP_Error {
		return new \WP_Error(
			'jetonomy_community_forbidden',
			__( 'Your account cannot open this community yet.', 'jetonomy' ),
			array( 'status' => 403 )
		);
	}
}
