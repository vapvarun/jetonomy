<?php
/**
 * Admin AJAX handler — setup wizard.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;

class Setup_Handler {

	public function __construct() {
		add_action( 'wp_ajax_jetonomy_setup_save', array( $this, 'ajax_setup_save' ) );
		add_action( 'wp_ajax_jetonomy_setup_create_sample', array( $this, 'ajax_setup_create_sample' ) );
	}

	public function ajax_setup_save(): void {
		check_ajax_referer( 'jetonomy_setup', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		$settings = get_option( 'jetonomy_settings', array() );

		// Preserve existing values if the field wasn't submitted: defaulting to 'community'
		// on a missing POST would silently revert admin-customized base_slugs after any
		// re-trip through the wizard (e.g. accidental re-run after an update).
		if ( isset( $_POST['base_slug'] ) ) {
			$settings['base_slug'] = sanitize_title( wp_unslash( $_POST['base_slug'] ) ) ?: \Jetonomy\base_slug();
		} elseif ( empty( $settings['base_slug'] ) ) {
			$settings['base_slug'] = 'community';
		}

		if ( isset( $_POST['default_space_type'] ) || isset( $_POST['default_type'] ) ) {
			$settings['default_space_type'] = $this->sanitize_space_type( wp_unslash( $_POST['default_space_type'] ?? $_POST['default_type'] ?? 'forum' ) );
		} elseif ( empty( $settings['default_space_type'] ) ) {
			$settings['default_space_type'] = 'forum';
		}

		if ( ! isset( $settings['guest_read'] ) ) {
			$settings['guest_read'] = true;
		}
		update_option( 'jetonomy_settings', $settings );

		// A host that removed the first-space step (jetonomy_setup_steps) sends no names: save the basics and finish
		// without inventing a "General" category and a space the host never asked for.
		if ( ! isset( $_POST['space_name'] ) && ! isset( $_POST['category_name'] ) ) {
			flush_rewrite_rules();
			update_option( 'jetonomy_setup_complete', true );
			wp_send_json_success(
				array(
					'category_id' => 0,
					'space_id'    => 0,
				)
			);
		}

		$cat_name   = sanitize_text_field( wp_unslash( $_POST['category_name'] ?? __( 'General', 'jetonomy' ) ) );
		$space_name = sanitize_text_field( wp_unslash( $_POST['space_name'] ?? __( 'Community Discussion', 'jetonomy' ) ) );
		$space_desc = sanitize_textarea_field( wp_unslash( $_POST['space_description'] ?? '' ) );

		// The wizard form checks this too; a direct request must not create a nameless category and space.
		if ( '' === trim( $cat_name ) || '' === trim( $space_name ) ) {
			wp_send_json_error(
				sprintf(
					/* translators: 1: category label, lowercase (e.g. "category"). 2: the singular space label the site owner configured (e.g. space, group). */
					__( 'Please fill in the %1$s and %2$s name.', 'jetonomy' ),
					\Jetonomy\jetonomy_label( 'category', false, true ),
					\Jetonomy\space_label( false, true )
				)
			);
		}

		// Running the wizard again with names that already exist reuses those
		// rows; it used to add a second "General" and a second space silently.
		$existing_cat = Category::find_top_level_by_name( $cat_name );
		$cat_id       = $existing_cat ? (int) $existing_cat->id : Category::create(
			array(
				'name'       => $cat_name,
				'visibility' => 'public',
			)
		);
		if ( $cat_id <= 0 ) {
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			wp_send_json_error( sprintf( __( 'Could not create the %s. Please try again.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) ) );
		}

		$existing_space = Space::find_by_title_in_category( $space_name, $cat_id );
		$space_id       = $existing_space ? (int) $existing_space->id : Space::create(
			array(
				'category_id' => $cat_id,
				'author_id'   => get_current_user_id(),
				'type'        => $settings['default_space_type'],
				'title'       => $space_name,
				'description' => $space_desc,
				'visibility'  => 'public',
				'join_policy' => 'open',
			)
		);

		if ( is_wp_error( $space_id ) ) {
			wp_send_json_error( $space_id->get_error_message() );
		}

		$add_result = SpaceMember::is_member( $space_id, get_current_user_id() ) ? true : SpaceMember::add( $space_id, get_current_user_id(), 'admin' );
		if ( is_wp_error( $add_result ) ) {
			wp_send_json_error( $add_result->get_error_message() );
		}
		UserProfile::find_or_create( get_current_user_id() );

		flush_rewrite_rules();
		update_option( 'jetonomy_setup_complete', true );

		wp_send_json_success(
			array(
				'category_id' => $cat_id,
				'space_id'    => $space_id,
				'reused'      => array(
					'category' => (bool) $existing_cat,
					'space'    => (bool) $existing_space,
				),
			)
		);
	}

	public function ajax_setup_create_sample(): void {
		check_ajax_referer( 'jetonomy_setup', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		$uid = get_current_user_id();

		$settings = get_option( 'jetonomy_settings', array() );

		// Same preservation rule as ajax_setup_save — never default base_slug
		// back to 'community' on missing POST.
		if ( isset( $_POST['base_slug'] ) ) {
			$settings['base_slug'] = sanitize_title( wp_unslash( $_POST['base_slug'] ) ) ?: \Jetonomy\base_slug();
		} elseif ( empty( $settings['base_slug'] ) ) {
			$settings['base_slug'] = 'community';
		}

		if ( isset( $_POST['default_space_type'] ) || isset( $_POST['default_type'] ) ) {
			$settings['default_space_type'] = $this->sanitize_space_type( wp_unslash( $_POST['default_space_type'] ?? $_POST['default_type'] ?? 'forum' ) );
		} elseif ( empty( $settings['default_space_type'] ) ) {
			$settings['default_space_type'] = 'forum';
		}

		if ( ! isset( $settings['guest_read'] ) ) {
			$settings['guest_read'] = true;
		}
		update_option( 'jetonomy_settings', $settings );

		// The seeder refuses a community with spaces or topics of its own; the wizard asks the owner, then sends force.
		$demo = Demo_Seeder::import( $uid, ! empty( $_POST['force'] ) );
		if ( is_wp_error( $demo ) ) {
			wp_send_json_error(
				array(
					'code'    => $demo->get_error_code(),
					'message' => $demo->get_error_message(),
				)
			);
		}

		flush_rewrite_rules();
		update_option( 'jetonomy_setup_complete', true );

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
