<?php
/**
 * REST authentication helper.
 *
 * Provides reusable permission_callback factories so every Jetonomy mutation
 * route shares one consistent auth contract: login + cookie-nonce + cap check
 * + optional post-author check. Centralising this removes the copy-pasted
 * `current_user_can()` blocks that drifted across 20+ controllers in 1.3.x.
 *
 * Each factory returns a Closure(WP_REST_Request) that resolves to either
 * `true` (passes) or a `WP_Error` with the right HTTP status. Wire it
 * directly into `register_rest_route()`:
 *
 *     register_rest_route( 'jetonomy/v1', '/posts', [
 *         'methods'             => 'POST',
 *         'callback'            => [ $this, 'create_post' ],
 *         'permission_callback' => \Jetonomy\API\REST_Auth::auth_mutation(
 *             'jetonomy_create_posts',
 *             [ 'author_of_post' => fn( $r ) => (int) $r['post_id'] ]
 *         ),
 *     ] );
 *
 * @package Jetonomy
 * @since   1.4.3
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use Closure;
use WP_Error;
use WP_REST_Request;

/**
 * REST authentication helper.
 *
 * @since 1.4.3
 */
class REST_Auth {

	/**
	 * The one refusal for a signed-in caller who lacks the capability.
	 *
	 * Same code and default wording as Base_Controller::permission_error(), so a
	 * client sees one answer whichever gate refused it.
	 *
	 * @param string $message Optional specific reason; the generic one otherwise.
	 * @return WP_Error
	 */
	public static function forbidden( string $message = '' ): WP_Error {
		return new WP_Error(
			'jetonomy_forbidden',
			'' !== $message ? $message : __( 'You do not have permission to perform this action.', 'jetonomy' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The refusal for a signed-in member the private community holds back
	 * (`jetonomy_content_can_access`), or null when they may open it.
	 *
	 * One answer for every gate that lets a member past a capability check:
	 * mutations (below) and staff reads such as the moderation queue, so a
	 * held-back moderator reads nothing over REST that the page refuses them.
	 *
	 * @param int $user_id Signed-in user ID.
	 */
	public static function community_forbidden( int $user_id ): ?WP_Error {
		return \Jetonomy\Visibility::can_view( $user_id ) ? null : \Jetonomy\Visibility::forbidden();
	}

	/**
	 * Permission callback for a signed-in member's read of community content
	 * (mention suggestions, bookmarks, notifications, Pro messages).
	 *
	 * A guest gets core's 401 and a member the private community holds back the
	 * same 403 as every other community route. The account's own routes
	 * (profile, blocks, preferences, push device) stay on is_user_logged_in(),
	 * so a held member can still manage their account.
	 *
	 * @return bool|WP_Error
	 */
	public static function member_read() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		return self::community_forbidden( get_current_user_id() ) ?? true;
	}

	/**
	 * Build a permission_callback for an authenticated mutation route.
	 *
	 * Enforces (in order):
	 *   1. Logged-in user (401 rest_not_logged_in if not).
	 *   2. Valid cookie nonce when the request is cookie-authenticated
	 *      (403 rest_cookie_invalid_nonce if missing/invalid). Header-auth
	 *      requests (Application Passwords, OAuth, JWT) skip the nonce check.
	 *   3. At least one of the supplied capabilities (403 jetonomy_forbidden if
	 *      none match).
	 *   4. Optional post-author check via `$opts['author_of_post']`. The
	 *      callable receives the WP_REST_Request and must return an int
	 *      post ID; the current user must own the post (or hold
	 *      `manage_options`) for the callback to pass.
	 *
	 * @since 1.4.3
	 *
	 * @param string|string[] $caps Capability or list of capabilities (OR).
	 *                              Defaults to `'read'` so the helper still
	 *                              enforces login + nonce when callers don't
	 *                              care about a specific cap.
	 * @param array           $opts Optional. {
	 *     @type callable|null $author_of_post   Receives WP_REST_Request, must
	 *                                           return int post ID. If given,
	 *                                           the current user must own the
	 *                                           post (or hold manage_options).
	 *     @type bool          $allow_banned     Skip the banned-account gate.
	 *                                           Only for routes a banned member
	 *                                           must still reach — e.g. account
	 *                                           deletion (Apple 5.1.1(v) / GDPR
	 *                                           Art. 17 apply regardless of a
	 *                                           moderation action). Default false.
	 *     @type bool          $allow_unverified Skip the pending-email-verification
	 *                                           gate. Same rationale — a visitor
	 *                                           who never confirmed their email
	 *                                           must still be able to delete the
	 *                                           account they created. Default false.
	 *     @type bool          $allow_paused     Skip the paused-for-deletion gate. Only for
	 *                                           the member's own deletion and its Cancel;
	 *                                           the route also sets `allow_paused` in its
	 *                                           endpoint args for the second REST layer
	 *                                           (Privacy::refuse_paused_writes). Default false.
	 *     @type string        $forbidden_message Sentence for the 403 when the
	 *                                           capability check fails, so the
	 *                                           refusal says who may do this.
	 * }
	 * @return Closure(WP_REST_Request): (true|WP_Error)
	 */
	public static function auth_mutation( $caps = 'read', array $opts = array() ): Closure {
		return static function ( WP_REST_Request $request ) use ( $caps, $opts ) {
			// 1. Logged-in?
			if ( ! is_user_logged_in() ) {
				return new WP_Error(
					'rest_not_logged_in',
					__( 'You must be logged in to perform this action.', 'jetonomy' ),
					array( 'status' => 401 )
				);
			}

			// 1b. Account-status gate. Application Passwords mint credentials
			// OUTSIDE the wp_authenticate flow, so the `authenticate`-filter
			// bans/verification gates (class-jetonomy.php) never run for a
			// header-authed app/API call. Enforce them here so one place covers
			// every mutation route (posts, replies, votes, conversations,
			// push device registration, …) on the mobile/native client.
			$current_uid = get_current_user_id();

			if (
				empty( $opts['allow_banned'] )
				&& $current_uid > 0
				&& \Jetonomy\Models\Restriction::is_banned( $current_uid )
			) {
				return new WP_Error(
					'jetonomy_user_banned',
					__( 'Your account has been banned from this community.', 'jetonomy' ),
					array( 'status' => 403 )
				);
			}

			if ( empty( $opts['allow_unverified'] ) && $current_uid > 0 && get_user_meta( $current_uid, '_jetonomy_pending_verification', true ) ) {
				return new WP_Error(
					'jetonomy_pending_verification',
					__( 'Confirm your email to finish signing up before posting.', 'jetonomy' ),
					array( 'status' => 403 )
				);
			}

			// 1b'. A member whose account is paused for deletion changes nothing; only their own deletion and its
			// Cancel declare allow_paused.
			if ( empty( $opts['allow_paused'] ) && $current_uid > 0 && \Jetonomy\Privacy::delete_after( $current_uid ) ) {
				return \Jetonomy\Privacy::paused_error();
			}

			// 1c. A member the private community holds back changes nothing here either
			// (joins, votes, follows, bookmarks). Routes open to banned accounts are the
			// account's own (sign-out, delete, export) and stay open to them too.
			$held_back = empty( $opts['allow_banned'] ) ? self::community_forbidden( $current_uid ) : null;
			if ( $held_back ) {
				return $held_back;
			}

			// 2. Cookie-auth path requires a valid X-WP-Nonce. Header-auth
			// paths (Application Passwords, OAuth) authenticate per-request
			// and don't need (or use) the WP cookie nonce. On CGI/FastCGI hosts
			// the header arrives as REDIRECT_HTTP_AUTHORIZATION (the .htaccess
			// rewrite); core turns a Basic one into PHP_AUTH_USER, any other
			// scheme stays there only, so all three count as header auth.
			$is_cookie_auth = ! empty( $_COOKIE )
				&& empty( $_SERVER['HTTP_AUTHORIZATION'] )
				&& empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] )
				&& empty( $_SERVER['PHP_AUTH_USER'] );

			if ( $is_cookie_auth ) {
				$nonce = $request->get_header( 'x_wp_nonce' );
				if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
					return new WP_Error(
						'rest_cookie_invalid_nonce',
						__( 'Cookie nonce is invalid.', 'jetonomy' ),
						array( 'status' => 403 )
					);
				}
			}

			// 3. Capability check. Accept string or array; pass if ANY match.
			$cap_list = is_array( $caps ) ? $caps : array( $caps );
			$cap_list = array_filter( array_map( 'strval', $cap_list ) );

			if ( ! empty( $cap_list ) ) {
				$passed = false;
				foreach ( $cap_list as $cap ) {
					if ( current_user_can( $cap ) ) {
						$passed = true;
						break;
					}
				}
				if ( ! $passed ) {
					return self::forbidden( (string) ( $opts['forbidden_message'] ?? '' ) );
				}
			}

			// 4. Post-author check (optional).
			if ( isset( $opts['author_of_post'] ) && is_callable( $opts['author_of_post'] ) ) {
				$post_id = (int) call_user_func( $opts['author_of_post'], $request );

				// Site admins always pass — they own the moderation workflow.
				if ( ! current_user_can( 'manage_options' ) ) {
					// Jetonomy does not ship an `edit_jetonomy_post` capability
					// today, so resolve ownership against the Post model.
					// Falls back to `false` (deny) if the post can't be found,
					// matching WP's `edit_post` behavior on missing IDs.
					$is_author = false;
					if ( $post_id > 0 ) {
						$post = \Jetonomy\Models\Post::find( $post_id );
						if ( $post && (int) $post->author_id === (int) get_current_user_id() ) {
							$is_author = true;
						}
					}
					if ( ! $is_author ) {
						/* translators: %s: plural topic label. */
						return self::forbidden( sprintf( __( 'You can only edit your own %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) );
					}
				}
			}

			return true;
		};
	}

	/**
	 * Build a permission_callback for a public (logged-out-friendly) mutation.
	 *
	 * Use sparingly — only for routes that intentionally accept anonymous
	 * writes (e.g. quick-register, password reset, webhook receivers that
	 * authenticate via signature instead of WP auth).
	 *
	 * No limiter runs here: each handler enforces its own (login, register,
	 * lost password and resend verification call the rate limiter themselves).
	 *
	 * @since 1.4.3
	 *
	 * @return Closure(WP_REST_Request): (true|WP_Error)
	 */
	public static function auth_public_write(): Closure {
		return static function ( WP_REST_Request $request ) {
			unset( $request );
			return true;
		};
	}
}
