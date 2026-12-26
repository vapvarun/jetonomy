<?php
/**
 * Phase 2: Model Unit Tests
 *
 * Exercises the model and permission layer directly — no HTTP round-trip.
 * Each test validates a discrete unit of business logic, isolates the
 * side-effects to temporary rows, and cleans up after itself.
 *
 * @package Jetonomy\QA
 * @since   1.0.0
 */

namespace Jetonomy\QA;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\AccessRule;
use Jetonomy\Models\Category;
use Jetonomy\Models\Import_Map;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Restriction;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\Subscription;
use Jetonomy\Models\UserProfile;
use Jetonomy\Models\Tag;
use Jetonomy\Models\Notification;
use Jetonomy\Models\Post;
use Jetonomy\Permissions\Permission_Engine;
use Jetonomy\Permissions\Rate_Limiter;
use Jetonomy\Trust\Trust_Evaluator;
use function Jetonomy\table;

class Model_Tests {

	/**
	 * Count of passed tests.
	 *
	 * @var int
	 */
	private int $pass = 0;

	/**
	 * Count of failed tests.
	 *
	 * @var int
	 */
	private int $fail = 0;

	/**
	 * Count of checks that could not run.
	 *
	 * @var int
	 */
	private int $skipped = 0;

	/** Throwaway administrator used wherever a fixture needs an author or moderator. */
	private int $qa_admin = 0;

	// ──────────────────────────────────────────────────────────────────────────
	// Public API
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Run all Phase-2 model unit tests.
	 *
	 * @return array{ pass: int, fail: int, skipped: int }
	 */
	public function run(): array {
		global $wpdb;

		// A throwaway administrator, so fixtures never author as, or award reputation / gamification points to, the real admin.
		$suffix         = uniqid( '', false );
		$this->qa_admin = (int) wp_insert_user( array( 'user_login' => 'jt_qa_mt_admin_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'mt-admin-' . $suffix . '@example.test', 'role' => 'administrator' ) );
		$admin_id       = $this->qa_admin;

		// Find a test space for membership checks.
		$spaces_table = table( 'spaces' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$space = $wpdb->get_row( "SELECT * FROM {$spaces_table} WHERE status = 'active' LIMIT 1" );

		// ── Permission_Engine ─────────────────────────────────────────────────
		\WP_CLI::log( '  Permission_Engine' );

		// 1. Admin can create_posts, create_replies, vote, flag, edit_others_posts, move_posts.
		$admin_actions = array( 'create_posts', 'create_replies', 'vote', 'flag', 'edit_others_posts', 'move_posts' );
		foreach ( $admin_actions as $action ) {
			$space_ctx = $space ? (int) $space->id : null;
			$can       = Permission_Engine::can( $admin_id, $action, $space_ctx );
			$this->check( "PE1: admin can '{$action}'", $can );
		}

		// 2. Guest (user 0) cannot create_posts.
		$guest_can = Permission_Engine::can( 0, 'create_posts', $space ? (int) $space->id : null );
		$this->check( 'PE2: guest cannot create_posts', ! $guest_can );

		// ── Rate_Limiter ──────────────────────────────────────────────────────
		\WP_CLI::log( '  Rate_Limiter' );

		// 3. Admin bypasses all rate limits.
		$admin_rate_ok = Rate_Limiter::check( $admin_id, 'vote', 0 );
		$this->check( 'RL3: admin bypasses vote rate limit', $admin_rate_ok );

		// 4. TL0 user hits limit after N+1 votes (uses transient injection).
		$fake_tl0_id = 999997; // Unlikely real user ID.
		$key         = "jetonomy_rate_{$fake_tl0_id}_vote";
		set_transient( $key, 9999, 60 ); // Simulate over-limit.
		$tl0_blocked = ! Rate_Limiter::check( $fake_tl0_id, 'vote', 0 );
		delete_transient( $key );
		$this->check( 'RL4: TL0 user blocked when over vote limit', $tl0_blocked );

		// ── SpaceMember ───────────────────────────────────────────────────────
		\WP_CLI::log( '  SpaceMember' );

		if ( $space ) {
			$space_id = (int) $space->id;

			// 5. Admin is member of test space (a throwaway admin joined for the check, removed after).
			SpaceMember::add( $space_id, $admin_id, 'admin' );
			$is_member = SpaceMember::is_member( $space_id, $admin_id );
			$this->check( 'SM5: admin is_member of test space', $is_member );

			// 6. get_role returns a valid role string.
			$role = SpaceMember::get_role( $space_id, $admin_id );
			$this->check( 'SM6: get_role returns non-empty string', ! empty( $role ) );
			SpaceMember::remove( $space_id, $admin_id );
		} else {
			$this->skip( 'SM5: is_member', 'no space' );
			$this->skip( 'SM6: get_role', 'no space' );
		}

		// SM7: joining a space that does not exist (deleted, or id 0) is refused and stores nothing.
		$gone    = SpaceMember::add( 0, $this->qa_admin );
		$missing = SpaceMember::add( 2147483000, $this->qa_admin );
		$this->check( 'SM7: joining a deleted or missing space is refused and stores no row', is_wp_error( $gone ) && is_wp_error( $missing ) && null === SpaceMember::get_role( 0, $this->qa_admin ) && null === SpaceMember::get_role( 2147483000, $this->qa_admin ) );

		// ── Restriction ───────────────────────────────────────────────────────
		\WP_CLI::log( '  Restriction' );

		// Create a temporary test user for ban/silence tests.
		$ts       = time();
		$test_uid = wp_insert_user( array(
			'user_login' => 'jt_qa_model_' . $ts,
			'user_pass'  => wp_generate_password( 16 ),
			'user_email' => 'jt-qa-model-' . $ts . '@test.local',
			'role'       => 'subscriber',
		) );
		$test_uid = ( $test_uid && ! is_wp_error( $test_uid ) ) ? (int) $test_uid : 0;

		if ( $test_uid ) {
			// 7. is_banned: create global_ban → true → remove → false.
			$ban_id    = Restriction::ban( $test_uid, 'global_ban', $admin_id, null, 'Model test ban' );
			$is_banned = Restriction::is_banned( $test_uid );
			$this->check( 'RE7: is_banned = true after ban', $is_banned );

			Restriction::remove_ban( $ban_id );
			$is_unbanned = ! Restriction::is_banned( $test_uid );
			$this->check( 'RE7: is_banned = false after remove_ban', $is_unbanned );

			// 8. is_silenced: create silence → true → remove → false.
			$sil_id      = Restriction::ban( $test_uid, 'silence', $admin_id, null, 'Model test silence' );
			$is_silenced = Restriction::is_silenced( $test_uid );
			$this->check( 'RE8: is_silenced = true after silence', $is_silenced );

			Restriction::remove_ban( $sil_id );
			$is_unsilenced = ! Restriction::is_silenced( $test_uid );
			$this->check( 'RE8: is_silenced = false after remove_ban', $is_unsilenced );

			// 9. is_space_banned: requires a space.
			if ( $space ) {
				$space_id    = (int) $space->id;
				$spban_id    = Restriction::ban( $test_uid, 'space_ban', $admin_id, $space_id, 'Model test space ban' );
				$is_sp_banned = Restriction::is_space_banned( $test_uid, $space_id );
				$this->check( 'RE9: is_space_banned = true after space_ban', $is_sp_banned );

				Restriction::remove_ban( $spban_id );
				$is_sp_unbanned = ! Restriction::is_space_banned( $test_uid, $space_id );
				$this->check( 'RE9: is_space_banned = false after remove_ban', $is_sp_unbanned );
			} else {
				$this->skip( 'RE9: is_space_banned', 'no space' );
				$this->skip( 'RE9: is_space_banned false after remove', 'precondition not met' );
			}

			wp_delete_user( $test_uid );
		} else {
			$this->skip( 'RE7: ban/unban', 'test user creation failed' );
			$this->skip( 'RE7: unban check', 'precondition not met' );
			$this->skip( 'RE8: silence/unsilence', 'precondition not met' );
			$this->skip( 'RE8: unsilence check', 'precondition not met' );
			$this->skip( 'RE9: space ban', 'precondition not met' );
			$this->skip( 'RE9: space unban check', 'precondition not met' );
		}

		// ── UserProfile ───────────────────────────────────────────────────────
		\WP_CLI::log( '  UserProfile' );

		// 10. find_or_create returns valid profile object.
		$profile = UserProfile::find_or_create( $admin_id );
		$this->check( 'UP10: find_or_create returns object with user_id', isset( $profile->user_id ) && (int) $profile->user_id === $admin_id );

		// ── Tag ───────────────────────────────────────────────────────────────
		\WP_CLI::log( '  Tag' );

		// 11. find_or_create returns ID; find_by_slug finds the same row; cleanup.
		$tag_name = 'qa-model-tag-' . time();
		$tag_id   = Tag::find_or_create( $tag_name );
		$this->check( 'TA11: find_or_create returns positive ID', $tag_id > 0 );

		$found_tag = Tag::find_by_slug( sanitize_title( $tag_name ) );
		$this->check( 'TA11: find_by_slug returns the same row', $found_tag && (int) $found_tag->id === $tag_id );

		// Cleanup tag directly.
		$tags_tbl = table( 'tags' );
		$wpdb->delete( $tags_tbl, array( 'id' => $tag_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// ── Notification ──────────────────────────────────────────────────────
		\WP_CLI::log( '  Notification' );

		// 12. unread_count returns integer >= 0.
		$count = Notification::unread_count( $admin_id );
		$this->check( 'NO12: unread_count returns integer >= 0', is_int( $count ) && $count >= 0, "count={$count}" );

		// ── Trust_Evaluator ───────────────────────────────────────────────────
		\WP_CLI::log( '  Trust_Evaluator' );

		// 13. Known stats below L1 threshold → level 0.
		$level_0 = Trust_Evaluator::evaluate_level( array(
			'post_count'       => 0,
			'days_active'      => 0,
			'reputation'       => 0,
			'replies_received' => 0,
		) );
		$this->check( 'TE13: evaluate_level with zero stats → 0', 0 === $level_0, "got {$level_0}" );

		// 14. Known stats meeting L1 threshold → level >= 1.
		// Use values that comfortably exceed the default L1 requirements
		// (posts >= 5, days_active >= 3, replies_received >= 10).
		$level_1 = Trust_Evaluator::evaluate_level( array(
			'post_count'       => 10,
			'days_active'      => 7,
			'reputation'       => 0,
			'replies_received' => 15,
		) );
		$this->check( 'TE14: evaluate_level with L1 stats → >= 1', $level_1 >= 1, "got {$level_1}" );

		$this->test_reorder();
		$this->test_space_ownership_transfer();
		$this->test_space_hand_over_rules();
		$this->test_space_purge_stops_on_db_error();
		$this->test_space_purge_retry_cap();
		// These cancel real jobs to observe their own: the site's queued copies are set aside and put back.
		Queue_Isolation::run( array( \Jetonomy\Cron::PUBLISH_HOOK ), fn() => $this->test_publish_retry_cap() );
		Queue_Isolation::run( array( \Jetonomy\Cron::DUE_HOOK ), fn() => $this->test_due_jobs() );
		Queue_Isolation::run( array( 'jetonomy_trust_evaluation_batch' ), fn() => $this->test_trust_candidates() );
		$this->test_recurring_registry();
		$this->test_topic_data_integrity();
		$this->test_category_visibility();
		$this->test_child_space_in_category_listing();
		$this->test_leaderboard_ranking();
		$this->test_reply_count_moderation();
		$this->test_bbpress_import_scope();
		$this->test_media_cleanup_scope();
		$this->test_category_space_count();
		$this->test_category_hierarchy_rules();
		$this->test_category_slug_and_colour();
		$this->test_demo_data_route();
		$this->test_breadcrumb_placement();
		$this->test_search_adapter_routing();
		$this->test_notification_read_for_object();
		$this->test_anonymous_author_masked_everywhere();
		$this->test_category_sibling_reorder();
		$this->test_notification_space_read_gate();
		$this->test_subscriber_fanout_batches();
		$this->test_count_label_plurals();
		$this->test_edited_marker();
		$this->test_upload_box_rules();
		$this->test_queue_cancel();
		$this->test_queue_prune_history();
		$this->test_ability_mark_read_scope();
		$this->test_app_strings_defined();
		$this->test_import_map();
		$this->test_recount_backfill();
		$this->test_demo_users();

		$this->check_delete_contract( $admin_id );
		$this->check_shortcode_ref_contract();
		$this->check_settings_round_trip();
		$this->check_template_include_contract();
		$this->check_scheduled_contract();
		$this->check_import_status_mapping();
		$this->check_robots_single_emitter();
		$this->check_subspace_listing();
		$this->check_split_leaves_a_trace();
		$this->check_follow_visibility();
		$this->check_online_status_visibility();
		$this->check_reparent_on_delete();
		$this->check_2_0_7_fixes();

		wp_set_current_user( 0 );
		wp_delete_user( $this->qa_admin );

		return array( 'pass' => $this->pass, 'fail' => $this->fail, 'skipped' => $this->skipped );
	}

	/**
	 * 2.0.7 QA fixes. Each check failed on 2.0.6.
	 *
	 * VD1-VD2 removing a vote through DELETE takes back reputation and the notification (10430806939)
	 * SN1     a silenced member cannot start a space (10431281298)
 * AU1     off-site address settings take only full addresses (10469968650)
 * MS1     the gate sentence keeps German nouns capitalised (10469968511)
 * GG1     the membership gate sentences need no article in German (10483361510)
 * AC1-AC4 Accept and Unaccept are offered only where they succeed: Q&A spaces, unsilenced authors (10469967795)
	 * GP1     a private community admits no signed-out visitor at the engine (10430808705)
	 * OR1-OR2 overlapping rules: most generous wins; an exact duplicate is refused (10435942224)
	 * LP1     a level is named and typed by its adapter's prefix, even when the catalog omits it (10436110349)
	 * BR1     a space ban is visible to the roster in one lookup (10430978086)
	 * MN1     the public members search never matches an email address (10430894693)
	 * LV1     the leave confirm follows the join policy (10483409032)
	 * RM1-RM3 Permissions: the reset copies Subscriber, ticking only adds, Join matches the route (10463415760)
	 * RM4-RM5 a role without WordPress read is shown only Read, and never holds a ticked write (10483588613, QA J22)
	 * SI1     space and topic pages fall back to the Default share image, SEO Pro on or off (10483605549)
	 * RT1-RT2 Report follows Permission_Engine::can( flag ) on the route and the buttons (10483720093)
	 * SX1     a new space drops the cached sitemap (10430894693)
	 * IS1-IS2 import slugs: NFD accents fold without intl; wpForo boards never share a category (10441705185, 10441707350)
	 */
	private function check_2_0_7_fixes(): void {
		global $wpdb;
		$suffix = uniqid( '', false );
		$users  = array();
		$mk     = static function ( string $login, string $role = 'subscriber', string $name = '' ) use ( &$users ): int {
			$id = (int) wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.test', 'role' => $role, 'display_name' => $name ?: $login ) );
			if ( $id > 0 ) {
				$users[] = $id;
			}
			return $id;
		};
		$author = $mk( 'jt_qa_207a_' . $suffix );
		$voter  = $mk( 'jt_qa_207v_' . $suffix );
		$space  = (int) Space::create( array( 'title' => 'QA 207 ' . $suffix, 'slug' => 'qa-207-' . $suffix, 'type' => 'forum', 'visibility' => 'public', 'join_policy' => 'open' ) );

		if ( $space > 0 && $author > 0 && $voter > 0 ) {
			// VD1-VD2.
			$topic = \Jetonomy\Models\Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'QA 207 vote ' . $suffix, 'slug' => 'qa-207-vote-' . $suffix, 'content' => 'x', 'status' => 'publish' ) );
			$topic = is_int( $topic ) ? $topic : 0;
			$rep   = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT reputation FROM ' . table( 'user_profiles' ) . ' WHERE user_id = %d', $author ) );
			$notes = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . table( 'notifications' ) . ' WHERE user_id = %d', $author ) );
			UserProfile::find_or_create( $author );
			$rep0  = $rep();
			$note0 = $notes();
			wp_set_current_user( $voter );
			$up = new \WP_REST_Request( 'POST', "/jetonomy/v1/posts/{$topic}/vote" );
			$up->set_body_params( array( 'value' => 1 ) );
			rest_do_request( $up );
			$rep1 = $rep();
			rest_do_request( new \WP_REST_Request( 'DELETE', "/jetonomy/v1/posts/{$topic}/vote" ) );
			\Jetonomy\Cache::reset_memos();
			$this->check( 'VD1: removing a vote through DELETE takes back the reputation it gave', $topic > 0 && $rep1 > $rep0 && $rep() === $rep0, "before={$rep0} voted={$rep1} after=" . $rep() );
			$this->check( 'VD2: removing a vote through DELETE takes back its notification', $notes() === $note0, "before={$note0} after=" . $notes() );
			wp_set_current_user( 0 );

			// SN1.
			$grant = static fn(): bool => true;
			add_filter( 'jetonomy_can_create_space_frontend', $grant );
			$sil = Restriction::ban( $voter, 'silence', $this->qa_admin, null, 'QA 207' );
			Restriction::reset_memo();
			\Jetonomy\Cache::reset_memos();
			$this->check( 'SN1: a silenced member cannot start a space, even with the right role', ! \Jetonomy\Permissions\Capabilities::can_create_space_frontend( $voter ) );
			remove_filter( 'jetonomy_can_create_space_frontend', $grant );
			if ( $sil > 0 ) {
				Restriction::remove_ban( $sil );
			}

			// AC1-AC3. The Accept offer matches what accepting would do.
			$topic_row = \Jetonomy\Models\Post::find( $topic );
			$this->check( 'AC1: outside a Q&A space the topic author is not offered Accept', $topic_row && ! \Jetonomy\Models\Reply::viewer_can_accept( $author, $topic_row ) );
			Space::update( $space, array( 'type' => 'qa' ) );
			\Jetonomy\Cache::reset_memos();
			$qa_row = Space::find( $space );
			$this->check( 'AC2: in a Q&A space the topic author is offered Accept, another member is not', $topic_row && \Jetonomy\Models\Reply::viewer_can_accept( $author, $topic_row, $qa_row ) && ! \Jetonomy\Models\Reply::viewer_can_accept( $voter, $topic_row, $qa_row ) );
			$sil = Restriction::ban( $author, 'silence', $this->qa_admin, null, 'QA 207' );
			Restriction::reset_memo();
			\Jetonomy\Cache::reset_memos();
			$this->check( 'AC3: a silenced topic author is not offered Accept', $topic_row && ! \Jetonomy\Models\Reply::viewer_can_accept( $author, $topic_row, $qa_row ) );

			// AC4. Unaccept follows the same rule on the accepted reply's card.
			$ac_reply = (int) \Jetonomy\Models\Reply::create( array( 'post_id' => $topic, 'author_id' => $voter, 'content' => '<p>QA AC4</p>', 'status' => 'publish' ) );
			\Jetonomy\Models\Reply::accept_as_answer( $ac_reply, 0 );
			$ac_card = static function () use ( $ac_reply, $topic, $space ): string {
				\Jetonomy\Cache::reset_memos();
				ob_start();
				\Jetonomy\Template_Loader::partial(
					'reply-card',
					array(
						'reply' => \Jetonomy\Models\Reply::find( $ac_reply ),
						'post'  => \Jetonomy\Models\Post::find( $topic ),
						'space' => Space::find( $space ),
					)
				);
				return (string) ob_get_clean();
			};
			wp_set_current_user( $author );
			$ac_silenced = $ac_card();
			if ( $sil > 0 ) {
				Restriction::remove_ban( $sil );
			}
			Restriction::reset_memo();
			$ac_live = $ac_card();
			wp_set_current_user( 0 );
			$this->check( 'AC4: a silenced topic author is not offered Unaccept; once unsilenced they are', ! str_contains( $ac_silenced, 'actions.unacceptReply' ) && str_contains( $ac_live, 'actions.unacceptReply' ) );
			Restriction::reset_memo();
			Space::update( $space, array( 'type' => 'forum' ) );
			\Jetonomy\Cache::reset_memos();

			// MS1. A mid-sentence noun keeps its capital where every noun has one.
			$de = static fn(): string => 'de_DE';
			add_filter( 'determine_locale', $de );
			$kurs = \Jetonomy\mid_sentence( 'Kurs' );
			remove_filter( 'determine_locale', $de );
			$this->check( 'MS1: a mid-sentence noun keeps its capital in German and is lowercased in English', 'Kurs' === $kurs && 'course' === \Jetonomy\mid_sentence( 'Course' ), "de={$kurs}" );

			// GG1. The membership gate puts no owner label after "this": German
			// needs an article the slot cannot carry. The sentences read in German.
			$gg_src  = (string) file_get_contents( JETONOMY_DIR . 'templates/views/space.php' );
			$gg_from = strpos( $gg_src, '$_jt_unmet_membership ) ) {' );
			$gg_gate = false === $gg_from ? '' : substr( $gg_src, $gg_from, (int) strpos( $gg_src, "'empty-state'", $gg_from ) - $gg_from );
			$gg_de   = switch_to_locale( 'de_DE' );
			$gg_say  = array( __( 'You get access as soon as you join, and lose it if you leave.', 'jetonomy' ), __( 'Ask a site administrator to add you.', 'jetonomy' ), __( 'Included with %s.', 'jetonomy' ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- read back, not shown.
			if ( $gg_de ) {
				restore_previous_locale();
			}
			$this->check( 'GG1: the membership gate sentences need no article in German', '' !== $gg_gate && ! preg_match( '/__\(\s*\'[^\']*\bthis %/i', $gg_gate ) && ( ! $gg_de || ( str_starts_with( $gg_say[0], 'Du erhältst' ) && 'Enthalten in %s.' === $gg_say[2] ) ), $gg_de ? 'de_DE' : 'no de_DE locale' );

			// AU1. Addresses used off the site must be full addresses.
			$this->check( 'AU1: an off-site address setting refuses a site-relative path and keeps a full one', null === \Jetonomy\absolute_url( '/terms' ) && 'https://example.com/terms' === \Jetonomy\absolute_url( 'https://example.com/terms' ) && '' === \Jetonomy\absolute_url( '' ) );

			// AU2. Relative values saved before 2.0.7 never leave the site: the app
			// config sends '' and the email header falls back to text.
			$au_old = static function ( $o ) {
				return array_merge(
					(array) $o,
					array(
						'terms_url'      => '/terms',
						'support_url'    => '/support',
						'logo_url'       => '/wp-content/uploads/logo.png',
						'email_logo_url' => '/wp-content/uploads/mail.png',
					)
				);
			};
			add_filter( 'option_jetonomy_settings', $au_old );
			$au_cfg  = rest_do_request( new \WP_REST_Request( 'GET', '/jetonomy/v1/app/config' ) )->get_data();
			$au_cfg  = (array) ( $au_cfg['data'] ?? $au_cfg );
			$au_mail = \Jetonomy\Notifications\Notifier::render_email_template( 'mention', 'AU2', wp_get_current_user() );
			remove_filter( 'option_jetonomy_settings', $au_old );
			$au_sent = array_intersect_key( $au_cfg, array_flip( array( 'terms_url', 'support_url', 'logo_url' ) ) );
			$this->check( 'AU2: relative addresses saved before 2.0.7 reach neither the app config nor the email header', array( '' ) === array_values( array_unique( $au_sent ) ) && 3 === count( $au_sent ) && ! str_contains( $au_mail, 'uploads/mail.png' ), wp_json_encode( $au_sent ) );

			// GP1.
			$private = static function ( $o ) {
				$o               = (array) $o;
				$o['guest_read'] = false;
				return $o;
			};
			add_filter( 'option_jetonomy_settings', $private );
			\Jetonomy\Cache::reset_memos();
			$guest_reads = Permission_Engine::can( 0, 'read', $space );
			remove_filter( 'option_jetonomy_settings', $private );
			\Jetonomy\Cache::reset_memos();
			$this->check( 'GP1: on a private community a signed-out visitor cannot read even a public space', ! $guest_reads && Permission_Engine::can( 0, 'read', $space ) );

			// OR1-OR2.
			Space::update( $space, array( 'visibility' => 'private', 'join_policy' => 'approval' ) );
			// Read first: 2.0.6 returned the first match, so this order fails there.
			AccessRule::create( array( 'space_id' => $space, 'rule_type' => 'role', 'rule_value' => 'subscriber', 'grants' => 'read', 'priority' => 0 ) );
			AccessRule::create( array( 'space_id' => $space, 'rule_type' => 'logged_in', 'rule_value' => '1', 'grants' => 'participate', 'priority' => 0 ) );
			AccessRule::reset_memo();
			$won = AccessRule::resolve_access( $voter, $space );
			$this->check( 'OR1: when two rules match, the most generous grant wins', 'participate' === ( $won['grants'] ?? '' ), 'got ' . ( $won['grants'] ?? 'none' ) );
			$dup = AccessRule::duplicate_error( $space, 'role', 'subscriber' );
			$this->check( 'OR2: a second rule with the same type and value is refused', is_wp_error( $dup ) && null === AccessRule::duplicate_error( $space, 'role', 'editor' ) );
			$wpdb->delete( table( 'access_rules' ), array( 'space_id' => $space ) );
			AccessRule::reset_memo();

			// VR1. Removing a vote fires jetonomy_after_vote with 0; it must not log a vote.
			$voted = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . table( 'activity_log' ) . " WHERE user_id = %d AND action = 'voted'", $voter ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$v0    = $voted();
			// A type no notifier or counter acts on, so only the activity log
			// listener reacts and no notification row is left behind.
			do_action( 'jetonomy_after_vote', 'qa_probe', 0, $voter, 0 );
			$v1 = $voted();
			do_action( 'jetonomy_after_vote', 'qa_probe', 0, $voter, 1 );
			$v2 = $voted();
			$this->check( 'VR1: a removed vote logs no vote activity, a cast vote does', $v0 === $v1 && $v2 === $v1 + 1, "before=$v0 removed=$v1 cast=$v2" );
			$wpdb->delete( table( 'activity_log' ), array( 'user_id' => $voter, 'action' => 'voted' ) );

			// AM1. The rule-admitted list is memoized per request, so it must
			// follow a rule write and a ban made in the same request.
			$admitted = static fn(): bool => in_array( (int) $space, AccessRule::admitted_space_ids( $voter ), true );
			$no_rule  = $admitted();
			$rule_id  = AccessRule::create( array( 'space_id' => $space, 'rule_type' => 'logged_in', 'rule_value' => '1', 'grants' => 'read', 'priority' => 0 ) );
			$by_rule  = $admitted();
			$am_ban   = Restriction::ban( $voter, 'space_ban', $this->qa_admin, $space, 'QA AM1' );
			$banned   = $admitted();
			if ( $am_ban > 0 ) {
				Restriction::remove_ban( $am_ban );
			}
			$this->check( 'AM1: the rule-admitted space list follows a new rule and a ban in the same request', ! $no_rule && $rule_id && $by_rule && ! $banned, "no_rule=$no_rule by_rule=$by_rule banned=$banned" );
			$wpdb->delete( table( 'access_rules' ), array( 'space_id' => $space ) );
			AccessRule::reset_memo();

			// BR1.
			$ban  = Restriction::ban( $voter, 'space_ban', $this->qa_admin, $space, 'QA 207' );
			$bans = Restriction::active_rows_for_users( array( $voter, $author ), $space );
			$this->check( 'BR1: the roster sees who is banned from this space, and only them', $ban > 0 && isset( $bans[ $voter ] ) && (int) $bans[ $voter ]->id === $ban && ! isset( $bans[ $author ] ) );
			if ( $ban > 0 ) {
				Restriction::remove_ban( $ban );
			}

			// MN1.
			$named = $mk( 'jt_qa_207n_' . $suffix, 'subscriber', 'QA Zephyr ' . $suffix );
			SpaceMember::add( $space, $named, 'member' );
			$this->check( 'MN1: the public members search matches names, never email addresses', 1 === SpaceMember::count_by_space( $space, 'Zephyr ' . $suffix, true ) && 0 === SpaceMember::count_by_space( $space, 'jt_qa_207n_' . $suffix . '@', true ) );

			// LV1. The leave confirm says how a member gets back in, by join policy.
			Space::update( $space, array( 'join_policy' => 'approval' ) );
			\Jetonomy\Cache::reset_memos();
			wp_set_current_user( $named );
			ob_start();
			\Jetonomy\Template_Loader::partial( 'space-header', array( 'space' => Space::find( $space ) ) );
			$lv_head = (string) ob_get_clean();
			wp_set_current_user( 0 );
			Space::update( $space, array( 'join_policy' => 'open' ) );
			$lv_say = \Jetonomy\Template_Loader::app_i18n()['leaveRejoin'] ?? array();
			$this->check( 'LV1: Leave carries the join policy, and approval and invite spaces do not promise an instant rejoin', str_contains( $lv_head, 'data-join-policy="approval"' ) && 3 === count( array_unique( array_filter( array( $lv_say['open'] ?? '', $lv_say['approval'] ?? '', $lv_say['invite'] ?? '' ) ) ) ) );

			// RM1-RM3. A custom role on the Permissions tab: the table shows what it
			// holds, ticking only adds, and Join is offered only where it works.
			$pm_caps_was = get_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, array() );
			add_role( 'jt_qa_pm_' . $suffix, 'QA PM', array( 'read' => true ) );
			add_role( 'jt_qa_pmx_' . $suffix, 'QA PMX', array() );
			$pm_user = $mk( 'jt_qa_pm_' . $suffix, 'jt_qa_pm_' . $suffix );
			$pm_bare = $mk( 'jt_qa_pmx_' . $suffix, 'jt_qa_pmx_' . $suffix );
			SpaceMember::add( $space, $pm_user, 'member' );
			$pm_role  = 'jt_qa_pm_' . $suffix;
			$pm_admin = new \Jetonomy\Admin\Admin();
			$pm_save  = static function ( array $caps, string $reset = '' ) use ( $pm_admin, $pm_role ): array {
				wp_set_current_user( 1 );
				$pm_admin->sanitize_settings(
					array(
						'role_caps_submitted' => 1,
						'role_caps'           => array( $pm_role => $caps ) + array_diff_key( \Jetonomy\Permissions\Capabilities::effective_map(), array( 'administrator' => 1 ) ),
						'role_caps_reset'     => $reset,
						'role_caps_roles'     => array( $pm_role ),
					)
				);
				wp_set_current_user( 0 );
				\Jetonomy\Cache::reset_memos();
				$stored = get_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, array() );
				return is_array( $stored ) && array_key_exists( $pm_role, $stored ) ? (array) $stored[ $pm_role ] : array( 'unmapped' );
			};
			// What the table shows ticked for a role nobody mapped: the engine's
			// member-grade fallback plus joining.
			$pm_shown     = array( 'jetonomy_read', 'jetonomy_create_posts', 'jetonomy_create_replies', 'jetonomy_vote', 'jetonomy_flag', 'jetonomy_edit_own_posts', 'jetonomy_delete_own_posts', 'jetonomy_join_spaces' );
			$pm_untouched = $pm_save( $pm_shown );
			$pm_more      = $pm_save( array_merge( $pm_shown, array( 'jetonomy_upload_media' ) ) );
			clean_user_cache( $pm_user );
			$pm_keeps     = Permission_Engine::can( $pm_user, 'create_posts', $space ) && Permission_Engine::can( $pm_user, 'create_replies', $space ) && Permission_Engine::can( $pm_user, 'vote', $space ) && SpaceMember::may_join_spaces( $pm_user );
			$pm_save( array() );
			$pm_reset = $pm_save( array(), $pm_role );
			$pm_sub   = \Jetonomy\Permissions\Capabilities::effective_map()['subscriber'];
			sort( $pm_reset );
			sort( $pm_sub );
			$this->check( 'RM1: "Give members the same access as the Subscriber role" copies Subscriber\'s boxes into the role', $pm_reset === $pm_sub );
			$this->check( 'RM2: a custom role saved untouched stays on its fallback, and one more ticked box keeps everything it had', array( 'unmapped' ) === $pm_untouched && in_array( 'jetonomy_upload_media', $pm_more, true ) && $pm_keeps );
			update_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, $pm_caps_was, false );
			\Jetonomy\Permissions\Capabilities::register();
			$this->check( 'RM3: a role without WordPress read is not offered Join, which the join route refuses', ! SpaceMember::may_join_spaces( $pm_bare ) );
			$this->check( 'RM4: the Permissions column for a role without WordPress read ticks only Read, the one thing it gets', array( 'jetonomy_read' ) === \Jetonomy\Permissions\Capabilities::unmapped_caps( 'jt_qa_pmx_' . $suffix ) && ! Permission_Engine::can( $pm_bare, 'create_posts', $space ) );
			// RM5. A stored list ticking Create topics for that role anyway (older
			// data or a tampered save) is applied as Read only since 2.1.0, and the
			// engine refuses it as the write route does, so no New Topic is shown.
			SpaceMember::add( $space, $pm_bare, 'member' );
			update_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, array( 'jt_qa_pmx_' . $suffix => array( 'jetonomy_read', 'jetonomy_create_posts', 'jetonomy_create_replies' ) ), false );
			\Jetonomy\Permissions\Capabilities::register();
			clean_user_cache( $pm_bare );
			\Jetonomy\Cache::reset_memos();
			$rm5_ticked = user_can( $pm_bare, 'jetonomy_create_posts' );
			$rm5_offers = Permission_Engine::can( $pm_bare, 'create_posts', $space ) || Permission_Engine::can( $pm_bare, 'create_replies', $space );
			update_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, $pm_caps_was, false );
			\Jetonomy\Permissions\Capabilities::register();
			\Jetonomy\Cache::reset_memos();
			$this->check( 'RM5: a role without WordPress read never gets writes ticked for it, and the engine refuses them as the write routes do', ! $rm5_ticked && ! $rm5_offers, $rm5_ticked ? 'the ticked cap reached the role' : 'the engine offered a write' );
			remove_role( 'jt_qa_pm_' . $suffix );
			remove_role( 'jt_qa_pmx_' . $suffix );

			// SI1. A space with no cover or SEO image, and a topic in it with no
			// inline image, still share the Default share image, with SEO Pro on or off.
			Space::update( $space, array( 'visibility' => 'public' ) ); // GP1 above left it private, which prints no share meta.
			$si_was                         = get_option( 'jetonomy_settings', array() );
			$si_set                         = is_array( $si_was ) ? $si_was : array();
			$si_set['seo_default_og_image'] = 'https://example.com/qa-share-' . $suffix . '.png';
			update_option( 'jetonomy_settings', $si_set );
			$si_slug = (string) Space::find( $space )->slug;
			$si_tag  = '<meta property="og:image" content="' . $si_set['seo_default_og_image'] . '"';
			$si_ok   = true;
			$si_got  = array();
			foreach ( array( \Jetonomy\route_url( 'space', $si_slug ), \Jetonomy\route_url( 'post', $si_slug, (string) \Jetonomy\Models\Post::find( (int) $topic )->slug ) ) as $si_url ) {
				$si_res   = wp_remote_get( $si_url, array( 'timeout' => 20 ) );
				$si_body  = wp_remote_retrieve_body( $si_res );
				$si_ok    = $si_ok && str_contains( $si_body, $si_tag );
				$si_got[] = wp_remote_retrieve_response_code( $si_res ) . ( preg_match( '/<meta property="og:image" content="([^"]*)"/', $si_body, $si_m ) ? ' ' . $si_m[1] : ' no og:image' );
			}
			update_option( 'jetonomy_settings', $si_was );
			$this->check( 'SI1: space and topic pages without an image of their own share the Default share image', $si_ok, implode( '; ', $si_got ) );

			// RT1-RT2. Report follows the engine: with Report off for a role the
			// route refuses and the button is hidden (same can()); a Subscriber
			// and an unmapped role with read may report.
			$fl_was = get_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, array() );
			add_role( 'jt_qa_fl_' . $suffix, 'QA FL', array( 'read' => true ) );
			add_role( 'jt_qa_flu_' . $suffix, 'QA FLU', array( 'read' => true ) );
			$fl_off = $mk( 'jt_qa_fl_' . $suffix, 'jt_qa_fl_' . $suffix );
			$fl_unm = $mk( 'jt_qa_flu_' . $suffix, 'jt_qa_flu_' . $suffix );
			SpaceMember::add( $space, $fl_off, 'member' );
			SpaceMember::add( $space, $fl_unm, 'member' );
			update_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, array( 'jt_qa_fl_' . $suffix => array( 'jetonomy_read', 'jetonomy_create_replies' ) ) + ( is_array( $fl_was ) ? $fl_was : array() ), false );
			\Jetonomy\Permissions\Capabilities::register();
			clean_user_cache( $fl_off );
			\Jetonomy\Cache::reset_memos();
			$fl_refused = \Jetonomy\Moderation\Moderation_Service::check_flag( $fl_off, 'post', (int) $topic );
			$fl_hidden  = ! Permission_Engine::can( $fl_off, 'flag', $space );
			$fl_sub     = \Jetonomy\Moderation\Moderation_Service::check_flag( $voter, 'post', (int) $topic );
			$fl_unmok   = \Jetonomy\Moderation\Moderation_Service::check_flag( $fl_unm, 'post', (int) $topic );
			update_option( \Jetonomy\Permissions\Capabilities::ROLE_CAPS_OPTION, $fl_was, false );
			\Jetonomy\Permissions\Capabilities::register();
			\Jetonomy\Cache::reset_memos();
			remove_role( 'jt_qa_fl_' . $suffix );
			remove_role( 'jt_qa_flu_' . $suffix );
			$this->check( 'RT1: with Report off for a role, POST /flags refuses (403) and the Report button is hidden', is_wp_error( $fl_refused ) && 403 === ( $fl_refused->get_error_data()['status'] ?? 0 ) && $fl_hidden );
			$this->check( 'RT2: a Subscriber and a custom role on the fallback may report a topic they can read', true === $fl_sub && true === $fl_unmok, is_wp_error( $fl_sub ) ? $fl_sub->get_error_code() : ( is_wp_error( $fl_unmok ) ? 'fallback: ' . $fl_unmok->get_error_code() : '' ) );
		} else {
			foreach ( array( 'VD1', 'VD2', 'SN1', 'AC1', 'AC2', 'AC3', 'AC4', 'MS1', 'GG1', 'AU1', 'GP1', 'OR1', 'OR2', 'BR1', 'MN1', 'LV1', 'RM1', 'RM2', 'RM3', 'RM4', 'RM5', 'SI1', 'RT1', 'RT2' ) as $id ) {
				$this->skip( "{$id}: 2.0.7 fixture", 'fixture insert failed' );
			}
		}

		// LP1: the adapter returns nothing from its catalog, as for a trashed course.
		$probe = new class() implements \Jetonomy\Adapters\Membership_Adapter {
			public function is_active(): bool { return true; } // phpcs:ignore
			public function get_user_levels( int $user_id ): array { return array(); } // phpcs:ignore
			public function user_has_level( int $user_id, string $level_id ): bool { return false; } // phpcs:ignore
			public function get_all_levels(): array { return array(); } // phpcs:ignore
			public function get_level_label( string $level_id ): string { return 'Probe course'; } // phpcs:ignore
			public function register_hooks(): void {} // phpcs:ignore
			public function level_prefixes(): array { return array( 'qa207_course_' => 'Course' ); } // phpcs:ignore
		};
		\Jetonomy\Adapters\Adapter_Registry::register_membership( 'qa207', $probe );
		$described = \Jetonomy\Adapters\Adapter_Registry::describe_membership_level( 'qa207_course_9' );
		$this->check( 'LP1: a level is named and typed by its adapter prefix, even when the catalog omits it', 'Probe course' === $described['value'] && 'Course' === $described['kind'], wp_json_encode( $described ) );
		// The registry has no unregister (production never needs one); drop the
		// probe so later checks in this run see only the real adapters.
		$jt_reg = new \ReflectionProperty( \Jetonomy\Adapters\Adapter_Registry::class, 'membership' );
		$jt_reg->setValue( null, array_diff_key( $jt_reg->getValue(), array( 'qa207' => true ) ) );
		( new \ReflectionProperty( \Jetonomy\Adapters\Adapter_Registry::class, 'level_owners' ) )->setValue( null, null );

		// SX1.
		set_transient( 'jt_sitemap_cursors_spaces', array( 'cursors' => array( 1 ) ), HOUR_IN_SECONDS );
		$sm = (int) Space::create( array( 'title' => 'QA 207 sitemap ' . $suffix, 'slug' => 'qa-207-sm-' . $suffix, 'type' => 'forum' ) );
		$this->check( 'SX1: a new space drops the cached sitemap so it is listed now', $sm > 0 && false === get_transient( 'jt_sitemap_cursors_spaces' ) );

		// UT1: uninstall removes every short-prefixed transient family the plugin creates.
		$un_src   = (string) file_get_contents( JETONOMY_DIR . 'uninstall.php' );
		$un_found = array();
		$un_iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( JETONOMY_DIR . 'includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $un_iter as $un_file ) {
			if ( 'php' !== $un_file->getExtension() || false !== strpos( $un_file->getPathname(), '/qa/' ) ) {
				continue;
			}
			$un_code = (string) file_get_contents( $un_file->getPathname() );
			// A literal first argument to a transient call, or a PREFIX constant that feeds one.
			preg_match_all( "/(?:set|get|delete)_transient\(\s*'(jt_[a-z_]+?_?)(?:'|\\\$)/", $un_code, $un_a );
			preg_match_all( "/const\s+\w*PREFIX\w*\s*=\s*'(jt_[a-z_]+_)'/", $un_code, $un_b );
			// A prefix literal concatenated with a variable ('jt_resend_' . $hash) that becomes a transient key.
			preg_match_all( "/'(jt_[a-z]+(?:_[a-z]+)*_)'\\s*\\./", $un_code, $un_c );
			foreach ( array_merge( $un_a[1], $un_b[1], $un_c[1] ) as $un_prefix ) {
				$un_found[ rtrim( $un_prefix, '_' ) . '_' ] = true;
			}
		}
		$un_missing = array();
		foreach ( array_keys( $un_found ) as $un_prefix ) {
			// jt_sitemap_cursors_ is covered by jt_sitemap_; a family is listed when uninstall names it or a shorter family of it.
			$covered = false;
			foreach ( array( $un_prefix, preg_replace( '/^(jt_[a-z]+_).*/', '$1', $un_prefix ) ) as $try ) {
				if ( false !== strpos( $un_src, "'" . $try . "'" ) ) {
					$covered = true;
				}
			}
			if ( ! $covered ) {
				$un_missing[] = $un_prefix;
			}
		}
		$this->check( 'UT1: uninstall removes every jt_ transient family in the code', ! $un_missing && count( $un_found ) >= 6, 'missing: ' . implode( ', ', $un_missing ) . '; found ' . count( $un_found ) );

		// UT2: Action Scheduler's runner event carries args, so only an all-args unschedule clears it, and only when no
		// other active plugin still loads the library.
		// The guard looks for another active plugin's copy by file: class_exists() is always true in a one-process
		// `wp plugin uninstall --deactivate`, where Jetonomy's own copy is still loaded, so the runner was never cleared.
		$un_runner = (bool) preg_match( '/if\s*\(\s*!\s*\$jetonomy_other_as\s*\)\s*\{\s*wp_unschedule_hook\(\s*\'action_scheduler_run_queue\'\s*\)/', $un_src )
			&& false !== strpos( $un_src, "'action-scheduler/action-scheduler.php' )" )
			&& false === strpos( $un_src, "class_exists( 'ActionScheduler' )" )
			&& false === strpos( $un_src, "wp_clear_scheduled_hook( 'action_scheduler_run_queue' )" );
		$this->check( 'UT2: uninstall clears the Action Scheduler runner for all args, only when no other plugin loads it', $un_runner, 'guarded wp_unschedule_hook missing' );
		if ( wp_next_scheduled( 'action_scheduler_run_queue', array( 'WP Cron' ) ) ) {
			$this->check( 'UT2: the runner event has args, so a no-args clear would miss it', false === wp_next_scheduled( 'action_scheduler_run_queue' ) );
		}

		// IS1-IS2.
		$clean = new \ReflectionMethod( \Jetonomy\Import\Importer::class, 'clean_slug' );
		$this->check( 'IS1: decomposed (NFD) accents fold to plain letters in an imported slug', 'naive-uber' === $clean->invoke( null, "nai\u{0308}ve u\u{0308}ber" ) );
		if ( method_exists( \Jetonomy\Import\WPForo_Importer::class, 'board_category_slug' ) ) {
			$board = new \ReflectionMethod( \Jetonomy\Import\WPForo_Importer::class, 'board_category_slug' );
			$taken = array();
			$a     = $board->invokeArgs( null, array( 'Café', 2, &$taken ) );
			$b     = $board->invokeArgs( null, array( 'Cafe!', 3, &$taken ) );
			$c     = $board->invokeArgs( null, array( '???', 4, &$taken ) );
			$this->check( 'IS2: wpForo boards whose titles clean alike still get their own category', $a !== $b && 'imported-wpforo-board-4' === $c, "{$a} | {$b} | {$c}" );
		} else {
			$this->check( 'IS2: wpForo boards whose titles clean alike still get their own category', false, 'no per-board slug helper' );
		}

		foreach ( array( $sm, $space ) as $id ) {
			if ( $id > 0 && Space::find( $id ) ) {
				Space::delete( $id );
			}
		}
		foreach ( $users as $uid ) {
			wp_delete_user( $uid );
		}
	}

	/**
	 * SR1-SR4: a shortcode reference that names nothing must SAY so.
	 *
	 * Every shortcode taking a space or category accepts an id or a slug, and
	 * must answer the same question: does this thing exist? The first pass
	 * verified only jetonomy_space_members' slug branch, so a non-existent
	 * NUMERIC id fell through with a truthy value and the owner was shown an
	 * ordinary empty state - indistinguishable from a real empty space, which is
	 * the confusion the notices exist to end. jetonomy_compose_topic was worse:
	 * its check sat inside the 'fixed' branch while the default mode is
	 * 'picker', so a bogus id rendered a complete working compose form
	 *
	 * Also pins that a slug and the matching numeric id produce the SAME output,
	 * because accepting a slug and then absint()-ing it to 0 silently queried
	 * space 0 and returned nothing.
	 */
	/**
	 * Splitting a reply leaves a trace in the thread it left.
	 *
	 * Split is a MOVE - the reply is trashed from the source thread and becomes
	 * the opening post of a new one. Members following the conversation saw a
	 * reply vanish with no explanation, and the jetonomy_reply_split hook existed
	 * with nothing listening, so the community never learned where it went.
	 *
	 * @return void
	 */
	/**
	 * My Subscriptions lists what the member may still read, and keeps a
	 * trashed topic so they can unfollow it. Before: a private space they had
	 * no access to was listed by title, and a trashed topic vanished with no
	 * way to stop following it.
	 */
	/**
	 * OS1-OS3: a member who hides their online status. With BuddyNext active its presence rules apply on Jetonomy
	 * pages too, the same answer BuddyNext's own profile gives: staff still see the dot, other members and guests do
	 * not. Before: Jetonomy returned false for everyone, staff included, before asking BuddyNext. Without BuddyNext:
	 * nobody else sees it.
	 */
	private function check_online_status_visibility(): void {
		$hidden = (int) wp_insert_user( array( 'user_login' => 'jt_qa_os_h_' . uniqid(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		$other  = (int) wp_insert_user( array( 'user_login' => 'jt_qa_os_o_' . uniqid(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		if ( $hidden <= 0 || $other <= 0 ) {
			$this->skip( 'OS1: online status of a member who hides it', 'fixture users failed' );
			return;
		}
		update_user_meta( $hidden, 'jetonomy_hide_online', 1 );
		$prev = get_current_user_id();
		$sees = static function ( int $viewer ) use ( $hidden ): bool {
			wp_set_current_user( $viewer );
			return UserProfile::is_online( $hidden );
		};
		if ( ! UserProfile::online_choice_available() && class_exists( '\\BuddyNext\\Realtime\\PresenceService' ) ) {
			\BuddyNext\Realtime\PresenceService::write( $hidden, time() );
			// The same answer BuddyNext's own profile gives (BlockService::is_user_online(): can_see() and is_online()).
			$bn = static function ( int $viewer ) use ( $hidden ): bool {
				wp_set_current_user( $viewer );
				return \BuddyNext\Realtime\PresenceService::can_see( $viewer, $hidden ) && \BuddyNext\Realtime\PresenceService::is_online( $hidden );
			};
			$diff = array();
			foreach ( array( 'self' => $hidden, 'staff' => $this->qa_admin, 'member' => $other, 'guest' => 0 ) as $who => $viewer ) {
				if ( $sees( $viewer ) !== $bn( $viewer ) ) {
					$diff[] = $who;
				}
			}
			$this->check( 'OS1: BuddyNext active, Jetonomy shows a hidden member\'s dot exactly as BuddyNext does (self, staff, member, guest)', ! $diff, 'differs for: ' . implode( ', ', $diff ) );
			$this->check( 'OS2: BuddyNext active, staff still see the dot', $sees( $this->qa_admin ) );
			$this->check( 'OS3: BuddyNext active, another member and a guest do not', ! $sees( $other ) && ! $sees( 0 ) );
		} else {
			UserProfile::update_last_seen( $hidden );
			\Jetonomy\Cache::delete( 'online_' . $hidden );
			$this->check( 'OS3: without BuddyNext, another member and a guest do not see a hidden member online', ! $sees( $other ) && ! $sees( 0 ) );
		}
		wp_set_current_user( $prev );
		wp_delete_user( $hidden );
		wp_delete_user( $other );
	}

	private function check_follow_visibility(): void {
		global $wpdb;

		$spaces_table = table( 'spaces' );
		$posts_tbl  = table( 'posts' );
		$space    = static function ( string $visibility ) use ( $wpdb, $spaces_table ): int {
			$wpdb->insert( $spaces_table, array( 'title' => 'QA follow ' . $visibility, 'slug' => 'qa-follow-' . wp_generate_password( 8, false, false ), 'visibility' => $visibility, 'status' => 'active', 'type' => 'forum', 'created_at' => \Jetonomy\now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return (int) $wpdb->insert_id;
		};
		$private = $space( 'private' );
		$public  = $space( 'public' );
		$ruled   = $space( 'private' );
		$rule_id = $ruled > 0 ? AccessRule::create( array( 'space_id' => $ruled, 'rule_type' => 'logged_in', 'rule_value' => '1', 'grants' => 'read' ) ) : 0;
		$wpdb->insert( $posts_tbl, array( 'space_id' => $public, 'author_id' => $this->qa_admin, 'title' => 'QA followed topic', 'slug' => 'qa-followed-' . wp_generate_password( 8, false, false ), 'content' => 'probe', 'status' => 'trash', 'created_at' => \Jetonomy\now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$topic  = (int) $wpdb->insert_id;
		$member = wp_insert_user( array( 'user_login' => 'jt_qa_fl_' . uniqid(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		$member = is_wp_error( $member ) ? 0 : (int) $member;

		if ( $private <= 0 || $public <= 0 || $topic <= 0 || $member <= 0 ) {
			$this->skip( 'FL1: a follow the member can no longer read is not listed', 'fixture insert failed' );
			$this->skip( 'FL2: a trashed topic stays listed as gone', 'precondition not met' );
		} else {
			Subscription::subscribe( $member, 'space', $private );
			Subscription::subscribe( $member, 'space', $public );
			Subscription::subscribe( $member, 'post', $topic );
			$rows  = Subscription::list_for_user( $member );
			$keys  = array_map( static fn( $r ) => $r->object_type . ':' . (int) $r->object_id, $rows );
			$items = Subscription::attach_targets( array_map( static fn( $r ) => array( 'object_type' => $r->object_type, 'object_id' => (int) $r->object_id ), $rows ) );
			$gone  = array_values( array_filter( $items, static fn( $i ) => 'post' === $i['object_type'] && ! $i['exists'] ) );

			$this->check( 'FL1: a follow the member can no longer read is not listed', ! in_array( 'space:' . $private, $keys, true ) && 2 === Subscription::count_for_user( $member ), implode( ',', $keys ) );
			$this->check( 'FL2: a trashed topic stays listed as gone', in_array( 'post:' . $topic, $keys, true ) && 1 === count( $gone ) );

			// A rule admits the member with no roster row; their follow must still list.
			Subscription::subscribe( $member, 'space', $ruled );
			$keys = array_map( static fn( $r ) => $r->object_type . ':' . (int) $r->object_id, Subscription::list_for_user( $member ) );
			$this->check( 'FL3: a follow in a space a rule admits the member to (no roster row) is listed', $rule_id > 0 && in_array( 'space:' . $ruled, $keys, true ), implode( ',', $keys ) );

			// A space ban never removes the roster row; it must still close the lists.
			\Jetonomy\Models\SpaceMember::add( $private, $member );
			$keys = array_map( static fn( $r ) => $r->object_type . ':' . (int) $r->object_id, Subscription::list_for_user( $member ) );
			$was  = in_array( 'space:' . $private, $keys, true );
			\Jetonomy\Models\Restriction::ban( $member, 'space_ban', $this->qa_admin, $private );
			$keys = array_map( static fn( $r ) => $r->object_type . ':' . (int) $r->object_id, Subscription::list_for_user( $member ) );
			$this->check( 'FL4: a roster member banned from a private space no longer lists its follows', $was && ! in_array( 'space:' . $private, $keys, true ), implode( ',', $keys ) );
		}

		$wpdb->delete( table( 'restrictions' ), array( 'user_id' => $member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( table( 'space_members' ), array( 'user_id' => $member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( table( 'subscriptions' ), array( 'user_id' => $member ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $posts_tbl, array( 'id' => $topic ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( table( 'access_rules' ), array( 'space_id' => $ruled ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		AccessRule::reset_memo();
		foreach ( array( $private, $public, $ruled ) as $id ) {
			$wpdb->delete( $spaces_table, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $member > 0 ) {
			wp_delete_user( $member );
		}
	}

	/**
	 * Deleting a space moves its sub-spaces up to its own parent, and a move
	 * that would put a space inside itself is refused. Before: the children kept
	 * a parent_id pointing at the deleted row.
	 */
	private function check_reparent_on_delete(): void {
		$make   = static fn( string $t, int $parent ): int => (int) Space::create( array( 'title' => 'QA reparent ' . $t, 'slug' => 'qa-reparent-' . $t . '-' . wp_generate_password( 6, false, false ), 'type' => 'forum', 'parent_id' => $parent ) );
		$top    = $make( 'top', 0 );
		$middle = $top > 0 ? $make( 'middle', $top ) : 0;
		$child  = $middle > 0 ? $make( 'child', $middle ) : 0;
		if ( $child <= 0 ) {
			$this->skip( 'RP1: a deleted space hands its sub-spaces to its own parent', 'fixture insert failed' );
			$this->skip( 'RP2: a space cannot move inside its own sub-space', 'precondition not met' );
		} else {
			$cycle = Space::update( $top, array( 'parent_id' => $child ) );
			Space::delete( $middle );
			$row = Space::find( $child );
			$this->check( 'RP1: a deleted space hands its sub-spaces to its own parent', $row && (int) $row->parent_id === $top, 'parent_id=' . ( $row->parent_id ?? 'gone' ) );
			$this->check( 'RP2: a space cannot move inside its own sub-space', is_wp_error( $cycle ) && 'jetonomy_space_parent_cycle' === $cycle->get_error_code() );
		}
		foreach ( array( $child, $middle, $top ) as $id ) {
			if ( $id > 0 && Space::find( $id ) ) {
				Space::delete( $id );
			}
		}
	}

	private function check_split_leaves_a_trace(): void {
		global $wpdb;

		$spaces_table = table( 'spaces' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$space_id = (int) $wpdb->get_var( "SELECT id FROM {$spaces_table} WHERE status = 'active' LIMIT 1" );

		if ( $space_id <= 0 ) {
			$this->skip( 'SP1: a split leaves a trace in the source thread', 'no active space' );
			$this->skip( 'SP2: the split reply still leaves the source thread', 'precondition not met' );
			return;
		}

		$post_id = Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $this->qa_admin,
				'title'     => 'QA split source',
				'content'   => 'probe',
				'type'      => 'discussion',
				'status'    => 'publish',
			)
		);
		$post_id = is_wp_error( $post_id ) ? 0 : (int) $post_id;

		$reply_id = $post_id > 0
			? Reply::create( array( 'post_id' => $post_id, 'author_id' => $this->qa_admin, 'content' => 'QA reply to split' ) )
			: 0;
		$reply_id = is_wp_error( $reply_id ) ? 0 : (int) $reply_id;

		if ( $post_id <= 0 || $reply_id <= 0 ) {
			$this->skip( 'SP1: a split leaves a trace in the source thread', 'probe insert failed' );
			$this->skip( 'SP2: the split reply still leaves the source thread', 'precondition not met' );
			return;
		}

		$new_post_id = (int) Reply::split_to_topic( $reply_id, 'QA split target' );

		$replies_tbl = table( 'replies' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, status, content FROM {$replies_tbl} WHERE post_id = %d", $post_id ) );

		$trace  = false;
		$moved  = false;
		foreach ( $rows as $row ) {
			if ( (int) $row->id === $reply_id ) {
				$moved = 'trash' === (string) $row->status;
				continue;
			}
			if ( 'publish' === (string) $row->status && false !== stripos( (string) $row->content, 'split into a new discussion' ) ) {
				$trace = true;
			}
		}

		$this->check( 'SP1: a split leaves a trace in the source thread', $trace );
		$this->check( 'SP2: the split reply still leaves the source thread', $moved );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// Through the model so the counters create() bumped are reversed.
		Post::delete( $post_id );
		if ( $new_post_id > 0 ) {
			Post::delete( $new_post_id );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Sub-spaces are listed, and listed per viewer.
	 *
	 * Space::list_children() existed with ZERO callers, so an imported
	 * sub-forum hierarchy was invisible: the parent listed no children and the
	 * child sat beside its parent as an unrelated space. Its first caller is the
	 * sub-space strip, which is also the moment the method first had to answer a
	 * visibility question - an unfiltered listing would have put a hidden
	 * sub-forum on a public parent's page.
	 *
	 * @return void
	 */
	private function check_subspace_listing(): void {
		global $wpdb;

		$spaces_table = table( 'spaces' );
		$author   = $this->qa_admin;
		$make     = static function ( string $title, int $parent, string $visibility ) use ( $wpdb, $spaces_table, $author ): int {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$spaces_table,
				array(
					'category_id' => 0,
					'parent_id'   => $parent,
					'author_id'   => $author,
					'type'        => 'forum',
					'title'       => $title,
					'slug'        => sanitize_title( $title ) . '-' . wp_generate_password( 6, false, false ),
					'visibility'  => $visibility,
					'status'      => 'active',
					'created_at'  => \Jetonomy\now(),
				)
			);

			return (int) $wpdb->insert_id;
		};

		$parent = $make( 'QA subspace parent', 0, 'public' );
		if ( $parent <= 0 ) {
			$this->skip( 'SB1: sub-spaces are listed', 'probe insert failed' );
			$this->skip( 'SB2: a hidden sub-space is withheld', 'precondition not met' );
			$this->skip( 'SB3: the owner still sees it', 'precondition not met' );
			return;
		}

		$open   = $make( 'QA subspace open', $parent, 'public' );
		$hidden = $make( 'QA subspace hidden', $parent, 'hidden' );

		$guest_ids = array_map( static fn( $r ) => (int) $r->id, Space::list_children( $parent, 0 ) );
		$owner_ids = array_map( static fn( $r ) => (int) $r->id, Space::list_children( $parent, 1 ) );

		$this->check( 'SB1: a public sub-space is listed under its parent', in_array( $open, $guest_ids, true ) );
		$this->check( 'SB2: a hidden sub-space is withheld from a guest', ! in_array( $hidden, $guest_ids, true ) );
		$this->check(
			'SB3: the owner still sees both',
			in_array( $open, $owner_ids, true ) && in_array( $hidden, $owner_ids, true )
		);

		foreach ( array( $hidden, $open, $parent ) as $id ) {
			$wpdb->delete( $spaces_table, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Exactly one robots emitter, expressed through core's filter.
	 *
	 * Template_Loader and Schema_Markup both printed `<meta name="robots">`, so a
	 * noindexed route emitted the tag TWICE - which every site-audit tool flags.
	 * Routing it through wp_robots also merges with core's own directives instead
	 * of competing with them.
	 *
	 * @return void
	 */
	private function check_robots_single_emitter(): void {
		$loader = (string) file_get_contents( JETONOMY_DIR . 'includes/class-template-loader.php' );
		$schema = (string) file_get_contents( JETONOMY_DIR . 'includes/seo/class-schema-markup.php' );

		$this->check(
			'RB1: nothing hand-prints a robots meta tag any more',
			false === strpos( $loader, 'name="robots"' )
				&& false === strpos( $schema, 'name="robots"' )
		);

		// RB2: the decision reaches the tag core prints. wp_robots() runs on
		// wp_head at priority 1 and is registered at load time, so an equal
		// priority loses the race - the SEO head callback has to be at 0.
		$this->check(
			'RB2: both noindex settings are readable by the one emitter',
			false !== strpos( $loader, "seo_noindex_search" )
				&& false !== strpos( $loader, "seo_noindex_profiles" )
				&& false !== strpos( $loader, "'wp_robots'" )
		);
	}

	/**
	 * Importers must carry the SOURCE's moderation state, not publish everything.
	 *
	 * wpForo and Asgaros both mapped topic status correctly and then hard-coded
	 * replies to 'publish', so content a moderator had held back - or a member
	 * had marked private - went live the moment the owner migrated. This is the
	 * bbPress status defect in the opposite direction: that one dropped content,
	 * these published it.
	 *
	 * @return void
	 */
	private function check_import_status_mapping(): void {
		global $wpdb;

		$mapper = new \ReflectionMethod( '\Jetonomy\Import\WpForo_Importer', 'map_reply_status' );

		$cases = array(
			'approved'  => array( (object) array( 'status' => 0 ), 'publish' ),
			'held'      => array( (object) array( 'status' => 1 ), 'pending' ),
			'private'   => array( (object) array( 'status' => 0, 'private' => 1 ), 'pending' ),
			'no column' => array( (object) array(), 'publish' ),
		);

		$wrong = array();
		foreach ( $cases as $label => $case ) {
			list( $row, $expected ) = $case;
			$actual                 = (string) $mapper->invoke( null, $row );
			if ( $actual !== $expected ) {
				$wrong[] = "{$label}: got {$actual}, want {$expected}";
			}
		}

		$this->check(
			'WF1: held and private wpForo replies both import as pending, never published',
			array() === $wrong,
			implode( '; ', $wrong )
		);

		// WF2: neither importer may hard-code a published reply any more. A
		// grep-shaped assertion, because the alternative is a full wpForo /
		// Asgaros fixture on a site that has neither installed - and the defect
		// IS the literal.
		$wf  = (string) file_get_contents( JETONOMY_DIR . 'includes/import/class-wpforo-importer.php' );
		$asg = (string) file_get_contents( JETONOMY_DIR . 'includes/import/class-asgaros-importer.php' );

		$this->check(
			'WF2: no importer hard-codes replies to publish',
			false === strpos( $wf, "'status'        => 'publish'," )
				&& false === strpos( $asg, "'status'        => 'publish'," )
		);

		// WF3: every status the mapper can return must SURVIVE A ROUND TRIP
		// through the replies table. WF1 asserted what the mapper returns and
		// WF2 grepped for a literal; neither inserted a row, so a mapper
		// returning 'hidden' - a status that exists on spaces and not on
		// replies - passed both while MySQL stored the empty string (invisible
		// to members AND to the moderation queue) or, in strict mode, threw the
		// row away. Checking the value against the column is the only test that
		// could have caught it.
		$replies_tbl = table( 'replies' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$column = (array) $wpdb->get_row( "SHOW COLUMNS FROM {$replies_tbl} LIKE 'status'", ARRAY_A );
		$allowed = array();
		if ( ! empty( $column['Type'] ) && preg_match_all( "/'([^']+)'/", (string) $column['Type'], $m ) ) {
			$allowed = $m[1];
		}

		$mapper   = new \ReflectionMethod( '\Jetonomy\Import\WpForo_Importer', 'map_reply_status' );
		$produced = array();
		foreach ( array(
			(object) array( 'status' => 0 ),
			(object) array( 'status' => 1 ),
			(object) array( 'status' => 0, 'private' => 1 ),
			(object) array(),
		) as $row ) {
			$produced[] = (string) $mapper->invoke( null, $row );
		}
		$produced = array_values( array_unique( $produced ) );
		$invalid  = array_values( array_diff( $produced, $allowed ) );

		$this->check(
			'WF3: every mapped reply status exists in the replies status column',
			array() === $invalid && array() !== $allowed,
			'invalid: ' . implode( ',', $invalid ) . ' | column allows: ' . implode( ',', $allowed )
		);
	}

	/**
	 * Approving a SCHEDULED draft must publish it properly, not poke its status.
	 *
	 * Bulk Approve wrote status=publish directly, so the post went live early
	 * with published_at still in the future: it kept rendering a "Scheduled"
	 * badge, pinned itself to the top of the recency sort, and never fired
	 * jetonomy_after_create_post - no notifications, no activity, no BuddyPress
	 * broadcast. The REST publish-now route already did this correctly, so two
	 * paths disagreed about what publishing means.
	 *
	 * @return void
	 */
	private function check_scheduled_contract(): void {
		global $wpdb;

		$spaces_table = table( 'spaces' );
		$space_id = (int) $wpdb->get_var( "SELECT id FROM {$spaces_table} WHERE status = 'active' LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $space_id <= 0 ) {
			$this->skip( 'SC-A1: approving a scheduled draft', 'no active space' );
			return;
		}

		$future = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$post_id = Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $this->qa_admin,
				'title'     => 'QA scheduled probe',
				'content'   => 'probe',
				'type'      => 'discussion',
				'status'    => 'draft',
			)
		);
		$post_id = is_wp_error( $post_id ) ? 0 : (int) $post_id;

		if ( $post_id <= 0 ) {
			$this->skip( 'SC-A1: approving a scheduled draft', 'post insert failed' );
			return;
		}

		$posts_tbl = table( 'posts' );
		$wpdb->update( $posts_tbl, array( 'published_at' => $future ), array( 'id' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$fired = array();
		$probe = static function ( $id ) use ( &$fired ) {
			$fired[] = (int) $id;
		};
		add_action( 'jetonomy_after_create_post', $probe, 1 );

		\Jetonomy\Moderation\Moderation_Service::system_set_object_status( 'post', $post_id, 'approve', $this->qa_admin );

		remove_action( 'jetonomy_after_create_post', $probe, 1 );

		$row = Post::find( $post_id );

		$this->check(
			'SC-A1: approving a scheduled draft clears its publish time',
			'publish' === ( $row->status ?? '' ) && empty( $row->published_at ),
			'status=' . ( $row->status ?? '?' ) . ' published_at=' . ( $row->published_at ?? 'NULL' )
		);
		$this->check(
			'SC-A2: and fires the create hook, so notifications still go out',
			in_array( $post_id, $fired, true )
		);

		// SC-A3: the Scheduled listing predicate must be status-scoped. A
		// published post with a future date is not scheduled, and a queued post
		// whose time has passed must NOT vanish from the one screen an owner
		// checks when a member asks why a post never appeared.
		$overdue_id = Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $this->qa_admin,
				'title'     => 'QA overdue probe',
				'content'   => 'probe',
				'type'      => 'discussion',
				'status'    => 'draft',
			)
		);
		$overdue_id = is_wp_error( $overdue_id ) ? 0 : (int) $overdue_id;
		$wpdb->update( $posts_tbl, array( 'published_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'id' => $overdue_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$queued = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$posts_tbl} WHERE status = 'draft' AND published_at IS NOT NULL" ) );

		$this->check(
			'SC-A3: an overdue queued post stays in the Scheduled listing',
			in_array( (int) $overdue_id, $queued, true )
		);
		$this->check(
			'SC-A4: an approved post is no longer in the Scheduled listing',
			! in_array( (int) $post_id, $queued, true )
		);

		Post::delete( $post_id );
		Post::delete( $overdue_id );
	}

	/**
	 * The router must claim a route through `template_include`, and must not be
	 * the last word on it.
	 *
	 * Rendering-and-exiting on `template_redirect` made every Jetonomy route
	 * bypass maintenance mode, paywalls and coming-soon screens, because
	 * WordPress fires template_redirect BEFORE template_include and an exit
	 * there means the later hook never runs at all. A first attempt moved the
	 * render to template_redirect priority 9999 and looked fixed only because
	 * the verification gates also hooked template_redirect - no priority on
	 * that hook can fix it. These checks pin the hook itself.
	 *
	 * @return void
	 */
	private function check_template_include_contract(): void {
		// MM1: nothing of ours renders on template_redirect any more. A
		// callback that exits there is the defect, whatever its priority.
		$this->check(
			'MM1: the router no longer renders on template_redirect',
			false === has_action( 'template_redirect', array( 'Jetonomy\\Router', 'handle_request' ) )
				&& ! method_exists( 'Jetonomy\\Router', 'handle_request' ),
			'handle_request still exists'
		);

		// MM2: the route IS claimed, via the filter, and resolves to a real
		// file - a canvas path that does not exist would 500 every route.
		$canvas = JETONOMY_DIR . 'includes/template-canvas.php';
		$this->check( 'MM2: the template canvas file exists', file_exists( $canvas ), $canvas );

		// MM3: a gate registered AFTER us still wins. This is the contract
		// maintenance / membership / coming-soon plugins are written against,
		// and a render-and-exit router breaks it. Priority 999999 is what the Maintenance
		// plugin uses.
		$gate = static function () {
			return '/dev/null/jetonomy-qa-gate.php';
		};
		add_filter( 'template_include', $gate, 999999 );
		$result = apply_filters( 'template_include', 'theme-index.php' );
		remove_filter( 'template_include', $gate, 999999 );

		$this->check(
			'MM3: a later template_include gate can still refuse the request',
			'/dev/null/jetonomy-qa-gate.php' === $result,
			(string) $result
		);
	}

	/**
	 * Settings round-trip: what the owner saved is what is stored and used.
	 *
	 * Every check here is a defect that shipped, and they share one shape - the
	 * screen said "saved" while the value was silently changed, dropped, or
	 * never read. None of them is visible to a static gate, and none was
	 * covered, which is why a whole settings audit found them at once.
	 *
	 * @return void
	 */
	private function check_settings_round_trip(): void {
		$admin = new \Jetonomy\Admin\Admin();

		// SV1: a save from a tab that renders no template fields must not wipe
		// the overrides. jetonomy_email_templates is registered in the same
		// settings group as everything else, so options.php calls this
		// sanitizer with nothing on EVERY tab's save; answering with an empty array wipes them.
		$templates_before = get_option( 'jetonomy_email_templates', array() );
		update_option(
			'jetonomy_email_templates',
			array( 'mention' => array( 'subject' => 'SV probe', 'body' => 'SV body' ) )
		);
		$kept = $admin->sanitize_email_templates( null );
		$this->check(
			'SV1: saving another tab keeps the custom email templates',
			isset( $kept['mention']['subject'] ) && 'SV probe' === $kept['mention']['subject']
		);

		// SV2: the widen-check - the Email tab itself must still be able to
		// clear a row, or SV1 could be satisfied by making templates permanent.
		$cleared = $admin->sanitize_email_templates(
			array(
				'_submitted' => '1',
				'mention'    => array( 'subject' => '', 'body' => '' ),
			)
		);
		$this->check( 'SV2: the Email tab can still clear a template', array() === $cleared );
		update_option( 'jetonomy_email_templates', $templates_before );

		// SV3: the empty "no restriction" option must REMOVE who_can_post, not
		// store a value. The admin JS must not coerce '' to 'members', which would turn an
		// open community into members-only whenever the owner touched any other field on
		// that tab.
		$spaces_table = table( 'spaces' );
		$space_id = (int) $this->db_insert_probe_space( $spaces_table );
		if ( $space_id > 0 ) {
			Space::update(
				$space_id,
				array( 'settings' => wp_json_encode( Space::merge_settings( $space_id, array( 'who_can_post' => 'members' ) ) ) )
			);
			$merged = Space::merge_settings( $space_id, array( 'who_can_post' => '', 'posts_per_page' => 9 ) );
			$this->check(
				'SV3: the empty post restriction unsets the key instead of storing members',
				! array_key_exists( 'who_can_post', $merged ) && 9 === (int) ( $merged['posts_per_page'] ?? 0 )
			);

			global $wpdb;
			$wpdb->delete( $spaces_table, array( 'id' => $space_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$this->skip( 'SV3: empty post restriction unsets the key', 'probe space insert failed' );
		}

		// SV4: container_width is an ENUM, and sanitize_settings() is what keeps
		// a length out of the option. The emitted CSS is built inside
		// Template_Loader::render(), so the "is it printed as a length" half is
		// a browser check, not this one - what is asserted here is the contract
		// every reader relies on: the stored value is only ever theme / full /
		// custom, with the length living in its own key.
		$sanitized = $admin->sanitize_settings(
			array(
				'accent_color'           => '#0073aa',
				'container_width'        => '1280px',
				'container_width_custom' => '1440',
			)
		);
		$this->check(
			'SV4: container_width stores only the enum, never a length',
			in_array( $sanitized['container_width'] ?? '', array( 'theme', 'full', 'custom' ), true ),
			(string) ( $sanitized['container_width'] ?? '(unset)' )
		);
		$this->check(
			'SV4: the custom length lives in its own key, clamped',
			1440 === (int) ( $sanitized['container_width_custom'] ?? 0 ),
			(string) ( $sanitized['container_width_custom'] ?? '(unset)' )
		);
	}

	/**
	 * Insert a throwaway active space for a settings probe.
	 *
	 * @param string $spaces_table Prefixed spaces table.
	 * @return int Row id, or 0.
	 */
	private function db_insert_probe_space( string $spaces_table ): int {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$spaces_table,
			array(
				'category_id' => 0,
				'parent_id'   => 0,
				'author_id'   => $this->qa_admin,
				'type'        => 'forum',
				'title'       => 'QA Settings Probe',
				'slug'        => 'qa-settings-probe-' . wp_generate_password( 6, false ),
				'visibility'  => 'public',
				'join_policy' => 'open',
				'status'      => 'active',
				'created_at'  => \Jetonomy\now(),
			)
		);

		return (int) $wpdb->insert_id;
	}

	private function check_shortcode_ref_contract(): void {
		global $wpdb;

		$missing = array(
			'jetonomy_recent_posts'   => 'space_id',
			'jetonomy_trending_posts' => 'space_id',
			'jetonomy_spaces'         => 'category_id',
			'jetonomy_compose_topic'  => 'space_id',
			'jetonomy_space_members'  => 'space_id',
		);

		$bad = array();
		foreach ( $missing as $tag => $att ) {
			$out = do_shortcode( "[{$tag} {$att}=\"99999\"]" );
			if ( false === strpos( $out, 'jt-shortcode-notice' ) ) {
				$bad[] = $tag;
			}
		}
		$this->check(
			'SR1: a non-existent id is reported, not rendered as an empty state',
			empty( $bad ),
			'silent for: ' . implode( ', ', $bad )
		);

		// SR2: visitors never see the editor guidance.
		$current = get_current_user_id();
		wp_set_current_user( 0 );
		$leaked = array();
		foreach ( $missing as $tag => $att ) {
			if ( '' !== trim( do_shortcode( "[{$tag} {$att}=\"99999\"]" ) ) ) {
				$leaked[] = $tag;
			}
		}
		wp_set_current_user( $current );
		$this->check( 'SR2: the notice is never shown to visitors', empty( $leaked ), 'leaked from: ' . implode( ', ', $leaked ) );

		// SR3/SR4: a slug and its numeric id must resolve identically.
		$spaces_table = $wpdb->prefix . 'jt_spaces';
		$cats_tbl   = $wpdb->prefix . 'jt_categories';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space = $wpdb->get_row( "SELECT id, slug FROM {$spaces_table} ORDER BY id ASC LIMIT 1", ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$cat = $wpdb->get_row( "SELECT id, slug FROM {$cats_tbl} ORDER BY id ASC LIMIT 1", ARRAY_A );

		if ( is_array( $space ) && ! empty( $space['slug'] ) ) {
			$by_slug = do_shortcode( '[jetonomy_space_members space_id="' . $space['slug'] . '"]' );
			$by_id   = do_shortcode( '[jetonomy_space_members space_id="' . (int) $space['id'] . '"]' );
			$this->check( 'SR3: space slug and numeric id resolve identically', $by_slug === $by_id, 'slug and id produced different output' );
		} else {
			\WP_CLI::log( '    SKIP  SR3: no space on this site (run demo-seed)' );
		}

		if ( is_array( $cat ) && ! empty( $cat['slug'] ) ) {
			$by_slug = do_shortcode( '[jetonomy_spaces category_id="' . $cat['slug'] . '"]' );
			$by_id   = do_shortcode( '[jetonomy_spaces category_id="' . (int) $cat['id'] . '"]' );
			$this->check( 'SR4: category slug and numeric id resolve identically', $by_slug === $by_id, 'slug and id produced different output' );
		} else {
			\WP_CLI::log( '    SKIP  SR4: no category on this site (run demo-seed)' );
		}
	}

	/**
	 * Guards for the delete contract.
	 *
	 * `jetonomy_after_delete_post` / `_reply` fire from the model, not the REST
	 * controllers: they soft-trash via update( status => trash ), so a hook there would
	 * fire on a RESTORABLE post, and a genuine hard delete would fire nothing.
	 *
	 * These assert the contract from the model's side, which is the side every
	 * caller shares: CLI, journeys, abilities and REST alike.
	 *
	 * @param int $admin_id Administrator user ID.
	 */
	private function check_delete_contract( int $admin_id ): void {
		global $wpdb;

		$spaces_table = table( 'spaces' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space_id = (int) $wpdb->get_var( "SELECT id FROM {$spaces_table} ORDER BY id ASC LIMIT 1" );
		if ( ! $space_id ) {
			// Skip rather than fail, matching how the REST phase handles an
			// unseeded site. A missing fixture is not a broken delete contract,
			// and reporting it as one buries real failures in noise.
			\WP_CLI::log( '    SKIP  DC1-DC3: delete contract — no space on this site (run demo-seed)' );
			return;
		}

		// Counted on a property, not a local: PHPStan cannot see a by-reference
		// mutation inside a closure, so a local made `0 === $fired` look like a
		// comparison that is always false.
		$this->hook_fires = 0;
		$spy              = function () {
			++$this->hook_fires;
		};

		// DC1: a hard delete through the model fires the hook exactly once.
		add_action( 'jetonomy_after_delete_post', $spy, 1 );
		$post = \Jetonomy\Models\Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $admin_id,
				'title'     => 'QA delete-contract ' . wp_generate_password( 6, false ),
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$post_id  = is_wp_error( $post ) ? 0 : (int) $post;

		if ( $post_id > 0 ) {
			\Jetonomy\Models\Post::delete( $post_id );
			$this->check( 'DC1: Post::delete fires jetonomy_after_delete_post exactly once', 1 === $this->hook_fire_count(), sprintf( 'fired %d time(s)', $this->hook_fire_count() ) );
		} else {
			$this->check( 'DC1: Post::delete fires jetonomy_after_delete_post exactly once', false, 'could not create fixture post' );
		}
		remove_action( 'jetonomy_after_delete_post', $spy, 1 );

		// DC2: trashing must NOT fire it - a trashed post is restorable
		// (Moderation "approve" puts it back to publish), and a listener that
		// drops attachment links on trash destroys them for a post still in use.
		$this->hook_fires = 0;
		add_action( 'jetonomy_after_delete_post', $spy, 1 );
		$post2 = \Jetonomy\Models\Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $admin_id,
				'title'     => 'QA trash-contract ' . wp_generate_password( 6, false ),
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$post2_id = is_wp_error( $post2 ) ? 0 : (int) $post2;
		if ( $post2_id > 0 ) {
			\Jetonomy\Models\Post::update( $post2_id, array( 'status' => 'trash' ) );
			$this->check( 'DC2: trashing does NOT fire jetonomy_after_delete_post', 0 === $this->hook_fire_count(), sprintf( 'fired %d time(s)', $this->hook_fire_count() ) );
			remove_action( 'jetonomy_after_delete_post', $spy, 1 );
			\Jetonomy\Models\Post::delete( $post2_id );
		} else {
			remove_action( 'jetonomy_after_delete_post', $spy, 1 );
			$this->check( 'DC2: trashing does NOT fire jetonomy_after_delete_post', false, 'could not create fixture post' );
		}

		// DC3: the same contract for replies.
		$this->hook_fires = 0;
		add_action( 'jetonomy_after_delete_reply', $spy, 1 );
		$host = \Jetonomy\Models\Post::create(
			array(
				'space_id'  => $space_id,
				'author_id' => $admin_id,
				'title'     => 'QA reply-contract ' . wp_generate_password( 6, false ),
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$host_id = is_wp_error( $host ) ? 0 : (int) $host;
		$reply   = $host_id > 0 ? \Jetonomy\Models\Reply::create(
			array(
				'post_id'   => $host_id,
				'author_id' => $admin_id,
				'content'   => 'y',
				'status'    => 'publish',
			)
		) : 0;
		$reply_id = is_wp_error( $reply ) ? 0 : (int) $reply;
		if ( $reply_id > 0 ) {
			\Jetonomy\Models\Reply::delete( $reply_id );
			$this->check( 'DC3: Reply::delete fires jetonomy_after_delete_reply exactly once', 1 === $this->hook_fire_count(), sprintf( 'fired %d time(s)', $this->hook_fire_count() ) );
		} else {
			$this->check( 'DC3: Reply::delete fires jetonomy_after_delete_reply exactly once', false, 'could not create fixture reply' );
		}
		remove_action( 'jetonomy_after_delete_reply', $spy, 1 );
		if ( $host_id > 0 ) {
			\Jetonomy\Models\Post::delete( $host_id );
		}

		// DC4: a space purge deletes in bulk, so Post::delete() never runs - it
		// must still tell the host community to drop bell rows for every topic
		// and reply it removed, plus the space itself.
		wp_set_current_user( $admin_id );
		$req = new \WP_REST_Request( 'POST', '/jetonomy/v1/spaces' );
		$req->set_body_params( array( 'title' => 'QA purge-contract ' . wp_generate_password( 6, false ) ) );
		$purge_space = (int) ( rest_do_request( $req )->get_data()['id'] ?? 0 );
		if ( $purge_space <= 0 ) {
			$this->skip( 'DC4: space purge emits removal signals', 'could not create fixture space' );
			return;
		}
		$topic    = (int) \Jetonomy\Models\Post::create( array( 'space_id' => $purge_space, 'author_id' => $admin_id, 'title' => 'QA purge topic', 'content' => 'x', 'status' => 'publish' ) );
		$answer   = (int) \Jetonomy\Models\Reply::create( array( 'post_id' => $topic, 'author_id' => $admin_id, 'content' => 'y', 'status' => 'publish' ) );
		$signals  = array();
		$listener = static function ( $type, $id ) use ( &$signals ) {
			$signals[] = $type . ':' . $id;
		};
		add_action( 'jetonomy_community_notification_removed', $listener, 10, 2 );
		\Jetonomy\Space_Purge::purge( $purge_space );
		remove_action( 'jetonomy_community_notification_removed', $listener, 10 );
		sort( $signals );
		$this->check(
			'DC4: space purge emits a removal signal per topic, reply and the space',
			array( 'post:' . $topic, 'reply:' . $answer, 'space:' . $purge_space ) === $signals,
			implode( ',', $signals )
		);
	}

	/**
	 * Space ownership when a member's account is deleted.
	 *
	 * Two outcomes, and telling them apart is the whole point. A space is only
	 * STRANDED if the leaver was its last admin; one with another admin is still
	 * fully manageable and must keep running. The first version of this fix
	 * archived both, so one member closing their account took healthy spaces
	 * read-only for their entire membership.
	 *
	 * Drives real wp_delete_user() rather than calling the private transfer
	 * directly, because the hook wiring is half of what is being asserted.
	 */
	private function test_space_ownership_transfer(): void {
		global $wpdb;

		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$spaces_table  = table( 'spaces' );
		$members_tbl = table( 'space_members' );
		$suffix    = (string) time();

		$owner  = wp_insert_user(
			array(
				'user_login' => 'qa_owner_' . $suffix,
				'user_email' => 'qa_owner_' . $suffix . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		$co_admin = wp_insert_user(
			array(
				'user_login' => 'qa_coadmin_' . $suffix,
				'user_email' => 'qa_coadmin_' . $suffix . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);

		if ( is_wp_error( $owner ) || is_wp_error( $co_admin ) ) {
			$this->check( 'ST0: transfer fixtures created', false, 'could not create users' );
			return;
		}

		// Pass the author as the creator explicitly. Space::create() otherwise
		// seeds get_current_user_id() as space admin, which under WP-CLI is
		// whoever the runner is - that silently gave both fixtures a SECOND
		// admin and made the stranded case look survivable.
		$make_space = static function ( string $slug, int $author ): int {
			return (int) \Jetonomy\Models\Space::create(
				array(
					'title'     => 'QA Transfer ' . $slug,
					'slug'      => $slug,
					'type'      => 'forum',
					'author_id' => $author,
				),
				$author
			);
		};

		// A: sole admin leaves -> stranded, so transfer + park it.
		$sole = $make_space( 'qa-transfer-sole-' . $suffix, (int) $owner );

		// B: a second admin remains -> nothing is stranded, leave it running.
		$shared = $make_space( 'qa-transfer-shared-' . $suffix, (int) $owner );
		$wpdb->insert(
			$members_tbl,
			array(
				'space_id'  => $shared,
				'user_id'   => (int) $co_admin,
				'role'      => 'admin',
				'joined_at' => current_time( 'mysql', true ),
			)
		);

		// C: the surviving co-admin IS the site administrator. Still a survivor,
		// so the space must stay running.
		$site_admin = \Jetonomy\Models\Space::fallback_owner( (int) $owner );
		$by_admin   = $make_space( 'qa-transfer-siteadmin-' . $suffix, (int) $owner );
		\Jetonomy\Models\SpaceMember::add( $by_admin, $site_admin, 'admin' );

		$fired = array();
		$spy   = static function ( $space_id, $from, $to ) use ( &$fired ): void {
			$fired[ (int) $space_id ] = array( (int) $from, (int) $to );
		};
		add_action( 'jetonomy_space_transferred', $spy, 10, 3 );

		wp_delete_user( (int) $owner );

		remove_action( 'jetonomy_space_transferred', $spy, 10 );

		$row = static function ( int $id ) use ( $wpdb, $spaces_table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			return $wpdb->get_row( $wpdb->prepare( "SELECT author_id, status FROM {$spaces_table} WHERE id = %d", $id ) );
		};

		$a = $row( $sole );
		$b = $row( $shared );

		$this->check( 'ST1: stranded space gets a new author', $a && (int) $a->author_id !== (int) $owner );
		$this->check( 'ST2: stranded space is parked', $a && 'archived' === $a->status, $a->status ?? 'missing' );
		$this->check(
			'ST3: successor holds an admin row (author_id alone is unmanageable)',
			$a && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$members_tbl} WHERE space_id = %d AND user_id = %d AND role = 'admin'", $sole, (int) $a->author_id ) ) > 0 // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		);

		// The guard assertion.
		$this->check( 'ST4: space with a surviving admin is NOT archived', $b && 'archived' !== $b->status, $b->status ?? 'missing' );
		$this->check( 'ST5: surviving admin inherits attribution', $b && (int) $b->author_id === (int) $co_admin, 'author_id=' . ( $b->author_id ?? '?' ) );

		$this->check( 'ST6: transfer hook fired for both spaces', isset( $fired[ $sole ], $fired[ $shared ] ) );

		$c = $row( $by_admin );
		$this->check( 'ST7: site admin as surviving space admin keeps the space active', $site_admin && $c && 'archived' !== $c->status, $c->status ?? 'missing' );
		$this->check( 'ST8: site admin as surviving space admin inherits attribution', $c && (int) $c->author_id === $site_admin, 'author_id=' . ( $c->author_id ?? '?' ) );

		// Cleanup.
		foreach ( array( $sole, $shared, $by_admin ) as $sid ) {
			\Jetonomy\Space_Purge::purge( $sid ); // Members and their activity rows too, not just the space row.
		}
		wp_delete_user( (int) $co_admin );
	}

	/**
	 * HO: the explicit "Archive and hand over" and the GDPR erase.
	 *
	 * Only the owner (or a site admin) may hand over; a banned admin is never
	 * the heir; the former owner stays on as a moderator; an archived space
	 * cannot be handed over again; a failed or no-op hand-over changes nothing
	 * and fires no hook; an erase hands spaces over like an account deletion.
	 */
	private function test_space_hand_over_rules(): void {
		$suffix = wp_generate_password( 6, false, false );
		$users  = array();
		foreach ( array( 'owner', 'heir', 'banned', 'leaver' ) as $key ) {
			$users[ $key ] = wp_insert_user(
				array(
					'user_login' => "qa_ho_{$key}_{$suffix}",
					'user_email' => "qa_ho_{$key}_{$suffix}@example.test",
					'user_pass'  => wp_generate_password(),
					'role'       => 'subscriber',
				)
			);
			if ( is_wp_error( $users[ $key ] ) ) {
				$this->check( 'HO0: hand-over fixtures created', false, $users[ $key ]->get_error_message() );
				return;
			}
		}

		$make = static function ( string $slug, int $owner ): int {
			return (int) \Jetonomy\Models\Space::create( array( 'title' => 'QA HO ' . $slug, 'slug' => $slug, 'type' => 'forum', 'author_id' => $owner ), $owner );
		};
		$space = $make( 'qa-ho-' . $suffix, (int) $users['owner'] );
		\Jetonomy\Models\SpaceMember::add( $space, (int) $users['banned'], 'admin' );
		\Jetonomy\Models\SpaceMember::add( $space, (int) $users['heir'], 'admin' );
		$ban = \Jetonomy\Models\Restriction::ban( (int) $users['banned'], 'global_ban', $this->qa_admin );
		\Jetonomy\Models\Restriction::reset_memo();

		$row = \Jetonomy\Models\Space::find( $space );
		$this->check( 'HO1: a non-owner space admin may not hand over', ! \Jetonomy\Models\Space::can_hand_over( $row, (int) $users['heir'] ) );
		$this->check( 'HO2: the owner may hand over', \Jetonomy\Models\Space::can_hand_over( $row, (int) $users['owner'] ) );
		$this->check( 'HO3: a banned admin is never the heir', (int) $users['heir'] === \Jetonomy\Models\Space::resolve_successor( $space ) );

		$fired = array();
		$spy   = static function ( $sid, $from, $to ) use ( &$fired ): void {
			$fired[] = array( (int) $sid, (int) $from, (int) $to );
		};
		add_action( 'jetonomy_space_transferred', $spy, 10, 3 );

		$heir  = \Jetonomy\Models\Space::archive_and_hand_over( $space );
		$after = \Jetonomy\Models\Space::find( $space );
		$this->check( 'HO4: hand-over archives and reassigns', (int) $users['heir'] === $heir && 'archived' === $after->status && (int) $after->author_id === (int) $users['heir'] );
		$this->check( 'HO5: the former owner stays on as a moderator', 'moderator' === \Jetonomy\Models\SpaceMember::get_role( $space, (int) $users['owner'] ) );
		$this->check( 'HO6: the hook names the real previous owner', array( array( $space, (int) $users['owner'], (int) $users['heir'] ) ) === $fired, wp_json_encode( $fired ) );

		$this->check( 'HO10: the new owner may undo their hand-over archive', \Jetonomy\Models\Space::can_unarchive( $after, (int) $users['heir'] ) );
		$demote = \Jetonomy\Models\SpaceMember::set_role( $space, (int) $users['heir'], 'member' );
		$this->check( 'HO13: an owner who lost the admin row cannot act as owner', ! is_wp_error( $demote ) && ! \Jetonomy\Models\Space::can_unarchive( \Jetonomy\Models\Space::find( $space ), (int) $users['heir'] ) );
		\Jetonomy\Models\SpaceMember::set_role( $space, (int) $users['heir'], 'admin' );

		$this->check( 'HO11: editors cannot write reserved settings keys', ! array_key_exists( '_qa_forged', \Jetonomy\Models\Space::merge_settings( $space, array( '_qa_forged' => 1 ) ) ) );

		$again = \Jetonomy\Models\Space::archive_and_hand_over( $space );
		$noop  = \Jetonomy\Models\Space::hand_over( $space, (int) $users['heir'] );
		$ghost = \Jetonomy\Models\Space::hand_over( PHP_INT_MAX, (int) $users['heir'] );
		$this->check( 'HO7: an archived space cannot be handed over again', is_wp_error( $again ) && 'jetonomy_space_archived' === $again->get_error_code() );
		$this->check( 'HO8: no-op and missing-space hand-overs fail and fire nothing', is_wp_error( $noop ) && is_wp_error( $ghost ) && 1 === count( $fired ) );

		// A site admin re-archiving clears the marker, including through the
		// wp-admin form, which saves the stored settings alongside status.
		\Jetonomy\Models\Space::update( $space, array( 'status' => 'active' ) );
		\Jetonomy\Models\Space::update( $space, array( 'settings' => wp_json_encode( array( \Jetonomy\Models\Space::HANDOVER_ARCHIVE => 1 ) ) ) );
		\Jetonomy\Models\Space::update(
			$space,
			array(
				'status'   => 'archived',
				'settings' => wp_json_encode( \Jetonomy\Models\Space::get_settings( $space ) ),
			)
		);
		$this->check( 'HO12: an archive a site admin imposed stays out of the owner\'s reach', ! \Jetonomy\Models\Space::can_unarchive( \Jetonomy\Models\Space::find( $space ), (int) $users['heir'] ) );

		// GDPR erase: a co-admin inherits, the space keeps running.
		$erased = $make( 'qa-ho-erase-' . $suffix, (int) $users['leaver'] );
		\Jetonomy\Models\SpaceMember::add( $erased, (int) $users['heir'], 'admin' );
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$email   = get_userdata( (int) $users['leaver'] )->user_email;
		for ( $page = 1; $page < 20; $page++ ) {
			$result = call_user_func( $erasers['jetonomy']['callback'], $email, $page );
			if ( ! empty( $result['done'] ) ) {
				break;
			}
		}
		$e = \Jetonomy\Models\Space::find( $erased );
		$this->check( 'HO9: GDPR erase hands an owned space to its co-admin', $e && (int) $e->author_id === (int) $users['heir'] && 'active' === $e->status, wp_json_encode( $e ) );

		remove_action( 'jetonomy_space_transferred', $spy, 10 );

		\Jetonomy\Models\Restriction::remove_ban( (int) $ban );
		\Jetonomy\Space_Purge::purge( $space );
		\Jetonomy\Space_Purge::purge( $erased );
		foreach ( $users as $uid ) {
			wp_delete_user( (int) $uid );
		}
	}

	/**
	 * PG: a database error during a purge stops it with the space intact.
	 *
	 * A failed topic-id read used to look like "no topics left", so the purge
	 * deleted the space row and orphaned every reply.
	 */
	/**
	 * PR1-PR2: a purge that keeps hitting a database error retries 3 times with backoff, then stops. Before: a new
	 * job every minute, forever.
	 */
	private function test_space_purge_retry_cap(): void {
		$retry = new \ReflectionMethod( \Jetonomy\Space_Purge::class, 'retry_later' );
		$hook = \Jetonomy\Space_Purge::BATCH_HOOK;
		$sid  = 999971; // No such space: nothing runs against it, the jobs are only inspected and cancelled.
		$at   = array();
		foreach ( array( 0, 1, 2, 3 ) as $attempt ) {
			$retry->invoke( null, $sid, $attempt );
			$next = $attempt < 3 ? array( 'space_id' => $sid, 'attempt' => $attempt + 1 ) : array( 'space_id' => $sid, 'attempt' => 4 );
			$at[ $attempt ] = \Jetonomy\Queue::is_queued( $hook, $next );
		}
		$this->check( 'PR1: retries 1 to 3 are queued', $at[0] && $at[1] && $at[2] );
		$this->check( 'PR2: after the third retry nothing more is queued', ! $at[3] );
		// Action Scheduler is bundled, so the retries are AS rows; clear this space's only.
		foreach ( array( 1, 2, 3 ) as $n ) {
			as_unschedule_all_actions( $hook, array( 'space_id' => $sid, 'attempt' => $n ), \Jetonomy\Queue::GROUP );
		}
	}

	/**
	 * PS1-PS5: a scheduled topic that fails to publish does not hold up the others, is retried 3 times with the
	 * attempt in the job args, then logs one line and waits for the next schedule. Before, the run re-armed itself
	 * the moment it finished, so a topic that always failed ran the publisher on every queue run.
	 */
	private function test_publish_retry_cap(): void {
		global $wpdb;
		$posts = \Jetonomy\table( 'posts' );
		$slug  = 'qa-ps-' . wp_generate_password( 6, false, false );
		$space = (int) \Jetonomy\Models\Space::create( array( 'title' => 'QA PS', 'slug' => $slug, 'type' => 'forum', 'author_id' => $this->qa_admin ), $this->qa_admin );
		$now   = current_time( 'mysql', true );
		$ids   = array();
		// No publisher may be queued, or a background runner could publish the probe topics outside this process.
		\Jetonomy\Queue::cancel( \Jetonomy\Cron::PUBLISH_HOOK );
		foreach ( array( 'bad' => '-1 hour', 'good' => '-1 hour', 'later' => '+1 day' ) as $k => $when ) {
			$wpdb->insert( $posts, array( 'space_id' => $space, 'author_id' => $this->qa_admin, 'title' => 'PS ' . $k, 'slug' => "{$slug}-{$k}", 'content' => 'x', 'content_plain' => 'x', 'status' => 'draft', 'published_at' => gmdate( 'Y-m-d H:i:s', strtotime( $when ) ), 'created_at' => $now, 'last_reply_at' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ids[ $k ] = (int) $wpdb->insert_id;
		}
		$bad   = $ids['bad'];
		$throw = static function ( $sql ) use ( $posts, $bad ) {
			if ( 0 === strpos( ltrim( (string) $sql ), 'UPDATE' ) && false !== strpos( (string) $sql, $posts ) && preg_match( "/`id` = '?{$bad}\\b/", (string) $sql ) ) {
				throw new \RuntimeException( 'qa ps' );
			}
			return $sql;
		};
		$hook = \Jetonomy\Cron::PUBLISH_HOOK;
		$cron = ( new \ReflectionClass( \Jetonomy\Cron::class ) )->newInstanceWithoutConstructor();
		$log  = wp_tempnam( 'qa-ps' );
		$prev = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$got  = array();
		$kept = false;
		add_filter( 'query', $throw );
		try {
			foreach ( array( 0, 1, 2, 3 ) as $attempt ) {
				try {
					$cron->publish_scheduled_posts( $attempt );
				} catch ( \Throwable $e ) {
					$got[ $attempt ] = 'threw';
					continue;
				}
				$got[ $attempt ] = \Jetonomy\Queue::is_queued( $hook, array( $attempt + 1 ) );
				if ( 0 === $attempt ) {
					\Jetonomy\Cron::arm_scheduled_publish(); // As a topic write or an admin page would.
					$kept = \Jetonomy\Queue::is_queued( $hook, array( 1 ) );
				}
			}
		} finally {
			remove_filter( 'query', $throw );
			ini_set( 'error_log', (string) $prev ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
		$next  = \Jetonomy\Queue::next( $hook );
		$later = (int) strtotime( (string) $wpdb->get_var( $wpdb->prepare( "SELECT published_at FROM {$posts} WHERE id = %d", $ids['later'] ) ) . ' UTC' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ), static fn( $l ) => false !== strpos( $l, 'did not publish' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->check( 'PS1: a topic that fails does not stop a due topic beside it', 'publish' === ( \Jetonomy\Models\Post::find( $ids['good'] )->status ?? '' ) );
		$this->check( 'PS2: retries 1 to 3 are queued with the attempt in the args', true === ( $got[0] ?? null ) && true === ( $got[1] ?? null ) && true === ( $got[2] ?? null ), wp_json_encode( $got ) );
		$this->check( 'PS3: a topic write while a retry waits keeps the retry (no reset of the count)', $kept );
		$this->check( 'PS4: after the third retry nothing more is retried and the publisher waits for the next schedule', false === ( $got[3] ?? null ) && is_int( $next ) && $next > time() && $next <= $later, "next {$next} later {$later}" ); // Another real schedule may come first.
		$this->check( 'PS5: giving up logs one line naming the topic', 1 === count( $lines ) && false !== strpos( $lines[0], (string) $bad ), (string) count( $lines ) );

		wp_delete_file( $log );
		\Jetonomy\Queue::cancel( $hook );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $posts, ...$ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		\Jetonomy\Cron::arm_scheduled_publish();
		\Jetonomy\Space_Purge::purge( $space );
	}

	/**
	 * DJ1-DJ4: the expired-restriction cleanup, verification reminder and roster backstop are one job armed when
	 * something is due, instead of three hourly jobs that ran whether or not there was work.
	 */
	private function test_due_jobs(): void {
		if ( ! method_exists( \Jetonomy\Cron::class, 'arm_due_jobs' ) ) {
			$this->check( 'DJ1: one due-time job replaces the three hourly jobs', false, 'Cron::arm_due_jobs() missing' );
			return;
		}
		global $wpdb;
		$hook = \Jetonomy\Cron::DUE_HOOK;
		\Jetonomy\Cron::ensure_scheduled();
		$hourly = array_filter( \Jetonomy\Cron::RETIRED_HOOKS, static fn( $h ) => \Jetonomy\Queue::is_queued( $h ) );
		$this->check( 'DJ1: the hourly cleanup, reminder and roster jobs are not scheduled', ! $hourly, implode( ',', $hourly ) );

		// A restriction that expires in 10 minutes arms the job for that moment (or sooner if something else is due).
		$member  = (int) wp_insert_user( array( 'user_login' => 'jt_qa_dj_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'dj' . wp_rand( 1000, 9999 ) . '@example.test' ) );
		$expires = time() + 10 * MINUTE_IN_SECONDS;
		$ban     = \Jetonomy\Models\Restriction::ban( $member, 'silence', $this->qa_admin, null, 'QA DJ', gmdate( 'Y-m-d H:i:s', $expires ) );
		$next    = \Jetonomy\Queue::next( $hook );
		$this->check( 'DJ2: a restriction expiring in 10 minutes arms the job by then', $ban > 0 && is_int( $next ) && $next <= $expires, "ban {$ban} next " . wp_json_encode( $next ) . " expires {$expires}" );

		// Run the job as the queue would once it has expired: the row is gone and the next run is at least a minute out.
		$table = \Jetonomy\table( 'restrictions' );
		$wpdb->update( $table, array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $ban ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Real work still waiting after the run: a second restriction expiring in 30 minutes.
		$later_member = (int) wp_insert_user( array( 'user_login' => 'jt_qa_dj2_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'dj2' . wp_rand( 1000, 9999 ) . '@example.test' ) );
		$later        = time() + 30 * MINUTE_IN_SECONDS;
		\Jetonomy\Models\Restriction::ban( $later_member, 'silence', $this->qa_admin, null, 'QA DJ', gmdate( 'Y-m-d H:i:s', $later ) );
		\Jetonomy\Queue::cancel( $hook );
		( new \ReflectionClass( \Jetonomy\Cron::class ) )->newInstanceWithoutConstructor()->run_due_jobs();
		$left  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $ban ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$after = \Jetonomy\Queue::next( $hook );
		$this->check( 'DJ3: the job removes an expired restriction when it runs', 0 === $left );
		$this->check( 'DJ4: after a run the job is re-armed for the work still due, never sooner than a minute', $after >= time() + MINUTE_IN_SECONDS - 5 && $after <= $later, "next {$after}, due {$later}" );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $member );
		wp_delete_user( $later_member );
		\Jetonomy\Queue::cancel( $hook );
		\Jetonomy\Cron::arm_due_jobs();
	}

	/**
	 * TR1-TR2: the 12-hour trust sweep reads only members who could reach the level above their own, and a sweep
	 * with nobody to move up queues no batch action.
	 */
	private function test_trust_candidates(): void {
		$next = array(
			1 => array( 'posts' => 5, 'days_active' => 0, 'reputation' => 0 ),
			2 => array( 'posts' => 50, 'days_active' => 0, 'reputation' => 0 ),
			3 => array( 'posts' => 500, 'days_active' => 0, 'reputation' => 0 ),
		);
		$profiles = \Jetonomy\table( 'user_profiles' );
		global $wpdb;
		$low  = (int) wp_insert_user( array( 'user_login' => 'jt_qa_tr_low_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'trl' . wp_rand( 1000, 9999 ) . '@example.test' ) );
		$high = (int) wp_insert_user( array( 'user_login' => 'jt_qa_tr_high_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'trh' . wp_rand( 1000, 9999 ) . '@example.test' ) );
		\Jetonomy\Models\UserProfile::find_or_create( $low );
		\Jetonomy\Models\UserProfile::find_or_create( $high );
		$wpdb->update( $profiles, array( 'trust_level' => 0, 'post_count' => 1, 'reply_count' => 0 ), array( 'user_id' => $low ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $profiles, array( 'trust_level' => 0, 'post_count' => 4, 'reply_count' => 2 ), array( 'user_id' => $high ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = wp_list_pluck( \Jetonomy\Models\UserProfile::list_for_trust_batch( min( $low, $high ) - 1, 50, $next ), 'user_id' );
		$rows = array_map( 'intval', $rows );
		$this->check( 'TR1: the sweep reads a member who could move up and skips one who cannot', in_array( $high, $rows, true ) && ! in_array( $low, $rows, true ), wp_json_encode( $rows ) );

		// Nobody can move up under thresholds no member meets: the 12-hour run queues no batch.
		$none = static fn(): array => array( 'posts' => PHP_INT_MAX >> 1, 'days_active' => 0, 'reputation' => 0, 'replies_received' => 0 );
		$probe                     = (array) get_option( 'jetonomy_settings', array() );
		$probe['trust_thresholds'] = array( 1 => $none(), 2 => $none(), 3 => $none() );
		$hold                      = static fn() => $probe;
		add_filter( 'pre_option_jetonomy_settings', $hold );
		\Jetonomy\Queue::cancel( 'jetonomy_trust_evaluation_batch' );
		( new \ReflectionClass( \Jetonomy\Cron::class ) )->newInstanceWithoutConstructor()->evaluate_trust_levels();
		remove_filter( 'pre_option_jetonomy_settings', $hold );
		$this->check( 'TR2: a sweep with nobody to move up queues no batch action', ! \Jetonomy\Queue::is_queued( 'jetonomy_trust_evaluation_batch' ) );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $low );
		wp_delete_user( $high );
	}

	/**
	 * RJ1: a recurring job registered with Queue::recurring() (as Pro's extensions do) is armed by Free's scheduler,
	 * with its first-run delay.
	 */
	private function test_recurring_registry(): void {
		if ( ! method_exists( \Jetonomy\Queue::class, 'recurring' ) ) {
			$this->check( 'RJ1: Queue::recurring() registers a job with Free\'s scheduler', false, 'missing' );
			return;
		}
		$hook = 'jetonomy_qa_recurring_probe'; // Test-only hook.
		\Jetonomy\Queue::cancel( $hook );
		\Jetonomy\Queue::recurring( $hook, DAY_IN_SECONDS, HOUR_IN_SECONDS );
		\Jetonomy\Cron::ensure_scheduled();
		$next = \Jetonomy\Queue::next( $hook );
		\Jetonomy\Queue::cancel( $hook );
		// The registration lives for the rest of this process: take the probe back out so no later run arms it.
		add_filter( 'jetonomy_recurring_jobs', static fn( array $jobs ): array => array_diff_key( $jobs, array( $hook => 0 ) ), PHP_INT_MAX );
		$this->check( 'RJ1: Queue::recurring() is armed by Free\'s scheduler after its first-run delay', is_int( $next ) && abs( $next - ( time() + HOUR_IN_SECONDS ) ) < MINUTE_IN_SECONDS, wp_json_encode( $next ) );
	}

	private function test_space_purge_stops_on_db_error(): void {
		global $wpdb;
		$slug  = 'qa-pg-' . wp_generate_password( 6, false, false );
		$space = (int) \Jetonomy\Models\Space::create( array( 'title' => 'QA PG', 'slug' => $slug, 'type' => 'forum', 'author_id' => $this->qa_admin ), $this->qa_admin );
		$posts = \Jetonomy\table( 'posts' );
		$now   = current_time( 'mysql', true );
		$wpdb->insert( $posts, array( 'space_id' => $space, 'author_id' => $this->qa_admin, 'title' => 'PG', 'slug' => $slug . '-t', 'content' => 'x', 'content_plain' => 'x', 'status' => 'publish', 'created_at' => $now, 'last_reply_at' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$topic = (int) $wpdb->insert_id;
		$reply = \Jetonomy\Models\Reply::create( array( 'post_id' => $topic, 'author_id' => $this->qa_admin, 'content' => 'PG reply', 'status' => 'publish' ) );

		$break = static function ( $sql ) use ( $posts, $space ) {
			return false !== strpos( (string) $sql, "SELECT id FROM {$posts} WHERE space_id = {$space}" ) ? 'SELECT qa_pg_missing_column FROM qa_pg_missing_table' : $sql;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		\Jetonomy\Space_Purge::purge( $space );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->check(
			'PG1: a failed read keeps the space, its topic and its reply',
			null !== \Jetonomy\Models\Space::find( $space ) && null !== \Jetonomy\Models\Post::find( $topic ) && null !== \Jetonomy\Models\Reply::find( (int) $reply )
		);

		$fired   = did_action( 'jetonomy_space_purged' );
		$refuse  = static function ( string $table ) use ( $wpdb, $space ) {
			$break = static fn( $sql ) => 0 === strpos( (string) $sql, "DELETE FROM {$table} " ) ? 'DELETE FROM qa_pg_missing_table' : $sql;
			add_filter( 'query', $break );
			$suppress = $wpdb->suppress_errors( true );
			\Jetonomy\Space_Purge::purge( $space );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		};
		$refuse( \Jetonomy\table( 'replies' ) );
		$this->check(
			'PG3: a failed reply delete keeps the space, its topic and its reply',
			null !== \Jetonomy\Models\Space::find( $space ) && null !== \Jetonomy\Models\Post::find( $topic ) && null !== \Jetonomy\Models\Reply::find( (int) $reply ) && did_action( 'jetonomy_space_purged' ) === $fired
		);
		$refuse( \Jetonomy\table( 'spaces' ) );
		$this->check( 'PG4: a failed space-row delete keeps the space and fires no purged hook', null !== \Jetonomy\Models\Space::find( $space ) && did_action( 'jetonomy_space_purged' ) === $fired );

		\Jetonomy\Space_Purge::purge( $space );
		$this->check( 'PG2: the purge then completes once the database answers', null === \Jetonomy\Models\Space::find( $space ) && null === \Jetonomy\Models\Reply::find( (int) $reply ) );

		// PG5: purging a space that no longer counts in its category (locked for a
		// large purge, or archived) leaves the category's count alone.
		$pg_cat   = Category::create( array( 'name' => 'QA PG cat ' . $slug, 'slug' => 'qa-pg-cat-' . $slug ) );
		$cat_n    = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT space_count FROM ' . \Jetonomy\table( 'categories' ) . ' WHERE id = %d', $pg_cat ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$pg_space = fn( string $k ): int => (int) \Jetonomy\Models\Space::create( array( 'title' => 'QA PG ' . $k, 'slug' => $slug . '-' . $k, 'type' => 'forum', 'category_id' => $pg_cat, 'author_id' => $this->qa_admin ), $this->qa_admin );
		$pg_keep  = $pg_space( 'keep' );
		$pg_lock  = $pg_space( 'lock' );
		$pg_arch  = $pg_space( 'arch' );
		\Jetonomy\Models\Space::update( $pg_lock, array( 'status' => 'locked' ) );
		\Jetonomy\Models\Space::update( $pg_arch, array( 'status' => 'archived' ) );
		\Jetonomy\Space_Purge::purge( $pg_lock );
		\Jetonomy\Space_Purge::purge( $pg_arch );
		$pg_mid = $cat_n();
		\Jetonomy\Space_Purge::purge( $pg_keep );
		$this->check( 'PG5: purging a locked or archived space does not lower its category count again', 1 === $pg_mid && 0 === $cat_n(), "after locked/archived purges {$pg_mid}, expected 1" );
		$wpdb->delete( \Jetonomy\table( 'categories' ), array( 'id' => $pg_cat ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * DI: counters and threading stay true through reply, merge, split, move.
	 */
	private function test_topic_data_integrity(): void {
		$suffix = wp_generate_password( 6, false, false );
		$space  = fn( string $slug, string $type = 'forum' ): int => (int) \Jetonomy\Models\Space::create( array( 'title' => $slug, 'slug' => $slug . '-' . $suffix, 'type' => $type, 'author_id' => $this->qa_admin ), $this->qa_admin );
		$topic  = fn( int $sid, string $t, string $status = 'publish' ): int => (int) \Jetonomy\Models\Post::create( array( 'space_id' => $sid, 'author_id' => $this->qa_admin, 'title' => $t, 'slug' => sanitize_title( $t . ' ' . $suffix ), 'content' => 'x', 'status' => $status ) );
		$reply  = fn( int $pid, int $parent = 0 ) => \Jetonomy\Models\Reply::create( array( 'post_id' => $pid, 'author_id' => $this->qa_admin, 'content' => 'r', 'status' => 'publish', 'parent_id' => $parent ) );
		$a      = $space( 'qa-di-a' );
		$b      = $space( 'qa-di-b' );
		$q      = $space( 'qa-di-q', 'qa' );

		$t1      = $topic( $a, 'DI one' );
		$t2      = $topic( $a, 'DI two' );
		$foreign = (int) $reply( $t2 );
		$cross   = $reply( $t1, $foreign );
		$this->check( 'DI1: a reply cannot answer a reply in another topic', is_wp_error( $cross ) && 'jetonomy_invalid_parent' === $cross->get_error_code() );

		$qt = $topic( $q, 'DI target' );
		$qs = $topic( $q, 'DI source' );
		$at = (int) $reply( $qt );
		$as = (int) $reply( $qs );
		foreach ( array( array( $qt, $at ), array( $qs, $as ) ) as [ $pid, $rid ] ) {
			\Jetonomy\Models\Reply::mark_accepted( $rid );
			\Jetonomy\Models\Post::accept_reply( $pid, $rid );
		}
		\Jetonomy\Models\Post::merge_into( $qs, $qt );
		global $wpdb;
		$accepted = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . \Jetonomy\table( 'replies' ) . ' WHERE post_id = %d AND is_accepted = 1', $qt ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->check( 'DI2: a merged Q&A topic keeps one accepted answer, its own', array( (string) $at ) === array_map( 'strval', $accepted ), wp_json_encode( $accepted ) );

		$st     = $topic( $a, 'DI split' );
		$parent = (int) $reply( $st );
		$reply( $st, $parent );
		$reply( $st, $parent );
		$gone = (int) $reply( $st, $parent );
		\Jetonomy\Models\Reply::update( $gone, array( 'status' => 'trash' ) );
		$new = \Jetonomy\Models\Reply::split_to_topic( $parent, 'DI split new ' . $suffix );
		$this->check(
			'DI3: split counts only published replies, on both topics',
			$new && (int) \Jetonomy\Models\Post::find( $new )->reply_count === \Jetonomy\Models\Reply::count_by_post( $new )
				&& (int) \Jetonomy\Models\Post::find( $st )->reply_count === \Jetonomy\Models\Reply::count_by_post( $st )
		);

		// DI7: split moves the whole subtree, and a leaving accepted answer is un-accepted.
		$member = (int) wp_insert_user( array( 'user_login' => 'jt_qa_di_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'di-' . $suffix . '@example.test', 'role' => 'subscriber' ) );
		$rep    = static fn(): int => (int) \Jetonomy\Models\UserProfile::find_or_create( $member )->reputation;
		$by     = static fn( int $pid, int $parent = 0 ) => (int) \Jetonomy\Models\Reply::create( array( 'post_id' => $pid, 'author_id' => $member, 'content' => 'r', 'status' => 'publish', 'parent_id' => $parent ) );
		$sq     = $topic( $q, 'DI split tree' );
		$root   = $by( $sq );
		$child  = $by( $sq, $root );
		$grand  = $by( $sq, $child );
		$before = $rep();
		\Jetonomy\Models\Reply::accept_as_answer( $grand, $this->qa_admin );
		$moved = \Jetonomy\Models\Reply::split_to_topic( $root, 'DI split tree new ' . $suffix );
		$g = \Jetonomy\Models\Reply::find( $grand );
		$this->check(
			'DI7: split takes grandchildren along, and the source drops the answer that left',
			$moved && (int) $g->post_id === $moved && (int) $g->parent_id === $child && null === \Jetonomy\Models\Reply::find( $child )->parent_id
				&& empty( \Jetonomy\Models\Post::find( $sq )->accepted_reply_id ) && empty( $g->is_accepted ) && $rep() === $before
		);

		// DI9: a split never moves a private reply to a new audience, and never unmasks an anonymous one.
		$pt    = $topic( $a, 'DI split private' );
		$proot = $by( $pt );
		\Jetonomy\Models\Reply::set_private( $by( $pt, $proot ), true );
		$refused = \Jetonomy\Models\Reply::split_to_topic( $proot, 'DI split private new ' . $suffix );
		$anon    = (int) \Jetonomy\Models\Reply::create( array( 'post_id' => $pt, 'author_id' => $member, 'content' => 'anon', 'status' => 'publish', 'is_anonymous' => 1 ) );
		\Jetonomy\Models\Reply::update( $anon, array( 'is_anonymous' => 1 ) );
		$anon_topic = \Jetonomy\Models\Reply::split_to_topic( $anon, 'DI split anon new ' . $suffix );
		$this->check(
			'DI9: split refuses a thread with private replies and keeps an anonymous reply anonymous',
			is_wp_error( $refused ) && 'jetonomy_split_private' === $refused->get_error_code()
				&& is_int( $anon_topic ) && $anon_topic > 0 && ! empty( \Jetonomy\Models\Post::find( $anon_topic )->is_anonymous )
		);

		// DI8: merge takes back the losing answer's reputation and clears the source's pointer.
		$mt = $topic( $q, 'DI merge target' );
		$ms = $topic( $q, 'DI merge source' );
		\Jetonomy\Models\Reply::accept_as_answer( (int) $reply( $mt ), $member );
		$loser  = $by( $ms );
		$before = $rep();
		\Jetonomy\Models\Reply::accept_as_answer( $loser, $this->qa_admin );
		\Jetonomy\Models\Post::merge_into( $ms, $mt );
		$this->check( 'DI8: merging un-accepts the source answer properly and clears the source', $rep() === $before && empty( \Jetonomy\Models\Post::find( $ms )->accepted_reply_id ) && empty( \Jetonomy\Models\Post::find( $ms )->is_resolved ) );

		// DI10: a merge carries the opening post over without joining its author to the target space.
		$m1     = $space( 'qa-di-m1' );
		$m2     = $space( 'qa-di-m2' );
		$di_src = (int) \Jetonomy\Models\Post::create( array( 'space_id' => $m1, 'author_id' => $member, 'title' => 'DI merge src ' . $suffix, 'slug' => 'di-merge-src-' . $suffix, 'content' => 'x', 'status' => 'publish' ) );
		$di_dst = $topic( $m2, 'DI merge dst' );
		SpaceMember::remove( $m2, $member );
		\Jetonomy\Models\Post::merge_into( $di_src, $di_dst );
		$this->check( 'DI10: merging does not make the source author a member of the target space', ! SpaceMember::is_member( $m2, $member ) );

		// TC1: a tag page counts only topics the viewer may read, like its list.
		$tc_tag     = \Jetonomy\Models\Tag::find_or_create( 'qa-tc-' . $suffix );
		$tc_open    = $topic( $m1, 'TC open' );
		$tc_private = $topic( $m1, 'TC private' );
		\Jetonomy\Models\Post::update( $tc_private, array( 'is_private' => 1 ) );
		\Jetonomy\Models\Tag::attach_to_post( $tc_open, $tc_tag );
		\Jetonomy\Models\Tag::attach_to_post( $tc_private, $tc_tag );
		$tc_prev = get_current_user_id();
		wp_set_current_user( 0 );
		$tc_count = \Jetonomy\Models\Post::count_by_tag_visible( $tc_tag );
		$tc_list  = count( \Jetonomy\Models\Post::list_by_tag_visible( $tc_tag, 'latest', 50, 0 ) );
		wp_set_current_user( $tc_prev );
		$this->check( 'TC1: a guest\'s tag count matches the topics they can see (private excluded)', 1 === $tc_count && $tc_count === $tc_list, "count {$tc_count}, list {$tc_list}" );
		\Jetonomy\Models\Tag::delete( $tc_tag );
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$draft = $topic( $a, 'DI draft', 'draft' );
		$pub   = $topic( $a, 'DI pub' );
		$a0    = (int) \Jetonomy\Models\Space::find( $a )->post_count;
		\Jetonomy\Models\Post::update( $draft, array( 'space_id' => $b ) );
		$this->check( 'DI4: moving a draft leaves both space counts alone', (int) \Jetonomy\Models\Space::find( $a )->post_count === $a0 && 0 === (int) \Jetonomy\Models\Space::find( $b )->post_count );
		\Jetonomy\Models\Post::update( $pub, array( 'space_id' => $b ) );
		$this->check( 'DI5: moving a published topic moves its count', (int) \Jetonomy\Models\Space::find( $a )->post_count === $a0 - 1 && 1 === (int) \Jetonomy\Models\Space::find( $b )->post_count );

		$p     = $space( 'qa-di-p' );
		$older = $topic( $p, 'DI older busy' );
		for ( $i = 0; $i < 3; $i++ ) {
			$reply( $older );
		}
		$topic( $p, 'DI newer quiet' );
		$list = \Jetonomy\Models\Post::list_by_space_visible( $p, 0, false, 'popular', 5 );
		// Pro's Site Announcements pins a topic from ANOTHER space to the top of every list; judge only this space's rows.
		$list = array_values( array_filter( (array) $list, static fn( $r ) => (int) $r->space_id === $p ) );
		$this->check( 'DI6: Popular breaks vote ties by replies', $list && (int) $list[0]->id === $older );

		foreach ( array( $a, $b, $q, $p, $m1, $m2 ) as $sid ) {
			\Jetonomy\Space_Purge::purge( $sid );
		}
		wp_delete_user( $member );
	}

	/**
	 * Manual-reorder primitive, shared by categories and spaces.
	 *
	 * Had no coverage at all, which is why two corruptions shipped in a row on
	 * the categories screen: first the batch index was
	 * written as an absolute position, then the batch itself turned out to be
	 * longer than per_page because child rows render inline on the parent's page.
	 * Both silently overwrote the next page's positions.
	 *
	 * These assert the arithmetic and the invariant that actually matters -
	 * a page's writes must stay inside that page's band.
	 */
	/**
	 * Category visibility is ENFORCED, not just stored.
	 *
	 * `jt_categories.visibility` was written by the admin UI from day one and
	 * read by nothing: a `hidden` category was listed on the public directory
	 * and returned by an unauthenticated `GET /categories`, `visibility` field
	 * and all. A space inside it leaked the same way, because a space consulted
	 * only its own column and never its parent's.
	 *
	 * Both halves are asserted here rather than in a browser test because the
	 * defect is in the query, and a template test would pass the moment someone
	 * hid the row in CSS.
	 */
	private function test_category_visibility(): void {
		global $wpdb;

		$slug = 'jt-qa-vis-' . wp_generate_password( 6, false, false );
		$wpdb->insert(
			\Jetonomy\table( 'categories' ),
			array(
				'name'       => 'QA Visibility Probe',
				'slug'       => $slug,
				'visibility' => 'hidden',
				'parent_id'  => 0,
				'sort_order' => 0,
				'created_at' => \Jetonomy\now(),
			)
		);
		$cat_id = (int) $wpdb->insert_id;

		$previous_user = get_current_user_id();

		// CV1-CV3: a guest must not reach a hidden category by any read path.
		wp_set_current_user( 0 );
		$guest_slugs = array_column( Category::list_top_level(), 'slug' );
		$this->check( 'CV1: guest listing omits a hidden category', ! in_array( $slug, $guest_slugs, true ) );
		$this->check( 'CV2: guest cannot resolve a hidden category by slug', null === Category::find_by_slug( $slug ) );

		[ $guest_where ] = Category::listing_visibility_sql( 0 );
		$this->check( 'CV3: guest predicate restricts to public', str_starts_with( $guest_where, "visibility IN ('public')" ), $guest_where );

		// CV4: the owner keeps full sight - a filter that blinds the admin
		// screen would "pass" CV1-CV3 while breaking management.
		wp_set_current_user( $this->qa_admin );
		$admin_slugs = array_column( Category::list_top_level(), 'slug' );
		$this->check( 'CV4: a category manager still sees a hidden category', in_array( $slug, $admin_slugs, true ) );

		// CV5: effective visibility - a PUBLIC space inside a HIDDEN category
		// is concealed from a guest, resolved at read time from the parent.
		$spaces_table = \Jetonomy\table( 'spaces' );
		$wpdb->insert(
			$spaces_table,
			array(
				'category_id' => $cat_id,
				'parent_id'   => 0,
				'author_id'   => $this->qa_admin,
				'type'        => 'forum',
				'title'       => 'QA Visibility Probe Space',
				'slug'        => $slug . '-space',
				'visibility'  => 'public',
				'status'      => 'active',
				'created_at'  => \Jetonomy\now(),
			)
		);
		$space_id = (int) $wpdb->insert_id;

		wp_set_current_user( 0 );
		$guest_space_ids = array_map( 'intval', array_column( Space::list_by_category( $cat_id, 0 ), 'id' ) );
		$this->check(
			'CV5: a public space in a hidden category is concealed from a guest',
			! in_array( $space_id, $guest_space_ids, true )
		);

		$owner_space_ids = array_map( 'intval', array_column( Space::list_by_category( $cat_id, 1 ), 'id' ) );
		$this->check(
			'CV6: the owner still sees that space',
			in_array( $space_id, $owner_space_ids, true )
		);

		// CV7-CV12: the ACCESS half. CV1-CV6 only proved the space and category
		// stay out of LISTINGS, which is why the leak survived a release: every
		// read path answered from the space's own `visibility` field and never
		// looked at the parent, so a stranger holding the URL or the id got the
		// space, its topics and its JSON-LD. Each check below is one surface
		// that was serving that content.
		$posts_table = \Jetonomy\table( 'posts' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$posts_table,
			array(
				'space_id'   => $space_id,
				'author_id'  => $this->qa_admin,
				'title'      => 'QA Visibility Probe Topic',
				'slug'       => $slug . '-topic',
				'content'    => 'probe',
				'status'     => 'publish',
				'created_at' => \Jetonomy\now(),
			)
		);
		$post_id  = (int) $wpdb->insert_id;
		$probe_post = (object) array(
			'id'         => $post_id,
			'space_id'   => $space_id,
			'author_id'  => $this->qa_admin,
			'status'     => 'publish',
			'is_private' => 0,
		);
		$probe_space = (object) array(
			'id'          => $space_id,
			'category_id' => $cat_id,
			'visibility'  => 'public',
		);

		wp_set_current_user( 0 );
		$this->check(
			'CV7: a guest cannot read a space inside a hidden category',
			! Permission_Engine::can( 0, 'read', $space_id )
		);
		$this->check(
			'CV8: the direct URL conceals it from a guest (404, not a gate page)',
			Space::concealed_from_viewer( $probe_space, 0 )
		);
		$this->check(
			'CV9: the REST read gate agrees with the template gate',
			! Space::readable_by_viewer( $probe_space, 0 )
		);
		$this->check(
			'CV10: its topics are unreadable by a guest on every surface',
			! Permission_Engine::can_read_post( 0, $probe_post )
		);
		$this->check(
			'CV11: find_visible withholds a hidden category from a guest',
			null === Category::find_visible( $cat_id, 0 )
		);

		// CV13-CV15: membership overrides the parent, the same way it does for
		// a hidden SPACE. QA's read of one word has to hold: "hidden" means
		// only members can find this, so tidying a category must not take a
		// member's own space away from them - and a card that shows in a
		// listing must open, which is why the listing and the read side are
		// asserted together on the same row.
		$member_id = wp_insert_user(
			array(
				'user_login' => 'jt_qa_cv_member_' . $post_id,
				'user_pass'  => wp_generate_password( 16 ),
				'user_email' => 'jt-qa-cv-' . $post_id . '@test.local',
				'role'       => 'subscriber',
			)
		);
		$member_id = ( $member_id && ! is_wp_error( $member_id ) ) ? (int) $member_id : 0;

		if ( $member_id ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$spaces_table,
				array(
					'category_id' => $cat_id,
					'parent_id'   => 0,
					'author_id'   => $this->qa_admin,
					'type'        => 'forum',
					'title'       => 'QA Visibility Probe Private Space',
					'slug'        => $slug . '-private',
					'visibility'  => 'private',
					'status'      => 'active',
					'created_at'  => \Jetonomy\now(),
				)
			);
			$priv_space_id = (int) $wpdb->insert_id;
			SpaceMember::add( $priv_space_id, $member_id, 'member' );

			wp_set_current_user( $member_id );
			$member_space_ids = array_map( 'intval', array_column( Space::list_by_category( $cat_id, $member_id ), 'id' ) );
			$this->check(
				'CV13: a member keeps their own space listed inside a hidden category',
				in_array( $priv_space_id, $member_space_ids, true )
			);
			$this->check(
				'CV14: and can read it - a card that lists must open',
				Permission_Engine::can( $member_id, 'read', $priv_space_id )
			);
			$this->check(
				'CV15: but gains nothing else in that category',
				! in_array( $space_id, $member_space_ids, true )
					&& ! Permission_Engine::can( $member_id, 'read', $space_id )
			);

			$wpdb->delete( \Jetonomy\table( 'space_members' ), array( 'space_id' => $priv_space_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $spaces_table, array( 'id' => $priv_space_id ) );
			wp_delete_user( $member_id );
		} else {
			$this->skip( 'CV13: member keeps their space', 'test user creation failed' );
			$this->skip( 'CV14: member can read it', 'precondition not met' );
			$this->skip( 'CV15: member gains nothing else', 'precondition not met' );
		}

		// The widen-check that stops all of CV7-CV11 being satisfied by simply
		// denying everyone.
		wp_set_current_user( $this->qa_admin );
		$this->check(
			'CV12: the owner still reads the space and its topics',
			Permission_Engine::can( 1, 'read', $space_id )
				&& Space::readable_by_viewer( $probe_space, 1 )
				&& Permission_Engine::can_read_post( 1, $probe_post )
				&& null !== Category::find_visible( $cat_id, 1 )
		);

		wp_set_current_user( $previous_user );

		$wpdb->delete( $posts_table, array( 'id' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $spaces_table, array( 'id' => $space_id ) );
		$wpdb->delete( \Jetonomy\table( 'categories' ), array( 'id' => $cat_id ) );
	}

	/**
	 * A child space is listed under the category it was assigned.
	 *
	 * The category listing must not filter on `parent_id = 0`: a space with a parent has
	 * its `category_id` written and must still be listed, so an imported sub-forum is
	 * reachable from the directory.
	 *
	 * The count is asserted alongside the list because they are separate queries that
	 * share one clause: the two must agree or pagination disagrees with its own rows.
	 */
	private function test_child_space_in_category_listing(): void {
		global $wpdb;

		$suffix = wp_generate_password( 6, false, false );
		$cats   = \Jetonomy\table( 'categories' );
		$spaces = \Jetonomy\table( 'spaces' );

		$wpdb->insert(
			$cats,
			array(
				'name'       => 'QA Child Listing Probe',
				'slug'       => 'jt-qa-child-' . $suffix,
				'visibility' => 'public',
				'parent_id'  => 0,
				'sort_order' => 0,
				'created_at' => \Jetonomy\now(),
			)
		);
		$cat_id = (int) $wpdb->insert_id;

		$make_space = function ( int $parent_id, int $category_id, string $slug ) use ( $wpdb, $spaces ): int {
			$wpdb->insert(
				$spaces,
				array(
					'category_id' => $category_id,
					'parent_id'   => $parent_id,
					'author_id'   => $this->qa_admin,
					'type'        => 'forum',
					'title'       => 'QA Child Listing ' . $slug,
					'slug'        => $slug,
					'visibility'  => 'public',
					'status'      => 'active',
					'created_at'  => \Jetonomy\now(),
				)
			);
			return (int) $wpdb->insert_id;
		};

		$parent_id = $make_space( 0, $cat_id, 'jt-qa-parent-' . $suffix );
		$child_id  = $make_space( $parent_id, $cat_id, 'jt-qa-kid-' . $suffix );
		// The fixture inserts raw rows, bypassing Space::create(), so it must
		// retire the cached category tree itself the way every real write does.
		// Without this SS4 read a warm guest tree from before the insert.
		Space::bump_tree_generation();

		$previous_user = get_current_user_id();
		wp_set_current_user( 0 );

		$ids = array_map( 'intval', array_column( Space::list_by_category( $cat_id, 0 ), 'id' ) );
		$this->check( 'SS1: a child space appears under its assigned category', in_array( $child_id, $ids, true ) );
		$this->check( 'SS2: its top-level parent is still listed', in_array( $parent_id, $ids, true ) );

		$count = (int) Space::count_by_category( $cat_id, 0 );
		$this->check(
			'SS3: count_by_category agrees with the rows it paginates',
			$count === count( $ids ),
			"count={$count}, rows=" . count( $ids )
		);

		// SS4: listed once. The tree groups by category, so a duplicate would
		// show up as the same id twice in the same bucket.
		$tree   = Space::top_by_category( 50, 0 );
		$bucket = array_map( 'intval', array_column( $tree['spaces'][ $cat_id ] ?? array(), 'id' ) );
		$this->check(
			'SS4: the child is listed exactly once, not also nested',
			1 === count( array_keys( $bucket, $child_id, true ) ),
			wp_json_encode( $bucket )
		);

		wp_set_current_user( $previous_user );

		$wpdb->delete( $spaces, array( 'id' => $child_id ) );
		$wpdb->delete( $spaces, array( 'id' => $parent_id ) );
		$wpdb->delete( $cats, array( 'id' => $cat_id ) );
		self::bust_space_tree();
	}

	/**
	 * Drop the cached category tree so a probe's rows never outlive the test.
	 */
	private static function bust_space_tree(): void {
		if ( method_exists( Space::class, 'bump_tree_generation' ) ) {
			$m = new \ReflectionMethod( Space::class, 'bump_tree_generation' );
			$m->invoke( null );
		}
	}

	/**
	 * The leaderboard ranks by reputation, and only real members hold a rank.
	 *
	 * Rows are numbered by competition ranking, as the "Your rank" badge is, so tied
	 * members share a number. A profile whose WP user does not exist is excluded
	 * BEFORE it spends a position, so there is no visible hole (... 17, 18, 20).
	 */
	private function test_leaderboard_ranking(): void {
		$rows = UserProfile::list_for_leaderboard( 'all', 100, 0 );

		// LB1: no profile without a WP user may hold a rank. This is asserted
		// on the QUERY, not the view — filtering in the view would leave the
		// total and rank_for_user() counting a different population.
		$orphans = array_filter( $rows, static fn( $r ) => ! get_user_by( 'ID', (int) $r->user_id ) );
		$this->check(
			'LB1: leaderboard rows all resolve to a real member',
			0 === count( $orphans ),
			count( $orphans ) . ' orphan profile(s)'
		);

		// LB2: the total counts the same population the page lists. The page
		// holds at most 100 rows, so on a bigger community it must be full.
		$total = UserProfile::count_for_leaderboard( 'all' );
		$this->check(
			'LB2: count_for_leaderboard matches the listed population',
			min( $total, 100 ) === count( $rows ),
			"count={$total}, rows=" . count( $rows )
		);

		// LB3: ties share a rank — the property the view must now honour.
		// Derived from the same ordered page the view renders.
		$ok       = true;
		$detail   = '';
		$prev_rep = null;
		$expected = 0;
		foreach ( array_values( $rows ) as $i => $row ) {
			$rep = (int) $row->reputation;
			if ( null === $prev_rep || $rep < $prev_rep ) {
				$expected = $i + 1;
			}
			$prev_rep = $rep;

			$actual = UserProfile::rank_for_user( (int) $row->user_id, 'all' );
			if ( $actual !== $expected ) {
				$ok     = false;
				$detail = "user {$row->user_id} rep {$rep}: rank_for_user={$actual}, position-derived={$expected}";
				break;
			}
		}
		$this->check( 'LB3: competition rank agrees with reputation order (ties share)', $ok, $detail );

		// LB4: ranks never skip except across a shared rank. After N members share a rank,
		// the next is rank+N.
		$ranks    = array_map( static fn( $r ) => UserProfile::rank_for_user( (int) $r->user_id, 'all' ), array_values( $rows ) );
		$holes    = 0;
		$run_rank = null;
		$run_len  = 0;
		foreach ( $ranks as $r ) {
			if ( $r === $run_rank ) {
				++$run_len;
				continue;
			}
			if ( null !== $run_rank && $r !== $run_rank + $run_len ) {
				++$holes;
			}
			$run_rank = $r;
			$run_len  = 1;
		}
		$this->check( 'LB4: no unexplained gap in the rank sequence', 0 === $holes, "{$holes} gap(s)" );

		// LB5: the REST endpoint returns the SAME numbers as the shared
		// derivation. LB1-LB4 tested the model only, so the web board and the
		// REST controller could each number rows their own way and nothing
		// failed - which is exactly what happened: the web showed shared ranks
		// while REST counted positions, so the app contradicted the badge the
		// same member saw in a browser.
		$page     = UserProfile::list_for_leaderboard( 'all', 20, 0 );
		$expected = UserProfile::competition_ranks( $page, 'all', 0 );
		// The REST leaderboard is TTL-cached (lb:v3, 300s) and not busted on
		// reputation changes by design; clear it so this compares the rank
		// derivation, not freshness after an earlier run moved reputations.
		\Jetonomy\Cache::delete( 'lb:v3:all:20:0' );
		$request  = new \WP_REST_Request( 'GET', '/jetonomy/v1/leaderboards' );
		$request->set_param( 'limit', 20 );
		$request->set_param( 'offset', 0 );
		$payload = rest_do_request( $request )->get_data();
		$actual  = array_values( wp_list_pluck( (array) ( $payload['data'] ?? array() ), 'rank' ) );

		// Compare only the rows REST returned (a profile with no WP user is
		// skipped there by design), matched up by user id.
		$by_user = array();
		foreach ( array_values( $page ) as $i => $row ) {
			$by_user[ (int) $row->user_id ] = $expected[ $i ] ?? 0;
		}
		$mismatch = 0;
		foreach ( (array) ( $payload['data'] ?? array() ) as $item ) {
			$uid = (int) ( $item['user_id'] ?? 0 );
			if ( isset( $by_user[ $uid ] ) && (int) $item['rank'] !== $by_user[ $uid ] ) {
				++$mismatch;
			}
		}
		$this->check(
			'LB5: REST ranks match the shared competition derivation',
			0 === $mismatch && count( $actual ) > 0,
			"{$mismatch} row(s) disagree"
		);

		// LB6: the ordering is deterministic. Without a tiebreaker, MySQL may
		// return tied rows in a different order per page under LIMIT/OFFSET, so
		// a tied member can appear on two pages or on none.
		$first  = wp_list_pluck( UserProfile::list_for_leaderboard( 'all', 20, 0 ), 'user_id' );
		$second = wp_list_pluck( UserProfile::list_for_leaderboard( 'all', 20, 0 ), 'user_id' );
		$this->check(
			'LB6: the leaderboard page order is stable across identical queries',
			$first === $second && count( $first ) > 0
		);
	}

	/**
	 * reply_count counts PUBLISHED replies, through every status path.
	 *
	 * Reply::create() increments only for a published reply, as Recount defines the
	 * counter; update() applies its own +1/-1 when a reply crosses the publish boundary.
	 * An unconditional increment would count a held reply twice (1 against 0 published,
	 * then 2 against 1), inflating the thread by one per moderated reply.
	 */
	private function test_reply_count_moderation(): void {
		global $wpdb;

		$post_id = (int) $wpdb->get_var( 'SELECT id FROM ' . \Jetonomy\table( 'posts' ) . " WHERE status = 'publish' ORDER BY id DESC LIMIT 1" );
		if ( ! $post_id ) {
			$this->check( 'RC0: a published post exists to reply to', false, 'no post available' );
			return;
		}

		$posts_table   = \Jetonomy\table( 'posts' );
		$replies_table = \Jetonomy\table( 'replies' );

		$counter = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT reply_count FROM {$posts_table} WHERE id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$actual  = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$replies_table} WHERE post_id = %d AND status = 'publish'", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$restore = $counter();

		// RC1: a reply held for approval is not yet a published reply.
		$held = Reply::create(
			array(
				'post_id'   => $post_id,
				'author_id' => $this->qa_admin,
				'content'   => 'QA moderation probe',
				'status'    => 'pending',
			)
		);
		$this->check(
			'RC1: a pending reply does not raise reply_count',
			$counter() === $actual(),
			'counter ' . $counter() . ' vs published ' . $actual()
		);

		// RC2: approving it counts it exactly once, not a second time.
		Reply::update( $held, array( 'status' => 'publish' ) );
		$this->check(
			'RC2: approving a held reply counts it exactly once',
			$counter() === $actual(),
			'counter ' . $counter() . ' vs published ' . $actual()
		);

		// RC3: and the ordinary path is unchanged.
		$normal = Reply::create(
			array(
				'post_id'   => $post_id,
				'author_id' => $this->qa_admin,
				'content'   => 'QA direct probe',
			)
		);
		$this->check( 'RC3: a directly published reply still counts', $counter() === $actual() );

		Reply::delete( $normal );
		Reply::delete( $held );
		$this->check( 'RC4: deleting replies leaves the counter correct', $counter() === $actual() );

		// RC5-RC7: an ORPHANED reply must still render. This is the customer
		// symptom the card was opened for - a thread advertising "3 replies" and
		// showing none - and it survived the first fix because that one only
		// corrected the counter. Any moderator trashing a reply that has
		// children reproduces it.
		$parent_id = Reply::create(
			array(
				'post_id'   => $post_id,
				'author_id' => $this->qa_admin,
				'content'   => 'QA orphan parent',
			)
		);
		$child_id = Reply::create(
			array(
				'post_id'   => $post_id,
				'author_id' => $this->qa_admin,
				'content'   => 'QA orphan child',
				'parent_id' => $parent_id,
			)
		);
		$parent_id = is_wp_error( $parent_id ) ? 0 : (int) $parent_id;
		$child_id  = is_wp_error( $child_id ) ? 0 : (int) $child_id;

		if ( $parent_id > 0 && $child_id > 0 ) {
			$root_ids = static function () use ( $post_id ): array {
				return array_map(
					static fn( $r ) => (int) $r->id,
					Reply::get_threaded( $post_id, 'oldest', 50, 0 )
				);
			};

			$this->check(
				'RC5: a nested reply is NOT a root while its parent is published',
				! in_array( $child_id, $root_ids(), true )
			);

			Reply::update( $parent_id, array( 'status' => 'trash' ) );
			$this->check(
				'RC6: trashing the parent promotes the child to a root, not oblivion',
				in_array( $child_id, $root_ids(), true )
			);
			$this->check(
				'RC7: and the top-level count agrees with what renders',
				Reply::count_top_level( $post_id ) === count( $root_ids() )
			);

			$wpdb->delete( table( 'replies' ), array( 'id' => $child_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( table( 'replies' ), array( 'id' => $parent_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$this->skip( 'RC5: nested reply is not a root', 'reply insert failed' );
			$this->skip( 'RC6: orphan promoted to root', 'precondition not met' );
			$this->skip( 'RC7: count agrees with render', 'precondition not met' );
		}

		$wpdb->update( $posts_table, array( 'reply_count' => $restore ), array( 'id' => $post_id ) );
	}

	/**
	 * The bbPress importer counts what it will actually take.
	 *
	 * Every query hard-filtered `post_status = 'publish'`, which dropped closed
	 * topics and private/hidden forums - and the pre-import estimate used the
	 * SAME filter, so the final tally matched the estimate exactly and the
	 * shortfall was invisible from both ends. That symmetry is the thing worth
	 * guarding: an estimate that disagrees with the import is a visible bug, an
	 * estimate that agrees with a lossy import is a silent one.
	 *
	 * Skips when no bbPress content is present, so this is meaningful on a
	 * migration site and harmless everywhere else.
	 */
	private function test_bbpress_import_scope(): void {
		global $wpdb;

		$importer = new \Jetonomy\Import\BBPress_Importer();
		if ( ! $importer->is_source_available() ) {
			$this->skip( 'BB1: bbPress import scope', 'no bbPress content on this site' );
			return;
		}

		$stats = $importer->get_source_stats();

		// BB1: a closed topic is a topic. bbPress stores "closed" as the
		// post_status, so a publish-only filter drops it.
		$closed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'topic' AND post_status = 'closed'" );
		$topics = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'topic' AND post_status IN ('publish','closed')" );
		$this->check(
			'BB1: the topic estimate includes closed topics',
			(int) $stats['topics'] === $topics,
			"estimate {$stats['topics']}, publish+closed {$topics} (closed: {$closed})"
		);

		// BB2: private and hidden forums are forums.
		$forums = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'forum' AND post_status IN ('publish','private','hidden')" );
		$this->check(
			'BB2: the forum estimate includes private and hidden forums',
			(int) $stats['forums'] === $forums,
			"estimate {$stats['forums']}, importable {$forums}"
		);

		// BB3: the headline total is the sum of the parts the owner is shown -
		// they drifted apart before because each was computed independently.
		// The total also counts the profiles phase: one per distinct author.
		$authors = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_author) FROM {$wpdb->posts} WHERE post_type IN ('topic','reply') AND post_status IN ('publish','closed') AND post_author > 0" );
		$this->check(
			'BB3: total agrees with the per-type estimates plus one profile per author',
			$importer->get_total_count() === array_sum( $stats ) + $authors,
			$importer->get_total_count() . ' vs ' . array_sum( $stats ) . ' + ' . $authors
		);
	}

	/**
	 * The media sweep deletes only files we recorded as ours, and not on the
	 * first run.
	 *
	 * MD3 is the one that matters. An earlier version of this sweep was scoped
	 * to META_FLAG, which the backfill also applies to any subscriber-authored
	 * attachment - including another forum plugin's - and it force-deleted
	 * wpForo's files mid-migration, destroying the content the import existed
	 * to rescue. If MD3 ever fails, that incident is back.
	 */
	private function test_media_cleanup_scope(): void {
		global $wpdb;

		$previous = get_option( 'jetonomy_media_cleanup_report' );
		delete_option( 'jetonomy_media_cleanup_report' );

		$make = static function ( string $title, array $meta, int $days ): int {
			$when = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$id   = wp_insert_post(
				array(
					'post_type'      => 'attachment',
					'post_title'     => $title,
					'post_status'    => 'inherit',
					'post_author'    => 1,
					'post_mime_type' => 'image/png',
					'post_date'      => $when,
					'post_date_gmt'  => $when,
				)
			);
			foreach ( $meta as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			return (int) $id;
		};

		$ours_old   = $make( 'QA media ours old', array( \Jetonomy\Media_Library::META_ORIGIN => 'upload' ), 5 );
		$ours_fresh = $make( 'QA media ours fresh', array( \Jetonomy\Media_Library::META_ORIGIN => 'upload' ), 0 );
		// Flagged by the backfill but NOT recorded as ours - i.e. somebody else's file,
		// which the sweep must leave alone.
		$foreign = $make( 'QA media foreign', array( \Jetonomy\Media_Library::META_FLAG => '1' ), 30 );

		/*
		 * MD5-MD7: the sweep must not delete a file that is IN USE.
		 *
		 * The first version defined "in use" as "has a jt_attachments link
		 * row", and the only free caller of Attachment::link() is the importer
		 * - so every ordinary composer upload looked abandoned. QA reproduced
		 * it deleting an image inline in a published reply. These three cover
		 * each way an upload is actually referenced; if any fails, live member
		 * content is being destroyed.
		 */
		$used = array();
		$mk_used = static function ( string $title ) use ( $make, &$used ) {
			$id = $make( $title, array( \Jetonomy\Media_Library::META_ORIGIN => 'upload' ), 5 );
			update_post_meta( $id, '_wp_attached_file', '2026/09/' . sanitize_title( $title ) . '.png' );
			$used[] = $id;
			return array( $id, (string) get_post_meta( $id, '_wp_attached_file', true ) );
		};

		[ $inline_id, $inline_file ] = $mk_used( 'QA media inline in reply' );
		$reply_id                    = Reply::create(
			array(
				'post_id'   => (int) $wpdb->get_var( 'SELECT id FROM ' . \Jetonomy\table( 'posts' ) . " WHERE status = 'publish' ORDER BY id DESC LIMIT 1" ),
				'author_id' => $this->qa_admin,
				'content'   => '<img src="' . esc_url( content_url( '/uploads/' . $inline_file ) ) . '" />',
			)
		);

		[ $avatar_id, $avatar_file ] = $mk_used( 'QA media as avatar' );
		$profiles_tbl                = \Jetonomy\table( 'user_profiles' );
		$prev_avatar                 = $wpdb->get_var( "SELECT avatar_url FROM {$profiles_tbl} WHERE user_id = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$profiles_tbl} SET avatar_url = %s WHERE user_id = 1", content_url( '/uploads/' . $avatar_file ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		[ $cover_id, $cover_file ] = $mk_used( 'QA media as space cover' );
		$spaces_table                  = \Jetonomy\table( 'spaces' );
		$cover_space               = (int) $wpdb->get_var( "SELECT id FROM {$spaces_table} ORDER BY id ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$prev_cover                = $wpdb->get_var( $wpdb->prepare( "SELECT cover_image FROM {$spaces_table} WHERE id = %d", $cover_space ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$spaces_table} SET cover_image = %s WHERE id = %d", content_url( '/uploads/' . $cover_file ), $cover_space ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$first = \Jetonomy\Media_Library::cleanup_abandoned_uploads();
		$this->check(
			'MD1: the first sweep on a site reports and deletes nothing',
			0 === $first['deleted'] && $first['reported'] >= 1,
			wp_json_encode( $first )
		);
		$this->check( 'MD1b: and the eligible upload is still there', (bool) get_post( $ours_old ) );

		// MD1c: the scheduled hook actually reaches the sweep. A job can be
		// scheduled and still do nothing if its callback was never registered -
		// that exact shape was live in Pro, where the GC ran daily against a
		// table lookup that silently matched nothing.
		$this->check(
			'MD1c: jetonomy_cleanup_media is wired to a callback',
			has_action( 'jetonomy_cleanup_media' ) !== false
		);

		$second = \Jetonomy\Media_Library::cleanup_abandoned_uploads();
		$this->check( 'MD2: the next sweep removes an abandoned upload of ours', ! get_post( $ours_old ), wp_json_encode( $second ) );
		$this->check( 'MD3: a file that is NOT ours is never deleted', (bool) get_post( $foreign ) );
		$this->check( 'MD4: an upload inside the 24h grace is kept', (bool) get_post( $ours_fresh ) );

		// The three in-use shapes. Any failure here is live content destroyed.
		$this->check( 'MD5: an image inline in a published reply is never deleted', (bool) get_post( $inline_id ) );
		$this->check( 'MD6: a member avatar is never deleted', (bool) get_post( $avatar_id ) );
		$this->check( 'MD7: a space cover image is never deleted', (bool) get_post( $cover_id ) );

		// Restore the rows the in-use fixtures borrowed.
		Reply::delete( $reply_id );
		$wpdb->query( $wpdb->prepare( "UPDATE {$profiles_tbl} SET avatar_url = %s WHERE user_id = 1", $prev_avatar ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$spaces_table} SET cover_image = %s WHERE id = %d", $prev_cover, $cover_space ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $used as $id ) {
			if ( get_post( $id ) ) {
				wp_delete_post( $id, true );
			}
		}

		foreach ( array( $ours_old, $ours_fresh, $foreign ) as $id ) {
			if ( get_post( $id ) ) {
				wp_delete_post( $id, true );
			}
		}

		if ( false === $previous ) {
			delete_option( 'jetonomy_media_cleanup_report' );
		} else {
			update_option( 'jetonomy_media_cleanup_report', $previous, false );
		}
	}

	/**
	 * FO: subscriber fan-out walks large lists in bounded batches on Action
	 * Scheduler, so a space with thousands of followers cannot time out one
	 * run and silently drop everyone after that point.
	 */
	private function test_subscriber_fanout_batches(): void {
		global $wpdb;
		$hook   = 'jetonomy_fanout_post_subscribers';
		$author = $this->qa_admin; // Never a real member: posting earns reputation that the topic's deletion does not take back.
		$fake   = range( 990000001, 990000600 );
		$space  = Space::create( array( 'title' => 'QA FO', 'slug' => 'jt-qa-fo-' . wp_generate_password( 6, false, false ), 'author_id' => $author ) );
		$post   = 0;

		try {
			foreach ( $fake as $uid ) {
				\Jetonomy\Models\Subscription::subscribe( $uid, 'space', $space );
			}

			$seen  = array();
			$after = 0;
			do {
				$batch = \Jetonomy\Models\Subscription::get_subscribers( 'space', $space, $after, 250 );
				$seen  = array_merge( $seen, $batch );
				$after = $batch ? (int) end( $batch ) : $after;
			} while ( 250 === count( $batch ) );
			$this->check( 'FO1: cursor batches cover every subscriber once, in order', $fake === $seen );

			$post = Post::create( array( 'space_id' => $space, 'author_id' => $author, 'title' => 'QA FO', 'slug' => 'jt-qa-fo-p-' . wp_generate_password( 6, false, false ), 'content' => '<p>FO</p>' ) );
			do_action( 'jetonomy_after_create_post', $post, $space, null ); // As the REST create path fires it.
			$this->check( 'FO2: a post to a large space queues the fan-out on Action Scheduler', function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, array( $post, $space ), 'jetonomy' ) );

			$count = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_notifications WHERE object_type = 'post' AND object_id = %d AND type = 'new_post_in_sub'", $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Each run is made by hand, first taking it off the queue so a background Action Scheduler runner cannot run
			// the same batch too.
			$own = static function ( array $args ) use ( $hook ): void {
				as_unschedule_all_actions( $hook, $args, 'jetonomy' );
			};
			$own( array( $post, $space ) );
			do_action( $hook, $post, $space );
			$this->check( 'FO3: one run notifies a batch of 250 and queues the rest from its cursor', 250 === $count() && as_has_scheduled_action( $hook, array( $post, $space, 990000250 ), 'jetonomy' ), 'notified ' . $count() );

			$own( array( $post, $space, 990000250 ) );
			do_action( $hook, $post, $space, 990000250 );
			$own( array( $post, $space, 990000500 ) );
			do_action( $hook, $post, $space, 990000500 );
			$this->check( 'FO4: following the cursor reaches every subscriber exactly once', 600 === $count(), 'notified ' . $count() );
		} finally {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), 'jetonomy' );
				foreach ( array( array( $post, $space ), array( $post, $space, 990000250 ), array( $post, $space, 990000500 ) ) as $args ) {
					as_unschedule_all_actions( $hook, $args, 'jetonomy' );
				}
			}
			wp_clear_scheduled_hook( $hook, array( $post, $space ) );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}jt_notifications WHERE user_id BETWEEN 990000001 AND 990000600" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "DELETE FROM {$wpdb->prefix}jt_subscriptions WHERE user_id BETWEEN 990000001 AND 990000600" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			\Jetonomy\Space_Purge::purge( $space );
		}
	}

	/**
	 * PL: count phrases go through _n() so languages with 3+ plural forms
	 * translate every count; a renamed noun falls back to the owner's words
	 */
	private function test_count_label_plurals(): void {
		$polish = static function ( $t, $s, $p, $n, $d ) {
			if ( 'jetonomy' !== $d || '%s topic' !== $s ) {
				return $t;
			}
			if ( 1 === $n ) {
				return '%s temat';
			}
			return ( $n % 10 >= 2 && $n % 10 <= 4 && ( $n % 100 < 10 || $n % 100 >= 20 ) ) ? '%s tematy' : '%s tematów';
		};
		add_filter( 'ngettext', $polish, 10, 5 );
		$this->check( 'PL1: a 3-form language gets each form (1/2/5/22)', '1 temat|2 tematy|5 tematów|22 tematy' === implode( '|', array_map( static fn( $n ) => \Jetonomy\count_label( $n, 'topic' ), array( 1, 2, 5, 22 ) ) ) );
		remove_filter( 'ngettext', $polish, 10 );
		[ $sq_sql, $sq_params, $sq_like ] = \Jetonomy\Search\Fulltext_Search::match_predicate( array( 'p.title', 'p.content_plain' ), 'qa' );
		$this->check( 'SQ1: a short query scans titles only, never topic bodies', $sq_like && false === strpos( $sq_sql, 'content_plain' ) && 1 === count( $sq_params ) );
		[ $sq_sql ] = \Jetonomy\Search\Fulltext_Search::match_predicate( array( 'r.content_plain' ), 'qa' );
		$this->check( 'SQ2: a short query does not scan reply bodies', '0 = 1' === $sq_sql );
		[ $sq_sql ] = \Jetonomy\Search\Fulltext_Search::match_predicate( array( 'p.title', 'p.content_plain' ), 'caching' );
		$this->check( 'SQ3: a normal query still searches bodies through FULLTEXT', 0 === strpos( $sq_sql, 'MATCH(p.title, p.content_plain)' ) );
		$this->check( 'PL3: a stacked stat label agrees with its number', 'reply|replies|replies' === \Jetonomy\count_noun( 1, 'reply' ) . '|' . \Jetonomy\count_noun( 0, 'reply' ) . '|' . \Jetonomy\count_noun( 2, 'reply' ) );

		$saved = get_option( 'jetonomy_settings', array() );
		update_option( 'jetonomy_settings', array_merge( (array) $saved, array( 'topic_label_singular' => 'Thread', 'topic_label_plural' => 'Threads' ) ) );
		$this->check( 'PL2: a renamed noun uses the owner\'s singular and plural', '1 thread|5 threads' === \Jetonomy\count_label( 1, 'topic' ) . '|' . \Jetonomy\count_label( 5, 'topic' ) );
		update_option( 'jetonomy_settings', array_merge( (array) $saved, array( 'community_title' => 'Acme Forum' ) ) );
		$this->check( 'CT1: the community home name (page title, JSON-LD) is the owner\'s Community Title', 'Acme Forum' === \Jetonomy\community_home_name() );
		update_option( 'jetonomy_settings', $saved );
	}

	/**
	 * IT: every state.i18n key the community app reads is defined in the one
	 * shared list (Template_Loader::app_i18n), which community pages and the
	 * compose embed both use, so no screen falls back to English.
	 */
	private function test_app_strings_defined(): void {
		$js = (string) file_get_contents( JETONOMY_DIR . 'assets/js/view.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		preg_match_all( '/state\.i18n\??\.([a-zA-Z0-9_]+)/', $js, $m );
		$missing = array_diff( array_unique( $m[1] ), array_keys( \Jetonomy\Template_Loader::app_i18n() ) );
		$this->check( 'IT1: every state.i18n key view.js reads is defined for community pages and embeds', ! $missing, implode( ', ', $missing ) );
	}

	/**
	 * AB: the mark-notifications-read ability only marks the caller's own
	 * notifications; an id alone used to mark anyone's.
	 */
	private function test_ability_mark_read_scope(): void {
		global $wpdb;
		$suffix = wp_generate_password( 6, false, false );
		$owner  = (int) wp_insert_user( array( 'user_login' => 'jt_qa_ab_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'ab-' . $suffix . '@example.test', 'role' => 'subscriber' ) );
		$id     = Notification::create( array( 'user_id' => $owner, 'actor_id' => 0, 'type' => 'mention', 'object_type' => 'post', 'object_id' => 0, 'message' => 'QA AB' ) );
		$prev   = get_current_user_id();
		wp_set_current_user( $this->qa_admin );
		$result = ( new \Jetonomy\Abilities() )->execute_mark_notifications_read( array( 'notification_id' => $id ) );
		wp_set_current_user( $prev );
		$read = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT is_read FROM ' . table( 'notifications' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->check( 'AB1: another member cannot mark someone else\'s notification read', 0 === (int) $result['marked'] && 0 === $read );
		$wpdb->delete( table( 'notifications' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $owner );
	}

	/**
	 * QU: cancelling a job removes every queued copy, per-member ones with
	 * arguments included (per-member Gravatar checks used to survive deactivation).
	 */
	private function test_queue_cancel(): void {
		$hook = 'jetonomy_qa_queue_probe'; // Test-only hook: real queued jobs are never touched.
		\Jetonomy\Queue::async( $hook, array( 999981 ) );
		\Jetonomy\Queue::async( $hook, array( 999982 ) );
		$queued = \Jetonomy\Queue::is_queued( $hook, array( 999981 ) );
		\Jetonomy\Queue::cancel( $hook );
		$this->check( 'QU1: Queue::cancel() removes per-member jobs whatever their arguments', $queued && ! \Jetonomy\Queue::is_queued( $hook, array( 999981 ) ) && ! \Jetonomy\Queue::is_queued( $hook, array( 999982 ) ) );
	}

	/**
	 * HP1-HP5: Queue::prune_history() deletes our completed jobs older than 7 days, with their logs, and nothing else:
	 * not a recent one, not a failed one, not another plugin's group. Before: only Action Scheduler's own 31-day cleaner.
	 */
	private function test_queue_prune_history(): void {
		if ( ! \Jetonomy\Queue::has_as() || ! did_action( 'action_scheduler_init' ) ) {
			$this->skip( 'HP1: old completed Jetonomy jobs are pruned with their logs', 'Action Scheduler not loaded' );
			return;
		}
		if ( ! method_exists( \Jetonomy\Queue::class, 'prune_history' ) ) {
			$this->check( 'HP1: old completed Jetonomy jobs are pruned with their logs', false, 'Queue::prune_history() missing' );
			return;
		}
		global $wpdb;
		$hook  = 'jetonomy_qa_history_probe'; // Test-only hook.
		$store = \ActionScheduler::store();
		// A job scheduled and finished $age_days ago: the prune ages finished rows by their last attempt.
		$make = static function ( int $age_days, string $group, string $end ) use ( $hook, $store, $wpdb ): int {
			$id = (int) as_schedule_single_action( time() - $age_days * DAY_IN_SECONDS, $hook, array( wp_rand() ), $group );
			'failed' === $end ? $store->mark_failure( $id ) : $store->mark_complete( $id );
			$at = gmdate( 'Y-m-d H:i:s', time() - $age_days * DAY_IN_SECONDS );
			$wpdb->update( $wpdb->prefix . 'actionscheduler_actions', array( 'last_attempt_gmt' => $at, 'last_attempt_local' => $at ), array( 'action_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $id;
		};
		$old    = $make( 8, 'jetonomy', 'complete' );
		$recent = $make( 1, 'jetonomy', 'complete' );
		$failed = $make( 8, 'jetonomy', 'failed' );
		$other  = $make( 8, 'jt-qa-other-group', 'complete' );
		$logs   = $wpdb->prefix . 'actionscheduler_logs';
		$had    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$logs} WHERE action_id = %d", $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		// One call, as the daily cleanup makes it: it works through up to 50 runs of 200 rows itself.
		\Jetonomy\Queue::prune_history();
		$exists = static fn( int $id ): bool => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$left   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$logs} WHERE action_id = %d", $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->check( 'HP1: a Jetonomy job completed 8 days ago is deleted with its log rows', ! $exists( $old ) && $had > 0 && 0 === $left, "exists={$exists( $old )} logs {$had}->{$left}" );
		$this->check( 'HP2: a recent job, a failed job and another plugin\'s job are kept', $exists( $recent ) && $exists( $failed ) && $exists( $other ) );

		// HP4: Action Scheduler 3.x never purges failed rows, so a Jetonomy job that failed over 90 days ago goes here.
		$stale_failed = $make( 91, 'jetonomy', 'failed' );
		$other_failed = $make( 91, 'jt-qa-other-group', 'failed' );
		\Jetonomy\Queue::prune_history();
		$this->check( 'HP4: a Jetonomy job that failed 91 days ago is deleted; another plugin\'s is kept', ! $exists( $stale_failed ) && $exists( $other_failed ) );
		$store->delete_action( $other_failed );

		// HP3: the family-wide retention filter shortens the window.
		$keep_one = static fn(): int => 1;
		add_filter( 'jetonomy_finished_action_retention_days', $keep_one );
		$two_days = $make( 2, 'jetonomy', 'complete' );
		\Jetonomy\Queue::prune_history();
		remove_filter( 'jetonomy_finished_action_retention_days', $keep_one );
		$this->check( 'HP3: jetonomy_finished_action_retention_days = 1 deletes a job finished 2 days ago', ! $exists( $two_days ) );

		// HP5: one call clears more than one 200-row run.
		$many = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$many[] = $make( 8, 'jetonomy', 'complete' );
		}
		\Jetonomy\Queue::prune_history();
		$kept = array_filter( $many, $exists );
		$this->check( 'HP5: one daily prune deletes 250 old jobs, more than one 200-row run', ! $kept, count( $kept ) . ' left' );
		foreach ( $kept as $id ) {
			$store->delete_action( $id );
		}
		foreach ( array( $recent, $failed, $other, $two_days ) as $id ) {
			if ( $exists( $id ) ) {
				$store->delete_action( $id );
			}
		}
	}

	/**
	 * UL: the Upload media box alone decides community uploads, even for a role
	 * that holds WordPress's own upload_files.
	 */
	private function test_upload_box_rules(): void {
		$suffix = wp_generate_password( 6, false, false );
		$user   = (int) wp_insert_user( array( 'user_login' => 'jt_qa_up_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'up-' . $suffix . '@example.test', 'role' => 'author' ) );
		if ( $user <= 0 ) {
			$this->skip( 'UL1: upload box', 'could not create a test author' );
			return;
		}
		$previous = get_current_user_id();
		$wp_user  = new \WP_User( $user );
		$wp_user->add_cap( 'jetonomy_upload_media', false ); // As if the Author box were unticked.
		wp_set_current_user( $user );
		$status = rest_do_request( new \WP_REST_Request( 'POST', '/jetonomy/v1/media' ) )->get_status();
		$this->check( 'UL1: an Author with Upload media unticked cannot upload, despite upload_files', user_can( $user, 'upload_files' ) && ! \Jetonomy\Permissions\Capabilities::can_upload( $user ) && 403 === $status, "HTTP {$status}" );
		$wp_user->remove_cap( 'jetonomy_upload_media' );
		$wp_user->add_cap( 'jetonomy_upload_media' );
		$this->check( 'UL2: ticking Upload media gives it back', \Jetonomy\Permissions\Capabilities::can_upload( $user ) );
		wp_set_current_user( $previous );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user );
	}

	/**
	 * EM: the "edited" marker shows only for a real edit made a minute or more after posting.
	 */
	private function test_edited_marker(): void {
		$render = static function ( $edited_at ): string {
			ob_start();
			\Jetonomy\Template_Loader::partial( 'edited-mark', array( 'item' => (object) array( 'created_at' => '2026-01-01 10:00:00', 'edited_at' => $edited_at ) ) );
			return trim( (string) ob_get_clean() );
		};
		$this->check( 'EM1: a never-edited post shows no edited marker', '' === $render( null ) && '' === $render( '' ) );
		$this->check( 'EM2: an edit within the first minute shows no marker', '' === $render( '2026-01-01 10:00:30' ) );
		$this->check( 'EM3: a later edit shows the marker', false !== strpos( $render( '2026-01-01 12:00:00' ), 'jt-edited' ) );
	}

	/**
	 * NV: a notification about a topic in a private space disappears for a
	 * member who can no longer read that space, on the Jetonomy list and the
	 * host bell twin alike.
	 */
	private function test_notification_space_read_gate(): void {
		global $wpdb;
		$suffix  = wp_generate_password( 6, false, false );
		$stay    = (int) wp_insert_user( array( 'user_login' => 'jt_qa_nv_stay_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'nv-stay-' . $suffix . '@example.test', 'role' => 'subscriber' ) );
		$leave   = (int) wp_insert_user( array( 'user_login' => 'jt_qa_nv_leave_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'nv-leave-' . $suffix . '@example.test', 'role' => 'subscriber' ) );
		$space   = Space::create( array( 'title' => 'QA NV Private', 'slug' => 'jt-qa-nv-' . $suffix, 'author_id' => $this->qa_admin, 'type' => 'forum', 'visibility' => 'private' ) );
		$post    = 0;

		try {
			SpaceMember::add( (int) $space, $stay, 'member' );
			SpaceMember::add( (int) $space, $leave, 'member' );
			$post = (int) Post::create( array( 'space_id' => (int) $space, 'author_id' => $this->qa_admin, 'title' => 'QA NV topic', 'slug' => 'jt-qa-nv-topic-' . $suffix, 'content' => '<p>x</p>', 'status' => 'publish' ) );
			foreach ( array( $stay, $leave ) as $uid ) {
				Notification::create( array( 'user_id' => $uid, 'actor_id' => 1, 'type' => 'new_post_in_sub', 'object_type' => 'post', 'object_id' => $post, 'message' => 'QA NV' ) );
			}
			$sees = static fn( int $uid ): bool => in_array( $post, array_map( static fn( $n ) => (int) $n->object_id, Notification::list_for_user( $uid, 50 ) ), true );
			$bell = static fn( int $uid ): bool => (bool) Notification::targets_visible( $uid, array( 'k' => array( 'type' => 'new_post_in_sub', 'object_type' => 'post', 'object_id' => $post, 'actor_id' => 1 ) ) )['k'];

			$this->check( 'NV1: a member sees the private-space notification (list and bell)', $sees( $leave ) && $bell( $leave ) );
			SpaceMember::remove( (int) $space, $leave );
			$this->check( 'NV2: after removal it is gone from the Jetonomy list', ! $sees( $leave ) );
			$this->check( 'NV3: and the bell twin agrees', ! $bell( $leave ) );
			$this->check( 'NV4: a member who stayed still sees it', $sees( $stay ) && $bell( $stay ) );
		} finally {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}jt_notifications WHERE message = %s AND user_id IN (%d,%d)", 'QA NV', $stay, $leave ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $space ) {
				\Jetonomy\Space_Purge::purge( (int) $space );
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $stay );
			wp_delete_user( $leave );
		}
	}

	/**
	 * CH: categories nest two levels deep, a hidden parent hides its branch,
	 * and a category cannot be deleted from under its sub-categories or live
	 * spaces.
	 */
	private function test_category_hierarchy_rules(): void {
		global $wpdb;
		$suffix = wp_generate_password( 6, false, false );
		$table  = table( 'categories' );
		$make   = static fn( string $name, int $parent = 0, string $vis = 'public' ): int => Category::create(
			array(
				'name'       => 'QA CH ' . $name,
				'slug'       => 'jt-qa-ch-' . strtolower( $name ) . '-' . $suffix,
				'parent_id'  => $parent,
				'visibility' => $vis,
			)
		);
		$top    = $make( 'Top' );
		$child  = $make( 'Child', $top );
		$deep   = $make( 'Deep', $child );
		$space  = 0;

		try {
			$this->check( 'CH1: a machine write under a sub-category lands on its top-level ancestor', $top === (int) ( Category::find( $deep )->parent_id ?? 0 ) );
			$this->check( 'CH2: a category cannot parent itself', is_wp_error( Category::update( $top, array( 'parent_id' => $top ) ) ) );
			$this->check( 'CH3: a parent cannot move under its own child (cycle)', is_wp_error( Category::update( $top, array( 'parent_id' => $child ) ) ) );
			$this->check( 'CH4: a missing parent is refused', null !== Category::parent_error( 0, PHP_INT_MAX ) );
			$this->check( 'CH5: a third level is refused', null !== Category::parent_error( 0, $child ) );

			$other = $make( 'Other' );
			$this->check( 'CH5b: a category with sub-categories cannot become one', null !== Category::parent_error( $top, $other ) );
			Category::delete( $other );

			$blocked = Category::delete( $top );
			$this->check( 'CH6: a category with sub-categories cannot be deleted', is_wp_error( $blocked ) && 409 === ( $blocked->get_error_data()['status'] ?? 0 ) );

			$space = Space::create(
				array(
					'title'       => 'QA CH Space',
					'slug'        => 'jt-qa-ch-space-' . $suffix,
					'category_id' => $deep,
					'author_id'   => $this->qa_admin,
					'type'        => 'forum',
				)
			);
			$this->check( 'CH7: a category holding an active space cannot be deleted', is_wp_error( Category::delete( $deep ) ) );
			Space::update( $space, array( 'status' => 'locked' ) );
			$this->check( 'CH7b: a locked (live, read-only) space blocks the delete too', is_wp_error( Category::delete( $deep ) ) );

			Space::update( $space, array( 'status' => 'archived' ) );
			$this->check( 'CH8: an archived space does not block the delete', true === Category::delete( $deep ) );
			$this->check( 'CH9: and is parked as uncategorised, not left under a dead category', 0 === (int) ( Space::find( $space )->category_id ?? -1 ) );

			// CH10: a hidden parent hides its branch from a guest by URL too.
			Category::update( $top, array( 'visibility' => 'hidden' ) );
			$child_slug = Category::find( $child )->slug;
			$previous   = get_current_user_id();
			wp_set_current_user( 0 );
			$this->check( 'CH10: a public sub-category under a hidden parent is not resolvable by a guest', null === Category::find_by_slug( $child_slug ) );
			wp_set_current_user( $previous );

			// CH11: the migration keeps an orphan's child grouped under it. The child gets the
			// LOWER id so it is processed before its parent, which keeps it from being
			// flattened to top level.
			$wpdb->insert( $table, array( 'name' => 'QA CH Orphan kid', 'slug' => 'jt-qa-ch-orphankid-' . $suffix, 'parent_id' => 0, 'created_at' => \Jetonomy\now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$orphan_kid = (int) $wpdb->insert_id;
			$wpdb->insert( $table, array( 'name' => 'QA CH Orphan', 'slug' => 'jt-qa-ch-orphan-' . $suffix, 'parent_id' => PHP_INT_MAX, 'created_at' => \Jetonomy\now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$orphan = (int) $wpdb->insert_id;
			$wpdb->update( $table, array( 'parent_id' => $orphan ), array( 'id' => $orphan_kid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			require_once JETONOMY_DIR . 'includes/db/migrations/class-migration_2_0_1.php';
			( new \Jetonomy\DB\Migrations\Migration_2_0_1() )->up();
			$this->check(
				'CH11: migration makes an orphan top-level and keeps its child under it',
				0 === (int) Category::find( $orphan )->parent_id && $orphan === (int) Category::find( $orphan_kid )->parent_id
			);
		} finally {
			if ( $space ) {
				\Jetonomy\Space_Purge::purge( (int) $space ); // Members and content too, not just the row.
			}
			// Raw delete: fixtures must go even when a check above failed and
			// left the tree in a state Category::delete() would refuse.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE slug LIKE %s", '%' . $wpdb->esc_like( '-' . $suffix ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Space::bump_tree_generation();
		}
	}

	/**
	 * CS: every category writer gets a free slug, an explicit slug clash on
	 * edit is refused with a reason, and colour is a top-level accent only
	 */
	private function test_category_slug_and_colour(): void {
		global $wpdb;
		$name = 'QA CS ' . wp_generate_password( 6, false, false );
		$ids  = array();

		try {
			$ids[] = $top = Category::create( array( 'name' => $name, 'color' => '#2563eb' ) );
			$ids[] = $dup = Category::create( array( 'name' => $name, 'color' => 'not-a-colour' ) );
			$ids[] = $sub = Category::create( array( 'name' => $name . ' Sub', 'parent_id' => $top, 'color' => '#e11d48' ) );

			$this->check( 'CS1: a second category with the same name gets its own slug instead of failing', $dup > 0 && Category::find( $dup )->slug === Category::find( $top )->slug . '-1' );
			$this->check( 'CS2: a non-hex colour is dropped, a hex colour is kept on a top-level category', null === Category::find( $dup )->color && '#2563eb' === Category::find( $top )->color );
			$this->check( 'CS3: a sub-category never stores a colour', null === Category::find( $sub )->color );

			$clash = Category::update( $dup, array( 'slug' => Category::find( $top )->slug ) );
			$this->check( 'CS4: editing a slug onto one in use is refused with 409', is_wp_error( $clash ) && 409 === ( $clash->get_error_data()['status'] ?? 0 ) );

			Category::update( $dup, array( 'parent_id' => $top, 'color' => '#123456' ) );
			$this->check( 'CS5: moving a category under a parent clears its colour', null === Category::find( $dup )->color );
		} finally {
			foreach ( array_reverse( array_filter( $ids ) ) as $id ) {
				$wpdb->delete( table( 'categories' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			Space::bump_tree_generation();
		}
	}

	/**
	 * DD: demo data can be brought back after it was skipped or removed - the
	 * route exists for all three verbs and is admin-only.
	 * Does not seed: that would rewrite the site's demo set on every QA run.
	 */
	private function test_demo_data_route(): void {
		$routes  = rest_get_server()->get_routes();
		$methods = array();
		foreach ( (array) ( $routes['/jetonomy/v1/admin/demo-data'] ?? array() ) as $handler ) {
			$methods = array_merge( $methods, array_keys( (array) ( $handler['methods'] ?? array() ) ) );
		}
		$this->check( 'DD1: /admin/demo-data answers GET, POST and DELETE', ! array_diff( array( 'GET', 'POST', 'DELETE' ), $methods ) );

		$previous = get_current_user_id();
		$guest    = new \WP_REST_Request( 'POST', '/jetonomy/v1/admin/demo-data' );
		$guest->set_param( 'confirm', true );
		wp_set_current_user( 0 );
		$status = rest_do_request( $guest )->get_status();
		wp_set_current_user( $previous );
		$this->check( 'DD2: a guest cannot import demo data', 401 === $status );

		// A plain POST (no confirm) must never seed: it is refused before the seeder runs.
		$before = get_option( 'jetonomy_demo_data' );
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
		$plain = rest_do_request( new \WP_REST_Request( 'POST', '/jetonomy/v1/admin/demo-data' ) )->get_status();
		wp_set_current_user( $previous );
		$this->check( 'DD3: a plain admin POST to /admin/demo-data is refused and seeds nothing', 400 === $plain && get_option( 'jetonomy_demo_data' ) === $before, "status {$plain}" );
	}

	/**
	 * BP: the breadcrumb prints before <main> by default and moves to the
	 * in-main slot when a site asks for it.
	 */
	private function test_breadcrumb_placement(): void {
		$crumbs  = array( array( 'label' => 'QA BP', 'url' => '' ) );
		$capture = static function ( callable $fn ): string {
			ob_start();
			$fn();
			return (string) ob_get_clean();
		};

		$before = $capture( static fn() => \Jetonomy\Template_Loader::breadcrumb( $crumbs ) );
		$slot   = $capture( static fn() => \Jetonomy\Template_Loader::breadcrumb_in_main() );
		$this->check( 'BP1: by default the trail prints before <main> and the in-main slot stays empty', str_contains( $before, 'jt-crumb' ) && '' === $slot );

		$inside = static fn(): string => 'inside_main';
		add_filter( 'jetonomy_breadcrumb_placement', $inside );
		$before = $capture( static fn() => \Jetonomy\Template_Loader::breadcrumb( $crumbs ) );
		$slot   = $capture( static fn() => \Jetonomy\Template_Loader::breadcrumb_in_main() );
		remove_filter( 'jetonomy_breadcrumb_placement', $inside );
		$this->check( 'BP2: inside_main moves the trail into the in-main slot, printed once', '' === $before && 1 === substr_count( $slot, 'jt-crumb' ) );
	}

	/**
	 * SA: REST /search runs through the search adapter. A plugin adapter that
	 * implements the full query contract serves it; one with only the narrow
	 * contract cannot carry the filters and leaves REST on MySQL; the
	 * query-args filter result is used.
	 */
	private function test_search_adapter_routing(): void {
		$narrow = new class() implements \Jetonomy\Adapters\Search_Adapter {
			public static bool $on = true;
			public function is_active(): bool { return self::$on; }
			public function index( string $object_type, int $object_id, array $data ): void {}
			public function search( string $query, string $type, ?int $space_id, int $limit, int $offset ): array { return array(); }
			public function delete( string $object_type, int $object_id ): void {}
		};
		\Jetonomy\Adapters\Adapter_Registry::register_search( 'qa-narrow', $narrow );
		$this->check( 'SA1: an adapter without the full query contract does not take over REST search', \Jetonomy\Adapters\Adapter_Registry::get_search_query() instanceof \Jetonomy\Search\Fulltext_Search );
		$narrow::$on = false;

		$full = new class() extends \Jetonomy\Search\Fulltext_Search {
			public static bool $on = true;
			public function is_active(): bool { return self::$on; }
			public function query( array $args ): array {
				return array( 'items' => array( (object) array( 'id' => 987654, 'title' => 'QA SA stub', 'space_id' => 0, 'author_id' => 0 ) ), 'total' => 1 );
			}
		};
		\Jetonomy\Adapters\Adapter_Registry::register_search( 'qa-full', $full );
		$req = new \WP_REST_Request( 'GET', '/jetonomy/v1/search' );
		$req->set_param( 'q', 'anything' );
		$req->set_param( 'type', 'tag' );
		$data = rest_do_request( $req )->get_data();
		$full::$on = false;
		$this->check( 'SA2: a plugin adapter with the full contract answers REST search', 987654 === (int) ( $data['data'][0]['id'] ?? 0 ) );

		$one = static fn( array $args ): array => array_merge( $args, array( 'limit' => 1 ) );
		add_filter( 'jetonomy_search_query_args', $one );
		$found = \Jetonomy\Adapters\Adapter_Registry::get_search_query()->query( array( 'type' => 'tag', 'q' => '', 'limit' => 5 ) );
		remove_filter( 'jetonomy_search_query_args', $one );
		$this->check( 'SA3: jetonomy_search_query_args changes the query it filters', count( $found['items'] ) <= 1 );

		// SA4/SA5: a plugin adapter is fed - index() on create, delete() on delete.
		global $wpdb;
		// A throwaway topic: firing the create hook for a real one would credit its real author.
		$sa_space = (int) $wpdb->get_var( "SELECT id FROM " . table( 'spaces' ) . " WHERE status = 'active' ORDER BY id LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$post_id  = (int) Post::create( array( 'space_id' => $sa_space, 'author_id' => $this->qa_admin, 'title' => 'QA SA topic', 'slug' => 'jt-qa-sa-' . wp_generate_password( 6, false, false ), 'content' => 'x', 'status' => 'publish' ) );
		$spy     = new class() extends \Jetonomy\Search\Fulltext_Search {
			public static bool $on = true;
			public static array $calls = array();
			public function is_active(): bool { return self::$on; }
			public function index( string $object_type, int $object_id, array $data ): void { self::$calls[] = "index:{$object_type}:{$object_id}"; }
			public function delete( string $object_type, int $object_id ): void { self::$calls[] = "delete:{$object_type}:{$object_id}"; }
		};
		\Jetonomy\Adapters\Adapter_Registry::register_search( 'qa-spy', $spy );
		do_action( 'jetonomy_after_create_post', $post_id, 0, null );
		do_action( 'jetonomy_after_delete_post', 987655 );
		$spy::$on = false;
		$this->check( 'SA4: a plugin adapter is sent a published topic when it is created', $post_id > 0 && in_array( "index:post:{$post_id}", $spy::$calls, true ) );
		$this->check( 'SA5: a plugin adapter is told when a topic is deleted', in_array( 'delete:post:987655', $spy::$calls, true ) );
		Post::delete( $post_id );
	}

	/**
	 * NR: reading an object reads that member's notifications about it, here
	 * and (one signal) in the host's bell; other recipients keep theirs unread
	 */
	private function test_notification_read_for_object(): void {
		global $wpdb;
		$object = 900000 + wp_rand( 1, 99999 );
		$ids    = array();
		foreach ( array( 1, 2 ) as $uid ) {
			$ids[ $uid ] = \Jetonomy\Models\Notification::create(
				array(
					'user_id'     => $uid,
					'actor_id'    => 0,
					'type'        => 'message',
					'object_type' => 'message',
					'object_id'   => $object,
					'message'     => 'QA NR',
				)
			);
		}
		$signals = array();
		$spy     = static function ( $type, $id, $user ) use ( &$signals ): void {
			$signals[] = "{$type}:{$id}:{$user}";
		};
		add_action( 'jetonomy_community_notification_read', $spy, 10, 3 );
		$marked = \Jetonomy\Models\Notification::mark_read_for_object( 1, 'message', $object );
		remove_action( 'jetonomy_community_notification_read', $spy, 10 );

		$read = static fn( int $id ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT is_read FROM ' . table( 'notifications' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->check( 'NR1: the reader\'s notification about the object is marked read, another member\'s is not', 1 === $marked && 1 === $read( (int) $ids[1] ) && 0 === $read( (int) $ids[2] ) );
		$this->check( 'NR2: the host is told once, for the reader only', array( "message:{$object}:1" ) === $signals );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . table( 'notifications' ) . ' WHERE object_type = %s AND object_id = %d', 'message', $object ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * AX: an anonymous topic never names its author outside the byline -
	 * not in the page's SEO meta or JSON-LD, the shortcodes, or Abilities
	 * (2.0.1 pre-release smoke found the page head and these siblings
	 * reading author_id directly).
	 */
	private function test_anonymous_author_masked_everywhere(): void {
		global $wpdb;
		$space = $wpdb->get_row( "SELECT id, slug FROM " . table( 'spaces' ) . " WHERE visibility = 'public' AND status = 'active' ORDER BY id LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $space ) {
			$this->skip( 'AX: anonymous author masking', 'needs a public space' );
			return;
		}
		// A throwaway author with a unique name: an existing member may have
		// signed topics in the same space, and their name showing beside those
		// is correct, not a leak.
		$token  = wp_generate_password( 8, false, false );
		$author = wp_insert_user(
			array(
				'user_login'   => 'jt_qa_ax_' . strtolower( $token ),
				'user_email'   => 'jt-qa-ax-' . strtolower( $token ) . '@example.invalid',
				'user_pass'    => wp_generate_password( 24 ),
				'display_name' => 'QA Anon ' . $token,
			)
		);
		if ( is_wp_error( $author ) ) {
			$this->skip( 'AX: anonymous author masking', 'could not create a test author' );
			return;
		}
		$real   = \Jetonomy\user_display_name( $author );
		$id   = Post::create(
			array(
				'space_id'     => (int) $space->id,
				'author_id'    => $author,
				'title'        => 'QA AN ' . wp_generate_password( 6, false, false ),
				'slug'         => 'qa-an-' . strtolower( wp_generate_password( 8, false, false ) ),
				'content'      => '<p>QA anonymous masking</p>',
				'status'       => 'publish',
				'is_anonymous' => 1,
			)
		);
		// Pro gates anonymity per space and drops the flag when the space has
		// not opted in. This test is about masking, not the gate.
		if ( empty( Post::find( (int) $id )->is_anonymous ) ) {
			Post::update( (int) $id, array( 'is_anonymous' => 1 ) );
		}
		$post     = Post::find( (int) $id );
		$previous = get_current_user_id();

		try {
			$html = wp_remote_retrieve_body( wp_remote_get( \Jetonomy\route_url( 'post', $space->slug, $post->slug ), array( 'timeout' => 20 ) ) );
			$this->check( 'AX1: the anonymous topic page names no author in its SEO meta or JSON-LD', '' !== $html && false === strpos( $html, 'property="article:author"' ) && false === strpos( $html, esc_html( $real ) ) && false === strpos( $html, $real ) );

			wp_set_current_user( 0 );
			$recent = do_shortcode( '[jetonomy_recent_posts count="50" space_id="' . (int) $space->id . '"]' );
			$this->check( 'AX2: the recent posts shortcode shows the anonymous topic without its author', false !== strpos( $recent, $post->title ) && false === strpos( $recent, esc_html( $real ) ) );

			$ability = ( new \Jetonomy\Abilities() )->execute_get_post( array( 'post_id' => (int) $id ) );
			$this->check( 'AX3: the get-post ability masks the anonymous author', is_array( $ability ) && $real !== ( $ability['author_name'] ?? $real ) );

			$req   = new \WP_REST_Request( 'GET', '/jetonomy/v1/oembed' );
			$req->set_param( 'url', \Jetonomy\route_url( 'post', $space->slug, $post->slug ) );
			$embed = (string) wp_json_encode( rest_do_request( $req )->get_data() );
			$this->check( 'AX4: the public oEmbed of an anonymous topic names no author', false !== strpos( $embed, 'Anonymous' ) && false === strpos( $embed, $real ) && false === strpos( $embed, '/u/' ) );

			wp_set_current_user( $previous );
			$objects = \Jetonomy\Author::objects_of( array( (object) array( 'object_type' => 'post', 'object_id' => (int) $id ) ) );
			$this->check( 'AX5: admin activity and revision rows show the anonymous author as Anonymous', \Jetonomy\Author::hides_actor( (int) $author, $objects[ 'post:' . (int) $id ] ?? null ) && ! \Jetonomy\Author::hides_actor( (int) $author + 1, $objects[ 'post:' . (int) $id ] ?? null ) );

			// AX6: an anonymous topic earns its author no points, so no reputation row can point back at them.
			$awarded  = \Jetonomy\Trust\Reputation::award( (int) $author, 'post_created', array( 'object_type' => 'post', 'object_id' => (int) $id ) );
			$rep_row  = $wpdb->get_row( $wpdb->prepare( 'SELECT object_type, object_id FROM ' . table( 'activity_log' ) . " WHERE user_id = %d AND action = 'reputation_changed' ORDER BY id DESC LIMIT 1", (int) $author ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$activity = ( new \Jetonomy\Abilities() )->execute_get_activity( array( 'limit' => 5 ) )['items'];
			$named    = array_filter( $activity, static fn( $a ) => 'post' === $a['object_type'] && (int) $a['object_id'] === (int) $id && (int) $a['user_id'] === (int) $author );
			$this->check( 'AX6: an anonymous topic earns its author no points, writes no reputation row for the topic, and the activity tool does not name its author', 0 === $awarded && ! ( $rep_row && 'post' === $rep_row->object_type && (int) $rep_row->object_id === (int) $id ) && ! $named );
			$wpdb->delete( table( 'activity_log' ), array( 'user_id' => (int) $author ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			// PV2: a private accepted answer stays out of the public page source.
			$token  = 'pvtwozq' . strtolower( wp_generate_password( 6, false, false ) );
			Post::update( (int) $id, array( 'type' => 'question', 'is_anonymous' => 0 ) );
			$answer = (int) Reply::create( array( 'post_id' => (int) $id, 'author_id' => (int) $author, 'content' => "<p>{$token}</p>", 'is_private' => 1 ) );
			Post::update( (int) $id, array( 'accepted_reply_id' => $answer ) );
			$html = wp_remote_retrieve_body( wp_remote_get( \Jetonomy\route_url( 'post', $space->slug, $post->slug ), array( 'timeout' => 20 ) ) );
			$this->check( 'PV2: a private accepted answer is not in the guest page or its JSON-LD', '' !== $html && false !== strpos( $html, 'QAPage' ) && false === strpos( $html, $token ) );
		} finally {
			wp_set_current_user( $previous );
			Post::delete( (int) $id );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $author );
		}
	}

	/**
	 * CR: the admin reorder saves one sibling group, and the server decides
	 * which ids belong to it - sub-categories can be reordered, and a stale or
	 * forged batch cannot move rows outside its group.
	 */
	private function test_category_sibling_reorder(): void {
		global $wpdb;
		$suffix = wp_generate_password( 6, false, false );
		$table  = table( 'categories' );
		$make   = static fn( string $name, int $parent = 0 ): int => Category::create(
			array(
				'name'      => 'QA CR ' . $name,
				'slug'      => 'jt-qa-cr-' . strtolower( $name ) . '-' . $suffix,
				'parent_id' => $parent,
			)
		);
		$prev_user = get_current_user_id();
		$p         = $make( 'P' );
		$a         = $make( 'A', $p );
		$b         = $make( 'B', $p );
		$c         = $make( 'C', $p );
		$q         = $make( 'Q' );
		$d         = $make( 'D', $q );
		$pos       = static fn( int $id ): int => (int) Category::find( $id )->sort_order;
		$die       = static fn() => static function () {
			throw new \RuntimeException( 'ajax done' );
		};
		$run       = static function ( array $post ) use ( $die ): void {
			$_POST    = $post + array( 'nonce' => wp_create_nonce( 'jetonomy_admin' ) );
			$_REQUEST = $_POST;
			add_filter( 'wp_doing_ajax', '__return_true' );
			add_filter( 'wp_die_ajax_handler', $die );
			ob_start();
			try {
				( new \Jetonomy\Admin\Ajax\Categories_Handler() )->ajax_reorder_categories();
			} catch ( \RuntimeException $e ) {
				unset( $e );
			}
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die );
			$_POST    = array();
			$_REQUEST = array();
		};

		try {
			wp_set_current_user( $this->qa_admin );

			$run( array( 'order' => array( $c, $a, $b ), 'parent_id' => $p ) );
			$this->check( 'CR1: sub-categories reorder among their siblings', array( 0, 1, 2 ) === array( $pos( $c ), $pos( $a ), $pos( $b ) ) );

			$run( array( 'order' => array( $d, $q, $b, $a ), 'parent_id' => $p ) );
			$this->check( 'CR2: a batch cannot move ids that are not children of its parent', 0 === $pos( $d ) && 0 === $pos( $q ) && array( 0, 1 ) === array( $pos( $b ), $pos( $a ) ) );

			$before = array( $pos( $a ), $pos( $b ), $pos( $c ) );
			$run( array( 'order' => array( $c, $q, $p ), 'parent_id' => 0, 'paged' => 1, 'per_page' => 20 ) );
			$this->check( 'CR3: a top-level batch leaves sub-categories untouched', $before === array( $pos( $a ), $pos( $b ), $pos( $c ) ) && array( 0, 1 ) === array( $pos( $q ), $pos( $p ) ) );
		} finally {
			wp_set_current_user( $prev_user );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE slug LIKE %s", '%' . $wpdb->esc_like( '-' . $suffix ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Space::bump_tree_generation();
		}
	}

	/**
	 * jt_categories.space_count survives a space being moved or archived.
	 *
	 * Create, purge, move and archive all adjust it, because Recount counts active
	 * spaces only; a missing write-path adjustment shows as `wp jetonomy recount`
	 * repairing the count and the next move breaking it again.
	 *
	 * Asserted as "stored equals actual" after each transition rather than by
	 * expected numbers, so the test stays true whatever the fixture holds.
	 */
	private function test_category_space_count(): void {
		global $wpdb;

		$cats   = \Jetonomy\table( 'categories' );
		$spaces = \Jetonomy\table( 'spaces' );
		$suffix = wp_generate_password( 6, false, false );

		$mk_cat = static function ( string $name ) use ( $wpdb, $cats ) {
			$wpdb->insert(
				$cats,
				array(
					'name'       => $name,
					'slug'       => sanitize_title( $name ),
					'visibility' => 'public',
					'parent_id'  => 0,
					'sort_order' => 0,
					'created_at' => \Jetonomy\now(),
				)
			);
			return (int) $wpdb->insert_id;
		};

		$cat_a = $mk_cat( 'QA Count A ' . $suffix );
		$cat_b = $mk_cat( 'QA Count B ' . $suffix );

		$space_id = (int) Space::create(
			array(
				'category_id' => $cat_a,
				'parent_id'   => 0,
				'author_id'   => $this->qa_admin,
				'type'        => 'forum',
				'title'       => 'QA Count Space ' . $suffix,
				'slug'        => 'qa-count-space-' . $suffix,
				'visibility'  => 'public',
				'status'       => 'active',
			)
		);

		$stored = static fn( int $c ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT space_count FROM {$cats} WHERE id = %d", $c ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$actual = static fn( int $c ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$spaces} WHERE category_id = %d AND status = 'active'", $c ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exact  = static fn(): bool => $stored( $cat_a ) === $actual( $cat_a ) && $stored( $cat_b ) === $actual( $cat_b );
		$detail = static fn(): string => "A {$stored( $cat_a )}/{$actual( $cat_a )}, B {$stored( $cat_b )}/{$actual( $cat_b )}";

		$this->check( 'SC1: creating a space counts it', $exact(), $detail() );

		Space::update( $space_id, array( 'category_id' => $cat_b ) );
		$this->check( 'SC2: moving a space moves the count with it', $exact(), $detail() );

		Space::update( $space_id, array( 'status' => 'archived' ) );
		$this->check( 'SC3: archiving a space decrements its category', $exact(), $detail() );

		Space::update( $space_id, array( 'category_id' => $cat_a, 'status' => 'active' ) );
		$this->check( 'SC4: a move and a restore in one call stay exact', $exact(), $detail() );

		\Jetonomy\Space_Purge::purge( $space_id ); // The creator's membership goes too.
		$wpdb->delete( $cats, array( 'id' => $cat_a ) );
		$wpdb->delete( $cats, array( 'id' => $cat_b ) );
	}

	/**
	 * An importer can recognise its OWN rows, and only its own.
	 *
	 * Importers recognise their own rows by identity, not by slug: a bbPress forum called
	 * "general" matches an owner's own existing "general" space, so slug matching would
	 * adopt it and pour the source forum's topics into it, skipping the visibility
	 * mapping so private content could land in a public space.
	 *
	 * IM4 catches a fallback to slug matching: identity must not be shared with a
	 * row this importer never created.
	 */
	private function test_import_map(): void {
		global $wpdb;

		$table = \Jetonomy\table( 'import_map' );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			// FAIL, not skip. This skipped once and the suite reported all-green
			// on a site where the 2.0.0 migration had never run - so a release
			// blocker (importers silently duplicating everything on a re-run,
			// because they had no identity table) was invisible to the gate that
			// exists to catch it. A skip is for a condition the site legitimately
			// may not meet; a table this plugin version is supposed to have
			// created is not one of those.
			$this->check(
				'IM0: jt_import_map exists (migration ran)',
				false,
				'table missing - Migration_2_0_0 has not run; every importer will duplicate on a re-run'
			);
			return;
		}

		$this->check( 'IM0: jt_import_map exists (migration ran)', true );

		$source = 'qa-' . wp_generate_password( 6, false, false );

		// A REAL row, created here and removed at the end. These assertions used
		// to point at the literal space id 11 and post id 1, which exist on this
		// machine and on plenty of others - and nowhere else. Import_Map::find()
		// correctly self-heals a mapping whose target is gone, so on any site
		// without space 11 the product behaved perfectly and the suite went RED.
		// A gate documented as "zero FAIL lines" that fails for no defect teaches
		// people to ignore red, which is what let the 2.0.0 migration blocker
		// through in the first place.
		$spaces_table = table( 'spaces' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$spaces_table,
			array(
				'category_id' => 0,
				'parent_id'   => 0,
				'author_id'   => $this->qa_admin,
				'type'        => 'forum',
				'title'       => 'QA import-map probe',
				'slug'        => 'qa-import-map-probe-' . wp_generate_password( 6, false, false ),
				'visibility'  => 'public',
				'status'      => 'active',
				'created_at'  => \Jetonomy\now(),
			)
		);
		$probe_space_id = (int) $wpdb->insert_id;

		if ( $probe_space_id <= 0 ) {
			$this->skip( 'IM1: a recorded source row resolves', 'probe space insert failed' );
			$this->skip( 'IM2: an unrecorded source row resolves to nothing', 'precondition not met' );
			$this->skip( 'IM3: a stale mapping self-heals', 'precondition not met' );
			$this->skip( 'IM4: identity is scoped to source and type', 'precondition not met' );
			return;
		}

		Import_Map::record( $source, 'space', 4242, $probe_space_id );
		$this->check( 'IM1: a recorded source row resolves to its Jetonomy row', $probe_space_id === Import_Map::find( $source, 'space', 4242 ) );
		$this->check( 'IM2: an unrecorded source row resolves to nothing', 0 === Import_Map::find( $source, 'space', 9999 ) );

		// IM3: a mapping whose target has been deleted must not make the
		// importer skip that content forever - an owner who deletes an
		// imported space and re-imports should get it back.
		Import_Map::record( $source, 'space', 4343, 99999999 );
		$this->check( 'IM3: a mapping pointing at a deleted row self-heals', 0 === Import_Map::find( $source, 'space', 4343 ) );

		// IM4: identity is per source AND per type. Another importer's row, or
		// the same id under a different type, is not ours. The 'post' mapping
		// deliberately points at a row that does NOT have to exist - what is
		// asserted is that the SPACE lookup is unaffected by it.
		Import_Map::record( $source, 'post', 4242, $probe_space_id );
		$this->check(
			'IM4: identity is scoped to source and object type',
			0 === Import_Map::find( 'qa-other-source', 'space', 4242 )
			&& $probe_space_id === Import_Map::find( $source, 'space', 4242 ),
			'a different source or type must not resolve to our row'
		);

		$wpdb->delete( $spaces_table, array( 'id' => $probe_space_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'source' => $source ) );
	}

	private function test_reorder(): void {
		// RO1: offset is absolute, derived from page and page size.
		$this->check( 'RO1: page 1 offset is 0', 0 === jetonomy_reorder_offset( 1, 20 ) );
		$this->check( 'RO2: page 3 at 20/page starts at 40', 40 === jetonomy_reorder_offset( 3, 20 ) );
		$this->check( 'RO3: page 2 at 50/page starts at 50', 50 === jetonomy_reorder_offset( 2, 50 ) );

		// RO4: a nonsense page size cannot invent a band. Falls back rather than
		// multiplying by an attacker-supplied number.
		$this->check( 'RO4: unsupported per_page falls back', jetonomy_reorder_offset( 2, 999 ) >= 0 );

		// RO5: positions are offset + index, contiguous and in submitted order.
		$written = array();
		jetonomy_apply_manual_order(
			array( 11, 22, 33 ),
			20,
			static function ( int $id, int $pos ) use ( &$written ): void {
				$written[ $id ] = $pos;
			}
		);
		$this->check(
			'RO5: apply_manual_order writes offset+index',
			array( 11 => 20, 22 => 21, 33 => 22 ) === $written,
			wp_json_encode( $written )
		);

		// RO6: THE invariant. A full page of writes must not reach the next band.
		$per_page = 20;
		$ids      = range( 1, $per_page );
		$max      = -1;
		jetonomy_apply_manual_order(
			$ids,
			jetonomy_reorder_offset( 1, $per_page ),
			static function ( int $id, int $pos ) use ( &$max ): void {
				$max = max( $max, $pos );
			}
		);
		$this->check(
			'RO6: a page-1 batch never writes into page 2\'s band',
			$max < jetonomy_reorder_offset( 2, $per_page ),
			"highest position {$max}, page 2 starts at " . jetonomy_reorder_offset( 2, $per_page )
		);
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Helpers
	// ──────────────────────────────────────────────────────────────────────────

	/**
	 * Record a test result and print a pass/fail line to WP-CLI output.
	 *
	 * @param string $label  Human-readable test description.
	 * @param bool   $ok     Whether the assertion passed.
	 * @param string $detail Optional detail appended on failure.
	 */
	/** Hook-fire counter for the delete-contract guards (see check_delete_contract). */
	private int $hook_fires = 0;

	/**
	 * Read the hook-fire counter.
	 *
	 * Read through a method on purpose. The counter is incremented inside a
	 * closure handed to add_action(), which PHPStan cannot follow, so it kept
	 * the property narrowed to its initial 0 and reported the assertions as
	 * comparisons that are always false. Going through a method makes it use
	 * the declared int return type instead - which is accurate - rather than
	 * needing an ignore annotation over a real assertion.
	 */
	private function hook_fire_count(): int {
		return $this->hook_fires;
	}

	/**
	 * Record a check that could NOT run.
	 *
	 * Skips are counted separately and never inflate the pass count: logged as
	 * `check( '... (skipped)', true )` they would be indistinguishable from real
	 * assertions, and a box where fixtures fail to build would report green while
	 * proving nothing.
	 *
	 * @param string $label  What did not run.
	 * @param string $reason Why not.
	 */
	private function skip( string $label, string $reason = '' ): void {
		$msg = "    SKIP  {$label}";
		if ( $reason ) {
			$msg .= " — {$reason}";
		}
		\WP_CLI::log( $msg );
		++$this->skipped;
	}

	private function check( string $label, bool $ok, string $detail = '' ): void {
		if ( $ok ) {
			\WP_CLI::log( "    PASS  {$label}" );
			$this->pass++;
		} else {
			$msg = "    FAIL  {$label}";
			if ( $detail ) {
				$msg .= " — {$detail}";
			}
			\WP_CLI::warning( $msg );
			$this->fail++;
		}
	}

	/**
	 * The 2.0.0 counter backfill repairs a bounded slice, and no more than it.
	 *
	 * BF1 is the guard that matters. The range is half-open - [from, until) - so the
	 * first slice starts AT the cursor: an exclusive lower bound skips key 0 when the
	 * cursor starts at 0, leaving a user_profiles row at user_id 0 carrying its drift
	 * forever. BF1 fails on that bound.
	 *
	 * BF2 is the other half of the same contract: a slice must not reach past
	 * its own span, or the cursor stops meaning anything and a resumed job
	 * would silently skip whatever the dead batch had not yet committed.
	 */
	/**
	 * DS1-DS4 (10478659544): the demo seeder never adopts a real user whose
	 * login matches a demo name, and cleanup deletes only users it created.
	 * Runs in a transaction that is rolled back, so a site's own demo seed and
	 * members are left as they were.
	 */
	private function test_demo_users(): void {
		global $wpdb;
		\WP_CLI::log( '  Demo users' );
		$seeder = \Jetonomy\Admin\Ajax\Demo_Seeder::class;
		$def    = \Jetonomy\Admin\Ajax\Demo_Content::users()[0];
		$create = new \ReflectionMethod( $seeder, 'create_users' );
		$delete = new \ReflectionMethod( $seeder, 'delete_demo_users' );

		$real  = 0;
		$post  = 0;
		$users = array();
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			// A real member holding the first demo login, with their own email and bio.
			$real = (int) username_exists( $def['login'] );
			if ( $real ) {
				$wpdb->update( $wpdb->users, array( 'user_email' => 'qa-real-' . $real . '@example.test' ), array( 'ID' => $real ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				delete_user_meta( $real, 'jetonomy_demo_user' );
				clean_user_cache( $real );
			} else {
				$real = (int) wp_insert_user( array( 'user_login' => $def['login'], 'user_pass' => wp_generate_password(), 'user_email' => 'qa-real-' . wp_generate_password( 6, false ) . '@example.test', 'role' => 'editor' ) );
			}
			update_user_meta( $real, 'description', 'QA real bio' );
			$post = (int) wp_insert_post( array( 'post_title' => 'QA real post', 'post_status' => 'publish', 'post_author' => $real ) );

			$users = $create->invoke( null, current_time( 'mysql', true ) );
			$demo  = (int) ( $users[ $def['login'] ] ?? 0 );
			$this->check( 'DS1: a login clash creates a separate demo user and leaves the real bio alone', $demo && $demo !== $real && 'QA real bio' === get_user_meta( $real, 'description', true ), "demo=$demo real=$real" );
			$this->check( 'DS2: the demo user carries the seeder marker', (bool) get_user_meta( $demo, 'jetonomy_demo_user', true ) );

			// A manifest that lists the real member (as a 2.0.6 seed wrote it).
			$delete->invoke( null, array( $real, $demo ) );
			clean_user_cache( $real );
			clean_user_cache( $demo );
			$this->check( 'DS3: cleanup keeps the real member and their post, deletes the demo user', get_userdata( $real ) && get_post( $post ) && ! get_userdata( $demo ) );

			// A demo user from a seed made before the marker is still cleaned by its demo email.
			$old = (int) ( $users[ \Jetonomy\Admin\Ajax\Demo_Content::users()[1]['login'] ] ?? 0 );
			delete_user_meta( $old, 'jetonomy_demo_user' );
			$delete->invoke( null, array( $old ) );
			clean_user_cache( $old );
			$this->check( 'DS4: a demo user without the marker is cleaned by its demo email', $old && ! get_userdata( $old ) );
		} finally {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Drop only what the rolled-back writes cached, not the whole site cache.
			foreach ( array_unique( array_merge( array( $real ), array_map( 'intval', array_values( $users ) ) ) ) as $uid ) {
				if ( $uid ) {
					clean_user_cache( $uid );
				}
			}
			if ( $post ) {
				clean_post_cache( $post );
			}
			\Jetonomy\Cache::flush();
		}
	}

	private function test_recount_backfill(): void {
		global $wpdb;

		$posts_tbl   = \Jetonomy\table( 'posts' );
		$replies_tbl = \Jetonomy\table( 'replies' );
		$suffix    = wp_generate_password( 6, false, false );

		$mk_post = function ( string $title ) use ( $wpdb, $posts_tbl ) {
			$wpdb->insert(
				$posts_tbl,
				array(
					'space_id'     => 1,
					'author_id'    => $this->qa_admin,
					'type'         => 'forum',
					'title'        => $title,
					'slug'         => sanitize_title( $title ),
					'content'      => 'qa',
					'status'       => 'publish',
					'reply_count'  => 0,
					'published_at' => \Jetonomy\now(),
					'created_at'   => \Jetonomy\now(),
				)
			);
			return (int) $wpdb->insert_id;
		};

		$low  = $mk_post( 'QA Backfill Low ' . $suffix );
		$high = $mk_post( 'QA Backfill High ' . $suffix );

		// One published reply each, so the truthful count is 1 apiece.
		foreach ( array( $low, $high ) as $pid ) {
			$wpdb->insert(
				$replies_tbl,
				array(
					'post_id'    => $pid,
					'author_id'  => $this->qa_admin,
					'content'    => 'qa',
					'status'     => 'publish',
					'created_at' => \Jetonomy\now(),
				)
			);
		}

		// Drift both, the way an upgrading site carries it.
		$wpdb->query( $wpdb->prepare( "UPDATE {$posts_tbl} SET reply_count = 9 WHERE id IN (%d, %d)", $low, $high ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$stored = static fn( int $id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT reply_count FROM {$posts_tbl} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A slice that starts exactly at $low must include $low.
		\Jetonomy\Recount::run( 'posts', $low, $low + 1 );

		$this->check(
			'BF1: a slice includes the key it starts at',
			1 === $stored( $low ),
			"post {$low} reply_count " . $stored( $low ) . ', expected 1'
		);

		$this->check(
			'BF2: a slice does not reach past its span',
			9 === $stored( $high ),
			"post {$high} reply_count " . $stored( $high ) . ', expected 9 (untouched)'
		);

		// A site that already has a record must not be rewound by a second
		// upgrade pass - that is what makes a re-run a no-op.
		$saved = get_option( 'jetonomy_recount_backfill', null );
		update_option( 'jetonomy_recount_backfill', array( 'stage' => 'users', 'cursor' => 7, 'done' => false ), false );
		\Jetonomy\Recount_Backfill::mark_pending();
		$after = (array) get_option( 'jetonomy_recount_backfill' );

		$this->check(
			'BF3: marking pending twice does not rewind progress',
			'users' === ( $after['stage'] ?? '' ) && 7 === (int) ( $after['cursor'] ?? 0 ),
			'stage ' . ( $after['stage'] ?? '?' ) . ', cursor ' . ( $after['cursor'] ?? '?' )
		);

		if ( null === $saved ) {
			delete_option( 'jetonomy_recount_backfill' );
		} else {
			update_option( 'jetonomy_recount_backfill', $saved, false );
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$replies_tbl} WHERE post_id IN (%d, %d)", $low, $high ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$posts_tbl} WHERE id IN (%d, %d)", $low, $high ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

}
