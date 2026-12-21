<?php
namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;

/**
 * WordPress ignores data-wp-init, data-wp-run, data-wp-watch and data-wp-router-region when they carry a suffix
 * (core interactivity index.js: warnSuffixNotSupported, printed only in debug builds), so a suffixed one never runs.
 * The topic page's reply poller was written data-wp-init--polling and never started (Basecamp 10593764516).
 */
class InteractivityDirectiveSuffixTest extends WP_UnitTestCase {

	public function test_no_source_uses_a_suffix_on_a_directive_that_takes_none(): void {
		$roots = array( JETONOMY_DIR . 'templates', JETONOMY_DIR . 'includes', JETONOMY_DIR . 'assets/js' );
		$pro   = dirname( JETONOMY_DIR ) . '/jetonomy-pro/';
		if ( is_dir( $pro ) ) {
			array_push( $roots, $pro . 'templates', $pro . 'includes', $pro . 'assets/js' );
		}

		$found = array();
		foreach ( array_filter( $roots, 'is_dir' ) as $root ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				$path = $file->getPathname();
				if ( ! preg_match( '/\.(php|js)$/', $path ) || str_ends_with( $path, '.min.js' ) ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
				if ( preg_match_all( '/data-wp-(?:init|run|watch|router-region)--[a-z0-9_-]+/i', (string) file_get_contents( $path ), $m ) ) {
					$found[] = str_replace( dirname( JETONOMY_DIR ) . '/', '', $path ) . ': ' . implode( ', ', array_unique( $m[0] ) );
				}
			}
		}

		$this->assertSame( array(), $found, 'Suffixed directives WordPress ignores' );
	}
}
