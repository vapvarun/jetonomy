<?php
/**
 * Post card partial.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;
$display = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
// Anonymous-posting leak-audit fix: role pill must never be derived from the
// raw author_id when the display identity is masked, or "Anonymous [Admin]"
// de-anonymizes the real author.
$jt_is_masked = (int) $display['id'] !== (int) $post->author_id;
$profile      = \Jetonomy\Models\UserProfile::find_by_user( (int) $post->author_id );
$space        = \Jetonomy\Models\Space::find( (int) $post->space_id );
// `has_unread` overrides the viewer's primed read state (prime_post_cards() + post_is_unread()).
// Boolean signal - pill text reads "New" regardless of how many.
$has_unread = isset( $has_unread ) ? (bool) $has_unread : \Jetonomy\post_is_unread( $post );
// 1.5.0: the My Bookmarks page passes show_bookmark_toggle so each card
// offers a one-click "Remove bookmark" — the bookmarks list was otherwise a
// dead end (no way to manage the very bookmarks it exists to show).
// show_space: lists that mix spaces (bookmarks, tag, drafts) name each topic's space.
$show_bookmark_toggle = isset( $show_bookmark_toggle ) ? (bool) $show_bookmark_toggle : false;
$show_space           = isset( $show_space ) ? (bool) $show_space : false;
$initials             = '' !== $display['name'] ? strtoupper( mb_substr( $display['name'], 0, 2 ) ) : '??';
$trust                = $profile ? (int) $profile->trust_level : 0;
$post_url             = \Jetonomy\route_url( 'post', ( $space->slug ?? '' ), $post->slug );
$time_ago             = \Jetonomy\post_card_time( $post, 'list' );
$tags                 = \Jetonomy\Models\Tag::list_for_post( (int) $post->id );
$viewer_id            = get_current_user_id();
$viewer_vote          = $viewer_id ? \Jetonomy\Models\Vote::get_user_vote( $viewer_id, 'post', (int) $post->id ) : null;

// Seed this card's score into the Interactivity store so the vote buttons'
// `data-wp-text` binding renders the right number and updates optimistically on
// click. wp_interactivity_state() merges recursively, so each card in a listing
// contributes its own key without clobbering the others.
if ( function_exists( 'wp_interactivity_state' ) ) {
	wp_interactivity_state( 'jetonomy', array( 'postScores' => array( (int) $post->id => (int) $post->vote_score ) ) );
}

// Resolve prefix color from space settings.
$prefix_name  = $post->prefix ?? null;
$prefix_color = null;
if ( $prefix_name && $space ) {
	$space_settings_pf = \Jetonomy\Models\Space::get_settings( (int) $space->id );
	$prefix_list       = $space_settings_pf['prefixes'] ?? array();
	foreach ( $prefix_list as $pfx ) {
		if ( ( $pfx['name'] ?? '' ) === $prefix_name ) {
			$prefix_color = $pfx['color'] ?? null;
			break;
		}
	}
}
?>
<div class="jt-row <?php echo $post->is_sticky ? esc_attr( 'pinned' ) : ''; ?>"
	data-jt-key="post-<?php echo absint( $post->id ); ?>"
	data-wp-interactive="jetonomy">
	<?php if ( jetonomy_space_allows_voting( $space ) ) : ?>
		<?php $jt_vote_gid = wp_unique_id( 'jt-votes-post-' . absint( $post->id ) . '-' ); ?>
		<div class="jt-votes"<?php echo jetonomy_vote_group_attrs( $jt_vote_gid ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>>
			<?php // Not "is logged in" - "may actually vote here". A Read-grant rule admits without granting the vote, and your own topic takes no vote. ?>
			<?php $jt_own_post = $viewer_id && (int) $post->author_id === $viewer_id; ?>
			<?php if ( ! $jt_own_post && jetonomy_viewer_can_vote( $space ) ) : ?>
				<button type="button" class="jt-v-btn <?php echo 1 === $viewer_vote ? esc_attr( 'voted' ) : ''; ?>"
					aria-pressed="<?php echo 1 === $viewer_vote ? 'true' : 'false'; ?>"
					data-wp-on--click="actions.voteUp"
					data-post-id="<?php echo absint( $post->id ); ?>"
					<?php echo jetonomy_vote_attrs( 'up', 1 === $viewer_vote ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>><?php jetonomy_echo_icon( 'chevron-up', 14 ); ?></button>
				<span class="jt-v-num" id="<?php echo esc_attr( $jt_vote_gid ); ?>-n" data-wp-text="state.postScores.<?php echo absint( $post->id ); ?>"><?php echo (int) $post->vote_score; ?></span>
				<button type="button" class="jt-v-btn <?php echo -1 === $viewer_vote ? esc_attr( 'voted' ) : ''; ?>"
					aria-pressed="<?php echo -1 === $viewer_vote ? 'true' : 'false'; ?>"
					data-wp-on--click="actions.voteDown"
					data-post-id="<?php echo absint( $post->id ); ?>"
					<?php echo jetonomy_vote_attrs( 'down', -1 === $viewer_vote ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>><?php jetonomy_echo_icon( 'chevron-down', 14 ); ?></button>
			<?php elseif ( is_user_logged_in() ) : ?>
				<?php // Logged in but not allowed to vote here: say why, same as the single topic page. ?>
				<?php jetonomy_vote_denied_control( (int) $post->vote_score, 14, $space, $jt_own_post, $jt_vote_gid . '-n' ); ?>
			<?php else : ?>
				<span class="jt-v-btn" aria-hidden="true"><?php jetonomy_echo_icon( 'chevron-up', 14 ); ?></span>
				<span class="jt-v-num" id="<?php echo esc_attr( $jt_vote_gid ); ?>-n"><?php echo (int) $post->vote_score; ?></span>
				<span class="jt-v-btn" aria-hidden="true"><?php jetonomy_echo_icon( 'chevron-down', 14 ); ?></span>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<div class="jt-row-main">
		<?php
		// The row is not one big <a>. The title link is the
		// stretched anchor (CSS positions ::before to cover the whole row),
		// so child <a> elements (tags, mentions) remain clickable without
		// nested-anchor invalid markup. The whole row stays clickable.
		?>
		<a class="jt-row-title jt-row-title-link" href="<?php echo esc_url( $post_url ); ?>">
			<?php
			\Jetonomy\Template_Loader::partial(
				'post-badges',
				array(
					'post'  => $post,
					'space' => $space ?? null,
				)
			);
			?>
			<?php if ( $prefix_name ) : ?>
				<span class="jt-prefix"
				<?php
				if ( $prefix_color ) :
					?>
					style="--jt-pfx:<?php echo esc_attr( $prefix_color ); ?>"<?php endif; ?>><?php echo esc_html( $prefix_name ); ?></span>
			<?php endif; ?>
			<?php if ( $space && 'ideas' === ( $space->type ?? '' ) ) : ?>
				<?php jetonomy_render_idea_status_pill( (string) ( $post->idea_status ?? '' ) ); ?>
			<?php elseif ( $space && 'qa' === ( $space->type ?? '' ) ) : ?>
				<?php if ( ! empty( $post->accepted_reply_id ) ) : ?>
					<span class="jt-qa-pill jt-qa-pill-answered"><?php jetonomy_echo_icon( 'check-circle', 12 ); ?> <?php esc_html_e( 'Answered', 'jetonomy' ); ?></span>
				<?php elseif ( empty( $post->is_sticky ) ) : // A pinned notice waits for nobody. ?>
					<span class="jt-qa-pill jt-qa-pill-needs-answer"><?php esc_html_e( 'Needs answer', 'jetonomy' ); ?></span>
				<?php endif; ?>
			<?php endif; ?>
			<span dir="auto"><?php echo esc_html( jetonomy_post_title_or_excerpt( $post ) ); ?></span>
			<?php if ( $has_unread ) : ?>
				<span class="jt-unread-pill" aria-label="<?php printf( /* translators: %s: plural reply label. */ esc_attr__( 'You have unread %s', 'jetonomy' ), esc_attr( \Jetonomy\jetonomy_label( 'reply', true, true ) ) ); ?>">
					<?php esc_html_e( 'New', 'jetonomy' ); ?>
				</span>
			<?php endif; ?>
		</a>
		<div class="jt-row-sub">
			<?php echo esc_html( '' !== $display['name'] ? $display['name'] : __( 'Anonymous', 'jetonomy' ) ); ?>
			<?php if ( $show_space && $space ) : ?>
				<a class="jt-row-space" href="<?php echo esc_url( \Jetonomy\route_url( 'space', $space->slug ) ); ?>" dir="auto"><?php echo esc_html( $space->title ); ?></a>
			<?php endif; ?>
			<?php
			// 1.4.0 G3: render role pill (Admin / Mod) when this user holds a
			// privileged role IN THIS POST'S SPACE. Reads the warmed cache
			// populated by the parent view — see space.php / single-post.php.
			$jt_role = \Jetonomy\get_space_role_label( (int) $post->author_id, (int) $post->space_id );
			if ( ! $jt_is_masked && null !== $jt_role ) :
				$jt_role_label = ( 'admin' === $jt_role )
					? __( 'Admin', 'jetonomy' )
					: __( 'Mod', 'jetonomy' );
				?>
				<span class="jt-role-pill jt-role-pill--<?php echo esc_attr( $jt_role ); ?>">
					<?php echo esc_html( $jt_role_label ); ?>
				</span>
			<?php endif; ?>
			<?php
			// 1.4.1 byline cleanup: trust-level number removed. Trust progress
			// stays on the user profile + hover-card surfaces.
			?>
			<?php foreach ( $tags as $post_tag ) : ?>
				<?php
				// 1.4.0 C.4 fix: tags are now anchors to /community/tag/:slug/
				// instead of inert <span> elements. CSS selectors stay
				// `.jt-tag` so existing styles still apply (the `<a>` carries
				// the same class).
				$jt_tag_url = \Jetonomy\route_url( 'tag', rawurlencode( (string) $post_tag->slug ) );
				?>
				<a class="jt-tag" href="<?php echo esc_url( $jt_tag_url ); ?>"><?php echo esc_html( $post_tag->name ); ?></a>
			<?php endforeach; ?>
			<?php \Jetonomy\echo_topic_views( $post ); ?>
		</div>
	</div>
	<div class="jt-row-stat">
		<div class="jt-row-stat-n"><?php echo (int) $post->reply_count; ?></div>
		<div class="jt-row-stat-l"><?php echo esc_html( \Jetonomy\count_noun( (int) $post->reply_count, 'reply' ) ); ?></div>
	</div>
	<div class="jt-row-stat">
		<div class="jt-row-time">
			<?php
			/* translators: %s: human-readable time difference. */
			echo esc_html( $time_ago );
			?>
		</div>
	</div>
	<?php if ( $show_bookmark_toggle ) : ?>
		<button type="button"
			class="jt-act jt-bookmark-toggle bookmarked"
			data-wp-on--click="actions.toggleBookmark"
			data-post-id="<?php echo absint( $post->id ); ?>"
			data-bookmarked="1"
			aria-pressed="true"
			data-bookmark-context="list"
			title="<?php esc_attr_e( 'Remove bookmark', 'jetonomy' ); ?>"
			aria-label="<?php esc_attr_e( 'Remove bookmark', 'jetonomy' ); ?>">
			<?php jetonomy_echo_icon( 'bookmark', 16 ); ?>
		</button>
	<?php endif; ?>
</div>
