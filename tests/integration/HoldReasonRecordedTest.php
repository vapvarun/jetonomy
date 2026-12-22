<?php
/**
 * Every automatic hold says why in the queue: a space that reviews new posts, or a moderation rule (recorded when the
 * held row is written). A moderator's later decision outranks the recorded reason.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Moderation\Moderation_Service;
use Jetonomy\Permissions\Capabilities;

class HoldReasonRecordedTest extends WP_UnitTestCase {

	private int $admin;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$account      = new \WP_User( $this->admin );
		foreach ( Capabilities::all() as $cap ) {
			$account->add_cap( $cap );
		}
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_check_content' );
		parent::tear_down();
	}

	private function space( bool $review ): int {
		return (int) Space::create(
			array(
				'title'      => 'Hold reasons ' . uniqid(),
				'slug'       => 'hold-' . uniqid(),
				'visibility' => 'public',
				'settings'   => wp_json_encode( array( 'require_approval' => $review ) ),
			),
			$this->admin
		);
	}

	/** Screen and store a topic the way every create path does. */
	private function held_topic( int $space ): int {
		$data     = array(
			'space_id'  => $space,
			'author_id' => $this->author,
			'title'     => 'Where do I find the meetup schedule?',
			'content'   => 'I joined last week and cannot find it.',
		);
		$screened = Moderation_Service::screen_new_content( 'post', $data, $space, $this->author );
		$this->assertSame( 'pending', $screened['status'], 'fixture: the topic is held' );
		return (int) Post::create( $data + array( 'status' => $screened['status'] ) );
	}

	public function test_a_space_that_reviews_new_posts_says_so(): void {
		$post = $this->held_topic( $this->space( true ) );

		$this->assertStringContainsString( 'this space reviews new topics', Moderation_Service::held_notes( 'post', array( $post ) )[ $post ] ?? '' );
		$this->assertSame( 'This space reviews new topics before they appear.', Moderation_Service::held_notes( 'post', array( $post ), 'author' )[ $post ] ?? '' );
	}

	public function test_a_rule_hold_names_the_kind_of_rule(): void {
		add_filter(
			'jetonomy_check_content',
			static function () {
				Moderation_Service::hold_because( 'rule', 'link_limit' ); // What Pro's moderation rules do.
				return 'hold';
			}
		);
		$post = $this->held_topic( $this->space( false ) );

		$this->assertSame( 'Held by a moderation rule: it has more links than the community allows.', Moderation_Service::held_notes( 'post', array( $post ) )[ $post ] ?? '' );
	}

	public function test_a_moderators_later_hold_carries_no_automatic_reason(): void {
		$post = $this->held_topic( $this->space( true ) );
		Moderation_Service::set_object_status( $this->admin, 'post', $post, 'approve' );
		Moderation_Service::set_object_status( $this->admin, 'post', $post, 'hold' );

		$this->assertArrayNotHasKey( $post, Moderation_Service::held_notes( 'post', array( $post ) ) );
	}
}
