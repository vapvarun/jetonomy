<?php
/**
 * The two product pages every Wbcom plugin shares: Free vs Pro, and Add-ons.
 *
 * @package Jetonomy\Integrations
 */

namespace Jetonomy\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Same markup and wording in every plugin; only the prefix and the rows differ.
 */
final class Product_Pages {

	/** Line icons for the use cases (Lucide outlines, 24x24). */
	private const ICONS = array(
		'message'  => 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z',
		'bell'     => 'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9 M10.3 21a2 2 0 0 0 3.4 0',
		'money'    => 'M2 7a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z M2 10h20',
		'shield'   => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z M9 12l2 2 4-4',
		'sparkles' => 'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z M19 16v4 M17 18h4',
		'chart'    => 'M3 3v18h18 M8 17V9 M13 17V5 M18 17v-4',
	);

	/**
	 * The Free vs Pro page: one next step that fits this site, what Pro is for, then every feature.
	 *
	 * @param string $buy_url Where Pro is sold.
	 * @return void
	 */
	public static function render_free_vs_pro( string $buy_url ): void {
		$page     = require __DIR__ . '/free-vs-pro.php';
		$pro      = $page['pro'];
		$activate = Collection_Offer::activate_pro_url();
		?>
		<div class="jt-pages">
			<div class="jt-pages__intro">
				<p>
					<?php
					/* translators: %s: Pro product name. */
					echo esc_html( '' !== $activate ? sprintf( __( '%s is installed but not active. Activate it to use everything on this page.', 'jetonomy' ), $pro ) : $page['intro'] );
					?>
				</p>
				<?php if ( '' !== $activate ) : ?>
					<?php /* translators: %s: Pro product name. */ ?>
					<a class="jt-pages__button" href="<?php echo esc_url( $activate ); ?>"><?php echo esc_html( sprintf( __( 'Activate %s', 'jetonomy' ), $pro ) ); ?></a>
				<?php else : ?>
					<?php /* translators: %s: Pro product name. */ ?>
					<a class="jt-pages__button" href="<?php echo esc_url( $buy_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Upgrade to %s', 'jetonomy' ), $pro ) ); ?></a>
				<?php endif; ?>
			</div>
			<?php
			if ( '' === $activate ) {
				Collection_Offer::render_pro_sale_line();
			}
			?>
			<?php /* translators: %s: Pro product name. */ ?>
			<h2 class="jt-pages__group"><?php echo esc_html( sprintf( __( 'What you can do with %s', 'jetonomy' ), $pro ) ); ?></h2>
			<div class="jt-pages__grid">
				<?php foreach ( $page['uses'] as list( $icon, $use, $text ) ) : ?>
					<div class="jt-pages__card">
						<span class="jt-pages__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?php echo esc_attr( self::ICONS[ $icon ] ); ?>" /></svg></span>
						<h3><?php echo esc_html( $use ); ?></h3>
						<p><?php echo esc_html( $text ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>

			<h2 class="jt-pages__group"><?php esc_html_e( 'Every feature, and what it does for you', 'jetonomy' ); ?></h2>
			<div class="jt-pages__panel">
				<table class="jt-pages__table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Feature', 'jetonomy' ); ?></th>
							<th scope="col" class="jt-pages__mark"><?php echo esc_html_x( 'Free', 'plugin edition, not a price', 'jetonomy' ); ?></th>
							<th scope="col" class="jt-pages__mark"><?php esc_html_e( 'Pro', 'jetonomy' ); ?></th>
						</tr>
					</thead>
					<?php foreach ( $page['groups'] as list( $group, $rows ) ) : ?>
						<tbody>
							<tr><th scope="rowgroup" colspan="3" class="jt-pages__group-row"><?php echo esc_html( $group ); ?></th></tr>
							<?php foreach ( $rows as $row ) : ?>
								<tr<?php echo isset( $row[3] ) ? ' id="' . esc_attr( $row[3] ) . '"' : ''; ?>>
									<th scope="row"><strong><?php echo esc_html( $row[0] ); ?></strong><span class="jt-pages__desc"><?php echo esc_html( $row[1] ); ?></span></th>
									<td class="jt-pages__mark"><?php self::render_mark( $row[2] ); ?></td>
									<td class="jt-pages__mark"><?php self::render_mark( true ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					<?php endforeach; ?>
				</table>
			</div>
			<p class="jt-pages__foot">
				<?php if ( '' === $activate ) : ?>
					<?php
					printf(
						/* translators: %s: link to the customer's account, "your account". */
						esc_html__( 'Already bought it? Download it from %s and upload it under Plugins > Add Plugin.', 'jetonomy' ),
						'<a href="https://wbcomdesigns.com/my-account/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'your account', 'jetonomy' ) . '</a>'
					);
					?>
				<?php endif; ?>
				<a href="<?php echo esc_url( $page['docs'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the docs', 'jetonomy' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * A tick or a dash, with words for screen readers.
	 *
	 * @param bool $included Whether the plan has the feature.
	 * @return void
	 */
	private static function render_mark( bool $included ): void {
		if ( $included ) {
			echo '<svg class="jt-pages__tick" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text">' . esc_html__( 'Included', 'jetonomy' ) . '</span>';
			return;
		}
		echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'jetonomy' ) . '</span>';
	}

	/**
	 * The Add-ons page: the Collection card, then what this site already has, then what it can add.
	 *
	 * @param bool $offer Whether to show the Collection card.
	 * @return void
	 */
	public static function render_addons( bool $offer = true ): void {
		$groups = array(
			'here' => array(),
			'add'  => array(),
		);
		foreach ( Companion_Registry::all() as $slug => $item ) {
			$item['status'] = Companion_Registry::status( (string) $slug );
			$groups[ 'not_installed' === $item['status'] ? 'add' : 'here' ][ $slug ] = $item;
		}
		$titles = array(
			'here' => __( 'On this site', 'jetonomy' ),
			'add'  => __( 'Add to your site', 'jetonomy' ),
		);

		echo '<div class="jt-pages">';
		if ( $offer ) {
			Collection_Offer::render_card();
		}
		foreach ( array_filter( $groups ) as $key => $items ) {
			echo '<h2 class="jt-pages__group">' . esc_html( $titles[ $key ] ) . '</h2><div class="jt-pages__grid">';
			foreach ( $items as $slug => $item ) {
				self::render_addon( (string) $slug, $item );
			}
			echo '</div>';
		}
		if ( $offer ) {
			self::render_themes();
		}
		echo '</div>';
	}

	/**
	 * Our three themes: the one in use, or how to get it.
	 *
	 * @return void
	 */
	private static function render_themes(): void {
		$themes = array(
			'buddyx'      => array( 'BuddyX', __( 'Free community theme. Our plugins follow its colors and its dark mode.', 'jetonomy' ), 'https://wbcomdesigns.com/downloads/buddyx-theme/' ),
			'buddyx-pro'  => array( 'BuddyX Pro', __( 'Everything in BuddyX, with more header, layout and color choices.', 'jetonomy' ), 'https://wbcomdesigns.com/downloads/buddyx-pro-theme/' ),
			'reign-theme' => array( 'Reign', __( 'Premium community theme with ready-made designs you can start from.', 'jetonomy' ), 'https://wbcomdesigns.com/downloads/reign-theme/' ),
		);
		echo '<h2 class="jt-pages__group">' . esc_html__( 'Recommended themes', 'jetonomy' ) . '</h2><div class="jt-pages__grid">';
		foreach ( $themes as $slug => list( $name, $why, $store ) ) {
			$active = get_template() === $slug;
			$here   = $active || wp_get_theme( $slug )->exists();
			$badge  = 'buddyx' === $slug ? __( 'Free', 'jetonomy' ) : __( 'Premium', 'jetonomy' );
			if ( $here ) {
				$badge = $active ? __( 'Active', 'jetonomy' ) : __( 'Installed, not active', 'jetonomy' );
			}
			?>
			<div class="jt-pages__card">
				<div class="jt-pages__head">
					<img src="<?php echo esc_url( JETONOMY_URL . 'assets/img/companions/' . ( 'reign-theme' === $slug ? $slug : 'buddyx' ) . '.svg' ); ?>" alt="" width="40" height="40" loading="lazy" />
					<h3><?php echo esc_html( $name ); ?></h3>
					<span class="jt-pages__badge is-<?php echo $active ? 'active' : ( $here ? 'installed_inactive' : 'not_installed' ); ?>"><?php echo esc_html( $badge ); ?></span>
				</div>
				<p><?php echo esc_html( $why ); ?></p>
				<div class="jt-pages__actions">
					<?php if ( $active && current_user_can( 'customize' ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'customize.php' ) ); ?>"><?php esc_html_e( 'Customize', 'jetonomy' ); ?></a>
					<?php elseif ( $here && current_user_can( 'switch_themes' ) ) : ?>
						<a class="jt-pages__button" href="<?php echo esc_url( admin_url( 'themes.php?theme=' . $slug ) ); ?>"><?php esc_html_e( 'Preview and activate', 'jetonomy' ); ?></a>
					<?php elseif ( 'buddyx' === $slug && current_user_can( 'install_themes' ) ) : ?>
						<a class="jt-pages__button" href="<?php echo esc_url( admin_url( 'theme-install.php?theme=buddyx' ) ); ?>"><?php esc_html_e( 'Install free', 'jetonomy' ); ?></a>
					<?php endif; ?>
					<a href="<?php echo esc_url( $store ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'jetonomy' ); ?><span class="screen-reader-text"> <?php echo esc_html( $name ); ?></span></a>
				</div>
			</div>
			<?php
		}
		echo '</div>';
	}

	/**
	 * A menu entry that opens one tab of the settings page, lit while that tab is open.
	 *
	 * @param string $parent Parent menu slug.
	 * @param string $cap      Capability the settings page asks for.
	 * @param string $label    Menu text.
	 * @param string $page     Settings page slug.
	 * @param string $tab      Settings tab.
	 * @return void
	 */
	public static function add_tab_to_menu( string $parent, string $cap, string $label, string $page, string $tab ): void {
		$url = esc_url( "admin.php?page={$page}&tab={$tab}#{$tab}" );
		add_submenu_page( $parent, $label, $label, $cap, $url );
		add_filter(
			'submenu_file',
			static function ( $file ) use ( $page, $tab, $url ) {
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads which screen is open.
				$open = array( sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ), sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ) );
				// phpcs:enable
				return array( $page, $tab ) === $open ? $url : $file;
			}
		);
	}

	/**
	 * One plugin card: what it is, whether it is here, and the one thing to do next.
	 *
	 * @param string               $slug Plugin slug.
	 * @param array<string, mixed> $item Registry entry plus its 'status'.
	 * @return void
	 */
	private static function render_addon( string $slug, array $item ): void {
		$badges  = array(
			// Only an entry that says what it adds is really connected; the others just run on the same site.
			'active'             => empty( $item['unlocks'] ) ? __( 'Active', 'jetonomy' ) : __( 'Connected', 'jetonomy' ),
			'installed_inactive' => __( 'Installed, not active', 'jetonomy' ),
			'not_installed'      => __( 'Not installed', 'jetonomy' ),
		);
		$status  = (string) $item['status'];
		$label   = (string) ( $item['label'] ?? $slug );
		$store   = (string) ( $item['store_url'] ?? '' );
		$unlocks = (string) ( $item['unlocks'] ?? '' );
		$adds    = '' !== $unlocks ? $unlocks : (string) ( $item['with_pro'] ?? '' );
		// Each of our plugins opens on the page named after its folder; Listora drops the prefix.
		$screen = 'active' === $status ? menu_page_url( (string) ( $item['screen'] ?? ( 'wb-listora' === $slug ? 'listora' : $slug ) ), false ) : '';
		// Without a store key there is nothing to install from: the store page has the free download.
		$get_it = 'not_installed' === $status && empty( $item['free']['key'] );
		?>
		<div class="jt-pages__card">
			<div class="jt-pages__head">
				<img src="<?php echo esc_url( JETONOMY_URL . 'assets/img/companions/' . sanitize_file_name( (string) ( $item['logo'] ?? $slug ) ) . '.svg' ); ?>" alt="" width="40" height="40" loading="lazy" />
				<h3><?php echo esc_html( $label ); ?></h3>
				<span class="jt-pages__badge is-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $badges[ $status ] ); ?></span>
			</div>
			<p><?php echo esc_html( (string) ( $item['why'] ?? '' ) ); ?></p>
			<?php if ( '' !== $adds ) : ?>
				<p class="jt-pages__unlocks<?php echo 'active' === $status && '' !== $unlocks ? ' is-active' : ''; ?>"><?php echo esc_html( $adds ); ?></p>
			<?php endif; ?>
			<div class="jt-pages__actions">
				<?php if ( 'active' !== $status && ! $get_it && current_user_can( 'install_plugins' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="jetonomy_install_companion">
						<input type="hidden" name="companion" value="<?php echo esc_attr( $slug ); ?>">
						<?php wp_nonce_field( 'jetonomy_install_companion_' . $slug, '_wpnonce', true ); ?>
						<button type="submit" class="jt-pages__button"><?php echo 'installed_inactive' === $status ? esc_html__( 'Activate', 'jetonomy' ) : esc_html__( 'Install free', 'jetonomy' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></button>
					</form>
				<?php endif; ?>
				<?php if ( '' !== $screen ) : ?>
					<a href="<?php echo esc_url( $screen ); ?>"><?php esc_html_e( 'Open', 'jetonomy' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></a>
				<?php endif; ?>
				<?php if ( '' !== $store ) : ?>
					<a<?php echo $get_it ? ' class="jt-pages__button"' : ''; ?> href="<?php echo esc_url( $store ); ?>" target="_blank" rel="noopener noreferrer"><?php echo $get_it ? esc_html__( 'Get it free', 'jetonomy' ) : esc_html__( 'Learn more', 'jetonomy' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
