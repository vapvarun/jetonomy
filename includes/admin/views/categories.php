<?php
/**
 * Admin categories management view.
 *
 * Variables seeded by Admin::render_categories() before include.
 *
 * @var object[] $all_categories
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap jetonomy-admin">
	<h1><?php echo esc_html( \Jetonomy\jetonomy_label( 'category', true ) ); ?></h1>

	<div class="jetonomy-categories-layout">

	<!-- Add New Category Form -->
	<div class="jt-settings-card" id="jetonomy-add-category-form">
		<div class="jt-settings-card__head">
			<h2 class="jt-settings-card__title"><?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ echo esc_html( sprintf( __( 'Add New %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></h2>
		</div>
		<div class="jetonomy-form-grid">
			<div class="jetonomy-form-field">
				<label for="cat-name"><?php esc_html_e( 'Name', 'jetonomy' ); ?> <span class="required">*</span></label>
				<input type="text" id="cat-name" class="regular-text" required>
			</div>
			<div class="jetonomy-form-field">
				<label for="cat-slug"><?php esc_html_e( 'Slug', 'jetonomy' ); ?></label>
				<input type="text" id="cat-slug" class="regular-text" placeholder="<?php esc_attr_e( 'Auto-generated from name', 'jetonomy' ); ?>">
			</div>
			<div class="jetonomy-form-field jetonomy-form-field--wide">
				<label for="cat-description"><?php esc_html_e( 'Description', 'jetonomy' ); ?></label>
				<textarea id="cat-description" rows="2" class="large-text"></textarea>
			</div>
			<div class="jetonomy-form-field">
				<label for="cat-parent"><?php /* translators: %s: singular category label. */ echo esc_html( sprintf( __( 'Parent %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></label>
				<select id="cat-parent">
					<option value="0"><?php esc_html_e( '(None - Top Level)', 'jetonomy' ); ?></option>
					<?php foreach ( $all_categories as $cat ) : ?>
						<option value="<?php echo absint( $cat->id ); ?>"><?php echo esc_html( $cat->name ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="jetonomy-form-field">
				<label for="cat-visibility"><?php esc_html_e( 'Visibility', 'jetonomy' ); ?></label>
				<select id="cat-visibility" aria-describedby="cat-visibility-help">
					<option value="public"><?php esc_html_e( 'Public', 'jetonomy' ); ?></option>
					<option value="private"><?php esc_html_e( 'Private', 'jetonomy' ); ?></option>
					<option value="hidden"><?php esc_html_e( 'Hidden', 'jetonomy' ); ?></option>
				</select>
				<p class="description" id="cat-visibility-help">
					<?php /* translators: 1: member label, plural, lowercase (e.g. "members"). 2: category label, lowercase (e.g. "category"). 3: space label, plural, lowercase (e.g. "spaces"). */ echo esc_html( sprintf( __( 'Public: anyone can see it. Private: signed-in %1$s can see it. Hidden: only you and other %2$s managers can see it - and the %3$s inside it are hidden too, whatever their own visibility says.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ), \Jetonomy\jetonomy_label( 'category', false, true ), \Jetonomy\jetonomy_label( 'space', true, true ) ) ); ?>
				</p>
			</div>
			<div class="jetonomy-form-field jetonomy-form-field--wide">
				<label><?php esc_html_e( 'Icon', 'jetonomy' ); ?></label>
				<?php
				\Jetonomy\Template_Loader::partial(
					'icon-picker',
					array(
						'field_name'    => 'icon',
						'current_value' => 'folder',
						'id_prefix'     => 'jt-admin-new-cat-icon',
						'label'         => '',
					)
				);
				?>
			</div>
			<div class="jetonomy-form-field" data-jt-color-field="#cat-parent">
				<label for="cat-color"><?php esc_html_e( 'Color', 'jetonomy' ); ?></label>
				<input type="text" id="cat-color" class="jetonomy-color-picker" value="" aria-describedby="cat-color-help">
				<?php /* translators: %s: plural category label (e.g. categories). */ ?>
				<p class="description" id="cat-color-help"><?php echo esc_html( sprintf( __( 'Shown as an accent beside top-level %s on the community home.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ) ); ?></p>
			</div>
			<div class="jetonomy-form-field">
				<span class="jetonomy-form-label" id="cat-cover-label"><?php esc_html_e( 'Cover Image', 'jetonomy' ); ?></span>
				<div class="jetonomy-media-upload" aria-labelledby="cat-cover-label">
					<input type="hidden" id="cat-cover" class="jetonomy-cover-value" value="">
					<div class="jetonomy-cover-preview" style="display:none;">
						<img src="" alt="">
						<div class="jetonomy-cover-actions">
							<button type="button" class="button jetonomy-remove-cover">
								<span class="dashicons dashicons-trash" aria-hidden="true"></span>
								<?php esc_html_e( 'Remove', 'jetonomy' ); ?>
							</button>
						</div>
					</div>
					<button type="button" class="button jetonomy-cover-upload">
						<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
						<?php esc_html_e( 'Select Cover Image', 'jetonomy' ); ?>
					</button>
				</div>
				<?php /* translators: %s: singular category label, lowercase (e.g. category). */ ?>
				<p class="description"><?php echo esc_html( sprintf( __( 'Shown on the %s page and, with the Cards layout, on its card. Without one, the icon shows on the color.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) ) ); ?></p>
			</div>
		</div>
		<p>
			<button type="button" class="button button-primary" id="jetonomy-save-category"><?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ echo esc_html( sprintf( __( 'Add %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></button>
			<span class="spinner"></span>
		</p>
	</div>

	<!-- Categories Table -->
	<div class="jt-content-table-wrap">

		<!-- Toolbar: search + per-page -->
		<form method="get" class="tablenav top" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="jetonomy-categories">

			<div class="alignleft actions">
				<label for="cats-per-page" class="screen-reader-text"><?php esc_html_e( 'Rows per page', 'jetonomy' ); ?></label>
				<select id="cats-per-page" name="per_page" onchange="this.form.submit()">
					<?php
					$current_per_page = isset( $per_page ) ? (int) $per_page : 20;
					foreach ( array( 20, 50, 100 ) as $pp ) :
						?>
						<option value="<?php echo (int) $pp; ?>" <?php selected( $current_per_page, $pp ); ?>>
							<?php /* translators: %d: per-page count. */ echo esc_html( sprintf( __( '%d per page', 'jetonomy' ), $pp ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<p class="search-box">
				<label class="screen-reader-text" for="cats-search"><?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ echo esc_html( sprintf( __( 'Search %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ) ); ?></label>
				<input type="search" id="cats-search" name="s" value="<?php echo esc_attr( isset( $search ) ? $search : '' ); ?>" placeholder="<?php /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ echo esc_attr( sprintf( __( 'Search %s…', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ) ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'jetonomy' ); ?></button>
			</p>
		</form>

		<?php
		// Flatten parents + children into one ordered row list; each row keeps
		// its child flag so the cell renderer can indent. The renderer emits
		// the responsive contract (column-primary / data-colname / toggle-row)
		// this hand-rolled table omitted - which is why it clipped on mobile
		$jt_cat_rows = array();
		foreach ( (array) ( $categories ?? array() ) as $jt_cat ) {
			$jt_cat->jt_is_child = false;
			$jt_cat_rows[]       = $jt_cat;
			foreach ( (array) ( $jt_cat->children ?? array() ) as $jt_child ) {
				$jt_child->jt_is_child = true;
				$jt_cat_rows[]         = $jt_child;
			}
		}

		jetonomy_admin_table(
			array(
				'table_id'  => 'jetonomy-categories-table',
				'tbody_id'  => 'jetonomy-categories-list',
				'wrap'      => false,
				'columns'   => array(
					'name'       => array(
						'label'   => __( 'Name', 'jetonomy' ),
						'primary' => true,
					),
					'spaces'     => array(
						'label' => \Jetonomy\space_label( true ),
						'width' => 's',
					),
					'visibility' => array(
						'label' => __( 'Visibility', 'jetonomy' ),
						'width' => 'm',
					),
				),
				'rows'      => $jt_cat_rows,
				'row_attrs' => static function ( $cat ): array {
					return array(
						'data-id'     => (int) $cat->id,
						'data-parent' => (int) $cat->parent_id,
						'class'       => 'jetonomy-category-row' . ( $cat->jt_is_child ? ' jetonomy-category-child' : '' ),
					);
				},
				'empty'     => ! empty( $search )
					? array(
						'icon'  => 'search',
						/* translators: %s: plural category label (lowercase). */
						'title' => sprintf( __( 'No %s match that search', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ),
						/* translators: %s: plural category label (lowercase). */
						'body'  => sprintf( __( 'Try a different keyword or clear the search to see all %s.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ),
					)
					: array(
						'icon'  => 'category',
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						'title' => sprintf( __( 'No %s yet', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ),
						/* translators: 1: plural category label; 2: plural space label (lowercase). */
						'body'  => sprintf( __( '%1$s let you group related %2$s. Create your first one using the form above.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true ), \Jetonomy\space_label( true, true ) ),
					),
				'cell'      => static function ( $cat, string $key ): void {
					switch ( $key ) {
						case 'name':
							// Drag handle lives inside the identity cell: a
							// dedicated 30px column had no label to collapse
							// under and broke the one-primary-cell contract.
							// Every row gets one. A parent reorders among the
							// top-level categories, a sub-category among its
							// siblings; admin-common.js keeps each parent's
							// sub-categories under it after a drop.
							if ( $cat->jt_is_child ) {
								echo '<span class="jetonomy-child-indent"></span>';
							}
							echo '<span class="dashicons dashicons-menu jetonomy-drag-handle" title="' . esc_attr__( 'Drag to reorder', 'jetonomy' ) . '"></span> ';
							echo '<strong>' . esc_html( $cat->name ) . '</strong>';
							// The address is reference, not a column of its own: a muted line under the name.
							echo '<span class="jt-admin-subline">' . esc_html( (string) wp_parse_url( \Jetonomy\route_url( 'category', $cat->slug ), PHP_URL_PATH ) ) . '</span>';
							if ( ! $cat->jt_is_child && ! empty( $cat->description ) ) {
								echo '<span class="description">' . esc_html( wp_trim_words( $cat->description, 24 ) ) . '</span>';
							}
							?>
							<div class="row-actions">
								<span class="edit"><a href="#" class="jetonomy-edit-category" data-id="<?php echo absint( $cat->id ); ?>" data-name="<?php echo esc_attr( $cat->name ); ?>" data-slug="<?php echo esc_attr( $cat->slug ); ?>" data-description="<?php echo esc_attr( $cat->description ?? '' ); ?>" data-parent="<?php echo absint( $cat->parent_id ); ?>" data-icon="<?php echo esc_attr( $cat->icon ?? '' ); ?>" data-color="<?php echo esc_attr( $cat->color ?? '' ); ?>" data-cover="<?php echo esc_url( (string) ( $cat->cover_image ?? '' ) ); ?>" data-visibility="<?php echo esc_attr( $cat->visibility ); ?>" data-edit-token="<?php echo esc_attr( \Jetonomy\Models\Model::edit_token( $cat, \Jetonomy\Admin\Ajax\Categories_Handler::EDIT_FIELDS ) ); ?>"><?php esc_html_e( 'Edit', 'jetonomy' ); ?></a> | </span>
								<span class="view"><a href="<?php echo esc_url( \Jetonomy\route_url( 'category', $cat->slug ) ); ?>" target="_blank"><?php esc_html_e( 'View', 'jetonomy' ); ?></a> | </span>
								<span class="delete"><a href="#" class="jetonomy-delete-category" data-id="<?php echo absint( $cat->id ); ?>" data-name="<?php echo esc_attr( $cat->name ); ?>"><?php esc_html_e( 'Delete', 'jetonomy' ); ?></a></span>
							</div>
							<?php
							break;
						case 'spaces':
							echo absint( $cat->space_count );
							break;
						case 'visibility':
							echo '<span class="jt-status-badge jt-status-badge--' . esc_attr( $cat->visibility ) . '">' . esc_html( \Jetonomy\space_visibility_label( (string) $cat->visibility ) ) . '</span>';
							break;
					}
				},
			)
		);
		?>

	<?php
	$_cats_pages = isset( $categories_pages ) ? (int) $categories_pages : 0;
	$_cats_total = isset( $categories_total ) ? (int) $categories_total : 0;
	if ( $_cats_pages > 1 ) :
		?>
		<div class="tablenav bottom">
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php
					printf(
						/* translators: %d: total items */
						esc_html( _n( '%d item', '%d items', $_cats_total, 'jetonomy' ) ),
						absint( $_cats_total )
					);
					?>
				</span>
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => add_query_arg(
								array(
									'page'     => 'jetonomy-categories',
									's'        => isset( $search ) ? $search : '',
									'orderby'  => isset( $orderby ) ? $orderby : '',
									'order'    => isset( $order ) ? $order : '',
									'per_page' => isset( $per_page ) ? $per_page : 20,
									'paged'    => '%#%',
								),
								admin_url( 'admin.php' )
							),
							'format'    => '',
							'current'   => max( 1, isset( $paged ) ? (int) $paged : 1 ),
							'total'     => $_cats_pages,
							'prev_text' => '&lsaquo;',
							'next_text' => '&rsaquo;',
							'end_size'  => 2,
							'mid_size'  => 2,
							'type'      => 'plain',
						)
					)
				);
				?>
			</div>
		</div>
	<?php endif; ?>
	</div><!-- /.jt-content-table-wrap -->

	</div><!-- /.jetonomy-categories-layout -->

	<!-- Edit Category Modal -->
	<div class="jetonomy-modal" id="jetonomy-edit-category-modal" style="display:none;">
		<div class="jetonomy-modal__overlay"></div>
		<div class="jetonomy-modal__content">
			<h2><?php /* translators: %s: the label of the item being edited (the configured noun). */ echo esc_html( sprintf( __( 'Edit %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></h2>
			<input type="hidden" id="edit-cat-id">
			<div class="jetonomy-form-grid">
				<div class="jetonomy-form-field">
					<label for="edit-cat-name"><?php esc_html_e( 'Name', 'jetonomy' ); ?> <span class="required">*</span></label>
					<input type="text" id="edit-cat-name" class="regular-text" required>
				</div>
				<div class="jetonomy-form-field">
					<label for="edit-cat-slug"><?php esc_html_e( 'Slug', 'jetonomy' ); ?></label>
					<input type="text" id="edit-cat-slug" class="regular-text">
				</div>
				<div class="jetonomy-form-field jetonomy-form-field--wide">
					<label for="edit-cat-description"><?php esc_html_e( 'Description', 'jetonomy' ); ?></label>
					<textarea id="edit-cat-description" rows="2" class="large-text"></textarea>
				</div>
				<div class="jetonomy-form-field">
					<label for="edit-cat-parent"><?php /* translators: %s: singular category label. */ echo esc_html( sprintf( __( 'Parent %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></label>
					<select id="edit-cat-parent">
						<option value="0"><?php esc_html_e( '(None - Top Level)', 'jetonomy' ); ?></option>
						<?php foreach ( $all_categories as $cat ) : ?>
							<option value="<?php echo absint( $cat->id ); ?>"><?php echo esc_html( $cat->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="jetonomy-form-field">
					<label for="edit-cat-visibility"><?php esc_html_e( 'Visibility', 'jetonomy' ); ?></label>
					<select id="edit-cat-visibility" aria-describedby="edit-cat-visibility-help">
						<option value="public"><?php esc_html_e( 'Public', 'jetonomy' ); ?></option>
						<option value="private"><?php esc_html_e( 'Private', 'jetonomy' ); ?></option>
						<option value="hidden"><?php esc_html_e( 'Hidden', 'jetonomy' ); ?></option>
					</select>
					<p class="description" id="edit-cat-visibility-help">
						<?php /* translators: 1: member label, plural, lowercase (e.g. "members"). 2: category label, lowercase (e.g. "category"). 3: space label, plural, lowercase (e.g. "spaces"). */ echo esc_html( sprintf( __( 'Public: anyone can see it. Private: signed-in %1$s can see it. Hidden: only you and other %2$s managers can see it - and the %3$s inside it are hidden too, whatever their own visibility says.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', true, true ), \Jetonomy\jetonomy_label( 'category', false, true ), \Jetonomy\jetonomy_label( 'space', true, true ) ) ); ?>
					</p>
				</div>
				<div class="jetonomy-form-field jetonomy-form-field--wide">
					<label><?php esc_html_e( 'Icon', 'jetonomy' ); ?></label>
					<?php
					\Jetonomy\Template_Loader::partial(
						'icon-picker',
						array(
							'field_name'    => 'icon',
							'current_value' => 'folder',
							'id_prefix'     => 'jt-admin-edit-cat-icon',
							'label'         => '',
						)
					);
					?>
				</div>
				<div class="jetonomy-form-field" data-jt-color-field="#edit-cat-parent">
					<label for="edit-cat-color"><?php esc_html_e( 'Color', 'jetonomy' ); ?></label>
					<input type="text" id="edit-cat-color" class="jetonomy-color-picker" value="" aria-describedby="edit-cat-color-help">
					<?php /* translators: %s: plural category label (e.g. categories). */ ?>
					<p class="description" id="edit-cat-color-help"><?php echo esc_html( sprintf( __( 'Shown as an accent beside top-level %s on the community home.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true, true ) ) ); ?></p>
				</div>
				<div class="jetonomy-form-field">
					<span class="jetonomy-form-label" id="edit-cat-cover-label"><?php esc_html_e( 'Cover Image', 'jetonomy' ); ?></span>
					<div class="jetonomy-media-upload" aria-labelledby="edit-cat-cover-label">
						<input type="hidden" id="edit-cat-cover" class="jetonomy-cover-value" value="">
						<div class="jetonomy-cover-preview" style="display:none;">
							<img src="" alt="">
							<div class="jetonomy-cover-actions">
								<button type="button" class="button jetonomy-remove-cover">
									<span class="dashicons dashicons-trash" aria-hidden="true"></span>
									<?php esc_html_e( 'Remove', 'jetonomy' ); ?>
								</button>
							</div>
						</div>
						<button type="button" class="button jetonomy-cover-upload">
							<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
							<?php esc_html_e( 'Select Cover Image', 'jetonomy' ); ?>
						</button>
					</div>
					<?php /* translators: %s: singular category label, lowercase (e.g. category). */ ?>
					<p class="description"><?php echo esc_html( sprintf( __( 'Shown on the %s page and, with the Cards layout, on its card. Without one, the icon shows on the color.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) ) ); ?></p>
				</div>
			</div>
			<p class="jetonomy-modal__actions">
				<button type="button" class="button button-primary" id="jetonomy-update-category"><?php /* translators: %s: the label of the item being saved (the configured noun). */ echo esc_html( sprintf( __( 'Update %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category' ) ) ); ?></button>

				<button type="button" class="button jetonomy-modal-close"><?php esc_html_e( 'Cancel', 'jetonomy' ); ?></button>
				<span class="spinner"></span>
			</p>
		</div>
	</div>
</div>
