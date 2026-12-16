<?php
/**
 * Integration test: url, tags and is_mature on posts and spaces (2.2.1).
 *
 * The app showed no tags and could not share a topic, because the post shape
 * carried neither; and it had no way to know a space was marked mature, which
 * the app stores need it to hide by default.
 *
 * @package Jetonomy\Tests\Integration\API
 */

namespace Jetonomy\Tests\Integration\API;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\Post;
use Jetonomy\Models\Tag;

class AppPostFieldsTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $space_id;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();

		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$cat            = Category::create(
			array(
				'name' => 'AppFields Cat',
				'slug' => 'appfields-cat-' . uniqid(),
			)
		);
		$this->space_id = Space::create(
			array(
				'title'       => 'AppFields Space',
				'slug'        => 'appfields-space',
				'category_id' => $cat,
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$this->post_id  = Post::create(
			array(
				'space_id'  => $this->space_id,
				'author_id' => self::factory()->user->create(),
				'title'     => 'Tagged post',
				'slug'      => 'tagged-post',
				'content'   => 'Body',
				'status'    => 'publish',
			)
		);
		Tag::attach_to_post( $this->post_id, Tag::find_or_create( 'roadmap' ) );
	}

	private function get( string $route ): array {
		\Jetonomy\Cache::flush();
		return $this->server->dispatch( new WP_REST_Request( 'GET', $route ) )->get_data();
	}

	public function test_post_carries_url_and_tags(): void {
		$post = $this->get( '/jetonomy/v1/posts/' . $this->post_id );

		$this->assertStringEndsWith( '/s/appfields-space/t/tagged-post/', $post['url'] );
		$this->assertSame( array( array( 'name' => 'roadmap', 'slug' => 'roadmap' ) ), $post['tags'] );
	}

	public function test_mature_follows_the_space_setting(): void {
		$this->assertFalse( $this->get( '/jetonomy/v1/posts/' . $this->post_id )['is_mature'] );
		$this->assertFalse( $this->get( '/jetonomy/v1/spaces/' . $this->space_id )['is_mature'] );

		Space::update( $this->space_id, array( 'settings' => wp_json_encode( Space::merge_settings( $this->space_id, array( 'mature' => '1' ) ) ) ) );

		$this->assertTrue( $this->get( '/jetonomy/v1/posts/' . $this->post_id )['is_mature'] );
		$this->assertTrue( $this->get( '/jetonomy/v1/spaces/' . $this->space_id )['is_mature'] );
	}
}
