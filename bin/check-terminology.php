<?php
/**
 * Fail on translatable strings that hardcode a terminology noun.
 *
 * Owners rename Space / Topic / Reply / Member / Category under Settings ->
 * Terminology, and the docs promise the rename applies everywhere. A string
 * like __( 'Delete this space' ) silently ignores it. User-facing text must
 * build the noun from \Jetonomy\jetonomy_label() / count_label() in PHP, or
 * window.jetonomyLabels in JS.
 *
 * Second rule: an owner label (%s) must not follow a word that has to agree
 * with it in gendered languages: "this %s", "New %s", "My %s", "All %s".
 * German, French, Spanish, Italian, Portuguese and Russian inflect that word
 * by the noun's gender, which the owner can change by renaming the label.
 * Reword so the label is not needed ("You cannot post here.") or follows a
 * verb ("Create %s").
 *
 * A line that genuinely must keep the default word (the label defaults
 * themselves, block names fixed in block.json, space ROLE names) carries
 * `jt-terms-ok: <reason>` on the same line or the line above.
 *
 * Usage: php bin/check-terminology.php [--root=<plugin dir>] [--gendered-only] [file-or-dir ...]
 *   default: includes templates jetonomy.php assets/js
 *   --root          check another plugin (Jetonomy Pro passes its own folder).
 *   --gendered-only run only the second rule (Pro, whose nouns are not yet covered).
 *
 * @package Jetonomy
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- CLI tool, no WordPress loaded.

$root          = dirname( __DIR__ );
$gendered_only = false;
$paths         = array();
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( str_starts_with( $arg, '--root=' ) ) {
		$root = rtrim( substr( $arg, 7 ), '/' );
	} elseif ( '--gendered-only' === $arg ) {
		$gendered_only = true;
	} else {
		$paths[] = $arg;
	}
}
if ( ! $paths ) {
	$paths = array( 'includes', 'templates', 'jetonomy.php', 'assets/js' );
}

// Not user-facing, or text fixed outside our control.
$skip = array(
	'includes/cli/',          // WP-CLI output for developers.
	'includes/qa/',           // QA harness.
	'includes/db/',           // Schema and migrations.
	'includes/class-abilities.php',     // Abilities API schemas for AI agents and integrations (machine-facing).
	'includes/class-route-abilities.php', // Same: route abilities' schemas.
	'assets/js/blocks-editor.js',       // Block names/descriptions mirror static block.json.
	'assets/js/compose-topic-block.js', // Same: block editor registration.
);

$nouns = '/\b(spaces?|topics?|repl(?:y|ies)|members?|categor(?:y|ies))\b/i';
// wp-admin also says "post" for what the product calls a topic ("Total Posts",
// "Posts Per Page"), which the owner's Topic label never reached. Checked in
// includes/admin/ only: elsewhere "post" is mostly the verb or a WordPress post.
$admin_nouns = '/\b(spaces?|topics?|repl(?:y|ies)|members?|categor(?:y|ies)|posts?)\b/i';
// Matched against the whole file, so a call whose string starts on the next
// line (`_n(\n 'text'`) is still seen. /s lets `.` cross escaped newlines.
$php    = '/\b(?:__|_e|_x|_ex|_n|_nx|esc_html__|esc_html_e|esc_html_x|esc_attr__|esc_attr_e|esc_attr_x)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s';
$js     = '/\b(?:__|_x|_n)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s';
$plural = '/\b_nx?\(\s*([\'"])(?:\\\\.|(?!\1).)*\1\s*,\s*([\'"])((?:\\\\.|(?!\2).)*)\2/s';

$files = array();
foreach ( $paths as $p ) {
	$abs = $root . '/' . ltrim( $p, '/' );
	if ( is_file( $abs ) ) {
		$files[] = $abs;
	} elseif ( is_dir( $abs ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$files[] = $f->getPathname();
		}
	}
}

// A placeholder right after a word that must agree with the noun.
$gendered = '/\\b(?:this|new|my|all)\\s+%(?:\\d+\\$)?s/i';

$hits        = array();
$gender_hits = array();
foreach ( $files as $file ) {
	$rel = ltrim( substr( $file, strlen( $root ) ), '/' );
	$ext = pathinfo( $file, PATHINFO_EXTENSION );
	if ( ! in_array( $ext, array( 'php', 'js' ), true ) || str_ends_with( $rel, '.min.js' ) || str_contains( $rel, 'node_modules/' ) || str_contains( $rel, 'vendor/' ) ) {
		continue;
	}
	foreach ( $skip as $s ) {
		if ( str_starts_with( $rel, $s ) ) {
			continue 2;
		}
	}
	$src   = (string) file_get_contents( $file );
	$lines = explode( "\n", $src );
	$found = array(); // [ offset, text ] of every singular and plural string.
	preg_match_all( 'js' === $ext ? $js : $php, $src, $m, PREG_OFFSET_CAPTURE );
	foreach ( $m[2] as $g ) {
		$found[] = $g;
	}
	preg_match_all( $plural, $src, $m, PREG_OFFSET_CAPTURE );
	foreach ( $m[3] as $g ) {
		$found[] = $g;
	}
	$file_nouns = str_starts_with( $rel, 'includes/admin/' ) ? $admin_nouns : $nouns;
	foreach ( $found as list( $text, $offset ) ) {
		$noun   = ! $gendered_only && preg_match( $file_nouns, $text );
		$gender = preg_match( $gendered, $text );
		if ( ! $noun && ! $gender ) {
			continue;
		}
		$i = substr_count( $src, "\n", 0, $offset ); // 0-based line of the string itself.
		if ( str_contains( $lines[ $i ], 'jt-terms-ok' ) || ( $i > 0 && str_contains( $lines[ $i - 1 ], 'jt-terms-ok' ) ) ) {
			continue;
		}
		$where = sprintf( '%s:%d: %s', $rel, $i + 1, trim( $text ) );
		if ( $noun ) {
			$hits[] = $where;
		}
		if ( $gender ) {
			$gender_hits[] = $where;
		}
	}
}

if ( $gender_hits ) {
	echo "Owner label after this / new / my / all, which gendered languages cannot translate (reword so the label is not needed or follows a verb; mark a proper name with jt-terms-ok: <reason>):\n";
	echo implode( "\n", $gender_hits ), "\n";
	echo count( $gender_hits ), " string(s).\n";
}
if ( $hits ) {
	echo "Hardcoded terminology nouns (use jetonomy_label() / count_label() or window.jetonomyLabels; mark a true exception with jt-terms-ok: <reason>):\n";
	echo implode( "\n", $hits ), "\n";
	echo count( $hits ), " string(s).\n";
}
if ( $hits || $gender_hits ) {
	exit( 1 );
}
echo $gendered_only ? "OK: no label after this / new / my / all.\n" : "OK: no hardcoded terminology nouns and no label after this / new / my / all.\n";
