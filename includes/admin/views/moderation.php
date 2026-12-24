<?php
/**
 * Admin moderation view.
 *
 * Variables seeded by Admin::render_moderation() before include — declared here
 * for static analysis (PHPStan does not follow include-from-method scope).
 *
 * @var int      $per_page
 * @var int      $paged_posts
 * @var int      $paged_replies
 * @var int      $paged_flags
 * @var int      $paged_banned
 * @var int      $total_posts
 * @var int      $total_replies
 * @var int      $total_flags
 * @var int      $total_banned
 * @var object[] $pending_posts
 * @var object[] $pending_replies
 * @var array<string,array<int,string>> $held_notes Why an item was held, by kind then id.
 * @var object[] $pending_flags
 * @var object[] $banned_users
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

$active_tab = sanitize_text_field( $_GET['tab'] ?? 'posts' );
?>
<div class="wrap jetonomy-admin">
	<h1><?php esc_html_e( 'Moderation', 'jetonomy' ); ?></h1>

	<nav class="nav-tab-wrapper">
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=jetonomy-moderation&tab=posts' ) ); ?>" class="nav-tab <?php echo esc_attr( 'posts' === $active_tab ? 'nav-tab-active' : '' ); ?>">
			<?php /* translators: 1: topic or reply label, plural (e.g. "Topics"). 2: number of items waiting. */ ?>
			<?php printf( esc_html__( 'Pending %1$s (%2$d)', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'topic', true ) ), absint( $total_posts ) ); ?>
		</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=jetonomy-moderation&tab=replies' ) ); ?>" class="nav-tab <?php echo esc_attr( 'replies' === $active_tab ? 'nav-tab-active' : '' ); ?>">
			<?php /* translators: 1: topic or reply label, plural (e.g. "Topics"). 2: number of items waiting. */ ?>
			<?php printf( esc_html__( 'Pending %1$s (%2$d)', 'jetonomy' ), esc_html( \Jetonomy\jetonomy_label( 'reply', true ) ), absint( $total_replies ) ); ?>
		</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=jetonomy-moderation&tab=flags' ) ); ?>" class="nav-tab <?php echo esc_attr( 'flags' === $active_tab ? 'nav-tab-active' : '' ); ?>">
			<?php /* translators: %d: number of open flags. */ ?>
			<?php printf( esc_html__( 'Flags (%d)', 'jetonomy' ), absint( $total_flags ) ); ?>
		</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=jetonomy-moderation&tab=banned' ) ); ?>" class="nav-tab <?php echo esc_attr( 'banned' === $active_tab ? 'nav-tab-active' : '' ); ?>">
			<?php /* translators: %d: number of currently banned members. */ ?>
			<?php printf( esc_html__( 'Banned Users (%d)', 'jetonomy' ), absint( $total_banned ) ); ?>
		</a>
		<?php $jt_pro_locked = \Jetonomy\Admin\Admin::show_pro_promo(); ?>
		<?php if ( $jt_pro_locked ) : ?>
			<?php // Locked, not dead: a keyboard-reachable link to the explainer below, announced as unavailable. ?>
			<?php \Jetonomy\Admin\Admin::pro_locked_tab( __( 'Auto-Rules', 'jetonomy' ), 'jt-pro-explain-auto-rules' ); ?>
		<?php endif; ?>
		<?php
		/**
		 * Fires to render additional moderation tabs.
		 * Pro hooks "Auto-Rules" tab here.
		 *
		 * @param string $active_tab Current active tab slug.
		 */
		do_action( 'jetonomy_admin_moderation_tabs', $active_tab );
		?>
	</nav>

	<?php
	if ( $jt_pro_locked ) {
		// A busy queue (5 or more waiting, from the counts already on this page) gets the dismissible card; otherwise,
		// or once dismissed, the one-line explainer. Either way the locked tab's describedby target is on screen.
		$jt_queue = absint( $total_posts ) + absint( $total_replies ) + absint( $total_flags );
		$jt_card  = $jt_queue >= 5 && \Jetonomy\Admin\Admin::pro_card(
			'moderation-busy',
			__( 'Tired of reviewing the same spam by hand?', 'jetonomy' ),
			/* translators: 1: the plural topic label, lowercase. 2: the plural reply label, lowercase. */
			sprintf( __( 'Pro Auto-Rules filter %1$s and %2$s by keyword, link count and spam score before they reach your queue.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
			'jt-pro-explain-auto-rules'
		);
		if ( ! $jt_card ) {
			\Jetonomy\Admin\Admin::pro_explainer( 'jt-pro-explain-auto-rules', __( 'Auto-Rules is part of Pro: keyword, link and spam-score filters that hold content before it reaches this queue.', 'jetonomy' ) );
		}
	}
	?>

	<?php if ( 'posts' === $active_tab ) : ?>
		<!-- Pending Posts -->
		<div class="jetonomy-tab-content">
			<?php if ( empty( $pending_posts ) ) : ?>
				<?php
				jetonomy_admin_empty_state(
					array(
						'variant' => 'success',
						'icon'    => 'yes-alt',
						'title'   => __( 'Queue is clear', 'jetonomy' ),
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						'body'    => sprintf( __( 'No %s are waiting on moderation right now.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ),
					)
				);
				?>
			<?php else : ?>
				<?php
				// Shared responsive primitive:
				// the four moderation tabs hid records and actions on mobile.
				jetonomy_admin_table(
					array(
						'columns'   => array(
							'title'   => array(
								'label'   => __( 'Title', 'jetonomy' ),
								'primary' => true,
							),
							'author'  => array(
								'label' => __( 'Author', 'jetonomy' ),
								'width' => 'm',
							),
							'space'   => array(
								'label' => \Jetonomy\jetonomy_label( 'space' ),
								'width' => 'm',
							),
							'date'    => array(
								'label' => __( 'Date', 'jetonomy' ),
								'width' => 'm',
							),
							'actions' => array(
								'label' => __( 'Actions', 'jetonomy' ),
								'width' => 'xl',
							),
						),
						'rows'      => $pending_posts,
						'row_attrs' => static function ( $p ): array {
							return array(
								'data-type' => 'post',
								'data-id'   => (int) $p->id,
							);
						},
						'cell'      => static function ( $p, string $key ) use ( $held_notes ): void {
							switch ( $key ) {
								case 'title':
									echo '<strong>' . esc_html( $p->title ) . '</strong>';
									if ( $p->content ) {
										echo '<p class="description jetonomy-content-preview">' . esc_html( wp_trim_words( wp_strip_all_tags( $p->content ), 20 ) ) . '</p>';
									}
									if ( isset( $held_notes['post'][ (int) $p->id ] ) ) {
										echo '<p class="description jetonomy-held-note">' . esc_html( $held_notes['post'][ (int) $p->id ] ) . '</p>';
									}
									break;
								case 'author':
									// Anonymous stays anonymous here too.
									echo esc_html( \Jetonomy\Author::for_display( (int) $p->author_id, $p )['name'] );
									break;
								case 'space':
									echo esc_html( $p->space_title ?? '—' );
									break;
								case 'date':
									echo esc_html( \Jetonomy\time_ago( (string) $p->created_at ) );
									break;
								case 'actions':
									?>
									<span class="jt-row-actions">
										<button type="button" class="button button-primary button-small jetonomy-moderate-btn" data-action="approve" data-type="post" data-id="<?php echo absint( $p->id ); ?>"><?php esc_html_e( 'Approve', 'jetonomy' ); ?></button>
										<button type="button" class="button button-small jetonomy-moderate-btn" data-action="spam" data-type="post" data-id="<?php echo absint( $p->id ); ?>"><?php esc_html_e( 'Spam', 'jetonomy' ); ?></button>
										<button type="button" class="button button-small button-link-delete jetonomy-moderate-btn" data-action="trash" data-type="post" data-id="<?php echo absint( $p->id ); ?>"><?php esc_html_e( 'Trash', 'jetonomy' ); ?></button>
									</span>
									<?php
									break;
							}
						},
					)
				);
				?>
				<?php if ( (int) ceil( $total_posts / $per_page ) > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<span class="displaying-num">
							<?php
							$_first = jetonomy_page_offset( $paged_posts, $per_page ) + 1;
							$_last  = min( $paged_posts * $per_page, $total_posts );
							/* translators: 1: first item number on the page, 2: last item number, 3: total item count. */
							printf( esc_html__( '%1$s&#8211;%2$s of %3$s', 'jetonomy' ), esc_html( number_format_i18n( $_first ) ), esc_html( number_format_i18n( $_last ) ), esc_html( number_format_i18n( $total_posts ) ) );
							?>
						</span>
						<?php
						$plinks = paginate_links(
							array(
								'base'    => add_query_arg(
									array(
										'tab'         => 'posts',
										'paged_posts' => '%#%',
									)
								),
								'format'  => '',
								'current' => $paged_posts,
								'total'   => (int) ceil( $total_posts / $per_page ),
								'type'    => 'array',
							)
						);
						if ( $plinks ) {
							echo '<span class="pagination-links">' . wp_kses_post( implode( ' ', $plinks ) ) . '</span>'; }
						?>
					</div>
				</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>

	<?php elseif ( 'replies' === $active_tab ) : ?>
		<!-- Pending Replies -->
		<div class="jetonomy-tab-content">
			<?php if ( empty( $pending_replies ) ) : ?>
				<?php
				jetonomy_admin_empty_state(
					array(
						'variant' => 'success',
						'icon'    => 'yes-alt',
						'title'   => __( 'Queue is clear', 'jetonomy' ),
						/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
						'body'    => sprintf( __( 'No %s are waiting on moderation right now.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ),
					)
				);
				?>
			<?php else : ?>
				<?php
				jetonomy_admin_table(
					array(
						'columns'   => array(
							'content' => array(
								'label'   => __( 'Content', 'jetonomy' ),
								'primary' => true,
							),
							'author'  => array(
								'label' => __( 'Author', 'jetonomy' ),
								'width' => 'm',
							),
							'parent'  => array(
								'label' => \Jetonomy\jetonomy_label( 'topic' ),
								'width' => 'l',
							),
							'date'    => array(
								'label' => __( 'Date', 'jetonomy' ),
								'width' => 'm',
							),
							'actions' => array(
								'label' => __( 'Actions', 'jetonomy' ),
								'width' => 'xl',
							),
						),
						'rows'      => $pending_replies,
						'row_attrs' => static function ( $r ): array {
							return array(
								'data-type' => 'reply',
								'data-id'   => (int) $r->id,
							);
						},
						'cell'      => static function ( $r, string $key ) use ( $held_notes ): void {
							switch ( $key ) {
								case 'content':
									echo '<p class="description jetonomy-content-preview">' . esc_html( wp_trim_words( wp_strip_all_tags( $r->content ?? '' ), 30 ) ) . '</p>';
									if ( isset( $held_notes['reply'][ (int) $r->id ] ) ) {
										echo '<p class="description jetonomy-held-note">' . esc_html( $held_notes['reply'][ (int) $r->id ] ) . '</p>';
									}
									break;
								case 'author':
									echo esc_html( \Jetonomy\Author::for_display( (int) $r->author_id, $r )['name'] );
									break;
								case 'parent':
									echo esc_html( $r->post_title ?? '#' . $r->post_id );
									break;
								case 'date':
									echo esc_html( \Jetonomy\time_ago( (string) $r->created_at ) );
									break;
								case 'actions':
									?>
									<span class="jt-row-actions">
										<button type="button" class="button button-primary button-small jetonomy-moderate-btn" data-action="approve" data-type="reply" data-id="<?php echo absint( $r->id ); ?>"><?php esc_html_e( 'Approve', 'jetonomy' ); ?></button>
										<button type="button" class="button button-small jetonomy-moderate-btn" data-action="spam" data-type="reply" data-id="<?php echo absint( $r->id ); ?>"><?php esc_html_e( 'Spam', 'jetonomy' ); ?></button>
										<button type="button" class="button button-small button-link-delete jetonomy-moderate-btn" data-action="trash" data-type="reply" data-id="<?php echo absint( $r->id ); ?>"><?php esc_html_e( 'Trash', 'jetonomy' ); ?></button>
									</span>
									<?php
									break;
							}
						},
					)
				);
				?>
				<?php if ( (int) ceil( $total_replies / $per_page ) > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<span class="displaying-num">
							<?php
							$_first = jetonomy_page_offset( $paged_replies, $per_page ) + 1;
							$_last  = min( $paged_replies * $per_page, $total_replies );
							/* translators: 1: first item number on the page, 2: last item number, 3: total item count. */
							printf( esc_html__( '%1$s&#8211;%2$s of %3$s', 'jetonomy' ), esc_html( number_format_i18n( $_first ) ), esc_html( number_format_i18n( $_last ) ), esc_html( number_format_i18n( $total_replies ) ) );
							?>
						</span>
						<?php
						$plinks = paginate_links(
							array(
								'base'    => add_query_arg(
									array(
										'tab'           => 'replies',
										'paged_replies' => '%#%',
									)
								),
								'format'  => '',
								'current' => $paged_replies,
								'total'   => (int) ceil( $total_replies / $per_page ),
								'type'    => 'array',
							)
						);
						if ( $plinks ) {
							echo '<span class="pagination-links">' . wp_kses_post( implode( ' ', $plinks ) ) . '</span>'; }
						?>
					</div>
				</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>

	<?php elseif ( 'flags' === $active_tab ) : ?>
		<!-- Flags -->
		<div class="jetonomy-tab-content">
			<?php if ( empty( $pending_flags ) ) : ?>
				<?php
				jetonomy_admin_empty_state(
					array(
						'variant' => 'success',
						'icon'    => 'yes-alt',
						'title'   => __( 'Nothing flagged', 'jetonomy' ),
						'body'    => __( 'No reports are open. The community is behaving.', 'jetonomy' ),
					)
				);
				?>
			<?php else : ?>
				<?php
				jetonomy_admin_table(
					array(
						'columns'   => array(
							'object'      => array(
								'label'   => __( 'Object', 'jetonomy' ),
								'primary' => true,
							),
							'reason'      => array(
								'label' => __( 'Reason', 'jetonomy' ),
								'width' => 'm',
							),
							'description' => array( 'label' => __( 'Description', 'jetonomy' ) ),
							'reporter'    => array(
								'label' => __( 'Reporter', 'jetonomy' ),
								'width' => 'm',
							),
							'date'        => array(
								'label' => __( 'Date', 'jetonomy' ),
								'width' => 'm',
							),
							'actions'     => array(
								'label' => __( 'Actions', 'jetonomy' ),
								'width' => 'xl',
							),
						),
						'rows'      => $pending_flags,
						'row_attrs' => static function ( $f ): array {
							return array( 'data-flag-id' => (int) $f->id );
						},
						'cell'      => static function ( $f, string $key ): void {
							switch ( $key ) {
								case 'object':
									// Link to the content being judged. Titles are
									// batch-primed in Admin::prime_flag_objects(), so
									// this costs no query per row. Falls back to the
									// old id text when the target was already deleted,
									// which is honest rather than a dead link.
									$jt_label = (string) ( $f->jt_object_title ?? '' );
									$jt_url   = (string) ( $f->jt_object_url ?? '' );
									$jt_type  = \Jetonomy\Admin\Admin::object_type_label( (string) $f->object_type );
									$jt_noun  = 'post' === $f->object_type ? 'topic' : (string) $f->object_type;
									if ( '' !== $jt_label && '' !== $jt_url ) {
										printf( '<a href="%s">%s</a><br><span class="description">%s</span>', esc_url( $jt_url ), esc_html( $jt_label ), esc_html( $jt_type ) );
									} elseif ( '' !== $jt_label ) {
										printf( '%s<br><span class="description">%s</span>', esc_html( $jt_label ), esc_html( $jt_type ) );
									} elseif ( isset( \Jetonomy\label_defaults()[ $jt_noun ] ) ) {
										echo '<span class="description">' . esc_html( \Jetonomy\Admin\Activity_List_Table::deleted_label( $jt_noun ) ) . '</span>';
									} else {
										echo '<span class="description">' . esc_html( $jt_type . ' ' . __( '(deleted)', 'jetonomy' ) ) . '</span>';
									}
									break;
								case 'reason':
									echo '<span class="jetonomy-badge jetonomy-badge--flag-' . esc_attr( $f->reason ) . '">' . esc_html( \Jetonomy\Models\Flag::reason_labels()[ $f->reason ] ?? ucfirst( str_replace( '_', ' ', $f->reason ) ) ) . '</span>';
									break;
								case 'description':
									echo esc_html( $f->description ? $f->description : '—' );
									break;
								case 'reporter':
									$reporter = get_userdata( $f->reporter_id );
									echo esc_html( $reporter ? $reporter->display_name : __( 'Deleted account', 'jetonomy' ) );
									break;
								case 'date':
									echo esc_html( \Jetonomy\time_ago( (string) $f->created_at ) );
									break;
								case 'actions':
									?>
									<span class="jt-row-actions">
										<button type="button" class="button button-small button-link-delete jetonomy-resolve-flag" data-flag-id="<?php echo absint( $f->id ); ?>" data-resolution="valid" title="<?php esc_attr_e( 'The report is right: close it and move the content to the trash.', 'jetonomy' ); ?>"><?php esc_html_e( 'Uphold and trash', 'jetonomy' ); ?></button>
										<button type="button" class="button button-small jetonomy-resolve-flag" data-flag-id="<?php echo absint( $f->id ); ?>" data-resolution="dismissed" title="<?php esc_attr_e( 'The report is wrong: close it and leave the content as it is.', 'jetonomy' ); ?>"><?php esc_html_e( 'Dismiss', 'jetonomy' ); ?></button>
									</span>
									<?php
									break;
							}
						},
					)
				);
				?>
				<?php if ( (int) ceil( $total_flags / $per_page ) > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<span class="displaying-num">
							<?php
							$_first = jetonomy_page_offset( $paged_flags, $per_page ) + 1;
							$_last  = min( $paged_flags * $per_page, $total_flags );
							/* translators: 1: first item number on the page, 2: last item number, 3: total item count. */
							printf( esc_html__( '%1$s&#8211;%2$s of %3$s', 'jetonomy' ), esc_html( number_format_i18n( $_first ) ), esc_html( number_format_i18n( $_last ) ), esc_html( number_format_i18n( $total_flags ) ) );
							?>
						</span>
						<?php
						$plinks = paginate_links(
							array(
								'base'    => add_query_arg(
									array(
										'tab'         => 'flags',
										'paged_flags' => '%#%',
									)
								),
								'format'  => '',
								'current' => $paged_flags,
								'total'   => (int) ceil( $total_flags / $per_page ),
								'type'    => 'array',
							)
						);
						if ( $plinks ) {
							echo '<span class="pagination-links">' . wp_kses_post( implode( ' ', $plinks ) ) . '</span>'; }
						?>
					</div>
				</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>

	<?php elseif ( 'banned' === $active_tab ) : ?>
		<!-- Banned Users -->
		<div class="jetonomy-tab-content">
			<?php if ( empty( $banned_users ) ) : ?>
				<?php
				jetonomy_admin_empty_state(
					array(
						'variant' => 'success',
						'icon'    => 'yes-alt',
						'title'   => __( 'No active bans', 'jetonomy' ),
						/* translators: %s: member label, lowercase (e.g. "member"). */
						'body'    => sprintf( __( 'Every %s is currently in good standing.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'member', false, true ) ),
					)
				);
				?>
			<?php else : ?>
				<?php
				jetonomy_admin_table(
					array(
						'columns'   => array(
							'user'    => array(
								'label'   => __( 'User', 'jetonomy' ),
								'primary' => true,
							),
							'type'    => array(
								'label' => __( 'Type', 'jetonomy' ),
								'width' => 'm',
							),
							'reason'  => array( 'label' => __( 'Reason', 'jetonomy' ) ),
							'expires' => array(
								'label' => __( 'Expires', 'jetonomy' ),
								'width' => 'm',
							),
							'issuer'  => array(
								'label' => __( 'Issued By', 'jetonomy' ),
								'width' => 'm',
							),
							'actions' => array(
								'label' => __( 'Actions', 'jetonomy' ),
								'width' => 'l',
							),
						),
						'rows'      => $banned_users,
						'row_attrs' => static function ( $ban ): array {
							return array( 'data-restriction-id' => (int) $ban->id );
						},
						'cell'      => static function ( $ban, string $key ): void {
							switch ( $key ) {
								case 'user':
									// An IP ban blocks an address, not the member whose row it was issued from
									// (it never restricts that account), so the row names the address.
									if ( 'ip_ban' === (string) $ban->type ) {
										echo '<code>' . esc_html( (string) $ban->reason ) . '</code>';
										break;
									}
									echo '<strong>' . esc_html( $ban->display_name ?? $ban->user_login ?? __( 'Deleted account', 'jetonomy' ) ) . '</strong>';
									break;
								case 'type':
									$jt_ban_label = match ( (string) $ban->type ) {
										'global_ban' => __( 'Global Ban', 'jetonomy' ),
										'silence'    => __( 'Silence', 'jetonomy' ),
										'ip_ban'     => __( 'IP address ban', 'jetonomy' ),
										/* translators: %s: singular space label. */
										'space_ban'  => sprintf( __( '%s ban', 'jetonomy' ), \Jetonomy\space_label() ),
										default      => (string) $ban->type, // An add-on's type: shown as stored.
									};
									echo '<span class="jetonomy-badge jetonomy-badge--ban">' . esc_html( $jt_ban_label ) . '</span>';
									break;
								case 'reason':
									// An IP ban's `reason` column holds the address, shown in the first column.
									echo esc_html( $ban->reason && 'ip_ban' !== (string) $ban->type ? $ban->reason : '—' );
									break;
								case 'expires':
									if ( $ban->expires_at ) {
										echo esc_html( human_time_diff( time(), strtotime( $ban->expires_at ) ) );
									} else {
										echo '<strong>' . esc_html__( 'Permanent', 'jetonomy' ) . '</strong>';
									}
									break;
								case 'issuer':
									$issuer = get_userdata( $ban->issued_by );
									echo esc_html( $issuer ? $issuer->display_name : __( 'System', 'jetonomy' ) );
									break;
								case 'actions':
									if ( null !== \Jetonomy\Moderation\Moderation_Permissions::lift_error( get_current_user_id(), $ban ) ) {
										break; // Lifting needs the authority that issued it.
									}
									?>
									<span class="jt-row-actions"><button type="button" class="button button-primary button-small jetonomy-unban-user" data-restriction-id="<?php echo absint( $ban->id ); ?>"><?php esc_html_e( 'Lift restriction', 'jetonomy' ); ?></button></span>
									<?php
									break;
							}
						},
					)
				);
				?>
				<?php if ( (int) ceil( $total_banned / $per_page ) > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<span class="displaying-num">
							<?php
							$_first = jetonomy_page_offset( $paged_banned, $per_page ) + 1;
							$_last  = min( $paged_banned * $per_page, $total_banned );
							/* translators: 1: first item number on the page, 2: last item number, 3: total item count. */
							printf( esc_html__( '%1$s&#8211;%2$s of %3$s', 'jetonomy' ), esc_html( number_format_i18n( $_first ) ), esc_html( number_format_i18n( $_last ) ), esc_html( number_format_i18n( $total_banned ) ) );
							?>
						</span>
						<?php
						$plinks = paginate_links(
							array(
								'base'    => add_query_arg(
									array(
										'tab'          => 'banned',
										'paged_banned' => '%#%',
									)
								),
								'format'  => '',
								'current' => $paged_banned,
								'total'   => (int) ceil( $total_banned / $per_page ),
								'type'    => 'array',
							)
						);
						if ( $plinks ) {
							echo '<span class="pagination-links">' . wp_kses_post( implode( ' ', $plinks ) ) . '</span>'; }
						?>
					</div>
				</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php
	/**
	 * Fires to render additional moderation tab content.
	 * Pro hooks its Auto-Rules tab content here.
	 *
	 * @param string $active_tab Current active tab slug.
	 */
	do_action( 'jetonomy_admin_moderation_tab_content', $active_tab );
	?>
</div>
