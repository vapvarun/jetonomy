<?php
/**
 * Notification dispatcher.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Notifications;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Notification;
use Jetonomy\Models\Subscription;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\UserProfile;
use Jetonomy\Permissions\Permission_Engine;
use Jetonomy\Adapters\Adapter_Registry;
use function Jetonomy\now;

class Notifier {

	/** Days an email unsubscribe link stays valid. */
	private const UNSUB_TTL_DAYS = 60;

	/** Types whose email is on when no stored default exists (see default_email()). */
	private const EMAIL_ON_WHEN_UNSET = array( 'message', 'join_request_result' );

	/**
	 * Every placeholder an email subject or body may use. Settings > Email lists
	 * these, and send_email_notification() fills each one for every type.
	 */
	public const EMAIL_PLACEHOLDERS = array( '{site}', '{user}', '{message}', '{type}', '{url}', '{post_title}', '{actor_display_name}', '{reply_excerpt}', '{space_title}' );

	public function __construct() {
		$this->register_hooks();
	}

	/**
	 * Expiry (unix timestamp) for a freshly-minted unsubscribe link.
	 *
	 * @return int
	 */
	public static function unsubscribe_expiry(): int {
		return time() + self::UNSUB_TTL_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Signed, time-limited token for an email unsubscribe link. The expiry is
	 * part of the signed payload, so a recipient cannot extend their own link.
	 *
	 * @param int    $user_id User the link belongs to.
	 * @param string $type    Notification type (or 'mention').
	 * @param int    $expires Expiry unix timestamp (from unsubscribe_expiry()).
	 * @return string
	 */
	public static function unsubscribe_token( int $user_id, string $type, int $expires ): string {
		return wp_hash( $user_id . ':' . $type . ':' . $expires . ':unsubscribe' );
	}

	/**
	 * Verify an unsubscribe token.
	 *
	 * Every link must carry a signed expiry. A non-expiring token is not accepted: it was
	 * a bearer credential with no lifetime, so anyone who ever saw one of those emails - a
	 * shared inbox, a forwarded message, a mail archive - could unsubscribe that member
	 * forever. Such a link fails closed; those members can still unsubscribe from their
	 * notification settings, or from any newer email.
	 *
	 * @param int    $user_id User id from the URL.
	 * @param string $type    Notification type from the URL.
	 * @param string $token   Token from the URL.
	 * @param int    $expires Expiry timestamp from the URL.
	 * @return bool
	 */
	public static function verify_unsubscribe( int $user_id, string $type, string $token, int $expires ): bool {
		if ( $expires <= 0 ) {
			return false; // Unsigned link - not honoured.
		}

		if ( time() > $expires ) {
			return false; // Link has expired.
		}

		return hash_equals( self::unsubscribe_token( $user_id, $type, $expires ), $token );
	}

	/**
	 * Single source of truth for the default subject + body shipped with each
	 * notification type. Both the activation seeder (which pre-populates the
	 * `jetonomy_email_templates` option for the `verification_reminder` row,
	 * because the cron needs SOMETHING to render before the admin saves an
	 * override) AND the Settings → Notifications "Reset to default" button
	 * read from this map, so the strings can never drift between the two
	 * sites.
	 *
	 * Blank fields: send_email_notification() sends these when a field is blank, so the
	 * placeholder Settings > Email shows is what goes out, whether the owner
	 * clears the field or clicks Reset (which writes the same template in).
	 *
	 * Bodies use the documented placeholder set: {site}, {user}, {message},
	 * {type}, {url}, plus the 1.3.6 enriched placeholders {post_title},
	 * {actor_display_name}, {reply_excerpt}, {space_title}. Don't add new
	 * placeholders here without a matching substitution in
	 * send_email_notification().
	 *
	 * @param string $type Notification type key (must match the
	 *                     sanitize_email_templates() allowlist).
	 * @return array{subject: string, body: string} Empty pair on unknown type.
	 */
	public static function get_default_template( string $type ): array {
		$topic    = \Jetonomy\jetonomy_label( 'topic', false, true );
		$reply    = \Jetonomy\jetonomy_label( 'reply', false, true );
		$defaults = array(
			'user_welcome'           => array(
				'subject' => __( '[{site}] Welcome to the community', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\nWelcome to {site}. Your account is ready. Jump in and introduce yourself, ask a question, or browse the latest discussions.\n\n{message}", 'jetonomy' ),
			),
			'reply_by_email_refused' => array(
				'subject' => sprintf( /* translators: %s: singular reply label, lowercase; {site} is replaced before sending. */ __( '[{site}] Your emailed %s was not posted', 'jetonomy' ), $reply ),
				'body'    => __( "Hi {user},\n\n{message}\n\nNothing was posted, so you can open the discussion and try again there if it still applies.", 'jetonomy' ),
			),
			'reply_to_post'          => array(
				'subject' => sprintf( /* translators: %s: singular topic or reply label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( '[{site}] {actor_display_name} replied to your %s', 'jetonomy' ), $topic ),
				'body'    => sprintf( /* translators: %s: the singular Reply label, lowercase; {user} and {message} are replaced before sending. */ __( "Hi {user},\n\n{message}\n\nOpen the discussion to read the full %s and join the conversation.", 'jetonomy' ), $reply ),
			),
			// Email-only variant of reply_to_post for members who follow the topic but did not start it.
			'reply_in_followed'      => array(
				'subject' => __( '[{site}] {actor_display_name} replied in {post_title}', 'jetonomy' ),
				'body'    => sprintf( /* translators: %s: singular topic label, lowercase; {user} and {message} are replaced before sending. */ __( "Hi {user},\n\n{message}\n\nYou get this email because you follow this %s.", 'jetonomy' ), $topic ),
			),
			'reply_to_reply'         => array(
				'subject' => sprintf( /* translators: %s: singular topic or reply label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( '[{site}] {actor_display_name} replied to your %s', 'jetonomy' ), $reply ),
				'body'    => __( "Hi {user},\n\n{message}\n\nClick through to read the full thread.", 'jetonomy' ),
			),
			'mention'                => array(
				'subject' => __( '[{site}] You were mentioned by {actor_display_name}', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\n{message}\n\nOpen the discussion to respond.", 'jetonomy' ),
			),
			'accepted_answer'        => array(
				'subject' => __( '[{site}] Your answer was accepted', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\n{message}\n\nNice work. Your reputation just went up.", 'jetonomy' ),
			),
			'idea_status_changed'    => array(
				'subject' => __( '[{site}] Your idea was updated', 'jetonomy' ),
				'body'    => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( "Hi {user},\n\n{message}\n\nThanks for sharing your idea. Open the %s to see the latest updates.", 'jetonomy' ), $topic ),
			),
			'new_post_in_sub'        => array(
				'subject' => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( '[{site}] New %s in {space_title}', 'jetonomy' ), $topic ),
				'body'    => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( "Hi {user},\n\n{message}\n\nOpen the %s to read more.", 'jetonomy' ), $topic ),
			),
			'badge_earned'           => array(
				'subject' => __( '[{site}] You earned a new badge', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\n{message}\n\nKeep contributing to unlock more.", 'jetonomy' ),
			),
			// Sent by Pro's Site announcements; {message} is "Announcement: <title>".
			'announcement'           => array(
				'subject' => __( '[{site}] {message}', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\n{message}\n\nOpen the community to read the full announcement.", 'jetonomy' ),
			),
			'vote_on_post'           => array(
				'subject' => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( '[{site}] Your %s received a vote', 'jetonomy' ), $topic ),
				'body'    => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( "Hi {user},\n\n{message}\n\nOpen the %s to see the discussion.", 'jetonomy' ), $topic ),
			),
			'reaction'               => array(
				'subject' => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( '[{site}] Someone reacted to your %s', 'jetonomy' ), $topic ),
				'body'    => sprintf( /* translators: %s: singular topic label, lowercase; {site} and the other {tokens} are replaced before sending. */ __( "Hi {user},\n\n{message}\n\nOpen the %s to see the discussion.", 'jetonomy' ), $topic ),
			),
			'flag_resolved'          => array(
				'subject' => __( '[{site}] Your report was reviewed', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\n{message}\n\nThanks for helping keep {site} healthy.", 'jetonomy' ),
			),
			'moderation'             => array(
				'subject' => __( '[{site}] A moderator reviewed your content', 'jetonomy' ),
				// jt-terms-ok: "reply" is the verb here, not the noun.
				'body'    => __( "Hi {user},\n\n{message}\n\nIf you think this was a mistake, reply to a moderator in the community.", 'jetonomy' ),
			),
			// Email-only variant of moderation for the staff alert about a new report.
			'flag_created'           => array(
				'subject' => __( '[{site}] New report needs review', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\n{message}\n\nOpen the moderation queue to review it.", 'jetonomy' ),
			),
			'join_request'           => array(
				/* translators: %s: the singular space label; {site} is replaced with the site name before sending. */
				'subject' => sprintf( __( '[{site}] New %s join request', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
				'body'    => __( "Hi {user},\n\n{message}\n\nReview the request and approve or decline it.", 'jetonomy' ),
			),
			'verification'           => array(
				'subject' => __( '[{site}] Confirm your email to finish signing up', 'jetonomy' ),
				'body'    => __( 'Thanks for joining {site}. Confirm your email to finish creating your account.', 'jetonomy' ),
			),
			'join_request_result'    => array(
				/* translators: %s: the singular space label; {site} is replaced with the site name before sending. */
				'subject' => sprintf( __( '[{site}] Your %s join request was answered', 'jetonomy' ), \Jetonomy\space_label( false, true ) ),
				'body'    => __( "Hi {user},\n\n{message}.", 'jetonomy' ),
			),
			'verification_reminder'  => array(
				'subject' => __( '[{site}] Confirm your email to finish signing up', 'jetonomy' ),
				'body'    => __( "Hi {user},\n\nWe noticed you haven't confirmed your email yet at {site}. Click the link below to verify your account and start participating.\n\nThis link expires in 24 hours.", 'jetonomy' ),
			),
		);

		return $defaults[ $type ] ?? array(
			'subject' => '',
			'body'    => '',
		);
	}

	/**
	 * The accent colour every Jetonomy email uses.
	 *
	 * One definition, because there were two: the shell resolved the owner's
	 * `accent_color` while the verification email hard-coded #3B82F6 - so the
	 * one email a new member is guaranteed to see was the one that ignored the
	 * site's colour.
	 *
	 * The default is #0073aa, matching the Appearance tab. The token layer
	 * treats that value as the "owner has not chosen an accent" sentinel, so an
	 * owner who never picked a colour gets a site and emails that agree.
	 *
	 * @param string $type Notification type, passed to the filter.
	 * @return string Hex colour.
	 */
	private static function accent_color( string $type = '' ): string {
		$settings = get_option( 'jetonomy_settings', array() );

		/**
		 * Filter the accent color used in the email header accent-bar and CTA.
		 * Default reads from settings `accent_color`, falls back to #0073aa.
		 *
		 * @param string $accent Hex color.
		 * @param string $type   Notification type.
		 */
		return (string) apply_filters( 'jetonomy_email_accent_color', \Jetonomy\Settings::accent_color( (array) $settings ), $type );
	}

	/**
	 * Send the email-confirmation message to a user who just signed up
	 * while `require_email_verification` was on.
	 *
	 * Static because callers (Auth_Controller) don't need an instance —
	 * the welcome flow is stateless. Subject + body are wrapped in the
	 * standard email template so customer branding (logo, footer text,
	 * accent color) all carry over from Jetonomy → Settings → Email.
	 *
	 * @param int    $user_id Newly-created user.
	 * @param string $token   Plain (un-hashed) verification token; goes into the link.
	 */
	public static function send_verification_email( int $user_id, string $token ): void {
		// Subject, intro and layout in the new member's language, not the site's or the admin's who triggered a resend.
		\Jetonomy\in_user_locale(
			$user_id,
			static function () use ( $user_id, $token ): void {
				self::send_verification_email_in_locale( $user_id, $token );
			}
		);
	}

	/**
	 * The body of send_verification_email(), run inside the recipient's locale.
	 *
	 * @param int    $user_id Newly-created user.
	 * @param string $token   Plain verification token.
	 */
	private static function send_verification_email_in_locale( int $user_id, string $token ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return;
		}

		$verify_url = add_query_arg(
			array(
				'user_id' => $user_id,
				'token'   => rawurlencode( $token ),
			),
			rest_url( 'jetonomy/v1/auth/verify-email' )
		);

		$site_name    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ); // decode-ok: site name for the plain-text email and subject; the HTML part prints it with esc_html().
		$display_name = $user->display_name ? $user->display_name : $user->user_login;

		// The owner may edit the subject and the intro sentence (Settings >
		// Emails, type "verification"); the link, button and expiry note are
		// fixed so an edit can never break verification.
		$tpl          = (array) ( get_option( 'jetonomy_email_templates', array() )['verification'] ?? array() );
		$placeholders = array(
			'{site}' => $site_name,
			'{user}' => $display_name,
		);
		$defaults     = self::get_default_template( 'verification' );
		$subject      = strtr( '' !== (string) ( $tpl['subject'] ?? '' ) ? (string) $tpl['subject'] : $defaults['subject'], $placeholders );
		$intro        = strtr( '' !== (string) ( $tpl['body'] ?? '' ) ? (string) $tpl['body'] : $defaults['body'], $placeholders );

		$plain = sprintf(
			/* translators: 1: display name, 2: the intro sentence, 3: verification link. */
			__( "Hi %1\$s,\n\n%2\$s\n\n%3\$s\n\nThis link expires in 24 hours.\n\nIf you didn't sign up, you can ignore this email.", 'jetonomy' ),
			$display_name,
			$intro,
			$verify_url
		);

		ob_start();
		?>
		<p style="margin:0 0 16px;">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: display name */
					__( 'Hi %s,', 'jetonomy' ),
					$display_name
				)
			);
			?>
		</p>
		<p style="margin:0 0 16px;">
			<?php
			echo esc_html( $intro );
			?>
		</p>
		<p style="margin:24px 0;">
			<a href="<?php echo esc_url( $verify_url ); ?>" style="display:inline-block;background:<?php echo esc_attr( self::accent_color( 'verification' ) ); ?>;color:#fff;text-decoration:none;padding:12px 24px;border-radius:6px;font-weight:600;">
				<?php esc_html_e( 'Confirm email', 'jetonomy' ); ?>
			</a>
		</p>
		<p style="margin:0 0 16px;color:#6B7280;font-size:14px;">
			<?php esc_html_e( 'This link expires in 24 hours.', 'jetonomy' ); ?>
		</p>
		<p style="margin:0 0 16px;color:#6B7280;font-size:14px;">
			<?php esc_html_e( "If you didn't sign up, you can ignore this email.", 'jetonomy' ); ?>
		</p>
		<?php
		$html = (string) ob_get_clean();

		// Route through the registered Email_Adapter (same path as the rest of
		// the notifier — see send_email_notification() at line 659). Earlier
		// versions reached for an undefined `jetonomy_get_email_adapter()`
		// helper and fell back to direct wp_mail(), bypassing any Pro
		// Mailgun / SES / Postmark adapter that might be registered.
		$adapter = Adapter_Registry::get_email();
		if ( $adapter ) {
			$adapter->send(
				$user->user_email,
				$subject,
				$html,
				$plain,
				array( 'Content-Type: text/html; charset=UTF-8' )
			);
			return;
		}

		// No email adapter at all (defensive — wp-mail-adapter is registered
		// at boot in init_defaults()). Fall back to wp_mail so the
		// verification reminder still has a chance of going out.
		wp_mail(
			$user->user_email,
			$subject,
			$html,
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}

	private function register_hooks(): void {
		// Post created — notify space subscribers
		add_action( 'jetonomy_after_create_post', array( $this, 'on_post_created' ), 10, 2 );

		// Reply created — notify post author + subscribers
		add_action( 'jetonomy_after_create_reply', array( $this, 'on_reply_created' ), 10, 2 );

		// Background fan-out handlers — fired from Action Scheduler (or the
		// WP-Cron fallback) when a subscriber set is too large to notify inline
		// in the create request. Same callbacks the inline path uses.
		add_action( 'jetonomy_fanout_post_subscribers', array( $this, 'fanout_post_subscribers' ), 10, 3 );
		add_action( 'jetonomy_fanout_reply_subscribers', array( $this, 'fanout_reply_subscribers' ), 10, 3 );

		// Reply submitted by email (Reply-by-Email Pro extension fires this).
		// Nothing in free listened before, so emailed replies were silently lost.
		add_action( 'jetonomy_create_reply_from_email', array( $this, 'on_reply_from_email' ), 10, 4 );

		// Vote received — notify content author
		add_action( 'jetonomy_after_vote', array( $this, 'on_vote' ), 10, 4 );

		// Reply accepted — notify reply author
		add_action( 'jetonomy_reply_accepted', array( $this, 'on_reply_accepted' ), 10, 2 );

		// Idea roadmap status changed — notify idea author
		add_action( 'jetonomy_idea_status_changed', array( $this, 'on_idea_status_changed' ), 10, 4 );

		// Trust level changed
		add_action( 'jetonomy_trust_level_changed', array( $this, 'on_trust_change' ), 10, 3 );

		// Moderator action on content
		add_action( 'jetonomy_content_moderated', array( $this, 'on_content_moderated' ), 10, 4 );

		// Flag created — notify moderators
		add_action( 'jetonomy_flag_created', array( $this, 'on_flag_created' ), 10, 2 );

		// Report closure — tell the reporter (neutrally) their flag was reviewed.
		add_action( 'jetonomy_after_resolve_flag', array( $this, 'on_flag_resolved' ), 10, 2 );

		// First reaction on a post/reply — notify the author once (fired by Pro
		// reactions only on the 0->1 transition, so no per-reaction spam).
		add_action( 'jetonomy_pro_first_reaction', array( $this, 'on_first_reaction' ), 10, 3 );

		// Custom badge earned (fired by Pro) - same door as a trust-level promotion,
		// so it gets the preference gate, the email and the community payload.
		add_action( 'jetonomy_pro_badge_earned', array( $this, 'on_badge_earned' ), 10, 3 );

		// The door for a notification raised by Jetonomy Pro (private messages):
		// preferences, block gate, push + host contract, email.
		add_action( 'jetonomy_deliver_notification', array( $this, 'deliver' ), 10, 6 );

		// Join request — notify space admins
		add_action( 'jetonomy_join_request_created', array( $this, 'on_join_request' ), 10, 3 );
		add_action( 'jetonomy_join_request_approved', array( $this, 'on_join_request_approved' ), 10, 3 );
		add_action( 'jetonomy_join_request_denied', array( $this, 'on_join_request_denied' ), 10, 3 );

		// New user registered through the Login block — branded welcome email.
		// Intentionally registered at priority 20 so integrators can short-
		// circuit earlier and swap in their own welcome without double-sending.
		add_action( 'jetonomy_user_registered', array( $this, 'on_user_registered' ), 20, 1 );
	}

	/**
	 * Create a forum reply from an inbound email.
	 *
	 * The Reply-by-Email Pro extension fires `jetonomy_create_reply_from_email`
	 * after it parses + validates an inbound message, but nothing in free
	 * listened, so emailed replies were silently discarded. This mirrors the
	 * REST controller's canonical post-create side-effects: row creation via
	 * Reply::create() (counters + content_plain handled there), the
	 * `jetonomy_after_create_reply` action (notifications and @mentions).
	 *
	 * @param int    $post_id Forum post ID.
	 * @param int    $user_id Author user ID.
	 * @param string $content Sanitized reply content.
	 * @param string $source  Origin marker (e.g. 'reply_by_email').
	 */
	public function on_reply_from_email( int $post_id, int $user_id, string $content, string $source = '' ): void {
		if ( $post_id <= 0 || $user_id <= 0 || '' === trim( $content ) ) {
			return;
		}

		/*
		 * The gates the REST reply path enforces, which this path had none of.
		 *
		 * A valid reply token proves WHO is replying and nothing else. Without
		 * this a banned member could keep posting for as long as they held any
		 * notification email, and emailed replies landed on closed posts and
		 * into archived spaces (even with correctly
		 * signed requests, so the signature check does not stop them).
		 *
		 * Reply::create() has no gate of its own, so this is the last point at
		 * which anything can say no.
		 */
		$post = \Jetonomy\Models\Post::find( $post_id );
		if ( ! $post ) {
			return;
		}

		$created = \Jetonomy\Permissions\Content_Gate::create_reply( $user_id, $post, $content );
		if ( is_wp_error( $created ) && 'jetonomy_create_failed' !== $created->get_error_code() ) {
			$this->tell_sender_reply_refused( $user_id, $post, $created );
		}
	}

	/**
	 * One email telling the member why their emailed reply was not posted.
	 *
	 * The inbound webhook has already answered "handled", so without this the
	 * reply vanished silently. The email carries no reply token (only reply
	 * notifications get a Reply-To), so an auto-responder cannot loop back in.
	 *
	 * @param int       $user_id Sender.
	 * @param object    $post    Topic they replied to.
	 * @param \WP_Error $reason  Why it was refused.
	 */
	private function tell_sender_reply_refused( int $user_id, object $post, \WP_Error $reason ): void {
		$space = \Jetonomy\Models\Space::find( (int) $post->space_id );
		// A topic the sender can no longer read is not linked or named.
		$readable = \Jetonomy\Permissions\Permission_Engine::can_read_post( $user_id, $post );
		$message  = sprintf(
			/* translators: 1: singular reply label; 2: the reason it was refused. */
			__( 'Your %1$s sent by email was not posted. %2$s', 'jetonomy' ),
			\Jetonomy\jetonomy_label( 'reply', false, true ),
			$reason->get_error_message()
		);
		self::send_email_notification(
			$user_id,
			'reply_by_email_refused',
			$message,
			'',
			0,
			$readable && $space ? \Jetonomy\route_url( 'post', $space->slug, $post->slug ) : \Jetonomy\base_url() . '/',
			array( 'post_title' => $readable ? (string) $post->title : '' )
		);
	}

	/**
	 * Branded welcome email for members who sign up through the Login block.
	 * Uses the `user_welcome` notification type so admins can override the
	 * subject + body in Settings → Email → Email Templates.
	 *
	 * @param int $user_id
	 */
	public function on_user_registered( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || ! $user->user_email ) {
			return;
		}

		$site    = get_bloginfo( 'name' );
		$message = sprintf(
			/* translators: 1: display name, 2: site name */
			__( 'Welcome to %2$s, %1$s. Your account is ready. Jump into the community to introduce yourself, ask a question, or browse existing discussions.', 'jetonomy' ),
			$user->display_name,
			$site
		);

		$this->send_email_notification(
			$user_id,
			'user_welcome',
			$message,
			'user',
			$user_id,
			\Jetonomy\base_url() . '/'
		);
	}

	/**
	 * Notify up to this many subscribers inline in the create request; beyond
	 * it the fan-out is deferred to the background queue so the author's write
	 * returns fast.
	 */
	private const FANOUT_INLINE_MAX = 25;

	/**
	 * Subscribers notified per background run, so a post in a 5,000-member space is about 20 runs. Each one only
	 * records the notification and queues its email and push (those send in their own jobs), so a run stays well
	 * inside a PHP time limit; the next batch is queued from the last user id until the list is exhausted.
	 */
	private const FANOUT_BATCH = 250;

	/**
	 * Queue a fan-out batch off the request path: Action Scheduler first (the
	 * background-jobs standard), WP-Cron when AS is absent or refuses.
	 *
	 * The return value is load-bearing: false means nothing was queued, and
	 * the caller then runs the batch inline rather than dropping it.
	 *
	 * @param string $hook Action hook name.
	 * @param array  $args Positional args passed to the callback.
	 * @return bool True when the batch is queued.
	 */
	private function enqueue_fanout( string $hook, array $args ): bool {
		return \Jetonomy\Queue::async_once( $hook, $args );
	}

	/**
	 * Walk one object's subscribers in FANOUT_BATCH steps, calling $notify for
	 * each user id. After a full batch the rest is queued as the next run; if
	 * nothing can be queued it carries on inline, so no subscriber is skipped.
	 *
	 * @param string   $object_type 'space' or 'post'.
	 * @param int      $object_id   Object id.
	 * @param int      $after       Last user id already notified.
	 * @param string   $hook        Hook that runs the next batch.
	 * @param array    $hook_args   Leading args for that hook (the cursor is appended).
	 * @param callable $notify      fn( int $user_id ): void.
	 */
	private function fanout_batches( string $object_type, int $object_id, int $after, string $hook, array $hook_args, callable $notify, object $topic ): void {
		do {
			// One row past the batch tells whether more remain, so the chain never ends on an empty run.
			$batch = Subscription::get_subscribers( $object_type, $object_id, $after, self::FANOUT_BATCH + 1 );
			$more  = count( $batch ) > self::FANOUT_BATCH;
			$batch = array_slice( $batch, 0, self::FANOUT_BATCH );
			// A subscriber who cannot read the topic (left a private space, never
			// joined a hidden one, or the topic is private) hears nothing of it.
			foreach ( Permission_Engine::readers_among( $topic, $batch ) as $user_id ) {
				$notify( $user_id );
			}
			if ( ! $more ) {
				return;
			}
			$after = (int) end( $batch );
		} while ( ! $this->enqueue_fanout( $hook, array_merge( $hook_args, array( $after ) ) ) );
	}

	/**
	 * Members @mentioned in a topic or reply, keyed by user id. Mentions::notify_for()
	 * sends them the mention notice, so the other create notices skip them.
	 *
	 * @param object $content Post or reply row.
	 * @return array<int,true>
	 */
	private static function mentioned_in( object $content ): array {
		return array_fill_keys( array_map( 'intval', \Jetonomy\Mentions::extract_user_ids( (string) ( $content->content ?? '' ) ) ), true );
	}

	/**
	 * Notify space subscribers when a new post is created.
	 *
	 * Small spaces fan out inline (instant); larger ones defer to the background
	 * queue so a post into a big space never blocks the author's write request.
	 */
	public function on_post_created( int $post_id, int $space_id ): void {
		$post = Post::find( $post_id );
		if ( ! $post || 'publish' !== ( $post->status ?? '' ) ) {
			return;
		}

		\Jetonomy\Mentions::notify_for( 'post', $post_id );

		if ( Subscription::count_subscribers( 'space', $space_id ) > self::FANOUT_INLINE_MAX
			&& $this->enqueue_fanout( 'jetonomy_fanout_post_subscribers', array( $post_id, $space_id ) ) ) {
			return;
		}

		$this->fanout_post_subscribers( $post_id, $space_id );
	}

	/**
	 * Fan out the new-post notification to every space subscriber.
	 *
	 * Runs inline for small spaces and from Action Scheduler for large ones; the
	 * body is identical either way, so the notifications produced are the same.
	 */
	public function fanout_post_subscribers( int $post_id, int $space_id, int $after = 0 ): void {
		$post = Post::find( $post_id );
		if ( ! $post || 'publish' !== ( $post->status ?? '' ) ) {
			return;
		}

		$space = Space::find( $space_id );
		/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
		$space_name = $space ? $space->title : sprintf( __( 'the %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
		$actor_id   = (int) $post->author_id;
		$post_url   = $this->get_post_url( $post );
		// Actor is the post author; an anonymous post must not leak the real
		// author via the notification row's actor_id (avatar/name/profile).
		$is_anon = (bool) ( $post->is_anonymous ?? false );
		// Someone @mentioned in the topic already has the mention notice.
		$told = self::mentioned_in( $post );

		$notify = function ( int $sub_user_id ) use ( $actor_id, $post_id, $space_name, $post, $post_url, $is_anon, $told ): void {
			if ( $sub_user_id === $actor_id || isset( $told[ $sub_user_id ] ) ) {
				return;
			}
			self::create_and_maybe_email(
				$sub_user_id,
				$actor_id,
				'new_post_in_sub',
				'post',
				$post_id,
				sprintf(
					/* translators: 1: singular topic label, lowercase, 2: space name, 3: topic title */
					__( 'New %1$s in %2$s: %3$s', 'jetonomy' ),
					\Jetonomy\jetonomy_label( 'topic', false, true ),
					$space_name,
					\Jetonomy\short_title( (string) $post->title )
				),
				$post_url,
				array(),
				$is_anon
			);
		};

		$this->fanout_batches( 'space', $space_id, $after, 'jetonomy_fanout_post_subscribers', array( $post_id, $space_id ), $notify, $post );
	}

	/**
	 * Notify when someone replies to a post.
	 *
	 * Single-recipient notifications (post author, parent-reply author) always
	 * fire inline. The subscriber fan-out runs inline for small threads and
	 * defers to the background queue for large ones so a reply on a hot thread
	 * never blocks the replier's write.
	 */
	public function on_reply_created( int $reply_id, int $post_id ): void {
		$reply = Reply::find( $reply_id );
		$post  = Post::find( $post_id );
		// Held, spam or trashed replies announce nothing; approval re-fires the
		// create hook once the reply is live.
		if ( ! $reply || ! $post || 'publish' !== ( $reply->status ?? '' ) ) {
			return;
		}

		\Jetonomy\Mentions::notify_for( 'reply', $reply_id );

		$actor_id  = (int) $reply->author_id;
		$reply_url = $this->get_reply_url( $post, $reply_id );
		$is_anon   = (bool) ( $reply->is_anonymous ?? false );
		// One notice per person per reply: a mention wins over every notice below.
		$told = self::mentioned_in( $reply );

		// 1. Notify post author (if not the replier), unless they unfollowed their own topic.
		if ( (int) $post->author_id !== $actor_id && ! isset( $told[ (int) $post->author_id ] )
			&& ! \Jetonomy\Models\Subscription::has_unfollowed_own_topic( (int) $post->author_id, $post_id ) ) {
			self::create_and_maybe_email(
				(int) $post->author_id,
				$actor_id,
				'reply_to_post',
				'reply',
				$reply_id,
				sprintf(
					/* translators: 1: replier display name, 2: singular topic label, lowercase, 3: topic title. */
					__( '%1$s replied to your %2$s "%3$s"', 'jetonomy' ),
					\Jetonomy\Author::for_display( $actor_id, $reply )['name'] ?: __( 'Someone', 'jetonomy' ),
					\Jetonomy\jetonomy_label( 'topic', false, true ),
					\Jetonomy\short_title( (string) $post->title )
				),
				$reply_url,
				array(),
				$is_anon
			);
		}

		// 2. Notify parent reply author (reply-to-reply) — single recipient.
		if ( ! empty( $reply->parent_id ) ) {
			$parent_reply = Reply::find( (int) $reply->parent_id );
			// A private reply the parent commenter may not read is refused by
			// create_and_maybe_email()'s read check (1.9.0 private-reply gate).
			if ( $parent_reply && (int) $parent_reply->author_id !== $actor_id
				&& (int) $parent_reply->author_id !== (int) $post->author_id // Told by branch 1.
				&& ! isset( $told[ (int) $parent_reply->author_id ] ) ) {
				self::create_and_maybe_email(
					(int) $parent_reply->author_id,
					$actor_id,
					'reply_to_reply',
					'reply',
					$reply_id,
					sprintf(
						/* translators: 1: replier display name, 2: post title. */
						__( '%1$s replied to your comment in "%2$s"', 'jetonomy' ),
						\Jetonomy\Author::for_display( $actor_id, $reply )['name'] ?: __( 'Someone', 'jetonomy' ),
						\Jetonomy\short_title( (string) $post->title )
					),
					$reply_url,
					array(),
					$is_anon
				);
			}
		}

		// 3. Notify post subscribers — inline for small threads, deferred for large.
		// Private replies never fan out (1.9.0): the audience is the topic
		// author (branch 1), who was already notified. Subscribers would only
		// receive a link to a tombstone.
		if ( ! empty( $reply->is_private ) ) {
			return;
		}
		if ( Subscription::count_subscribers( 'post', $post_id ) > self::FANOUT_INLINE_MAX
			&& $this->enqueue_fanout( 'jetonomy_fanout_reply_subscribers', array( $reply_id, $post_id ) ) ) {
			return;
		}

		$this->fanout_reply_subscribers( $reply_id, $post_id );
	}

	/**
	 * Fan out the reply notification to post subscribers (excluding the replier
	 * and the post author, who are notified directly). Inline for small threads,
	 * from Action Scheduler for large ones; identical body either way.
	 */
	public function fanout_reply_subscribers( int $reply_id, int $post_id, int $after = 0 ): void {
		$reply = Reply::find( $reply_id );
		$post  = Post::find( $post_id );
		// Re-checked here: the reply may have been made private after the job was queued.
		if ( ! $reply || ! $post || 'publish' !== ( $reply->status ?? '' ) || ! empty( $reply->is_private ) ) {
			return;
		}

		$actor_id  = (int) $reply->author_id;
		$reply_url = $this->get_reply_url( $post, $reply_id );
		$is_anon   = (bool) ( $reply->is_anonymous ?? false );
		// Already told by on_reply_created(): anyone mentioned, and the parent reply's author.
		$told = self::mentioned_in( $reply );
		if ( ! empty( $reply->parent_id ) ) {
			$parent_reply = Reply::find( (int) $reply->parent_id );
			if ( $parent_reply ) {
				$told[ (int) $parent_reply->author_id ] = true;
			}
		}

		$notify = function ( int $sub_user_id ) use ( $actor_id, $reply_id, $reply, $post, $reply_url, $is_anon, $told ): void {
			if ( $sub_user_id === $actor_id || $sub_user_id === (int) $post->author_id || isset( $told[ $sub_user_id ] ) ) {
				return;
			}
			self::create_and_maybe_email(
				$sub_user_id,
				$actor_id,
				'reply_to_post',
				'reply',
				$reply_id,
				sprintf(
					/* translators: 1: replier display name, 2: post title. */
					__( '%1$s replied in "%2$s"', 'jetonomy' ),
					\Jetonomy\Author::for_display( $actor_id, $reply )['name'] ?: __( 'Someone', 'jetonomy' ),
					\Jetonomy\short_title( (string) $post->title )
				),
				$reply_url,
				// A follower did not start the topic: not "replied to your topic".
				array( 'email_template' => 'reply_in_followed' ),
				$is_anon
			);
		};

		$this->fanout_batches( 'post', $post_id, $after, 'jetonomy_fanout_reply_subscribers', array( $reply_id, $post_id ), $notify, $post );
	}

	/**
	 * Notify when content gets voted on — batches votes within the last hour.
	 */
	public function on_vote( string $object_type, int $object_id, int $voter_id, int $value = 1 ): void {
		// Only an upvote earns the author a "voted on your post" notification.
		// Downvotes (-1) and vote removals (0) must not ping the author with an
		// encouraging-sounding message. Default 1 keeps legacy 3-arg callers safe.
		// A removal still corrects an existing grouped notice (below).
		$is_upvote = $value >= 1;

		$content_url = '';
		if ( 'post' === $object_type ) {
			$obj = Post::find( $object_id );
			if ( ! $obj || (int) $obj->author_id === $voter_id ) {
				return;
			}
			$author_id   = (int) $obj->author_id;
			$title       = '"' . \Jetonomy\short_title( (string) $obj->title ) . '"';
			$content_url = $this->get_post_url( $obj );
		} elseif ( 'reply' === $object_type ) {
			$obj = Reply::find( $object_id );
			if ( ! $obj || (int) $obj->author_id === $voter_id ) {
				return;
			}
			$author_id = (int) $obj->author_id;
			$title     = sprintf( /* translators: %s: the singular Reply label, lowercase. */ __( 'your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) );
			$parent    = $obj->post_id ? Post::find( (int) $obj->post_id ) : null;
			if ( $parent ) {
				$content_url = $this->get_post_url( $parent );
			}
		} else {
			return;
		}

		// An upvote groups into a notice from the last hour. A removal corrects
		// the latest notice however old it is, or "3 people voted" outlives the votes.
		$since    = $is_upvote ? gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) : '1970-01-01 00:00:00';
		$existing = Notification::find_recent_for_object( $author_id, 'vote_on_post', $object_type, $object_id, $since );

		if ( ! $is_upvote && ! $existing ) {
			return;
		}

		if ( $existing ) {
			// Update existing — show current total vote count.
			$vote_count = \Jetonomy\Models\Vote::count_voters( $object_type, $object_id );

			// Nobody left (every vote taken back): the notice goes, rather than
			// telling the author "0 people voted".
			if ( $vote_count < 1 ) {
				Notification::delete_for_user( $author_id, array( (int) $existing->id ) );
				return;
			}

			$message = sprintf(
				// translators: 1: vote count, 2: content title.
				_n( '%1$d person voted on %2$s', '%1$d people voted on %2$s', $vote_count, 'jetonomy' ),
				$vote_count,
				$title
			);

			// Only a new vote brings the notice back to the top; a removal just corrects it.
			Notification::update(
				(int) $existing->id,
				$is_upvote ? array(
					'message'    => $message,
					'created_at' => now(),
				) : array( 'message' => $message )
			);
		} else {
			// Create new notification via email-aware path.
			self::create_and_maybe_email(
				$author_id,
				$voter_id,
				'vote_on_post',
				$object_type,
				$object_id,
				sprintf(
					// translators: %s: content title.
					__( 'Someone voted on %s', 'jetonomy' ),
					$title
				),
				$content_url,
				// Votes are anonymous in every notice; an owner template must not name the voter.
				array( 'actor_display_name' => __( 'Someone', 'jetonomy' ) )
			);
		}
	}

	/**
	 * Notify a content author the FIRST time their post/reply is reacted to.
	 *
	 * Pro reactions fires jetonomy_pro_first_reaction only on the 0->1 reactor
	 * transition, so the author gets a single nudge, never a ping per reaction.
	 * Mirrors on_vote(); skips self-reactions.
	 *
	 * @param string $object_type 'post' or 'reply'.
	 * @param int    $object_id   Reacted object ID.
	 * @param int    $reactor_id  User who reacted.
	 */
	public function on_first_reaction( string $object_type, int $object_id, int $reactor_id ): void {
		$content_url = '';
		if ( 'post' === $object_type ) {
			$obj = Post::find( $object_id );
			if ( ! $obj || (int) $obj->author_id === $reactor_id ) {
				return;
			}
			$author_id   = (int) $obj->author_id;
			$title       = '"' . \Jetonomy\short_title( (string) $obj->title ) . '"';
			$content_url = $this->get_post_url( $obj );
		} elseif ( 'reply' === $object_type ) {
			$obj = Reply::find( $object_id );
			if ( ! $obj || (int) $obj->author_id === $reactor_id ) {
				return;
			}
			$author_id = (int) $obj->author_id;
			$title     = sprintf( /* translators: %s: the singular Reply label, lowercase. */ __( 'your %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply', false, true ) );
			$parent    = $obj->post_id ? Post::find( (int) $obj->post_id ) : null;
			if ( $parent ) {
				$content_url = $this->get_post_url( $parent );
			}
		} else {
			return;
		}

		self::create_and_maybe_email(
			$author_id,
			$reactor_id,
			'reaction',
			$object_type,
			$object_id,
			sprintf(
				// translators: %s: content title.
				__( 'Someone reacted to %s', 'jetonomy' ),
				$title
			),
			$content_url,
			array( 'actor_display_name' => __( 'Someone', 'jetonomy' ) )
		);
	}

	/**
	 * Notify the reporter (neutrally) when a moderator resolves their flag.
	 *
	 * O(1) — one recipient. Deliberately does NOT reveal the moderation outcome
	 * (product decision); it just closes the reporter's loop. Links to the
	 * community home so a removed target can't 404. Skips self-resolved flags and
	 * reporter-less (system) flags.
	 *
	 * @param object $flag    Resolved flag row (carries reporter_id/object_*).
	 * @param array  $context { status, user_id } — the resolving moderator.
	 */
	public function on_flag_resolved( $flag, array $context = array() ): void {
		$reporter_id = (int) ( $flag->reporter_id ?? 0 );
		$resolver_id = (int) ( $context['user_id'] ?? 0 );
		if ( $reporter_id < 1 || $reporter_id === $resolver_id ) {
			return;
		}

		self::create_and_maybe_email(
			$reporter_id,
			$resolver_id,
			'flag_resolved',
			(string) ( $flag->object_type ?? 'post' ),
			(int) ( $flag->object_id ?? 0 ),
			__( 'Your report was reviewed. Thanks for helping keep the community healthy.', 'jetonomy' ),
			\Jetonomy\base_url() . '/'
		);
	}

	/**
	 * Notify when a reply is accepted as answer.
	 */
	public function on_reply_accepted( int $reply_id, int $post_id ): void {
		$reply = Reply::find( $reply_id );
		$post  = Post::find( $post_id );
		if ( ! $reply || ! $post ) {
			return;
		}

		if ( (int) $reply->author_id !== (int) $post->author_id ) {
			// Actor is the POST author (the accepter). When the question was
			// posted anonymously, that author's identity must stay masked on
			// the reply author's notification, or accepting an answer would
			// de-anonymize the anonymous asker. Gated on the post's real flag,
			// so a normal (non-anonymous) accept still shows the real accepter.
			self::create_and_maybe_email(
				(int) $reply->author_id,
				(int) $post->author_id,
				'accepted_answer',
				'reply',
				$reply_id,
				sprintf(
					/* translators: %s: post title. */
					__( 'Your answer was accepted in "%s"', 'jetonomy' ),
					\Jetonomy\short_title( (string) $post->title )
				),
				'',
				array(),
				(bool) ( $post->is_anonymous ?? false )
			);
		}
	}

	/**
	 * Notify the idea author when a moderator changes their roadmap status.
	 *
	 * Self-changes (a moderator setting status on their own idea) are
	 * skipped — same pattern as on_reply_accepted skipping self-accepts.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $new_status The new idea_status value.
	 * @param string $old_status The previous idea_status value (or '').
	 * @param int    $actor_id   Moderator who triggered the change.
	 */
	public function on_idea_status_changed( int $post_id, string $new_status, string $old_status, int $actor_id ): void {
		$post = Post::find( $post_id );
		if ( ! $post ) {
			return;
		}
		$author_id = (int) $post->author_id;
		if ( $author_id <= 0 || $author_id === $actor_id ) {
			return;
		}
		if ( $new_status === $old_status ) {
			return;
		}

		self::create_and_maybe_email(
			$author_id,
			$actor_id,
			'idea_status_changed',
			'post',
			$post_id,
			sprintf(
				/* translators: 1: idea title, 2: new status label */
				__( 'Your idea "%1$s" is now %2$s', 'jetonomy' ),
				\Jetonomy\short_title( (string) $post->title, 60 ),
				jetonomy_idea_status_label( $new_status )
			)
		);
	}

	/**
	 * Notify on trust level promotion.
	 */
	public function on_trust_change( int $user_id, int $old_level, int $new_level ): void {
		if ( $new_level <= $old_level ) {
			return; // Only notify on promotion
		}

		// Single source of truth - see Trust_Levels::label(); a local copy drifts from the
		// admin Users screen.
		$level_names = array();
		for ( $lvl = 1; $lvl <= 5; $lvl++ ) {
			$level_names[ $lvl ] = \Jetonomy\Trust\Trust_Levels::label( $lvl );
		}

		$name = $level_names[ $new_level ] ?? __( 'Unknown', 'jetonomy' );

		self::create_and_maybe_email(
			$user_id,
			0, // system notification
			'badge_earned',
			'badge',
			$new_level,
			sprintf(
				/* translators: 1: trust level name, 2: trust level number. */
				__( 'Congratulations! You have been promoted to %1$s (Level %2$d)', 'jetonomy' ),
				$name,
				$new_level
			)
		);
	}

	/**
	 * Notify a member who earned a custom badge (Pro fires the action).
	 *
	 * @param int    $user_id  Member who earned it.
	 * @param int    $badge_id Badge id.
	 * @param object $badge    Badge row.
	 */
	public function on_badge_earned( int $user_id, int $badge_id, object $badge ): void {
		self::create_and_maybe_email(
			$user_id,
			0, // system notification
			'badge_earned',
			'badge',
			$badge_id,
			sprintf(
				/* translators: %s: badge name. */
				__( 'Congratulations! You earned the %s badge', 'jetonomy' ),
				(string) ( $badge->name ?? '' )
			)
		);
	}

	/**
	 * Notify content author when a moderator acts on their content.
	 */
	public function on_content_moderated( string $action, string $object_type, int $object_id, int $moderator_id ): void {
		if ( 'post' === $object_type ) {
			$obj = Post::find( $object_id );
		} else {
			$obj = Reply::find( $object_id );
		}
		if ( ! $obj ) {
			return;
		}

		$author_id = (int) $obj->author_id;
		if ( $author_id === $moderator_id ) {
			return;
		}

		// Keyed on the canonical moderation action vocabulary fired by
		// Moderation_Service ('approve'|'spam'|'trash'|'hold') — every fire site
		// now funnels through that choke-point, so these keys always match.
		$action_labels = array(
			'approve' => __( 'approved', 'jetonomy' ),
			'spam'    => __( 'marked as spam', 'jetonomy' ),
			'trash'   => __( 'removed', 'jetonomy' ),
			'hold'    => __( 'held for review', 'jetonomy' ),
		);

		$noun = \Jetonomy\jetonomy_label( 'reply' === $object_type ? 'reply' : 'topic', false, true );
		// An automatic review (no moderator) may know why; the author is told the reason (owner decision 2026-12-21).
		$reason = 0 === $moderator_id && 'approve' !== $action
			? ( \Jetonomy\Moderation\Moderation_Service::held_notes( $object_type, array( $object_id ), 'author' )[ $object_id ] ?? '' )
			: '';

		self::create_and_maybe_email(
			$author_id,
			$moderator_id,
			'moderation',
			$object_type,
			$object_id,
			'' !== $reason
				? sprintf(
					/* translators: 1: the owner-configured noun for a topic or reply, lowercase; 2: action label (held for review, removed...); 3: why, from the automatic review. */
					__( 'Your %1$s was %2$s by automatic review: %3$s', 'jetonomy' ),
					$noun,
					$action_labels[ $action ] ?? $action,
					$reason
				)
				: sprintf(
					/* translators: 1: the owner-configured noun for a topic or reply, lowercase; 2: action label (approved, removed...). */
					__( 'Your %1$s was %2$s by a moderator', 'jetonomy' ),
					$noun,
					$action_labels[ $action ] ?? $action
				),
			'',
			// The author has no mod queue to review; staff flag notices keep that button.
			array( 'cta_text' => __( 'Open the Community', 'jetonomy' ) )
		);
	}

	/**
	 * Notify moderators when a flag is created.
	 */
	public function on_flag_created( int $flag_id, string $object_type ): void {
		// Resolve the flagged content's real object ID from the flag row.
		$flag      = \Jetonomy\Models\Flag::find( $flag_id );
		$object_id = $flag ? (int) $flag->object_id : $flag_id;

		$moderators = get_users(
			array(
				'capability__in' => array( 'jetonomy_moderate', 'manage_options' ),
				'fields'         => 'ID',
			)
		);

		foreach ( $moderators as $mod_id ) {
			self::create_and_maybe_email(
				(int) $mod_id,
				0,
				'moderation',
				$object_type,
				$object_id,
				__( 'New content flag requires review', 'jetonomy' ),
				// The email's "Review in Mod Queue" button opens the queue, not the home page.
				\Jetonomy\route_url( 'moderation' ),
				// Staff wording; the 'moderation' template is the one the reported author gets.
				array( 'email_template' => 'flag_created' )
			);
		}
	}

	/**
	 * Create notification and optionally send email: THE send path every
	 * notification takes (Mentions::notify_for() included), so the read check,
	 * the preferences, the block gate and the email context apply to all.
	 *
	 * $extra lets callers pass richer context (post_title, actor_display_name,
	 * reply_excerpt, space_title) that the email template and the admin-
	 * configured subject/body overrides can consume as placeholders; whatever
	 * a caller leaves out is filled from the object, so no placeholder goes out
	 * blank. `email_template` picks a template variant for the same type.
	 *
	 * @param int    $user_id     Recipient.
	 * @param int    $actor_id    Who triggered the notification (0 for system).
	 * @param string $type        Notification type key.
	 * @param string $object_type 'post' | 'reply' | 'user' | 'space' | '' .
	 * @param int    $object_id   Target object ID.
	 * @param string $message     Short notification sentence.
	 * @param string $url              Deep-link for the CTA.
	 * @param array  $extra            Optional enriched context; see render_email_template().
	 * @param bool   $actor_anonymous  Whether the actor's SOURCE content (the reply/post
	 *                                 that triggered this notification) is anonymous. Persisted
	 *                                 on the row so display layers (REST prepare_notification,
	 *                                 the notifications template) mask the real actor without
	 *                                 re-resolving the source object.
	 */
	public static function create_and_maybe_email( int $user_id, int $actor_id, string $type, string $object_type, int $object_id, string $message, string $url = '', array $extra = array(), bool $actor_anonymous = false ): void {
		// Checked when the notice goes out, not when the recipient was picked: a
		// member who lost access since (left the space, a rule was removed) gets
		// no bell row, push or email carrying that content.
		// One primary-key read per recipient for a reply (Post and Space are
		// object-cached); fan-outs run in queued batches, so this stays bounded.
		[ $reply, $post ] = self::content_of( $object_type, $object_id );
		if ( ! self::recipient_can_read( $user_id, $type, $reply, $post ) ) {
			return;
		}

		// Load user preferences and global defaults.
		$profile         = UserProfile::find_by_user( $user_id );
		$settings        = $profile ? json_decode( $profile->settings ?? '{}', true ) : array();
		$user_prefs      = $settings['notifications'] ?? array();
		$global_defaults = get_option( 'jetonomy_settings', array() )['notification_defaults'] ?? array();

		// Check web preference before creating notification.
		if ( self::should_web( $user_id, $type, $user_prefs, $global_defaults ) ) {
			$notification_id = Notification::create(
				array(
					'user_id'         => $user_id,
					'actor_id'        => $actor_id,
					'actor_anonymous' => $actor_anonymous ? 1 : 0,
					'type'            => $type,
					'object_type'     => $object_type,
					'object_id'       => $object_id,
					'message'         => $message,
					'created_at'      => now(),
				)
			);

			self::emit_notification_created( $notification_id, $user_id, $actor_id, $type, $object_type, $object_id, $message, $url, $actor_anonymous );
		}

		// Check email preference via the shared gate (profile + defaults already
		// loaded above, so no extra query beyond the one opt-out meta read).
		//
		// Block gate: an email leaves the system and can't be un-sent, so it
		// gets its own hard check independent of the web-notification row
		// above. The DB row is still written (and the actor_id > 0 guard
		// keeps this a no-op for system notifications) — the read-surface
		// filters already hide it from the recipient, and unblocking restores
		// the history without needing to re-send anything.
		if ( self::recipient_blocked_actor( $user_id, $actor_id ) || ! self::should_email( $user_id, $type, $user_prefs, $global_defaults ) ) {
			return;
		}

		$email_key = (string) ( $extra['email_template'] ?? $type );

		/**
		 * Whether this notice goes out as an instant email. Jetonomy Pro's digest
		 * returns false for the emails a member's chosen daily or weekly digest
		 * covers, so the digest replaces them instead of repeating them.
		 *
		 * @since 2.0.3
		 * @param bool   $send      Default true.
		 * @param int    $user_id   Recipient.
		 * @param string $email_key Email template key (the type, or a variant such as reply_in_followed).
		 * @param string $type      Notification type.
		 */
		if ( ! apply_filters( 'jetonomy_send_instant_email', true, $user_id, $email_key, $type ) ) {
			return;
		}

		// Everything the email says is composed in the RECIPIENT's language: the sentence is rebuilt from the row
		// (the caller's $message was written in the actor's request language), and the placeholders below are
		// resolved after the switch. A type Message_Composer cannot rebuild keeps the caller's sentence.
		\Jetonomy\in_user_locale(
			$user_id,
			static function () use ( $user_id, $actor_id, $type, $object_type, $object_id, $message, $url, $extra, $actor_anonymous, $reply, $post ): void {
				$row = (object) array(
					'user_id'         => $user_id,
					'actor_id'        => $actor_id,
					'actor_anonymous' => $actor_anonymous ? 1 : 0,
					'type'            => $type,
					'object_type'     => $object_type,
					'object_id'       => $object_id,
					'message'         => $message,
				);
				// Votes and reactions never name the voter; the callers' "Someone" was translated in their language.
				if ( in_array( $type, array( 'vote_on_post', 'reaction' ), true ) ) {
					$extra['actor_display_name'] = __( 'Someone', 'jetonomy' );
				}
				self::send_email_notification( $user_id, $type, Message_Composer::compose( $row ), $object_type, $object_id, $url, $extra + self::email_context( $actor_id, $object_type, $object_id, $actor_anonymous, $reply, $post ) );
			}
		);
	}

	/**
	 * The reply (for a reply notice) and the topic a notice is about.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return array{0: ?object, 1: ?object} [ reply, post ].
	 */
	private static function content_of( string $object_type, int $object_id ): array {
		$reply = 'reply' === $object_type ? Reply::find( $object_id ) : null;
		$post  = $reply ? Post::find( (int) $reply->post_id ) : ( 'post' === $object_type ? Post::find( $object_id ) : null );
		return array( $reply, $post );
	}

	/**
	 * May the recipient still read what this notice is about? Post and reply
	 * notices pass the same read rules as opening the link; notices about
	 * moderation or a report carry no content and always go.
	 *
	 * @param int         $user_id Recipient.
	 * @param string      $type    Notification type.
	 * @param object|null $reply   The reply, for a reply notice.
	 * @param object|null $post    The topic, for a post or reply notice.
	 * @return bool
	 */
	private static function recipient_can_read( int $user_id, string $type, ?object $reply, ?object $post ): bool {
		if ( ! $post || in_array( $type, Notification::TARGET_STATUS_EXEMPT_TYPES, true ) ) {
			return true;
		}
		return Permission_Engine::can_read_post( $user_id, $post ) && ( ! $reply || Permission_Engine::can_read_reply( $user_id, $reply, $post ) );
	}

	/**
	 * The email placeholders a notice's object supplies: the topic title, the
	 * space, the actor's display name and a reply excerpt. Callers' own values
	 * win (see create_and_maybe_email()).
	 *
	 * @param int         $actor_id        Actor (0 = system).
	 * @param string      $object_type     Object type.
	 * @param int         $object_id       Object id.
	 * @param bool        $actor_anonymous The actor's content is anonymous.
	 * @param object|null $reply           The reply, for a reply notice.
	 * @param object|null $post            The topic, for a post or reply notice.
	 * @return array{post_title: string, actor_display_name: string, reply_excerpt: string, space_title: string}
	 */
	private static function email_context( int $actor_id, string $object_type, int $object_id, bool $actor_anonymous, ?object $reply, ?object $post ): array {
		$space = $post ? Space::find( (int) $post->space_id ) : ( 'space' === $object_type ? Space::find( $object_id ) : null );

		$excerpt = '';
		if ( $reply ) {
			$plain   = '' !== (string) ( $reply->content_plain ?? '' ) ? (string) $reply->content_plain : wp_strip_all_tags( (string) ( $reply->content ?? '' ) );
			$excerpt = wp_trim_words( $plain, 30, '…' );
		}

		$name = '';
		if ( $actor_anonymous ) {
			$name = __( 'Anonymous', 'jetonomy' );
		} elseif ( $actor_id > 0 ) {
			$name = \Jetonomy\user_display_name( $actor_id );
		}

		return array(
			'post_title'         => $post ? jetonomy_post_title_or_excerpt( $post ) : '',
			'actor_display_name' => $name,
			'reply_excerpt'      => $excerpt,
			'space_title'        => $space ? (string) $space->title : '',
		);
	}

	/**
	 * Deliver a notification raised outside free's own listeners - the
	 * `jetonomy_deliver_notification` action. Internal to Jetonomy Pro: private
	 * messages use it so a DM gets the same per-type preferences, block gate,
	 * push, host contract and email as every forum notification. Pro decides
	 * whether to call it (once per unread conversation).
	 *
	 * @since 2.0.1
	 * @param int    $user_id     Recipient.
	 * @param int    $actor_id    Acting member (0 = system).
	 * @param string $type        Notification type (e.g. 'message').
	 * @param string $object_type Object type (e.g. 'message').
	 * @param int    $object_id   Object id (e.g. conversation id).
	 * @param string $message     Already-translated sentence.
	 */
	public function deliver( int $user_id, int $actor_id, string $type, string $object_type, int $object_id, string $message ): void {
		if ( $user_id <= 0 || '' === $type ) {
			return;
		}
		self::create_and_maybe_email( $user_id, $actor_id, $type, $object_type, $object_id, $message, \Jetonomy\notification_deep_link( $object_type, $object_id ) );
	}

	/**
	 * Notification defaults seeded on activation and by
	 * `wp jetonomy config reset notification_defaults`. One list, so the two
	 * can never drift (they did: the reset copy lacked four types).
	 *
	 * @since 2.0.7
	 * @return array<string,array<string,bool>>
	 */
	public static function defaults(): array {
		return array(
			'reply_to_post'       => array(
				'web'   => true,
				'email' => true,
			),
			'reply_to_reply'      => array(
				'web'   => true,
				'email' => false,
			),
			'mention'             => array(
				'web'   => true,
				'email' => true,
			),
			'accepted_answer'     => array(
				'web'   => true,
				'email' => true,
			),
			'idea_status_changed' => array(
				'web'   => true,
				'email' => true,
			),
			'new_post_in_sub'     => array(
				'web'   => true,
				'email' => false,
			),
			'badge_earned'        => array(
				'web'   => true,
				'email' => false,
			),
			'vote_on_post'        => array(
				'web'   => true,
				'email' => false,
			),
			'reaction'            => array(
				'web'   => true,
				'email' => false,
			),
			'moderation'          => array(
				'web'   => true,
				'email' => true,
			),
			'flag_resolved'       => array(
				'web'   => true,
				'email' => false,
			),
			'join_request'        => array(
				'web'   => true,
				'email' => true,
			),
			'join_request_result' => array(
				'web'   => true,
				'email' => true,
			),
		);
	}

	/**
	 * Email default for a type the owner has not stored a default for.
	 *
	 * Types added after a site seeded notification_defaults have no stored
	 * key; these are ON by default and the rest stay OFF. Read-time, so no
	 * migration and no reseeding of owner-customised defaults.
	 *
	 * @since 2.0.1
	 * @param string $type            Notification type.
	 * @param array  $global_defaults Stored notification_defaults.
	 * @return bool
	 */
	public static function default_email( string $type, array $global_defaults ): bool {
		return (bool) ( $global_defaults[ $type ]['email'] ?? in_array( $type, self::EMAIL_ON_WHEN_UNSET, true ) );
	}

	/**
	 * Has $user_id blocked $actor_id? THE outbound-notification block predicate.
	 *
	 * One implementation for both things that leave the system (email, push) so
	 * they cannot disagree about the same event — which is exactly what 1.8.0
	 * shipped: the email was correctly suppressed while the push for the same
	 * notification went out, because the gate sat below the hook the push
	 * listens to.
	 *
	 * Direction deliberately matches the read surfaces rather than the DM gate:
	 * an outbound mirror of a read surface should be suppressed on the same
	 * terms as the row it mirrors. is_blocked_between() is the DM predicate and
	 * belongs to a two-party channel, not to a notification about public content.
	 * System notifications (actor_id 0) are never suppressed.
	 *
	 * @since 1.8.0
	 * @param int $user_id  Recipient.
	 * @param int $actor_id Actor who triggered the notification (0 = system).
	 * @return bool
	 */
	public static function recipient_blocked_actor( int $user_id, int $actor_id ): bool {
		return $actor_id > 0 && \Jetonomy\Models\BlockedUser::is_blocked( $user_id, $actor_id );
	}

	/**
	 * Fire `jetonomy_notification_created` — the one door to every outbound
	 * mirror of a web notification.
	 *
	 * THE gate for out-of-app dispatch, and the reason it lives here rather
	 * than in each listener: the only consumer is Pro's web-push extension,
	 * which subscribed to the raw hook and so fired ABOVE the block check that
	 * correctly suppressed the matching EMAIL twelve lines below it. Same
	 * event, same recipient, opposite answers — the email was right and the
	 * push was wrong, which is the proof the gate belonged lower rather than
	 * copied into Pro. Pro must not re-derive this (it cannot: the hook's
	 * signature carries no actor_id), and now it does not have to.
	 *
	 * The notification ROW is still written by the caller — only the outbound
	 * mirror is withheld. The recipient's own list filters the row out via
	 * Notification::list_for_user()'s actor exclusion, and unblocking restores
	 * the history without re-sending anything.
	 *
	 * @since 1.8.0
	 * @param int    $notification_id Row ID.
	 * @param int    $user_id         Recipient.
	 * @param int    $actor_id        Actor (0 = system; never suppressed).
	 * @param string $type            Notification type.
	 * @param string $object_type     Object type.
	 * @param int    $object_id       Object ID.
	 * @param string $message         Rendered human sentence.
	 * @param string $url             Deep link.
	 * @param bool   $actor_anonymous The actor's content is anonymous (the contract payload then carries no actor).
	 */
	public static function emit_notification_created( int $notification_id, int $user_id, int $actor_id, string $type, string $object_type, int $object_id, string $message, string $url = '', bool $actor_anonymous = false ): void {
		if ( self::recipient_blocked_actor( $user_id, $actor_id ) ) {
			return;
		}

		/**
		 * Fires after a web notification row is created.
		 *
		 * NOT fired when the recipient has blocked the actor — consumers mirror
		 * the notification out of the app (push, and anything added later), and
		 * a blocked actor's words must not arrive on the blocker's phone.
		 *
		 * $message (rendered human sentence) and $url (deep link) are appended
		 * so consumers can mirror the notification 1:1 without re-deriving
		 * them. Backward-compatible: existing 5-arg listeners are unaffected.
		 *
		 * The 8th argument is the community notification contract payload (see
		 * Community_Notification_Contract::payload()) — existing listeners
		 * registered with fewer accepted_args never receive it, so this is
		 * additive. It is an empty array when the notification shouldn't reach
		 * a host's inbox (e.g. the actor notifying themself).
		 */
		do_action(
			'jetonomy_notification_created',
			$notification_id,
			$user_id,
			$type,
			$object_type,
			$object_id,
			$message,
			$url,
			Community_Notification_Contract::payload( $notification_id, $user_id, $actor_id, $type, $object_type, $object_id, $message, $url, $actor_anonymous )
		);
	}

	/**
	 * Should this user receive an EMAIL for this notification type?
	 *
	 * The single source of truth for the email decision, combining the three
	 * preference layers in order — checked once per recipient (O(1)):
	 *   1. master kill-switch  (jetonomy_email_opt_out user meta)
	 *   2. per-user per-type    (UserProfile.settings['notifications'][type]['email'])
	 *   3. admin default        (jetonomy_settings['notification_defaults'][type]['email'])
	 *
	 * $user_prefs / $global_defaults may be passed when the caller already loaded
	 * them (create_and_maybe_email / Mentions::notify do) to avoid a re-read.
	 * Callers that only need the master kill-switch may omit $type.
	 *
	 * @param int        $user_id         Recipient.
	 * @param string     $type            Notification type (empty = kill-switch check only).
	 * @param array|null $user_prefs      Pre-loaded per-user notifications map.
	 * @param array|null $global_defaults Pre-loaded admin notification_defaults map.
	 * @return bool
	 */
	public static function should_email( int $user_id, string $type = '', ?array $user_prefs = null, ?array $global_defaults = null ): bool {
		// Global veto (documented in Notification::create()) — one filter
		// silences rows AND emails, e.g. for the duration of an import run.
		if ( ! apply_filters( 'jetonomy_notification_should_send', true ) ) {
			return false;
		}

		// Master kill-switch — suppresses ALL email (web notifications unaffected).
		if ( get_user_meta( $user_id, 'jetonomy_email_opt_out', true ) ) {
			return false;
		}
		if ( '' === $type ) {
			return true; // Kill-switch-only check passed.
		}

		if ( null === $user_prefs ) {
			$user_prefs = self::user_prefs( $user_id );
		}
		if ( isset( $user_prefs[ $type ]['email'] ) ) {
			return ! empty( $user_prefs[ $type ]['email'] );
		}

		if ( null === $global_defaults ) {
			$global_defaults = get_option( 'jetonomy_settings', array() )['notification_defaults'] ?? array();
		}
		return self::default_email( $type, (array) $global_defaults );
	}

	/**
	 * Should this user receive a WEB (in-app) notification row for this type?
	 *
	 * The web half of the delivery decision, kept beside should_email() so
	 * create_and_maybe_email() and delivery_channel() share one rule:
	 * per-user per-type pref, then the admin default, then on.
	 *
	 * @since 2.0.1
	 * @param int        $user_id         Recipient.
	 * @param string     $type            Notification type.
	 * @param array|null $user_prefs      Pre-loaded per-user notifications map.
	 * @param array|null $global_defaults Pre-loaded admin notification_defaults map.
	 * @return bool
	 */
	public static function should_web( int $user_id, string $type, ?array $user_prefs = null, ?array $global_defaults = null ): bool {
		if ( null === $user_prefs ) {
			$user_prefs = self::user_prefs( $user_id );
		}
		if ( null === $global_defaults ) {
			$global_defaults = get_option( 'jetonomy_settings', array() )['notification_defaults'] ?? array();
		}
		return (bool) ( $user_prefs[ $type ]['web'] ?? $global_defaults[ $type ]['web'] ?? true );
	}

	/**
	 * The channel(s) a notification of $type will actually reach this user on.
	 *
	 * Derived from should_web() + should_email() - the same gates delivery
	 * uses - so a surface that shows "how will I be notified" (the My
	 * Subscriptions badge, GET /subscriptions `via`) cannot drift from what
	 * the notifier does. The stored jt_subscriptions.notify_via column is
	 * NOT consulted: delivery never read it, so displaying it lied.
	 *
	 * @since 2.0.1
	 * @param int        $user_id         Recipient.
	 * @param string     $type            Notification type.
	 * @param array|null $user_prefs      Pre-loaded per-user notifications map.
	 * @param array|null $global_defaults Pre-loaded admin notification_defaults map.
	 * @param string     $email_key       Email template key when it differs from $type (e.g. reply_in_followed).
	 * @return string 'both' | 'web' | 'email' | 'none'.
	 */
	public static function delivery_channel( int $user_id, string $type, ?array $user_prefs = null, ?array $global_defaults = null, string $email_key = '' ): string {
		if ( null === $user_prefs ) {
			$user_prefs = self::user_prefs( $user_id );
		}
		if ( null === $global_defaults ) {
			$global_defaults = get_option( 'jetonomy_settings', array() )['notification_defaults'] ?? array();
		}
		$web = self::should_web( $user_id, $type, $user_prefs, $global_defaults );
		// Same filter as the send path, so a digest that replaces the email shows here too.
		$email = self::should_email( $user_id, $type, $user_prefs, $global_defaults )
			&& apply_filters( 'jetonomy_send_instant_email', true, $user_id, '' !== $email_key ? $email_key : $type, $type );

		if ( $web && $email ) {
			return 'both';
		}
		if ( $web ) {
			return 'web';
		}
		return $email ? 'email' : 'none';
	}

	/**
	 * A user's per-type notification preference map (profile settings JSON).
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	private static function user_prefs( int $user_id ): array {
		$profile  = UserProfile::find_by_user( $user_id );
		$settings = $profile ? json_decode( $profile->settings ?? '{}', true ) : array();
		return is_array( $settings ) && is_array( $settings['notifications'] ?? null ) ? $settings['notifications'] : array();
	}

	/**
	 * Send one notification email: the owner's template (subject and body),
	 * the email filters, unsubscribe headers and the shared layout. Every
	 * email path calls this; mentions used a copy that skipped the template
	 * and filters until 2.0.2.
	 */
	public static function send_email_notification( int $user_id, string $type, string $message, string $object_type = '', int $object_id = 0, string $url = '', array $extra = array() ): void {
		// Subject, template defaults and layout strings in the recipient's language, not the actor's or the site's.
		// $message is the caller's: create_and_maybe_email() rebuilds it with Message_Composer before it gets here.
		\Jetonomy\in_user_locale(
			$user_id,
			static function () use ( $user_id, $type, $message, $object_type, $object_id, $url, $extra ): void {
				self::send_email_in_locale( $user_id, $type, $message, $object_type, $object_id, $url, $extra );
			}
		);
	}

	/**
	 * The body of send_email_notification(), run inside the recipient's locale.
	 */
	private static function send_email_in_locale( int $user_id, string $type, string $message, string $object_type, int $object_id, string $url, array $extra ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || ! $user->user_email ) {
			return;
		}

		$email_adapter = Adapter_Registry::get_email();
		if ( ! $email_adapter ) {
			return;
		}

		// Build unsubscribe URL (signed, time-limited token).
		$unsub_exp   = self::unsubscribe_expiry();
		$unsub_token = self::unsubscribe_token( $user_id, $type, $unsub_exp );
		$unsub_url   = add_query_arg(
			array(
				'jetonomy_unsubscribe' => $unsub_token,
				'jetonomy_unsub_exp'   => $unsub_exp,
				'uid'                  => $user_id,
				'type'                 => $type,
			),
			home_url( '/' )
		);

		// Admin overrides from Settings → Emails. Each type may define a
		// custom subject + intro message. Placeholders below — the legacy
		// five are still supported; 1.3.6 adds richer per-notification
		// context so admin templates can reference post titles, excerpts,
		// etc. without needing a code override.
		// A variant (reply_in_followed, flag_created) words the same type for a
		// different reader; preferences and unsubscribe stay on $type.
		$tpl_key      = (string) ( $extra['email_template'] ?? $type );
		$templates    = get_option( 'jetonomy_email_templates', array() );
		$tpl          = isset( $templates[ $tpl_key ] ) && is_array( $templates[ $tpl_key ] ) ? $templates[ $tpl_key ] : array();
		$placeholders = self::email_placeholders( $user, $type, $message, $url, $extra );

		// A blank field sends the default Settings > Email shows for it (the
		// field's placeholder), from the same get_default_template() map. It used
		// to send the bare "[site] {message}" instead. Types with no default (an
		// add-on's) keep that legacy pair.
		$default     = self::get_default_template( $tpl_key );
		$subject_tpl = isset( $tpl['subject'] ) && '' !== $tpl['subject'] ? (string) $tpl['subject'] : ( '' !== $default['subject'] ? $default['subject'] : '[{site}] {message}' );
		$subject     = strtr( $subject_tpl, $placeholders );

		$body_tpl = isset( $tpl['body'] ) && '' !== $tpl['body'] ? (string) $tpl['body'] : ( '' !== $default['body'] ? $default['body'] : $message );
		$body     = strtr( $body_tpl, $placeholders );

		/**
		 * Filter the email subject before sending. Use to tweak specific
		 * types or inject routing prefixes per integration.
		 *
		 * @param string    $subject Computed subject after placeholder substitution.
		 * @param string    $type    Notification type (e.g. reply_to_post).
		 * @param \WP_User  $user    Recipient.
		 */
		$subject = (string) apply_filters( 'jetonomy_email_subject', $subject, $type, $user );

		/**
		 * Filter the email body/intro text. Placeholder replacement has
		 * already happened; this is the final sentence shown above the CTA.
		 *
		 * @param string    $body The rendered body text.
		 * @param string    $type Notification type.
		 * @param \WP_User  $user Recipient.
		 */
		$body = (string) apply_filters( 'jetonomy_email_body', $body, $type, $user );

		$html  = self::render_email_template( $type, $body, $user, $unsub_url, $url, $extra );
		$plain = wp_strip_all_tags( $body );

		// Add List-Unsubscribe headers (RFC 8058).
		$headers = array(
			'List-Unsubscribe: <' . $unsub_url . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);

		/**
		 * Filter the headers before sending. Integrators can append
		 * additional headers (tracking, tagging) here.
		 *
		 * The object context (type + id) is passed so integrations that build
		 * per-notification headers can identify the target — e.g. the Pro
		 * Reply-by-Email extension needs the post id to mint a Reply-To token.
		 * For 'reply_to_post' the object is the post ('post', post_id); for
		 * 'reply_to_reply' it is the reply ('reply', reply_id).
		 *
		 * @param string[]  $headers     Headers array ready for wp_mail.
		 * @param string    $type        Notification type.
		 * @param \WP_User  $user        Recipient.
		 * @param string    $object_type Target object type ('post'|'reply'|'space'|'user'|'').
		 * @param int       $object_id   Target object ID (0 when none).
		 */
		$headers = (array) apply_filters( 'jetonomy_email_headers', $headers, $type, $user, $object_type, $object_id );

		$email_adapter->send( $user->user_email, $subject, $html, $plain, $headers );
	}

	/**
	 * The value of every EMAIL_PLACEHOLDERS entry for one email. Shared by the
	 * send path and the Settings > Email preview so both fill the same set.
	 *
	 * @param \WP_User $user    Recipient.
	 * @param string   $type    Notification type.
	 * @param string   $message Notice sentence.
	 * @param string   $url     Deep link.
	 * @param array    $extra   post_title, actor_display_name, reply_excerpt, space_title.
	 * @return array<string,string>
	 */
	public static function email_placeholders( \WP_User $user, string $type, string $message, string $url, array $extra = array() ): array {
		return array(
			'{site}'               => get_bloginfo( 'name' ),
			'{user}'               => $user->display_name,
			'{message}'            => wp_strip_all_tags( $message ),
			'{type}'               => $type,
			'{url}'                => $url,
			'{post_title}'         => (string) ( $extra['post_title'] ?? '' ),
			'{actor_display_name}' => (string) ( $extra['actor_display_name'] ?? '' ),
			'{reply_excerpt}'      => (string) ( $extra['reply_excerpt'] ?? '' ),
			'{space_title}'        => (string) ( $extra['space_title'] ?? '' ),
		);
	}

	/**
	 * Resolve an email template file for a given notification type.
	 *
	 * Lookup order:
	 *   1. Active (child) theme: `yourtheme/jetonomy/emails/{type}.php`
	 *   2. Plugin per-type override: `plugin/templates/emails/{type}.php`
	 *   3. Active theme base: `yourtheme/jetonomy/emails/base.php`
	 *   4. Plugin base: `plugin/templates/emails/base.php`
	 *
	 * Type is sanitized to `[a-z0-9_-]+` before joining the path, so it can
	 * never traverse outside the templates directory.
	 *
	 * Filter `jetonomy_email_template_path` receives the resolved path and
	 * the type — integrators can swap in a fully custom template.
	 *
	 * @param string $type Notification type key (e.g. reply_to_post).
	 * @return string Absolute filesystem path to the template to include.
	 */
	public static function locate_email_template( string $type ): string {
		$safe_type = preg_replace( '/[^a-z0-9_-]/i', '', $type );
		// Type keys use snake_case (reply_to_post); convention for template
		// filenames is hyphen-case (reply-to-post.php). Try both so site
		// builders can use either style.
		$hyphen_type = '' !== $safe_type ? str_replace( '_', '-', $safe_type ) : '';

		$theme_dir  = get_stylesheet_directory() . '/jetonomy/emails/';
		$plugin_dir = JETONOMY_DIR . 'templates/emails/';

		$candidates = array();
		if ( '' !== $hyphen_type ) {
			$candidates[] = $theme_dir . $hyphen_type . '.php';
			$candidates[] = $plugin_dir . $hyphen_type . '.php';
		}
		if ( '' !== $safe_type && $safe_type !== $hyphen_type ) {
			$candidates[] = $theme_dir . $safe_type . '.php';
			$candidates[] = $plugin_dir . $safe_type . '.php';
		}
		$candidates[] = $theme_dir . 'base.php';
		$candidates[] = $plugin_dir . 'base.php';

		$resolved = $plugin_dir . 'base.php'; // last-resort default.
		foreach ( $candidates as $candidate ) {
			if ( file_exists( $candidate ) ) {
				$resolved = $candidate;
				break;
			}
		}

		/**
		 * Filter the resolved email template path.
		 *
		 * @param string $resolved Absolute path to the template file about to be loaded.
		 * @param string $type     Notification type key.
		 */
		return (string) apply_filters( 'jetonomy_email_template_path', $resolved, $type );
	}

	/**
	 * Render a branded notification email.
	 *
	 * Static so Mentions::notify_for() and other callers can reuse the same template.
	 *
	 * @param string   $type        Notification type key.
	 * @param string   $message     Sentence shown above the CTA (plain text).
	 * @param \WP_User $user        Recipient.
	 * @param string   $unsub_url   One-click unsubscribe URL (optional).
	 * @param string   $content_url Deep-link URL for the CTA (optional, falls back to community home).
	 * @param array    $extra       Optional extra context:
	 *                              - post_title, actor_display_name, reply_excerpt, space_title
	 *                              - any additional keys — forwarded to templates + filter hooks.
	 */
	public static function render_email_template( string $type, string $message, \WP_User $user, string $unsub_url = '', string $content_url = '', array $extra = array() ): string {
		$site_name     = esc_html( get_bloginfo( 'name' ) );
		$community_url = '' !== $content_url ? esc_url( $content_url ) : esc_url( \Jetonomy\base_url() . '/' );
		$notif_url     = esc_url( \Jetonomy\route_url( 'notifications' ) );
		$unsub_link    = $unsub_url ? esc_url( $unsub_url ) : '';
		$home_url      = esc_url( home_url( '/' ) );

		$settings = get_option( 'jetonomy_settings', array() );

		$accent      = self::accent_color( $type );
		$accent_safe = esc_attr( $accent );

		/**
		 * Filter the logo URL shown in the email header. Return '' to fall
		 * back to the site name text.
		 *
		 * @param string $logo_url URL of the logo image.
		 * @param string $type     Notification type.
		 */
		$logo_url = (string) apply_filters( 'jetonomy_email_logo_url', (string) ( $settings['email_logo_url'] ?? '' ), $type );

		// Generic Jetonomy header logo filter — surfaces with no email-specific
		// override (Pro white-label, integrations) can drive both via the
		// shared `jetonomy_header_logo` contract.
		// A mail client cannot resolve a site-relative path (saved before 2.0.7
		// refused one, or returned by a filter): fall back to the site-name text.
		$logo_url = \Jetonomy\absolute_url( \Jetonomy\header_logo( $logo_url ) ) ?? '';

		$type_labels = array(
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'reply_to_post'          => sprintf( __( 'New %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'reply_to_reply'         => sprintf( __( 'New %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
			'mention'                => __( 'Mention', 'jetonomy' ),
			'vote_on_post'           => __( 'Vote', 'jetonomy' ),
			'reaction'               => __( 'Reaction', 'jetonomy' ),
			'accepted_answer'        => __( 'Answer Accepted', 'jetonomy' ),
			'idea_status_changed'    => __( 'Roadmap Update', 'jetonomy' ),
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			'new_post_in_sub'        => sprintf( __( 'New %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) ),
			'badge_earned'           => __( 'Achievement', 'jetonomy' ),
			'moderation'             => __( 'Moderation', 'jetonomy' ),
			'flag_resolved'          => __( 'Report Reviewed', 'jetonomy' ),
			'join_request'           => __( 'Join Request', 'jetonomy' ),
			'join_request_result'    => __( 'Your join request was answered', 'jetonomy' ),
			'user_welcome'           => __( 'Welcome', 'jetonomy' ),
			'message'                => __( 'Private Message', 'jetonomy' ),
			/* translators: %s: singular reply label. */
			'reply_by_email_refused' => sprintf( __( '%s not posted', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
		);
		$type_label  = esc_html( $type_labels[ $type ] ?? ucfirst( str_replace( '_', ' ', $type ) ) );

		/* translators: %s: the topic or reply label. */
		$view_topic = sprintf( __( 'View %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'topic' ) );
		$cta_labels = array(
			'reply_to_post'          => $view_topic,
			/* translators: %s: the topic or reply label. */
			'reply_to_reply'         => sprintf( __( 'View %s', 'jetonomy' ), \Jetonomy\jetonomy_label( 'reply' ) ),
			'mention'                => $view_topic,
			'vote_on_post'           => $view_topic,
			'reaction'               => $view_topic,
			'accepted_answer'        => __( 'View Answer', 'jetonomy' ),
			'idea_status_changed'    => __( 'View Idea', 'jetonomy' ),
			'new_post_in_sub'        => $view_topic,
			'badge_earned'           => __( 'View Your Badges', 'jetonomy' ),
			'moderation'             => __( 'Review in Mod Queue', 'jetonomy' ),
			'flag_resolved'          => __( 'Open the Community', 'jetonomy' ),
			'join_request'           => __( 'Review Request', 'jetonomy' ),
			'join_request_result'    => __( 'Open the Community', 'jetonomy' ),
			'user_welcome'           => __( 'Open the Community', 'jetonomy' ),
			'message'                => __( 'Read Message', 'jetonomy' ),
			'reply_by_email_refused' => __( 'Open the Discussion', 'jetonomy' ),
		);
		$cta_text   = (string) ( $extra['cta_text'] ?? $cta_labels[ $type ] ?? __( 'View in Community', 'jetonomy' ) );

		// Build the $ctx array passed into the template file. Each template
		// (base.php + optional per-type overrides) reads from this. Keys
		// are documented in templates/emails/base.php.
		$ctx = array(
			'type'               => $type,
			'type_label'         => $type_label,
			'site_name'          => $site_name,        // already esc_html'd, safe inside attribute-less nodes.
			'site_name_text'     => get_bloginfo( 'name' ), // raw for esc_html() at print site.
			'home_url'           => $home_url,         // already esc_url'd.
			'home_url_text'      => home_url( '/' ),   // raw, re-escape at print site.
			'community_url'      => $community_url,
			'notif_url'          => $notif_url,        // already esc_url'd.
			'unsub_url'          => $unsub_link,       // already esc_url'd, or '' when missing.
			'accent'             => $accent,           // raw hex (attribute-escaped in template).
			'logo_url'           => '' !== $logo_url ? esc_url( $logo_url ) : '',
			'cta_text'           => $cta_text,
			'cta_url'            => $community_url,
			'message'            => $message,          // raw — template esc_html's it.
			'footer_text'        => \Jetonomy\footer_text( (string) ( $settings['email_footer_text'] ?? '' ) ),
			'post_title'         => (string) ( $extra['post_title'] ?? '' ),
			'actor_display_name' => (string) ( $extra['actor_display_name'] ?? '' ),
			'reply_excerpt'      => (string) ( $extra['reply_excerpt'] ?? '' ),
			'space_title'        => (string) ( $extra['space_title'] ?? '' ),
			'user'               => $user,
		);

		/**
		 * Filter the full context passed into email templates. Add new keys
		 * here to make them available inside base.php and type-specific
		 * templates. Don't drop required keys — templates expect them.
		 *
		 * @param array    $ctx  Template context.
		 * @param string   $type Notification type.
		 * @param \WP_User $user Recipient.
		 */
		$ctx = (array) apply_filters( 'jetonomy_email_template_context', $ctx, $type, $user );

		$template_file = self::locate_email_template( $type );

		ob_start();
		include $template_file;
		$html = (string) ob_get_clean();

		/**
		 * Final filter on the rendered HTML. Integrators can inject tracking
		 * pixels, rewrite links, or A/B-test templates by returning a new
		 * HTML string.
		 *
		 * @param string    $html The rendered branded email HTML.
		 * @param string    $type Notification type.
		 * @param \WP_User  $user Recipient.
		 */
		return (string) apply_filters( 'jetonomy_email_html', $html, $type, $user );
	}

	/**
	 * Notify the requester that their join request was approved.
	 */
	public function on_join_request_approved( int $space_id, int $user_id, int $reviewed_by ): void {
		$space = Space::find( $space_id );
		/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
		$name = $space ? $space->title : sprintf( __( 'the %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
		$url  = $space ? \Jetonomy\route_url( 'space', $space->slug ) : '';
		self::create_and_maybe_email(
			$user_id,
			$reviewed_by,
			'join_request_result',
			'space',
			$space_id,
			/* translators: %s: space name */
			sprintf( __( 'Your request to join %s was approved', 'jetonomy' ), $name ),
			$url
		);
	}

	/**
	 * Notify the requester that their join request was declined.
	 */
	public function on_join_request_denied( int $space_id, int $user_id, int $reviewed_by ): void {
		$space = Space::find( $space_id );
		/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
		$name = $space ? $space->title : sprintf( __( 'the %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );
		self::create_and_maybe_email(
			$user_id,
			$reviewed_by,
			'join_request_result',
			'space',
			$space_id,
			/* translators: %s: space name */
			sprintf( __( 'Your request to join %s was not approved', 'jetonomy' ), $name )
		);
	}

	/**
	 * Notify space admins/moderators when a join request is submitted.
	 */
	public function on_join_request( int $space_id, int $user_id, string $message ): void {
		$space = Space::find( $space_id );
		/* translators: %s: the singular space label the site owner configured (e.g. space, group). */
		$space_name = $space ? $space->title : sprintf( __( 'the %s', 'jetonomy' ), \Jetonomy\space_label( false, true ) );

		// Collect recipients: space-level admins/moderators + WP-level admins.
		$recipient_ids = array();

		// 1. Space-level admins and moderators from jt_space_members.
		$space_admins = \Jetonomy\Models\SpaceMember::staff_user_ids( $space_id );
		foreach ( $space_admins as $admin_id ) {
			$recipient_ids[ (int) $admin_id ] = true;
		}

		// 2. WP-level admins who can manage spaces globally.
		$wp_admins = get_users(
			array(
				'capability__in' => array( 'jetonomy_manage_spaces', 'manage_options' ),
				'fields'         => 'ID',
			)
		);
		foreach ( $wp_admins as $admin_id ) {
			$recipient_ids[ (int) $admin_id ] = true;
		}

		$notify_message = sprintf(
			/* translators: 1: user display name, 2: space name */
			__( '%1$s requested to join %2$s', 'jetonomy' ),
			\Jetonomy\user_display_name( $user_id ) ?: __( 'Someone', 'jetonomy' ),
			$space_name
		);

		foreach ( array_keys( $recipient_ids ) as $mod_id ) {
			if ( $mod_id === $user_id ) {
				continue;
			}
			// 1.4.0 C.2 fix: build the action URL per-recipient. Space mods
			// without WP admin caps were getting an `admin_url(...)` link that
			// 403'd on click — they own the space but not wp-admin. Front-end
			// space-mod queue at /community/s/:slug/mod/ now carries the same
			// approve / decline UI for them.
			$space_url = \Jetonomy\join_request_url_for( $mod_id, $space );
			self::create_and_maybe_email(
				$mod_id,
				$user_id,
				'join_request',
				'space',
				$space_id,
				$notify_message,
				$space_url
			);
		}
	}

	private function get_post_url( object $post ): string {
		$space = $post->space_id ? Space::find( (int) $post->space_id ) : null;
		if ( ! $space ) {
			return \Jetonomy\base_url() . '/';
		}
		return \Jetonomy\route_url( 'post', $space->slug, $post->slug );
	}

	/**
	 * URL for a notification that is ABOUT a specific reply.
	 *
	 * Email parity: the link in the email and the link in the web/REST inbox
	 * are the same paged, anchored deep link, because both resolve through
	 * \Jetonomy\reply_permalink(), so the reader lands on the reply that pinged them,
	 * not the top of the thread.
	 *
	 * get_post_url() is deliberately left alone: it still serves the
	 * notifications that really are about the POST (votes, moderation,
	 * mentions on the post body), where a reply fragment would be wrong.
	 *
	 * @param object $post     Post row.
	 * @param int    $reply_id Reply the notification concerns.
	 */
	private function get_reply_url( object $post, int $reply_id ): string {
		$space = $post->space_id ? Space::find( (int) $post->space_id ) : null;
		if ( ! $space ) {
			return \Jetonomy\base_url() . '/';
		}
		// Falls back to the bare topic URL if the reply can't be resolved
		// (deleted between write and dispatch on the deferred fan-out path) —
		// a link to the thread beats a link to nothing.
		$url = \Jetonomy\reply_permalink( (string) $space->slug, (string) $post->slug, $reply_id );
		return '' !== $url ? $url : $this->get_post_url( $post );
	}
}
