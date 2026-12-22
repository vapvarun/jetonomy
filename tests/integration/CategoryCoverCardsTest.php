<?php
/**
 * Category covers and the Cards layout for sub-categories (2.2.2).
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;

class CategoryCoverCardsTest extends WP_UnitTestCase {

	private const COVER = 'https://example.com/wp-content/uploads/2026/12/fields.jpg';

	private int $admin;
	private int $manager;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		\Jetonomy\Cache::flush();
		delete_option( 'jetonomy_settings' );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$manager       = new \WP_User( $this->manager );
		$manager->add_cap( 'jetonomy_manage_categories' );
		$manager->add_cap( 'jetonomy_upload_media', false ); // A category manager this site does not let upload.
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		delete_option( 'jetonomy_settings' );
		parent::tear_down();
	}

	private function request( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function category( array $data ): object {
		return Category::find( (int) Category::create( $data + array( 'slug' => 'cc-' . uniqid() ) ) );
	}

	private function space( int $category_id, string $title, string $visibility = 'public' ): int {
		return (int) Space::create(
			array(
				'title'       => $title,
				'slug'        => 'cc-' . uniqid(),
				'category_id' => $category_id,
				'visibility'  => $visibility,
			),
			$this->admin
		);
	}

	private function render( string $view, array $data = array() ): string {
		\Jetonomy\Cache::flush();
		Space::bump_tree_generation();
		ob_start();
		include JETONOMY_DIR . 'templates/views/' . $view . '.php';
		return (string) ob_get_clean();
	}

	public function test_a_cover_set_over_rest_is_returned_and_can_be_removed(): void {
		wp_set_current_user( $this->admin );
		$made = $this->request(
			'POST',
			'/jetonomy/v1/categories',
			array(
				'name'        => 'Priority Sectors',
				'cover_image' => self::COVER,
			)
		);
		$this->assertSame( 201, $made->get_status() );
		$this->assertSame( self::COVER, $made->get_data()['cover_image'] );
		$id = (int) $made->get_data()['id'];

		$cleared = $this->request( 'PATCH', '/jetonomy/v1/categories/' . $id, array( 'cover_image' => '' ) );
		$this->assertSame( 200, $cleared->get_status() );
		$this->assertSame( '', $cleared->get_data()['cover_image'] );
		$this->assertNull( Category::find( $id )->cover_image );
	}

	public function test_a_manager_who_cannot_upload_cannot_set_a_new_cover(): void {
		wp_set_current_user( $this->admin );
		$id = (int) $this->category( array( 'name' => 'Funding' ) )->id;

		wp_set_current_user( $this->manager );
		$this->assertFalse( \Jetonomy\Permissions\Capabilities::can_upload( $this->manager ), 'fixture: no upload rights' );
		$refused = $this->request( 'PATCH', '/jetonomy/v1/categories/' . $id, array( 'cover_image' => self::COVER ) );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertNull( Category::find( $id )->cover_image );

		$bad = $this->request( 'PATCH', '/jetonomy/v1/categories/' . $id, array( 'cover_image' => 'javascript:alert(1)' ) );
		$this->assertSame( 400, $bad->get_status() );
	}

	public function test_compact_is_the_default_and_pages_keep_their_chips(): void {
		$this->assertSame( 'compact', \Jetonomy\subcategory_layout() );
		$parent = $this->category( array( 'name' => 'Priority Sectors' ) );
		$child  = $this->category(
			array(
				'name'      => 'Agriculture',
				'parent_id' => (int) $parent->id,
			)
		);
		$this->space( (int) $child->id, 'Plant breeding ideas' );

		$html = $this->render( 'home' );
		$this->assertStringContainsString( 'jt-cat-chips', $html );
		$this->assertStringNotContainsString( 'jt-subcat-grid', $html );
		$this->assertStringNotContainsString( 'jt-cat-banner', $this->render( 'category', array( 'slug' => $parent->slug ) ) );
	}

	public function test_cards_show_own_spaces_first_and_never_a_hidden_space_or_an_empty_group(): void {
		update_option( 'jetonomy_settings', array( 'subcategory_layout' => 'cards' ) );
		$parent = $this->category(
			array(
				'name'        => 'Priority Sectors',
				'cover_image' => self::COVER,
			)
		);
		$this->space( (int) $parent->id, 'Sample space owned by the category' );
		$farm = $this->category(
			array(
				'name'      => 'Agriculture',
				'parent_id' => (int) $parent->id,
			)
		);
		$this->space( (int) $farm->id, 'Plant breeding ideas' );
		$this->space( (int) $farm->id, 'Board room', 'hidden' );
		$this->category(
			array(
				'name'      => 'Empty Corner',
				'parent_id' => (int) $parent->id,
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$html = $this->render( 'home' );
		$this->assertLessThan( strpos( $html, 'jt-subcat-grid' ), strpos( $html, 'Sample space owned by the category' ), 'own spaces come first' );
		$this->assertStringContainsString( 'Agriculture', $html );
		$this->assertStringContainsString( '1 space<', $html, 'the hidden space is not counted' );
		$this->assertStringNotContainsString( 'Board room', $html );
		$this->assertStringNotContainsString( 'Empty Corner', $html, 'a group with nothing in it is not shown' );

		$page = $this->render( 'category', array( 'slug' => $parent->slug ) );
		$this->assertStringContainsString( 'jt-cat-banner', $page );
		$this->assertStringContainsString( esc_url( self::COVER ), $page );
		$this->assertStringContainsString( 'Subcategories', $page );
	}

	public function test_a_save_without_the_layout_field_keeps_the_stored_choice(): void {
		wp_set_current_user( $this->admin );
		$this->assertNotWPError( \Jetonomy\Settings::write( array( 'subcategory_layout' => 'cards' ), 'rest' ) );
		// An Appearance form post without the radio (a settings page opened before 2.2.2) must not reset it.
		$this->assertSame( 'cards', \Jetonomy\Settings::sanitize( array( 'accent_color' => '#1d4ed8' ) )['subcategory_layout'] );
		$this->assertSame( 'compact', \Jetonomy\Settings::sanitize( array( 'accent_color' => '#1d4ed8', 'subcategory_layout' => 'compact' ) )['subcategory_layout'] );
		$this->assertWPError( \Jetonomy\Settings::write( array( 'subcategory_layout' => 'grid' ), 'rest' ) );
		$this->assertSame( 'cards', \Jetonomy\subcategory_layout() );
	}

	public function test_a_category_cover_counts_as_an_image_in_use(): void {
		$this->category(
			array(
				'name'        => 'Funding',
				'cover_image' => self::COVER,
			)
		);
		$this->assertSame( 1, Category::count_images_containing( '2026/12/fields.jpg' ) );
		$this->assertSame( 0, Category::count_images_containing( '2026/12/other.jpg' ) );
	}
}
