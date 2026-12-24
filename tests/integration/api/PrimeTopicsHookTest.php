<?php
/**
 * A page of one topic reaches jetonomy_prime_topics listeners as a list.
 *
 * WordPress unwraps an action's only argument when it is an array holding one object, so a forum
 * with a single discussion handed listeners the bare topic and the request died.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\API\Base_Controller;
use WP_UnitTestCase;

class PrimeTopicsHookTest extends WP_UnitTestCase {

	/**
	 * @dataProvider sizes
	 */
	public function test_listeners_get_a_list( int $size ): void {
		$topics = array();
		for ( $i = 1; $i <= $size; $i++ ) {
			$topics[] = (object) array(
				'id'       => $i,
				'space_id' => 1,
			);
		}
		$seen = array();
		add_action(
			'jetonomy_prime_topics',
			static function ( $list ) use ( &$seen ): void {
				$seen[] = $list;
			}
		);

		$controller = new class() extends Base_Controller {
			public function register_routes() {}
			public function enrich( array $posts ): array {
				return $this->enrich_viewer_state( $posts );
			}
		};
		$controller->enrich( $topics );

		$this->assertSame( array( $topics ), $seen );
	}

	public static function sizes(): array {
		return array( array( 1 ), array( 2 ) );
	}
}
