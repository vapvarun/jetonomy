<?php
/**
 * wp jetonomy space — space CRUD and configuration via Space_Journey.
 *
 * @package Jetonomy
 */

namespace Jetonomy\CLI\Commands;

use Jetonomy\CLI\Journeys\Space_Journey;
use Jetonomy\CLI\Journeys\Space_Orphan_Journey;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Jetonomy spaces from the terminal.
 *
 * All subcommands delegate to {@see Space_Journey} for the actual work so
 * PHPUnit tests can assert on the same code path the CLI runs.
 */
final class Space_Command extends Base_Command {

	/**
	 * Create a new space in a category.
	 *
	 * ## OPTIONS
	 *
	 * --title=<title>
	 * : Space title.
	 *
	 * --slug=<slug>
	 * : Space slug (must be unique).
	 *
	 * --category=<id>
	 * : Parent category ID.
	 *
	 * [--description=<text>]
	 * : Optional description.
	 *
	 * [--type=<type>]
	 * : Space type. Default: forum.
	 * ---
	 * default: forum
	 * options:
	 *   - forum
	 *   - qa
	 *   - ideas
	 *   - feed
	 * ---
	 *
	 * [--visibility=<vis>]
	 * : Visibility. Default: public.
	 * ---
	 * default: public
	 * options:
	 *   - public
	 *   - private
	 *   - hidden
	 * ---
	 *
	 * [--join-policy=<policy>]
	 * : Join policy. Default: open.
	 * ---
	 * default: open
	 * options:
	 *   - open
	 *   - approval
	 *   - invite
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space create --title="General" --slug=general --category=1
	 *     wp jetonomy space create --title="Q&A" --slug=qa --category=1 --type=qa --visibility=private --join-policy=approval
	 */
	public function create( $args, $assoc ): void {
		$result = ( new Space_Journey() )->create(
			array(
				'title'       => (string) ( $assoc['title'] ?? '' ),
				'slug'        => (string) ( $assoc['slug'] ?? '' ),
				'category_id' => $this->int_arg( $assoc, 'category', 0, 0 ),
				'description' => (string) ( $assoc['description'] ?? '' ),
				'type'        => (string) ( $assoc['type'] ?? 'forum' ),
				'visibility'  => (string) ( $assoc['visibility'] ?? 'public' ),
				'join_policy' => (string) ( $assoc['join-policy'] ?? 'open' ),
			)
		);
		$this->render( $result, $assoc );
	}

	/**
	 * Update mutable fields on a space.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Space ID. Whole number, 1 or more.
	 *
	 * [--title=<title>]
	 * : New title.
	 *
	 * [--description=<text>]
	 * : New description.
	 *
	 * [--type=<type>]
	 * : New type.
	 * ---
	 * options:
	 *   - forum
	 *   - qa
	 *   - ideas
	 *   - feed
	 * ---
	 *
	 * [--visibility=<vis>]
	 * : New visibility.
	 * ---
	 * options:
	 *   - public
	 *   - private
	 *   - hidden
	 * ---
	 *
	 * [--join-policy=<policy>]
	 * : New join policy.
	 * ---
	 * options:
	 *   - open
	 *   - approval
	 *   - invite
	 * ---
	 *
	 * [--status=<status>]
	 * : New status (e.g. active, archived).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space update 5 --title="General Discussion"
	 *     wp jetonomy space update 5 --visibility=private
	 */
	public function update( $args, $assoc ): void {
		$id      = $this->int_arg( $args, 0, 0, 1 );
		$changes = array();
		foreach ( array( 'title', 'description', 'type', 'visibility', 'status' ) as $key ) {
			if ( isset( $assoc[ $key ] ) ) {
				$changes[ $key ] = (string) $assoc[ $key ];
			}
		}
		if ( isset( $assoc['join-policy'] ) ) {
			$changes['join_policy'] = (string) $assoc['join-policy'];
		}
		$result = ( new Space_Journey() )->update( $id, $changes );
		$this->render( $result, $assoc );
	}

	/**
	 * Delete a space by ID.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Space ID. Whole number, 1 or more.
	 *
	 * [--mode=<mode>]
	 * : What to do with the space. `transfer` hands it to its successor and
	 * archives it, keeping every topic and reply. `purge` permanently destroys
	 * the space and all of its content.
	 * ---
	 * default: transfer
	 * options:
	 *   - transfer
	 *   - purge
	 * ---
	 *
	 * [--yes]
	 * : Skip the confirmation prompt for --mode=purge.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     # Transfer and archive (default - nothing is destroyed).
	 *     wp jetonomy space delete 5
	 *
	 *     # Permanently destroy the space and everything in it.
	 *     wp jetonomy space delete 5 --mode=purge
	 */
	public function delete( $args, $assoc ): void {
		$id   = $this->int_arg( $args, 0, 0, 1 );
		$mode = (string) ( $assoc['mode'] ?? 'transfer' );

		// Destroying other members' content deserves a prompt, and --yes is the
		// documented way to mean it from a script.
		if ( 'purge' === $mode ) {
			\WP_CLI::confirm(
				sprintf( 'Permanently delete space %d and every topic, reply and member association in it?', $id ),
				array( 'yes' => $this->bool_arg( $assoc, 'yes' ) ) // WP-CLI reads --yes=false as yes.
			);
		}

		$result = ( new Space_Journey() )->delete( $id, $mode );
		$this->render( $result, $assoc );
	}

	/**
	 * Fetch a space by ID.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Space ID. Whole number, 1 or more.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space get 5
	 *     wp jetonomy space get 5 --format=json
	 */
	public function get( $args, $assoc ): void {
		$id     = $this->int_arg( $args, 0, 0, 1 );
		$result = ( new Space_Journey() )->get( $id );
		$this->render( $result, $assoc );
	}

	/**
	 * Change the join policy for a space.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Space ID. Whole number, 1 or more.
	 *
	 * --policy=<policy>
	 * : New join policy.
	 * ---
	 * options:
	 *   - open
	 *   - approval
	 *   - invite
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space set-join-policy 5 --policy=approval
	 *
	 * @subcommand set-join-policy
	 */
	public function set_join_policy( $args, $assoc ): void {
		$id     = $this->int_arg( $args, 0, 0, 1 );
		$policy = (string) ( $assoc['policy'] ?? '' );
		$result = ( new Space_Journey() )->set_join_policy( $id, $policy );
		$this->render( $result, $assoc );
	}

	/**
	 * Change the visibility for a space.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Space ID. Whole number, 1 or more.
	 *
	 * --visibility=<vis>
	 * : New visibility.
	 * ---
	 * options:
	 *   - public
	 *   - private
	 *   - hidden
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space set-visibility 5 --visibility=private
	 *
	 * @subcommand set-visibility
	 */
	public function set_visibility( $args, $assoc ): void {
		$id         = $this->int_arg( $args, 0, 0, 1 );
		$visibility = (string) ( $assoc['visibility'] ?? '' );
		$result     = ( new Space_Journey() )->set_visibility( $id, $visibility );
		$this->render( $result, $assoc );
	}

	/**
	 * List spaces in a category.
	 *
	 * ## OPTIONS
	 *
	 * --category=<id>
	 * : Category ID to list spaces for.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated column names to show.
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space list --category=1
	 *     wp jetonomy space list --category=1 --format=json
	 */
	public function list( $args, $assoc ): void {
		$category_id = $this->int_arg( $assoc, 'category', 0, 0 );
		$result      = ( new Space_Journey() )->list_by_category( $category_id );
		$this->render_list( $result, $assoc );
	}

	/**
	 * Report rows left behind by spaces that were deleted. Read-only.
	 *
	 * Space deletion has never cascaded, so every space ever removed left its
	 * topics, replies, members, join requests and notifications in the database
	 * pointing at an id that no longer resolves. This answers how much.
	 *
	 * Rows with space id 0 are NOT orphans — 0 is the "no space" sentinel.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space scan-orphans
	 *     wp jetonomy space scan-orphans --format=json
	 *
	 * @subcommand scan-orphans
	 */
	public function scan_orphans( $args, $assoc ): void {
		$result = ( new Space_Orphan_Journey() )->scan_orphans();

		if ( ! $result->is_success() ) {
			\WP_CLI::error( $result->first_error() ?? 'Scan failed.' );
			return;
		}

		if ( 'json' === (string) ( $assoc['format'] ?? 'table' ) ) {
			\WP_CLI::log( (string) wp_json_encode( $result->to_array() ) );
			return;
		}

		$columns = (array) ( $result->data['columns'] ?? array() );
		if ( ! $columns ) {
			\WP_CLI::success( 'No orphaned space data. Nothing to remediate.' );
			return;
		}

		\WP_CLI\Utils\format_items(
			(string) ( $assoc['format'] ?? 'table' ),
			$columns,
			'table,column,orphan_rows'
		);
		\WP_CLI::warning(
			sprintf(
				'%d row(s) belonging to %d deleted space(s) are still stored. Run `wp jetonomy space purge-orphans` to remove them.',
				(int) $result->data['orphan_rows'],
				(int) $result->data['orphan_spaces']
			)
		);
	}

	/**
	 * Purge all data belonging to spaces that no longer exist.
	 *
	 * Safe to run repeatedly — a second run finds nothing and does nothing.
	 * Only ever touches rows whose parent space is ALREADY gone; a live space
	 * is never a candidate, so this cannot delete a community's content.
	 *
	 * On multisite this cleans the CURRENT site's tables. Pass --url=<site>
	 * per site to sweep a network (each site keeps its own jt_* tables).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be removed without removing anything.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp jetonomy space purge-orphans --dry-run
	 *     wp jetonomy space purge-orphans
	 *
	 * @subcommand purge-orphans
	 */
	public function purge_orphans( $args, $assoc ): void {
		if ( $this->bool_arg( $assoc, 'dry-run' ) ) {
			$this->scan_orphans( $args, $assoc );
			return;
		}

		$result = ( new Space_Orphan_Journey() )->purge_orphans();
		$this->render( $result, $assoc );
	}
}
