<?php
/**
 * Abstract base model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use function Jetonomy\table;

abstract class Model {

	abstract protected static function table_name(): string;

	protected static function table(): string {
		return table( static::table_name() );
	}

	protected static function db(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	public static function find( int $id ): ?object {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . ' WHERE id = %d',
				$id
			)
		);
		return $row ?: null;
	}

	/**
	 * @return int New row ID, or 0 when the insert failed (insert_id would
	 *             otherwise still hold the previous insert's ID).
	 */
	public static function insert( array $data ): int {
		if ( false === static::db()->insert( static::table(), $data ) ) {
			return 0;
		}
		return (int) static::db()->insert_id;
	}

	/**
	 * Insert a row whose unique key is the guard against a parallel duplicate.
	 *
	 * The losing request's duplicate-key error is expected, so it is not logged
	 * as a database error; 0 tells the caller it lost.
	 *
	 * @param array $data Column => value.
	 * @return int New row ID, or 0 when the insert failed or lost the race.
	 */
	public static function insert_quiet( array $data ): int {
		$errors = static::db()->suppress_errors( true );
		$id     = static::insert( $data );
		static::db()->suppress_errors( $errors );
		return $id;
	}

	/**
	 * Fingerprint of the fields an edit form writes, as the form loaded them.
	 *
	 * The form sends it back and the save is refused when the row no longer
	 * matches, so a stale tab cannot silently overwrite a newer save. Used by the
	 * wp-admin space/category forms and the REST post/reply edits. Not
	 * updated_at: spaces bump it on every new topic and member, which would
	 * refuse saves on any active space, and categories have no such column.
	 *
	 * @param object   $row    Row as stored.
	 * @param string[] $fields Columns the form writes.
	 * @return string
	 */
	public static function edit_token( object $row, array $fields ): string {
		$values = array();
		foreach ( $fields as $field ) {
			$values[ $field ] = $row->$field ?? null;
		}
		return md5( (string) wp_json_encode( $values ) );
	}

	/**
	 * Message for a save refused by edit_token(), naming the owner's noun.
	 *
	 * @param string $noun Label key (space, category, topic, reply).
	 * @return string
	 */
	public static function edit_conflict_message( string $noun ): string {
		/* translators: %s: the owner-configured noun, lowercase (e.g. "space", "category"). */
		return sprintf( __( 'This %s was changed by someone else. Reload to see their changes.', 'jetonomy' ), \Jetonomy\jetonomy_label( $noun, false, true ) );
	}

	/**
	 * Enforce the editor-content pipeline on a write payload.
	 *
	 * Post/Reply create+update call this so EVERY writer - REST, wp-admin
	 * AJAX, CLI journeys, Abilities, the importers, Pro reply-by-email -
	 * shares one normalize+kses choke point instead of each remembering both
	 * halves. Also derives the FULLTEXT `content_plain` copy when the writer did
	 * not supply one, so a forgetful writer cannot create content that search
	 * cannot find.
	 *
	 * @param array $data Column payload about to be written.
	 * @return array Payload with content sanitized (and content_plain filled).
	 */
	protected static function sanitize_content_fields( array $data ): array {
		if ( array_key_exists( 'content', $data ) && null !== $data['content'] ) {
			$data['content'] = \jetonomy_sanitize_editor_content( (string) $data['content'] );
			if ( ! array_key_exists( 'content_plain', $data ) ) {
				$data['content_plain'] = \jetonomy_content_to_plain( $data['content'] );
			}
		}
		return $data;
	}

	/**
	 * Update a row by primary key.
	 *
	 * CAUTION — this returns true when ZERO rows changed.
	 * $wpdb->update() returns the affected-row count, or false on error, so
	 * `false !== 0` is true and a write that matched nothing reports success.
	 * That is the right default here: re-saving a row with identical values is
	 * not a failure, and most callers only care that no DB error occurred.
	 *
	 * It is the WRONG contract whenever "did I win this race?" matters. If two
	 * actors can act on the same row and the loser must find out, do NOT rely
	 * on this method's return — issue a conditional write that includes the
	 * expected current state in the WHERE and inspect the row count yourself.
	 * Flag::resolve() is the worked example (moderation attribution, 1.9.4).
	 *
	 * @param int   $id   Primary key.
	 * @param array $data Column => value pairs.
	 * @return bool False only on a database error.
	 */
	public static function update( int $id, array $data ): bool|\WP_Error {
		return false !== static::db()->update( static::table(), $data, array( 'id' => $id ) );
	}

	public static function delete( int $id ): bool|\WP_Error {
		return false !== static::db()->delete( static::table(), array( 'id' => $id ) );
	}

	public static function count( array $where = array() ): int {
		$sql = 'SELECT COUNT(*) FROM ' . static::table();
		if ( ! empty( $where ) ) {
			$clauses = array();
			$values  = array();
			foreach ( $where as $col => $val ) {
				$col       = preg_replace( '/\W/', '', (string) $col ); // Identifier chars only: a column name is never a placeholder.
				$clauses[] = "`{$col}` = %s";
				$values[]  = $val;
			}
			$sql .= ' WHERE ' . implode( ' AND ', $clauses );
			$sql  = static::db()->prepare( $sql, ...$values );
		}
		return (int) static::db()->get_var( $sql );
	}

	/**
	 * Rows whose id is not in $ids (one COUNT on the primary key).
	 *
	 * @since 2.1.0
	 *
	 * @param int[] $ids Ids to leave out.
	 */
	public static function count_excluding( array $ids ): int {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return static::count();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and a placeholder list.
		return (int) static::db()->get_var( static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . ' WHERE id NOT IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids ) );
	}
}
