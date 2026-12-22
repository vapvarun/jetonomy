<?php
/**
 * Home view.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;
$categories = \Jetonomy\Models\Category::list_top_level();

/*
 * Bound the uncategorized grid. It rendered every uncategorized space with no
 * LIMIT, which on a site that never used categories is the entire directory on
 * one page.
 */
$jt_per_page = (int) apply_filters( 'jetonomy_spaces_per_page', 24 );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.
$jt_uncat_page        = max( 1, (int) ( $_GET['spg'] ?? 1 ) );
$jt_uncat_total       = \Jetonomy\Models\Space::count_uncategorized();
$uncategorized_spaces = \Jetonomy\Models\Space::list_uncategorized( null, $jt_per_page, jetonomy_page_offset( $jt_uncat_page, $jt_per_page ) );
$jt_uncat_has_more    = ( $jt_uncat_page * $jt_per_page ) < $jt_uncat_total;
$base                 = \Jetonomy\base_url();

?>
<?php
$settings        = get_option( 'jetonomy_settings', array() );
$community_title = \Jetonomy\community_title();
?>
<?php if ( is_user_logged_in() ) : ?>
	<h1 class="jt-page-title jt-home-title"><?php echo esc_html( $community_title ); ?></h1>
<?php endif; ?>
<?php
// Newcomer welcome — the home was a wall of space cards with no orientation
// for a first-time visitor (the top expectation-audit finding). Show a short
// value-prop + live community pulse + join CTA to logged-out visitors only;
// members don't need re-introducing. Copy is filterable so owners can set
// their own without touching the template.
if ( ! is_user_logged_in() ) :
	$jt_welcome_heading = (string) apply_filters(
		'jetonomy_home_welcome_heading',
		/* translators: %s: the community name or, in wp-admin, the product name. */
		sprintf( __( 'Welcome to %s', 'jetonomy' ), $community_title )
	);
	// No setting writes a tagline; the subheading is changed through this
	// filter.
	// Offer an account only where WordPress lets visitors register; otherwise
	// the button lands on wp-login.php?registration=disabled.
	$jt_can_register = (bool) get_option( 'users_can_register' );
	$jt_welcome_sub  = (string) apply_filters(
		'jetonomy_home_welcome_subheading',
		$jt_can_register
			/* translators: %s: plural space label. */
			? sprintf( __( 'Ask questions, share what you build, and join the discussion. Create a free account to post, vote, and follow the %s you care about.', 'jetonomy' ), \Jetonomy\space_label( true, true ) )
			/* translators: %s: plural space label. */
			: sprintf( __( 'Ask questions, share what you build, and join the discussion. Log in to post, vote, and follow the %s you care about.', 'jetonomy' ), \Jetonomy\space_label( true, true ) )
	);
	$jt_pulse = jetonomy_community_pulse();
	?>
	<section class="jt-home-welcome" aria-label="<?php esc_attr_e( 'Welcome', 'jetonomy' ); ?>">
		<div class="jt-home-welcome-body">
			<?php // Visitors get one heading - this one is the page's h1 - not the community name above a "Welcome to" card. ?>
			<h1 class="jt-home-welcome-title"><?php echo esc_html( $jt_welcome_heading ); ?></h1>
			<p class="jt-home-welcome-sub"><?php echo esc_html( $jt_welcome_sub ); ?></p>
			<div class="jt-home-welcome-pulse">
				<span class="jt-pulse-stat"><?php echo wp_kses( sprintf( esc_html( \Jetonomy\count_label_format( (int) $jt_pulse['members'], 'member' ) ), '<strong>' . esc_html( number_format_i18n( (int) $jt_pulse['members'] ) ) . '</strong>' ), array( 'strong' => array() ) ); ?></span>
				<span class="jt-pulse-stat"><?php echo wp_kses( sprintf( esc_html( \Jetonomy\count_label_format( (int) $jt_pulse['posts'], 'topic' ) ), '<strong>' . esc_html( number_format_i18n( (int) $jt_pulse['posts'] ) ) . '</strong>' ), array( 'strong' => array() ) ); ?></span>
				<?php if ( $jt_pulse['posts_week'] > 0 ) : ?>
					<span class="jt-pulse-stat jt-pulse-stat--live"><strong><?php echo esc_html( number_format_i18n( $jt_pulse['posts_week'] ) ); ?></strong> <?php esc_html_e( 'this week', 'jetonomy' ); ?></span>
				<?php endif; ?>
			</div>
		</div>
		<div class="jt-home-welcome-actions">
			<?php if ( $jt_can_register ) : ?>
				<a class="jt-btn jt-btn-fill" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create free account', 'jetonomy' ); ?></a>
			<?php endif; ?>
			<a class="jt-btn <?php echo $jt_can_register ? 'jt-btn-ghost' : 'jt-btn-fill'; ?>" href="<?php echo esc_url( wp_login_url( \Jetonomy\base_url() . '/' ) ); ?>" data-jt-login><?php esc_html_e( 'Log in', 'jetonomy' ); ?></a>
		</div>
	</section>
<?php else : ?>
	<?php
	/*
	 * Members get orientation too, just a much lighter kind.
	 *
	 * The logged-out block above exists because the home was a wall of space
	 * cards with no orientation for a newcomer. Members had the same problem
	 * for a different reason: posting is the primary member action and there
	 * is no way to start one from here - 167 links on this page and not one
	 * of them opens a composer. Nothing said why, so the page read as a dead
	 * end rather than as a directory.
	 *
	 * Deliberately NOT a compose button. A global "New topic" has to answer
	 * "into which space?", and a picker on the primary landing page is a
	 * bigger change than the problem warrants. Naming
	 * where posting happens turns the dead end into a signpost, which is the
	 * whole gap.
	 */
	$jt_member_hint = (string) apply_filters(
		'jetonomy_home_member_hint',
		sprintf(
			/* translators: 1: singular space label, 2: plural space label, 3: plural topic label, 4: plural member label. */
			__( 'Open any %1$s to read or start a discussion - %3$s live inside %2$s, each with its own %4$s and rules.', 'jetonomy' ),
			\Jetonomy\space_label( false, true ),
			\Jetonomy\space_label( true, true ),
			\Jetonomy\jetonomy_label( 'topic', true, true ),
			\Jetonomy\jetonomy_label( 'member', true, true )
		)
	);
	if ( '' !== $jt_member_hint ) :
		?>
		<p class="jt-home-member-hint"><?php echo esc_html( $jt_member_hint ); ?></p>
		<?php
	endif;
	?>
<?php endif; ?>
<div class="jt-two-col">
		<main>
			<?php if ( empty( $categories ) && empty( $uncategorized_spaces ) ) : ?>
				<?php
				\Jetonomy\Template_Loader::partial(
					'empty-state',
					array(
						'icon'    => 'empty-posts',
						'message' => sprintf( /* translators: %s: plural category label. */ __( 'No %s yet. Check back soon!', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ),
					)
				);
				?>
			<?php else : ?>
				<?php
				// First N spaces + true count per category (bounded rows, tree-cached),
				// instead of every visible space or one query per category.
				$jt_tree          = \Jetonomy\Models\Space::top_by_category( \Jetonomy\Models\Space::preview_limit() );
				$jt_spaces_by_cat = $jt_tree['spaces'];
				$jt_children      = \Jetonomy\Models\Category::children_by_parent();
				$jt_cards         = 'cards' === \Jetonomy\subcategory_layout();
				?>
				<?php
				// One IN-query for every category's follow state, so the buttons below cost nothing each.
				if ( get_current_user_id() ) {
					\Jetonomy\Models\Subscription::warm_viewer_subscriptions( get_current_user_id(), 'category', array_map( static fn( $c ) => (int) $c->id, $categories ) );
				}
				?>
				<?php foreach ( $categories as $category ) : ?>
					<?php
					$spaces    = $jt_spaces_by_cat[ (int) $category->id ] ?? array();
					$jt_accent = sanitize_hex_color( (string) ( $category->color ?? '' ) );
					?>
					<section class="jt-cat-section<?php echo $jt_accent ? ' jt-cat-section--accent' : ''; ?>"<?php echo $jt_accent ? ' style="--jt-cat-accent:' . esc_attr( $jt_accent ) . '"' : ''; ?>>
						<div class="jt-cat-row">
							<?php if ( ! empty( $category->icon ) ) : ?>
								<?php jetonomy_render_space_icon( (string) $category->icon, 20, 'jt-cat-emoji' ); ?>
							<?php endif; ?>
							<?php
							// Suppress a redundant heading when a category is named the
							// same as the page title (e.g. a "Community" category under
							// the "Community" home title). The section still lists its
							// spaces; only the duplicate label is hidden.
							if ( 0 !== strcasecmp( trim( (string) $category->name ), trim( (string) $community_title ) ) ) :
								?>
								<h2 class="jt-cat-name">
									<a href="<?php echo esc_url( \Jetonomy\route_url( 'category', $category->slug ) ); ?>"><?php echo esc_html( $category->name ); ?></a>
								</h2>
							<?php endif; ?>
							<?php \Jetonomy\Template_Loader::partial( 'category-follow-button', array( 'category' => $category ) ); ?>
							<?php if ( ! empty( $category->description ) ) : ?>
								<?php // No hardcoded dash prefix: it dangled as a heading fragment when the duplicate category name above is suppressed (self-audit 2026-07-30), and customer copy carries no em-dashes. Separation comes from the header gap. ?>
								<span class="jt-cat-desc"><?php echo esc_html( $category->description ); ?></span>
							<?php endif; ?>
						</div>
						<?php if ( $jt_cards ) : ?>
							<?php
							// Cards (2.2.2): the category's own spaces first, then its sub-categories; an empty group is left out.
							$jt_kids     = $jt_children[ (int) $category->id ] ?? array();
							$jt_has_kids = (bool) array_filter( $jt_kids, static fn( $c ) => (int) ( $jt_tree['counts'][ (int) $c->id ] ?? 0 ) > 0 );
							if ( ! empty( $spaces ) || ! $jt_has_kids ) {
								jetonomy_render_space_grid(
									$spaces,
									$base,
									\Jetonomy\route_url( 'category', $category->slug ),
									array(
										'total'  => $jt_tree['counts'][ (int) $category->id ] ?? 0,
										'cards'  => true,
										'accent' => (string) $jt_accent,
									)
								);
							}
							\Jetonomy\Template_Loader::partial(
								'category-cards',
								array(
									'children'      => $jt_kids,
									'spaces_by_cat' => $jt_spaces_by_cat,
									'counts'        => $jt_tree['counts'],
									'accent'        => (string) $jt_accent,
									'parent_icon'   => (string) ( $category->icon ?? '' ),
								)
							);
							?>
						<?php else : ?>
							<?php
							\Jetonomy\Template_Loader::partial(
								'category-chips',
								array(
									'children'      => $jt_children[ (int) $category->id ] ?? array(),
									'spaces_by_cat' => $jt_spaces_by_cat,
									'counts'        => $jt_tree['counts'],
								)
							);
							?>
							<?php if ( ! empty( $spaces ) || empty( $jt_children[ (int) $category->id ] ) ) : ?>
								<?php jetonomy_render_space_grid( $spaces, $base, \Jetonomy\route_url( 'category', $category->slug ), array( 'total' => $jt_tree['counts'][ (int) $category->id ] ?? 0 ) ); ?>
							<?php endif; ?>
						<?php endif; ?>
					</section>
				<?php endforeach; ?>

				<?php if ( ! empty( $uncategorized_spaces ) ) : ?>
					<section class="jt-cat-section">
						<div class="jt-cat-row">
							<?php /* translators: %s: the plural space label the site owner configured (e.g. spaces, groups). */ ?>
							<h2 class="jt-cat-name"><?php echo esc_html( sprintf( __( 'Other %s', 'jetonomy' ), \Jetonomy\space_label( true ) ) ); ?></h2>
						</div>
						<?php jetonomy_render_space_grid( $uncategorized_spaces, $base ); ?>
						<?php
						\Jetonomy\Template_Loader::partial(
							'pagination',
							array(
								'has_more'  => $jt_uncat_has_more,
								'param_key' => 'spg',
								'target'    => '.jt-space-grid',
							)
						);
						?>
					</section>
				<?php endif; ?>
			<?php endif; ?>
		</main>

		<?php \Jetonomy\Template_Loader::partial( 'sidebar' ); ?>
	</div>
