<?php
/**
 * Follow every space a member can read, as one background job.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

use Jetonomy\Models\Space;
use Jetonomy\Models\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * "Follow all spaces" for one member, optionally limited to one category.
 *
 * One job, three doors: the member's Subscriptions page, the REST route
 * `POST /subscriptions/follow-all-spaces`, and `wp jetonomy follow-all-spaces`
 * (the admin's Users screen row action calls the same start()).
 *
 * The job walks the spaces table by id (a cursor, never an offset), one bounded
 * slice per run, and writes each slice with a single INSERT IGNORE. It only adds
 * follows: a space the member already follows is left alone, nothing is
 * unfollowed, and no notification is sent (following does not notify anyone).
 * It does not auto-follow spaces created later.
 *
 * @since 2.2.0
 */
final class Follow_All_Spaces {

	/** Continuation hook. Args: ( int $user_id, int $after_id, int $category_id ). */
	public const BATCH_HOOK = 'jetonomy_follow_all_spaces_batch';

	/** Spaces read and followed per slice. */
	private const BATCH = 200;

	/**
	 * Register the job listener.
	 */
	public static function register(): void {
		add_action( self::BATCH_HOOK, array( self::class, 'run_batch' ), 10, 3 );
	}

	/**
	 * One slice: the readable, non-archived spaces after the cursor.
	 *
	 * @param int  $user_id     Member.
	 * @param int  $after_id    Cursor: only spaces with a higher id.
	 * @param int  $category_id 0 for every category.
	 * @param bool $write       False for a dry run.
	 * @return array{ids:int[],next:?int} Space ids in this slice and the cursor for the next, null when done.
	 */
	public static function follow_slice( int $user_id, int $after_id, int $category_id, bool $write = true ): array {
		$ids = Space::readable_ids_after( $user_id, $after_id, $category_id, self::BATCH );

		if ( $write && $ids ) {
			Subscription::subscribe_many( $user_id, 'space', $ids );
		}

		return array(
			'ids'  => $ids,
			'next' => count( $ids ) === self::BATCH ? (int) end( $ids ) : null,
		);
	}

	/**
	 * Queue job: follow one slice, then queue the next.
	 *
	 * @param int $user_id     Member.
	 * @param int $after_id    Cursor.
	 * @param int $category_id Category limit, 0 for none.
	 */
	public static function run_batch( $user_id = 0, $after_id = 0, $category_id = 0 ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return;
		}
		$slice = self::follow_slice( $user_id, (int) $after_id, (int) $category_id );
		if ( null !== $slice['next'] ) {
			Queue::async( self::BATCH_HOOK, array( $user_id, $slice['next'], (int) $category_id ) );
		}
	}

	/**
	 * Start the job for a member.
	 *
	 * @param int $user_id     Member.
	 * @param int $category_id Category limit, 0 for every space.
	 * @return bool Whether the job is waiting to run.
	 */
	public static function start( int $user_id, int $category_id = 0 ): bool {
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return false;
		}
		return Queue::async_once( self::BATCH_HOOK, array( $user_id, 0, max( 0, $category_id ) ) );
	}
}
