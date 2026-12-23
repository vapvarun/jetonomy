<?php
/**
 * Admin AJAX handler — content management.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Moderation\Moderation_Service;

class Content_Handler {

	/**
	 * Map a raw target status to the canonical moderation action vocabulary the
	 * Moderation_Service choke-point expects.
	 */
	private const STATUS_TO_ACTION = array(
		'trash'   => 'trash',
		'spam'    => 'spam',
		'publish' => 'approve',
		'pending' => 'hold',
	);

	public function __construct() {
		add_action( 'wp_ajax_jetonomy_update_post', array( $this, 'ajax_update_post' ) );
		add_action( 'wp_ajax_jetonomy_delete_post', array( $this, 'ajax_delete_post' ) );
		add_action( 'wp_ajax_jetonomy_update_reply', array( $this, 'ajax_update_reply' ) );
		add_action( 'wp_ajax_jetonomy_delete_reply', array( $this, 'ajax_delete_reply' ) );
		add_action( 'wp_ajax_jetonomy_bulk_content_action', array( $this, 'ajax_bulk_content_action' ) );
		add_action( 'wp_ajax_jetonomy_delete_content_permanently', array( $this, 'ajax_delete_permanently' ) );
	}

	/**
	 * Permanently delete topics or replies - the Trash screen's
	 * "Delete Permanently" row action and bulk action.
	 *
	 * Through Post::delete() / Reply::delete(), never raw SQL, so a topic
	 * takes its replies and every dependent row with it and author/space
	 * counters stay right. Items already gone (another admin got there
	 * first) are skipped, not reported as failures.
	 */
	public function ajax_delete_permanently(): void {
		check_ajax_referer( 'jetonomy_admin', 'nonce' );
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'jetonomy' ) );
		}

		$type = 'reply' === sanitize_key( wp_unslash( $_POST['type'] ?? 'post' ) ) ? 'reply' : 'post';
		$ids  = array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ?? array() ) ) );
		if ( empty( $ids ) ) {
			wp_send_json_error( __( 'Nothing selected.', 'jetonomy' ) );
		}

		wp_send_json_success( array( 'deleted' => self::delete_permanently( $type, $ids ) ) );
	}

	/**
	 * Delete topics or replies for good. The Content screen and the delete-content-permanently ability both run this.
	 *
	 * @since 2.2.2
	 *
	 * @param string $type    'post' or 'reply'.
	 * @param int[]  $ids     Item ids.
	 * @param bool   $dry_run Count what exists and change nothing.
	 * @return int Items deleted, or on a dry run the items that would be.
	 */
	public static function delete_permanently( string $type, array $ids, bool $dry_run = false ): int {
		$deleted = 0;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			// One lookup per id, at most the 100 one call accepts. A missing id is not counted.
			if ( ! ( 'post' === $type ? Post::find( $id ) : Reply::find( $id ) ) ) {
				continue;
			}
			if ( $dry_run ) {
				++$deleted;
				continue;
			}
			$result = 'post' === $type ? Post::delete( $id ) : Reply::delete( $id );
			if ( true === $result ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	public function ajax_update_post(): void {
		check_ajax_referer( 'jetonomy_admin', 'nonce' );
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'jetonomy' ) );
		}

		$id = absint( $_POST['post_id'] ?? 0 );
		if ( ! $id ) {
			wp_send_json_error( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Invalid %s ID.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ) );
		}

		$data = array();
		if ( isset( $_POST['title'] ) ) {
			$data['title'] = sanitize_text_field( wp_unslash( $_POST['title'] ) );
			$title_error   = Post::title_update_error( $data['title'] );
			if ( $title_error ) {
				wp_send_json_error( $title_error->get_error_message(), 400 );
			}
		}
		if ( isset( $_POST['content'] ) ) {
			$data['content'] = wp_kses_post( wp_unslash( $_POST['content'] ) );
			if ( \jetonomy_content_is_blank( $data['content'] ) ) {
				wp_send_json_error( __( 'The content cannot be empty.', 'jetonomy' ), 400 );
			}
			$data['content_plain'] = \jetonomy_content_to_plain( $data['content'] );
		}
		if ( isset( $_POST['status'] ) ) {
			$data['status'] = sanitize_text_field( wp_unslash( $_POST['status'] ) );
		}

		if ( empty( $data ) ) {
			wp_send_json_error( __( 'Nothing to update.', 'jetonomy' ) );
		}

		$data['edited_at'] = current_time( 'mysql', true );
		$data['edited_by'] = get_current_user_id();

		// Post::update() announces the edit (jetonomy_post_updated) for every writer, wp-admin included.
		$written = Post::update( $id, $data );
		if ( is_wp_error( $written ) ) {
			wp_send_json_error( $written->get_error_message(), 400 );
		}
		wp_send_json_success( array( 'message' => sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( '%s updated.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ) ) );
	}

	public function ajax_delete_post(): void {
		check_ajax_referer( 'jetonomy_admin', 'nonce' );
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'jetonomy' ) );
		}

		$id     = absint( $_POST['post_id'] ?? 0 );
		$status = sanitize_text_field( wp_unslash( $_POST['status'] ?? 'trash' ) );
		if ( ! $id ) {
			wp_send_json_error( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'Invalid %s ID.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ) );
		}

		// Route through the moderation choke-point so the status write, pending
		// flag resolution, reputation, and the canonical jetonomy_content_moderated
		// action all happen — identical to the REST and abilities paths. The admin
		// capability + nonce above is the authorization, so use the trusted system
		// entry with this admin recorded as the actor.
		$action = self::STATUS_TO_ACTION[ $status ] ?? 'trash';
		$result = Moderation_Service::system_set_object_status( 'post', $id, $action, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success();
	}

	public function ajax_update_reply(): void {
		check_ajax_referer( 'jetonomy_admin', 'nonce' );
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'jetonomy' ) );
		}

		$id = absint( $_POST['reply_id'] ?? 0 );
		if ( ! $id ) {
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			wp_send_json_error( sprintf( __( 'Invalid %s ID.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ) );
		}

		$data = array();
		if ( isset( $_POST['content'] ) ) {
			$data['content'] = wp_kses_post( wp_unslash( $_POST['content'] ) );
			if ( \jetonomy_content_is_blank( $data['content'] ) ) {
				wp_send_json_error( __( 'The content cannot be empty.', 'jetonomy' ), 400 );
			}
			$data['content_plain'] = \jetonomy_content_to_plain( $data['content'] );
		}
		if ( isset( $_POST['status'] ) ) {
			$data['status'] = sanitize_text_field( wp_unslash( $_POST['status'] ) );
		}

		if ( empty( $data ) ) {
			wp_send_json_error( __( 'Nothing to update.', 'jetonomy' ) );
		}

		$data['edited_at'] = current_time( 'mysql', true );
		$data['edited_by'] = get_current_user_id();

		// Reply::update() announces the edit (jetonomy_reply_updated) for every writer, wp-admin included.
		$written = Reply::update( $id, $data );
		if ( is_wp_error( $written ) ) {
			wp_send_json_error( $written->get_error_message(), 400 );
		}
		wp_send_json_success(
			array(
				/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
				'message' => sprintf( __( '%s updated.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
				// The row preview, built the way views/replies.php builds it.
				'preview' => wp_trim_words( wp_strip_all_tags( (string) Reply::find( $id )->content ), 40 ),
			)
		);
	}

	public function ajax_delete_reply(): void {
		check_ajax_referer( 'jetonomy_admin', 'nonce' );
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'jetonomy' ) );
		}

		$id     = absint( $_POST['reply_id'] ?? 0 );
		$status = sanitize_text_field( wp_unslash( $_POST['status'] ?? 'trash' ) );
		if ( ! $id ) {
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			wp_send_json_error( sprintf( __( 'Invalid %s ID.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ) );
		}

		// Route through the moderation choke-point (flag resolution + canonical
		// action), authorized by the admin cap + nonce above.
		$action = self::STATUS_TO_ACTION[ $status ] ?? 'trash';
		$result = Moderation_Service::system_set_object_status( 'reply', $id, $action, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success();
	}

	public function ajax_bulk_content_action(): void {
		check_ajax_referer( 'jetonomy_admin', 'nonce' );
		if ( ! current_user_can( 'jetonomy_manage_settings' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'jetonomy' ) );
		}

		$action = sanitize_text_field( wp_unslash( $_POST['bulk_action'] ?? '' ) );
		$ids    = array_map( 'absint', wp_unslash( $_POST['ids'] ?? array() ) );
		$type   = sanitize_text_field( wp_unslash( $_POST['type'] ?? 'post' ) );

		if ( empty( $ids ) || ! in_array( $action, array( 'trash', 'spam', 'publish' ), true ) ) {
			wp_send_json_error( __( 'Invalid bulk action.', 'jetonomy' ) );
		}

		// Each item goes through the moderation choke-point so bulk actions resolve
		// pending flags and fire the canonical action just like single-item ones.
		// $action is validated against the STATUS_TO_ACTION keys above, so the
		// lookup always resolves.
		wp_send_json_success( array( 'updated' => self::set_status( 'post' === $type ? 'post' : 'reply', $ids, $action ) ) );
	}

	/**
	 * Move topics or replies to trash, spam or published, through the moderation choke-point, so pending flags
	 * resolve and the canonical action fires as for one item. The Content screen and the bulk-content-action
	 * ability both run this.
	 *
	 * @since 2.2.2
	 *
	 * @param string $obj_type 'post' or 'reply'.
	 * @param int[]  $ids      Item ids.
	 * @param string $action   'trash', 'spam' or 'publish'.
	 * @param bool   $dry_run  Count what exists and change nothing.
	 * @return int Items changed, or on a dry run the items that would be.
	 */
	public static function set_status( string $obj_type, array $ids, string $action, bool $dry_run = false ): int {
		$mod_action = self::STATUS_TO_ACTION[ $action ] ?? null;
		if ( null === $mod_action ) {
			return 0;
		}
		$actor_id = get_current_user_id();
		$updated  = 0;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $dry_run ) {
				$updated += ( 'post' === $obj_type ? Post::find( $id ) : Reply::find( $id ) ) ? 1 : 0;
				continue;
			}
			$result = Moderation_Service::system_set_object_status( $obj_type, $id, $mod_action, $actor_id );
			if ( ! is_wp_error( $result ) ) {
				++$updated;
			}
		}
		return $updated;
	}
}
