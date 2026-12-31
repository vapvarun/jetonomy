<?php
/**
 * The bio comes back exactly as typed. A typed "<" used to be stored as a code and text between "<" and ">"
 * was removed as a tag. Now "<" is stored encoded (the form Career Board and the Listora app share) and every
 * reader gets the typed text, while no tag typed in a bio can ever run on a page.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use Jetonomy\Models\UserProfile;
use Jetonomy\Shortcodes;
use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;

class BioTypedTextTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->user_id = self::factory()->user->create();
		wp_set_current_user( $this->user_id );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function save_bio( string $bio ): string {
		$request = new WP_REST_Request( 'PATCH', '/jetonomy/v1/users/me' );
		$request->set_body_params( array( 'bio' => $bio ) );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$res = $this->server->dispatch( new WP_REST_Request( 'GET', '/jetonomy/v1/users/me' ) );
		return (string) $res->get_data()['bio'];
	}

	public function typed(): array {
		return array(
			'less than and a tag-like run' => array( 'JT bio a<b & c, 5<6 and 7>6' ),
			'a typed code'                 => array( 'I write &lt; and &amp; in HTML' ),
			'script'                       => array( '<script>alert(1)</script> hi' ),
			'image'                        => array( '<img src=x onerror=alert(1)>' ),
			'backslash'                    => array( 'Files go in C:\\temp' ),
			'plain ampersand'              => array( 'Tom & Jerry' ),
			'lines'                        => array( "Line one\nLine two" ),
		);
	}

	/**
	 * @dataProvider typed
	 */
	public function test_bio_comes_back_as_typed_and_survives_a_second_save( string $typed ): void {
		$this->assertSame( $typed, $this->save_bio( $typed ), 'read back as typed' );
		$stored = get_user_meta( $this->user_id, 'description', true );
		$this->assertStringNotContainsString( '<', $stored, 'no tag is ever stored' );

		// The edit form sends back what it was given: the stored text must not change.
		$this->assertSame( $typed, $this->save_bio( $typed ) );
		$this->assertSame( $stored, get_user_meta( $this->user_id, 'description', true ), 'second save changes nothing' );
	}

	/** @covers-existing A plain "&" was always stored as typed. */
	public function test_plain_ampersand_is_stored_as_before(): void {
		$this->save_bio( 'Tom & Jerry' );
		$this->assertSame( 'Tom & Jerry', get_user_meta( $this->user_id, 'description', true ) );
	}

	public function test_old_bio_saved_with_a_code_reads_as_the_character(): void {
		update_user_meta( $this->user_id, 'description', 'a&lt;b & c' );
		$this->assertSame( 'a<b & c', UserProfile::find_or_create( $this->user_id )->bio );
	}

	public function test_profile_card_keeps_text_and_never_prints_a_tag(): void {
		$this->save_bio( '5<6 and 7>6 <img src=x onerror=alert(1)>' );
		$html = Shortcodes::user_profile( array( 'user_id' => $this->user_id ) );
		$this->assertStringContainsString( '5&lt;6 and 7&gt;6', $html, 'shortened bio keeps the text' );
		// The member's avatar is an <img> by design (and another test's profile row can give this id one): the bio's must not be.
		$this->assertStringNotContainsString( '<img src=x', $html );
	}
}
