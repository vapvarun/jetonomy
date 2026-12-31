<?php
/**
 * Pending account deletions on the core Users screen: a "Deletion pending" view (core's paging, search and
 * sorting), the date each account is deleted, and Cancel deletion. Cancel calls the same service as the app and
 * the member's Edit Profile page.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Admin;

use Jetonomy\Privacy;

defined( 'ABSPATH' ) || exit;

final class Account_Deletions {

	/** Query arg of the Users screen view. */
	private const VIEW = 'jetonomy_deleting';

	/** admin-post action and nonce action prefix. */
	private const ACTION = 'jetonomy_cancel_deletion';

	public function __construct() {
		add_filter( 'views_users', array( $this, 'add_view' ) );
		add_filter( 'users_list_table_query_args', array( $this, 'filter_view' ) );
		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_column' ), 10, 3 );
		add_filter( 'user_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'cancel' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_filter( 'removable_query_args', array( $this, 'removable_args' ) );
	}

	/**
	 * Core drops the notice's query arg from the address bar, so a reload or a shared link does not repeat it.
	 *
	 * @param string[] $args Core's list.
	 * @return string[]
	 */
	public function removable_args( $args ) {
		$args[] = 'jetonomy_cancelled';
		return $args;
	}

	private static function in_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only list filter.
		return ! empty( $_GET[ self::VIEW ] );
	}

	/**
	 * @param array<string,string> $views Core's views.
	 * @return array<string,string>
	 */
	public function add_view( $views ) {
		$count = Privacy::paused_count();
		if ( ! $count && ! self::in_view() ) {
			return $views;
		}
		$views[ self::VIEW ] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( self::VIEW, 1, admin_url( 'users.php' ) ) ),
			self::in_view() ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Deletion pending', 'jetonomy' ),
			esc_html( number_format_i18n( $count ) )
		);
		return $views;
	}

	/**
	 * Narrow the Users list to paused members, soonest deletion first unless the admin sorted by a column. Only the
	 * table's own query: another plugin's counts on the same screen are not ours to change.
	 *
	 * @param array<string,mixed> $args The Users table's query args.
	 * @return array<string,mixed>
	 */
	public function filter_view( $args ) {
		if ( ! self::in_view() || is_network_admin() ) {
			return $args;
		}
		$args['meta_key']     = Privacy::pause_meta_key(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed key, few rows.
		$args['meta_compare'] = 'EXISTS';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sort arg.
		if ( empty( $_GET['orderby'] ) ) {
			$args['orderby'] = 'meta_value_num';
			$args['order']   = 'ASC';
		}
		return $args;
	}

	/**
	 * @param array<string,string> $columns Users screen columns.
	 * @return array<string,string>
	 */
	public function add_column( $columns ) {
		if ( self::in_view() ) {
			$columns[ self::VIEW ] = __( 'Deleted on', 'jetonomy' );
		}
		return $columns;
	}

	/**
	 * @param string $output  Cell so far.
	 * @param string $column  Column id.
	 * @param int    $user_id Row's user.
	 */
	public function render_column( $output, $column, $user_id ) {
		if ( self::VIEW !== $column ) {
			return $output;
		}
		$after = Privacy::delete_after( (int) $user_id );
		return $after ? esc_html( \Jetonomy\date_label( gmdate( 'Y-m-d H:i:s', $after ) ) ) : '';
	}

	/**
	 * @param array<string,string> $actions Row actions.
	 * @param \WP_User             $user    Row's user.
	 * @return array<string,string>
	 */
	public function row_action( $actions, $user ) {
		// The pause date is user meta the Users screen already loaded: no query per row. A request not yet confirmed
		// by email is withdrawn from Tools > Erase Personal Data.
		$after = Privacy::delete_after( (int) $user->ID );
		if ( ! $after || time() >= $after || ! current_user_can( 'edit_user', $user->ID ) ) {
			return $actions;
		}
		$url                     = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'user'   => (int) $user->ID,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . (int) $user->ID
		);
		$actions[ self::ACTION ] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Cancel deletion', 'jetonomy' ) . '</a>';
		return $actions;
	}

	public function cancel(): void {
		$user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		check_admin_referer( self::ACTION . '_' . $user_id );
		if ( ! $user_id || ! current_user_can( 'edit_user', $user_id ) ) {
			wp_die( esc_html__( 'You are not allowed to change this account.', 'jetonomy' ), 403 );
		}
		$result = Privacy::cancel_account_deletion( $user_id );
		$back   = wp_get_referer() ? wp_get_referer() : admin_url( 'users.php' );
		wp_safe_redirect( add_query_arg( 'jetonomy_cancelled', is_wp_error( $result ) ? $result->get_error_code() : 'ok', $back ) );
		exit;
	}

	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a message after our own redirect.
		$code = isset( $_GET['jetonomy_cancelled'] ) ? sanitize_key( wp_unslash( $_GET['jetonomy_cancelled'] ) ) : '';
		if ( '' === $code ) {
			return;
		}
		$ok = 'ok' === $code;
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			$ok ? 'success' : 'error',
			esc_html( $ok ? __( 'Deletion cancelled. The account is active again.', 'jetonomy' ) : __( 'This deletion can no longer be cancelled.', 'jetonomy' ) )
		);
	}
}
