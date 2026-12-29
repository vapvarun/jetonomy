<?php
/**
 * The one writer for the jetonomy_settings option.
 *
 * The admin form, POST /jetonomy/v1/admin/settings and `wp jetonomy config set`
 * all clean values through sanitize(), so a value the form refuses is refused
 * everywhere. The role capability mapping is not here: it is role
 * administration, lives in its own option and stays on the admin form.
 *
 * @package Jetonomy
 * @since   2.1.0
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Settings schema, sanitizer and writer.
 *
 * @since 2.1.0
 */
class Settings {

	public const OPTION = 'jetonomy_settings';

	/** Most keys one REST or CLI write may carry. */
	public const MAX_KEYS = 50;

	/** What a secret reads as over REST. Sending it back keeps the stored secret. */
	public const MASK = '********';

	/**
	 * The accent a community uses until its owner picks one.
	 */
	public const DEFAULT_ACCENT = '#0073aa';

	/**
	 * The accent colour in effect: the saved one when it is a valid hex colour, otherwise the default.
	 *
	 * An empty or invalid stored value (a blank Appearance field used to be saved as an empty string) must never reach
	 * a reader: an empty `background:` in an email or the app's branding renders white on white. Every reader of the
	 * accent goes through here.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string,mixed>|null $settings The jetonomy_settings option, or null to read it.
	 * @return string Hex colour.
	 */
	public static function accent_color( ?array $settings = null ): string {
		$settings ??= (array) get_option( self::OPTION, array() );
		return sanitize_hex_color( (string) ( $settings['accent_color'] ?? '' ) ) ?: self::DEFAULT_ACCENT;
	}

	/** Above this serialized size the option is not autoloaded (core's own threshold, 150 KB). */
	private const AUTOLOAD_MAX_BYTES = 150000;

	/** How long a write waits for another one to finish before answering 503. */
	private const LOCK_WAIT_MS = 5000;

	/**
	 * The community sidebar widgets, in their default order (since 2.1.0).
	 * The ids double as the `jetonomy_show_sidebar_{id}` hook suffixes.
	 */
	public const SIDEBAR_WIDGETS = array( 'trending', 'top_members', 'popular_tags' );

	/**
	 * Notices the last sanitize() raised (a refused address, for example).
	 *
	 * @var array<int, array{code: string, message: string}>
	 */
	private static array $notices = array();

	/**
	 * Who is writing: 'rest' or 'cli' while write() runs, '' for the admin form.
	 *
	 * @var string
	 */
	private static string $source = '';

	/**
	 * While write() runs: the touched sections as they were, cleaned. announce()
	 * compares against this instead of the raw stored option.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $baseline = null;

	/**
	 * True while a dry run cleans values: sanitize() then changes nothing but its answer.
	 *
	 * @var bool
	 */
	private static bool $dry_run = false;

	/**
	 * The sanitizer runs a section only when that section's marker key is in
	 * the input, the way each settings tab posts its own fields. write() fills
	 * a touched section from the stored values so a one-key change never resets
	 * its neighbours.
	 *
	 * @return array<string, string> Section => marker key.
	 */
	private static function sections(): array {
		return array(
			'general'     => 'base_slug',
			'trust'       => 'trust_thresholds',
			'member_name' => 'member_name_display',
			'rate_limits' => 'rate_limits',
			'reputation'  => 'reputation_points',
			'email'       => 'email_from_name',
			'appearance'  => 'accent_color',
			'antispam'    => 'captcha_provider',
			'seo'         => 'seo_post_title',
		);
	}

	/**
	 * Every key a REST or CLI write may set, with its JSON schema and section.
	 *
	 * @since 2.1.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		// Every string has a length cap (text 1,000, addresses 2,048, CSS 64 KB)
		// and every number the range its sanitizer allows, so a request cannot
		// store megabytes or a value no screen shows.
		$s     = static fn( string $section, string $type, array $extra = array() ): array => array_merge(
			array(
				'type'    => $type,
				'section' => $section,
			),
			'string' === $type ? array( 'maxLength' => 1000 ) : array(),
			$extra
		);
		$url   = array( 'maxLength' => 2048 );
		$int   = static fn( int $min, int $max ): array => array(
			'minimum' => $min,
			'maximum' => $max,
		);
		$texts = array(
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'maxItems' => 50,
		);
		$roles = function_exists( 'wp_roles' )
			? array_merge( $texts, array( 'items' => array_merge( $texts['items'], array( 'enum' => array_keys( wp_roles()->get_names() ) ) ) ) )
			: $texts;
		$count = array(
			'type'    => 'integer',
			'minimum' => 0,
			'maximum' => 1000000,
		);

		$schema = array(
			'base_slug'                     => $s( 'general', 'string' ),
			'community_title'               => $s( 'general', 'string' ),
			'terms_url'                     => $s( 'general', 'string', $url ),
			'privacy_url'                   => $s( 'general', 'string', $url ),
			'support_url'                   => $s( 'general', 'string', $url ),
			'abuse_contact_email'           => $s( 'general', 'string' ),
			'posts_per_page'                => $s( 'general', 'integer', $int( 1, 100 ) ),
			'activity_log_retention_days'   => $s( 'general', 'integer', $int( 1, 3650 ) + array( 'confirm' => true ) ), // Lower prunes older activity.
			'replies_per_page'              => $s( 'general', 'integer', $int( 1, 100 ) ),
			'default_space_type'            => $s( 'general', 'string', array( 'enum' => \Jetonomy\Models\Space::valid_types() ) ),
			'guest_read'                    => $s( 'general', 'boolean' ),
			'front_page'                    => $s( 'general', 'boolean' ),
			'guest_private_teasers'         => $s( 'general', 'boolean' ),
			// A role that does not exist is refused, not dropped: dropping it emptied the list and took the right from everyone.
			'frontend_space_creation_roles' => $s( 'general', 'array', $roles ),
			'require_email_verification'    => $s( 'general', 'boolean' ),
			'allow_space_admin_purge'       => $s( 'general', 'boolean', array( 'confirm' => true ) ),
			'remove_data_on_uninstall'      => $s( 'general', 'boolean', array( 'confirm' => true ) ),
			'erase_content_on_delete'       => $s( 'general', 'boolean', array( 'confirm' => true ) ),
			'trust_thresholds'              => $s(
				'trust',
				'object',
				array(
					'additionalProperties' => array(
						'type'                 => 'object',
						'additionalProperties' => $count,
					),
				)
			),
			'trust_level_names'             => $s( 'trust', 'array', $texts ),
			'moderators_can_ban'            => $s( 'trust', 'boolean' ),
			'member_name_display'           => $s( 'member_name', 'string', array( 'enum' => array( 'display_name', 'handle', 'both' ) ) ),
			'rate_limits'                   => $s(
				'rate_limits',
				'object',
				array(
					// The three limits the screen offers; any other name is refused.
					'properties'           => array_fill_keys( array( 'posts', 'replies', 'votes' ), array_merge( $count, array( 'maximum' => 100000 ) ) ),
					'additionalProperties' => false,
				)
			),
			'reputation_points'             => $s(
				'reputation',
				'object',
				array(
					'additionalProperties' => array(
						'type'      => array( 'integer', 'string' ),
						'minimum'   => -10000,
						'maximum'   => 10000,
						'maxLength' => 6,
						// A string is only "" (back to the default) or digits: "false",
						// "abc" or "5abc" used to store 0 or 5 with no notice.
						'pattern'   => '^(-?[0-9]+)?$',
					),
				)
			),
			'email_from_name'               => $s( 'email', 'string' ),
			'email_from_email'              => $s( 'email', 'string' ),
			'email_logo_url'                => $s( 'email', 'string', $url ),
			'email_footer_text'             => $s( 'email', 'string', array( 'maxLength' => 2000 ) ),
			'verification_reminder_hours'   => $s( 'email', 'integer', $int( 0, 168 ) ),
			'notification_defaults'         => $s(
				'email',
				'object',
				array(
					'additionalProperties' => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'boolean' ),
					),
				)
			),
			'accent_color'                  => $s( 'appearance', 'string', array( 'pattern' => '^#([0-9a-fA-F]{3}){1,2}$' ) ),
			'logo_url'                      => $s( 'appearance', 'string', $url ),
			'text_color'                    => $s( 'appearance', 'string', array( 'pattern' => '^(#([0-9a-fA-F]{3}){1,2})?$' ) ),
			'bg_color'                      => $s( 'appearance', 'string', array( 'pattern' => '^(#([0-9a-fA-F]{3}){1,2})?$' ) ),
			'bg_subtle_color'               => $s( 'appearance', 'string', array( 'pattern' => '^(#([0-9a-fA-F]{3}){1,2})?$' ) ),
			'border_color'                  => $s( 'appearance', 'string', array( 'pattern' => '^(#([0-9a-fA-F]{3}){1,2})?$' ) ),
			'layout_density'                => $s( 'appearance', 'string', array( 'enum' => array( 'compact', 'comfortable', 'spacious' ) ) ),
			'subcategory_layout'            => $s( 'appearance', 'string', array( 'enum' => array( 'compact', 'cards' ) ) ),
			'custom_css'                    => $s( 'appearance', 'string', array( 'maxLength' => 65535 ) ),
			'container_width'               => $s( 'appearance', 'string', array( 'enum' => array( 'theme', 'full', 'custom' ) ) ),
			'container_width_custom'        => $s( 'appearance', 'integer', $int( 600, 2400 ) ),
			'padding_preset'                => $s( 'appearance', 'string', array( 'enum' => array( 'theme', 'none', 'comfortable' ) ) ),
			'sidebar_widgets'               => $s(
				'appearance',
				'array',
				array(
					'minItems' => 1,
					'maxItems' => 20,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'id'      => array(
								'type'     => 'string',
								'enum'     => self::SIDEBAR_WIDGETS,
								'required' => true,
							),
							'enabled' => array( 'type' => 'boolean' ),
						),
					),
				)
			),
			'captcha_provider'              => $s(
				'antispam',
				'string',
				array(
					'enum'    => array( 'none', 'recaptcha_v3', 'turnstile' ),
					'confirm' => true,
				)
			),
			'captcha_site_key'              => $s( 'antispam', 'string', array( 'confirm' => true ) ),
			'captcha_secret_key'            => $s( 'antispam', 'string', array( 'secret' => true ) ),
			'captcha_score_threshold'       => $s(
				'antispam',
				'number',
				array(
					'minimum' => 0.1,
					'maximum' => 0.9,
				)
			),
			'seo_post_title'                => $s( 'seo', 'string' ),
			'seo_space_title'               => $s( 'seo', 'string' ),
			'seo_schema'                    => $s( 'seo', 'boolean' ),
			'seo_sitemap'                   => $s( 'seo', 'boolean' ),
			'seo_noindex_profiles'          => $s( 'seo', 'boolean' ),
			'seo_noindex_search'            => $s( 'seo', 'boolean' ),
			'seo_twitter_handle'            => $s( 'seo', 'string' ),
			'seo_default_og_image'          => $s( 'seo', 'string', $url ),
			'fb_app_id'                     => $s(
				'seo',
				'string',
				array(
					'pattern' => '^[0-9]*$', // Digits only, as the form keeps it; anything else used to save as empty.
					'confirm' => true,
				)
			),
			'fb_app_secret'                 => $s( 'seo', 'string', array( 'secret' => true ) ),
		);
		foreach ( array_keys( label_defaults() ) as $noun ) {
			$schema[ $noun . '_label_singular' ] = $s( 'general', 'string' );
			$schema[ $noun . '_label_plural' ]   = $s( 'general', 'string' );
		}

		/**
		 * Filters the settings a REST or CLI write may set.
		 *
		 * Add a key here only together with the sanitizer branch that cleans it;
		 * a key with no branch is accepted and then silently not saved.
		 *
		 * @since 2.1.0
		 *
		 * @param array<string, array<string, mixed>> $schema Key => JSON schema plus `section` and optional `secret`.
		 */
		return (array) apply_filters( 'jetonomy_settings_schema', $schema );
	}

	/**
	 * The settings in effect for the keys in the schema, secrets masked: a key
	 * the site never saved reads as the default it actually uses, never null, so
	 * a GET body can be posted back.
	 *
	 * @since 2.1.0
	 *
	 * @param string[]|null $keys Only these keys; null for every key.
	 * @return array<string, mixed>
	 */
	public static function read( ?array $keys = null ): array {
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$out      = array();
		$defaults = null;
		foreach ( self::schema() as $key => $def ) {
			if ( null !== $keys && ! in_array( $key, $keys, true ) ) {
				continue;
			}
			if ( ! isset( $stored[ $key ] ) ) {
				$defaults ??= self::defaults();
			}
			// A capability-gated box the sanitizer skipped for this user is still off by default.
			$value = $stored[ $key ] ?? $defaults[ $key ] ?? ( 'boolean' === $def['type'] ? false : null );
			if ( ! empty( $def['secret'] ) ) {
				$value = ( null === $value || '' === $value ) ? '' : self::MASK;
			}
			// A blank accent saved before this was normalised reads as the default, so a GET body can be posted back.
			if ( 'accent_color' === $key ) {
				$value = self::accent_color( $stored );
			}
			// Stored reputation points are only the overrides; answer the points each action really gives.
			if ( 'reputation_points' === $key ) {
				$value = array_merge( \Jetonomy\Trust\Reputation::action_points_defaults(), is_array( $value ) ? $value : array() );
			}
			// Every notification type the site uses, a type registered after the option was saved included (web on,
			// email per the notifier), so posting this body back changes nothing (QA J32).
			if ( 'notification_defaults' === $key ) {
				$value = self::effective( array( 'notification_defaults' => $value ) )['notification_defaults'];
			}
			// A map stays a JSON object even when empty or keyed 0..n, never [].
			if ( 'object' === $def['type'] && is_array( $value ) ) {
				$value = (object) $value;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Validate, clean and save a partial change. The REST route and the CLI use this.
	 *
	 * @since 2.1.0
	 *
	 * @param array<string, mixed> $patch   Key => new value.
	 * @param string               $source  'rest', 'cli' or 'ability', passed to jetonomy_settings_updated.
	 * @param bool                 $dry_run Validate and clean as a save would, and report, but store nothing.
	 * @return array{settings: array<string, mixed>, previous: array<string, mixed>, notices: array<int, array{code: string, message: string}>}|\WP_Error
	 */
	public static function write( array $patch, string $source, bool $dry_run = false ) {
		if ( ! $patch ) {
			return new \WP_Error( 'jetonomy_settings_empty', __( 'Send at least one setting.', 'jetonomy' ), array( 'status' => 400 ) );
		}
		if ( count( $patch ) > self::MAX_KEYS ) {
			/* translators: %d: the most settings one request may change. */
			return new \WP_Error( 'jetonomy_settings_too_many', sprintf( __( 'Change at most %d settings in one request.', 'jetonomy' ), self::MAX_KEYS ), array( 'status' => 400 ) );
		}

		$schema = self::schema();
		$sent   = array_keys( $patch );
		foreach ( $patch as $key => $value ) {
			if ( ! isset( $schema[ $key ] ) ) {
				return new \WP_Error(
					'jetonomy_unknown_setting',
					/* translators: %s: setting key. */
					sprintf( __( '%s is not a setting that can be changed here.', 'jetonomy' ), (string) $key ),
					array(
						'status' => 400,
						'key'    => (string) $key,
					)
				);
			}
			// A client that read the masked secret and sent it back is not changing it.
			if ( ! empty( $schema[ $key ]['secret'] ) && self::MASK === $value ) {
				unset( $patch[ $key ] );
				continue;
			}
			// Anything else made only of asterisks is a mangled mask, not a secret.
			if ( ! empty( $schema[ $key ]['secret'] ) && is_string( $value ) && '' !== $value && '' === trim( $value, '*' ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					/* translators: 1: setting key, 2: the mask. */
					sprintf( __( '%1$s: send the real secret, or exactly %2$s to keep the stored one.', 'jetonomy' ), (string) $key, self::MASK ),
					array(
						'status' => 400,
						'key'    => (string) $key,
					)
				);
			}
			// A list keyed by id (sidebar_widgets) names each entry once: a second
			// copy would be dropped in silence by the sanitizer.
			if ( is_array( $value ) && isset( $schema[ $key ]['items']['properties']['id'] ) ) {
				$ids = array_map( static fn( $row ): string => is_array( $row ) ? (string) ( $row['id'] ?? '' ) : '', $value );
				if ( count( $ids ) !== count( array_unique( $ids ) ) ) {
					return new \WP_Error(
						'rest_invalid_param',
						/* translators: %s: setting key. */
						sprintf( __( '%s lists the same id more than once.', 'jetonomy' ), (string) $key ),
						array(
							'status' => 400,
							'key'    => (string) $key,
						)
					);
				}
			}
			// Core prints a range with %d, so 0.1 to 0.9 read "between 0 and 0".
			if ( 'number' === ( $schema[ $key ]['type'] ?? '' ) && is_numeric( $value ) && isset( $schema[ $key ]['minimum'], $schema[ $key ]['maximum'] )
				&& ( (float) $value < $schema[ $key ]['minimum'] || (float) $value > $schema[ $key ]['maximum'] ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					/* translators: 1: setting key, 2: lowest allowed value, 3: highest allowed value. */
					sprintf( __( '%1$s must be between %2$s and %3$s.', 'jetonomy' ), (string) $key, number_format_i18n( $schema[ $key ]['minimum'], 1 ), number_format_i18n( $schema[ $key ]['maximum'], 1 ) ),
					array(
						'status' => 400,
						'key'    => (string) $key,
					)
				);
			}
			$rule  = array_diff_key( $schema[ $key ], array_flip( array( 'section', 'secret', 'confirm' ) ) );
			$valid = rest_validate_value_from_schema( $value, $rule, (string) $key );
			if ( is_wp_error( $valid ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					$valid->get_error_message(),
					array(
						'status' => 400,
						'key'    => (string) $key,
					)
				);
			}
			// The schema accepts "false" as a boolean, but sanitize() reads the form's
			// checkbox rule (present = on), so the string "false" stored true. Hand it
			// the typed value, nested booleans included; text stays raw for sanitize().
			if ( 'string' !== ( $rule['type'] ?? '' ) ) {
				$patch[ $key ] = rest_sanitize_value_from_schema( $value, $rule, (string) $key );
			}
		}

		// One writer at a time: two requests that each read the option and save
		// their change would otherwise drop each other's keys.
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		$waited = 0;
		while ( ! \WP_Upgrader::create_lock( self::OPTION, 10 ) ) {
			if ( $waited >= self::LOCK_WAIT_MS ) {
				return new \WP_Error( 'jetonomy_settings_busy', __( 'Another settings change is being saved. Try again in a moment.', 'jetonomy' ), array( 'status' => 503 ) );
			}
			usleep( 100000 );
			$waited += 100;
		}
		try {
			return self::write_locked( $patch, $source, $schema, $sent, $dry_run );
		} finally {
			\WP_Upgrader::release_lock( self::OPTION );
		}
	}

	/**
	 * The read-modify-write of write(), run while holding the settings lock.
	 *
	 * @param array<string, mixed>                $patch  Validated key => new value.
	 * @param string                              $source 'rest' or 'cli'.
	 * @param array<string, array<string, mixed>> $schema Settings::schema().
	 * @param string[]                            $sent   Keys the caller sent.
	 * @param bool                                $dry_run Store nothing; answer what a save would store.
	 * @return array{settings: array<string, mixed>, previous: array<string, mixed>, notices: array<int, array{code: string, message: string}>}
	 */
	/**
	 * The patch laid over what is stored. A map setting sent in part keeps its other entries: the sanitizer reads a
	 * missing notification type as unticked, so a shallow replace switched every other type off.
	 *
	 * @param array<string, mixed>                $input  Stored values of the touched sections.
	 * @param array<string, mixed>                $patch  Key => value sent.
	 * @param array<string, array<string, mixed>> $schema Settings schema.
	 * @return array<string, mixed>
	 */
	private static function merge_patch( array $input, array $patch, array $schema ): array {
		foreach ( $patch as $key => $value ) {
			$input[ $key ] = 'object' === ( $schema[ $key ]['type'] ?? '' ) && is_array( $value ) && is_array( $input[ $key ] ?? null )
				? array_replace_recursive( $input[ $key ], $value )
				: $value;
		}
		return $input;
	}

	private static function write_locked( array $patch, string $source, array $schema, array $sent, bool $dry_run = false ): array {
		// Read what the last writer saved, not this request's cached copy.
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$previous = self::read( $sent );
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$sections = self::sections();
		$touched  = array_unique( array_map( static fn( string $k ): string => (string) $schema[ $k ]['section'], array_keys( $patch ) ) );
		$current  = self::effective( $stored );
		$input    = array();
		foreach ( $touched as $section ) {
			foreach ( $schema as $key => $def ) {
				if ( $section === $def['section'] && array_key_exists( $key, $current ) ) {
					$input[ $key ] = $current[ $key ];
				}
			}
			$marker = $sections[ $section ] ?? '';
			if ( '' !== $marker && ! isset( $input[ $marker ] ) ) {
				$input[ $marker ] = self::marker_default( $marker );
			}
		}

		// What the touched sections hold today once cleaned, so the announcement
		// names only keys whose value really changed (a first write also stores
		// the section's defaults, which is not a change).
		self::$dry_run  = $dry_run;
		self::$notices  = array();
		self::$baseline = self::sanitize( $input );
		self::$notices  = array();
		$clean          = self::sanitize( self::merge_patch( $input, $patch, $schema ) );
		self::$dry_run  = false;

		// A sent value the sanitizer refused (it kept the old one) is reported,
		// never answered as saved: a level that does not exist, a setting only an
		// administrator may change, an address that is not http(s).
		$refused = 0;
		foreach ( $patch as $key => $value ) {
			$want = rest_sanitize_value_from_schema( $value, array_diff_key( $schema[ $key ], array_flip( array( 'section', 'secret', 'confirm' ) ) ), (string) $key );
			$want = is_string( $want ) ? trim( $want ) : $want; // Spaces around a value are not a change the sanitizer refused.
			$was  = self::$baseline[ $key ] ?? null;
			if ( ( $clean[ $key ] ?? null ) == $was && $want != $was // phpcs:ignore Universal.Operators.StrictComparisons -- "1" and true are the same setting.
			) {
				++$refused;
				if ( self::noticed( 'jetonomy_invalid_' . $key ) ) {
					continue; // The sanitizer already said why.
				}
				self::notice(
					'jetonomy_setting_not_stored',
					/* translators: %s: setting key. */
					sprintf( __( '%s was not changed: the value was refused, or changing it needs an administrator.', 'jetonomy' ), (string) $key )
				);
			}
		}
		$notices = self::$notices;

		if ( $dry_run ) {
			self::$baseline = null;
			$would          = array();
			foreach ( $sent as $key ) {
				$value         = $clean[ $key ] ?? $previous[ $key ] ?? null;
				$would[ $key ] = ! empty( $schema[ $key ]['secret'] ) && '' !== (string) $value ? self::MASK : $value;
			}
			return array(
				'settings' => $would,
				'previous' => $previous,
				'notices'  => $notices,
			);
		}

		self::$source = $source;
		if ( $refused < count( $patch ) ) { // Nothing to save when every sent value was refused.
			update_option( self::OPTION, $clean );
		}
		self::$source   = '';
		self::$baseline = null;

		return array(
			'settings' => self::read( $sent ),
			'previous' => $previous,
			'notices'  => $notices,
		);
	}

	/**
	 * The stored settings plus the defaults the settings screen shows for keys
	 * never saved, so a partial write starts from what the owner sees. Only keys
	 * whose "absent" reading differs from the sanitizer's are listed: checkboxes
	 * that default on (absent input means off to the sanitizer).
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function effective( array $stored ): array {
		foreach ( array( 'seo_schema', 'seo_sitemap', 'seo_noindex_profiles', 'seo_noindex_search' ) as $key ) {
			$stored[ $key ] = $stored[ $key ] ?? true;
		}
		$notif = is_array( $stored['notification_defaults'] ?? null ) ? $stored['notification_defaults'] : array();
		foreach ( array_keys( array_filter( \Jetonomy\Admin\Admin::email_types(), static fn( array $t ): bool => $t['toggle'] ) ) as $type ) {
			if ( ! is_array( $notif[ $type ] ?? null ) ) {
				// Same reading as the Notification Defaults table: web on, email per the notifier.
				$notif[ $type ] = array(
					'web'   => true,
					'email' => \Jetonomy\Notifications\Notifier::default_email( $type, $notif ),
				);
			}
		}
		$stored['notification_defaults'] = $notif;
		return $stored;
	}

	/**
	 * What every section stores when the site never saved it: the sanitizer run
	 * on each section's marker alone, plus the keys that default on.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		$input = self::effective( array() );
		foreach ( self::sections() as $marker ) {
			$input[ $marker ] = self::marker_default( $marker );
		}
		$notices       = self::$notices;
		$clean         = self::sanitize( $input );
		self::$notices = $notices;
		return $clean;
	}

	/**
	 * Clean a sidebar widget list: known ids only, each once, in the given
	 * order; known ids that are missing are appended switched on, so a widget
	 * added in a later version shows by default. Position is the order; an
	 * `order` field in the input is ignored.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $raw List of {id, enabled}; anything else gives the default.
	 * @return array<int, array{id: string, enabled: bool}>
	 */
	public static function sidebar_widgets( $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$id = is_array( $row ) ? sanitize_key( (string) ( $row['id'] ?? '' ) ) : '';
			if ( ! in_array( $id, self::SIDEBAR_WIDGETS, true ) || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'      => $id,
				// Omitted means on, as for a widget missing from the list.
				'enabled' => ! array_key_exists( 'enabled', $row ) || ( ! empty( $row['enabled'] ) && 'false' !== $row['enabled'] ),
			);
		}
		foreach ( self::SIDEBAR_WIDGETS as $id ) {
			if ( ! isset( $seen[ $id ] ) ) {
				$out[] = array(
					'id'      => $id,
					'enabled' => true,
				);
			}
		}
		return $out;
	}

	/**
	 * The value a section marker takes when the site never saved that section,
	 * so filling it in does not change what the sanitizer stores.
	 *
	 * @param string $marker Marker key.
	 * @return mixed
	 */
	private static function marker_default( string $marker ) {
		switch ( $marker ) {
			case 'base_slug':
				return base_slug();
			case 'accent_color':
				return self::DEFAULT_ACCENT;
			case 'captcha_provider':
				return 'none';
			case 'member_name_display':
				return 'display_name';
			case 'seo_post_title':
				return '{post_title} - {space_name} | {site_name}';
			case 'email_from_name':
				return '';
			default:
				return array();
		}
	}

	/**
	 * Fire jetonomy_settings_updated after any write of the option.
	 *
	 * Hooked on update_option_jetonomy_settings and add_option_jetonomy_settings,
	 * so the admin form, REST, CLI and direct update_option() calls all announce.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $old_value Previous value (the option name on add_option).
	 * @param mixed $value     New value.
	 */
	public static function announce( $old_value, $value ): void {
		// A large option (custom CSS, mostly) must not load on every request, and
		// one shrunk back must load again: decide by size on every write.
		wp_set_option_autoload( self::OPTION, strlen( (string) maybe_serialize( $value ) ) <= self::AUTOLOAD_MAX_BYTES );

		$old     = self::$baseline ?? ( is_array( $old_value ) ? $old_value : array() );
		$new     = is_array( $value ) ? $value : array();
		$changed = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $key ) {
			if ( ( $old[ $key ] ?? null ) !== ( $new[ $key ] ?? null ) ) {
				$changed[] = (string) $key;
			}
		}
		if ( ! $changed ) {
			return;
		}

		/**
		 * Fires after jetonomy_settings changed.
		 *
		 * @since 2.1.0
		 *
		 * @param string[] $changed Keys whose stored value changed.
		 * @param string   $source  'form' (wp-admin or any direct write), 'rest' or 'cli'.
		 */
		do_action( 'jetonomy_settings_updated', $changed, '' !== self::$source ? self::$source : 'form' );
	}

	/**
	 * Whether the last sanitize() already raised this notice.
	 *
	 * @param string $code Notice code.
	 */
	private static function noticed( string $code ): bool {
		return in_array( $code, array_column( self::$notices, 'code' ), true );
	}

	/**
	 * Record a notice, and show it on the settings screen when there is one.
	 *
	 * @param string $code    Notice code.
	 * @param string $message Message for the owner.
	 */
	private static function notice( string $code, string $message ): void {
		self::$notices[] = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, $code, $message );
		}
	}

	/**
	 * One whole-number setting from the posted form, the same rule for every
	 * number field: absent or empty means the default; digits (an optional minus)
	 * outside the field's range are saved as the nearest allowed value with a
	 * notice saying so; anything else ("abc", "5abc", "false") is refused by name
	 * and the stored value kept. REST and the CLI never reach
	 * the refusal: write() turns those away with a 400 first.
	 *
	 * @param mixed  $raw      Posted value (null when absent).
	 * @param mixed  $previous Stored value.
	 * @param int    $fallback Default.
	 * @param int    $min      Lowest value kept.
	 * @param int    $max      Highest value kept.
	 * @param string $key      Top-level setting key (notice code).
	 * @param string $label    What the owner sees the field called.
	 */
	private static function int_setting( $raw, $previous, int $fallback, int $min, int $max, string $key, string $label ): int {
		if ( null === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
			return $fallback;
		}
		$value = \Jetonomy\strict_int( $raw );
		if ( null === $value ) {
			self::notice(
				'jetonomy_invalid_' . $key,
				/* translators: %s: settings field label. */
				sprintf( __( '%s was not changed: it must be a whole number. The previous value was kept.', 'jetonomy' ), $label )
			);
			$kept = \Jetonomy\strict_int( $previous );
			return null === $kept ? $fallback : $kept;
		}
		$kept = max( $min, min( $max, $value ) );
		if ( $kept !== $value ) {
			self::notice(
				'jetonomy_invalid_' . $key,
				/* translators: 1: settings field label, 2: lowest allowed, 3: highest allowed, 4: value saved. */
				sprintf( __( '%1$s must be between %2$d and %3$d, so it was saved as %4$d.', 'jetonomy' ), $label, $min, $max, $kept )
			);
		}
		return $kept;
	}

	/**
	 * One address setting from the posted form: cleaned, or refused by name with
	 * the stored value kept, so the save never shows "saved" over a broken value.
	 *
	 * @param array  $input Posted settings.
	 * @param array  $clean Settings being built (holds the stored values).
	 * @param string $key   Setting key.
	 * @param string $label What the owner sees the field called.
	 * @return string
	 */
	private static function url_setting( array $input, array $clean, string $key, string $label ): string {
		$url = \Jetonomy\absolute_url( (string) ( $input[ $key ] ?? '' ) );
		if ( null !== $url ) {
			return $url;
		}
		self::notice(
			'jetonomy_invalid_' . $key,
			/* translators: %s: settings field label. */
			sprintf( __( '%s was not changed: it must be a full address starting with http:// or https://. The previous value was kept.', 'jetonomy' ), $label )
		);
		return (string) ( $clean[ $key ] ?? '' );
	}

	/**
	 * An email address setting: empty clears it; anything that is not an address keeps the stored one and says why.
	 * sanitize_email() turned a typo into an empty value, so one wrong character removed the sender address.
	 *
	 * @param array<string, mixed> $input Posted settings.
	 * @param array<string, mixed> $clean Settings cleaned so far (the stored values).
	 * @param string               $key   Setting key.
	 * @param string               $label Field label for the notice.
	 */
	private static function email_setting( array $input, array $clean, string $key, string $label ): string {
		$raw = trim( (string) ( $input[ $key ] ?? '' ) );
		if ( '' === $raw || is_email( $raw ) ) {
			return sanitize_email( $raw );
		}
		self::notice(
			'jetonomy_invalid_' . $key,
			/* translators: %s: settings field label. */
			sprintf( __( '%s was not changed: it is not an email address. The previous value was kept.', 'jetonomy' ), $label )
		);
		return (string) ( $clean[ $key ] ?? '' );
	}

	/**
	 * Custom CSS: HTML tags are refused with a reason and the stored CSS kept, instead of being stripped in silence.
	 *
	 * @param array<string, mixed> $input Posted settings.
	 * @param array<string, mixed> $clean Settings cleaned so far (the stored values).
	 */
	private static function css_setting( array $input, array $clean ): string {
		// Trimmed as before; only a real tag is refused, so "<=" in a media query and ">" selectors stay valid.
		$raw = trim( (string) ( $input['custom_css'] ?? '' ) );
		if ( ! preg_match( '#<[a-zA-Z/!?]#', $raw ) ) {
			return $raw;
		}
		self::notice( 'jetonomy_invalid_custom_css', __( 'Custom CSS was not changed: it cannot hold HTML tags. The previous CSS was kept.', 'jetonomy' ) );
		return (string) ( $clean['custom_css'] ?? '' );
	}

	/**
	 * Clean posted settings, section by section, merged over the stored ones.
	 *
	 * Moved from Admin::sanitize_settings() in 2.1.0, unchanged apart from the
	 * class it lives in. Admin keeps the role capability branch and calls this.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $input Posted settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		// Merge with existing settings so saving one tab doesn't wipe another.
		$existing = get_option( self::OPTION, array() );
		$clean    = is_array( $existing ) ? $existing : array();

		// ── General tab ──
		// Only process if base_slug is present (General tab was submitted).
		if ( isset( $input['base_slug'] ) ) {
			// The base the site is running on now; old links point at it.
			$old_base = \Jetonomy\base_slug();
			// A cleared field keeps that base: an empty one would unmount the community.
			$new_slug = sanitize_title( $input['base_slug'] ) ?: $old_base;
			if ( $new_slug !== $old_base && ! self::$dry_run ) {
				// Delete the versioned flush key so Router re-registers rules on next load.
				delete_option( 'jetonomy_permalinks_flushed_' . JETONOMY_VERSION );

				// Store the old slug so Router can 301-redirect old URLs.
				update_option( 'jetonomy_old_base_slug', $old_base, false );
			}
			// Moving back onto the old slug retires the redirect.
			if ( get_option( 'jetonomy_old_base_slug', '' ) === $new_slug && ! self::$dry_run ) {
				delete_option( 'jetonomy_old_base_slug' );
			}
			$clean['base_slug']       = $new_slug;
			$clean['community_title'] = sanitize_text_field( $input['community_title'] ?? __( 'Community', 'jetonomy' ) );
			// Mobile app EULA screen (Apple Guideline 1.2) reads these via /app/config.
			$clean['terms_url']   = self::url_setting( $input, $clean, 'terms_url', __( 'Terms of Service URL', 'jetonomy' ) );
			$clean['privacy_url'] = self::url_setting( $input, $clean, 'privacy_url', __( 'Privacy Policy URL', 'jetonomy' ) );
			$clean['support_url'] = self::url_setting( $input, $clean, 'support_url', __( 'Support URL', 'jetonomy' ) );
			// Public in the app's "Report abuse" row (Apple 1.2). Empty hides the row; never the admin's address.
			$clean['abuse_contact_email'] = self::email_setting( $input, $clean, 'abuse_contact_email', __( 'Abuse contact email', 'jetonomy' ) );
			// Product-noun label overrides (singular / plural). Empty = keep the
			// default. One loop over every renamable noun so the save side cannot
			// drift from the Terminology settings block that renders them.
			foreach ( array_keys( \Jetonomy\label_defaults() ) as $jt_noun ) {
				$clean[ $jt_noun . '_label_singular' ] = sanitize_text_field( $input[ $jt_noun . '_label_singular' ] ?? '' );
				$clean[ $jt_noun . '_label_plural' ]   = sanitize_text_field( $input[ $jt_noun . '_label_plural' ] ?? '' );
			}
			// Clamp to the UI max (100) so a crafted POST can't store a huge
			// value that flows straight into a SQL LIMIT on a big-site query.
			$clean['posts_per_page'] = self::int_setting( $input['posts_per_page'] ?? null, $existing['posts_per_page'] ?? null, 20, 1, 100, 'posts_per_page', /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ sprintf( __( '%s Per Page', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true ) ) );
			// Activity-log retention: 1 day to ~10 years. Consumed by the daily
			// jetonomy_prune_activity cron (class-cron.php).
			$clean['activity_log_retention_days'] = self::int_setting( $input['activity_log_retention_days'] ?? null, $existing['activity_log_retention_days'] ?? null, 90, 1, 3650, 'activity_log_retention_days', __( 'Activity Log', 'jetonomy' ) );
			$clean['replies_per_page']            = self::int_setting( $input['replies_per_page'] ?? null, $existing['replies_per_page'] ?? null, 30, 1, 100, 'replies_per_page', /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ sprintf( __( '%s Per Page', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true ) ) );
			$raw_space_type                       = sanitize_key( (string) ( $input['default_space_type'] ?? 'forum' ) );
			$clean['default_space_type']          = in_array( $raw_space_type, \Jetonomy\Models\Space::valid_types(), true ) ? $raw_space_type : 'forum';
			// Community access mode — radio stores "1" (public) or "0" (private).
			$clean['guest_read'] = isset( $input['guest_read'] ) ? (bool) (int) $input['guest_read'] : true;
			// Community as homepage — unchecked checkboxes don't submit, so
			// absence inside a General-tab save means OFF (default).
			$clean['front_page'] = ! empty( $input['front_page'] );
			// Private spaces as locked teasers for logged-out visitors (default off).
			$clean['guest_private_teasers'] = ! empty( $input['guest_private_teasers'] );
			if ( $clean['guest_private_teasers'] !== ! empty( $existing['guest_private_teasers'] ) && ! self::$dry_run ) {
				\Jetonomy\Models\Space::bump_tree_generation(); // Cached guest listings must re-read.
			}

			// Front-end space creation role allowlist (G6). Validate each
			// posted role against the live wp_roles() registry so a stale or
			// malformed input can't smuggle in an arbitrary string. Empty
			// array (no checkboxes ticked) keeps the gate admin-only.
			$raw_roles                              = is_array( $input['frontend_space_creation_roles'] ?? null ) ? $input['frontend_space_creation_roles'] : array();
			$known_keys                             = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->get_names() ) : array();
			$clean['frontend_space_creation_roles'] = array_values(
				array_intersect( array_map( 'sanitize_key', $raw_roles ), $known_keys )
			);

			// Email verification gate for new signups. When ON, the Login
			// block's register flow holds the new account in pending state
			// until the visitor clicks the confirmation link in the email.
			// The reject_pending_verification_login authenticate filter only
			// gates accounts that ALREADY have the pending meta — flipping
			// this setting on does NOT retroactively lock existing users.
			$clean['require_email_verification'] = ! empty( $input['require_email_verification'] );

			// Both of these shipped in 1.9.3 as checkboxes on this tab and were
			// never added here, so sanitize_settings() dropped them on every
			// save. $clean starts as $existing, so an unwritten key silently
			// keeps its old value - the box appeared to tick, the page reloaded
			// showing it unticked, and the feature behind it stayed off. That is
			// what made "let space admins delete a space" impossible to turn on:
			// the AJAX guard reads allow_space_admin_purge, which could never
			// become true.
			//
			// An unchecked checkbox submits nothing, so absence inside a
			// General-tab save means OFF - the same rule front_page above uses.
			$clean['allow_space_admin_purge'] = ! empty( $input['allow_space_admin_purge'] );
			// Erasing a deleted member's topics and replies is a privacy-policy call: whoever may delete users decides it.
			if ( current_user_can( 'delete_users' ) ) {
				$clean['erase_content_on_delete'] = ! empty( $input['erase_content_on_delete'] );
			}
			// Arming data removal on delete is for whoever can delete plugins; a
			// delegated settings manager keeps the stored value.
			if ( current_user_can( 'manage_options' ) ) {
				$clean['remove_data_on_uninstall'] = ! empty( $input['remove_data_on_uninstall'] );
			}
			// Rendered only while Pro is inactive, so only a form that carried the row may change it.
			if ( ! empty( $input['pro_suggestions_field'] ) ) {
				$clean['hide_pro_suggestions'] = empty( $input['show_pro_suggestions'] );
			}
		}

		// ── Permissions tab ──
		// Only process if trust_thresholds is present (Permissions tab was submitted).
		if ( isset( $input['trust_thresholds'] ) ) {
			$raw_thresholds = is_array( $input['trust_thresholds'] ) ? $input['trust_thresholds'] : array();
			$tl_defaults    = \Jetonomy\Trust\Trust_Levels::defaults();
			foreach ( array( 1, 2, 3 ) as $level ) {
				$td   = $tl_defaults[ $level ];
				$lv   = is_array( $raw_thresholds[ $level ] ?? null ) ? $raw_thresholds[ $level ] : array();
				$was  = is_array( $existing['trust_thresholds'][ $level ] ?? null ) ? $existing['trust_thresholds'][ $level ] : array();
				$tier = array();
				foreach ( array( 'posts', 'days_active', 'reputation', 'replies_received' ) as $metric ) {
					/* translators: %d: trust level number. */
					$tier[ $metric ] = self::int_setting( $lv[ $metric ] ?? null, $was[ $metric ] ?? null, (int) $td[ $metric ], 0, 1000000, 'trust_thresholds', sprintf( __( 'Trust level %d requirements', 'jetonomy' ), $level ) );
				}
				$clean['trust_thresholds'][ $level ] = $tier;
			}
			// Display names per level; blank keeps the built-in name.
			$raw_names                  = is_array( $input['trust_level_names'] ?? null ) ? $input['trust_level_names'] : array();
			$clean['trust_level_names'] = array();
			// No wp_unslash(): options.php has already unslashed the posted value.
			foreach ( range( 0, 5 ) as $level ) {
				$clean['trust_level_names'][ $level ] = sanitize_text_field( (string) ( $raw_names[ $level ] ?? '' ) );
			}
			// Who may ban is role administration: a delegated settings manager keeps the stored value.
			if ( current_user_can( 'manage_options' ) ) {
				$clean['moderators_can_ban'] = ! empty( $input['moderators_can_ban'] );
			}
		}

		// How members are identified on bylines, member lists and REST.
		// Allowlisted rather than trusted: this string is read on every name
		// render, so an unrecognised value must fall back rather than reach
		// user_display_name().
		if ( isset( $input['member_name_display'] ) ) {
			$mode                         = sanitize_key( wp_unslash( $input['member_name_display'] ) );
			$clean['member_name_display'] = in_array( $mode, array( 'display_name', 'handle', 'both' ), true )
				? $mode
				: 'display_name';
		}

		// Only process if rate_limits is present (Permissions tab was submitted).
		if ( isset( $input['rate_limits'] ) ) {
			$raw_limits           = is_array( $input['rate_limits'] ) ? $input['rate_limits'] : array();
			$rl_defaults          = \Jetonomy\Permissions\Rate_Limiter::defaults();
			$rl_stored            = is_array( $existing['rate_limits'] ?? null ) ? $existing['rate_limits'] : array();
			$clean['rate_limits'] = array();
			foreach ( array( 'posts', 'replies', 'votes' ) as $metric ) {
				$clean['rate_limits'][ $metric ] = self::int_setting( $raw_limits[ $metric ] ?? null, $rl_stored[ $metric ] ?? null, (int) $rl_defaults[ $metric ], 0, 100000, 'rate_limits', __( 'Rate Limits for New Users (Level 0)', 'jetonomy' ) );
			}
		}

		// Reputation point overrides — only persist the keys we recognise so
		// a stale POST body can't smuggle in arbitrary action names. Values
		// are signed ints (negative penalties allowed).
		if ( isset( $input['reputation_points'] ) ) {
			$raw_rep   = is_array( $input['reputation_points'] ) ? $input['reputation_points'] : array();
			$defaults  = \Jetonomy\Trust\Reputation::action_points_defaults();
			$clean_rep = array();
			foreach ( $defaults as $action_key => $default_val ) {
				if ( ! array_key_exists( $action_key, $raw_rep ) ) {
					continue;
				}

				// Empty means the default (never 0); "abc" or "5abc" keeps the stored value;
				// outside -10000..10000 is clamped and says so, like every other number field.
				$points = self::int_setting(
					$raw_rep[ $action_key ],
					$existing['reputation_points'][ $action_key ] ?? null,
					(int) $default_val,
					-10000,
					10000,
					'reputation_points',
					/* translators: %s: reputation action key, e.g. post_upvoted. */
					sprintf( __( 'Reputation points for %s', 'jetonomy' ), $action_key )
				);

				// Store only what DIFFERS from the default. The form posts every
				// action, so persisting them all made the first save a full set of
				// overrides - after which the jetonomy_reputation_points_map filter
				// could never apply again, because Reputation::points_for() reads a
				// stored override ahead of the filtered map. An owner who never
				// touched this tab had their integration's ladder silently frozen
				// by visiting Permissions once.
				if ( $points === (int) $default_val ) {
					continue;
				}

				$clean_rep[ $action_key ] = $points;
			}
			$clean['reputation_points'] = $clean_rep;
		}

		// ── Email tab ──
		// Only process if email_from_name is present (Email tab was submitted).
		if ( isset( $input['email_from_name'] ) ) {
			$clean['email_from_name']   = sanitize_text_field( $input['email_from_name'] );
			$clean['email_from_email']  = self::email_setting( $input, $clean, 'email_from_email', __( 'From Email', 'jetonomy' ) );
			$clean['email_logo_url']    = self::url_setting( $input, $clean, 'email_logo_url', __( 'Email Logo', 'jetonomy' ) );
			$clean['email_footer_text'] = sanitize_text_field( $input['email_footer_text'] ?? '' );

			// Verification-reminder cadence (hours). 0 = disabled; clamp to a
			// week so a typo can't schedule an absurd delay. Consumed by the
			// verification-reminder cron (Verification_Reminder).
			$clean['verification_reminder_hours'] = self::int_setting( $input['verification_reminder_hours'] ?? null, $existing['verification_reminder_hours'] ?? null, 24, 0, 168, 'verification_reminder_hours', __( 'Email Verification Reminder', 'jetonomy' ) );

			// Notification defaults — checkbox values absent when unchecked, so default false if not present.
			// Same single list as the Notification Defaults table. Pro's `message`
			// is only in it (rendered, and so submitted) while messaging is live.
			$notif_types = array_keys( array_filter( \Jetonomy\Admin\Admin::email_types(), static fn( array $t ): bool => $t['toggle'] ) );
			$raw_notif   = is_array( $input['notification_defaults'] ?? null ) ? $input['notification_defaults'] : array();
			foreach ( $notif_types as $nt ) {
				$nt_data                               = is_array( $raw_notif[ $nt ] ?? null ) ? $raw_notif[ $nt ] : array();
				$clean['notification_defaults'][ $nt ] = array(
					'web'   => ! empty( $nt_data['web'] ),
					'email' => ! empty( $nt_data['email'] ),
				);
			}
		}

		// ── Appearance tab ──
		// Only process if accent_color is present (Appearance tab was submitted).
		if ( isset( $input['accent_color'] ) ) {
			// A blank or invalid colour is saved as the default, never as an empty string (which renders white on white).
			$clean['accent_color'] = sanitize_hex_color( (string) $input['accent_color'] ) ?: self::DEFAULT_ACCENT;
			$clean['logo_url']     = self::url_setting( $input, $clean, 'logo_url', __( 'Logo URL', 'jetonomy' ) );
			// Color palette — empty string means "no override, keep the default".
			foreach ( array( 'text_color', 'bg_color', 'bg_subtle_color', 'border_color' ) as $palette_key ) {
				$clean[ $palette_key ] = sanitize_hex_color( (string) ( $input[ $palette_key ] ?? '' ) ) ?: '';
			}
			$clean['layout_density'] = sanitize_text_field( $input['layout_density'] ?? 'comfortable' );
			$clean['custom_css']     = self::css_setting( $input, $clean );

			$raw_width                       = sanitize_key( (string) ( $input['container_width'] ?? 'theme' ) );
			$clean['container_width']        = in_array( $raw_width, array( 'theme', 'full', 'custom' ), true ) ? $raw_width : 'theme';
			$clean['container_width_custom'] = self::int_setting( $input['container_width_custom'] ?? null, $existing['container_width_custom'] ?? null, 1280, 600, 2400, 'container_width_custom', __( 'Custom width', 'jetonomy' ) );

			// A save that does not carry the field (another surface's Appearance save) keeps the stored choice.
			$clean['subcategory_layout'] = 'cards' === sanitize_key( (string) ( $input['subcategory_layout'] ?? ( $existing['subcategory_layout'] ?? '' ) ) ) ? 'cards' : 'compact';

			$raw_padding             = sanitize_key( (string) ( $input['padding_preset'] ?? 'theme' ) );
			$clean['padding_preset'] = in_array( $raw_padding, array( 'theme', 'none', 'comfortable' ), true ) ? $raw_padding : 'theme';

			$clean['sidebar_widgets'] = self::sidebar_widgets( $input['sidebar_widgets'] ?? null );
		}

		// ── Anti-Spam tab ──
		// Only process if captcha_provider is present (Anti-Spam tab was submitted).
		if ( isset( $input['captcha_provider'] ) ) {
			$allowed_providers           = array( 'none', 'recaptcha_v3', 'turnstile' );
			$raw_provider                = sanitize_text_field( $input['captcha_provider'] );
			$clean['captcha_provider']   = in_array( $raw_provider, $allowed_providers, true ) ? $raw_provider : 'none';
			$clean['captcha_site_key']   = sanitize_text_field( $input['captcha_site_key'] ?? '' );
			$clean['captcha_secret_key'] = sanitize_text_field( $input['captcha_secret_key'] ?? '' );
			// Same rule as the whole-number fields: empty is the default, a non-number keeps the stored value.
			$raw_threshold = $input['captcha_score_threshold'] ?? '';
			if ( is_string( $raw_threshold ) && '' === trim( $raw_threshold ) ) {
				$raw_threshold = 0.5;
			} elseif ( ! is_numeric( $raw_threshold ) ) {
				self::notice( 'jetonomy_invalid_captcha_score_threshold', __( 'Score Threshold was not changed: it must be a number between 0.1 and 0.9. The previous value was kept.', 'jetonomy' ) );
				$raw_threshold = $existing['captcha_score_threshold'] ?? 0.5;
			}
			$clean['captcha_score_threshold'] = max( 0.1, min( 0.9, (float) $raw_threshold ) );
		}

		// ── SEO tab ──
		// Only process if seo_post_title is present (SEO tab was submitted).
		if ( isset( $input['seo_post_title'] ) ) {
			$clean['seo_post_title']       = sanitize_text_field( $input['seo_post_title'] );
			$clean['seo_space_title']      = sanitize_text_field( $input['seo_space_title'] ?? '{space_name} | {site_name}' );
			$clean['seo_schema']           = ! empty( $input['seo_schema'] );
			$clean['seo_sitemap']          = ! empty( $input['seo_sitemap'] );
			$clean['seo_noindex_profiles'] = ! empty( $input['seo_noindex_profiles'] );
			$clean['seo_noindex_search']   = ! empty( $input['seo_noindex_search'] );

			// Twitter / X site handle (D.6) — emitted as `twitter:site` on
			// every public route. Strip leading @ if the admin types it; the
			// emitter prepends it back so the value stored is a plain handle.
			$raw_twitter                 = trim( (string) ( $input['seo_twitter_handle'] ?? '' ) );
			$clean['seo_twitter_handle'] = preg_replace( '/[^A-Za-z0-9_]/', '', ltrim( $raw_twitter, '@' ) );

			// Default share image URL (D.6) — falls back into the og:image
			// chain (route image → admin default → custom logo → site icon).
			$clean['seo_default_og_image'] = self::url_setting( $input, $clean, 'seo_default_og_image', __( 'Default share image', 'jetonomy' ) );

			// Social embeds — Meta developer app credentials for Instagram/Facebook oEmbed.
			// App IDs are numeric; secrets are 32-char hex strings. Strip whitespace only.
			$clean['fb_app_id']     = preg_replace( '/\D/', '', (string) ( $input['fb_app_id'] ?? '' ) );
			$clean['fb_app_secret'] = trim( sanitize_text_field( $input['fb_app_secret'] ?? '' ) );
		}

		return $clean;
	}
}
