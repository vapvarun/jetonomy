<?php
/**
 * Settings kept outside jetonomy_settings (Jetonomy Pro's extensions), reachable by get-settings and update-settings.
 *
 * Each group is filled through `jetonomy_ability_settings_groups` by the code that owns the option, and saves
 * through that code's own sanitizer: this class only names keys, masks secrets and keeps a change all or nothing.
 *
 * @package Jetonomy
 * @since   2.2.3
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

use WP_Error;

class Settings_Groups {

	/** Separates a group id from its field in an ability key: "ai:default_provider". */
	public const SEP = ':';

	/**
	 * Every registered group, with a well-formed shape. A group missing a callable is left out.
	 *
	 * @return array<string, array{label: string, where: string, fields: array<string, array<string, mixed>>, read: callable, write: callable}>
	 */
	public static function all(): array {
		/**
		 * Filter the settings groups that live outside jetonomy_settings. Jetonomy Pro adds one per extension.
		 *
		 * Each group: `label`, `where` (admin URL), `fields` (field => JSON schema, plus `secret` or `confirm` => true),
		 * `read` (callable: field => stored value, secrets unmasked) and `write` (callable( array $patch, bool $dry_run ):
		 * array{saved: array, notices?: string[]}|WP_Error, through the owner's own sanitizer; saved = the field
		 * values as stored or, on a dry run, as they would be).
		 *
		 * @since 2.2.3
		 *
		 * @param array<string, array<string, mixed>> $groups Group id => group.
		 */
		$groups = (array) apply_filters( 'jetonomy_ability_settings_groups', array() );
		$out    = array();
		foreach ( $groups as $id => $group ) {
			if ( ! is_array( $group ) || ! is_callable( $group['read'] ?? null ) || ! is_callable( $group['write'] ?? null ) || empty( $group['fields'] ) ) {
				continue;
			}
			$out[ sanitize_key( (string) $id ) ] = array(
				'label'  => (string) ( $group['label'] ?? $id ),
				'where'  => (string) ( $group['where'] ?? '' ),
				'fields' => (array) $group['fields'],
				'read'   => $group['read'],
				'write'  => $group['write'],
			);
		}
		return $out;
	}

	/**
	 * Every group field as an ability key => its definition (marks included).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		$schema = array();
		foreach ( self::all() as $id => $group ) {
			foreach ( $group['fields'] as $field => $def ) {
				$schema[ $id . self::SEP . $field ] = (array) $def + array( 'section' => $id );
			}
		}
		return $schema;
	}

	/**
	 * Group values by ability key, secrets masked.
	 *
	 * @param string[]|null $keys Ability keys, or null for all.
	 * @return array<string, mixed>
	 */
	public static function read( ?array $keys = null ): array {
		$out = array();
		foreach ( self::all() as $id => $group ) {
			$wanted = self::fields_of( $id, $group, $keys );
			if ( ! $wanted ) {
				continue;
			}
			$values = (array) call_user_func( $group['read'] );
			foreach ( $wanted as $field ) {
				$value = $values[ $field ] ?? null;
				if ( ! empty( $group['fields'][ $field ]['secret'] ) ) {
					$value = '' === (string) $value ? '' : Settings::MASK;
				}
				$out[ $id . self::SEP . $field ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Save group fields: every group is checked by a dry run first, so one refused value saves nothing.
	 *
	 * @param array<string, mixed> $patch   Ability key => value.
	 * @param bool                 $dry_run Answer without saving.
	 * @return array{settings: array<string, mixed>, previous: array<string, mixed>, notices: array<int, array{code: string, message: string}>}|WP_Error
	 */
	public static function write( array $patch, bool $dry_run = false ) {
		$groups = self::all();
		$parts  = self::split( $patch, $groups );
		$out    = array(
			'settings' => array(),
			'previous' => self::read( array_keys( $patch ) ),
			'notices'  => array(),
		);
		$plans  = array();
		foreach ( $parts as $id => $fields ) {
			$plan = call_user_func( $groups[ $id ]['write'], $fields, true );
			if ( is_wp_error( $plan ) ) {
				return self::refusal( $plan );
			}
			$plans[ $id ] = $plan;
		}
		foreach ( $parts as $id => $fields ) {
			$done = $dry_run ? $plans[ $id ] : call_user_func( $groups[ $id ]['write'], $fields, false );
			if ( is_wp_error( $done ) ) {
				return self::refusal( $done );
			}
			foreach ( array_keys( $fields ) as $field ) {
				$value = $done['saved'][ $field ] ?? null;
				if ( ! empty( $groups[ $id ]['fields'][ $field ]['secret'] ) ) {
					$value = '' === (string) $value ? '' : Settings::MASK;
				}
				$out['settings'][ $id . self::SEP . $field ] = $value;
			}
			foreach ( (array) ( $done['notices'] ?? array() ) as $message ) {
				$out['notices'][] = array(
					'code'    => 'jetonomy_setting_notice',
					'message' => (string) $message,
				);
			}
		}
		return $out;
	}

	/**
	 * The keys of a patch that belong to groups.
	 *
	 * @param array<string, mixed> $patch Ability key => value.
	 * @return array<string, mixed>
	 */
	public static function only_group_keys( array $patch ): array {
		return array_filter( $patch, static fn( $key ): bool => false !== strpos( (string) $key, self::SEP ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Patch fields per group. A masked secret sent back keeps the stored one, so it is left out.
	 *
	 * @param array<string, mixed>                $patch  Ability key => value.
	 * @param array<string, array<string, mixed>> $groups Groups.
	 * @return array<string, array<string, mixed>>
	 */
	private static function split( array $patch, array $groups ): array {
		$parts = array();
		foreach ( $patch as $key => $value ) {
			[ $id, $field ] = array_pad( explode( self::SEP, (string) $key, 2 ), 2, '' );
			if ( ! isset( $groups[ $id ]['fields'][ $field ] ) ) {
				continue;
			}
			if ( ! empty( $groups[ $id ]['fields'][ $field ]['secret'] ) && Settings::MASK === $value ) {
				continue;
			}
			$parts[ $id ][ $field ] = $value;
		}
		return $parts;
	}

	/**
	 * The fields of one group a read asks for.
	 *
	 * @param string               $id    Group id.
	 * @param array<string, mixed> $group Group.
	 * @param string[]|null        $keys  Ability keys, or null for all.
	 * @return string[]
	 */
	private static function fields_of( string $id, array $group, ?array $keys ): array {
		$fields = array_keys( $group['fields'] );
		if ( null === $keys ) {
			return $fields;
		}
		return array_values( array_filter( $fields, static fn( $field ): bool => in_array( $id . self::SEP . $field, $keys, true ) ) );
	}

	/**
	 * A group's refusal as a 400, nothing saved.
	 *
	 * @param WP_Error $error The group's error.
	 * @return WP_Error
	 */
	private static function refusal( WP_Error $error ): WP_Error {
		$data = (array) $error->get_error_data();
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), array( 'status' => (int) ( $data['status'] ?? 400 ) ) + $data );
	}
}
