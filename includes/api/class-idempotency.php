<?php
/**
 * Idempotency key for REST creates: a retry with the same key returns the first result.
 *
 * An app that sends a topic, loses the connection and sends it again must not
 * post it twice. The client sends `client_request_id` (any 8-64 character id,
 * a UUID in practice), or the same value in an `Idempotency-Key` header; the first success is remembered for 24 hours per
 * member and key, and a repeat gets that item back with 200 instead of a
 * second row. A MySQL named lock (DB\Lock::try_run) covers the create window,
 * because wp_cache_add is not a lock on a site without a persistent object
 * cache; a repeat that arrives while the first is still running gets 409
 * `jt_request_in_progress` and retries. No key: the create runs as before.
 * Stored in a transient: no table, column or option (owner, 2026-12-20).
 *
 * Copyable pattern for any plugin's create route: call run() from the route
 * callback with the real create and a replay that rebuilds the response.
 *
 * @package Jetonomy
 */

namespace Jetonomy\API;

use Jetonomy\DB\Lock;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Idempotency {

	/** Request parameter the client sends. */
	public const PARAM = 'client_request_id';

	/** The same key as a header, as the shared app kit's outbox sends it. */
	public const HEADER = 'Idempotency-Key';

	/** Shape of a key, for the param (route arg) and the header (checked here). */
	private const PATTERN = '^[A-Za-z0-9_-]{8,64}$';

	/**
	 * Route argument definition for the key; add it to the create route's args.
	 *
	 * @return array<string, mixed>
	 */
	public static function arg(): array {
		return array(
			'type'        => 'string',
			'required'    => false,
			'pattern'     => self::PATTERN,
			'description' => 'Client-generated id; a repeat with the same id returns the first result instead of creating again.',
		);
	}

	/**
	 * Run a create once per member and key.
	 *
	 * @param string          $scope   What is created and where, e.g. 'reply:42' (a reply to topic 42); keeps keys of
	 *                                 different routes and targets apart, so a reused key never replays another target's item.
	 * @param WP_REST_Request $request The create request.
	 * @param callable        $create  Does the create; returns the route's response (201 with an `id` on success).
	 * @param callable        $replay  Given the stored id, returns the response data, or null when the item is gone.
	 * @return WP_REST_Response|WP_Error|mixed Whatever `$create` returns, the replayed item, or the 409 error.
	 */
	public static function run( string $scope, WP_REST_Request $request, callable $create, callable $replay ) {
		$key = (string) $request->get_param( self::PARAM );
		if ( '' === $key ) {
			$key = trim( (string) $request->get_header( self::HEADER ) );
			// The route args validate the param; the header is checked here against the same shape.
			if ( '' !== $key && 1 !== preg_match( '/' . self::PATTERN . '/', $key ) ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'The Idempotency-Key header must be 8 to 64 letters, digits, - or _.', 'jetonomy' ),
					array( 'status' => 400 )
				);
			}
		}
		$user_id = get_current_user_id();
		if ( '' === $key || ! $user_id ) {
			return $create();
		}

		$hash      = md5( $scope . '|' . $user_id . '|' . $key );
		$transient = 'jt_idem_' . $hash;

		return Lock::try_run(
			'idem_' . $hash,
			static function () use ( $transient, $create, $replay ) {
				$done = (int) get_transient( $transient );
				if ( $done ) {
					$data = $replay( $done );
					if ( null !== $data ) {
						return new WP_REST_Response( $data, 200 );
					}
					// Deleted since: the retry is a new create.
					delete_transient( $transient );
				}

				$result = $create();
				if ( $result instanceof WP_REST_Response && 201 === $result->get_status() ) {
					$data = $result->get_data();
					$id   = is_array( $data ) ? (int) ( $data['id'] ?? 0 ) : 0;
					if ( $id ) {
						set_transient( $transient, $id, DAY_IN_SECONDS );
					}
				}
				return $result;
			},
			static function () {
				return new WP_Error(
					'jt_request_in_progress',
					__( 'This request is still being processed. Try again in a moment.', 'jetonomy' ),
					array( 'status' => 409 )
				);
			}
		);
	}
}
