<?php
/**
 * P5 (cards 10565747054, 10585184183, 10541992574, 10551711016):
 * - a draft keeps its poll, custom-field values and attachment links
 *   (jetonomy_draft_saved carries the create request; the public create hook
 *   stays silent for a draft);
 * - the Auto-Rules list URL keeps type / action / search filters and page;
 * - a URL custom field is a link on the topic, one renderer for every context.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use WP_REST_Request;
use WP_REST_Server;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;

class DraftPersistenceTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $space_id;
	private int $author;
	private string $url_slug;

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
		update_option( 'jetonomy_pro_extensions', array( 'polls', 'custom-fields', 'attachments' ) );
		update_option(
			'jetonomy_pro_license',
			array(
				'key'        => 'test-key',
				'status'     => 'valid',
				'expires'    => 'lifetime',
				'tier'       => 'lifetime',
				'item_name'  => 'Jetonomy Pro',
				'checked_at' => current_time( 'mysql', true ),
			)
		);
		foreach ( array( 'Polls\Extension', 'Custom_Fields\Extension', 'Attachments\Extension' ) as $class ) {
			$ext = new ( 'Jetonomy_Pro\Extensions\\' . $class )();
			$ext->activate();
			$ext->boot();
		}
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->author );
		$this->space_id = (int) Space::create(
			array(
				'title'      => 'Draft space',
				'slug'       => 'draft-space-' . uniqid(),
				'visibility' => 'public',
			),
			$this->author
		);

		$this->url_slug = 'repro-' . uniqid();
		$this->post(
			'/jetonomy/v1/fields',
			array(
				'name'       => 'Link to reproduction',
				'slug'       => $this->url_slug,
				'field_type' => 'url',
				'context'    => 'post',
			)
		);
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		unset( $_GET['rule_type'], $_GET['rule_action'], $_GET['rule_s'], $_GET['paged_rules'] );
		parent::tear_down();
	}

	private function post( string $route, array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );
		return $this->server->dispatch( $request );
	}

	private function create_topic( string $status ): int {
		$res = $this->post(
			'/jetonomy/v1/spaces/' . $this->space_id . '/posts',
			array(
				'title'         => 'A topic ' . uniqid(),
				'content'       => '<p>Body of the topic.</p>',
				'status'        => $status,
				'poll_question' => 'Which one?',
				'poll_options'  => array( 'Alpha', 'Beta' ),
				'custom_fields' => array( $this->url_slug => 'https://example.com/repro' ),
			)
		);
		$this->assertContains( $res->get_status(), array( 200, 201 ), wp_json_encode( $res->get_data() ) );
		return (int) $res->get_data()['id'];
	}

	private function count_for( string $table, string $col, int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table} WHERE {$col} = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public function test_a_draft_keeps_its_poll_and_fields_without_a_public_hook(): void {
		$fired = 0;
		add_action(
			'jetonomy_after_create_post',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		$id = $this->create_topic( 'draft' );

		$this->assertSame( 'draft', Post::find( $id )->status );
		$this->assertSame( 0, $fired, 'a draft must not fire the public create hook' );
		$this->assertSame( 1, $this->count_for( 'jt_pro_polls', 'post_id', $id ), 'poll row created for the draft' );
		$this->assertSame( 1, $this->count_for( 'jt_pro_field_values', 'object_id', $id ), 'field value kept for the draft' );
	}

	public function test_publishing_the_draft_does_not_duplicate_the_poll(): void {
		$id = $this->create_topic( 'draft' );
		$this->assertTrue( Post::publish_draft( $id ) );
		$this->assertSame( 1, $this->count_for( 'jt_pro_polls', 'post_id', $id ) );
		$this->assertSame( 1, $this->count_for( 'jt_pro_field_values', 'object_id', $id ) );
	}

	public function test_a_published_topic_is_unchanged(): void {
		$id = $this->create_topic( 'publish' );
		$this->assertSame( 1, $this->count_for( 'jt_pro_polls', 'post_id', $id ) );
		$this->assertSame( 1, $this->count_for( 'jt_pro_field_values', 'object_id', $id ) );
	}

	public function test_a_url_field_is_a_link_and_other_values_stay_text(): void {
		$id = $this->create_topic( 'publish' );
		ob_start();
		( new \Jetonomy_Pro\Extensions\Custom_Fields\Extension() )->render_post_meta_fields( Post::find( $id ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( '<a href="https://example.com/repro"', $html );
		$this->assertStringContainsString( 'rel="noopener nofollow ugc"', $html );
	}

	public function test_a_non_http_url_is_never_linked(): void {
		global $wpdb;
		$id = $this->create_topic( 'publish' );
		$wpdb->update( $wpdb->prefix . 'jt_pro_field_values', array( 'value' => 'javascript:alert(1)' ), array( 'object_id' => $id ) );
		ob_start();
		( new \Jetonomy_Pro\Extensions\Custom_Fields\Extension() )->render_post_meta_fields( Post::find( $id ) );
		$html = ob_get_clean();
		$this->assertStringNotContainsString( '<a href=', $html );
		$this->assertStringContainsString( 'javascript:alert(1)', $html );
	}

	public function test_auto_rules_list_url_keeps_filters_and_page(): void {
		$_GET['rule_type']   = 'keyword';
		$_GET['rule_action'] = 'hold';
		$_GET['rule_s']      = 'spam';
		$_GET['paged_rules'] = '3';
		$url                 = $this->list_url( array( 'edit_rule' => 9 ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( 'keyword', $q['rule_type'] );
		$this->assertSame( 'hold', $q['rule_action'] );
		$this->assertSame( 'spam', $q['rule_s'] );
		$this->assertSame( '3', $q['paged_rules'] );
		$this->assertSame( '9', $q['edit_rule'] );
		$this->assertSame( 'auto-rules', $q['tab'] );
	}

	public function test_auto_rules_list_url_drops_junk_filters(): void {
		$_GET['rule_type'] = 'nonsense';
		parse_str( (string) wp_parse_url( $this->list_url(), PHP_URL_QUERY ), $q );
		$this->assertArrayNotHasKey( 'rule_type', $q );
		$this->assertArrayNotHasKey( 'paged_rules', $q );
	}

	private function list_url( array $extra = array() ): string {
		$m = new \ReflectionMethod( \Jetonomy_Pro\Extensions\Advanced_Moderation\Extension::class, 'list_url' );
		return (string) $m->invoke( null, $extra );
	}
}
