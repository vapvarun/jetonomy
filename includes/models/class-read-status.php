<?php
/**
 * Read status model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\now;

class ReadStatus extends Model {

	protected static function table_name(): string {
		return 'read_status';
	}

	/**
	 * Record (or update) the last-read reply for a user in a post thread.
	 *
	 * Uses REPLACE INTO because the table has a composite primary key
	 * (user_id + post_id) with no auto-increment ID.
	 *
	 * @param int $user_id
	 * @param int $post_id
	 * @param int $reply_id Last reply ID that the user has read.
	 */
	public static function mark_read( int $user_id, int $post_id, int $reply_id ): void {
		static::db()->query(
			static::db()->prepare(
				'REPLACE INTO ' . static::table() . ' (user_id, post_id, last_read_reply_id, updated_at) VALUES (%d, %d, %d, %s)',
				$user_id,
				$post_id,
				$reply_id,
				now()
			)
		);
	}

	/**
	 * Which of these topics have a reply the viewer has not seen, in one query for the page.
	 *
	 * A topic is unread when the viewer has opened it before (a row exists) and a reply by someone else landed
	 * after that visit. Topics never opened are not flagged: a new member would otherwise see "New" on every
	 * topic. It compares the topic's own last_reply_at with the visit time, so a list pays no per-card lookup
	 * and no reply-table scan, however long the threads are.
	 *
	 * @param int      $user_id Viewer.
	 * @param object[] $posts   Topic rows carrying id, reply_count, last_reply_at and last_reply_by.
	 * @return array<int, true> Keyed by post id; absent means nothing new.
	 */
	public static function unread_post_ids( int $user_id, array $posts ): array {
		$by_id = array();
		foreach ( $posts as $post ) {
			if ( (int) ( $post->reply_count ?? 0 ) > 0 && (int) ( $post->last_reply_by ?? 0 ) !== $user_id ) {
				$by_id[ (int) $post->id ] = (string) ( $post->last_reply_at ?? '' );
			}
		}
		if ( $user_id <= 0 || ! $by_id ) {
			return array();
		}

		$ids          = array_keys( $by_id );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = static::db()->get_results(
			static::db()->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT post_id, updated_at FROM ' . static::table() . " WHERE user_id = %d AND post_id IN ({$placeholders})",
				array_merge( array( $user_id ), $ids )
			)
		);

		$unread = array();
		foreach ( (array) $rows as $row ) {
			$replied_at = $by_id[ (int) $row->post_id ] ?? '';
			if ( '' !== $replied_at && $replied_at > (string) $row->updated_at ) {
				$unread[ (int) $row->post_id ] = true;
			}
		}
		return $unread;
	}

	/**
	 * Return the last reply ID a user has read in a post thread, or null if never read.
	 *
	 * @param int $user_id
	 * @param int $post_id
	 * @return int|null
	 */
	public static function get_last_read( int $user_id, int $post_id ): ?int {
		$value = static::db()->get_var(
			static::db()->prepare(
				'SELECT last_read_reply_id FROM ' . static::table() . ' WHERE user_id = %d AND post_id = %d',
				$user_id,
				$post_id
			)
		);

		return null !== $value ? (int) $value : null;
	}

	/**
	 * Check whether a user has unread replies in a post thread.
	 *
	 * Returns true if the user has never read the thread, or if their
	 * last-read reply ID is behind the latest reply in the thread.
	 *
	 * @param int $user_id
	 * @param int $post_id
	 * @param int $latest_reply_id The ID of the most recent reply in the thread.
	 * @return bool
	 */
	public static function has_unread( int $user_id, int $post_id, int $latest_reply_id ): bool {
		$last_read = static::get_last_read( $user_id, $post_id );

		if ( null === $last_read ) {
			return true;
		}

		return $last_read < $latest_reply_id;
	}
}
