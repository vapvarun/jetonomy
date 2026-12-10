<?php
/**
 * Prove that our regression guards can actually fail.
 *
 * WHY THIS EXISTS
 * ---------------
 * A test suite reports what it ran, not what it proved. Three separate guards
 * shipped in 1.9.5 that could not fail on the bug they were written for:
 *
 *   R1  required the class file itself, then asserted the class existed.
 *   R2  regex-matched the stored database row, while the bug corrupted the
 *       value on the way OUT of the code, not on the way in.
 *   SM1 (as first drafted) asserted a 200, and the broken state returned 200.
 *
 * All three were green against the exact defect they guarded. That is worse
 * than having no guard: the bug then looks tested, and nobody revisits it.
 *
 * The only thing that distinguishes a guard from a comment that returns true
 * is watching it go red. This script does that mechanically: for each entry in
 * the registry it reintroduces the original bug, runs `wp jetonomy qa-actions`,
 * and requires that the named guard FAILS. A guard that stays green is
 * reported as a defect in the guard.
 *
 * USAGE
 *   php bin/check-guards-can-fail.php [--wp-path=/path/to/wp] [--only=DC1,SM2]
 *
 * Every mutation is reverted in a shutdown handler, so an interrupted run does
 * not leave the working tree modified. Run it against a dev site, never prod:
 * it edits plugin files in place for a few seconds at a time.
 *
 * @package Jetonomy
 */

declare( strict_types = 1 );

// ---------------------------------------------------------------------------
// Registry: one entry per guard. `find` must match exactly once.
// Adding a guard without adding its mutation here is how the rot starts again.
// ---------------------------------------------------------------------------
$plugin_dir = dirname( __DIR__ );
$pro_dir    = dirname( $plugin_dir ) . '/jetonomy-pro';

$mutations = [
	// Refusal journeys (qa-actions Phase 5). Each puts back a 2.0.2 bug.
	// RF2 (a decided request stays decided) is not registered: four layers
	// refuse it (the REST handler, approve(), settle() and its conditional
	// UPDATE), so no single mutation turns the journey red. The model layers
	// are pinned in SpacesIntegrityTest::test_a_decided_request_is_not_decided_again.
	[
		'guard' => 'RF4',
		'what'  => 'archived and locked spaces take new members again',
		'file'  => $plugin_dir . '/includes/models/class-space-member.php',
		'find'  => "if ( in_array( (string) ( \$space->status ?? 'active' ), array( 'archived', 'locked' ), true ) ) {",
		'to'    => "if ( false ) {",
	],
	// RF7 (single-use invite) is not registered: its race layer, the atomic
	// claim in InviteLink::use_invite(), sits behind is_valid(), so a
	// sequential journey cannot see it removed. SpacesIntegrityTest
	// ::test_the_last_invite_use_goes_to_one_person calls use_invite()
	// directly and fails if the claim stops checking for room.
	[
		'guard' => 'DC1',
		'what'  => 'Post::delete stops firing jetonomy_after_delete_post',
		'file'  => $plugin_dir . '/includes/models/class-post.php',
		'find'  => "do_action( 'jetonomy_after_delete_post', \$id );",
		'to'    => '/* guard-mutation */',
	],
	[
		'guard' => 'DC2',
		'what'  => 'trashing also fires the hard-delete hook',
		'file'  => $plugin_dir . '/includes/models/class-post.php',
		'find'  => "\tpublic static function update( int \$id, array \$data ): bool|\\WP_Error {\n\t\t\$data = self::sanitize_content_fields( \$data );",
		'to'    => "\tpublic static function update( int \$id, array \$data ): bool|\\WP_Error {\n\t\tdo_action( 'jetonomy_after_delete_post', \$id );\n\t\t\$data = self::sanitize_content_fields( \$data );",
	],
	[
		'guard' => 'DC3',
		'what'  => 'Reply::delete stops firing jetonomy_after_delete_reply',
		'file'  => $plugin_dir . '/includes/models/class-reply.php',
		'find'  => "do_action( 'jetonomy_after_delete_reply', \$id );",
		'to'    => '/* guard-mutation */',
	],
	[
		'guard' => 'SR2',
		'what'  => 'shortcode notices leak to logged-out visitors',
		'file'  => $plugin_dir . '/includes/class-shortcodes.php',
		'find'  => "\t\tif ( ! current_user_can( 'edit_posts' ) ) {\n\t\t\treturn '';\n\t\t}",
		'to'    => "\t\t/* guard-mutation */",
	],
	[
		'guard' => 'SM1',
		'what'  => 'sitemap serves HTML instead of XML (the 200-not-404 shape)',
		'file'  => $plugin_dir . '/includes/seo/class-sitemap-emitter.php',
		'find'  => "header( 'Content-Type: application/xml; charset=UTF-8' );",
		'to'    => "header( 'Content-Type: text/html; charset=UTF-8' );",
	],
	[
		'guard' => 'SM2',
		'what'  => 'sitemap claim demoted to priority 10, losing to AIOSEO',
		'file'  => $plugin_dir . '/includes/class-router.php',
		'find'  => "add_action( 'parse_request', array( \$this, 'claim_sitemap_request' ), 0 );",
		'to'    => "add_action( 'parse_request', array( \$this, 'claim_sitemap_request' ), 10 );",
	],
	[
		'guard' => 'MV1',
		'what'  => 'the picker goes back to one default page, so spaces past it are unreachable',
		'file'  => $plugin_dir . '/includes/api/class-spaces-controller.php',
		'find'  => "\t\t\t\t\$pagination['limit'],\n\t\t\t\t\$pagination['offset'],",
		'to'    => "\t\t\t\t20,\n\t\t\t\t0,",
	],
	[
		'guard' => 'R1',
		'what'  => 'nothing in the product requires Spam_Detector',
		'file'  => $pro_dir . '/includes/cli/journeys/class-ai-journey.php',
		'find'  => "\t\t\$detector_file = \\JETONOMY_PRO_DIR . 'includes/extensions/ai/class-spam-detector.php';\n\t\tif ( is_readable( \$detector_file ) ) {\n\t\t\trequire_once \$detector_file;\n\t\t}",
		'to'    => "\t\t/* guard-mutation */",
	],
	[
		'guard' => 'R2',
		'what'  => 'digest timestamp truncated back to the year',
		'file'  => $pro_dir . '/includes/cli/journeys/class-email-digest-journey.php',
		'find'  => "\$ts = strtotime( \$latest . ' UTC' );\n\t\treturn ( false !== \$ts && \$ts > 0 ) ? \$ts : null;",
		'to'    => "\$ts = (int) \$latest;\n\t\treturn \$ts > 0 ? \$ts : null;",
	],
];

// ---------------------------------------------------------------------------

$opts     = getopt( '', [ 'wp-path::', 'only::' ] );
$wp_path  = $opts['wp-path'] ?? dirname( $plugin_dir, 3 );
$only     = isset( $opts['only'] ) ? array_map( 'trim', explode( ',', (string) $opts['only'] ) ) : [];
$restore  = [];

// Revert on ANY exit path, including a fatal or Ctrl-C.
register_shutdown_function(
	static function () use ( &$restore ) {
		foreach ( $restore as $file => $original ) {
			file_put_contents( $file, $original );
		}
	}
);

echo "== guards must be able to fail ==\n\n";

$bad = [];
$ok  = [];

foreach ( $mutations as $m ) {
	if ( $only && ! in_array( $m['guard'], $only, true ) ) {
		continue;
	}

	if ( ! is_file( $m['file'] ) ) {
		printf( "  %-5s SKIP           %s not present\n", $m['guard'], basename( $m['file'] ) );
		continue;
	}

	$source = (string) file_get_contents( $m['file'] );
	$hits   = substr_count( $source, $m['find'] );

	if ( 1 !== $hits ) {
		// The code moved. That is a real problem: the mutation no longer
		// reintroduces the bug, so this guard is unverified from here on.
		printf( "  %-5s STALE          mutation target matched %d times, expected 1\n", $m['guard'], $hits );
		$bad[] = $m['guard'] . ' (stale mutation)';
		continue;
	}

	$restore[ $m['file'] ] = $source;
	file_put_contents( $m['file'], str_replace( $m['find'], $m['to'], $source ) );

	$lint = 0;
	exec( 'php -l ' . escapeshellarg( $m['file'] ) . ' 2>&1', $lint_out, $lint );

	// Run the suite, and if the guard stayed green, run it ONCE more before
	// accusing it.
	//
	// Why: a guard that asserts over HTTP is judged in a different process from
	// the one this script mutates the file in. That process can still be serving
	// the pre-mutation code for a beat - a warm opcache with the default two
	// second revalidate window, a php -S worker pool, a cached response. The
	// mutation is then simply not live yet, the guard correctly stays green, and
	// this script reports a working guard as defective.
	//
	// That is not hypothetical. SM1 failed and passed on the same commit in two
	// CI runs minutes apart, while passing three for three locally. A harness
	// whose whole claim is "a guard that cannot fail is worse than no guard"
	// cannot itself return a coin flip: the first false accusation teaches
	// everyone to re-run it, and from then on a real defect gets re-run away too.
	//
	// A structurally blind guard - the thing this exists to catch - stays green
	// on every attempt, so the retry costs it nothing. The wait is only paid on
	// the path that was about to fail the build.
	$out  = [];
	$code = 0;
	$joined = '';
	$failed = false;

	if ( 0 === $lint ) {
		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$out  = [];
			$code = 0;
			exec(
				'cd ' . escapeshellarg( $wp_path ) . ' && wp jetonomy qa-actions 2>&1',
				$out,
				$code
			);

			$joined = implode( "\n", $out );
			$failed = (bool) preg_match( '/FAIL\s+' . preg_quote( $m['guard'], '/' ) . ':/', $joined );

			if ( $failed ) {
				break;
			}

			// Past any plausible revalidate window before the second look.
			if ( 1 === $attempt ) {
				sleep( 3 );
			}
		}
	}

	file_put_contents( $m['file'], $source );
	unset( $restore[ $m['file'] ] );
	// A guard that SKIPPED did not get the chance to fail - the fixtures it
	// needs were not present. Reporting that as "cannot fail" is a false
	// accusation, and reporting it as proven is worse. It is inconclusive, and
	// inconclusive is a failure of this check: an unexercised guard protects
	// nothing, so the run must not go green on it.
	$skipped = (bool) preg_match( '/SKIP\s+' . preg_quote( $m['guard'], '/' ) . ':/', $joined );

	if ( 0 !== $lint ) {
		printf( "  %-5s INVALID        mutation broke syntax, cannot conclude\n", $m['guard'] );
		$bad[] = $m['guard'] . ' (mutation invalid)';
	} elseif ( $failed ) {
		printf( "  %-5s ok             went red on: %s\n", $m['guard'], $m['what'] );
		$ok[] = $m['guard'];
	} elseif ( $skipped ) {
		printf( "  %-5s UNEXERCISED    skipped for want of fixtures, so it proved nothing\n", $m['guard'] );
		$bad[] = $m['guard'] . ' (skipped - seed the fixtures it needs)';
	} else {
		printf( "  %-5s CANNOT FAIL    stayed green with: %s\n", $m['guard'], $m['what'] );
		$bad[] = $m['guard'];
	}
}

echo "\n";
printf( "  %d guard(s) proven, %d defective\n", count( $ok ), count( $bad ) );

if ( $bad ) {
	echo "\nThese guards did not prove they can fail:\n";
	foreach ( $bad as $g ) {
		echo "  - {$g}\n";
	}
	echo "\nA guard that cannot fail is worse than no guard: the bug looks tested.\n";
	exit( 1 );
}

echo "  every registered guard fails when its bug returns.\n";
exit( 0 );
