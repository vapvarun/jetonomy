<?php
/**
 * A page number read from the URL is 1 or more, whatever it holds.
 *
 * `max( 1, absint( $v ) )` dropped the sign, so ?paged=-3 opened page 3. page_number() is the one reader.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use function Jetonomy\page_number;

defined( 'ABSPATH' ) || exit;

class PageNumberTest extends WP_UnitTestCase {

	/**
	 * @dataProvider values
	 *
	 * @param mixed $raw      Request value.
	 * @param int   $expected Page.
	 */
	public function test_every_value_becomes_a_page( $raw, int $expected ): void {
		$this->assertSame( $expected, page_number( $raw ) );
	}

	/** @return array<string,array{0:mixed,1:int}> */
	public function values(): array {
		return array(
			'plain'            => array( '4', 4 ),
			'int'              => array( 2, 2 ),
			'negative'         => array( '-3', 1 ),
			'zero'             => array( '0', 1 ),
			'missing'          => array( null, 1 ),
			'junk'             => array( 'abc', 1 ),
			'array'            => array( array( '3' ), 1 ),
			'decimal'          => array( '2.9', 2 ),
			'negative decimal' => array( '-0.5', 1 ),
		);
	}

	public function test_list_page_ignores_a_negative_pg(): void {
		$_GET['pg'] = '-3';
		$this->assertSame( 1, \Jetonomy\list_page() );
		unset( $_GET['pg'] );
	}

	public function test_no_list_reads_its_page_through_absint(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$src = (string) file_get_contents( $file->getPathname() );
				if ( preg_match( '/absint\(\s*(?:wp_unslash\(\s*)?\$_(?:GET|POST|REQUEST)\[\s*\'(?:paged|pg|page|jt_page)\'/', $src ) ) {
					$found[] = str_replace( $root . '/', '', $file->getPathname() );
				}
			}
		}
		$this->assertSame( array(), $found, 'A page number read through absint() turns -3 into page 3. Use \Jetonomy\page_number().' );
	}
}
