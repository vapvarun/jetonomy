<?php
/**
 * P5 (card 10551512295): saving a category must not wipe an icon the form did
 * not choose. The picker offers 24 icons; a stored gamepad-2 arrives unselected
 * and the JS sent icon='' which the handler stored as NULL.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Permissions\Capabilities;

class CategoryIconKeptTest extends WP_Ajax_UnitTestCase {

	private int $admin;
	private int $cat;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$account     = new \WP_User( $this->admin );
		foreach ( Capabilities::all() as $cap ) {
			$account->add_cap( $cap );
		}
		$this->cat = Category::create(
			array(
				'name'  => 'Icon ' . uniqid(),
				'icon'  => 'gamepad-2',
				'color' => '#112233',
			)
		);
		new \Jetonomy\Admin\Ajax\Categories_Handler();
	}

	private function update( array $post ): array {
		wp_set_current_user( $this->admin );
		$_POST                = array_merge(
			array(
				'nonce' => wp_create_nonce( 'jetonomy_admin' ),
				'id'    => $this->cat,
			),
			$post
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax( 'jetonomy_update_category' );
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the JSON response is asserted.
		}
		return (array) json_decode( $this->_last_response, true );
	}

	public function test_empty_icon_keeps_the_stored_one(): void {
		$res = $this->update(
			array(
				'name'  => 'Renamed',
				'icon'  => '',
				'color' => '#445566',
			)
		);
		$this->assertTrue( $res['success'] ?? false, wp_json_encode( $res ) );
		$cat = Category::find( $this->cat );
		$this->assertSame( 'gamepad-2', $cat->icon );
		$this->assertSame( '#445566', $cat->color );
	}

	/** @covers-existing */
	public function test_missing_icon_keeps_the_stored_one(): void {
		$this->update( array( 'name' => 'Renamed' ) );
		$this->assertSame( 'gamepad-2', Category::find( $this->cat )->icon );
	}

	/** @covers-existing */
	public function test_a_chosen_icon_still_replaces_it(): void {
		$this->update(
			array(
				'name' => 'Renamed',
				'icon' => 'folder',
			)
		);
		$this->assertSame( 'folder', Category::find( $this->cat )->icon );
	}
}
