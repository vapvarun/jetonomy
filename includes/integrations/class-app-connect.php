<?php
/**
 * App-connect wiring — how the Jetonomy mobile app acquires its credential.
 *
 * Implements the Wbcom App Auth standard (docs/standards/app-auth.md; the
 * concrete rollout plan lives on the BN Pro shelf). The credential is always a
 * WP core Application Password; this class owns the two site-level questions
 * around acquiring one:
 *
 *   WHICH DOOR? One bridge per site. Around 60% of customer sites run
 *   BuddyNext alongside Jetonomy, and BuddyNext owns site auth there (its
 *   login carries the site's social providers and two-factor). So when BN is
 *   active, bridge_info() points the app at BN's connect bridge and Jetonomy
 *   registers its scheme into BN's allowlist — the Jetonomy app walks through
 *   the site's real front door and inherits everything behind it. Standalone,
 *   Jetonomy's own bridge (when built) is the door. The app never contains
 *   any of this logic: it reads /app/config and goes where it is pointed.
 *
 *   WHICH SCHEMES? The custom URL schemes this site may hand a credential to.
 *   `jetonomyapp` is Jetonomy's own; siblings join through the
 *   `jetonomy_app_connect_schemes` filter, mirroring the seam BuddyNext
 *   exposes for us.
 *
 * @package Jetonomy\Integrations
 */

namespace Jetonomy\Integrations;

defined( 'ABSPATH' ) || exit;

class App_Connect {

	/**
	 * The Jetonomy app's custom URL scheme (matches the app's app.json).
	 */
	private const SCHEME = 'jetonomyapp';

	/**
	 * Hook the cross-plugin seams. Instantiated unconditionally at boot —
	 * the BuddyNext filter is harmless when BN is absent, and registering it
	 * unconditionally is what makes activation ORDER irrelevant.
	 */
	public function __construct() {
		// Join BN's scheme allowlist so a Jetonomy-app connection through
		// BN's bridge may deliver the credential to jetonomyapp://.
		add_filter( 'buddynext_app_connect_schemes', array( $this, 'join_buddynext_allowlist' ) );

		// Core's own door (wp-admin/authorize-application.php): a reconnect replaces the install's old credential,
		// the same rule the plugin's own door applies in Auth_Controller.
		add_action( 'wp_authorize_application_password_request_errors', array( $this, 'note_core_connect' ), 10, 3 );
		add_action( 'wp_create_application_password', array( $this, 'replace_on_core_connect' ), 10, 2 );
	}

	/**
	 * Remember that core's authorize screen is open for one of our apps.
	 *
	 * Core treats app_id as the app's id, and a third-party app may send the same one from every device; only our
	 * apps send a per-install id. So the replace rule applies only when the screen will hand the credential to a
	 * scheme this site allows (jetonomyapp and its siblings).
	 *
	 * @param \WP_Error $error   Errors core found in the request.
	 * @param array     $request The authorize request (app_name, app_id, success_url, reject_url).
	 * @param \WP_User  $user    The member authorizing the app.
	 */
	public function note_core_connect( $error, $request, $user ): void {
		if ( ! $user instanceof \WP_User || ( $error instanceof \WP_Error && $error->has_errors() ) || ! is_array( $request ) ) {
			return;
		}
		$app_id = (string) ( $request['app_id'] ?? '' );
		$scheme = (string) wp_parse_url( (string) ( $request['success_url'] ?? '' ), PHP_URL_SCHEME );
		// Core's authorize screen shows this error instead of the approve button for the Jetonomy app while it is off.
		// shortcut: core's no-js approve POST and its own REST route skip this check (any member may make an application
		// password for any client), so this is a product gate, not a security boundary; the app enforces it from /app/config.
		if ( self::SCHEME === $scheme && ! \Jetonomy\app_enabled() && $error instanceof \WP_Error ) {
			$error->add( 'jetonomy_app_disabled', \Jetonomy\app_disabled_error()->get_error_message() );
			return;
		}
		if ( wp_is_uuid( $app_id ) && self::allowed_scheme( $scheme ) ) {
			set_transient( self::core_connect_key( (int) $user->ID, $app_id ), 1, 15 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * When core creates the credential our app asked for, retire the install's older ones.
	 *
	 * @param int   $user_id  Member the credential belongs to.
	 * @param array $new_item The new credential (uuid, app_id, name).
	 */
	public function replace_on_core_connect( $user_id, $new_item ): void {
		$app_id = (string) $new_item['app_id'];
		if ( '' === $app_id ) {
			return;
		}
		$key = self::core_connect_key( (int) $user_id, $app_id );
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		self::retire_app_passwords( (int) $user_id, $app_id, '', (string) $new_item['uuid'] );
	}

	/**
	 * Delete a member's older credentials for the same app install, so a reconnect replaces rather than stacks.
	 *
	 * The one rule for both doors: match the app's per-install app_id when it sent one, else the label, and then
	 * only among credentials with no app_id, so another app's same-named credential is never removed.
	 *
	 * @param int    $user_id   Member whose credentials to check.
	 * @param string $app_id    The install's app_id (UUID), or '' when the app sent none.
	 * @param string $name      Label to match when there is no app_id.
	 * @param string $keep_uuid The new credential, never deleted.
	 */
	public static function retire_app_passwords( int $user_id, string $app_id, string $name, string $keep_uuid = '' ): void {
		$by_id = wp_is_uuid( $app_id );
		if ( ! $by_id && '' === $name ) {
			return;
		}
		foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $existing ) {
			$uuid = (string) $existing['uuid'];
			if ( '' === $uuid || $uuid === $keep_uuid ) {
				continue;
			}
			// By label only for a credential that has no app_id: one carrying an app_id belongs to an app that said so.
			$match = $by_id
				? (string) $existing['app_id'] === $app_id
				: ( (string) $existing['name'] === $name && '' === (string) $existing['app_id'] );
			if ( $match ) {
				\WP_Application_Passwords::delete_application_password( $user_id, $uuid );
			}
		}
	}

	/**
	 * Transient key marking an open core authorize screen for one of our apps.
	 *
	 * @param int    $user_id Member.
	 * @param string $app_id  The install's app_id.
	 * @return string
	 */
	private static function core_connect_key( int $user_id, string $app_id ): string {
		return 'jetonomy_core_connect_' . md5( $user_id . '|' . $app_id );
	}

	/**
	 * Register the Jetonomy app's scheme with BuddyNext's connect bridge.
	 *
	 * @param mixed $schemes Schemes BN will hand credentials to — a filter
	 *                       value, so guarded rather than trusted.
	 * @return array
	 */
	public function join_buddynext_allowlist( $schemes ): array {
		$schemes = is_array( $schemes ) ? $schemes : array();
		// BuddyNext's bridge may hand a credential to the Jetonomy app only while the app is on for this site.
		if ( \Jetonomy\app_enabled() ) {
			$schemes[] = self::SCHEME;
		}

		return array_values( array_unique( $schemes ) );
	}

	/**
	 * The schemes THIS site's Jetonomy bridge may hand a credential to.
	 *
	 * @return string[]
	 */
	public static function schemes(): array {
		/**
		 * Filter the custom URL schemes the Jetonomy app-connect flow may
		 * deliver a credential to. Every scheme here can RECEIVE an
		 * Application Password — add a scheme only for an app you ship,
		 * never a wildcard.
		 *
		 * @since 1.9.0
		 *
		 * @param string[] $schemes Allowed schemes.
		 */
		$schemes = (array) apply_filters( 'jetonomy_app_connect_schemes', array( self::SCHEME ) );

		return array_values( array_filter( array_map( 'strval', $schemes ) ) );
	}

	/**
	 * Which bridge serves this site, per the one-door rule.
	 *
	 * @return array{owner: string, connect_url: string, connect_schemes: string[]}
	 */
	public static function bridge_info(): array {
		if ( class_exists( '\\BuddyNext\\App\\AppConnectService' ) ) {
			$info = array(
				'owner'           => 'buddynext',
				'connect_url'     => (string) \BuddyNext\App\AppConnectService::connect_url(),
				'connect_schemes' => (array) \BuddyNext\App\AppConnectService::schemes(),
			);
		} else {
			$info = array(
				'owner'           => 'jetonomy',
				'connect_url'     => self::connect_url(),
				'connect_schemes' => self::schemes(),
			);
		}

		/**
		 * Filter the resolved app-connect bridge for this site.
		 *
		 * Tests use it to simulate the BuddyNext-active path; a site with an
		 * unusual auth topology can point the app at its own door.
		 *
		 * @since 1.9.0
		 *
		 * @param array $info { owner, connect_url, connect_schemes }.
		 */
		return (array) apply_filters( 'jetonomy_app_connect_bridge', $info );
	}

	/**
	 * Transient prefix for one-time bridge tokens.
	 */
	private const TOKEN_PREFIX = 'jt_app_bridge_';

	/**
	 * Bridge-token lifetime: long enough to read the approve screen, short
	 * enough that a leaked URL goes stale fast.
	 */
	private const TOKEN_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Public URL of Jetonomy's own bridge entry point (the standalone door).
	 *
	 * @return string
	 */
	public static function connect_url(): string {
		return \Jetonomy\route_url( 'connect-app' );
	}

	/**
	 * Is this scheme one the bridge may redirect a credential to?
	 *
	 * Shape first (RFC 3986 scheme grammar), then allowlist membership — the
	 * allowlist alone would still let a filter typo admit `javascript`.
	 *
	 * @param string $scheme Candidate scheme.
	 * @return bool
	 */
	public static function allowed_scheme( string $scheme ): bool {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9+.\-]*$/', $scheme ) ) {
			return false;
		}

		return in_array( $scheme, self::schemes(), true );
	}

	/**
	 * Mint a one-time bridge token for a freshly rendered approve screen.
	 *
	 * @return string
	 */
	public static function issue_bridge_token(): string {
		$token = wp_generate_password( 32, false );
		set_transient( self::TOKEN_PREFIX . $token, get_current_user_id(), self::TOKEN_TTL );

		return $token;
	}

	/**
	 * Consume a bridge token: true exactly once per token, and only for the
	 * member it was issued to — a token minted in one member's approve screen
	 * cannot authorise a mint for anybody else.
	 *
	 * @param string $token   Token from the approve screen.
	 * @param int    $user_id Member attempting the mint.
	 * @return bool
	 */
	public static function consume_bridge_token( string $token, int $user_id ): bool {
		if ( '' === $token || 1 !== preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			return false;
		}

		$key   = self::TOKEN_PREFIX . $token;
		$owner = get_transient( $key );
		if ( false === $owner ) {
			return false;
		}

		delete_transient( $key );

		return (int) $owner === $user_id && $user_id > 0;
	}

	/**
	 * Assemble the deep link that returns the credential to the app.
	 *
	 * Query shape matches WP core's authorize-application.php redirect
	 * (site_url, user_login, password) so the app-side parser is one shared
	 * implementation across the whole Wbcom fleet. `state` is echoed back
	 * verbatim when the app supplied one — the app rejects a redirect whose
	 * state it did not generate, which closes forced-login redirects pushed
	 * at it from outside (custom schemes are claimable by any installed app).
	 *
	 * @param string $scheme     Allowlisted scheme.
	 * @param string $user_login Member login.
	 * @param string $password   Freshly minted Application Password.
	 * @param string $state      App-supplied state nonce, '' when absent.
	 * @return string
	 */
	public static function deep_link( string $scheme, string $user_login, string $password, string $state = '' ): string {
		$args = array(
			'site_url'   => home_url(),
			'user_login' => $user_login,
			'password'   => $password,
		);
		if ( '' !== $state ) {
			$args['state'] = $state;
		}

		return $scheme . '://auth?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The `auth` block for GET /jetonomy/v1/app/config.
	 *
	 * Shape is the App Auth standard's, byte-compatible with BuddyNext's, so
	 * ONE app-side client parses every Wbcom product. social_providers is
	 * always present and always empty — Jetonomy has no social system of its
	 * own; on combined sites the app inherits BN's providers by walking BN's
	 * bridge, and the app discovers those from BN, not from us.
	 *
	 * @return array<string, mixed>
	 */
	public static function auth_block(): array {
		$bridge = self::bridge_info();

		return array(
			'social_providers'        => array(),
			'twofactor'               => false,
			'register'                => (bool) get_option( 'users_can_register' ),
			'app_passwords_available' => wp_is_application_passwords_available(),
			// Whether the app's password form can work: the route's own conditions (the app is on, and the site is on
			// https so core issues Application Passwords). Otherwise the app would show a form that only answers 403.
			'password'                => \Jetonomy\app_enabled() && wp_is_application_passwords_available(),
			'connect_url'             => (string) $bridge['connect_url'],
			'connect_schemes'         => (array) $bridge['connect_schemes'],
		);
	}
}
