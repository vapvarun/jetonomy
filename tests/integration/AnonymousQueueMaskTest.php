<?php
/**
 * The moderation queue ships its rows as-is, so a held anonymous topic must not carry the author's handle, id,
 * profile link or scores to a moderator who may not reveal them. The name was already masked; the rest named them.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Moderation\Moderation_Service;
use Jetonomy\Permissions\Capabilities;

class AnonymousQueueMaskTest extends WP_UnitTestCase {

	public function test_a_held_anonymous_topic_names_no_one_in_the_queue(): void {
		Schema::create_tables();
		$admin  = self::factory()->user->create( array( 'role' => 'editor' ) ); // Staff, not a site admin: Pro lets only admins reveal.
		$author = self::factory()->user->create( array( 'role' => 'subscriber', 'user_nicename' => 'quiet-member' ) );
		$staff  = new \WP_User( $admin );
		foreach ( Capabilities::all() as $cap ) {
			$staff->add_cap( $cap );
		}
		$space = (int) Space::create( array( 'title' => 'Ask anything', 'slug' => 'ask-' . uniqid(), 'visibility' => 'public' ), $admin );
		$post  = (int) Post::create(
			array(
				'space_id'     => $space,
				'author_id'    => $author,
				'title'        => 'A question I would rather ask quietly',
				'content'      => 'Body',
				'is_anonymous' => 1,
			)
		);
		Post::update( $post, array( 'edited_by' => $author ) ); // The author's own edit must not name them either.
		$this->assertSame( $author, (int) Post::find( $post )->edited_by, 'fixture: the edit is recorded' );
		Moderation_Service::system_set_object_status( 'post', $post, 'hold' );

		wp_set_current_user( $admin );
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );
		$rows           = rest_do_request( new WP_REST_Request( 'GET', '/jetonomy/v1/moderation/queue' ) )->get_data()['data'] ?? array();
		$wp_rest_server = null;
		$row  = (array) current( array_filter( $rows, static fn( $r ) => $post === (int) ( (array) $r )['id'] ) );

		$this->assertNotEmpty( $row, 'the held topic is in the queue' );
		$this->assertSame( 0, (int) $row['author_id'] );
		$this->assertSame( 0, (int) $row['edited_by'] );
		$this->assertSame( '', $row['author_login'] );
		$this->assertStringNotContainsString( 'quiet-member', (string) $row['profile_url'] );
		$this->assertSame( 0, (int) $row['reputation'] );
	}
}
