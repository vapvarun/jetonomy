<?php
/**
 * An anonymous reply accepted as the answer earns its author nothing, badges included: the custom-badge
 * "accepted answers" metric skips it, as points already do.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro\Extensions;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;

class BadgeAnonymousAcceptedTest extends WP_UnitTestCase {

	public function test_anonymous_accepted_answers_do_not_count_toward_badges(): void {
		if ( ! class_exists( \Jetonomy_Pro\Extensions\Custom_Badges\Extension::class ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		global $wpdb;
		Schema::create_tables();
		$cat    = Category::create( array( 'name' => 'BA', 'slug' => 'ba-' . uniqid() ) );
		$space  = Space::create( array( 'title' => 'Garden help', 'slug' => 'gh-' . uniqid(), 'category_id' => $cat ) );
		$asker  = self::factory()->user->create();
		$author = self::factory()->user->create();
		$post   = (int) Post::create( array( 'space_id' => $space, 'author_id' => $asker, 'title' => 'Basil over winter?', 'content' => 'How do you keep it alive?' ) );

		foreach ( array( 0, 1, 1 ) as $anonymous ) {
			$reply = (int) Reply::create( array( 'post_id' => $post, 'author_id' => $author, 'content' => 'A south window and less water.' ) );
			$wpdb->update( $wpdb->prefix . 'jt_replies', array( 'is_accepted' => 1, 'is_anonymous' => $anonymous ), array( 'id' => $reply ) );
		}

		$ext    = ( new \ReflectionClass( \Jetonomy_Pro\Extensions\Custom_Badges\Extension::class ) )->newInstanceWithoutConstructor();
		$metric = new \ReflectionMethod( $ext, 'get_metric_value' );
		$this->assertSame( 1, $metric->invoke( $ext, $author, (object) array(), 'accepted_answers' ), 'only the signed reply counts' );
	}
}
