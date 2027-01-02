<?php
/**
 * Notifications view.
 *
 * Renders the notifications inbox with filter tabs (All / Unread / Replies /
 * Mentions / Votes / Badges), per-row mark-read + delete actions, bulk
 * selection, and "Load More" pagination at 20 rows / page. Counts displayed
 * next to each tab come from a single SUM(CASE …) query so tab labels stay
 * cheap even at 10k+ rows per user. Deep-link URLs are pre-joined into the
 * row set so the template never queries inside the foreach.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Notification;

// Auth check is handled by Template_Loader before output.
$user_id = get_current_user_id();

// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
$filter = in_array( $filter, array( 'all', 'unread', 'mentions', 'replies', 'votes', 'badges' ), true ) ? $filter : 'all';

// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
$current_page = \Jetonomy\list_page();
$page_size    = 20;
$offset       = jetonomy_page_offset( $current_page, $page_size );

$notifications = Notification::list_for_user_with_targets( $user_id, $page_size, $offset, $filter );
$counts        = Notification::counts_by_filter( $user_id );
$has_more      = count( $notifications ) === $page_size;

$base = \Jetonomy\base_url();

$crumbs = array(
	array(
		'label' => __( 'Notifications', 'jetonomy' ),
		'url'   => '',
	),
);

/*
 * Two kinds of notification, and they need different sentences.
 *
 * ACTOR-LED: somebody did something to you. The row reads
 * "<strong>Name</strong> replied to your post", so the label is a verb phrase
 * that completes the actor's sentence. "Someone" is the right fallback when
 * the actor has been deleted.
 *
 * SELF-CONTAINED: nothing did it TO you - you earned a badge, a space you
 * follow got busy, a moderator acted. These carry no actor_id, and feeding
 * them through the actor-led frame produced the fallback as a subject:
 *
 *   badge_earned     -> "Someone earned a badge"          (wrong subject: it was YOU)
 *   new_post_in_sub  -> "Someone new activity in a subscribed space"
 *   moderation       -> "Someone a moderator acted on your content"
 *   flag             -> "Someone new content flag requires review"
 *
 * Three of those four are not even grammatical. They are whole sentences and
 * are rendered without an actor prefix.
 */
$type_labels = array(
	'reply_to_post'       => sprintf( /* translators: %s: the singular label of the item (the configured noun). */ __( 'replied to your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
	'reply_to_reply'      => sprintf( /* translators: %s: the singular label of the item (the configured noun). */ __( 'replied to your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
	'mention'             => __( 'mentioned you', 'jetonomy' ),
	'vote_on_post'        => sprintf( /* translators: %s: singular topic label. */ __( 'voted on your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ),
	'accepted_answer'     => sprintf( /* translators: %s: singular reply label. */ __( 'accepted your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) ),
	'idea_status_changed' => __( 'updated your idea on the roadmap', 'jetonomy' ),
	/* translators: %s: singular space label. */
	'new_post_in_sub'     => sprintf( __( 'New activity in one of the %s you follow', 'jetonomy' ), \Jetonomy\space_label( true, true ) ),
	'moderation'          => __( 'A moderator acted on your content', 'jetonomy' ),
	'badge_earned'        => __( 'You earned a badge', 'jetonomy' ),
	'reaction'            => __( 'reacted to what you wrote', 'jetonomy' ),
	/* translators: %s: plural space label, lowercase. */
	'join_request'        => sprintf( __( 'asked to join one of your %s', 'jetonomy' ), \Jetonomy\space_label( true, true ) ),
	'join_request_result' => __( 'Your request to join was answered', 'jetonomy' ),
	'flag_resolved'       => __( 'A moderator reviewed your report', 'jetonomy' ),
	// Not emitted any more (reports reach staff as 'moderation'); kept so rows
	// older versions wrote still read as a sentence.
	'flag'                => __( 'New content flag requires review', 'jetonomy' ),
);

/**
 * Types whose label is a complete sentence and must not take an actor prefix.
 *
 * @var array<int,string>
 */
$self_contained_types = array( 'new_post_in_sub', 'moderation', 'badge_earned', 'flag', 'join_request_result', 'flag_resolved' );

// Icon shown in the row's circle when a notification has no actor at all
// (system events: a flag needing review, an aggregated vote roll-up). Keyed
// to $type_labels above — keep the two in step when a type is added. Every
// slug here has a matching SVG in assets/icons/.
$type_icons = array(
	'reply_to_post'       => 'message-circle',
	'reply_to_reply'      => 'message-circle',
	'mention'             => 'user',
	'vote_on_post'        => 'chevron-up',
	'accepted_answer'     => 'check-circle',
	'idea_status_changed' => 'lightbulb',
	'new_post_in_sub'     => 'bell',
	'moderation'          => 'shield',
	'badge_earned'        => 'award',
	'flag'                => 'flag',
	'flag_resolved'       => 'check-circle',
	'join_request'        => 'users',
	'join_request_result' => 'users',
);

$filter_tabs = array(
	'all'      => __( 'All', 'jetonomy' ),
	'unread'   => __( 'Unread', 'jetonomy' ),
	'replies'  => \Jetonomy\jetonomy_label( 'reply', true ),
	'mentions' => __( 'Mentions', 'jetonomy' ),
	'votes'    => __( 'Votes', 'jetonomy' ),
);
// Badges notifications are only ever produced by the Pro custom-badges extension,
// so the tab would always be empty for a free-only site — only show it with Pro active.
if ( defined( 'JETONOMY_PRO_VERSION' ) ) {
	$filter_tabs['badges'] = __( 'Badges', 'jetonomy' );
}

$empty_copy = array(
	'all'      => array( __( 'No notifications yet', 'jetonomy' ), sprintf( /* translators: 1: plural member label; 2: plural topic label. */ __( 'When %1$s reply to your %2$s or mention you, those updates land here.', 'jetonomy' ) /* jt-terms-ok: 'reply' is the verb here; nouns come from labels */, \Jetonomy\jetonomy_label( 'member', true, true ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ),
	'unread'   => array( __( "You're all caught up!", 'jetonomy' ), __( 'Nothing new since you last checked. Switch to All to see your history.', 'jetonomy' ) ),
	'replies'  => array( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'No %s yet', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true, true ) ), sprintf( /* translators: 1: plural reply label; 2: plural topic label; 3: plural reply label, lowercase. */ __( '%1$s to your %2$s and %3$s will show up here.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', true ), \Jetonomy\jetonomy_label( 'topic', true, true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ) ),
	'mentions' => array( __( 'No mentions yet', 'jetonomy' ), __( 'When someone @-mentions you, you\'ll see it here.', 'jetonomy' ) ),
	'votes'    => array( __( 'No votes yet', 'jetonomy' ), sprintf( /* translators: %s: plural topic label. */ __( 'Upvotes on your %s will appear here.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', true, true ) ) ),
	'badges'   => array( __( 'No badges yet', 'jetonomy' ), __( 'Earn badges by contributing to the community.', 'jetonomy' ) ),
);

// Settings deep-link points at the existing notification-preferences block on
// the Edit Profile page so we don't ship a parallel settings surface.
$settings_url = \Jetonomy\get_profile_action_url( 'notification-settings', get_current_user_id() );
?>
<?php \Jetonomy\Template_Loader::breadcrumb( $crumbs ); ?>

<div class="jt-two-col">
<main>
	<?php \Jetonomy\Template_Loader::breadcrumb_in_main(); ?>
	<div class="jt-notifications-head">
		<h1 class="jt-page-title"><?php esc_html_e( 'Notifications', 'jetonomy' ); ?></h1>
		<div class="jt-notifications-head__actions">
			<?php if ( $counts['unread'] > 0 ) : ?>
				<button type="button" class="jt-btn jt-btn-ghost jt-btn-sm jt-mark-all-read"
					data-jt-mark-all-read
					data-wp-on--click="actions.markAllNotifsRead"
					aria-label="<?php esc_attr_e( 'Mark all notifications as read', 'jetonomy' ); ?>">
					<?php esc_html_e( 'Mark all as read', 'jetonomy' ); ?>
				</button>
			<?php endif; ?>
			<a href="<?php echo esc_url( $settings_url ); ?>" class="jt-btn jt-btn-ghost jt-btn-sm" aria-label="<?php esc_attr_e( 'Notification settings', 'jetonomy' ); ?>">
				<?php esc_html_e( 'Settings', 'jetonomy' ); ?>
			</a>
		</div>
	</div>

	<?php
	/** This action is documented in templates/partials/header.php */
	\Jetonomy\render_action( 'jetonomy_notifications_prompt', 'page' );
	?>

	<nav class="jt-notif-tabs" aria-label="<?php esc_attr_e( 'Filter notifications', 'jetonomy' ); ?>">
		<?php
		foreach ( $filter_tabs as $tab_slug => $tab_label ) :
			$tab_url   = 'all' === $tab_slug
				? remove_query_arg( array( 'filter', 'pg', 'paged' ) )
				: add_query_arg( array( 'filter' => $tab_slug ), remove_query_arg( array( 'pg', 'paged' ) ) );
			$tab_count = $counts[ $tab_slug ] ?? 0;
			$is_active = $filter === $tab_slug;
			$tab_class = 'jt-notif-tab';
			if ( $is_active ) {
				$tab_class .= ' is-active';
			}
			?>
			<a href="<?php echo esc_url( $tab_url ); ?>"
				class="<?php echo esc_attr( $tab_class ); ?>"
				data-jt-notif-tab="<?php echo esc_attr( $tab_slug ); ?>"
				<?php echo 'unread' === $tab_slug ? 'data-jt-unread-host="jt-notif-tab__count"' : ''; ?>
				<?php echo $is_active ? 'aria-current="page"' : ''; ?>>
				<span class="jt-notif-tab__label"><?php echo esc_html( $tab_label ); ?></span>
				<?php if ( $tab_count > 0 ) : ?>
					<span class="jt-notif-tab__count"><?php echo esc_html( number_format_i18n( $tab_count ) ); ?></span>
				<?php endif; ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<?php if ( empty( $notifications ) ) : ?>
		<?php
		[ $empty_title, $empty_desc ] = $empty_copy[ $filter ] ?? $empty_copy['all'];
		\Jetonomy\Template_Loader::partial(
			'empty-state',
			array(
				'icon'        => 'empty-notifications',
				'message'     => $empty_title,
				'description' => $empty_desc,
			)
		);
		?>
	<?php else : ?>

		<div class="jt-notif-bulkbar" data-jt-notif-bulkbar hidden>
			<label class="jt-notif-bulkbar__selectall">
				<input type="checkbox" data-jt-notif-selectall data-wp-on--change="actions.toggleNotifSelectAll">
				<span><?php esc_html_e( 'Select all on page', 'jetonomy' ); ?></span>
			</label>
			<span class="jt-notif-bulkbar__count" data-jt-notif-selected-count>0</span>
			<div class="jt-notif-bulkbar__actions">
				<button type="button" class="jt-btn jt-btn-ghost jt-btn-sm" data-jt-notif-bulk="mark_read" data-wp-on--click="actions.bulkNotifs">
					<?php esc_html_e( 'Mark read', 'jetonomy' ); ?>
				</button>
				<button type="button" class="jt-btn jt-btn-ghost jt-btn-sm jt-btn-danger" data-jt-notif-bulk="delete" data-wp-on--click="actions.bulkNotifs">
					<?php esc_html_e( 'Delete', 'jetonomy' ); ?>
				</button>
			</div>
		</div>

		<?php
		// One load for every actor's profile + avatar on the page.
		\Jetonomy\Avatar::prime( array_map( array( \Jetonomy\Models\Notification::class, 'shown_actor' ), $notifications ) );
		?>
		<div class="jt-card jt-card-flush jt-notif-list" data-jt-notif-list>
			<?php foreach ( $notifications as $notif ) : ?>
				<?php
				// actor_anonymous is the source of truth for masking — set at
				// notification-creation time from the reply/post's is_anonymous
				// flag (Notifier::create_and_maybe_email / Mentions::notify).
				// Gating get_userdata() on it (rather than deriving from the
				// message text) stops the real author's avatar/name/name-link
				// leaking beside an "Anonymous replied…" message.
				$jt_notif_anon = ! empty( $notif->actor_anonymous );
				$jt_shown      = \Jetonomy\Models\Notification::shown_actor( $notif );
				$actor         = $jt_shown ? get_userdata( $jt_shown ) : null;
				$actor_name    = $jt_notif_anon ? __( 'Anonymous', 'jetonomy' ) : ( $actor ? \Jetonomy\user_display_name( $actor ) : __( 'Someone', 'jetonomy' ) );
				$action_label  = ! empty( $notif->message )
					? $notif->message
					: ( $type_labels[ $notif->type ] ?? $notif->type );
				$time_ago      = \Jetonomy\time_ago( (string) $notif->created_at );

				// Build link to the relevant object using pre-joined slug columns.
				$notif_url = $base;
				if ( 'post' === $notif->object_type && ! empty( $notif->post_slug ) && ! empty( $notif->space_slug ) ) {
					$notif_url = \Jetonomy\route_url( 'post', $notif->space_slug, $notif->post_slug );
				} elseif ( 'reply' === $notif->object_type && ! empty( $notif->reply_post_slug ) && ! empty( $notif->reply_space_slug ) ) {
					$notif_url = \Jetonomy\reply_permalink( (string) $notif->reply_space_slug, (string) $notif->reply_post_slug, (int) $notif->object_id );
				} elseif ( 'badge' === $notif->object_type ) {
					$badge_user = get_userdata( (int) $notif->user_id );
					if ( $badge_user ) {
						// Deep-link to the profile's badges section (#jt-badges anchor,
						// rendered by Pro's custom-badges extension) so an "earned a
						// badge" notification lands on the achievement, not the profile
						// top. Degrades to the profile root when no badges section is
						// present (e.g. free-only site).
						$notif_url = \Jetonomy\get_profile_action_url( 'badges', (int) $badge_user->ID );
					}
				} elseif ( 'space' === $notif->object_type && 'join_request' === $notif->type ) {
					// Shared resolver, so the link on this page, the link in the
					// email, and the link in the bell dropdown are one decision.
					$jr_url = \Jetonomy\join_request_url_for(
						(int) $notif->user_id,
						\Jetonomy\Models\Space::find( (int) $notif->object_id )
					);
					if ( '' !== $jr_url ) {
						$notif_url = $jr_url;
					}
				} else {
					// Anything else (e.g. Pro DM 'message'/'conversation') routes
					// through the shared resolver + its jetonomy_notification_deep_link
					// filter, so Pro object types link correctly instead of home.
					$resolved = \Jetonomy\notification_deep_link( (string) $notif->object_type, (int) $notif->object_id );
					if ( '' !== $resolved ) {
						$notif_url = $resolved;
					}
				}

				$row_class = 'jt-notif-item';
				if ( ! $notif->is_read ) {
					$row_class .= ' unread';
				}
				?>
				<div class="<?php echo esc_attr( $row_class ); ?>"
					data-wp-key="notif-<?php echo esc_attr( (int) $notif->id ); ?>"
					data-jt-notif-id="<?php echo esc_attr( (int) $notif->id ); ?>"
					data-jt-notif-read="<?php echo esc_attr( $notif->is_read ? '1' : '0' ); ?>">
					<label class="jt-notif-item__select" aria-label="<?php esc_attr_e( 'Select notification', 'jetonomy' ); ?>">
						<input type="checkbox" class="jt-notif-cb" data-jt-notif-cb data-wp-on--change="actions.updateNotifSelection" value="<?php echo esc_attr( (int) $notif->id ); ?>">
					</label>
					<a href="<?php echo esc_url( $notif_url ); ?>" class="jt-notif-item__link">
						<?php
						// The circle never renders a literal "?" — that reads as
						// broken, and it fired on EVERY system notification (flag
						// review, vote roll-up), which carry no actor by design.
						// Same contract get_user_link() already sets for unknown
						// authors: a silhouette for a masked person, and a
						// type icon where there is genuinely nobody to show.
						if ( $actor ) :
							?>
							<?php // The shared avatar partial: a member with a photo shows it here too, initials only without one. ?>
							<span class="jt-notif-avatar jt-flex-shrink-0" aria-hidden="true">
								<?php
								\Jetonomy\Template_Loader::partial(
									'avatar',
									array(
										'user_id' => (int) $actor->ID,
										'size'    => 30,
										'class'   => 'jt-avatar-sm',
									)
								);
								?>
							</span>
						<?php elseif ( $jt_notif_anon || in_array( $notif->type, \Jetonomy\Models\Notification::SOMEONE_TYPES, true ) ) : ?>
							<span class="jt-avatar jt-avatar-anon jt-avatar-sm jt-flex-shrink-0" aria-hidden="true">
								<?php jetonomy_echo_icon( 'user', 18 ); ?>
							</span>
						<?php else : ?>
							<span class="jt-avatar jt-avatar-system jt-avatar-sm jt-flex-shrink-0" aria-hidden="true">
								<?php jetonomy_echo_icon( $type_icons[ $notif->type ] ?? 'bell', 16 ); ?>
							</span>
						<?php endif; ?>
						<div class="jt-notif-body">
							<div class="jt-notif-text" dir="auto">
								<?php if ( ! empty( $notif->message ) ) : ?>
									<?php echo esc_html( $notif->message ); ?>
								<?php elseif ( in_array( (string) $notif->type, $self_contained_types, true ) ) : ?>
									<?php // Whole sentence - no actor, no prefix. ?>
									<?php echo esc_html( $action_label ); ?>
								<?php else : ?>
									<strong><?php echo esc_html( $actor_name ); ?></strong>
									<?php echo esc_html( $action_label ); ?>
								<?php endif; ?>
							</div>
							<div class="jt-notif-time">
								<?php
								/* translators: %s: human-readable time difference. */
								echo esc_html( $time_ago );
								?>
							</div>
						</div>
						<?php if ( ! $notif->is_read ) : ?>
							<span class="jt-notif-dot" aria-label="<?php esc_attr_e( 'Unread', 'jetonomy' ); ?>"></span>
						<?php endif; ?>
					</a>
					<div class="jt-notif-item__menu" data-jt-notif-menu>
						<button type="button" class="jt-notif-item__menu-trigger" data-jt-notif-menu-trigger data-wp-on--click="actions.toggleNotifMenu"
							aria-haspopup="true" aria-expanded="false"
							aria-label="<?php esc_attr_e( 'Notification actions', 'jetonomy' ); ?>">
							<?php jetonomy_echo_icon( 'more-horizontal', 18 ); ?>
						</button>
						<ul class="jt-notif-item__menu-list" role="menu" hidden>
							<?php if ( ! $notif->is_read ) : ?>
								<li role="none">
									<button type="button" role="menuitem" data-jt-notif-action="mark_read" data-wp-on--click="actions.markNotifRead">
										<?php esc_html_e( 'Mark as read', 'jetonomy' ); ?>
									</button>
								</li>
							<?php endif; ?>
							<li role="none">
								<button type="button" role="menuitem" data-jt-notif-action="delete" data-wp-on--click="actions.deleteNotif" class="jt-notif-menu-danger">
									<?php esc_html_e( 'Delete', 'jetonomy' ); ?>
								</button>
							</li>
						</ul>
					</div>
				</div>
			<?php endforeach; ?>
		</div>

		<?php
		\Jetonomy\Template_Loader::partial(
			'pagination',
			array(
				'has_more'  => $has_more,
				'param_key' => 'pg',
				'target'    => '.jt-notif-list',
			)
		);
		?>
	<?php endif; ?>
</main>

<?php \Jetonomy\Template_Loader::partial( 'sidebar', array( 'space' => null ) ); ?>
</div>
