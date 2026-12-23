<?php
namespace Jetonomy\Tests\Unit\Trust;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\UserProfile;
use Jetonomy\Models\Vote;
use Jetonomy\Trust\Reputation;

/**
 * Owner rule: an anonymous topic or reply earns or costs its author no points, so neither Top Members nor
 * the profile score points at who wrote it. Others' points on the same content are untouched.
 */
class AnonymousEarnsNoPointsTest extends WP_UnitTestCase {

	private int $space;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$cat         = Category::create( array( 'name' => 'AP', 'slug' => 'ap-' . uniqid() ) );
		$this->space = Space::create( array( 'title' => 'AP', 'slug' => 'ap-' . uniqid(), 'category_id' => $cat ) );
	}

	private function rep( int $user_id ): int {
		wp_cache_flush();
		return (int) ( UserProfile::find_by_user( $user_id )->reputation ?? 0 );
	}

	private function post( int $author, bool $anonymous ): int {
		$cb = static function ( $data ) use ( $anonymous ) {
			$data['is_anonymous'] = $anonymous ? 1 : 0;
			return $data;
		};
		add_filter( 'jetonomy_before_create_post', $cb );
		$id = Post::create( array( 'space_id' => $this->space, 'author_id' => $author, 'title' => 'Late shift swaps', 'content' => 'Who covers Friday?' ) );
		remove_filter( 'jetonomy_before_create_post', $cb );
		do_action( 'jetonomy_after_create_post', (int) $id, $this->space, null ); // As the REST create path fires it.
		return (int) $id;
	}

	public function test_an_anonymous_topic_and_its_votes_give_the_author_nothing(): void {
		$author = self::factory()->user->create();
		$voter  = self::factory()->user->create();
		UserProfile::find_or_create( $author );

		$post = $this->post( $author, true );
		$this->assertSame( 0, $this->rep( $author ), 'publishing' );

		Vote::record( $voter, 'post', $post, 1 );
		$this->assertSame( 0, $this->rep( $author ), 'an upvote' );

		Vote::record( $voter, 'post', $post, 1 ); // Retract: never takes away points it never gave.
		$this->assertSame( 0, $this->rep( $author ), 'a retracted upvote' );

		Vote::record( $voter, 'post', $post, -1 );
		$this->assertSame( 0, $this->rep( $author ), 'a downvote' );

		$this->assertSame( 0, Reputation::award( $author, 'post_removed', array( 'object_type' => 'post', 'object_id' => $post ) ), 'a penalty' );
	}

	public function test_an_anonymous_reply_and_its_accept_give_the_author_nothing(): void {
		$asker  = self::factory()->user->create();
		$author = self::factory()->user->create();
		UserProfile::find_or_create( $author );
		$post = $this->post( $asker, false );

		$cb = static function ( $data ) {
			$data['is_anonymous'] = 1;
			return $data;
		};
		add_filter( 'jetonomy_before_create_reply', $cb );
		$reply = (int) Reply::create( array( 'post_id' => $post, 'author_id' => $author, 'content' => 'I can take Friday.' ) );
		remove_filter( 'jetonomy_before_create_reply', $cb );
		do_action( 'jetonomy_after_create_reply', $reply, $post, null );

		$this->assertSame( 0, $this->rep( $author ), 'replying' );
		$this->assertSame( 0, Reputation::award( $author, 'reply_accepted', array( 'object_type' => 'reply', 'object_id' => $reply ) ), 'an accepted answer' );
		$this->assertSame( 0, $this->rep( $author ) );
	}

	/** @covers-existing The control: the same steps on a named topic do score, and only the anonymous author is skipped. */
	public function test_a_named_topic_still_scores_and_others_keep_their_points(): void {
		$author = self::factory()->user->create();
		$voter  = self::factory()->user->create();
		UserProfile::find_or_create( $author );

		$named = $this->post( $author, false );
		Vote::record( $voter, 'post', $named, 1 );
		$this->assertSame( Reputation::points_for( 'post_created' ) + Reputation::points_for( 'post_upvoted' ), $this->rep( $author ) );

		$anonymous = $this->post( $author, true );
		$this->assertSame( 5, Reputation::award( $voter, 'flag_validated', array( 'object_type' => 'post', 'object_id' => $anonymous ) ), 'someone else on the same topic' );
	}
}
