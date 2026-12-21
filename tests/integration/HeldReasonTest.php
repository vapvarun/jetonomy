<?php
/**
 * Why an automatic review held an item reaches every surface: the wp-admin queue and the REST queue (moderator
 * sentence), and the author's notification (plain reason). A moderator's own hold says nothing about a reason.
 *
 * Basecamp 10592164775. Jetonomy Pro answers jetonomy_held_item_notes; here a stand-in does.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use Jetonomy\Admin\Admin;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Moderation\Moderation_Service;
use Jetonomy\Permissions\Capabilities;

class HeldReasonTest extends WP_UnitTestCase {

	private const MOD_NOTE = 'Held by AI review: contains a phone number (confidence 0.72)';
	private const REASON   = 'contains a phone number';

	private int $admin;
	private int $author;
	private int $post;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$account      = new \WP_User( $this->admin );
		foreach ( Capabilities::all() as $cap ) {
			$account->add_cap( $cap );
		}
		$space      = (int) Space::create(
			array(
				'title'      => 'Held reasons',
				'slug'       => 'held-' . uniqid(),
				'visibility' => 'public',
			),
			$this->admin
		);
		$this->post = (int) Post::create(
			array(
				'space_id'  => $space,
				'author_id' => $this->author,
				'title'     => 'Call me',
				'content'   => 'Body',
			)
		);
		$post_id = $this->post;
		add_filter(
			'jetonomy_held_item_notes',
			static function ( $notes, $kind, $ids, $audience = 'moderator' ) use ( $post_id ) {
				if ( 'post' === $kind && in_array( $post_id, $ids, true ) ) {
					$notes[ $post_id ] = 'author' === $audience ? self::REASON : self::MOD_NOTE;
				}
				return $notes;
			},
			10,
			4
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'jetonomy_held_item_notes' );
		$_GET = array();
		parent::tear_down();
	}

	private function last_message(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$wpdb->prefix}jt_notifications WHERE user_id = %d AND type = 'moderation' ORDER BY id DESC LIMIT 1", $this->author ) );
	}

	public function test_an_automatic_hold_tells_the_author_and_moderators_why(): void {
		Moderation_Service::system_set_object_status( 'post', $this->post, 'hold' );
		$this->assertStringContainsString( 'by automatic review: ' . self::REASON, $this->last_message() );

		wp_set_current_user( $this->admin );
		ob_start();
		( new Admin() )->render_moderation();
		$this->assertStringContainsString( self::MOD_NOTE, (string) ob_get_clean(), 'wp-admin queue' );

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );
		$rows           = rest_do_request( new WP_REST_Request( 'GET', '/jetonomy/v1/moderation/queue' ) )->get_data()['data'] ?? array();
		$wp_rest_server = null;
		$row            = current( array_filter( $rows, fn( $r ) => (int) ( is_array( $r ) ? $r['id'] : $r->id ) === $this->post ) );
		$this->assertSame( self::MOD_NOTE, is_array( $row ) ? $row['held_note'] : $row->held_note, 'REST queue' );

		// A moderator's own hold claims no automatic reason.
		Moderation_Service::set_object_status( $this->admin, 'post', $this->post, 'approve' );
		Moderation_Service::set_object_status( $this->admin, 'post', $this->post, 'hold' );
		$this->assertStringContainsString( 'by a moderator', $this->last_message() );
		$this->assertStringNotContainsString( self::REASON, $this->last_message() );
	}
}
