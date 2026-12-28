<?php
namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use Jetonomy\Models\UserProfile;

/**
 * With BuddyNext active, a forum dot follows BuddyNext's two answers: is_online() (the plain fact) and can_see()
 * (who may see it). On a followers-only community a member who does not follow someone sees no dot for them,
 * while a follower and the member themselves do.
 *
 * BuddyNext is not loaded in this suite, so a stand-in PresenceService with that rule runs in a separate process.
 */
class UserProfileBuddyNextPresenceTest extends WP_UnitTestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_followers_only_dot_is_hidden_from_a_non_follower(): void {
		$member   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$follower = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$stranger = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for BuddyNext's class, this process only.
			'namespace BuddyNext\Realtime;
			class PresenceService {
				public static array $follows = array();
				public static function visible_to_viewer( int $viewer_id ): bool { return $viewer_id > 0; }
				public static function can_see( int $viewer_id, int $target_id ): bool {
					return $viewer_id > 0 && ( $viewer_id === $target_id || in_array( $target_id, self::$follows[ $viewer_id ] ?? array(), true ) );
				}
				public static function is_online( int $user_id, int $within = 0 ): bool { return $user_id > 0; }
			}'
		);
		\BuddyNext\Realtime\PresenceService::$follows = array( $follower => array( $member ) );
		do_action( 'buddynext_loaded' );
		$this->assertFalse( UserProfile::online_choice_available(), 'precondition: BuddyNext owns presence' );

		$sees = static function ( int $viewer ) use ( $member ): bool {
			wp_set_current_user( $viewer );
			return UserProfile::is_online( $member );
		};

		$this->assertFalse( $sees( $stranger ), 'a non-follower sees no dot' );
		$this->assertTrue( $sees( $follower ), 'a follower sees the dot' );
		$this->assertTrue( $sees( $member ), 'the member sees their own' );
		$this->assertFalse( $sees( 0 ), 'a guest sees none' );
	}
}
