<?php
/**
 * Never-fatal gate: setAccessible() and calls into optional PHP extensions.
 *
 * 1. A setAccessible call anywhere in the plugin's PHP (every top-level folder
 *    below, plus tests/) fails: a no-op since PHP 8.1 and deprecated in 8.5
 *    (reflection reaches private members without it). Matched on TOKENS, so a
 *    newline or a comment between the name and the parenthesis cannot hide it.
 * 2. Extension calls: the family gate bin/lib/extension-guard-check.php, an
 *    identical copy of MediaVerse's (change the canonical file and copy it into
 *    each plugin; `diff` them). Its self-test runs first, then it scans the
 *    plugin's top-level PHP files and EVERY top-level folder that holds PHP
 *    (derived here, so a new folder cannot slip past). Blind spots:
 *    calls through a variable or a string ($f(), call_user_func( 'mb_...' ))
 *    cannot be caught. Not scanned on purpose: libs/, vendor/ (third-party,
 *    fixed upstream), bin/, tools/, tests/ (developer tooling), build/, dist/,
 *    node_modules/. Exception: tests/ is still scanned for setAccessible.
 *
 * Usage: php bin/check-never-fatal.php [plugin-dir]   (default: this plugin)
 *
 * @package Jetonomy
 */

$root  = rtrim( $argv[1] ?? dirname( __DIR__ ), '/' );
$lib   = __DIR__ . '/lib/extension-guard-check';
$found = array();

// Third-party or developer-tooling folders the gate does not own.
$skip = array( 'libs', 'vendor', 'bin', 'tools', 'tests', 'build', 'dist', 'node_modules' );

$has_php = static function ( string $dir ): bool {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		if ( 'php' === $f->getExtension() ) {
			return true;
		}
	}
	return false;
};

// Every top-level folder holding PHP, minus the skip list: a new folder is scanned with no edit here.
$dirs = array();
foreach ( (array) glob( "$root/*", GLOB_ONLYDIR ) as $d ) {
	$name = basename( $d );
	if ( ! in_array( $name, $skip, true ) && $has_php( $d ) ) {
		$dirs[] = $name;
	}
}
sort( $dirs );

foreach ( array_merge( $dirs, array( 'tests' ) ) as $dir ) {
	if ( ! is_dir( "$root/$dir" ) ) {
		continue;
	}
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		if ( 'php' !== $f->getExtension() ) {
			continue;
		}
		$tokens = token_get_all( (string) file_get_contents( $f->getPathname() ) );
		foreach ( $tokens as $i => $t ) {
			if ( ! is_array( $t ) || T_STRING !== $t[0] || 'setaccessible' !== strtolower( $t[1] ) ) {
				continue;
			}
			// Next significant token must be "(": skips whitespace and comments.
			for ( $j = $i + 1; isset( $tokens[ $j ] ) && is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ); $j++ ) {
				continue;
			}
			if ( isset( $tokens[ $j ] ) && '(' === $tokens[ $j ] ) {
				$found[] = substr( $f->getPathname(), strlen( $root ) + 1 ) . ':' . $t[2] . ' setAccessible() (no-op since PHP 8.1, deprecated in 8.5)';
			}
		}
	}
}

$run = static function ( string $cmd ) use ( &$found ): void {
	exec( $cmd . ' 2>&1', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- dev CLI gate.
	if ( 0 !== $code ) {
		$found = array_merge( $found, $out ? $out : array( "failed: $cmd" ) );
	}
};
$run( 'php ' . escapeshellarg( "$lib.test.php" ) );
$run( 'php ' . escapeshellarg( "$lib.php" ) . ' ' . escapeshellarg( $root ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $dirs ) ) );

if ( $found ) {
	fwrite( STDERR, implode( "\n", $found ) . "\n\nnever-fatal: " . count( $found ) . " problem(s).\n" );
	exit( 1 );
}
echo "never-fatal: OK\n";
