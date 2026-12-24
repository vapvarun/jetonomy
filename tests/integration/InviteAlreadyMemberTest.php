<?php
namespace Jetonomy\Tests\Integration;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\InviteLink;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;

/**
 * An invite link opened by someone already in the space says so, with a link
 * in, instead of silently bouncing them.
 */
class InviteAlreadyMemberTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
	}

	/**
	 * The old view printed a meta refresh and exit()ed; a separate process turns
	 * that exit into a recorded error instead of ending the whole run.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_invite_link_tells_an_existing_member_they_are_already_in(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$space  = (int) Space::create(
			array(
				'title'      => 'Insiders / Beta',
				'slug'       => 'tf-' . uniqid(),
				'visibility' => 'public',
			),
			$admin
		);
		SpaceMember::add( $space, $member, 'member' );
		$data = array( 'slug' => InviteLink::generate( $space, $admin ) );
		wp_set_current_user( $member );

		ob_start();
		include JETONOMY_DIR . 'templates/views/invite.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'You are already a member of', $html );
		$this->assertStringContainsString( 'Insiders / Beta', $html );
		$this->assertStringContainsString( esc_url( \Jetonomy\route_url( 'space', Space::find( $space )->slug ) ), $html, 'a link into the space' );
		$this->assertStringNotContainsString( 'http-equiv="refresh"', $html );
	}

	public function test_a_join_taken_back_by_another_plugin_is_not_reported_as_joined(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$guest = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$space = (int) Space::create(
			array(
				'title'      => 'Insiders',
				'slug'       => 'tb-' . uniqid(),
				'visibility' => 'private',
			),
			$admin
		);
		$token = InviteLink::generate( $space, $admin, 1 );
		$back  = static fn( $space_id, $user_id ) => SpaceMember::remove( (int) $space_id, (int) $user_id );
		add_action( 'jetonomy_space_member_joined', $back, 10, 2 );
		add_filter( 'jetonomy_invite_not_joined_message', static fn( $message, $user_id, $space_id ) => "Asked {$user_id} {$space_id}", 10, 3 );

		$refused = InviteLink::accept( $token, $guest );

		$this->assertWPError( $refused );
		$this->assertSame( 'jetonomy_invite_not_joined', $refused->get_error_code() );
		$this->assertSame( "Asked {$guest} {$space}", $refused->get_error_message() );
		$this->assertFalse( SpaceMember::is_member( $space, $guest ) );

		// The one use is given back: once nothing takes the join back, the same link works.
		remove_action( 'jetonomy_space_member_joined', $back, 10 );
		$joined = InviteLink::accept( $token, $guest );
		$this->assertIsArray( $joined );
		$this->assertSame( 'joined', $joined['status'] );
	}
}
