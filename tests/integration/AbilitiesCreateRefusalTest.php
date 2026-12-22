<?php
/**
 * jetonomy_ability_create_refusal: an extension that guards the topic and space forms refuses the matching ability
 * too, and nothing is created.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use WP_Error;
use WP_UnitTestCase;

class AbilitiesCreateRefusalTest extends WP_UnitTestCase {

	private int $space;

	public function set_up(): void {
		parent::set_up();
		$cat         = (int) Category::create(
			array(
				'name' => 'Refusal',
				'slug' => 'refusal-' . uniqid(),
			)
		);
		$this->space = (int) Space::create(
			array(
				'title'       => 'Refusal space',
				'slug'        => 'refusal-space-' . uniqid(),
				'category_id' => $cat,
				'visibility'  => 'public',
				'join_policy' => 'open',
				'author_id'   => 1,
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function topic( string $title ) {
		return ( new \Jetonomy\Abilities() )->execute_create_post(
			array(
				'space_id' => $this->space,
				'title'    => $title,
				'content'  => '<p>Body of the topic.</p>',
			)
		);
	}

	public function test_a_refusal_stops_the_topic_and_the_space(): void {
		$seen   = array();
		$refuse = static function ( $refusal, $kind, $space_id ) use ( &$seen ) {
			$seen[] = array( $kind, $space_id );
			return new WP_Error( 'qa_fields_required', 'Fill the required fields.', array( 'status' => 400 ) );
		};
		add_filter( 'jetonomy_ability_create_refusal', $refuse, 10, 3 );
		$title = 'Refused topic ' . uniqid();
		$topic = $this->topic( $title );
		$space = ( new \Jetonomy\Abilities() )->execute_create_space( array( 'title' => 'Refused space ' . uniqid() ) );
		remove_filter( 'jetonomy_ability_create_refusal', $refuse, 10 );

		$this->assertWPError( $topic );
		$this->assertSame( 'qa_fields_required', $topic->get_error_code() );
		$this->assertWPError( $space );
		$this->assertSame( array( array( 'post', $this->space ), array( 'space', null ) ), $seen, 'the filter is told what is being made, and where' );
		$this->assertNull( Post::find_by_slug( sanitize_title( $title ) ), 'a refused topic is not created' );
	}

	/** @covers-existing The allowed path, which worked before the filter existed. */
	public function test_no_refusal_creates_the_topic(): void {
		$title = 'Allowed topic ' . uniqid();
		$made  = $this->topic( $title );
		$this->assertNotWPError( $made );
		$this->assertNotNull( Post::find_by_slug( sanitize_title( $title ) ) );
	}
}
