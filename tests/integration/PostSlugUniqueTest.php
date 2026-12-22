<?php
/**
 * Two topics never share a slug, even when both writers picked the same free slug
 * (two members posting one title at the same moment did, and one topic lost its URL).
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;

class PostSlugUniqueTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
	}

	public function test_a_second_create_with_the_same_slug_gets_its_own(): void {
		$space  = Space::create(
			array(
				'title'       => 'Slug space',
				'category_id' => Category::create( array( 'name' => 'Slug ' . uniqid() ) ),
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$author = self::factory()->user->create();
		$make   = static fn() => Post::create(
			array(
				'space_id'  => $space,
				'author_id' => $author,
				'title'     => 'Can I follow just two spaces?',
				'slug'      => 'can-i-follow-just-two-spaces', // What both racing requests had picked.
				'content'   => 'I only read two spaces.',
			)
		);

		$first  = $make();
		$second = $make();

		$this->assertSame( 'can-i-follow-just-two-spaces', Post::find( $first )->slug );
		$this->assertSame( 'can-i-follow-just-two-spaces-1', Post::find( $second )->slug );
		$this->assertSame( $first, (int) Post::find_by_slug( 'can-i-follow-just-two-spaces' )->id );
	}
}
