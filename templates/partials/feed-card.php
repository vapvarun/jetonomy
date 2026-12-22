<?php
/**
 * Feed card partial — renders a Feed-space post inline as a social-feed
 * card with the full body visible, no click-through required to read.
 * The title is omitted from the visible header on purpose (it's auto-
 * derived from the body for short-form posts and would just duplicate
 * the first line); the full post page still uses the title for SEO and
 * deep links via the timestamp anchor below.
 *
 * @package Jetonomy
 *
 * @var object $post       Post row from \Jetonomy\Models\Post::list_*().
 * @var bool   $has_unread Whether the viewer has unread replies.
 */

defined( 'ABSPATH' ) || exit;

$display = \Jetonomy\Author::for_display( (int) $post->author_id, $post );
// Anonymous-posting leak-audit fix: role pill / online status must never be
// derived from the raw author_id when the display identity is masked, or
// "Anonymous [Admin]" / an online dot de-anonymizes the real author.
$jt_is_masked = (int) $display['id'] !== (int) $post->author_id;
$profile      = \Jetonomy\Models\UserProfile::find_by_user( (int) $post->author_id );
$space        = \Jetonomy\Models\Space::find( (int) $post->space_id );
$has_unread   = isset( $has_unread ) ? (bool) $has_unread : \Jetonomy\post_is_unread( $post );
$post_url     = \Jetonomy\route_url( 'post', ( $space->slug ?? '' ), $post->slug );
$time_ago     = \Jetonomy\post_card_time( $post, 'feed' );
$viewer_id    = get_current_user_id();
$viewer_vote  = $viewer_id ? \Jetonomy\Models\Vote::get_user_vote( $viewer_id, 'post', (int) $post->id ) : null;

// Seed the score into the Interactivity store so the vote button's data-wp-text
// binding updates live on click, as post-card.php does.
if ( function_exists( 'wp_interactivity_state' ) ) {
	wp_interactivity_state( 'jetonomy', array( 'postScores' => array( (int) $post->id => (int) $post->vote_score ) ) );
}

$author_name = '' !== $display['name'] ? $display['name'] : __( 'Anonymous', 'jetonomy' );
?>
<article class="jt-feed-card" data-jt-key="post-<?php echo absint( $post->id ); ?>" data-wp-interactive="jetonomy">
	<header class="jt-feed-card-head">
		<?php
		// Trusted, fully-escaped plugin markup (incl. Lucide SVG avatar). Echo direct.
		echo \Jetonomy\get_user_link( (int) $display['id'], 'jt-avatar-md', 36, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="jt-feed-card-meta">
			<?php if ( '' !== $display['url'] ) : ?>
				<a class="jt-feed-card-author" href="<?php echo esc_url( $display['url'] ); ?>"><?php echo esc_html( $author_name ); ?></a>
			<?php else : ?>
				<?php // Deleted/anonymous author: plain text, not an empty-href link (which would reload the page on click). ?>
				<span class="jt-feed-card-author"><?php echo esc_html( $author_name ); ?></span>
			<?php endif; ?>
			<?php
			$jt_role = \Jetonomy\get_space_role_label( (int) $post->author_id, (int) $post->space_id );
			if ( ! $jt_is_masked && null !== $jt_role ) :
				$jt_role_label = ( 'admin' === $jt_role )
					? __( 'Admin', 'jetonomy' )
					: __( 'Mod', 'jetonomy' );
				?>
				<span class="jt-role-pill jt-role-pill--<?php echo esc_attr( $jt_role ); ?>"><?php echo esc_html( $jt_role_label ); ?></span>
			<?php endif; ?>
			<?php
			\Jetonomy\Template_Loader::partial(
				'post-badges',
				array(
					'post'  => $post,
					'space' => $space,
				)
			);
			?>
			<a class="jt-feed-card-time" href="<?php echo esc_url( $post_url ); ?>">
				<?php
				/* translators: %s: human-readable time difference. */
				echo esc_html( $time_ago );
				?>
			</a>
		</div>
	</header>

	<div class="jt-feed-card-body" dir="auto">
		<?php echo wp_kses_post( jetonomy_format_content( (string) $post->content ) ); ?>
	</div>

	<footer class="jt-feed-card-foot">
		<?php if ( jetonomy_space_allows_voting( $space ) ) : ?>
			<?php // "may actually vote here", not just "allows voting": a Read-grant admits without granting the vote, and the server 403s it. ?>
			<?php $jt_own_post = $viewer_id && (int) $post->author_id === $viewer_id; // Your own post takes no vote. ?>
			<?php $jt_vote_gid = wp_unique_id( 'jt-votes-post-' . absint( $post->id ) . '-' ); ?>
		<span class="jt-feed-votes"<?php echo jetonomy_vote_group_attrs( $jt_vote_gid ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>>
			<?php if ( ! $jt_own_post && jetonomy_viewer_can_vote( $space ) ) : ?>
		<button type="button"
			class="jt-feed-act <?php echo 1 === $viewer_vote ? esc_attr( 'voted' ) : ''; ?>"
			aria-pressed="<?php echo 1 === $viewer_vote ? 'true' : 'false'; ?>"
			data-wp-on--click="actions.voteUp"
			data-post-id="<?php echo absint( $post->id ); ?>"
				<?php echo jetonomy_vote_attrs( 'up', 1 === $viewer_vote ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>>
				<?php jetonomy_echo_icon( 'chevron-up', 16 ); ?>
			<span class="n jt-feed-act-n" id="<?php echo esc_attr( $jt_vote_gid ); ?>-n" data-wp-text="state.postScores.<?php echo absint( $post->id ); ?>"><?php echo esc_html( (int) $post->vote_score ); ?></span>
		</button>
				<?php // Downvote — keep both directions available (respect negative voices). ?>
		<button type="button"
			class="jt-feed-act <?php echo -1 === $viewer_vote ? esc_attr( 'voted' ) : ''; ?>"
			aria-pressed="<?php echo -1 === $viewer_vote ? 'true' : 'false'; ?>"
			data-wp-on--click="actions.voteDown"
			data-post-id="<?php echo absint( $post->id ); ?>"
				<?php echo jetonomy_vote_attrs( 'down', -1 === $viewer_vote ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>>
				<?php jetonomy_echo_icon( 'chevron-down', 16 ); ?>
		</button>
			<?php elseif ( is_user_logged_in() ) : ?>
				<?php jetonomy_vote_denied_control( (int) $post->vote_score, 16, $space, $jt_own_post, $jt_vote_gid . '-n' ); ?>
			<?php else : ?>
				<?php // Guest: inert score, no clickable control the server would refuse. The group names the score. ?>
		<span class="jt-feed-act">
			<span aria-hidden="true"><?php jetonomy_echo_icon( 'chevron-up', 16 ); ?></span>
			<span class="n jt-feed-act-n" id="<?php echo esc_attr( $jt_vote_gid ); ?>-n"><?php echo esc_html( (int) $post->vote_score ); ?></span>
		</span>
			<?php endif; ?>
		</span>
		<?php endif; ?>

		<a class="jt-feed-act" href="<?php echo esc_url( $post_url . '#replies' ); ?>"
			aria-label="<?php printf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ esc_attr__( 'View %s', 'jetonomy' ), esc_attr( \Jetonomy\jetonomy_label( 'reply', true, true ) ) ); ?>">
			<?php jetonomy_echo_icon( 'message-circle', 16 ); ?>
			<span class="jt-feed-act-n"><?php echo esc_html( (int) $post->reply_count ); ?></span>
			<?php if ( $has_unread ) : ?>
				<span class="jt-unread-pill" aria-label="<?php printf( /* translators: %s: plural reply label. */ esc_attr__( 'You have unread %s', 'jetonomy' ), esc_attr( \Jetonomy\jetonomy_label( 'reply', true, true ) ) ); ?>"><?php esc_html_e( 'New', 'jetonomy' ); ?></span>
			<?php endif; ?>
		</a>
		<?php \Jetonomy\echo_topic_views( $post ); ?>

		<a class="jt-feed-act jt-feed-act-permalink" href="<?php echo esc_url( $post_url ); ?>">
			<?php echo esc_html( sprintf( /* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */ __( 'View %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic', false, true ) ) ); ?>
		</a>
	</footer>
</article>
