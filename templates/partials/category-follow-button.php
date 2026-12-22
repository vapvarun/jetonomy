<?php
/**
 * Follow / Following button for one category.
 *
 * Following a category notifies the member of new topics in every space inside it,
 * including spaces added later. It is one subscription row; the spaces are derived.
 *
 * Args (extracted to locals by Template_Loader::partial()):
 * - $category object Category row (id, name).
 *
 * Renders nothing for guests. State comes from Subscription::is_subscribed(), which is
 * memoised, so a page of categories warms it once with warm_viewer_subscriptions().
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

if ( ! is_user_logged_in() || empty( $category->id ) ) {
	return;
}

$jt_cat_following = \Jetonomy\Models\Subscription::is_subscribed( get_current_user_id(), 'category', (int) $category->id );
/* translators: %s: the name of the space or category being followed. */
$jt_label_off = sprintf( __( 'Follow %s', 'jetonomy' ), (string) $category->name );
/* translators: %s: the name of what is followed: a space or category name, or the space label. */
$jt_label_on = sprintf( __( 'Following %s', 'jetonomy' ), (string) $category->name );
?>
<button type="button" class="jt-btn jt-btn-sm jt-follow-category-btn <?php echo esc_attr( $jt_cat_following ? 'jt-btn-fill jt-following' : 'jt-btn-ghost' ); ?>"
	data-wp-interactive="jetonomy"
	data-wp-on--click="actions.followCategory"
	data-category-id="<?php echo absint( $category->id ); ?>"
	data-following="<?php echo esc_attr( $jt_cat_following ? '1' : '0' ); ?>"
	data-label-on="<?php echo esc_attr( $jt_label_on ); ?>"
	data-label-off="<?php echo esc_attr( $jt_label_off ); ?>"
	aria-label="<?php echo esc_attr( $jt_cat_following ? $jt_label_on : $jt_label_off ); ?>"
	title="<?php esc_attr_e( 'Get notified about new activity in everything here', 'jetonomy' ); ?>">
	<?php jetonomy_echo_icon( 'bell', 14 ); ?>
	<span class="jt-follow-label"><?php echo $jt_cat_following ? esc_html__( 'Following', 'jetonomy' ) : esc_html__( 'Follow', 'jetonomy' ); ?></span>
</button>
