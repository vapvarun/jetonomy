<?php
/**
 * One-off 2.2.0 pass: answers to a private reply become private.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Reply;

/**
 * Before 2.2.0 an answer to a private reply was public. Reply::create() / update() now keep it private; this walks
 * the topics that have a private reply, a slice at a time, and flags the answers written earlier.
 *
 * Until a slice reaches a topic, the reply tree already treats those answers as private when it renders
 * (Reply::scrub_tree), so nothing is exposed while the job runs. Each flag goes through Reply::update(), which fires
 * `jetonomy_reply_updated` so mirrored copies (search, the BuddyNext feed) refresh. An email already sent cannot be
 * recalled.
 *
 * The cursor is a topic id: topics with a private reply come from the (post_id, is_private) index, answers from
 * (post_id, parent_id). Re-running a slice changes nothing, so a job that dies is simply picked up again.
 */
final class Private_Reply_Backfill {

	public const OPTION     = 'jetonomy_private_reply_backfill';
	public const BATCH_HOOK = 'jetonomy_private_reply_backfill_batch';

	/** Topics per slice. */
	private const TOPICS = 25;

	public static function register(): void {
		add_action( self::BATCH_HOOK, array( self::class, 'run_batch' ) );
		// Action Scheduler is not ready when migrations run (plugins_loaded), so the migration only marks the work due.
		add_action( 'action_scheduler_init', array( self::class, 'ensure_scheduled' ) );
	}

	/** Record that an upgrading site owes the pass (a fresh install has nothing to fix). */
	public static function mark_pending(): void {
		if ( false === get_option( self::OPTION, false ) ) {
			update_option(
				self::OPTION,
				array(
					'cursor' => 0,
					'done'   => false,
				),
				false
			);
		}
	}

	public static function ensure_scheduled(): void {
		$state = get_option( self::OPTION, false );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) || ! Queue::is_scheduling_request() || Queue::is_queued( self::BATCH_HOOK ) ) {
			return;
		}
		Queue::async_once( self::BATCH_HOOK );
	}

	public static function run_batch(): void {
		$state = get_option( self::OPTION, false );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) ) {
			return;
		}
		$next = Reply::flag_private_answers_after( max( 0, (int) ( $state['cursor'] ?? 0 ) ), self::TOPICS );
		update_option(
			self::OPTION,
			array(
				'cursor' => (int) ( $next ?? $state['cursor'] ),
				'done'   => null === $next,
			),
			false
		);
		if ( null !== $next ) {
			Queue::async_once( self::BATCH_HOOK );
		}
	}
}
