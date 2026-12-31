<?php
/**
 * Links to a space, topic or tag with a non-Latin name are encoded once. WordPress stores such a slug already encoded.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Models\Tag;
use WP_REST_Request;
use WP_UnitTestCase;

class NonLatinLinksTest extends WP_UnitTestCase {

	private object $space;
	private object $post;
	private object $tag;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		$owner       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->space = Space::find(
			(int) Space::create(
				array(
					'title'      => 'قوارب الميناء',
					'slug'       => '',
					'type'       => 'forum',
					'visibility' => 'public',
					'author_id'  => $owner,
				)
			)
		);
		$this->post  = Post::find(
			(int) Post::create(
				array(
					'space_id'      => (int) $this->space->id,
					'author_id'     => $owner,
					'title'         => 'رحلة إلى الميناء',
					'slug'          => sanitize_title( 'رحلة إلى الميناء' ),
					'content'       => '<p>نص</p>',
					'content_plain' => 'نص',
					'type'          => 'topic',
					'status'        => 'publish',
				)
			)
		);
		$this->tag   = Tag::find( (int) Tag::find_or_create( 'رحلات' ) );
		Tag::attach_to_post( (int) $this->post->id, (int) $this->tag->id );
	}

	private function get( string $route, array $params = array() ): array {
		$request = new WP_REST_Request( 'GET', '/jetonomy/v1' . $route );
		$request->set_query_params( $params );
		return (array) rest_do_request( $request )->get_data();
	}

	public function test_api_links_are_encoded_once(): void {
		$this->assertStringContainsString( '%d9', $this->space->slug, 'The stored slug is encoded.' );
		$this->assertStringEndsWith( '/s/' . $this->space->slug . '/', $this->get( '/spaces/' . $this->space->id )['url'] );
		$this->assertStringEndsWith( '/s/' . $this->space->slug . '/t/' . $this->post->slug . '/', $this->get( '/posts/' . $this->post->id )['url'] );
	}

	public function test_search_by_a_non_latin_tag_finds_the_topic(): void {
		foreach ( array( $this->tag->slug, 'رحلات' ) as $tag ) {
			$found = $this->get(
				'/search',
				array(
					'type' => 'post',
					'tag'  => $tag,
				)
			);
			$this->assertSame( array( (int) $this->post->id ), array_map( 'intval', wp_list_pluck( $found['data'] ?? array(), 'id' ) ) );
		}
	}

	public function test_no_stored_slug_is_encoded_again(): void {
		$bad = array();
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( JETONOMY_DIR . $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( 'php' === $file->getExtension() && ! str_contains( $file->getPathname(), '/qa/' ) && preg_match( '/route_url\( \'(space|post|tag|category|new-post|edit-space|space-feed)[^;]*rawurlencode/', (string) file_get_contents( $file->getPathname() ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin source.
					$bad[] = $file->getPathname();
				}
			}
		}
		$this->assertSame( array(), $bad );
	}
}
