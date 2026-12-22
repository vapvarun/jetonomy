<?php
/**
 * Category page banner: cover, a Category or Subcategory label, name, description and Follow. Since 2.2.2.
 *
 * Shown with the Cards layout, and with Compact when the category has a cover (a site that sets none keeps the
 * plain heading it had before).
 *
 * Args (extracted to locals by Template_Loader::partial()):
 * - $category object The category row.
 * - $accent   string Colour behind the icon when there is no cover (the top-level category's colour).
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

$jt_cat = $category ?? null;
if ( ! $jt_cat ) {
	return;
}
$jt_cover  = (string) ( $jt_cat->cover_image ?? '' );
$jt_accent = (string) sanitize_hex_color( (string) ( $accent ?? '' ) );
$jt_is_sub = (int) $jt_cat->parent_id > 0;
/* translators: %s: singular category label, lowercase (e.g. category). */
$jt_label = $jt_is_sub ? sprintf( __( 'Sub%s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) ) : \Jetonomy\jetonomy_label( 'category' );
?>
<header class="jt-card jt-cat-banner"<?php echo '' !== $jt_accent ? ' style="--jt-card-fallback-bg:' . esc_attr( $jt_accent ) . '"' : ''; ?>>
	<div class="jt-cat-banner-cover<?php echo '' === $jt_cover ? ' jt-card-fallback' : ''; ?>" aria-hidden="true">
		<?php if ( '' !== $jt_cover ) : ?>
			<img src="<?php echo esc_url( $jt_cover ); ?>" alt="" width="1200" height="260" decoding="async" fetchpriority="high">
		<?php else : ?>
			<?php jetonomy_render_space_icon( (string) ( $jt_cat->icon ?: 'folder' ), 40, 'jt-card-fallback-icon' ); ?>
		<?php endif; ?>
	</div>
	<div class="jt-cat-banner-body">
		<div class="jt-cat-banner-text">
			<span class="jt-card-label jt-card-label--inline"><?php echo esc_html( $jt_label ); ?></span>
			<h1 class="jt-page-title jt-cat-banner-title" dir="auto"><?php echo esc_html( $jt_cat->name ); ?></h1>
			<?php if ( ! empty( $jt_cat->description ) ) : ?>
				<p class="jt-cat-page-desc" dir="auto"><?php echo esc_html( $jt_cat->description ); ?></p>
			<?php endif; ?>
		</div>
		<?php \Jetonomy\Template_Loader::partial( 'category-follow-button', array( 'category' => $jt_cat ) ); ?>
	</div>
</header>
