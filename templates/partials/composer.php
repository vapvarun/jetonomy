<?php
/**
 * Reply composer partial.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;
// $post_id   — the post this reply belongs to (required).
// $reply_to  — optional parent reply ID for nested replies.
// $placeholder — optional custom placeholder string.
if ( ! is_user_logged_in() ) {
	$login_url = wp_login_url( isset( $post_url ) ? $post_url : \Jetonomy\current_url() );
	?>
	<div class="jt-editor jt-editor-login">
		<a href="<?php echo esc_url( $login_url ); ?>" class="jt-btn jt-btn-fill" data-jt-login>
			<?php esc_html_e( 'Log in to reply', 'jetonomy' ); /* jt-terms-ok: verb */ ?>
		</a>
	</div>
	<?php
	return;
}

$_post_id     = isset( $post_id ) ? (int) $post_id : 0;
$_reply_to    = isset( $reply_to ) ? (int) $reply_to : 0;
$_placeholder = isset( $placeholder ) ? $placeholder : sprintf( /* translators: %s: singular reply label. */ __( 'Write your %s…', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) );
?>
<?php
$_context = array(
	'postId'     => $_post_id,
	'replyTo'    => $_reply_to,
	'submitting' => false,
	'error'      => '',
	/* translators: %s: singular reply label. */
	'emptyError' => sprintf( __( 'Write your %s before posting.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
);
?>
<div class="jt-editor"
	data-wp-interactive="jetonomy"
	data-wp-context='<?php echo esc_attr( (string) wp_json_encode( $_context ) ); ?>'>
	<div class="jt-editor-bar">
		<button type="button" class="jt-editor-bar-btn" data-cmd="bold" title="<?php esc_attr_e( 'Bold', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Bold', 'jetonomy' ); ?>"><strong>B</strong></button>
		<button type="button" class="jt-editor-bar-btn" data-cmd="italic" title="<?php esc_attr_e( 'Italic', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Italic', 'jetonomy' ); ?>"><em>I</em></button>
		<button type="button" class="jt-editor-bar-btn" data-cmd="code" title="<?php esc_attr_e( 'Code', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Code', 'jetonomy' ); ?>"><code>&lt;/&gt;</code></button>
		<button type="button" class="jt-editor-bar-btn" data-cmd="codeblock" title="<?php esc_attr_e( 'Code block', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Code block', 'jetonomy' ); ?>"><code>{ }</code></button>
		<button type="button" class="jt-editor-bar-btn" data-cmd="link" title="<?php esc_attr_e( 'Link', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Link', 'jetonomy' ); ?>">
			<?php jetonomy_echo_icon( 'link', 14 ); ?>
		</button>
		<button type="button" class="jt-editor-bar-btn" data-cmd="quote" title="<?php esc_attr_e( 'Blockquote', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Blockquote', 'jetonomy' ); ?>">&ldquo;&rdquo;</button>
		<?php if ( \Jetonomy\Permissions\Capabilities::can_upload() ) : ?>
		<button type="button" class="jt-editor-bar-btn" data-cmd="image" title="<?php esc_attr_e( 'Upload Image', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Upload Image', 'jetonomy' ); ?>"><?php jetonomy_echo_icon( 'image', 16 ); ?></button>
		<?php endif; ?>
		<?php // Trigger for composer.js's data-cmd="emoji" picker - the handler shipped without any button firing it. ?>
		<button type="button" class="jt-editor-bar-btn" data-cmd="emoji" title="<?php esc_attr_e( 'Insert emoji', 'jetonomy' ); ?>" aria-label="<?php esc_attr_e( 'Insert emoji', 'jetonomy' ); ?>" aria-haspopup="menu" aria-expanded="false" aria-controls="jt-emoji-picker"><?php jetonomy_echo_icon( 'smile-plus', 16 ); ?></button>
		<?php
		/**
		 * Fires inside the composer toolbar, after the built-in formatting
		 * buttons. Extensions can add tools here (e.g. the Pro AI "Suggest a
		 * reply" button). Receives the target post ID + parent reply ID.
		 *
		 * @param int $post_id  Post the reply belongs to.
		 * @param int $reply_to Parent reply ID (0 for a top-level reply).
		 */
		\Jetonomy\render_action( 'jetonomy_composer_toolbar', $_post_id, $_reply_to );
		?>
	</div>
	<div class="jt-editor-body"
		dir="auto"
		contenteditable="true"
		role="textbox"
		aria-multiline="true"
		data-placeholder="<?php echo esc_attr( $_placeholder ); ?>"
		data-wp-on--input="actions.onEditorInput"
		id="jt-composer-<?php echo (int) $_post_id; ?>"
		aria-label="<?php printf( /* translators: %s: singular reply label. */ esc_attr__( '%s editor', 'jetonomy' ), esc_attr( \Jetonomy\jetonomy_label( 'reply' ) ) ); ?>"></div>
	<p class="jt-form-error jt-editor-error" role="alert" data-wp-bind--hidden="!context.error" data-wp-text="context.error" hidden></p>
	<?php
	// The replies endpoint verifies CAPTCHA for low-trust users; Turnstile
	// needs this container to render and produce its token. Empty string
	// when CAPTCHA is off or the provider is invisible.
	echo \Jetonomy\Captcha\Captcha_Manager::render_widget(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- adapter builds the HTML with esc_attr.
	?>
	<div class="jt-editor-foot">
		<?php
		// Keyboard hint for mouse-and-keyboard users only: CSS (hover: none)
		// hides it on touch devices, which have no Ctrl key. No server-side
		// device check, so a cached page is the same for every visitor. The
		// editor does not convert typed Markdown, so no promise.
		?>
		<span class="jt-editor-hint"><?php esc_html_e( 'Use the toolbar to format · Ctrl+Enter to submit', 'jetonomy' ); ?></span>
		<?php if ( is_user_logged_in() ) : ?>
			<?php // Says who can read it, matching Permission_Engine::can_read_reply(): the author, the topic author, moderators (and site admins). ?>
			<label class="jt-reply-private-toggle">
				<input type="checkbox" data-jt-reply-private>
				<span>
					<?php printf( /* translators: %s: a singular label, lowercase (space, group or reply). */ esc_html__( 'Private %s', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'reply', false, true ) ) ); ?>
					<span class="jt-reply-private-help"><?php printf( /* translators: %s: singular topic label. */ esc_html__( 'Only you, the %s author and moderators can see it.', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'topic', false, true ) ) ); ?></span>
				</span>
			</label>
		<?php endif; ?>
		<div class="jt-flex jt-items-center jt-gap-sm">
			<?php if ( $_reply_to ) : ?>
				<button type="button" class="jt-btn jt-btn-ghost"
					data-wp-on--click="actions.cancelReplyComposer"><?php esc_html_e( 'Cancel', 'jetonomy' ); ?></button>
			<?php endif; ?>
			<button type="button" class="jt-btn jt-btn-fill"
				data-wp-on--click="actions.submitReply"
				data-post-id="<?php echo (int) $_post_id; ?>"
				data-reply-to="<?php echo (int) $_reply_to; ?>"
				data-wp-bind--disabled="context.submitting">
				<?php printf( /* translators: %s: the label of the item (the configured noun); "Post" is the verb. */ esc_html__( 'Post %s', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'reply' ) ) ); ?>
			</button>
		</div>
	</div>
</div>
