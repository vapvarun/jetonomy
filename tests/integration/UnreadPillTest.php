<?php
/**
 * The "New" pill on a topic card: a reply by someone else since the viewer last opened the topic.
 *
 * The 2.1.0 view compared against `last_reply_id`, a column `jt_posts` does not have, so the pill never rendered.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\ReadStatus;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;

class UnreadPillTest extends WP_UnitTestCase {

	private int $space;
	private int $author;
	private int $viewer;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$cat          = Category::create( array( 'name' => 'Unread ' . uniqid() ) );
		$this->space  = Space::create(
			array(
				'title'       => 'Unread space',
				'category_id' => $cat,
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$this->author = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	private function topic(): int {
		return Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $this->author,
				'title'     => 'Topic ' . uniqid(),
				'content'   => 'Body',
				'type'      => 'topic',
			)
		);
	}

	private function reply( int $post, int $by ): int {
		return Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $by,
				'content'   => 'A reply',
			)
		);
	}

	/** Visit and reply times share a clock second in a test, so place them explicitly. */
	private function stamp( int $post, string $visited, string $replied ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jt_read_status', array( 'updated_at' => $visited ), array( 'user_id' => $this->viewer, 'post_id' => $post ) );
		$wpdb->update( $wpdb->prefix . 'jt_posts', array( 'last_reply_at' => $replied ), array( 'id' => $post ) );
		Post::bust_cache( $post );
	}

	private function unread( int $post ): bool {
		return isset( ReadStatus::unread_post_ids( $this->viewer, array( Post::find( $post ) ) )[ $post ] );
	}

	public function test_a_reply_after_the_visit_flags_the_topic(): void {
		$post = $this->topic();
		$this->reply( $post, $this->other );
		ReadStatus::mark_read( $this->viewer, $post, 0 );

		$this->reply( $post, $this->other );
		$this->stamp( $post, '2026-01-01 10:00:00', '2026-01-01 10:05:00' );

		$this->assertTrue( $this->unread( $post ) );
	}

	public function test_opening_the_topic_clears_it(): void {
		$post = $this->topic();
		$this->reply( $post, $this->other );
		ReadStatus::mark_read( $this->viewer, $post, 0 );
		$this->stamp( $post, '2026-01-01 10:00:00', '2026-01-01 10:05:00' );
		$this->assertTrue( $this->unread( $post ) );

		$this->stamp( $post, '2026-01-01 10:06:00', '2026-01-01 10:05:00' );
		$this->assertFalse( $this->unread( $post ) );
	}

	public function test_a_topic_never_opened_is_not_flagged(): void {
		$post = $this->topic();
		$this->reply( $post, $this->other );

		$this->assertFalse( $this->unread( $post ) );
	}

	public function test_the_viewers_own_reply_does_not_flag_it(): void {
		$post = $this->topic();
		ReadStatus::mark_read( $this->viewer, $post, 0 );
		$this->reply( $post, $this->viewer );
		$this->stamp( $post, '2026-01-01 10:00:00', '2026-01-01 10:05:00' );

		$this->assertSame( $this->viewer, (int) Post::find( $post )->last_reply_by );
		$this->assertFalse( $this->unread( $post ) );
	}

	public function test_a_reply_records_who_wrote_it(): void {
		$post = $this->topic();
		$this->reply( $post, $this->other );

		$this->assertSame( $this->other, (int) Post::find( $post )->last_reply_by );
	}

	public function test_the_card_renders_the_pill_for_a_primed_list(): void {
		wp_set_current_user( $this->viewer );
		$post = $this->topic();
		$this->reply( $post, $this->other );
		ReadStatus::mark_read( $this->viewer, $post, 0 );
		$this->stamp( $post, '2026-01-01 10:00:00', '2026-01-01 10:05:00' );

		\Jetonomy\prime_post_cards( array( Post::find( $post ) ) );
		ob_start();
		\Jetonomy\Template_Loader::partial( 'post-card', array( 'post' => Post::find( $post ) ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'jt-unread-pill', $html );
	}
}
