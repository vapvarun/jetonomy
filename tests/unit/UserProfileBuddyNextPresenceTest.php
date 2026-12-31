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

	/**
	 * A BuddyNext from before can_see() (1.3.0): the dot follows its viewer-level gate, never Jetonomy's own presence.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @covers-existing
	 */
	public function test_without_can_see_the_viewer_gate_decides(): void {
		$member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$allowed = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$blocked = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		UserProfile::update_last_seen( $member ); // Jetonomy's own presence says online.

		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for an older BuddyNext class, this process only.
			'namespace BuddyNext\Realtime;
			class PresenceService {
				public static int $allowed = 0;
				public static function visible_to_viewer( int $viewer_id ): bool { return $viewer_id === self::$allowed; }
				public static function is_online( int $user_id, int $within = 0 ): bool { return $user_id > 0; }
			}'
		);
		\BuddyNext\Realtime\PresenceService::$allowed = $allowed;
		do_action( 'buddynext_loaded' );

		wp_set_current_user( $blocked );
		$this->assertFalse( UserProfile::is_online( $member ), 'a viewer BuddyNext shows no presence to sees no dot' );
		wp_set_current_user( $allowed );
		$this->assertTrue( UserProfile::is_online( $member ), 'a viewer BuddyNext shows presence to sees the dot' );
	}

	/**
	 * BuddyNext active without its presence service: nobody shows as online (fail closed).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_without_presence_service_nobody_is_online(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		UserProfile::update_last_seen( $member ); // Jetonomy's own presence says online.
		do_action( 'buddynext_loaded' );
		$this->assertFalse( class_exists( '\\BuddyNext\\Realtime\\PresenceService' ), 'precondition: no presence service' );

		wp_set_current_user( $viewer );
		$this->assertFalse( UserProfile::is_online( $member ) );
	}

	/**
	 * A BuddyNext before can_see() does not know Jetonomy's "hide my online status": Jetonomy applies it, for the member
	 * and for a viewer who hides their own, even to a viewer BuddyNext shows presence to.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_without_can_see_jetonomy_opt_out_still_hides_the_dot(): void {
		$member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$allowed = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other   = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		eval( // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for an older BuddyNext class, this process only.
			'namespace BuddyNext\Realtime;
			class PresenceService {
				public static function visible_to_viewer( int $viewer_id ): bool { return $viewer_id > 0; }
				public static function is_online( int $user_id, int $within = 0 ): bool { return $user_id > 0; }
			}'
		);
		do_action( 'buddynext_loaded' );

		update_user_meta( $member, 'jetonomy_hide_online', 1 );
		wp_set_current_user( $allowed );
		$this->assertFalse( UserProfile::is_online( $member ), 'a member who hid their status shows no dot' );

		delete_user_meta( $member, 'jetonomy_hide_online' );
		update_user_meta( $allowed, 'jetonomy_hide_online', 1 );
		$this->assertFalse( UserProfile::is_online( $member ), 'a viewer who hides their own sees no one else' );

		wp_set_current_user( $other );
		$this->assertTrue( UserProfile::is_online( $member ), 'otherwise the dot shows' );
	}
}
