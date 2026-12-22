<?php
/**
 * The inbound webhook must accept real Mailgun and SendGrid deliveries.
 *
 * Mailgun signs with the account's own signing key, which the owner pastes in.
 * SendGrid Inbound Parse signs nothing, so the URL carries the site's key.
 * Each provider's payload names the recipient differently, and the To header
 * is often "Name <reply+token@...>", which sanitize_email() mangles.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro\Extensions;

use WP_UnitTestCase;
use WP_REST_Request;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\Post;

class ReplyByEmailWebhookAuthTest extends WP_UnitTestCase {

	private const EXT         = 'Jetonomy_Pro\\Extensions\\Reply_By_Email\\Extension';
	private const URL_KEY     = 'site-url-key-1234567890';
	private const SIGNING_KEY = 'key-mailgun-signing-abc';

	private int $user_id;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( self::EXT ) ) {
			$this->markTestSkipped( 'Jetonomy Pro reply-by-email extension not loaded.' );
		}
		Schema::create_tables();
		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		foreach ( \Jetonomy\Permissions\Capabilities::all() as $cap ) {
			get_user_by( 'id', $this->user_id )->add_cap( $cap );
		}
		$space_id = Space::create(
			array(
				'title'       => 'Mail space',
				'slug'        => 'mail-space-' . uniqid(),
				'category_id' => Category::create( array( 'name' => 'Mail', 'slug' => 'mail-' . uniqid() ) ),
				'visibility'  => 'public',
			)
		);
		SpaceMember::add( $space_id, $this->user_id, 'admin' );
		$this->post_id = Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $this->user_id,
				'title'     => 'Mail target',
				'slug'      => 'mail-target-' . uniqid(),
				'content'   => '<p>parent</p>',
			)
		);
		$this->settings( '' );
		wp_set_current_user( 0 );
	}

	private function settings( string $signing_key ): void {
		update_option(
			'jetonomy_pro_reply_by_email',
			array(
				'method'              => 'webhook',
				'webhook_secret'      => self::URL_KEY,
				'mailgun_signing_key' => $signing_key,
			)
		);
	}

	private function address(): string {
		$ext = self::EXT;
		return 'reply+' . $ext::generate_token( $this->user_id, $this->post_id ) . '@example.com';
	}

	/** A Mailgun route "forward" post: form fields, bare recipient, signed fields. */
	private function mailgun( string $body, string $key_for_signature, ?int $timestamp = null ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/reply-by-email/inbound' );
		$ts      = (string) ( $timestamp ?? time() );
		$token   = 'mg-' . wp_generate_password( 20, false );
		$request->set_body_params(
			array(
				'recipient'  => $this->address(),
				'To'         => 'Community <' . $this->address() . '>',
				'sender'     => 'member@example.com',
				'body-plain' => $body,
				'timestamp'  => $ts,
				'token'      => $token,
				'signature'  => hash_hmac( 'sha256', $ts . $token, $key_for_signature ),
			)
		);
		return $request;
	}

	/** A SendGrid Inbound Parse post: raw To header, JSON envelope, nothing signed. */
	private function sendgrid( string $body, ?string $url_key ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/reply-by-email/inbound' );
		if ( null !== $url_key ) {
			$request->set_query_params( array( 'key' => $url_key ) );
		}
		$request->set_body_params(
			array(
				'to'       => '"Jetonomy Community" <' . $this->address() . '>, other@example.com',
				'from'     => 'Member <member@example.com>',
				'text'     => $body,
				'envelope' => wp_json_encode(
					array(
						'to'   => array( $this->address() ),
						'from' => 'member@example.com',
					)
				),
			)
		);
		return $request;
	}

	private function status( WP_REST_Request $request ): int {
		// The handler the route calls; the route itself is registered only when the extension is switched on.
		$ext    = self::EXT;
		$result = ( new $ext() )->rest_inbound( $request );
		return is_wp_error( $result ) ? rest_convert_error_to_response( $result )->get_status() : $result->get_status();
	}

	private function replies(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_replies WHERE post_id = %d", $this->post_id ) );
	}

	public function test_sendgrid_with_the_url_key_creates_the_reply(): void {
		$this->assertSame( 200, $this->status( $this->sendgrid( 'Thanks from SendGrid', self::URL_KEY ) ) );
		$this->assertSame( 1, $this->replies() );
	}

	public function test_mailgun_signed_with_the_saved_signing_key_creates_the_reply(): void {
		$this->settings( self::SIGNING_KEY );
		$this->assertSame( 200, $this->status( $this->mailgun( 'Thanks from Mailgun', self::SIGNING_KEY ) ) );
		$this->assertSame( 1, $this->replies() );
	}

	public function test_mailgun_without_a_signing_key_works_through_the_url_key(): void {
		$request = $this->mailgun( 'Mailgun via the URL key', 'whatever-mailgun-uses' );
		$request->set_query_params( array( 'key' => self::URL_KEY ) );
		$this->assertSame( 200, $this->status( $request ) );
		$this->assertSame( 1, $this->replies() );
	}

	public function test_forged_or_unproven_deliveries_are_refused_and_write_nothing(): void {
		$this->settings( self::SIGNING_KEY );

		$wrong_sig = $this->mailgun( 'forged', 'not-the-signing-key' );
		$wrong_sig->set_query_params( array( 'key' => self::URL_KEY ) );

		$cases = array(
			'SendGrid, no key'               => $this->sendgrid( 'x', null ),
			'SendGrid, wrong key'            => $this->sendgrid( 'x', 'guess' ),
			'Mailgun, wrong signature'       => $this->mailgun( 'x', 'not-the-signing-key' ),
			'Mailgun, wrong sig + URL key'   => $wrong_sig,
			'Mailgun, replayed (20 min old)' => $this->mailgun( 'x', self::SIGNING_KEY, time() - 20 * MINUTE_IN_SECONDS ),
		);

		$key_in_body = $this->sendgrid( 'x', null );
		$key_in_body->set_body_params( array_merge( $key_in_body->get_body_params(), array( 'key' => self::URL_KEY ) ) );
		$cases['Key sent in the body, not the URL'] = $key_in_body;

		foreach ( $cases as $label => $request ) {
			$this->assertSame( 403, $this->status( $request ), $label );
		}
		$this->assertSame( 0, $this->replies(), 'A refused delivery wrote a reply.' );
	}

	public function test_the_settings_url_carries_a_key_that_stays_the_same(): void {
		delete_option( 'jetonomy_pro_reply_by_email' );
		$ext = self::EXT;
		$method = new \ReflectionMethod( self::EXT, 'ensure_webhook_secret' );
		$first  = $method->invoke( null );
		$this->assertSame( 32, strlen( $first ) );
		$this->assertSame( $first, $method->invoke( null ), 'The key must not change between page loads.' );
		$this->assertStringContainsString( 'key=' . $first, $ext::inbound_url( $first ) );
	}
}
