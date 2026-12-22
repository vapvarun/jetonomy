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

	public function test_the_same_delivery_twice_posts_one_reply_and_still_answers_200(): void {
		$this->settings( self::SIGNING_KEY );
		$first = $this->mailgun( 'Posted once', self::SIGNING_KEY );
		$again = new WP_REST_Request( 'POST', '/jetonomy/v1/reply-by-email/inbound' );
		$again->set_body_params( array_merge( $first->get_body_params(), array( 'body-plain' => 'Same delivery, other text' ) ) );

		$this->assertSame( 200, $this->status( $first ) );
		$this->assertSame( 200, $this->status( $again ), 'A retry must still answer 200 so the provider stops.' );
		$this->assertSame( 1, $this->replies() );

		// SendGrid: the same Message-ID in the raw headers is the same email.
		$headers = "Received: x\nMessage-ID: <abc-123@mail.example.com>\nSubject: Re: hi\n";
		foreach ( array( 1, 2 ) as $n ) {
			$request = $this->sendgrid( 'SendGrid copy ' . $n, self::URL_KEY );
			$request->set_body_params( array_merge( $request->get_body_params(), array( 'headers' => $headers ) ) );
			$this->assertSame( 200, $this->status( $request ) );
		}
		$this->assertSame( 2, $this->replies() );
	}

	public function test_two_different_emails_with_the_same_text_both_post(): void {
		$this->settings( self::SIGNING_KEY );
		$this->assertSame( 200, $this->status( $this->mailgun( 'Thanks!', self::SIGNING_KEY ) ) );
		$this->assertSame( 200, $this->status( $this->mailgun( 'Thanks!', self::SIGNING_KEY ) ) );
		$this->assertSame( 2, $this->replies() );
	}

	public function test_an_html_only_email_posts_without_its_quoted_history(): void {
		$request = $this->sendgrid( '', self::URL_KEY );
		$request->set_body_params(
			array_merge(
				$request->get_body_params(),
				array(
					'text' => '',
					'html' => '<div>New line one</div><div>Line two &amp; more</div><blockquote>Old quoted mail</blockquote>',
				)
			)
		);
		$this->assertSame( 200, $this->status( $request ) );

		global $wpdb;
		$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}jt_replies WHERE post_id = %d", $this->post_id ) );
		$this->assertStringContainsString( 'New line one', $content );
		$this->assertStringContainsString( 'Line two &amp; more', $content );
		$this->assertStringNotContainsString( 'Old quoted mail', $content );
	}

	public function test_the_reply_address_is_short_lowercase_safe_and_tamper_proof(): void {
		$ext   = self::EXT;
		$token = $ext::generate_token( $this->user_id, $this->post_id );

		$this->assertLessThanOrEqual( 64, strlen( 'reply+' . $token ), 'The local part must fit the 64 characters mail allows.' );
		$this->assertSame( strtolower( $token ), $token );

		$upper = $ext::decode_token( strtoupper( $token ) );
		$this->assertIsArray( $upper, 'A mail server that changes the case must not break the token.' );
		$this->assertSame( array( $this->user_id, $this->post_id, 'reply' ), array( $upper['u'], $upper['p'], $upper['t'] ) );
		$this->assertSame( $token, $ext::extract_token_from_address( 'Name <REPLY+' . $token . '@Example.com>' ) );

		// Another member's id with this tag, or a later expiry, fails the tag.
		$parts    = explode( '-', $token );
		$parts[0] = base_convert( (string) ( $this->user_id + 1 ), 10, 36 );
		$this->assertInstanceOf( \WP_Error::class, $ext::decode_token( implode( '-', $parts ) ) );
		$parts    = explode( '-', $token );
		$parts[3] = base_convert( (string) ( time() + 365 * DAY_IN_SECONDS ), 10, 36 );
		$this->assertInstanceOf( \WP_Error::class, $ext::decode_token( implode( '-', $parts ) ) );
	}

	public function test_a_token_sent_before_this_release_still_posts(): void {
		$expires   = time() + DAY_IN_SECONDS;
		$data      = array(
			'u' => $this->user_id,
			'p' => $this->post_id,
			't' => 'reply',
			'e' => $expires,
		);
		$data['h'] = wp_hash( $data['u'] . ':' . $data['p'] . ':' . $data['t'] . ':' . $data['e'] );
		$old       = rtrim( strtr( base64_encode( wp_json_encode( $data ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/reply-by-email/inbound' );
		$request->set_query_params( array( 'key' => self::URL_KEY ) );
		$request->set_body_params(
			array(
				'to'   => 'reply+' . $old . '@example.com',
				'text' => 'Old-format address still works',
			)
		);
		$this->assertSame( 200, $this->status( $request ) );
		$this->assertSame( 1, $this->replies() );
	}

	public function test_a_quote_inside_a_quote_is_dropped_whole(): void {
		$request = $this->sendgrid( '', self::URL_KEY );
		$request->set_body_params(
			array_merge(
				$request->get_body_params(),
				array(
					'text' => '',
					'html' => '<div>My new answer</div><blockquote>Their reply<blockquote>My first mail</blockquote>Their sign-off</blockquote><div>Cheers</div>',
				)
			)
		);
		$this->assertSame( 200, $this->status( $request ) );

		global $wpdb;
		$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}jt_replies WHERE post_id = %d", $this->post_id ) );
		$this->assertStringContainsString( 'My new answer', $content );
		$this->assertStringContainsString( 'Cheers', $content );
		foreach ( array( 'Their reply', 'My first mail', 'Their sign-off' ) as $old ) {
			$this->assertStringNotContainsString( $old, $content );
		}
	}

	/**
	 * @dataProvider long_or_odd_quotes
	 */
	public function test_long_and_odd_quotes_never_leak_or_empty_the_reply( string $html ): void {
		$request = $this->sendgrid( '', self::URL_KEY );
		$request->set_body_params( array_merge( $request->get_body_params(), array( 'text' => '', 'html' => $html ) ) );
		$this->assertSame( 200, $this->status( $request ) );

		global $wpdb;
		$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}jt_replies WHERE post_id = %d", $this->post_id ) );
		$this->assertStringContainsString( 'Keep me', $content );
		$this->assertStringNotContainsString( 'QUOTED', $content );
	}

	public function long_or_odd_quotes(): array {
		return array(
			'60,000 characters quoted'          => array( '<div>Keep me</div><blockquote>' . str_repeat( 'QUOTED ', 8572 ) . '</blockquote>' ),
			'300,000 characters, nested'        => array( '<div>Keep me</div><blockquote>a<blockquote>' . str_repeat( 'QUOTED ', 42858 ) . '</blockquote>QUOTED tail</blockquote>' ),
			'closing tag with a space'          => array( '<div>Keep me</div><blockquote>QUOTED</blockquote >' ),
			'a quote that is never closed'      => array( '<div>Keep me</div><blockquote>QUOTED history to the end' ),
		);
	}
}
