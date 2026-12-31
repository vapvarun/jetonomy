<?php
/**
 * App Config REST API controller.
 *
 * Serves white-label branding + feature flags for the mobile app so the
 * client can theme its login / splash screens BEFORE a user authenticates,
 * and hide UI for extensions the site hasn't enabled. Public read on purpose
 * (mirrors `/push/vapid-key`): there is nothing sensitive here, and pre-login
 * theming needs it without a session.
 *
 * @package Jetonomy
 * @since   1.6.0
 */

namespace Jetonomy\API;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;

class App_Config_Controller extends Base_Controller {

	/**
	 * The shared app config contract this payload speaks. Adding keys never bumps it;
	 * only moving or removing one does, which tells an older app build to ask for an update.
	 */
	private const CONTRACT_VERSION = 1;

	protected $rest_base = 'app/config';

	/**
	 * Register the public /app/config route.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/app/config',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_config' ),
				// Public: the mobile app reads this before login to theme its
				// splash / sign-in screens. Same posture as /push/vapid-key.
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$this->namespace,
			'/app/counts',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_counts' ),
				'permission_callback' => array( REST_Auth::class, 'member_read' ),
			)
		);
	}

	/**
	 * GET /app/counts: the app's badges in one call, { notifications, messages }.
	 *
	 * `messages` is null when private messaging is not available here; Pro fills it through jetonomy_app_counts.
	 * Refused like every app door while the app is off for this site.
	 */
	public function get_counts(): WP_REST_Response|\WP_Error {
		$user_id = $this->require_auth();
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( ! \Jetonomy\app_enabled() ) {
			return \Jetonomy\app_disabled_error();
		}

		/**
		 * Filter the app's badge counts.
		 *
		 * @since 2.2.2
		 *
		 * @param array<string,int|null> $counts  { notifications: unread notifications, messages: unread conversations, null = no messaging }.
		 * @param int                    $user_id The signed-in member.
		 */
		$counts = (array) apply_filters(
			'jetonomy_app_counts',
			array(
				'notifications' => \Jetonomy\Models\Notification::unread_count( $user_id ),
				'messages'      => null,
			),
			$user_id
		);

		$response = new WP_REST_Response(
			array(
				'notifications' => (int) ( $counts['notifications'] ?? 0 ),
				'messages'      => isset( $counts['messages'] ) ? (int) $counts['messages'] : null,
			),
			200
		);
		$response->header( 'Cache-Control', 'private, no-cache' );
		return $response;
	}

	/**
	 * GET /app/config — branding + feature flags.
	 */
	public function get_config( WP_REST_Request $request ): WP_REST_Response {
		$settings   = (array) get_option( 'jetonomy_settings', array() );
		$pro_active = defined( 'JETONOMY_PRO_VERSION' );
		$branding   = $this->branding( $settings );

		// The name the owner set (Settings > General > Community Title), '' when none: the app then shows the Site
		// Title (site_name), the same rule in every Wbcom app.
		$app_name = \Jetonomy\community_title_setting();

		$features = $this->feature_flags( $settings );

		$data = array(
			'contract_version' => self::CONTRACT_VERSION,
			// Fails open: '' means no floor, so a typo never walls members off behind an update that does not exist.
			'min_app_version'  => $this->min_app_version(),
			'app_name'         => $app_name,
			'space_label'      => array(
				// Back-compat: the app read space_label before the other nouns
				// became renamable. Kept so older app builds keep working.
				'singular' => \Jetonomy\space_label(),
				'plural'   => \Jetonomy\space_label( true ),
			),
			// Every renamable product noun (Settings -> Terminology) so the app
			// renders the same labels as web, not hardcoded English nouns.
			'labels'           => $this->noun_labels(),
			'accent_color'     => $branding['accent_color'],
			'logo_url'         => $branding['logo_url'],
			'login_bg_url'     => $branding['login_bg_url'],
			// Pre-login EULA screen (Apple Guideline 1.2). Always a string
			// ('' = not configured) so the app can do a simple truthiness check.
			'terms_url'        => $this->terms_url( $settings ),
			'privacy_url'      => $this->privacy_url( $settings ),
			'support_url'      => \Jetonomy\absolute_url( (string) ( $settings['support_url'] ?? '' ) ) ?? '',
			// Dark mode follows the device/OS theme in the app — phantom dark_mode_default removed (no admin producer).
			'pro_active'       => $pro_active,
			// Pro-only gate: \Jetonomy\app_enabled(), the same answer every
			// credential door reads. When false the app refuses to sign in and
			// the doors refuse too. Fail closed.
			'app_enabled'      => \Jetonomy\app_enabled(),
			'features'         => $features,
			// The report dialog's reasons and note limit, from the same list web uses.
			'flag_reasons'     => array_map(
				static fn ( string $value, string $label ): array => array(
					'value' => $value,
					'label' => $label,
				),
				array_keys( \Jetonomy\Models\Flag::reason_labels() ),
				array_values( \Jetonomy\Models\Flag::reason_labels() )
			),
			// The attachments{} object is ALWAYS present so the app has one
			// consistent shape whether or not the feature is active. Free ships
			// the defaults with enabled reflecting the flag; the Pro attachments
			// extension overrides the limits (and enabled) via the
			// jetonomy_app_config filter when it is active and licensed.
			'attachments'      => array(
				'enabled'        => $features['attachments'],
				'max_files'      => 5,
				'max_size_bytes' => 10 * 1024 * 1024,
				'allowed_types'  => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'txt', 'csv' ),
			),
			// How the app signs a member in on THIS site (Wbcom App Auth
			// standard, docs/standards/app-auth.md). Additive — an older
			// plugin simply has no `auth` key, which the app reads as "use
			// the legacy wp-admin authorize flow". One door per site: on the
			// ~60% of sites also running BuddyNext, connect_url is BN's
			// bridge, so the app inherits the site's real login (social,
			// two-factor) with zero app-side logic.
			'auth'             => \Jetonomy\Integrations\App_Connect::auth_block(),
			// The shared app contract blocks (same shape every Wbcom plugin sends). The flat keys above stay for
			// app builds that read them.
			'time'             => $this->time(),
			'branding'         => array(
				'app_name'             => $app_name,
				'site_name'            => \Jetonomy\plain_text( (string) get_bloginfo( 'name' ) ),
				'accent_color'         => $branding['accent_color'],
				'logo_url'             => $branding['logo_url'],
				'login_bg_url'         => $branding['login_bg_url'],
				// The site's own marks for the app header and sign-in, the same three fields every Wbcom app reads.
				'site_icon_url'        => (string) get_site_icon_url( 512 ),
				'logo_light_url'       => $branding['logo_light_url'],
				'logo_dark_url'        => $branding['logo_dark_url'],
				// The app follows the device theme; the site has no default scheme setting.
				'color_scheme_default' => 'auto',
			),
			'legal'            => array(
				'privacy_url'    => $this->privacy_url( $settings ),
				'terms_url'      => $this->terms_url( $settings ),
				// The terms members agree to in the app (the kit login's "I agree"): the site's Terms of Service setting.
				'eula_url'       => $this->terms_url( $settings ),
				// No setting produces this yet: '' is an honest "not set", never an invented URL.
				'guidelines_url' => '',
				// The app's "Report abuse" row; '' hides it. Never the admin's address: this payload is public.
				'abuse_contact'  => sanitize_email( (string) ( $settings['abuse_contact_email'] ?? '' ) ),
			),
			'links'            => $this->links(),
			// "Delete my account" (Account Deletion Standard): the site's words for the delete screen. The member's own
			// pending date and Cancel come from GET /account/delete, never from this shared, cached payload.
			'account_deletion' => array(
				'notice' => \Jetonomy\Privacy::wait_notice( 0 ),
			),
		);

		/**
		 * Filter the mobile app config payload. Lets Pro / site owners override
		 * branding (e.g. inject a white-label logo) or force-flag a feature.
		 *
		 * @since 1.6.0
		 * @param array           $data    Assembled config payload.
		 * @param WP_REST_Request $request The config request.
		 */
		$data = apply_filters( 'jetonomy_app_config', $data, $request );

		// The config never says the app is on when the doors would refuse it.
		$data['app_enabled'] = ! empty( $data['app_enabled'] ) && \Jetonomy\app_enabled();

		$data['config_version'] = self::config_version( $data );

		$response = new WP_REST_Response( $data, 200 );
		// Client-tier caching only: the payload is public,
		// shared, and read once per app launch PRE-LOGIN — a client cache
		// hit removes a full WP bootstrap, where a server-side cache would
		// save three autoloaded option reads. No server cache on top
		// (ownership map: one tier per datum).
		$response->header( 'Cache-Control', 'public, max-age=300' );
		return $this->etag_response( $request, $response, $data['config_version'] );
	}

	/**
	 * A hash of the final payload, so the app can tell when anything an owner changed reaches it.
	 *
	 * Taken after the jetonomy_app_config filter, so Pro and site-owner changes count too. The server clock and
	 * the hash itself are left out, or it would change on every request.
	 *
	 * @param array $data The filtered config payload.
	 * @return string
	 */
	public static function config_version( array $data ): string {
		unset( $data['config_version'] );
		if ( isset( $data['time'] ) && is_array( $data['time'] ) ) {
			unset( $data['time']['server_utc'] );
		}
		return md5( (string) wp_json_encode( $data ) );
	}

	/**
	 * Lowest app version this site supports, '' for none.
	 *
	 * @return string
	 */
	private function min_app_version(): string {
		/**
		 * Filter the lowest app version this site supports. An older app build asks the member to update.
		 *
		 * @since 2.2.2
		 *
		 * @param string $version Semantic version such as '1.2.0', or '' for no floor.
		 */
		return (string) apply_filters( 'jetonomy_min_app_version', '' );
	}

	/**
	 * The site's clock: the owner's timezone and the server's current UTC instant.
	 *
	 * @return array{site_timezone:string,gmt_offset:float,server_utc:string}
	 */
	private function time(): array {
		return array(
			'site_timezone' => (string) get_option( 'timezone_string', '' ),
			'gmt_offset'    => (float) get_option( 'gmt_offset', 0 ),
			'server_utc'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * Website pages the app hands a member off to. The app never builds these: the base slug and the
	 * account pages are the site's to decide.
	 *
	 * Read through core's own URL functions, so a plugin that moves the site's account, lost-password or
	 * registration page (BuddyNext, BuddyPress, a membership plugin) is followed with no extra code. The same
	 * for every visitor, because this payload is public and cached.
	 *
	 * @return array{moderation:string,account:string,lost_password:string,register:string}
	 */
	private function links(): array {
		return array(
			'moderation'    => \Jetonomy\route_url( 'moderation' ),
			// Password and two-factor live on the site's profile page. Asked for user 0: get_edit_profile_url() would
			// use the signed-in member, and a host's per-member URL must never sit in this shared, cached response.
			'account'       => (string) apply_filters( 'edit_profile_url', admin_url( 'profile.php' ), 0, 'admin' ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			'lost_password' => (string) wp_lostpassword_url(),
			'register'      => get_option( 'users_can_register' ) ? (string) wp_registration_url() : '',
		);
	}

	/**
	 * Resolve branding from the free Appearance settings (accent + logo).
	 *
	 * Pro white-label carries only the community name, footer text and the
	 * wp-admin menu label/icon; it has no logo, accent or login background keys.
	 * `login_bg_url` stays in the payload, empty, so the app contract holds.
	 *
	 * The app's light logo is the owner's own Jetonomy logo when set, with no dark logo so dark mode shows
	 * the same tile; otherwise the theme's Custom Logo and the theme's dark logo.
	 *
	 * @param array $settings The `jetonomy_settings` option.
	 * @return array{accent_color:string,logo_url:string,login_bg_url:string,logo_light_url:string,logo_dark_url:string}
	 */
	private function branding( array $settings ): array {
		$accent   = \Jetonomy\Settings::accent_color( $settings );
		$own_logo = \Jetonomy\absolute_url( (string) ( $settings['logo_url'] ?? '' ) ) ?? '';
		$logo     = $own_logo;
		$login_bg = '';

		if ( '' === $logo ) {
			// No Jetonomy logo: use the WordPress Site Icon (Customizer > Site
			// Identity), the square mark the app shows beside the community name.
			$logo = (string) get_site_icon_url( 192 );
		}

		return array(
			'accent_color'   => $accent,
			'logo_url'       => $logo,
			'login_bg_url'   => $login_bg,
			'logo_light_url' => '' !== $own_logo ? $own_logo : (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' ),
			'logo_dark_url'  => '' !== $own_logo ? '' : $this->dark_logo_url(),
		);
	}

	/**
	 * The active theme's dark-mode logo, for the app's dark scheme.
	 *
	 * Reign keeps `reign_dark_mode_logo` (an attachment id or a URL); BuddyX and BuddyX Pro keep
	 * `dark_mode_logo` (a URL). Theme mods belong to the active theme, so only its key holds a value.
	 *
	 * @return string Absolute URL, or '' when the theme has none.
	 */
	private function dark_logo_url(): string {
		$logo = get_theme_mod( 'reign_dark_mode_logo' ) ?: get_theme_mod( 'dark_mode_logo' );
		$url  = is_numeric( $logo ) ? (string) wp_get_attachment_image_url( (int) $logo, 'full' ) : (string) $logo;

		/**
		 * Filter the dark-mode logo the app shows, so a theme Jetonomy does not know can supply its own.
		 *
		 * @since 2.2.3
		 * @param string $url Dark logo URL, or ''.
		 */
		return esc_url_raw( (string) apply_filters( 'jetonomy_app_dark_logo_url', $url ) );
	}

	/**
	 * Terms of Service URL (Settings → General → Community Setup). No core WP
	 * fallback exists for this, so an unconfigured site returns ''.
	 *
	 * @param array $settings The `jetonomy_settings` option.
	 * @return string Always a string; '' means not configured.
	 */
	private function terms_url( array $settings ): string {
		return \Jetonomy\absolute_url( (string) ( $settings['terms_url'] ?? '' ) ) ?? '';
	}

	/**
	 * Every renamable product noun as { noun: { singular, plural } }, resolved
	 * through the one label resolver so the app agrees with web and CLI.
	 *
	 * @return array<string, array{singular:string, plural:string}>
	 */
	private function noun_labels(): array {
		$labels = array();
		foreach ( array_keys( \Jetonomy\label_defaults() ) as $noun ) {
			$labels[ $noun ] = array(
				'singular' => \Jetonomy\jetonomy_label( $noun ),
				'plural'   => \Jetonomy\jetonomy_label( $noun, true ),
			);
		}
		return $labels;
	}

	/**
	 * Privacy Policy URL (Settings → General → Community Setup), falling back
	 * to WordPress' own Privacy Policy page — most sites already set that, so
	 * this avoids making them re-enter the same URL for the app.
	 *
	 * @param array $settings The `jetonomy_settings` option.
	 * @return string Always a string; '' means not configured.
	 */
	private function privacy_url( array $settings ): string {
		$url = \Jetonomy\absolute_url( (string) ( $settings['privacy_url'] ?? '' ) ) ?? '';
		if ( '' === $url ) {
			$url = (string) get_privacy_policy_url();
		}
		return esc_url_raw( $url );
	}

	/**
	 * Map the enabled Pro extension IDs, plus free-only capabilities, to the
	 * app's feature flag block.
	 *
	 * Native push ships inside the web-push extension, so `native_push` gates
	 * on the same `web-push` ID as `web_push`. `anonymous-posting` and
	 * `attachments` are ordinary Pro extension IDs read the same way. `blocking`
	 * is a FREE capability (not a Pro extension) with no admin toggle, so it's
	 * hardcoded true rather than derived from the extensions option.
	 *
	 * @param array $settings The `jetonomy_settings` option (reserved for a
	 *                        future free-side feature toggle; unused today —
	 *                        every current flag derives from the extensions
	 *                        option or is a hardcoded free capability).
	 * @return array<string,bool>
	 */
	private function feature_flags( array $settings ): array { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedFunctionParameter
		$ext = \Jetonomy\enabled_extensions();
		$has = static function ( string $id ) use ( $ext ): bool {
			return in_array( $id, $ext, true );
		};

		return array(
			'messaging'     => $has( 'private-messaging' ),
			'reactions'     => $has( 'reactions' ),
			'polls'         => $has( 'polls' ),
			'badges'        => $has( 'custom-badges' ),
			'custom_fields' => $has( 'custom-fields' ),
			'web_push'      => $has( 'web-push' ),
			'native_push'   => $has( 'web-push' ),
			'anonymous'     => $has( 'anonymous-posting' ),
			'attachments'   => $has( 'attachments' ),
			// Free user-blocking feature (BlockedUser model + /users/me/blocks
			// routes), always available in 1.7.1+. No admin toggle exists.
			'blocking'      => true,
		);
	}
}
