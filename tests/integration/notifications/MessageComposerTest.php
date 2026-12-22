<?php
/**
 * Notification sentences are rebuilt at read time in the READER's language.
 *
 * A row written while the site was in English reads in German for a member whose language is German; a row whose
 * topic or member is gone, or whose type cannot be rebuilt from the row, keeps the stored sentence. Each rebuilt
 * sentence must equal what the writer stored in the same language, so the composer cannot drift from Notifier.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\Subscription;
use Jetonomy\Notifications\Message_Composer;

class MessageComposerTest extends WP_UnitTestCase {

	private int $space;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->space = Space::create(
			array(
				'title'       => 'Composer',
				'slug'        => 'composer-' . uniqid(),
				'category_id' => Category::create(
					array(
						'name' => 'C',
						'slug' => 'c-' . uniqid(),
					)
				),
				'visibility'  => 'public',
			)
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'get_available_languages' );
		remove_all_filters( 'load_textdomain_mofile' );
		parent::tear_down();
	}

	private function user( string $login, string $locale = '' ): int {
		$id = self::factory()->user->create(
			array(
				'user_login'    => $login,
				'user_nicename' => $login,
				'display_name'  => ucfirst( $login ),
			)
		);
		if ( '' !== $locale ) {
			update_user_meta( $id, 'locale', $locale );
		}
		return $id;
	}

	private function row_for( int $user_id, string $type, string $object_type, int $object_id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}jt_notifications WHERE user_id = %d AND type = %s AND object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1", $user_id, $type, $object_type, $object_id ) );
		return $row ?: null;
	}

	/** A real vote row plus the event the notifier listens to (Vote::cast() commits, which would defeat the test's rollback). */
	private function vote( int $voter, int $post ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'jt_votes',
			array(
				'user_id'     => $voter,
				'object_type' => 'post',
				'object_id'   => $post,
				'value'       => 1,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		do_action( 'jetonomy_after_vote', 'post', $post, $voter, 1 );
	}

	/** Make de_DE a language WordPress may switch to, with the plugin's own German file. */
	private function allow_german(): void {
		add_filter( 'get_available_languages', static fn( $l ) => array_merge( (array) $l, array( 'de_DE' ) ) );
		// This checkout sits outside the test WordPress's plugins folder, so point the German file at the real one.
		add_filter( 'load_textdomain_mofile', static fn( $mo, $domain ) => 'jetonomy' === $domain && str_contains( (string) $mo, 'de_DE' ) ? JETONOMY_DIR . 'languages/jetonomy-de_DE.mo' : $mo, 10, 2 );
		$GLOBALS['wp_locale_switcher']->init();
	}

	/** @return array{0:int,1:int,2:int,3:int} post, reply, author, replier. */
	private function thread(): array {
		$author  = $this->user( 'cmp_author' );
		$replier = $this->user( 'cmp_replier' );
		$post    = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $author,
				'title'     => 'Thread title',
				'content'   => 'Body',
				'status'    => 'publish',
			)
		);
		$reply   = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $replier,
				'content'   => 'A reply',
				'status'    => 'publish',
			)
		);
		return array( $post, $reply, $author, $replier );
	}

	public function test_every_rebuilt_sentence_equals_what_the_writer_stored(): void {
		$sub       = $this->user( 'cmp_sub' );
		$follower  = $this->user( 'cmp_follower' );
		$author    = $this->user( 'cmp_author' );
		$replier   = $this->user( 'cmp_replier' );
		$parent_by = $this->user( 'cmp_parent' );
		Subscription::subscribe( $sub, 'space', $this->space );
		$post = (int) Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $author,
				'title'     => 'Thread title',
				'content'   => 'Body',
				'status'    => 'publish',
			)
		);
		Subscription::subscribe( $follower, 'post', $post );
		$parent = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $parent_by,
				'content'   => 'First',
				'status'    => 'publish',
			)
		);
		do_action( 'jetonomy_after_create_post', $post, $this->space, null );
		do_action( 'jetonomy_after_create_reply', $parent, $post, null );
		$reply = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $replier,
				'parent_id' => $parent,
				'content'   => 'Hi @cmp_sub',
				'status'    => 'publish',
			)
		);
		do_action( 'jetonomy_after_create_reply', $reply, $post, null );

		$checked = array();
		foreach ( array(
			array( $sub, 'new_post_in_sub', 'post', $post ),
			array( $author, 'reply_to_post', 'reply', $parent ),
			array( $follower, 'reply_to_post', 'reply', $reply ),
			array( $parent_by, 'reply_to_reply', 'reply', $reply ),
			array( $sub, 'mention', 'reply', $reply ),
		) as $case ) {
			$row = $this->row_for( ...$case );
			$this->assertNotNull( $row, "no {$case[1]} row written" );
			$this->assertSame( $row->message, Message_Composer::compose( $row ), "{$case[1]}: rebuilt sentence differs from the writer's" );
			$checked[] = $case[1];
		}

		// Votes, reactions, accepted answers, flag results, join requests.
		$this->vote( $follower, $post );
		$vote = $this->row_for( $author, 'vote_on_post', 'post', $post );
		$this->assertSame( $vote->message, Message_Composer::compose( clone $vote ), 'single vote' );
		$this->vote( $sub, $post );
		$vote = $this->row_for( $author, 'vote_on_post', 'post', $post );
		$this->assertStringContainsString( '2', $vote->message );
		$this->assertSame( $vote->message, Message_Composer::compose( clone $vote ), 'grouped votes' );

		do_action( 'jetonomy_pro_first_reaction', 'reply', $reply, $follower );
		$react = $this->row_for( $replier, 'reaction', 'reply', $reply );
		$this->assertSame( $react->message, Message_Composer::compose( $react ) );

		do_action( 'jetonomy_reply_accepted', $reply, $post );
		$acc = $this->row_for( $replier, 'accepted_answer', 'reply', $reply );
		$this->assertSame( $acc->message, Message_Composer::compose( $acc ) );
	}

	public function test_a_row_written_in_english_reads_in_german_for_a_german_member(): void {
		$this->allow_german();
		[ $post, $reply, $author, $replier ] = $this->thread();
		$follower                            = $this->user( 'cmp_de_follower', 'de_DE' );
		Subscription::subscribe( $follower, 'post', $post );
		$reply2 = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $replier,
				'content'   => 'Second',
				'status'    => 'publish',
			)
		);
		do_action( 'jetonomy_after_create_reply', $reply2, $post, null );

		$row = $this->row_for( $follower, 'reply_to_post', 'reply', $reply2 );
		$this->assertNotNull( $row );
		$this->assertSame( 'Cmp_replier replied in "Thread title"', $row->message, 'written in the site language (English)' );

		$list = Notification::list_for_user( $follower );
		$this->assertCount( 1, $list );
		$this->assertSame( 'Cmp_replier hat in „Thread title“ geantwortet', $list[0]->message, 'read in the member\'s German' );

		// An English member's view of the same row stays English (the topic author hears "your topic"); the stored column is untouched.
		$this->assertSame( 'Cmp_replier replied to your topic "Thread title"', Message_Composer::compose( (object) array_merge( (array) $row, array( 'user_id' => $author ) ) ) );
		$this->assertSame( 'Cmp_replier replied in "Thread title"', Notification::find( (int) $row->id )->message );
	}

	/** @covers-existing */
	public function test_the_language_is_put_back_after_reading(): void {
		$this->allow_german();
		[ $post, $reply, , $replier ] = $this->thread();
		$follower                     = $this->user( 'cmp_de_back', 'de_DE' );
		Subscription::subscribe( $follower, 'post', $post );
		$third = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $replier,
				'content'   => 'Third',
				'status'    => 'publish',
			)
		);
		do_action( 'jetonomy_after_create_reply', $third, $post, null );
		$before = determine_locale();
		Notification::list_for_user( $follower );
		$this->assertSame( $before, determine_locale() );
		$this->assertNotEmpty( $this->row_for( $follower, 'reply_to_post', 'reply', $third ) );
	}

	public function test_a_deleted_topic_or_member_keeps_the_stored_sentence(): void {
		$this->allow_german();
		[ $post, , , $replier ] = $this->thread();
		$follower               = $this->user( 'cmp_de_gone', 'de_DE' );
		Subscription::subscribe( $follower, 'post', $post );
		$reply = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $replier,
				'content'   => 'Fourth',
				'status'    => 'publish',
			)
		);
		do_action( 'jetonomy_after_create_reply', $reply, $post, null );
		$row = $this->row_for( $follower, 'reply_to_post', 'reply', $reply );
		$this->assertNotNull( $row );

		wp_delete_user( $replier );
		$this->assertSame( $row->message, Message_Composer::compose( clone $row ), 'actor gone' );

		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'jt_replies', array( 'id' => $reply ) );
		\wp_cache_flush();
		$this->assertSame( $row->message, Message_Composer::compose( clone $row ), 'reply gone' );
	}

	public function test_types_that_need_more_than_the_row_stay_on_the_stored_sentence(): void {
		$this->allow_german();
		$user = $this->user( 'cmp_de_fixed', 'de_DE' );
		foreach ( array( 'badge_earned', 'moderation', 'join_request_result', 'message', 'unknown_addon_type' ) as $type ) {
			$row = (object) array(
				'user_id'         => $user,
				'actor_id'        => 0,
				'actor_anonymous' => 0,
				'type'            => $type,
				'object_type'     => 'badge',
				'object_id'       => 3,
				'message'         => 'Stored ' . $type,
			);
			$this->assertSame( 'Stored ' . $type, Message_Composer::compose( $row ), $type );
		}
	}

	public function test_an_anonymous_actor_is_never_named(): void {
		[ $post, , $author ] = $this->thread();
		$row                 = (object) array(
			'user_id'         => $author,
			'actor_id'        => $author + 99,
			'actor_anonymous' => 1,
			'type'            => 'mention',
			'object_type'     => 'post',
			'object_id'       => $post,
			'message'         => 'x',
		);
		$this->assertSame( 'Anonymous mentioned you in "Thread title"', Message_Composer::compose( $row ) );
	}

	public function test_a_flag_result_reads_in_german(): void {
		$this->allow_german();
		$user = $this->user( 'cmp_de_flag', 'de_DE' );
		$row  = (object) array(
			'user_id'         => $user,
			'actor_id'        => 0,
			'actor_anonymous' => 0,
			'type'            => 'flag_resolved',
			'object_type'     => 'post',
			'object_id'       => 0,
			'message'         => 'Your report was reviewed. Thanks for helping keep the community healthy.',
		);
		$text = Message_Composer::compose( $row );
		$this->assertStringStartsWith( 'Deine Meldung wurde geprüft. Danke', $text );
	}

	public function test_the_email_is_composed_in_the_recipients_language(): void {
		$this->allow_german();
		[ $post, , $author, $replier ] = $this->thread();
		$follower                      = $this->user( 'cmp_de_mail', 'de_DE' );
		Subscription::subscribe( $follower, 'post', $post );
		$sent = array();
		add_filter(
			'pre_wp_mail',
			static function ( $pre, $atts ) use ( &$sent ) {
				$sent[] = $atts;
				return true;
			},
			10,
			2
		);
		// An English-language request writes the row and the email; the recipient is German.
		update_option(
			'jetonomy_settings',
			array(
				'notification_defaults' => array(
					'reply_to_post' => array(
						'web'   => true,
						'email' => true,
					),
				),
			) + (array) get_option(
				'jetonomy_settings',
				array()
			)
		);
		$fifth = (int) Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $replier,
				'content'   => 'Fifth',
				'status'    => 'publish',
			)
		);
		do_action( 'jetonomy_after_create_reply', $fifth, $post, null );
		$to_follower = array_values( array_filter( $sent, static fn( $a ) => (string) $a['to'] === get_userdata( $follower )->user_email ) );
		$this->assertNotEmpty( $to_follower, 'no email reached the follower' );
		$this->assertStringContainsString( 'geantwortet', $to_follower[0]['message'] . $to_follower[0]['subject'] );
		$this->assertStringNotContainsString( 'replied in', $to_follower[0]['message'] );
	}

	/** Basecamp 10626968735: a badge row stored with no sentence reads as the website shows it, not as empty text. */
	public function test_a_badge_row_with_no_stored_sentence_is_not_empty(): void {
		$user  = $this->user( 'badgeholder' );
		$empty = (object) array( 'user_id' => $user, 'type' => 'badge_earned', 'object_type' => 'badge', 'object_id' => 3, 'message' => '' );
		$this->assertSame( 'You earned a badge', Message_Composer::compose( $empty ) );

		$named = (object) array( 'user_id' => $user, 'type' => 'badge_earned', 'object_type' => 'badge', 'object_id' => 3, 'message' => 'You earned the Helper badge.' );
		$this->assertSame( 'You earned the Helper badge.', Message_Composer::compose( $named ), 'a stored sentence is kept' );
	}
}
