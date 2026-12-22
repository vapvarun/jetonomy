<?php
/**
 * Sub-categories as cards (Settings > Appearance > Subcategory layout: Cards). Since 2.2.2.
 *
 * Args (extracted to locals by Template_Loader::partial()):
 * - $children      object[] Visible sub-categories, already ordered.
 * - $spaces_by_cat array    Space::top_by_category()['spaces'] map (capped preview rows).
 * - $counts        array    Space::top_by_category()['counts'] map (true viewer counts).
 * - $accent        string   The parent category's colour, behind a card that has no cover.
 * - $parent_icon   string   The parent category's icon, for a sub-category without its own.
 * - $heading_level int      Level of each card title (default 3, under an h2); the panel title is one below it.
 *
 * Each card's arrow opens that sub-category's spaces right under the card's row, one at a time (the same openSub toggle
 * as the chips). Each panel follows its card in the list and spans the row; `grid-auto-flow: dense` keeps the other
 * cards of the row beside it, at 3, 2 or 1 columns alike. Counts and panels come from the same visible-space map, so a
 * hidden space is never disclosed and no card runs a query. A sub-category with no space this viewer can see is left
 * out: an empty card only leads to an empty list.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

$jt_counts   = $counts ?? array();
$jt_children = array_values( array_filter( $children ?? array(), static fn( $c ) => (int) ( $jt_counts[ (int) $c->id ] ?? 0 ) > 0 ) );
if ( empty( $jt_children ) ) {
	return;
}
$jt_spaces_by_cat = $spaces_by_cat ?? array();
$jt_accent        = (string) sanitize_hex_color( (string) ( $accent ?? '' ) );
$jt_parent_icon   = (string) ( $parent_icon ?? '' );
$jt_level         = min( 4, max( 2, (int) ( $heading_level ?? 3 ) ) );
/* translators: %s: singular category label, lowercase (e.g. category). */
$jt_sub_label = sprintf( __( 'Sub%s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) );
?>
<ul class="jt-subcat-grid" role="list" data-wp-interactive="jetonomy" data-wp-context='{"openSub":0}'<?php echo '' !== $jt_accent ? ' style="--jt-card-fallback-bg:' . esc_attr( $jt_accent ) . '"' : ''; ?>>
	<?php foreach ( $jt_children as $jt_child ) : ?>
		<?php
		$jt_id    = (int) $jt_child->id;
		$jt_count = (int) ( $jt_counts[ $jt_id ] ?? 0 );
		$jt_cover = (string) ( $jt_child->cover_image ?? '' );
		$jt_url   = \Jetonomy\route_url( 'category', $jt_child->slug );
		$jt_ctx   = (string) wp_json_encode( array( 'subId' => $jt_id ) );
		?>
		<li class="jt-card jt-subcat-card" data-wp-context="<?php echo esc_attr( $jt_ctx ); ?>" data-wp-class--is-open="state.isSubOpen">
			<div class="jt-subcat-card-cover<?php echo '' === $jt_cover ? ' jt-card-fallback' : ''; ?>" aria-hidden="true">
				<?php if ( '' !== $jt_cover ) : ?>
					<img src="<?php echo esc_url( $jt_cover ); ?>" alt="" width="600" height="200" loading="lazy" decoding="async">
				<?php else : ?>
					<?php jetonomy_render_space_icon( (string) ( $jt_child->icon ?: $jt_parent_icon ?: 'folder' ), 28, 'jt-card-fallback-icon' ); ?>
				<?php endif; ?>
			</div>
			<span class="jt-card-label"><?php echo esc_html( $jt_sub_label ); ?></span>
			<div class="jt-subcat-card-body">
				<?php printf( '<h%d class="jt-subcat-card-title" dir="auto">', (int) $jt_level ); ?><?php echo esc_html( $jt_child->name ); ?><?php printf( '</h%d>', (int) $jt_level ); ?>
				<p class="jt-subcat-card-count"><?php echo esc_html( \Jetonomy\count_label( $jt_count, 'space' ) ); ?></p>
			</div>
			<div class="jt-subcat-card-foot">
				<a class="jt-subcat-card-more" href="<?php echo esc_url( $jt_url ); ?>">
					<?php esc_html_e( 'Read more', 'jetonomy' ); ?><span class="jt-sr-only">: <?php echo esc_html( $jt_child->name ); ?></span>
				</a>
				<button type="button" class="jt-subcat-card-toggle" aria-expanded="false" aria-controls="jt-subcat-panel-<?php echo (int) $jt_id; ?>"
					data-wp-bind--aria-expanded="state.isSubOpen"
					data-wp-on--click="actions.toggleSub">
					<?php jetonomy_echo_icon( 'chevron-down', 16 ); ?>
					<?php /* translators: 1: plural space label (e.g. spaces), 2: sub-category name. */ ?>
					<span class="jt-sr-only"><?php echo esc_html( sprintf( __( 'Show %1$s in %2$s', 'jetonomy' ), \Jetonomy\space_label( true, true ), $jt_child->name ) ); ?></span>
				</button>
			</div>
		</li>
		<li class="jt-subcat-panel" id="jt-subcat-panel-<?php echo (int) $jt_id; ?>" hidden
			data-wp-context="<?php echo esc_attr( $jt_ctx ); ?>"
			data-wp-bind--hidden="!state.isSubOpen">
			<?php /* translators: 1: compose action (e.g. "Ask a Question") or plural space label (e.g. Spaces), 2: space or sub-category name. */ ?>
			<?php printf( '<h%d class="jt-subcat-panel-title">', (int) $jt_level + 1 ); ?><?php echo esc_html( sprintf( __( '%1$s in %2$s', 'jetonomy' ), \Jetonomy\space_label( true ), $jt_child->name ) ); ?><?php printf( '</h%d>', (int) $jt_level + 1 ); ?>
			<?php
			jetonomy_render_space_grid(
				$jt_spaces_by_cat[ $jt_id ] ?? array(),
				\Jetonomy\base_url(),
				$jt_url,
				array(
					'total'         => $jt_count,
					'cards'         => true,
					'accent'        => $jt_accent,
					'heading_level' => $jt_level + 2,
				)
			);
			?>
		</li>
	<?php endforeach; ?>
</ul>
