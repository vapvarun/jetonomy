<?php
/**
 * Admin AJAX handler — setup wizard.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Space;
use Jetonomy\Setup;

class Setup_Handler {

	public function __construct() {
		add_action( 'wp_ajax_jetonomy_setup_save', array( $this, 'ajax_setup_save' ) );
		add_action( 'wp_ajax_jetonomy_setup_create_sample', array( $this, 'ajax_setup_create_sample' ) );
	}

	/**
	 * The basics the wizard posted, as Setup::save_basics() takes them. An empty address keeps the current one and an
	 * unknown type falls back to forum, as the wizard always did.
	 *
	 * @return array{base_slug?: string, default_space_type?: string}
	 */
	private function posted_basics(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Both callers check the jetonomy_setup nonce first.
		$chosen = array();
		if ( isset( $_POST['base_slug'] ) ) {
			$chosen['base_slug'] = sanitize_title( wp_unslash( $_POST['base_slug'] ) ) ?: \Jetonomy\base_slug();
		}
		if ( isset( $_POST['default_space_type'] ) || isset( $_POST['default_type'] ) ) {
			$chosen['default_space_type'] = $this->sanitize_space_type( wp_unslash( $_POST['default_space_type'] ?? $_POST['default_type'] ?? 'forum' ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $chosen;
	}

	public function ajax_setup_save(): void {
		check_ajax_referer( 'jetonomy_setup', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		$saved = Setup::save_basics( $this->posted_basics(), true );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( $saved->get_error_message() );
		}

		// A host that removed the first-space step (jetonomy_setup_steps) sends no names: save the basics and finish
		// without inventing a "General" category and a space the host never asked for.
		if ( ! isset( $_POST['space_name'] ) && ! isset( $_POST['category_name'] ) ) {
			Setup::finish();
			wp_send_json_success(
				array(
					'category_id' => 0,
					'space_id'    => 0,
				)
			);
		}

		$space = Setup::first_space(
			wp_unslash( (string) ( $_POST['category_name'] ?? __( 'General', 'jetonomy' ) ) ),
			wp_unslash( (string) ( $_POST['space_name'] ?? __( 'Community Discussion', 'jetonomy' ) ) ),
			wp_unslash( (string) ( $_POST['space_description'] ?? '' ) ),
			get_current_user_id()
		);
		if ( is_wp_error( $space ) ) {
			wp_send_json_error( $space->get_error_message() );
		}

		Setup::finish();
		wp_send_json_success( $space );
	}

	public function ajax_setup_create_sample(): void {
		check_ajax_referer( 'jetonomy_setup', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		$saved = Setup::save_basics( $this->posted_basics(), true );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( $saved->get_error_message() );
		}

		// The seeder refuses a community with spaces or topics of its own; the wizard asks the owner, then sends force.
		$demo = Demo_Seeder::import( get_current_user_id(), ! empty( $_POST['force'] ) );
		if ( is_wp_error( $demo ) ) {
			wp_send_json_error(
				array(
					'code'    => $demo->get_error_code(),
					'message' => $demo->get_error_message(),
				)
			);
		}

		Setup::finish();
		wp_send_json_success( array( 'message' => __( 'Sample community created with realistic multi-user content.', 'jetonomy' ) ) );
	}

	/**
	 * Restrict the saved space type to the four supported values. Anything else
	 * falls back to 'forum' so the dropdown can never persist a bogus option.
	 */
	private function sanitize_space_type( $value ): string {
		$value = sanitize_key( (string) $value );
		return in_array( $value, Space::valid_types(), true ) ? $value : 'forum';
	}
}
