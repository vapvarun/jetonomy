<?php
/**
 * Integrations settings tab: the result of the last install, then the shared Add-ons page.
 *
 * @package Jetonomy\Integrations
 * @since   1.5.0
 */

defined( 'ABSPATH' ) || exit;

use Jetonomy\Integrations\Product_Pages;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect-back status flags, no state change.
$jt_install_state = isset( $_GET['jt_install'] ) ? sanitize_key( wp_unslash( $_GET['jt_install'] ) ) : '';
$jt_install_msg   = isset( $_GET['jt_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['jt_msg'] ) ) : '';
// phpcs:enable WordPress.Security.NonceVerification.Recommended
?>

<?php if ( 'ok' === $jt_install_state ) : ?>
	<div class="notice notice-success jt-companion-notice is-dismissible">
		<p><?php esc_html_e( 'Integration installed and activated.', 'jetonomy' ); ?></p>
	</div>
<?php elseif ( 'error' === $jt_install_state && '' !== $jt_install_msg ) : ?>
	<div class="notice notice-error jt-companion-notice is-dismissible">
		<p><?php echo esc_html( $jt_install_msg ); ?></p>
	</div>
<?php endif; ?>

<?php
// "Show Pro suggestions" off means no offers for any admin.
Product_Pages::render_addons( empty( get_option( 'jetonomy_settings', array() )['hide_pro_suggestions'] ) );
