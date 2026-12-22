<?php
/*
 * Query logging, so the N+1 guards actually run.
 *
 * Without this, every "rendering N rows must issue zero extra queries" test
 * markTestSkipped()s — which reads green while protecting nothing. The
 * attachment batch-prime test was skipped for exactly that reason, and the
 * big-site rule (no per-row queries in a list) is precisely what it exists to
 * defend.
 */
if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

// Registered in phpunit.xml.dist <extensions>; must be loadable before the
// runner instantiates it, which is earlier than the WP test lib bootstraps.
require_once __DIR__ . '/class-memo-reset-extension.php';
require_once __DIR__ . '/class-coverage-extension.php';

$_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/tmp/wordpress-tests-lib';

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	echo "WordPress test library not found at {$_tests_dir}. Skipping integration tests.\n";
	define( 'JETONOMY_TESTING', true );
	define( 'ABSPATH', '/tmp/wordpress/' );
	define( 'JETONOMY_DIR', dirname( __DIR__ ) . '/' );
	return;
}

// PHPUnit Polyfills — required by WP test suite since WP 5.9.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/' );

require_once $_tests_dir . '/includes/functions.php';

// Tests never reach the live store. Without this, every CI job ran the free-key activation on admin_init as
// http://example.org, and each push sent dozens of activations to wbcomdesigns.com (2026-10-26).
define( 'JETONOMY_NO_LICENSE_PHONE_HOME', true );
// A fresh test database has never run Action Scheduler's post-store migration, so AS would pick its HybridStore,
// which has no atomic unique insert and so hid that a running copy blocks a unique one. Live sites use DBStore.
tests_add_filter( 'pre_option_action_scheduler_migration_status', static fn() => 'complete' );
tests_add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return in_array( $host, array( 'wbcomdesigns.com', 'updates.wbcomdesigns.com' ), true )
			? new WP_Error( 'jetonomy_tests_no_store', 'Tests do not call the live store.' )
			: $pre;
	},
	1,
	3
);

tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__ ) . '/jetonomy.php';

		// Load Pro plugin if present so tests/pro/* runs against a real Pro
		// stack. Set JETONOMY_TEST_SKIP_PRO=1 to force "free standalone" mode
		// even when Pro is checked out — used by `composer test:free` and the
		// matching CI job so the free plugin's behavior is verified in
		// isolation without having to move directories around.
		if ( getenv( 'JETONOMY_TEST_SKIP_PRO' ) ) {
			return;
		}

		$pro_path = dirname( __DIR__, 2 ) . '/jetonomy-pro/jetonomy-pro.php';
		if ( file_exists( $pro_path ) ) {
			require $pro_path;
			// Pro loads its journeys only under WP-CLI (maybe_load_cli), so without
			// this every tests/pro/cli/journeys test skipped as "Pro is not loaded".
			// Journeys are plain PHP with no WP_CLI coupling.
			foreach ( glob( dirname( $pro_path ) . '/includes/cli/journeys/*.php' ) ?: array() as $_journey ) {
				require_once $_journey;
			}
		}
	}
);

// `register_activation_hook` callbacks never fire under PHPUnit because no
// `activate_plugin()` event runs. Manually invoke the activation routine
// after WP finishes loading so dbDelta creates the `wptests_jt_*` tables
// (and Pro tables when present). Without this every integration test that
// touches a Jetonomy table fails with "Table doesn't exist".
tests_add_filter(
	'wp_loaded',
	function () {
		if ( class_exists( '\Jetonomy\Jetonomy' ) ) {
			\Jetonomy\Jetonomy::instance()->activate();
		}
		if ( ! getenv( 'JETONOMY_TEST_SKIP_PRO' ) && class_exists( '\Jetonomy_Pro\Jetonomy_Pro' ) ) {
			\Jetonomy_Pro\Jetonomy_Pro::instance()->activate();
		}
	},
	1
);

// Shared test fixtures / traits. There is no PSR-4 autoload for the
// `Jetonomy\Tests\*` namespace, and PHPUnit only loads *Test.php files, so
// any reusable trait or base class under a `Support/` dir must be required
// explicitly here before the test classes that `use` it are loaded.
// Two plain glob() calls rather than a GLOB_BRACE pattern — GLOB_BRACE is not
// defined on every PHP build (e.g. the Alpine PHP in the wp-env test container).
$_support_files = array_merge(
	glob( __DIR__ . '/unit/Support/*.php' ) ?: array(),
	glob( __DIR__ . '/pro/Support/*.php' ) ?: array()
);
foreach ( $_support_files as $_support_file ) {
	require_once $_support_file;
}

require $_tests_dir . '/includes/bootstrap.php';

/*
 * Run the suite at READ-COMMITTED.
 *
 * WP_UnitTestCase wraps every test in a transaction it rolls back, so under
 * MySQL's default REPEATABLE-READ the suite holds gap locks (a next-key lock
 * covers the range around each indexed row, not just the row) for the whole of
 * each test. That is what produced this suite's long-standing intermittent
 * failures: 4-7 "Deadlock found when trying to get lock" errors per run,
 * overwhelmingly on wptests_usermeta capability writes, each one killing an
 * unrelated test whose fixture happened to be mid-write. The failures moved
 * between runs, which reads as flaky product code and is not.
 *
 * Setting it here rather than on the server keeps the fix with the suite: it
 * travels with the repo instead of depending on how somebody's MySQL container
 * happened to be started. Measured on this machine: 4-7 deadlocks per run
 * before, 1-3 after.
 *
 * READ-COMMITTED is safe for this suite - the tests assert against their own
 * writes within a single connection, and nothing here depends on
 * repeatable-read semantics across statements.
 */
global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) ) {
	$wpdb->query( "SET SESSION transaction_isolation = 'READ-COMMITTED'" );
}

// Runtime coverage (CI and bin/local-ci.sh): record what the suite actually
// exercised when JETONOMY_COVERAGE_OUT names a file. See Coverage_Recorder.
if ( getenv( 'JETONOMY_COVERAGE_OUT' ) ) {
	require_once dirname( __DIR__ ) . '/includes/qa/class-coverage-recorder.php';
	\Jetonomy\QA\Coverage_Recorder::start( (string) getenv( 'JETONOMY_COVERAGE_OUT' ) );
}
