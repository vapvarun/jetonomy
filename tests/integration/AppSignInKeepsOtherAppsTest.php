<?php
/**
 * App sign-in retires only its own older credential (QA card 10627394739): with no app_id, a same-named credential
 * that another app made (it carries an app_id) is kept; an unnamed-app credential with that label is replaced.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use WP_Application_Passwords;
use WP_UnitTestCase;
use Jetonomy\Integrations\App_Connect;

class AppSignInKeepsOtherAppsTest extends WP_UnitTestCase {

	public function test_a_label_match_leaves_another_apps_credential_alone(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$user = self::factory()->user->create();

		$other = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'iPhone', 'app_id' => wp_generate_uuid4() ) )[1]['uuid'];
		$old   = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'iPhone' ) )[1]['uuid'];
		$new   = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'iPhone' ) )[1]['uuid'];

		App_Connect::retire_app_passwords( $user, '', 'iPhone', $new );

		$left = wp_list_pluck( WP_Application_Passwords::get_user_application_passwords( $user ), 'uuid' );
		$this->assertContains( $other, $left, "Another app's same-named credential stays." );
		$this->assertContains( $new, $left );
		$this->assertNotContains( $old, $left, 'The older unnamed-app credential with the label is replaced.' );
	}
}
