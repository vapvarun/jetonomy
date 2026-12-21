<?php
/**
 * Notification sentence composer.
 *
 * A notification row stores who did what to which object (type, actor, object) next to a `message` written at
 * send time, in whatever language the request that fired it was in. Every reader (bell, REST, notifications page,
 * push, instant email, the BuddyNext bridge) goes through compose() instead, which rebuilds the sentence from the
 * row inside the READER's language. A row whose object or actor is gone, a type that cannot be rebuilt from the
 * row alone, or a locale that has no translation all return the stored message untouched, so old rows keep
 * rendering exactly as before and nothing needs migrating.
 *
 * The strings below are the same msgids the writers in Notifier / Mentions use, so translations are shared.
 * tests/integration/notifications/MessageComposerTest.php checks each rebuilt sentence equals what the writer stored.
 *
 * Types that stay on the stored message (their text needs data the row does not hold): badge_earned (trust level
 * vs custom badge name share one type), moderation (the action taken), join_request_result (approved vs declined),
 * message (private message preview). Pro adds its own through the `jetonomy_notification_message` filter.
 *
 * @package Jetonomy
 * @since   2.2.0
 */

namespace Jetonomy\Notifications;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\Vote;

/**
 * Rebuilds a notification sentence at read time, in the reader's language.
 */
class Message_Composer {

	/**
	 * Rewrite `message` on every row to the reader's language, once per row.
	 *
	 * Per row this reads the object (topic, reply, space) by primary key; callers pass one page (20-50 rows) and
	 * the models cache by id, so a page costs a handful of lookups, not a query per sentence.
	 *
	 * @param object[] $rows Notification rows (user_id, actor_id, actor_anonymous, type, object_type, object_id, message).
	 * @return object[] The same rows.
	 */
	public static function apply( array $rows ): array {
		foreach ( $rows as $row ) {
			if ( is_object( $row ) ) {
				$row->message = self::compose( $row );
			}
		}
		return $rows;
	}

	/**
	 * The sentence for one row, in the language of the member it is for.
	 *
	 * Safe to call twice on one row: the first call marks it, the second returns the same text.
	 *
	 * @param object $row Notification row.
	 * @return string Composed sentence, or the stored message when it cannot be rebuilt.
	 */
	public static function compose( object $row ): string {
		$stored = (string) ( $row->message ?? '' );
		if ( ! empty( $row->jt_composed ) ) {
			return $stored;
		}
		$row->jt_composed = true;

		$user_id = (int) ( $row->user_id ?? 0 );
		if ( $user_id <= 0 || empty( $row->type ) ) {
			return $stored;
		}

		$text = \Jetonomy\in_user_locale(
			$user_id,
			static function () use ( $row ): ?string {
				$text = self::build( $row );

				/**
				 * Rebuild the sentence of a notification type this plugin does not know (a Pro or add-on type).
				 *
				 * Runs inside the recipient's language. Return the sentence, or null to keep the stored message.
				 *
				 * @since 2.2.0
				 * @param string|null $text Sentence built by Jetonomy, or null when the type is not one of its own.
				 * @param object      $row  Notification row (user_id, actor_id, actor_anonymous, type, object_type, object_id, message).
				 */
				$text = apply_filters( 'jetonomy_notification_message', $text, $row );
				return is_string( $text ) && '' !== $text ? $text : null;
			}
		);

		return null === $text ? $stored : $text;
	}

	/**
	 * Build the sentence for the types the row alone can describe.
	 *
	 * @param object $row Notification row.
	 * @return string|null Null when the type, object or actor does not allow a rebuild.
	 */
	private static function build( object $row ): ?string {
		$type      = (string) $row->type;
		$object_id = (int) ( $row->object_id ?? 0 );
		$user_id   = (int) $row->user_id;

		switch ( $type ) {
			case 'flag_resolved':
				return __( 'Your report was reviewed. Thanks for helping keep the community healthy.', 'jetonomy' );

			case 'new_post_in_sub':
				$post = self::post_for( $row );
				if ( ! $post ) {
					return null;
				}
				$space = $post->space_id ? Space::find( (int) $post->space_id ) : null;
				return sprintf(
					/* translators: 1: singular topic label, lowercase, 2: space name, 3: topic title */
					__( 'New %1$s in %2$s: %3$s', 'jetonomy' ),
					\Jetonomy\jetonomy_label( 'topic', false, true ),
					self::space_name( $space ),
					\Jetonomy\short_title( (string) $post->title )
				);

			case 'reply_to_post':
			case 'reply_to_reply':
			case 'mention':
			case 'accepted_answer':
				return self::build_reply_thread( $row, $type, $user_id );

			case 'vote_on_post':
			case 'reaction':
				return self::build_vote_or_reaction( $row, $type, $object_id );

			case 'badge_earned':
				// Badge rows written before September 2026 have no stored sentence; say what the website says for them.
				return '' === trim( (string) ( $row->message ?? '' ) ) ? __( 'You earned a badge', 'jetonomy' ) : null;

			case 'idea_status_changed':
				$post = self::post_for( $row );
				if ( ! $post || empty( $post->idea_status ) ) {
					return null;
				}
				return sprintf(
					/* translators: 1: idea title, 2: new status label */
					__( 'Your idea "%1$s" is now %2$s', 'jetonomy' ),
					\Jetonomy\short_title( (string) ( $post->title ?? '' ), 60 ),
					\jetonomy_idea_status_label( (string) $post->idea_status )
				);

			case 'join_request':
				$name  = self::actor_name( $row );
				$space = 'space' === $row->object_type ? Space::find( $object_id ) : null;
				if ( null === $name || ! $space ) {
					return null;
				}
				return sprintf(
					/* translators: 1: user display name, 2: space name */
					__( '%1$s requested to join %2$s', 'jetonomy' ),
					$name,
					self::space_name( $space )
				);
		}

		return null;
	}

	/**
	 * Types whose object is a reply or a topic and whose sentence names the actor and the topic.
	 *
	 * @param object $row     Notification row.
	 * @param string $type    Notification type.
	 * @param int    $user_id Recipient.
	 * @return string|null
	 */
	private static function build_reply_thread( object $row, string $type, int $user_id ): ?string {
		$name = self::actor_name( $row );
		if ( null === $name ) {
			return null;
		}
		$post = self::post_for( $row );
		if ( ! $post ) {
			return null;
		}
		$title = \Jetonomy\short_title( (string) $post->title );

		switch ( $type ) {
			case 'reply_to_reply':
				return sprintf(
					/* translators: 1: replier display name, 2: post title. */
					__( '%1$s replied to your comment in "%2$s"', 'jetonomy' ),
					$name,
					$title
				);
			case 'accepted_answer':
				return sprintf(
					/* translators: %s: post title. */
					__( 'Your answer was accepted in "%s"', 'jetonomy' ),
					$title
				);
			case 'mention':
				return sprintf(
					/* translators: 1: actor display name, 2: post/reply title */
					__( '%1$s mentioned you in "%2$s"', 'jetonomy' ),
					$name,
					$title
				);
		}

		// reply_to_post: the topic's author hears "your topic", a follower hears "in <topic>".
		if ( (int) $post->author_id === $user_id ) {
			return sprintf(
				/* translators: 1: replier display name, 2: singular topic label, lowercase, 3: topic title. */
				__( '%1$s replied to your %2$s "%3$s"', 'jetonomy' ),
				$name,
				\Jetonomy\jetonomy_label( 'topic', false, true ),
				$title
			);
		}
		return sprintf(
			/* translators: 1: replier display name, 2: post title. */
			__( '%1$s replied in "%2$s"', 'jetonomy' ),
			$name,
			$title
		);
	}

	/**
	 * The two notices that never name the actor: votes (grouped by count) and first reactions.
	 *
	 * @param object $row       Notification row.
	 * @param string $type      'vote_on_post' or 'reaction'.
	 * @param int    $object_id Voted or reacted object.
	 * @return string|null
	 */
	private static function build_vote_or_reaction( object $row, string $type, int $object_id ): ?string {
		if ( 'post' === $row->object_type ) {
			$obj = $object_id ? Post::find( $object_id ) : null;
			if ( ! $obj ) {
				return null;
			}
			$title = '"' . \Jetonomy\short_title( (string) $obj->title ) . '"';
		} elseif ( 'reply' === $row->object_type ) {
			if ( ! $object_id || ! Reply::find( $object_id ) ) {
				return null;
			}
			$title = sprintf( /* translators: %s: the singular Reply label, lowercase. */ __( 'your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) );
		} else {
			return null;
		}

		if ( 'reaction' === $type ) {
			// translators: %s: content title.
			return sprintf( __( 'Someone reacted to %s', 'jetonomy' ), $title );
		}

		$count = Vote::count_voters( (string) $row->object_type, $object_id );
		if ( $count < 1 ) {
			return null;
		}
		if ( 1 === $count ) {
			// translators: %s: content title.
			return sprintf( __( 'Someone voted on %s', 'jetonomy' ), $title );
		}
		return sprintf(
			// translators: 1: vote count, 2: content title.
			_n( '%1$d person voted on %2$s', '%1$d people voted on %2$s', $count, 'jetonomy' ),
			$count,
			$title
		);
	}

	/**
	 * The topic a row is about: the topic itself, or the topic of the reply.
	 *
	 * @param object $row Notification row.
	 * @return object|null
	 */
	private static function post_for( object $row ): ?object {
		$object_id = (int) ( $row->object_id ?? 0 );
		if ( ! $object_id ) {
			return null;
		}
		if ( 'post' === $row->object_type ) {
			return Post::find( $object_id );
		}
		if ( 'reply' === $row->object_type ) {
			$reply = Reply::find( $object_id );
			return $reply ? Post::find( (int) $reply->post_id ) : null;
		}
		return null;
	}

	/**
	 * Who did it: "Anonymous" when the source content is anonymous, the member's display name, or null when that
	 * member no longer exists (the stored sentence, which named them, is the better record then).
	 *
	 * @param object $row Notification row.
	 * @return string|null
	 */
	private static function actor_name( object $row ): ?string {
		if ( ! empty( $row->actor_anonymous ) ) {
			return __( 'Anonymous', 'jetonomy' );
		}
		$actor_id = (int) ( $row->actor_id ?? 0 );
		if ( $actor_id <= 0 ) {
			return __( 'Someone', 'jetonomy' );
		}
		$name = get_userdata( $actor_id ) ? \Jetonomy\user_display_name( $actor_id ) : '';
		return '' !== $name ? $name : null;
	}

	/**
	 * Space title, or "the space" in the owner's word when the space is gone.
	 *
	 * @param object|null $space Space row.
	 * @return string
	 */
	private static function space_name( ?object $space ): string {
		/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
		return $space ? (string) $space->title : sprintf( __( 'the %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
	}
}
