<?php
/**
 * "Follow every space", never "every spaces": the noun after "every" is singular, in the confirm and the admin notice.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Template_Loader;
use WP_UnitTestCase;

class FollowAllWordingTest extends WP_UnitTestCase {

	public function test_the_confirm_uses_the_singular_label_after_every(): void {
		$text = Template_Loader::app_i18n()['followAllConfirm'];
		$this->assertStringContainsString( 'Follow every space you can read', $text );
		$this->assertStringNotContainsString( 'every spaces', $text );
	}

	public function test_the_admin_notice_uses_the_singular_label_after_every(): void {
		$source = (string) file_get_contents( JETONOMY_DIR . 'includes/admin/views/users.php' );
		$this->assertStringContainsString( 'follow every %s they can read', $source );
		$this->assertMatchesRegularExpression( '/follow every %s they can read[^;]*space_label\( false, true \)/s', $source );
	}
}
