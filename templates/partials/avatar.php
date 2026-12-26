<?php
/**
 * Avatar partial.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;
$size  = $size ?? 30;
$class = $class ?? 'jt-avatar-sm';
$user  = is_numeric( $user_id ) ? get_userdata( $user_id ) : null;
if ( ! $user ) {
	echo \Jetonomy\get_user_link( 0, $class, (int) $size, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside; the silhouette of an anonymous or deleted author.
	return;
}
$name     = \Jetonomy\user_display_name( $user );
$initials = strtoupper( mb_substr( $name, 0, 2 ) );
// Resolve through Avatar::display_url() (same path as get_user_link()) so a
// member with no real avatar falls back to initials instead of Gravatar's
// generic mystery-person. Returns '' => the initials branch below fires.
$avatar_url = \Jetonomy\Avatar::display_url( (int) $user_id, $size * 2 );
?>
<?php if ( $avatar_url ) : ?>
	<?php
	// The initials fallback ships alongside the <img>, hidden. An <img> whose
	// URL 404s (deleted upload, dead CDN entry) otherwise renders as
	// broken-image alt text with nothing to fall back to - Firefox shows the
	// alt string where Chromium/WebKit collapse it.
	// view.js swaps the pair on the img's error event; no inline JS.
	?>
	<img src="<?php echo esc_url( $avatar_url ); ?>"
		alt="<?php echo esc_attr( $name ); ?>"
		class="jt-avatar <?php echo esc_attr( $class ); ?>"
		width="<?php echo (int) $size; ?>" height="<?php echo (int) $size; ?>"
		loading="lazy">
	<span class="jt-avatar <?php echo esc_attr( $class ); ?> jt-avatar-fallback" hidden><?php echo esc_html( $initials ); ?></span>
<?php else : ?>
	<span class="jt-avatar <?php echo esc_attr( $class ); ?>"><?php echo esc_html( $initials ); ?></span>
<?php endif; ?>
