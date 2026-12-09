<?php
/**
 * Public handles that never carry a member's email address.
 *
 * @package Jetonomy
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * On an email-as-username site WordPress derives `user_nicename` from the login,
 * so the "public" handle (profile URL, @mention, JSON-LD) is the email in a
 * slug: `jane@example.com` becomes `jane-example-com`.
 *
 * Two halves, one rule ({@see self::leaks_login()}):
 *
 * - NEW accounts: `wp_pre_insert_user_data` swaps the login-derived nicename for
 *   a non-email handle, on insert only and only when the caller did not choose a
 *   nicename itself.
 * - EXISTING accounts: nicename is site-wide (author archives, SEO, other
 *   plugins), so it is NEVER changed on upgrade. `wp jetonomy repair-handles`
 *   is the owner's switch; it walks users in bounded Queue slices.
 *
 * Stored `@jane-example-com` mentions stay as text; nothing rewrites content.
 *
 * @since 2.2.0
 */
final class Handles {

	/** Continuation hook for the repair job. Args: ( int $offset ). */
	public const BATCH_HOOK = 'jetonomy_repair_handles_batch';

	/** Users inspected per slice. */
	private const BATCH = 200;

	/**
	 * Register the insert filter and the repair job listener.
	 */
	public static function register(): void {
		add_filter( 'wp_pre_insert_user_data', array( self::class, 'default_nicename' ), 10, 4 );
		add_action( self::BATCH_HOOK, array( self::class, 'run_batch' ) );
	}

	/**
	 * Whether a nicename is just the login in slug form (core's default), for an email-shaped login.
	 *
	 * Also true for core's uniqueness suffix (`jane-example-com-2`).
	 *
	 * @param string $login    user_login.
	 * @param string $nicename user_nicename.
	 */
	public static function leaks_login( string $login, string $nicename ): bool {
		if ( '' === $nicename || ! is_email( $login ) ) {
			return false;
		}
		$base = mb_substr( sanitize_title( $login ), 0, 50 );
		return $nicename === $base || 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '-\d+$/', $nicename );
	}

	/**
	 * A free, non-email handle: the display name when it is a real name, otherwise `member-xxxxxx`.
	 * A display name equal to the login (core's default) counts as email-shaped and is replaced too.
	 *
	 * @param string $display_name Candidate base.
	 * @param int    $exclude_id   User that may keep the handle it already holds (0 for a new account).
	 */
	public static function generate( string $display_name, int $exclude_id = 0 ): string {
		$base  = '' === $display_name || is_email( $display_name ) ? '' : mb_substr( sanitize_title( $display_name ), 0, 40 );
		$taken = static function ( string $handle ) use ( $exclude_id ): bool {
			$owner = get_user_by( 'slug', $handle );
			return $owner && (int) $owner->ID !== $exclude_id;
		};

		if ( '' === $base ) {
			// Random, not sequential: no per-user lookup loop on a site with many unnamed members.
			do {
				$handle = 'member-' . strtolower( wp_generate_password( 6, false ) );
			} while ( $taken( $handle ) );
		} else {
			$handle = $base;
			$i      = 2;
			while ( $taken( $handle ) ) {
				$handle = $base . '-' . $i;
				++$i;
			}
		}

		/**
		 * Filter the non-email handle given to a member whose nicename would expose their login.
		 *
		 * Return '' to leave WordPress's own nicename untouched. A host (BuddyNext) that owns
		 * handles sets its own value here. The result must be unique; Jetonomy does not re-check it.
		 *
		 * @since 2.2.0
		 *
		 * @param string $handle       Proposed handle, no leading '@'.
		 * @param string $display_name Display name it was derived from.
		 * @param int    $exclude_id   Existing user id, or 0 for a new account.
		 */
		return (string) apply_filters( 'jetonomy_default_handle', $handle, $display_name, $exclude_id );
	}

	/**
	 * `wp_pre_insert_user_data`: a NEW account whose nicename is its email login in slug form gets a non-email handle.
	 *
	 * @param array $data     Data about to be written (user_login, user_nicename, display_name...).
	 * @param bool  $update   True for an update; those are never touched.
	 * @param mixed $user_id  User ID on update, null on insert.
	 * @param array $userdata What the caller passed to wp_insert_user().
	 * @return array
	 */
	public static function default_nicename( $data, $update = false, $user_id = null, $userdata = array() ) {
		if ( $update || ! is_array( $data ) || ! empty( $userdata['user_nicename'] ) ) {
			return $data;
		}
		if ( ! self::leaks_login( (string) ( $data['user_login'] ?? '' ), (string) ( $data['user_nicename'] ?? '' ) ) ) {
			return $data;
		}
		$handle = self::generate( (string) ( $data['display_name'] ?? '' ) );
		if ( '' !== $handle ) {
			$data['user_nicename'] = $handle;
			// Core defaults display_name to the login too: the same email, shown as the member's name.
			if ( (string) ( $data['display_name'] ?? '' ) === (string) $data['user_login'] ) {
				$data['display_name'] = $handle;
			}
		}
		return $data;
	}

	/**
	 * Inspect one slice of email-login users.
	 *
	 * The query is the same before and after a repair (it selects on the login, not the nicename), so the
	 * offset stays valid while rows change. `blog_id => 0` spans the whole network on multisite.
	 *
	 * @param int  $offset Slice start.
	 * @param bool $write  False for a dry run.
	 * @return array{changed:array<int,array{id:int,from:string,to:string}>,checked:int,next:?int}
	 */
	public static function repair_slice( int $offset, bool $write ): array {
		$query = new \WP_User_Query(
			array(
				'blog_id'        => 0,
				'search'         => '*@*',
				'search_columns' => array( 'user_login' ),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'number'         => self::BATCH,
				'offset'         => max( 0, $offset ),
				'fields'         => array( 'ID', 'user_login', 'user_nicename', 'display_name' ),
				'count_total'    => false,
			)
		);

		$users   = $query->get_results();
		$changed = array();
		foreach ( $users as $user ) {
			if ( ! self::leaks_login( (string) $user->user_login, (string) $user->user_nicename ) ) {
				continue;
			}
			$to = self::generate( (string) $user->display_name, (int) $user->ID );
			if ( '' === $to ) {
				continue;
			}
			if ( $write ) {
				$update = array(
					'ID'            => (int) $user->ID,
					'user_nicename' => $to,
				);
				if ( (string) $user->display_name === (string) $user->user_login ) {
					$update['display_name'] = $to; // The login shown as a name leaks the same email.
				}
				$result = wp_update_user( $update );
				if ( is_wp_error( $result ) ) {
					continue;
				}
			}
			$changed[] = array(
				'id'   => (int) $user->ID,
				'from' => (string) $user->user_nicename,
				'to'   => $to,
			);
		}

		return array(
			'changed' => $changed,
			'checked' => count( $users ),
			'next'    => count( $users ) === self::BATCH ? max( 0, $offset ) + self::BATCH : null,
		);
	}

	/**
	 * Queue job: repair one slice, then queue the next.
	 *
	 * @param int $offset Slice start.
	 */
	public static function run_batch( $offset = 0 ): void {
		$slice = self::repair_slice( (int) $offset, true );
		if ( null !== $slice['next'] ) {
			Queue::async( self::BATCH_HOOK, array( $slice['next'] ) );
		}
	}

	/**
	 * Owner-triggered start of the repair (never called on upgrade).
	 *
	 * @return bool Whether a job was queued.
	 */
	public static function start_repair(): bool {
		return Queue::async_once( self::BATCH_HOOK, array( 0 ) );
	}
}
