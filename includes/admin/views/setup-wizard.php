<?php
/**
 * Admin setup wizard view.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

$base_slug = \Jetonomy\base_slug();
$site_url  = trailingslashit( home_url() );
$nonce     = wp_create_nonce( 'jetonomy_setup' );
$ajax_url  = admin_url( 'admin-ajax.php' );

/**
 * Filter which setup steps the wizard shows, in order. The closing "Done" step is always last.
 *
 * Known ids: `basics` (community URL slug and default type) and `space` (first category and space). A host that
 * already owns one of them (BuddyNext owns the community slug; its own onboarding creates spaces) removes that id; an
 * unknown id is ignored and the order is fixed. A step the host removes is neither shown nor saved, and the settings
 * it would have written stay as they are.
 *
 * @since 2.2.0
 *
 * @param string[] $steps Step ids, default array( 'basics', 'space' ).
 */
$jt_steps      = (array) apply_filters( 'jetonomy_setup_steps', array( 'basics', 'space' ) );
$jt_steps      = array_values( array_intersect( array( 'basics', 'space' ), $jt_steps ) );
$jt_has_basics = in_array( 'basics', $jt_steps, true );
$jt_has_space  = in_array( 'space', $jt_steps, true );
// The step dots show the steps in order, Done last.
$jt_dots = array_merge( $jt_steps, array( 'done' ) );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php /* translators: %s: product name shown in wp-admin (default "Jetonomy"). */ echo esc_html( sprintf( __( '%s Setup', 'jetonomy' ), \Jetonomy\Admin\Admin::brand_name() ) ); ?></title>
<?php
// Standalone page — set screen context and disable admin bar / deprecated hooks.
if ( function_exists( 'set_current_screen' ) ) {
	set_current_screen( 'jetonomy-setup' );
}
show_admin_bar( false );
remove_action( 'wp_head', 'wp_admin_bar_header' );
remove_action( 'wp_print_styles', 'print_emoji_styles' );
remove_action( 'wp_head', 'print_emoji_detection_script', 7 );

wp_enqueue_style(
	'jetonomy-setup-wizard',
	JETONOMY_URL . 'assets/css/setup-wizard.css',
	array(),
	JETONOMY_VERSION
);
wp_enqueue_script(
	'jetonomy-setup-wizard',
	JETONOMY_URL . 'assets/js/setup-wizard.js',
	array( 'wp-i18n' ),
	JETONOMY_VERSION,
	true
);
\Jetonomy\script_translations( 'jetonomy-setup-wizard' );
wp_localize_script(
	'jetonomy-setup-wizard',
	'jetonomySetup',
	array(
		'ajaxUrl' => $ajax_url,
		'nonce'   => $nonce,
		'siteUrl' => $site_url,
		// The one label-dependent string; the rest use wp.i18n in the script.
		'i18n'    => array(
			/* translators: 1: category label, lowercase (e.g. "category"). 2: the singular space label the site owner configured (e.g. space, group). */
			'fillCategoryAndSpace' => esc_html( sprintf( __( 'Please fill in the %1$s and %2$s name.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ), \Jetonomy\space_label( false, true ) ) ),
		),
	)
);

wp_head();
?>
</head>
<body class="jt-setup-body">

<div class="jt-setup-wrap">

	<!-- Header -->
	<div class="jt-setup-header">
		<div class="jt-setup-logo">
			<?php // The Jetonomy members mark, the same glyph as the admin menu icon (Admin::add_menu()). ?>
			<svg viewBox="96 96 320 320" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
				<circle cx="324" cy="206" r="44"/><path d="M268 330a56 60 0 0 1 112 0v2a6 6 0 0 1-6 6H274a6 6 0 0 1-6-6z"/><circle cx="206" cy="220" r="60"/><path d="M124 366a82 86 0 0 1 164 0v4a10 10 0 0 1-10 10H134a10 10 0 0 1-10-10z"/>
			</svg>
		</div>
		<h1 class="jt-setup-title"><?php /* translators: %s: product name shown in wp-admin (default "Jetonomy"). */ echo esc_html( sprintf( __( '%s Setup', 'jetonomy' ), \Jetonomy\Admin\Admin::brand_name() ) ); ?></h1>
		<p class="jt-setup-subtitle"><?php esc_html_e( "Let's get your community ready in a few simple steps.", 'jetonomy' ); ?></p>
	</div>

	<!-- Progress indicator -->
	<div class="jt-setup-progress" id="jt-progress">
		<?php foreach ( $jt_dots as $jt_i => $jt_id ) : ?>
			<?php
			if ( 'basics' === $jt_id ) {
				$jt_label = __( 'Basics', 'jetonomy' );
			} elseif ( 'space' === $jt_id ) {
				/* translators: %s: singular space label. */
				$jt_label = sprintf( __( 'First %s', 'jetonomy' ), \Jetonomy\space_label() );
			} else {
				$jt_label = __( 'Done!', 'jetonomy' );
			}
			?>
			<?php if ( $jt_i > 0 ) : ?>
				<div class="jt-setup-step-connector"></div>
			<?php endif; ?>
			<div class="jt-setup-step-dot<?php echo 0 === $jt_i ? ' jt-setup-step-dot--active' : ''; ?>" data-step="<?php echo esc_attr( (string) ( $jt_i + 1 ) ); ?>">
				<div class="jt-setup-step-dot__circle"><?php echo esc_html( (string) ( $jt_i + 1 ) ); ?></div>
				<div class="jt-setup-step-dot__label"><?php echo esc_html( $jt_label ); ?></div>
			</div>
		<?php endforeach; ?>
	</div>

	<?php if ( $jt_has_basics ) : ?>
	<!-- Step 1: Welcome + Basics -->
	<div class="jt-setup-card jt-step jt-step--active" id="jt-step-1">
		<h2><?php /* translators: %s: the community name or, in wp-admin, the product name. */ echo esc_html( sprintf( __( 'Welcome to %s', 'jetonomy' ), \Jetonomy\Admin\Admin::brand_name() ) ); ?></h2>
		<p class="jt-setup-card__desc"><?php esc_html_e( 'Configure the basics for your community. You can always change these later in Settings.', 'jetonomy' ); ?></p>

		<div class="jt-setup-error" id="jt-error-1"></div>

		<div class="jt-form-group">
			<label for="jt-base-slug"><?php esc_html_e( 'Community URL Slug', 'jetonomy' ); ?></label>
			<input type="text" id="jt-base-slug" dir="ltr" value="<?php echo esc_attr( $base_slug ); ?>" placeholder="community">
			<div class="jt-url-preview" id="jt-url-preview">
				<span class="jt-url-preview__icon">
					<?php jetonomy_echo_icon( 'link', 14 ); ?>
				</span>
				<?php // dir="ltr" isolates the URL so an RTL admin does not reorder its slashes. ?>
				<span class="jt-url-preview__url" dir="ltr">
					<span id="jt-url-base"><?php echo esc_html( $site_url ); ?></span><span class="jt-url-preview__slug" id="jt-url-slug"><?php echo esc_html( $base_slug ); ?></span><span>/</span>
				</span>
			</div>
			<p class="jt-form-hint"><?php esc_html_e( 'All community pages will be nested under this URL.', 'jetonomy' ); ?></p>
		</div>

		<div class="jt-form-group">
			<label><?php esc_html_e( 'Default Community Type', 'jetonomy' ); ?></label>
			<div class="jt-radio-group">
				<div class="jt-radio-option">
					<input type="radio" name="jt-default-type" id="jt-type-forum" value="forum" checked>
					<label for="jt-type-forum">
						<strong><?php esc_html_e( 'Forum', 'jetonomy' ); ?></strong>
						<span><?php /* translators: 1: reply label, plural, lowercase (e.g. "replies"). 2: topic label, plural, lowercase (e.g. "topics"). */ echo esc_html( sprintf( __( 'Threaded discussions, %1$s, %2$s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ); ?></span>
					</label>
				</div>
				<div class="jt-radio-option">
					<input type="radio" name="jt-default-type" id="jt-type-qa" value="qa">
					<label for="jt-type-qa">
						<strong><?php esc_html_e( 'Q&amp;A', 'jetonomy' ); ?></strong>
						<span><?php esc_html_e( 'Questions, answers, accepted solution', 'jetonomy' ); ?></span>
					</label>
				</div>
				<div class="jt-radio-option">
					<input type="radio" name="jt-default-type" id="jt-type-ideas" value="ideas">
					<label for="jt-type-ideas">
						<strong><?php esc_html_e( 'Ideas', 'jetonomy' ); ?></strong>
						<span><?php esc_html_e( 'Feature requests, voting, planned/in progress/shipped/declined roadmap lanes', 'jetonomy' ); ?></span>
					</label>
				</div>
				<div class="jt-radio-option">
					<input type="radio" name="jt-default-type" id="jt-type-feed" value="feed">
					<label for="jt-type-feed">
						<strong><?php esc_html_e( 'Feed', 'jetonomy' ); ?></strong>
						<span><?php esc_html_e( 'Short-form feed for status updates, screenshots, and quick wins', 'jetonomy' ); ?></span>
					</label>
				</div>
			</div>
		</div>

		<div class="jt-btn-row">
			<button type="button" class="jt-btn jt-btn--primary" id="jt-next-1">
				<?php /* translators: %s: the singular space label the site owner configured (e.g. space, group). */ ?>
				<?php echo esc_html( $jt_has_space ? sprintf( __( 'Next: First %s', 'jetonomy' ), \Jetonomy\space_label() ) : __( 'Finish', 'jetonomy' ) ); ?>
				<span class="jt-spinner"></span>
			</button>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( $jt_has_space ) : ?>
	<!-- Step 2: Create First Space -->
	<div class="jt-setup-card jt-step<?php echo $jt_has_basics ? '' : ' jt-step--active'; ?>" id="jt-step-2">
		<?php /* translators: %s: the singular space label the site owner configured (e.g. space, group). */ ?>
		<h2><?php echo esc_html( sprintf( __( 'Create Your First %s', 'jetonomy' ), \Jetonomy\space_label() ) ); ?></h2>
		<?php /* translators: 1: singular space label, 2: plural space label. */ ?>
		<p class="jt-setup-card__desc"><?php echo esc_html( sprintf( __( 'Each %1$s is a community section where people can start discussions. You can add more %2$s later.', 'jetonomy' ), \Jetonomy\space_label( false, true ), \Jetonomy\space_label( true, true ) ) ); ?></p>

		<div class="jt-setup-error" id="jt-error-2"></div>

		<div class="jt-form-group">
			<label for="jt-cat-name"><?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ echo esc_html( sprintf( __( '%s Name', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></label>
			<input type="text" id="jt-cat-name" value="<?php esc_attr_e( 'General', 'jetonomy' ); ?>" placeholder="<?php esc_attr_e( 'General', 'jetonomy' ); ?>">
			<?php /* translators: 1: category label, plural (e.g. "Categories"). 2: the plural space label the site owner configured (e.g. spaces, groups). */ ?>
			<p class="jt-form-hint"><?php echo esc_html( sprintf( __( '%1$s group related %2$s together.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true ), \Jetonomy\space_label( true, true ) ) ); ?></p>
		</div>

		<div class="jt-form-group">
			<?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ ?>
			<label for="jt-space-name"><?php echo esc_html( sprintf( __( '%s Name', 'jetonomy' ), \Jetonomy\space_label() ) ); ?></label>
			<input type="text" id="jt-space-name" value="<?php esc_attr_e( 'Community Discussion', 'jetonomy' ); ?>" placeholder="<?php esc_attr_e( 'Community Discussion', 'jetonomy' ); ?>">
		</div>

		<div class="jt-form-group">
			<?php /* translators: %s: the singular space label the site owner configured (e.g. space, group). */ ?>
			<label for="jt-space-desc"><?php echo esc_html( sprintf( __( '%s Description', 'jetonomy' ), \Jetonomy\space_label() ) ); ?></label>
			<textarea id="jt-space-desc" placeholder="<?php esc_attr_e( 'A place for community discussions...', 'jetonomy' ); ?>"></textarea>
		</div>

		<div class="jt-setup-divider"><?php esc_html_e( 'or', 'jetonomy' ); ?></div>

		<button type="button" class="jt-btn jt-btn--ghost" id="jt-create-sample">
			<?php jetonomy_echo_icon( 'plus', 16 ); ?>
			<?php esc_html_e( 'Import the demo community instead', 'jetonomy' ); ?>
			<span class="jt-spinner" style="border-color:rgba(100,116,139,.4);border-top-color:var(--jt-admin-text-3, #64748b);"></span>
		</button>

		<div class="jt-btn-row">
			<?php if ( $jt_has_basics ) : ?>
			<button type="button" class="jt-btn jt-btn--secondary" id="jt-back-2"><?php esc_html_e( 'Back', 'jetonomy' ); ?></button>
			<?php endif; ?>
			<button type="button" class="jt-btn jt-btn--primary" id="jt-next-2">
				<?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ ?>
				<?php echo esc_html( sprintf( __( 'Create %s', 'jetonomy' ), \Jetonomy\space_label() ) ); ?>
				<span class="jt-spinner"></span>
			</button>
		</div>
	</div>

	<?php endif; ?>

	<!-- Last step: Done! -->
	<div class="jt-setup-card jt-step<?php echo $jt_steps ? '' : ' jt-step--active'; ?>" id="jt-step-3">
		<div class="jt-success-icon">
			<?php jetonomy_echo_icon( 'check-circle', 48 ); ?>
		</div>
		<h2 class="jt-success-heading"><?php esc_html_e( 'Your community is ready!', 'jetonomy' ); ?></h2>
		<p class="jt-success-sub"><?php /* translators: %s: product name shown in wp-admin (default "Jetonomy"). */ echo esc_html( sprintf( __( 'Everything is set up. Start exploring your new %s community.', 'jetonomy' ), \Jetonomy\Admin\Admin::brand_name() ) ); // jt-terms-ok: %s is the product name. ?></p>

		<div class="jt-success-cta">
			<a href="<?php echo esc_url( home_url( '/' . $base_slug . '/' ) ); ?>" class="jt-btn jt-btn--primary" id="jt-visit-community" target="_blank">
				<?php jetonomy_echo_icon( 'external-link', 16 ); ?>
				<?php esc_html_e( 'Visit Community', 'jetonomy' ); ?>
			</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=jetonomy' ) ); ?>" class="jt-btn jt-btn--outline">
				<?php jetonomy_echo_icon( 'layout-grid', 16 ); ?>
				<?php esc_html_e( 'Go to Dashboard', 'jetonomy' ); ?>
			</a>
		</div>

		<div class="jt-success-tips">
			<h4><?php esc_html_e( 'Next Steps', 'jetonomy' ); ?></h4>
			<ul>
				<li><?php esc_html_e( 'Customize appearance in Settings (colors, fonts, layout)', 'jetonomy' ); ?></li>
				<?php /* jt-terms-ok: "topics" means subjects here, not the content noun. */ /* translators: %s: the plural space label the site owner configured (e.g. spaces, groups). */ ?>
				<li><?php echo esc_html( sprintf( __( 'Create more %s for different topics', 'jetonomy' ), \Jetonomy\space_label( true, true ) ) ); ?></li>
				<li><?php /* translators: %s: member label, plural, lowercase (e.g. "members"). */ echo esc_html( sprintf( __( 'Invite %s to start discussions', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ) ) ); ?></li>
				<li><?php esc_html_e( 'Import existing content from bbPress or wpForo', 'jetonomy' ); ?></li>
			</ul>
		</div>
	</div>

</div><!-- .jt-setup-wrap -->

<?php wp_footer(); ?>
</body>
</html>
