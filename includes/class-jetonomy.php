<?php
/**
 * Main plugin class.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

final class Jetonomy {
	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->register_hooks();
	}

	/**
	 * The app-password cookie stop: a request authenticated by an Application Password never sends auth cookies.
	 *
	 * A named callback of its own, so another code path's temporary `__return_false` stop and its removal cannot
	 * take this one off.
	 *
	 * @return bool
	 */
	public static function block_auth_cookies(): bool {
		return false;
	}

	private function register_hooks(): void {
		register_activation_hook( JETONOMY_FILE, 'Jetonomy\activate_plugin' );
		register_deactivation_hook( JETONOMY_FILE, array( $this, 'deactivate' ) );
		add_action( 'wp_initialize_site', 'Jetonomy\install_on_new_site', 10, 2 );
		add_action( 'init', array( $this, 'load_textdomain' ), 1 );
		// A request authenticated by an Application Password never sends auth cookies, whichever code path (core's
		// wp_update_user() on a password change included) would otherwise issue one. Registered last in line.
		add_action(
			'application_password_did_authenticate',
			static function (): void {
				// Its own callback, not __return_false: a temporary stop elsewhere in the request removes only its own.
				add_filter( 'send_auth_cookies', array( self::class, 'block_auth_cookies' ), PHP_INT_MAX );
			}
		);
		add_action( 'plugins_loaded', array( $this, 'init' ) );
		add_filter( 'pre_wp_mail', array( Admin\Ajax\Demo_Seeder::class, 'skip_demo_mail' ), 10, 2 );

		// Register plugin-level theme.json for baseline typography, spacing, and colors.
		// Active theme's theme.json always wins — this provides sensible defaults for classic themes.
		add_filter( 'wp_theme_json_data_default', array( $this, 'register_plugin_theme_json' ) );

		// One "settings changed" action for every writer: form, REST, CLI, direct update_option().
		add_action( 'update_option_' . Settings::OPTION, array( Settings::class, 'announce' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( Settings::class, 'announce' ), 10, 2 );

		// 1.4.0 C.3: a globally banned user must not be able to log in. Without
		// this filter, a banned user retained their session cookie across the
		// ban (and could re-authenticate after logout) — Permission_Engine
		// blocked their writes but not the login itself, so they kept showing
		// up online and reading restricted content via stale sessions.
		add_filter( 'authenticate', array( $this, 'reject_banned_login' ), 30, 1 );

		// 1.4.0: block login for accounts whose email isn't confirmed yet.
		// Surfaces a friendly message + a hint to use the resend link from
		// the Login block, so the visitor doesn't think their password was
		// wrong.
		add_filter( 'authenticate', array( $this, 'reject_pending_verification_login' ), 31, 1 );

		// Bust the REST layer's user:{id} row cache (Base_Controller::
		// batch_load_users) when core mutates the user. Registered HERE at
		// boot — not in the API classes — because those only load on
		// rest_api_init, and the writes being tracked (a wp-admin profile
		// save, a role change) happen on requests where they never load.
		// Without this, a display-name change stays stale in every REST-rendered author
		// block for up to 300s.
		$bust_user_row = static function ( $user_id ): void {
			Cache::delete( 'user:' . (int) $user_id );
			// The REST capabilities map (caps:{id}) derives from
			// the user's roles — bust it alongside the row.
			Cache::delete( 'caps:' . (int) $user_id );
			// Registering, renaming or removing a user can create or clear a
			// display_name collision, so the cached collision set (used by
			// \Jetonomy\display_name_is_shared() to disambiguate bylines) is
			// no longer trustworthy — drop it and let it recompute on read.
			delete_transient( 'jetonomy_display_name_collisions' );
		};
		add_action( 'user_register', $bust_user_row );
		add_action( 'profile_update', $bust_user_row );
		add_action( 'deleted_user', $bust_user_row );
		add_action( 'set_user_role', $bust_user_row );
	}

	/**
	 * Reject login for globally-banned users with a translated message.
	 *
	 * Runs at priority 30, after wp_authenticate_username_password (priority 20),
	 * so by the time we run we already have a WP_User instance for valid
	 * credentials. Wrong passwords + unknown logins flow through unchanged
	 * (we return them as-is) so the existing "incorrect password" message
	 * still wins and we don't leak which logins exist.
	 *
	 * @param mixed $user WP_User on success, WP_Error on auth failure, null if no auth attempted yet.
	 */
	public function reject_banned_login( $user ) {
		if ( $user instanceof \WP_User && Models\Restriction::is_banned( (int) $user->ID ) ) {
			return new \WP_Error(
				'jetonomy_user_banned',
				__( 'Your account has been banned from this community. Contact a moderator if you believe this is a mistake.', 'jetonomy' )
			);
		}
		return $user;
	}

	/**
	 * Reject login when the account is still pending email verification.
	 *
	 * Runs at priority 31 (after the banned-user filter at 30) so the
	 * messages don't collide. Only fires when the admin has turned on
	 * `require_email_verification` AND the user has the pending-verification
	 * meta — accounts created before the setting was switched on are NOT
	 * gated retroactively.
	 *
	 * @param mixed $user WP_User on success, WP_Error on auth failure, null if no auth attempted yet.
	 */
	public function reject_pending_verification_login( $user ) {
		if ( ! $user instanceof \WP_User ) {
			return $user;
		}
		$pending = (bool) get_user_meta( (int) $user->ID, '_jetonomy_pending_verification', true );
		if ( ! $pending ) {
			return $user;
		}
		return new \WP_Error(
			'jetonomy_pending_verification',
			__( 'Confirm your email to finish signing up. Check your inbox for the link, or use "Resend confirmation" on the sign-in form.', 'jetonomy' )
		);
	}

	/**
	 * Merge plugin theme.json into the default layer so it provides a baseline
	 * but is overridden by the active theme's theme.json.
	 */
	public function register_plugin_theme_json( $theme_json ) {
		$plugin_json_path = JETONOMY_DIR . 'theme.json';
		if ( ! file_exists( $plugin_json_path ) ) {
			return $theme_json;
		}
		$plugin_data = json_decode( file_get_contents( $plugin_json_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! $plugin_data ) {
			return $theme_json;
		}
		$theme_json->update_with( $plugin_data );
		return $theme_json;
	}

	public function activate(): void {
		// Read this BEFORE anything stamps it — see the guard on the bump below.
		$db_version_before = (string) get_option( 'jetonomy_db_version', '' );

		require_once JETONOMY_DIR . 'includes/db/class-schema.php';
		DB\Schema::create_tables();
		Queue::flag_recovery(); // Kept jobs that failed while Jetonomy was off are queued again on the next scheduling request.

		require_once JETONOMY_DIR . 'includes/permissions/class-capabilities.php';
		Permissions\Capabilities::register();

		Cron::schedule();

		// Register rewrite rules synchronously and flush so /community/* URLs resolve
		// on the very first request after activation — no reliance on a deferred init
		// callback firing before the user visits a community URL.
		require_once JETONOMY_DIR . 'includes/class-router.php';
		require_once JETONOMY_DIR . 'includes/class-feed.php';
		( new Router() )->add_rewrite_rules();
		flush_rewrite_rules();

		// Deliberately NOT stamping jetonomy_permalinks_flushed_<version> here.
		//
		// This flush can only see the rules that exist DURING ACTIVATION, and at
		// that moment no other plugin's `init` has run - Pro's extensions register
		// theirs on init:5, which for this request has either already passed or
		// never fires because Pro has not booted. Stamping the option told
		// load_dependencies() the flush was done, so its deferred init:99 flush -
		// the one that runs after EVERY plugin has registered - was skipped, and
		// the compiled table kept only free's rules.
		//
		// Activating both plugins in one command therefore dropped every Pro
		// extension route: /community/messages/ went 200 -> 301 with the rule
		// simply absent and nothing logged, until someone flushed permalinks by
		// hand.
		//
		// Leaving the option unset costs one extra flush on the next request and
		// lets the existing deferred mechanism do its job, which fixes this for
		// ANY plugin that registers rules after us - not just Pro.

		/*
		 * Only stamp the DB version on a FRESH install, where create_tables() above
		 * has just built every table at the current definition and there is nothing
		 * to migrate.
		 *
		 * On an EXISTING site this must not run. activate() does not run migrations,
		 * so stamping the version here would tell check_db_version() that the site is
		 * already up to date and the pending migrations would never run — not once,
		 * ever. That happens on the ordinary manual-zip upgrade (deactivate, upload,
		 * activate) and on any "deactivate and reactivate to be safe" support advice.
		 *
		 * It was survivable while migrations only added tables, because the
		 * create_tables() self-heal quietly covered for it. 1.7.1 is the first
		 * migration that MOVES DATA (jt_pro_attachments -> jt_attachments), and a
		 * migration that never runs there leaves every attachment on the site
		 * orphaned in a table nothing reads.
		 *
		 * Leaving the stored version alone lets check_db_version() do its job on the
		 * next request, which is the one code path that actually runs migrations.
		 */
		if ( '' === $db_version_before ) {
			update_option( 'jetonomy_db_version', JETONOMY_DB_VERSION );
		}

		// Preset EDD license key for free plugin auto-updates.
		if ( ! get_option( 'jetonomy_license_key' ) ) {
			update_option( 'jetonomy_license_key', 'wbcomfreec7e2a9b45d8f1c3e6a0b9d2f7c4e8a11' );
		}

		// Set sensible defaults on fresh install. Each block is individually
		// guarded so re-activation never overwrites admin-customized values.
		$settings = get_option( 'jetonomy_settings', array() );
		$changed  = false;

		if ( empty( $settings['notification_defaults'] ) ) {
			$settings['notification_defaults'] = \Jetonomy\Notifications\Notifier::defaults();
			$changed                           = true;
		}

		if ( empty( $settings['trust_thresholds'] ) ) {
			$settings['trust_thresholds'] = \Jetonomy\Trust\Trust_Levels::defaults();
			$changed                      = true;
		}

		if ( empty( $settings['rate_limits'] ) ) {
			$settings['rate_limits'] = \Jetonomy\Permissions\Rate_Limiter::defaults();
			$changed                 = true;
		}

		// Default the verification-reminder threshold to 24h on fresh
		// installs so the cron has a value to read on its very first tick.
		// Use array_key_exists() so an admin who explicitly set it to 0
		// (disable) keeps that choice on re-activation.
		if ( ! array_key_exists( 'verification_reminder_hours', $settings ) ) {
			$settings['verification_reminder_hours'] = 24;
			$changed                                 = true;
		}

		if ( $changed ) {
			update_option( 'jetonomy_settings', $settings );
		}

		// Seed the default `verification_reminder` email template so the
		// reminder cron has a subject + body to render before the A8 admin
		// editor ships. Only adds the key when it's missing — never
		// overwrites admin customizations. Defaults are sourced from
		// Notifier::get_default_template() (single source of truth — also
		// used by the A8 "Reset to default" button) so the seed and the
		// editor's reset path can never drift.
		$email_templates = get_option( 'jetonomy_email_templates', array() );
		if ( ! is_array( $email_templates ) ) {
			$email_templates = array();
		}
		if ( ! isset( $email_templates['verification_reminder'] ) ) {
			$email_templates['verification_reminder'] = \Jetonomy\Notifications\Notifier::get_default_template( 'verification_reminder' );
			update_option( 'jetonomy_email_templates', $email_templates );
		}

		// Only redirect to the setup wizard on the FIRST activation. Plugin
		// updates re-run activate(); without this guard every update would
		// bounce the admin into the wizard and potentially overwrite
		// already-customized settings (base_slug, default_space_type, etc.).
		if ( ! get_option( 'jetonomy_setup_complete' ) ) {
			set_transient( 'jetonomy_activation_redirect', true, 30 );
		}
	}

	public function deactivate(): void {
		// Delete the versioned flush-key so the next activation triggers a fresh flush.
		delete_option( 'jetonomy_permalinks_flushed_' . JETONOMY_VERSION );
		Cron::unschedule(); // Leaves the jobs in Queue::KEEP_ON_DEACTIVATE pending.
		flush_rewrite_rules();
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'jetonomy', false, dirname( plugin_basename( JETONOMY_FILE ) ) . '/languages' );
	}

	public function init(): void {
		// Ensure preset license key exists for existing installs.
		if ( ! get_option( 'jetonomy_license_key' ) ) {
			update_option( 'jetonomy_license_key', 'wbcomfreec7e2a9b45d8f1c3e6a0b9d2f7c4e8a11' );
		}

		// admin_init, not here: a host answers jetonomy_host_owns( 'setup' ) from its own plugins_loaded or init hooks.
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_setup' ) );
		$this->check_db_version();
		$this->load_dependencies();
		$this->maybe_backfill_activity();
		// The seed builds a translated email template, so it waits for init, after load_textdomain() (priority 1):
		// on plugins_loaded it triggered WordPress's "translation loaded too early" notice.
		add_action( 'init', array( $this, 'maybe_seed_verification_reminder_defaults' ), 2 );
		$this->maybe_seed_frontend_space_creation_roles();

		Admin_Bar::register();

		if ( ! did_action( 'jetonomy_loaded' ) ) {
			/**
			 * Fires once per request when Jetonomy has finished booting: on plugins_loaded at priority 10, after its
			 * classes, router and settings are loaded. Hook it from a companion plugin to extend Jetonomy without
			 * caring about plugin load order. It does not fire when Jetonomy is paused (PHP older than 8.1). To check
			 * whether Jetonomy is active, test defined( 'JETONOMY_VERSION' ) or function_exists( 'jetonomy' ).
			 *
			 * @since 2.1.0
			 *
			 * @param \Jetonomy\Jetonomy $jetonomy The main plugin object, the same as jetonomy().
			 */
			do_action( 'jetonomy_loaded', $this );
		}
	}

	/**
	 * One-time seed for Settings → General → front-end space creation.
	 *
	 * The front-end gate reads only the role allow-list. A fresh install starts
	 * with Administrator, Editor and Author, the long-standing default; sites
	 * upgrading to 2.0.2 are seeded by Migration_2_0_2 from the roles that held
	 * the retired create-spaces capability, before it was removed.
	 *
	 * Only seeds when the key is ABSENT. An admin who already configured the
	 * setting (including deliberately ticking nothing) keeps their choice.
	 * Guarded by a single option, same pattern as the two seeds above.
	 */
	private function maybe_seed_frontend_space_creation_roles(): void {
		if ( get_option( 'jetonomy_frontend_space_roles_seeded' ) ) {
			return;
		}

		$settings = get_option( 'jetonomy_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( ! array_key_exists( 'frontend_space_creation_roles', $settings ) ) {
			$settings['frontend_space_creation_roles'] = function_exists( 'wp_roles' )
				? array_values( array_intersect( array( 'administrator', 'editor', 'author' ), array_keys( wp_roles()->roles ) ) )
				: array();
			update_option( 'jetonomy_settings', $settings );
		}

		update_option( 'jetonomy_frontend_space_roles_seeded', true );
	}

	/**
	 * One-time seed for the 1.4.1 verification-reminder defaults
	 * (`jetonomy_settings.verification_reminder_hours` + the default
	 * `verification_reminder` email template). activate() handles fresh
	 * installs but every existing 1.4.0 install upgrading in-place needs
	 * the same defaults the first time it loads on 1.4.1. Guarded by a
	 * single option so the work only happens once per site, identical
	 * pattern to maybe_backfill_activity() above.
	 */
	public function maybe_seed_verification_reminder_defaults(): void {
		if ( get_option( 'jetonomy_verification_reminder_seeded' ) ) {
			return;
		}

		$settings = get_option( 'jetonomy_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		if ( ! array_key_exists( 'verification_reminder_hours', $settings ) ) {
			$settings['verification_reminder_hours'] = 24;
			update_option( 'jetonomy_settings', $settings );
		}

		$email_templates = get_option( 'jetonomy_email_templates', array() );
		if ( ! is_array( $email_templates ) ) {
			$email_templates = array();
		}
		if ( ! isset( $email_templates['verification_reminder'] ) ) {
			// Single source of truth — see Notifier::get_default_template()
			// docblock for why both the activate() seed and the upgrade
			// path delegate here.
			$email_templates['verification_reminder'] = \Jetonomy\Notifications\Notifier::get_default_template( 'verification_reminder' );
			update_option( 'jetonomy_email_templates', $email_templates );
		}

		update_option( 'jetonomy_verification_reminder_seeded', true );
	}

	public function maybe_redirect_to_setup(): void {
		// init() runs on plugins_loaded, which fires for every request — admin
		// AND frontend. Without this guard a logged-out visitor, bot, or asset
		// request hitting the site first both gets wrongly bounced into wp-admin
		// and consumes the one-shot transient, so the admin never lands on the
		// wizard. Only act on admin requests; the transient survives until the
		// next admin pageview. (ajax/cron/REST are excluded below for safety.)
		if ( ! is_admin() ) {
			return;
		}
		if ( ! get_transient( 'jetonomy_activation_redirect' ) ) {
			return;
		}

		// A host that runs first-run onboarding itself (BuddyNext) says so: the one-shot has no more work here.
		if ( \Jetonomy\host_owns( 'setup' ) ) {
			delete_transient( 'jetonomy_activation_redirect' );
			return;
		}

		// IMPORTANT: do not consume (delete) the one-shot transient until we are
		// certain this request is a real browser admin pageview that will be
		// redirected. Deleting it up-front meant the first ajax/cron/network-admin
		// request after activation silently ate the transient and the admin never
		// reached the wizard (F15). Each early-return below therefore
		// leaves the transient intact for the next qualifying pageview.

		// Safety net — never bounce into the wizard if setup already completed.
		// Belt-and-braces alongside the guard in activate(); protects against
		// any path that set the transient without consulting setup-complete.
		// Here we DO consume it: setup is done, so the one-shot has no more work.
		if ( get_option( 'jetonomy_setup_complete' ) ) {
			delete_transient( 'jetonomy_activation_redirect' );
			return;
		}

		// ajax/cron/network-admin: a logged-in admin is already browsing, so the
		// next normal admin pageview will redirect. Leave the transient intact —
		// the original 30s TTL from activate() covers this in-session window.
		if ( wp_doing_ajax() || wp_doing_cron() || is_network_admin() ) {
			return;
		}
		// Skip the redirect under WP-CLI / WP-Cron-as-CLI / REST contexts.
		// Browser activation still gets the wizard; `wp plugin install --activate`
		// stays clean instead of emitting wp-cli's "trying to do a URL redirect"
		// backtrace. No browser is present, so re-arm with a longer window to
		// survive until the admin's first real page load.
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			set_transient( 'jetonomy_activation_redirect', 1, 5 * MINUTE_IN_SECONDS );
			return;
		}

		// Real browser admin request — consume the one-shot and redirect once.
		delete_transient( 'jetonomy_activation_redirect' );
		wp_safe_redirect( admin_url( 'admin.php?page=jetonomy-setup' ) );
		exit;
	}

	private function check_db_version(): void {
		$current = get_option( 'jetonomy_db_version', '0.0.0' );

		if ( version_compare( $current, JETONOMY_DB_VERSION, '<' ) ) {
			// Concurrency guard: in-flight requests after an update all enter this block, and
			// MySQL serialises the ALTERs, so losers would block on the table metadata lock.
			// First requester takes the lock and migrates; everyone else serves on the old
			// (still valid) schema and re-checks next request. The transient self-expires so
			// a fatal mid-migration can't wedge the site.
			$lock = 'jetonomy_migration_lock';
			if ( get_transient( $lock ) ) {
				return;
			}
			set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );

			// 1) Run any registered data migrations from the stored version forward.
			require_once JETONOMY_DIR . 'includes/db/class-migrator.php';
			DB\Migrator::run( $current );

			// 2) Re-run Schema::create_tables() as a safety net. dbDelta is
			// idempotent — it adds any tables / columns / indexes that exist in
			// the current Schema definition but are missing from the database.
			require_once JETONOMY_DIR . 'includes/db/class-schema.php';
			DB\Schema::create_tables();

			Queue::flag_recovery(); // One-click updates deactivate silently: recover kept jobs failed during the swap.
			update_option( 'jetonomy_db_version', JETONOMY_DB_VERSION );
			delete_transient( $lock );
			return;
		}

		// db_version is at (or past) target, so the migration loop above never runs.
		// A table the current schema defines can still be MISSING here — a migration
		// that half-completed, a db_version stamped by a dev/beta build before the
		// table existed, or a database restored from a mixed backup. Left alone, every
		// query against that table errors on every request, forever. The create_tables
		// self-heal above cannot reach this state because it is gated on the version
		// being behind — which is the exact gap this repair closes.
		$this->maybe_repair_schema();
	}

	/**
	 * Create any schema table that is missing even though db_version is at target.
	 *
	 * Runs once per plugin version (the autoloaded jetonomy_schema_checked flag), then
	 * again at most once a day on an admin request (the jetonomy_schema_recheck
	 * transient), so a table dropped after the version check is recreated too. The
	 * SHOW TABLES sentinel only triggers real work when a table is actually absent, so
	 * the steady-state cost is one option read plus, in wp-admin, one transient read.
	 *
	 * The sentinel is EVERY table the schema defines, compared in one SHOW TABLES
	 * query, so a table added later is repaired too even when the version constant was
	 * not bumped and the migration block never ran.
	 *
	 * jt_attachments keeps its special case: it is owned by a DATA migration (the
	 * renamed jt_pro_attachments), so a plain create_tables() would make an empty
	 * table and orphan the old rows. That migration is idempotent, so running it
	 * whenever the table is absent is safe.
	 */
	private function maybe_repair_schema(): void {
		// Once per plugin version, and then at most once a day on an admin request: a table dropped after the version check
		// ran (a partial restore, a hosting clean-up) would otherwise stay missing, with an error on every query, until the
		// plugin was deactivated and activated again. The steady-state cost is one transient read.
		if ( get_option( 'jetonomy_schema_checked' ) === JETONOMY_VERSION
			&& ( ! is_admin() || get_transient( 'jetonomy_schema_recheck' ) ) ) {
			return;
		}
		set_transient( 'jetonomy_schema_recheck', 1, DAY_IN_SECONDS );

		global $wpdb;

		require_once JETONOMY_DIR . 'includes/db/class-schema.php';

		// One query for the whole set; the steady state is "nothing missing".
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'jt_' ) . '%' ) );
		$missing  = array();

		foreach ( DB\Schema::get_table_names() as $table ) {
			if ( ! in_array( $wpdb->prefix . $table, $existing, true ) ) {
				$missing[] = $table;
			}
		}

		// The version pass also repairs COLUMNS. A column the schema defines can be missing from a table that exists (a
		// db_version stamped by a dev build before the column was added, a restore from an older backup), and the table
		// sentinel above cannot see it. dbDelta() is idempotent and adds missing columns and keys, so the once-per-version
		// pass runs it; the daily admin recheck stays the cheap table sentinel.
		$version_pass = get_option( 'jetonomy_schema_checked' ) !== JETONOMY_VERSION;

		if ( $missing || $version_pass ) {
			if ( in_array( 'jt_attachments', $missing, true ) ) {
				require_once JETONOMY_DIR . 'includes/db/migrations/class-migration_1_7_1.php';
				( new DB\Migrations\Migration_1_7_1() )->up();
			}

			DB\Schema::create_tables();
		}

		update_option( 'jetonomy_schema_checked', JETONOMY_VERSION, true );
	}

	private function load_dependencies(): void {
		// functions.php is required at plugin bootstrap so helpers are available
		// before check_db_version() runs migrations. Do not re-require here.

		// Non-namespaced files still need explicit require
		require_once JETONOMY_DIR . 'includes/class-router.php';
		require_once JETONOMY_DIR . 'includes/class-feed.php';
		require_once JETONOMY_DIR . 'includes/class-template-loader.php';
		new Router();

		// Ensure rewrite rules are flushed at least once after activation.
		// Version-keyed so a URL structure change triggers a re-flush.
		// Deferred to init:99 so Router::add_rewrite_rules (init:10) has run first.
		$flush_key = 'jetonomy_permalinks_flushed_' . JETONOMY_VERSION;
		if ( ! get_option( $flush_key ) ) {
			add_action(
				'init',
				static function () use ( $flush_key ) {
					flush_rewrite_rules();
					update_option( $flush_key, true );
				},
				99
			);
		}

		// Re-register capabilities on version change so ROLE_MAP additions
		// (e.g. jetonomy_manage_spaces) propagate without requiring re-activation.
		$caps_key = 'jetonomy_caps_registered_' . JETONOMY_VERSION;
		if ( ! get_option( $caps_key ) ) {
			require_once JETONOMY_DIR . 'includes/permissions/class-capabilities.php';
			Permissions\Capabilities::register();
			update_option( $caps_key, true );
		}

		new API\Api();

		// Register Jetonomy thread URLs as a known oEmbed provider so other
		// WordPress sites (and the block editor) auto-embed pasted links.
		// Loaded here explicitly — Api::register_routes runs on rest_api_init,
		// which only fires on REST requests, so we'd miss provider registration
		// on regular page loads that paste an embed block.
		add_action(
			'init',
			static function () {
				\Jetonomy\API\OEmbed_Controller::register_provider();
			}
		);

		// Handle email unsubscribe links.
		add_action( 'init', array( $this, 'handle_email_unsubscribe' ) );

		// Adapters — autoloader resolves all classes
		Adapters\Adapter_Registry::init_defaults();
		Adapters\Adapter_Registry::register_email( 'wp-mail', new Adapters\WP_Mail_Adapter() );
		Adapters\Adapter_Registry::register_search( 'fulltext', new Search\Fulltext_Search() );
		Search\Search_Indexer::init();

		// Community media: tag member uploads, keep them out of /wp/v2/media for
		// non-uploaders, and hide them from the admin Media Library by default.
		// The admin-only parts of register() self-gate to wp-admin.
		( new Media_Library() )->register();
		( new Attachments() )->register();

		// MemberPress adapter (conditional)
		if ( defined( 'MEPR_VERSION' ) ) {
			$mepr = new Adapters\MemberPress_Adapter();
			Adapters\Adapter_Registry::register_membership( 'memberpress', $mepr );
			$mepr->register_hooks();
		}

		// AI is a Pro feature. The AI_Adapter registry slot and the Ollama
		// adapter class stay in free because Pro's AI extension registers and
		// consumes them; free registers no AI provider and runs no AI check.
		// (Free ships no Ollama spam detector, because no screen could
		// enable one.)

		// PMPro adapter (conditional)
		if ( defined( 'PMPRO_VERSION' ) ) {
			$pmpro = new Adapters\PMPro_Adapter();
			Adapters\Adapter_Registry::register_membership( 'pmpro', $pmpro );
			$pmpro->register_hooks();
		}

		// BuddyPress integration: Groups ↔ Spaces sync, group activity
		// broadcast, and comment-to-reply bridge. Gated on BP Groups being
		// active so the file is not parsed on sites without BP. The
		// broadcast + bridge inside the class further gate themselves on
		// the Activity component at runtime so a BP-without-Activity
		// install stays fatal-free.
		if ( function_exists( 'bp_is_active' ) && bp_is_active( 'groups' ) ) {
			require_once JETONOMY_DIR . 'includes/integrations/class-buddypress.php';
			new Integrations\BuddyPress();
		}

		// FluentCommunity integration: navigational bridge plus member
		// sync, topic broadcast, and comment-to-reply bridge. Gated on
		// FC's bootstrap class so the file is not parsed on sites without
		// FluentCommunity. Writes to FC go through FC's own models
		// (Feed, Helper) with class_exists checks at the call site.
		if ( class_exists( '\\FluentCommunity\\App\\App' ) ) {
			require_once JETONOMY_DIR . 'includes/integrations/class-fluent-community.php';
			new Integrations\Fluent_Community();
		}

		// Theme integration — bridges BuddyX / BuddyX Pro / Reign Kirki colors
		// and dark-scheme toggle into Jetonomy's CSS tokens.
		new Integrations\Theme_Integration();
		new Integrations\Layout_CSS();
		// Divi Theme Builder: global header/footer on community pages. Built
		// only where Divi runs: the Divi Builder plugin defines ET_BUILDER_VERSION
		// on init, and the Divi and Extra themes define ET_BUILDER_THEME before it.
		add_action(
			'init',
			static function () {
				if ( defined( 'ET_BUILDER_THEME' ) || defined( 'ET_BUILDER_VERSION' ) ) {
					new Integrations\Divi_Theme_Builder();
				}
			},
			PHP_INT_MAX
		);

		// App-connect wiring (Wbcom App Auth standard): joins BuddyNext's
		// bridge-scheme allowlist and resolves which connect bridge this
		// site's /app/config advertises. Unconditional — the BN filter is
		// harmless when BN is absent, and that is what makes plugin
		// activation order irrelevant.
		new Integrations\App_Connect();

		// CAPTCHA protection (reCAPTCHA v3 / Cloudflare Turnstile).
		Captcha\Captcha_Manager::init();

		// Local avatars — resolves jt_user_profiles.avatar_url for every
		// get_avatar()/get_avatar_url() caller, Gravatar fallback.
		Avatar::init();

		// Puts paying members on the space roster. Access itself does NOT
		// depend on this — Permission_Engine resolves membership rules live —
		// so a failure here costs a Members-list entry, never someone's
		// access.
		Membership_Roster_Sync::init();

		new Notifications\Notifier();
		Notifications\Community_Notification_Contract::init();
		new Cron();
		new Privacy();

		// Listens for jetonomy_purge_orphan_space. Nothing fires it in normal
		// operation — only the CLI-driven Space_Backfill sweep does — but the
		// listener has to be registered for that sweep to reach free's tables.
		Space_Purge::register();
		Recount_Backfill::register();
		Private_Reply_Backfill::register();
		Handles::register(); // Non-email default handle for new accounts; the repair job listener.
		Follow_All_Spaces::register(); // The member-triggered follow-all-spaces job listener.

		new SEO\Sitemap();
		new SEO\Schema_Markup();

		// Social embed oEmbed hooks — Instagram/Facebook token injection + provider registration.
		Embeds::register();
		new Nav_Menus();
		new Activity_Tracker();
		new Abilities();

		Import\Import_Manager::init();

		// Shortcodes, Widgets, Blocks — embed forum content anywhere.
		Shortcodes::register();
		Widgets::register();
		Blocks::register();
		Block_Output::boot(); // Typed "[" in our blocks and shortcodes stays text.

		if ( is_admin() ) {
			new Admin\Admin();
			new Admin\Account_Deletions();
		}
	}

	/**
	 * One-time activity backfill for existing installs that pre-date the Activity_Tracker.
	 * Runs AFTER load_dependencies() so the table() helper is available.
	 */
	private function maybe_backfill_activity(): void {
		if ( get_option( 'jetonomy_activity_backfilled' ) || ! get_option( 'jetonomy_setup_complete' ) ) {
			return;
		}

		global $wpdb;
		$activity_table = table( 'activity_log' );

		// Only backfill if activity_log is empty (first run).
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$activity_table}" );
		if ( $count > 0 ) {
			update_option( 'jetonomy_activity_backfilled', true );
			return;
		}

		$posts_t   = table( 'posts' );
		$replies_t = table( 'replies' );
		$members_t = table( 'space_members' );

		// Posts.
		$wpdb->query(
			"INSERT INTO {$activity_table} (user_id, action, object_type, object_id, metadata, created_at)
             SELECT author_id, 'created_post', 'post', id, JSON_OBJECT('space_id', space_id), created_at
             FROM {$posts_t} WHERE status = 'publish'"
		);

		// Replies.
		$wpdb->query(
			"INSERT INTO {$activity_table} (user_id, action, object_type, object_id, metadata, created_at)
             SELECT author_id, 'created_reply', 'reply', id, JSON_OBJECT('post_id', post_id), created_at
             FROM {$replies_t} WHERE status = 'publish'"
		);

		// Space memberships.
		$wpdb->query(
			"INSERT INTO {$activity_table} (user_id, action, object_type, object_id, metadata, created_at)
             SELECT user_id, 'joined_space', 'space', space_id, JSON_OBJECT('role', role), joined_at
             FROM {$members_t}"
		);

		update_option( 'jetonomy_activity_backfilled', true );
	}

	/**
	 * Handle one-click email unsubscribe via URL parameter.
	 */
	public function handle_email_unsubscribe(): void {
		if ( empty( $_GET['jetonomy_unsubscribe'] ) || empty( $_GET['uid'] ) ) {
			return;
		}

		$token   = sanitize_text_field( wp_unslash( $_GET['jetonomy_unsubscribe'] ) );
		$user_id = absint( $_GET['uid'] );
		$type    = sanitize_key( wp_unslash( $_GET['type'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-click email unsubscribe is authenticated by the signed token, not a nonce.
		$expires = isset( $_GET['jetonomy_unsub_exp'] ) ? absint( $_GET['jetonomy_unsub_exp'] ) : 0;

		if ( ! $user_id || ! $type ) {
			return;
		}

		// Verify the signed, time-limited token. Unsigned pre-1.5.0 links are no
		// longer honoured — see Notifier::verify_unsubscribe().
		if ( ! Notifications\Notifier::verify_unsubscribe( $user_id, $type, $token, $expires ) ) {
			wp_die( esc_html__( 'This unsubscribe link is invalid or has expired.', 'jetonomy' ), '', array( 'response' => 403 ) );
		}

		// Disable this notification type for the user.
		$profile = Models\UserProfile::find_by_user( $user_id );
		if ( $profile ) {
			$settings                                    = json_decode( $profile->settings ?? '{}', true ) ?: array();
			$settings['notifications'][ $type ]['email'] = false;
			// Must key on user_id: jt_user_profiles has no `id` column, so the base
			// Model::update() (WHERE id = ...) silently failed with "Unknown column
			// 'id'" and the unsubscribe never persisted — the link reported success
			// while the email flag stayed on.
			Models\UserProfile::update_profile( $user_id, array( 'settings' => wp_json_encode( $settings ) ) );
		}

		wp_die(
			esc_html__( 'You have been unsubscribed from these email notifications. You can re-enable them in your notification preferences.', 'jetonomy' ),
			esc_html__( 'Unsubscribed', 'jetonomy' ),
			array( 'response' => 200 )
		);
	}
}
