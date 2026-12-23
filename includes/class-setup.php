<?php
/**
 * First setup: the one service the setup wizard and the get-setup-state /
 * run-setup abilities share.
 *
 * @package Jetonomy
 * @since   2.2.3
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;
use WP_Error;

class Setup {

	/** Set once the wizard (or run-setup) has finished. */
	public const COMPLETE_OPTION = 'jetonomy_setup_complete';

	/**
	 * Each setup step: done, what is missing, and where the owner fixes it.
	 *
	 * @return array{complete: bool, steps: array<int, array{id: string, label: string, done: bool, missing: string, where: string}>}
	 */
	public static function state(): array {
		$settings = get_option( Settings::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$wizard   = admin_url( 'admin.php?page=jetonomy-setup' );
		$space    = space_label( false, true );
		$steps    = array(
			array(
				'id'      => 'basics',
				/* translators: %s: the singular space label the site owner configured, lowercase (e.g. space, group). */
				'label'   => sprintf( __( 'Community address and default %s type', 'jetonomy' ), $space ),
				'done'    => ! empty( $settings['base_slug'] ) && ! empty( $settings['default_space_type'] ),
				/* translators: %s: the singular space label the site owner configured, lowercase (e.g. space, group). */
				'missing' => sprintf( __( 'The community address or the default %s type has never been saved.', 'jetonomy' ), $space ),
				'where'   => $wizard,
			),
			array(
				'id'      => 'permalinks',
				'label'   => __( 'Pretty permalinks', 'jetonomy' ),
				'done'    => '' !== (string) get_option( 'permalink_structure' ),
				'missing' => __( 'Plain permalinks are on, so community addresses do not work. Choose any other structure.', 'jetonomy' ),
				'where'   => admin_url( 'options-permalink.php' ),
			),
			array(
				'id'      => 'first_space',
				/* translators: %s: the singular space label the site owner configured, lowercase (e.g. space, group). */
				'label'   => sprintf( __( 'A first %s', 'jetonomy' ), $space ),
				'done'    => Space::count_for_admin( array() ) > 0,
				/* translators: 1: the singular space label the site owner configured, lowercase (e.g. space, group). 2: the plural member label, lowercase (e.g. members). */
				'missing' => sprintf( __( 'The community has no %1$s yet, so %2$s have nowhere to post.', 'jetonomy' ), $space, jetonomy_label( 'member', true, true ) ),
				'where'   => $wizard,
			),
			array(
				'id'      => 'finished',
				'label'   => __( 'Setup finished', 'jetonomy' ),
				'done'    => (bool) get_option( self::COMPLETE_OPTION ),
				'missing' => __( 'The setup wizard has not been finished.', 'jetonomy' ),
				'where'   => $wizard,
			),
		);
		foreach ( $steps as &$step ) {
			if ( $step['done'] ) {
				$step['missing'] = '';
			}
		}
		unset( $step );

		return array(
			'complete' => ! in_array( false, array_column( $steps, 'done' ), true ),
			'steps'    => $steps,
		);
	}

	/**
	 * Save the basics: community address, default space type, guest reading.
	 *
	 * @param array{base_slug?: string, default_space_type?: string} $chosen    Values chosen; a key left out keeps the stored value or gets the default.
	 * @param bool                                                   $overwrite True for the wizard (the owner is choosing now); false for run-setup, which never replaces a value the owner already saved.
	 * @param bool                                                   $dry_run   Answer the changes without saving.
	 * @return array{changes: array<string, array{old: mixed, new: mixed}>, kept: string[]}|WP_Error
	 */
	public static function save_basics( array $chosen, bool $overwrite, bool $dry_run = false ) {
		if ( isset( $chosen['default_space_type'] ) && ! in_array( $chosen['default_space_type'], Space::valid_types(), true ) ) {
			return new WP_Error(
				'jetonomy_invalid_space_type',
				/* translators: %s: comma-separated space types. */
				sprintf( __( 'default_space_type must be one of: %s.', 'jetonomy' ), implode( ', ', Space::valid_types() ) ),
				array( 'status' => 400 )
			);
		}
		if ( isset( $chosen['base_slug'] ) && '' === sanitize_title( (string) $chosen['base_slug'] ) ) {
			return new WP_Error( 'jetonomy_invalid_base_slug', __( 'base_slug needs letters or numbers.', 'jetonomy' ), array( 'status' => 400 ) );
		}

		$settings = get_option( Settings::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$wanted   = array(
			'base_slug'          => isset( $chosen['base_slug'] ) ? sanitize_title( (string) $chosen['base_slug'] ) : 'community',
			'default_space_type' => $chosen['default_space_type'] ?? 'forum',
			'guest_read'         => true,
		);
		$changes  = array();
		$kept     = array();
		foreach ( $wanted as $key => $value ) {
			$has = isset( $settings[ $key ] ) && '' !== $settings[ $key ];
			// A value the caller did not choose never replaces a stored one; run-setup keeps every stored one.
			$replace = ! $has || ( $overwrite && array_key_exists( $key, $chosen ) );
			if ( ! $replace ) {
				if ( array_key_exists( $key, $chosen ) && $settings[ $key ] !== $value ) {
					$kept[] = $key;
				}
				continue;
			}
			if ( ( $settings[ $key ] ?? null ) !== $value ) {
				$changes[ $key ]  = array(
					'old' => $settings[ $key ] ?? null,
					'new' => $value,
				);
				$settings[ $key ] = $value;
			}
		}
		if ( $changes && ! $dry_run ) {
			update_option( Settings::OPTION, $settings );
		}
		return array(
			'changes' => $changes,
			'kept'    => $kept,
		);
	}

	/**
	 * The first category and space, with the owner as its admin. Names that already exist are reused, never doubled.
	 *
	 * @param string $category_name Category name.
	 * @param string $space_name    Space name.
	 * @param string $description   Space description.
	 * @param int    $user_id       Owner.
	 * @return array{category_id: int, space_id: int, reused: array{category: bool, space: bool}}|WP_Error
	 */
	public static function first_space( string $category_name, string $space_name, string $description, int $user_id ) {
		$category_name = sanitize_text_field( $category_name );
		$space_name    = sanitize_text_field( $space_name );
		if ( '' === trim( $category_name ) || '' === trim( $space_name ) ) {
			return new WP_Error(
				'jetonomy_setup_names',
				sprintf(
					/* translators: 1: category label, lowercase (e.g. "category"). 2: the singular space label the site owner configured (e.g. space, group). */
					__( 'Please fill in the %1$s and %2$s name.', 'jetonomy' ),
					jetonomy_label( 'category', false, true ),
					space_label( false, true )
				),
				array( 'status' => 400 )
			);
		}

		$existing_cat = Category::find_top_level_by_name( $category_name );
		$cat_id       = $existing_cat ? (int) $existing_cat->id : Category::create(
			array(
				'name'       => $category_name,
				'visibility' => 'public',
			)
		);
		if ( $cat_id <= 0 ) {
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			return new WP_Error( 'jetonomy_setup_category', sprintf( __( 'Could not create the %s. Please try again.', 'jetonomy' ), jetonomy_label( 'category', false, true ) ), array( 'status' => 500 ) );
		}

		$settings       = get_option( Settings::OPTION, array() );
		$existing_space = Space::find_by_title_in_category( $space_name, $cat_id );
		$space_id       = $existing_space ? (int) $existing_space->id : Space::create(
			array(
				'category_id' => $cat_id,
				'author_id'   => $user_id,
				'type'        => is_array( $settings ) && ! empty( $settings['default_space_type'] ) ? $settings['default_space_type'] : 'forum',
				'title'       => $space_name,
				'description' => sanitize_textarea_field( $description ),
				'visibility'  => 'public',
				'join_policy' => 'open',
			)
		);
		if ( is_wp_error( $space_id ) ) {
			return $space_id;
		}

		$added = SpaceMember::is_member( $space_id, $user_id ) ? true : SpaceMember::add( $space_id, $user_id, 'admin' );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		UserProfile::find_or_create( $user_id );

		return array(
			'category_id' => $cat_id,
			'space_id'    => (int) $space_id,
			'reused'      => array(
				'category' => (bool) $existing_cat,
				'space'    => (bool) $existing_space,
			),
		);
	}

	/** Mark setup finished and let the community's addresses register. */
	public static function finish(): void {
		flush_rewrite_rules();
		update_option( self::COMPLETE_OPTION, true );
	}
}
