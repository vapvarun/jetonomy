<?php
/**
 * wp jetonomy mod — flag review and user restriction workflow.
 *
 * @package Jetonomy
 */

namespace Jetonomy\CLI\Commands;

use Jetonomy\CLI\Journeys\Moderation_Journey;

defined( 'ABSPATH' ) || exit;

/**
 * Moderator workflow commands from the terminal.
 *
 * All subcommands delegate to {@see Moderation_Journey} for the actual work
 * so PHPUnit tests and CLI invocations run the same code path. Each
 * subcommand is a thin adapter: read args, call the journey, render.
 *
 * Flag name convention: descriptive role-named flags like `--target`,
 * `--issuer`, `--resolver`. `--user` is avoided because WP-CLI reserves it
 * as a global and strips it before the command is dispatched.
 */
final class Mod_Command extends Base_Command {

	/**
	 * List flags by status (defaults to pending).
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Flag status to filter by. Default: pending.
	 * ---
	 * default: pending
	 * options:
	 *   - pending
	 *   - valid
	 *   - dismissed
	 * ---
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
	 *     wp jetonomy mod flags
	 *     wp jetonomy mod flags --status=valid
	 *     wp jetonomy mod flags --status=dismissed --format=json
	 */
	public function flags( $args, $assoc ): void {
		$status = (string) ( $assoc['status'] ?? 'pending' );
		$result = ( new Moderation_Journey() )->list_flags_by_status( $status );
		$this->render_list( $result, $assoc );
	}

	/**
	 * Resolve a pending flag as valid or dismissed.
	 *
	 * ## OPTIONS
	 *
	 * <flag_id>
	 * : Flag row ID to resolve. Whole number, 1 or more.
	 *
	 * --resolver=<user_id>
	 * : User ID of the moderator recording the decision.
	 *
	 * --decision=<decision>
	 * : Resolution decision.
	 * ---
	 * options:
	 *   - valid
	 *   - dismissed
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
	 *     wp jetonomy mod resolve 42 --resolver=1 --decision=valid
	 *     wp jetonomy mod resolve 17 --resolver=1 --decision=dismissed
	 */
	public function resolve( $args, $assoc ): void {
		$flag_id  = $this->int_arg( $args, 0, 0, 1 );
		$resolver = $this->int_arg( $assoc, 'resolver', 0, 0 );
		$decision = (string) ( $assoc['decision'] ?? '' );
		$result   = ( new Moderation_Journey() )->resolve_flag( $flag_id, $resolver, $decision );
		$this->render( $result, $assoc );
	}

	/**
	 * Issue a ban, silence, or IP restriction against a user.
	 *
	 * ## OPTIONS
	 *
	 * --target=<user_id>
	 * : Target user ID to restrict.
	 *
	 * --issuer=<user_id>
	 * : Moderator/admin user ID issuing the restriction.
	 *
	 * [--type=<type>]
	 * : Restriction type. Default: global_ban.
	 * ---
	 * default: global_ban
	 * options:
	 *   - global_ban
	 *   - space_ban
	 *   - silence
	 *   - ip_ban
	 * ---
	 *
	 * [--space=<id>]
	 * : Space ID (required when type=space_ban, refused with any other type). Whole number, 1 or more.
	 *
	 * [--reason=<text>]
	 * : Optional human-readable reason. Not stored for type=ip_ban.
	 *
	 * [--ip=<address>]
	 * : The IPv4 or IPv6 address to block (required when type=ip_ban, refused with any other type).
	 *
	 * [--expires=<datetime>]
	 * : Optional MySQL datetime when the restriction expires. Omit for permanent.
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
	 *     wp jetonomy mod ban --target=5 --issuer=1 --reason="spam"
	 *     wp jetonomy mod ban --target=5 --issuer=1 --type=space_ban --space=3
	 *     wp jetonomy mod ban --target=5 --issuer=1 --type=silence --expires="2026-05-01 00:00:00"
	 *     wp jetonomy mod ban --target=5 --issuer=1 --type=ip_ban --ip=203.0.113.7
	 */
	public function ban( $args, $assoc ): void {
		$flag_error = self::ban_flag_error( $assoc );
		if ( null !== $flag_error ) {
			\WP_CLI::error( $flag_error );
		}

		$target   = $this->int_arg( $assoc, 'target', 0, 0 );
		$issuer   = $this->int_arg( $assoc, 'issuer', 0, 0 );
		$type     = (string) ( $assoc['type'] ?? 'global_ban' );
		$space_id = $this->int_arg( $assoc, 'space', null, 1 ); // Only a space ban takes --space (ban_flag_error()).
		$reason   = isset( $assoc['reason'] ) ? (string) $assoc['reason'] : null;
		// An IP ban stores its address where the reason goes (is_ip_banned() matches it).
		if ( 'ip_ban' === $type ) {
			if ( null !== $reason ) {
				\WP_CLI::warning( 'An IP ban stores only the address; --reason is not saved.' );
			}
			$reason = (string) $assoc['ip'];
		}
		$expires = isset( $assoc['expires'] ) ? (string) $assoc['expires'] : null;
		$result  = ( new Moderation_Journey() )->ban_user( $target, $issuer, $type, $space_id, $reason, $expires );
		$this->render( $result, $assoc );
	}

	/**
	 * Refuse flag combinations `ban` would otherwise silently ignore.
	 *
	 * --type defaults to global_ban, so an --ip passed without --type=ip_ban
	 * used to ban --target site-wide and drop the address.
	 *
	 * @param array<string,mixed> $assoc Associative args.
	 * @return string|null Why the combination is refused, or null when it is valid.
	 */
	public static function ban_flag_error( array $assoc ): ?string {
		$type = (string) ( $assoc['type'] ?? 'global_ban' );

		if ( isset( $assoc['ip'] ) && 'ip_ban' !== $type ) {
			return sprintf( '--ip only applies to --type=ip_ban; with --type=%s it would be ignored and --target restricted instead. Add --type=ip_ban to ban the address.', $type );
		}
		if ( 'ip_ban' === $type && '' === trim( (string) ( $assoc['ip'] ?? '' ) ) ) {
			return '--type=ip_ban needs the address to block: pass --ip=<address>.';
		}
		if ( isset( $assoc['space'] ) && 'space_ban' !== $type ) {
			return sprintf( '--space only applies to --type=space_ban; --type=%s is not limited to one space. Add --type=space_ban to ban from that space only.', $type );
		}

		return null;
	}

	/**
	 * Lift a restriction by its row ID.
	 *
	 * ## OPTIONS
	 *
	 * <restriction_id>
	 * : Restriction row ID. Whole number, 1 or more.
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
	 *     wp jetonomy mod unban 12
	 */
	public function unban( $args, $assoc ): void {
		$id     = $this->int_arg( $args, 0, 0, 1 );
		$result = ( new Moderation_Journey() )->unban( $id );
		$this->render( $result, $assoc );
	}

	/**
	 * Check whether a user is currently banned (global or per-space).
	 *
	 * ## OPTIONS
	 *
	 * --target=<user_id>
	 * : Target user ID to check.
	 *
	 * [--space=<id>]
	 * : Space ID for a scoped check. Omit for a global ban check.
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
	 *     wp jetonomy mod is-banned --target=5
	 *     wp jetonomy mod is-banned --target=5 --space=3
	 */
	public function is_banned( $args, $assoc ): void {
		$target   = $this->int_arg( $assoc, 'target', 0, 0 );
		$space_id = $this->int_arg( $assoc, 'space', null, 0 );
		$result   = ( new Moderation_Journey() )->is_banned( $target, $space_id );
		$this->render( $result, $assoc );
	}
}
