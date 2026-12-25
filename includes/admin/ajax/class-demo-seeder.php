<?php
/**
 * Demo data seeder.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Models\UserProfile;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Vote;
use Jetonomy\Models\Flag;
use Jetonomy\Models\Tag;
use function Jetonomy\table;

/**
 * Demo_Seeder generates a realistic, multi-user model community.
 *
 * Consumes the curated data arrays in {@see Demo_Content} and builds a general
 * community a site owner can show as their own: about 20 members, a hand-written
 * set of topics per space with replies that answer them, spread over ~90 days of
 * backdated timestamps, with a fixed seed for reproducible builds.
 *
 * Covers: users, categories, spaces, posts, replies, votes, accepted answers,
 * idea roadmap statuses, flags, badges, and Pro data (reactions, polls, DM
 * threads) when Jetonomy Pro is active. Everything created is tracked in the
 * returned manifest so {@see self::cleanup()} can remove it.
 *
 * Usage:
 *   $manifest = Demo_Seeder::seed( get_current_user_id() );
 *   Demo_Seeder::cleanup( get_option( 'jetonomy_demo_data', [] ) );
 *   Demo_Seeder::reset_all(); // dev-only full wipe of all Jetonomy content.
 */
class Demo_Seeder {

	/** Fixed RNG seed: keeps the generated model community reproducible. */
	private const SEED = 20260613;

	/** Number of days the seeded content is backdated across. */
	private const SPREAD_DAYS = 90;

	/** Domain of every demo member's placeholder address (see {@see Demo_Content::users()}). */
	private const DEMO_MAIL_DOMAIN = 'jetonomy.local';

	/** User meta the seeder writes on every demo user it creates; cleanup deletes only those. */
	private const USER_MARKER = 'jetonomy_demo_user';

	// ── Entry point ────────────────────────────────────────────────────────────

	/**
	 * The one way to load demo data, used by the setup wizard, the Dashboard
	 * and POST /admin/demo-data. Re-running replaces
	 * the previous demo set instead of adding a second one.
	 *
	 * @param int $admin_id Site administrator who owns the demo spaces.
	 * @return array Manifest stored in `jetonomy_demo_data`.
	 */
	public static function import( int $admin_id, bool $force = false ): array|\WP_Error {
		$real = self::real_content_count();
		if ( $real > 0 && ! $force ) {
			return new \WP_Error(
				'jetonomy_demo_real_content',
				sprintf(
					/* translators: 1: number of spaces and topics. 2: space label, lowercase (e.g. "space" or "spaces"). 3: topic label, lowercase (e.g. "topic" or "topics"). */
					_n( 'This community already has %1$s %2$s or %3$s of its own. Add the sample content anyway?', 'This community already has %1$s %2$s and %3$s of its own. Add the sample content anyway?', $real, 'jetonomy' ),
					number_format_i18n( $real ),
					\Jetonomy\space_label( 1 !== $real, true ),
					\Jetonomy\jetonomy_label( 'topic', 1 !== $real, true )
				),
				array( 'status' => 409 )
			);
		}
		// One seed runs ~25k queries. Lift the admin memory limit, and stop
		// Query Monitor keeping a backtrace for every one of them, which on its
		// own pushed the request past 256MB.
		wp_raise_memory_limit( 'admin' );
		do_action( 'qm/cease' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Query Monitor's hook.

		self::remove();
		UserProfile::find_or_create( $admin_id );
		$demo = self::seed( $admin_id );
		update_option( 'jetonomy_demo_data', $demo, false );
		return $demo;
	}

	/**
	 * Delete the demo set recorded in `jetonomy_demo_data`: the ids the seeder
	 * recorded, and the demo spaces with everything posted inside them, the
	 * owner's own topics and replies included. Callers ask the owner first when
	 * {@see self::owner_content_in_demo_spaces()} is above 0. The owner's own
	 * spaces and categories outside the demo stay; one filed under a demo
	 * category is kept and becomes uncategorized.
	 *
	 * @return bool False when there was no demo data to remove.
	 */
	public static function remove(): bool {
		$demo = get_option( 'jetonomy_demo_data', array() );
		if ( empty( $demo ) || ! is_array( $demo ) ) {
			return false;
		}
		self::cleanup( $demo );
		delete_option( 'jetonomy_demo_data' );
		return true;
	}

	/**
	 * Spaces and topics that are not part of the demo set: the community's own content.
	 *
	 * @return int
	 */
	public static function real_content_count(): int {
		$demo = (array) get_option( 'jetonomy_demo_data', array() );
		return Space::count_excluding( (array) ( $demo['spaces'] ?? array() ) ) + Post::count_excluding( (array) ( $demo['posts'] ?? array() ) );
	}

	/**
	 * Topics and replies the site's own people posted inside demo spaces. Removing the
	 * demo deletes the spaces with everything in them, so callers ask before that.
	 *
	 * @return int
	 */
	public static function owner_content_in_demo_spaces(): int {
		$demo = (array) get_option( 'jetonomy_demo_data', array() );
		return Post::count_in_spaces_excluding( (array) ( $demo['spaces'] ?? array() ), (array) ( $demo['posts'] ?? array() ), (array) ( $demo['replies'] ?? array() ) );
	}

	/**
	 * The question asked before removal deletes the site's own content with the demo spaces.
	 *
	 * @param int $count Topics and replies from {@see self::owner_content_in_demo_spaces()}.
	 */
	public static function owner_content_warning( int $count ): string {
		return sprintf(
			/* translators: %s: how many of the owner's own posts are inside the sample content. */
			__( 'Your own content (%s) was posted where the sample content lives. Removing the demo data deletes it too. Remove anyway?', 'jetonomy' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * What the current demo set holds, for the Dashboard and REST.
	 *
	 * @return array{active:bool,counts:array<string,int>}
	 */
	public static function summary(): array {
		$demo   = get_option( 'jetonomy_demo_data', array() );
		$counts = array();
		foreach ( array( 'users', 'categories', 'spaces', 'posts', 'replies' ) as $key ) {
			$counts[ $key ] = is_array( $demo ) ? count( (array) ( $demo[ $key ] ?? array() ) ) : 0;
		}
		return array(
			'active' => ! empty( $demo ),
			'counts' => $counts,
		);
	}

	/**
	 * How much a load adds. Replies are left out: their number differs a little each time.
	 *
	 * @return array<string,int>
	 */
	public static function planned(): array {
		$spaces = array_merge( ...array_column( Demo_Content::taxonomy(), 'spaces' ) );
		$topics = Demo_Content::anchor_topics();
		return array(
			'users'      => count( Demo_Content::users() ),
			'categories' => count( Demo_Content::taxonomy() ),
			'spaces'     => count( $spaces ),
			'posts'      => array_sum( array_map( static fn( $space ) => count( $topics[ $space['slug'] ] ?? array() ), $spaces ) ),
		);
	}

	/**
	 * Seed the full model-community dataset and return a manifest for cleanup.
	 *
	 * @param int $admin_id WP user ID of the site administrator.
	 * @return array Manifest keyed by entity type.
	 */
	public static function seed( int $admin_id ): array {
		// Seeding fires the same events real activity does (new accounts, replies, badges), and
		// other plugins email on them. No email leaves this request while it runs: Jetonomy's own
		// notices are not composed, and any other wp_mail() is answered "sent" without sending.
		// Mail queued for later to a demo member is dropped by {@see self::skip_demo_mail()}.
		add_filter( 'jetonomy_send_instant_email', '__return_false', PHP_INT_MAX );
		add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		try {
			return self::seed_content( $admin_id );
		} finally {
			remove_filter( 'jetonomy_send_instant_email', '__return_false', PHP_INT_MAX );
			remove_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		}
	}

	/**
	 * `pre_wp_mail`: never send to demo members. Their addresses are placeholders, and other
	 * plugins queue mail to them (welcome emails, onboarding nudges) for after the seed.
	 *
	 * @since 2.2.2
	 *
	 * @param null|bool           $short_circuit Earlier filter's answer.
	 * @param array<string,mixed> $atts          wp_mail() arguments.
	 * @return null|bool True (handled, not sent) when every recipient is a demo address.
	 */
	public static function skip_demo_mail( $short_circuit, $atts ) {
		$to = $atts['to'] ?? '';
		$to = array_filter( array_map( 'trim', is_array( $to ) ? $to : explode( ',', (string) $to ) ) );
		if ( null !== $short_circuit || ! $to ) {
			return $short_circuit;
		}
		foreach ( $to as $addr ) {
			if ( ! str_ends_with( strtolower( rtrim( $addr, '> ' ) ), '.demo@' . self::DEMO_MAIL_DOMAIN ) ) {
				return $short_circuit;
			}
		}
		return true;
	}

	/**
	 * Build the demo community; {@see self::seed()} wraps it with email muted.
	 *
	 * @param int $admin_id Site administrator who owns the demo spaces.
	 * @return array Manifest of everything created.
	 */
	private static function seed_content( int $admin_id ): array {
		// Deterministic output: same seed every run for reproducible builds.
		// wp_rand() cannot be seeded, so the seeder intentionally uses the
		// Mersenne Twister directly for the structural randomness (reply counts,
		// author distribution). This is demo content, never a security context.
		mt_srand( self::SEED ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand

		$now  = current_time( 'mysql', true );
		$demo = array(
			'users'      => array(),
			'categories' => array(),
			'spaces'     => array(),
			'posts'      => array(),
			'replies'    => array(),
			'flags'      => array(),
			'polls'      => array(),
			'badges'     => array(),
			'threads'    => array(),
			'tags'       => array(),
			'post_tags'  => array(),
		);

		// ── Users ────────────────────────────────────────────────────────────

		$u             = self::create_users( $now );
		$demo['users'] = array_values( $u );
		self::checkpoint( $demo );

		// login → id, with the administrator addressable as 'admin'.
		$by_login          = $u;
		$by_login['admin'] = $admin_id;

		$member_ids = array_values( $u );
		$all_ids    = array_merge( array( $admin_id ), $member_ids );

		// ── Categories + spaces ────────────────────────────────────────────────

		$space_meta = array(); // space_id → [type, slug] for later generation.

		foreach ( Demo_Content::taxonomy() as $cat_def ) {
			$cat_id = Category::create(
				array(
					'name'        => $cat_def['name'],
					'slug'        => $cat_def['slug'],
					'description' => $cat_def['description'],
					'visibility'  => 'public',
				)
			);
			if ( $cat_id <= 0 ) {
				continue;
			}
			$demo['categories'][] = $cat_id;

			foreach ( $cat_def['spaces'] as $space_def ) {
				$space_id = Space::create(
					array(
						'category_id' => $cat_id,
						'author_id'   => $admin_id,
						'type'        => $space_def['type'],
						'title'       => $space_def['title'],
						'slug'        => $space_def['slug'],
						'description' => $space_def['description'],
						'icon'        => $space_def['icon'],
						'visibility'  => $space_def['visibility'],
						'join_policy' => $space_def['join_policy'],
					),
					$admin_id
				);
				if ( is_wp_error( $space_id ) || $space_id <= 0 ) {
					continue;
				}
				$demo['spaces'][]        = $space_id;
				$space_meta[ $space_id ] = array(
					'type'    => $space_def['type'],
					'slug'    => $space_def['slug'],
					'title'   => $space_def['title'],
					'private' => 'private' === $space_def['visibility'],
				);
			}
		}

		// ── Membership ──────────────────────────────────────────────────────────
		// Every member joins every PUBLIC space. The private Insiders space is
		// joined only by the admin + a subset (~6 members) so the access screenshot
		// reads correctly.

		$insider_subset = array_slice( $member_ids, 0, 6 );

		// The demo's community hosts moderate every space, so a space lists them next to the admin.
		$host_ids = array();
		foreach ( Demo_Content::users() as $def ) {
			if ( 'moderator' === ( $def['role'] ?? '' ) && isset( $u[ $def['login'] ] ) ) {
				$host_ids[] = (int) $u[ $def['login'] ];
			}
		}

		foreach ( $space_meta as $space_id => $meta ) {
			$joiners = $meta['private']
				? array_merge( array( $admin_id ), $insider_subset )
				: $all_ids;

			foreach ( $joiners as $i => $uid ) {
				$role   = ( 0 === $i ) ? 'admin' : ( in_array( (int) $uid, $host_ids, true ) ? 'moderator' : 'member' );
				$result = SpaceMember::add( $space_id, $uid, $role );
				if ( is_wp_error( $result ) ) {
					continue;
				}
			}
		}

		self::checkpoint( $demo );

		// ── Posts + replies ──────────────────────────────────────────────────────

		// Create the curated tag vocabulary up front. Tag::find_or_create()
		// reuses an existing row when the slug already exists, so the seeder
		// only tracks ids it can safely remove on cleanup: a tag is recorded
		// in the manifest only when it did not exist before this run.
		$tag_ids = array(); // slug → id, every tag (created or reused) for attaching.
		foreach ( Demo_Content::tags() as $tag_name ) {
			$slug         = sanitize_title( $tag_name );
			$pre_existing = Tag::exists( $slug );
			$tid          = Tag::find_or_create( $tag_name );
			if ( $tid <= 0 ) {
				continue;
			}
			$tag_ids[ $slug ] = $tid;
			if ( ! $pre_existing ) {
				$demo['tags'][] = $tid;
			}
		}
		$space_tags = Demo_Content::space_tags();

		$anchors          = Demo_Content::anchor_topics();
		$reply_pool       = Demo_Content::reply_pool();
		$idea_status_ring = array( 'planned', 'in_progress', 'completed' );
		$idea_status_idx  = 0;

		// Track post ids that should receive long-tail votes / flags later.
		$votable_posts   = array();
		$votable_replies = array();

		foreach ( $space_meta as $space_id => $meta ) {
			$type        = $meta['type'];
			$slug        = $meta['slug'];
			$post_type   = self::post_type_for( $type );
			$space_posts = $anchors[ $slug ] ?? array();

			$topic_index = 0;
			foreach ( $space_posts as $topic ) {
				++$topic_index;
				$author_id  = $by_login[ $topic['author'] ] ?? self::pick( $member_ids );
				$created_at = self::backdate( $now );

				// The title is stored exactly as curated, clean, with no numeric
				// suffix. Slug uniqueness across the seed is guaranteed by a
				// structural suffix on the SLUG only (e.g. "...-s9t1"), which
				// reads as a deliberate slug token rather than a trailing index
				// the way a bare "-9-1" did. Never push the index into the title.
				$clean_title = $topic['title'];
				$unique_slug = sanitize_title( $clean_title ) . '-s' . $space_id . 't' . $topic_index;

				$post_id = Post::create(
					array(
						'space_id'      => $space_id,
						'author_id'     => $author_id,
						'type'          => $post_type,
						'title'         => $clean_title,
						'slug'          => $unique_slug,
						'content'       => $topic['content'],
						'content_plain' => \jetonomy_content_to_plain( $topic['content'] ),
						'status'        => 'publish',
						'created_at'    => $created_at,
					)
				);
				if ( is_wp_error( $post_id ) || ! $post_id ) {
					continue;
				}
				$demo['posts'][] = (int) $post_id;
				if ( ! empty( $topic['poll']['options'] ) ) {
					$demo['poll_topics'][ (int) $post_id ] = array(
						'question'   => (string) $topic['poll']['question'],
						'options'    => array_values( (array) $topic['poll']['options'] ),
						'created_by' => (int) $author_id,
					);
				}

				// Attach 1 or 2 of the space's own tags to most topics (deterministic 5-in-6
				// keyed on the topic index so a handful stay untagged; a real
				// community is never 100% tagged). Tag::attach_to_post() inserts
				// the jt_post_tags link (INSERT IGNORE) and bumps post_count.
				$space_tag_ids = array_values( array_intersect_key( $tag_ids, array_flip( array_map( 'sanitize_title', $space_tags[ $slug ] ?? array() ) ) ) );
				if ( ! empty( $space_tag_ids ) && 0 !== $topic_index % 6 ) {
					$chosen = self::sample( $space_tag_ids, wp_rand( 1, min( 2, count( $space_tag_ids ) ) ) );
					foreach ( $chosen as $tid ) {
						Tag::attach_to_post( (int) $post_id, (int) $tid );
						$demo['post_tags'][] = array(
							'post_id' => (int) $post_id,
							'tag_id'  => (int) $tid,
						);
					}
				}

				// Roadmap statuses on idea spaces, spread across the kanban.
				if ( 'idea' === $post_type && 0 === $topic_index % 2 ) {
					$status = $idea_status_ring[ $idea_status_idx % count( $idea_status_ring ) ];
					++$idea_status_idx;
					Post::set_idea_status( (int) $post_id, $status );
				}

				// The first topic of a space is its long thread: its written replies plus a few
				// short pool lines. Other topics get their written replies, or 1 to 3 pool lines.
				$is_hero     = ( 1 === $topic_index );
				$reply_count = $is_hero ? wp_rand( 8, 12 ) : wp_rand( 1, 3 );

				// Feed-type status posts stay short, no reply storms.
				if ( 'status' === $post_type ) {
					$reply_count = $is_hero ? wp_rand( 4, 8 ) : wp_rand( 0, 3 );
				}

				// The topic's own replies first, in order; the pool only lengthens a thread.
				$own = array();
				foreach ( (array) ( $topic['replies'] ?? array() ) as $r ) {
					$own[] = array(
						'author'  => $by_login[ $r['author'] ?? '' ] ?? 0,
						'content' => (string) ( $r['content'] ?? '' ),
					);
				}
				$thread_reply_ids = self::seed_replies(
					(int) $post_id,
					$created_at,
					max( $reply_count, count( $own ) ),
					$member_ids,
					$reply_pool,
					$now,
					$own
				);
				foreach ( $thread_reply_ids as $rid ) {
					$demo['replies'][] = $rid;
				}

				// Q&A: a question accepts the answer written for it, never a generic one.
				if ( 'question' === $post_type && ! empty( $topic['answer']['content'] ) ) {
					$body          = (string) $topic['answer']['content'];
					$answer_author = $by_login[ $topic['answer']['author'] ?? '' ] ?? self::pick( $member_ids );
					$answer_at     = self::after( $created_at, $now );
					$answer_id     = Reply::create(
						array(
							'post_id'       => (int) $post_id,
							'author_id'     => $answer_author,
							'content'       => $body,
							'content_plain' => \jetonomy_content_to_plain( $body ),
							'status'        => 'publish',
							'created_at'    => $answer_at,
						)
					);
					if ( ! is_wp_error( $answer_id ) && $answer_id ) {
						$demo['replies'][] = (int) $answer_id;
						Reply::mark_accepted( (int) $answer_id );
						Post::accept_reply( (int) $post_id, (int) $answer_id );
						$votable_replies[] = (int) $answer_id;
					}
				}

				// Collect candidates for long-tail votes (popular topics + a
				// random thread reply).
				if ( $is_hero || 0 === $topic_index % 3 ) {
					$votable_posts[] = (int) $post_id;
				}
				if ( ! empty( $thread_reply_ids ) ) {
					$votable_replies[] = (int) $thread_reply_ids[ array_rand( $thread_reply_ids ) ];
				}
			}
			self::checkpoint( $demo );
		}

		// ── Long-tail votes ───────────────────────────────────────────────────

		foreach ( $votable_posts as $pid ) {
			self::batch_vote( 'post', $pid, self::sample( $all_ids, wp_rand( 2, 9 ) ), 1 );
		}
		foreach ( $votable_replies as $rid ) {
			self::batch_vote( 'reply', $rid, self::sample( $member_ids, wp_rand( 1, 6 ) ), 1 );
		}

		// ── Pending flags for the moderation queue (~4 to 6) ─────────────────────

		$demo['flags'] = self::seed_flags( $demo['posts'], $member_ids );

		// ── Extension data (Pro badges, polls, reactions, DM threads) ──────────

		/**
		 * Seed an extension's own demo rows and return the manifest keys they add.
		 *
		 * @since 2.2.0
		 *
		 * @param array  $delta      Manifest delta so far (empty).
		 * @param int    $admin_id   Administrator user id.
		 * @param array  $u          login => id map of the demo members.
		 * @param array  $demo       Manifest built so far (posts and replies are in it). Since 2.2.2 it also
		 *                          carries `poll_topics`: post id => [question, options, created_by] for the
		 *                          topics whose demo content asks for a poll. That key is not stored.
		 * @param string $now        Current UTC datetime.
		 */
		$demo = array_merge( $demo, (array) apply_filters( 'jetonomy_demo_seed_extra', array(), $admin_id, $u, $demo, $now ) );
		unset( $demo['poll_topics'] ); // Input for extensions only; cleanup never needs it.
		self::checkpoint( $demo );

		// ── Recount ────────────────────────────────────────────────────────────
		// Rebuild every denormalized counter from the canonical tables so the
		// seeded site never ships drifted stats. The
		// content above goes through the models, but votes/backdating touch rows
		// directly, and a bulk seed is exactly the "explicit recount after bulk"
		// path the Recount service exists for.
		\Jetonomy\Recount::run( 'all' );

		// A space's "last active" is stamped at seed time by every new topic. Set it to its
		// newest backdated topic or reply instead, so the demo does not read "active seconds ago".
		if ( ! empty( $demo['spaces'] ) ) {
			global $wpdb;
			$spaces_t = table( 'spaces' );
			$posts_t  = table( 'posts' );
			$ids      = array_map( 'intval', $demo['spaces'] );
			$holders  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $holders is only %d placeholders.
			$wpdb->query( $wpdb->prepare( "UPDATE %i s SET s.last_activity_at = COALESCE((SELECT MAX(GREATEST(p.created_at, COALESCE(p.last_reply_at, p.created_at))) FROM %i p WHERE p.space_id = s.id AND p.status = 'publish'), s.last_activity_at), s.updated_at = s.last_activity_at WHERE s.id IN ({$holders})", $spaces_t, $posts_t, ...$ids ) );
			self::date_records( $demo, $now );
			\Jetonomy\Cache::flush();
		}

		return $demo;
	}

	/**
	 * Date what the models stamped with the moment of the load: a member joins before they first
	 * write, and votes, flags and log lines come after that and after the topic or reply they are about.
	 *
	 * @param array  $demo Manifest of the seeded rows.
	 * @param string $now  Current UTC datetime.
	 */
	private static function date_records( array $demo, string $now ): void {
		global $wpdb;
		$list  = static fn( string $key ): string => implode( ',', array_map( 'intval', (array) $demo[ $key ] ) ?: array( 0 ) );
		$start = gmdate( 'Y-m-d H:i:s', strtotime( $now ) - ( self::SPREAD_DAYS + 5 ) * DAY_IN_SECONDS );
		$t     = array();
		foreach ( array( 'posts', 'replies', 'votes', 'flags', 'activity_log', 'user_profiles', 'space_members', 'spaces', 'categories' ) as $name ) {
			$t[ $name ] = table( $name );
		}
		$users  = $list( 'users' );
		$spaces = $list( 'spaces' );
		// A moment after both the topic or reply and the joining of the member who acts.
		$later = static function ( string $who ) use ( $t, $now ): string {
			$from = "GREATEST(o.created_at, COALESCE((SELECT p.created_at FROM {$t['user_profiles']} p WHERE p.user_id = r.{$who}), o.created_at))";
			return "DATE_ADD({$from}, INTERVAL FLOOR(RAND(r.id) * TIMESTAMPDIFF(SECOND, {$from}, '{$now}')) SECOND)";
		};
		$first = "LEAST(pr.created_at, COALESCE((SELECT MIN(created_at) FROM {$t['posts']} WHERE author_id = pr.user_id), pr.created_at), COALESCE((SELECT MIN(created_at) FROM {$t['replies']} WHERE author_id = pr.user_id), pr.created_at))";

		$sql = array(
			"UPDATE {$t['categories']} SET created_at = '{$start}' WHERE id IN ({$list( 'categories' )})",
			"UPDATE {$t['spaces']} SET created_at = '{$start}' WHERE id IN ({$spaces})",
			"UPDATE {$t['user_profiles']} pr SET pr.created_at = {$first} WHERE pr.user_id IN ({$users})",
			"UPDATE {$wpdb->users} u JOIN {$t['user_profiles']} pr ON pr.user_id = u.ID SET u.user_registered = pr.created_at WHERE u.ID IN ({$users})",
			"UPDATE {$t['space_members']} SET joined_at = '{$start}' WHERE space_id IN ({$spaces})",
			"UPDATE {$t['space_members']} m JOIN {$t['user_profiles']} pr ON pr.user_id = m.user_id SET m.joined_at = pr.created_at WHERE m.space_id IN ({$spaces}) AND m.user_id IN ({$users})",
			"UPDATE {$t['activity_log']} r JOIN {$t['space_members']} m ON m.user_id = r.user_id AND m.space_id = r.object_id SET r.created_at = m.joined_at WHERE r.object_type = 'space' AND r.object_id IN ({$spaces})",
		);
		foreach ( array(
			'post'  => 'posts',
			'reply' => 'replies',
		) as $type => $key ) {
			foreach ( array(
				'votes' => 'user_id',
				'flags' => 'reporter_id',
			) as $name => $who ) {
				$sql[] = "UPDATE {$t[ $name ]} r JOIN {$t[ $key ]} o ON o.id = r.object_id SET r.created_at = {$later( $who )} WHERE r.object_type = '{$type}' AND o.id IN ({$list( $key )})";
			}
			// The author's own line is the moment it was written; anybody else's comes later.
			$sql[] = "UPDATE {$t['activity_log']} r JOIN {$t[ $key ]} o ON o.id = r.object_id SET r.created_at = IF(r.user_id = o.author_id, o.created_at, {$later( 'user_id' )}) WHERE r.object_type = '{$type}' AND o.id IN ({$list( $key )})";
		}
		foreach ( $sql as $query ) {
			$wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- integer ids and dates made here, never input.
		}
	}

	// ── Full reset (dev-gated) ───────────────────────────────────────────────

	/**
	 * Truncate ALL Jetonomy content and delete prior demo users.
	 *
	 * Destructive. Guarded so it never runs on production. Used by the
	 * `--model` CLI flag to give the model community a clean slate. Wipes every
	 * content table (categories, spaces, posts, replies, votes, flags, members,
	 * subscriptions, read_status, tags + maps, activity_log, join_requests,
	 * notifications, revisions, bookmarks) plus Pro content tables when present,
	 * then deletes the demo users tracked in the jetonomy_demo_data option.
	 *
	 * @return bool True if the reset ran, false if blocked by environment.
	 */
	public static function reset_all(): bool {
		if ( 'production' === wp_get_environment_type() ) {
			return false;
		}

		global $wpdb;

		// Delete demo users (and their profiles) tracked from a prior seed
		// before we truncate the profile table out from under them.
		$prior = get_option( 'jetonomy_demo_data', array() );
		self::delete_demo_users( array_filter( array_map( 'absint', $prior['users'] ?? array() ) ) );
		delete_option( 'jetonomy_demo_data' );

		// Free content tables.
		$free_tables = array(
			'categories',
			'spaces',
			'posts',
			'replies',
			'votes',
			'flags',
			'space_members',
			'subscriptions',
			'read_status',
			'tags',
			'post_tags',
			'space_tags',
			'space_tag_map',
			'user_interests',
			'activity_log',
			'access_rules',
			'restrictions',
			'join_requests',
			'invite_links',
			'notifications',
			'revisions',
			'bookmarks',
		);
		foreach ( $free_tables as $suffix ) {
			self::truncate( table( $suffix ) );
		}

		/**
		 * Extra tables (full names without the site prefix) to empty on a full reset.
		 *
		 * @since 2.2.0
		 *
		 * @param string[] $tables Table names such as 'jt_ext_things'.
		 */
		foreach ( (array) apply_filters( 'jetonomy_demo_reset_tables', array() ) as $table_suffix ) {
			self::truncate( $wpdb->prefix . $table_suffix );
		}

		return true;
	}

	// ── Cleanup ────────────────────────────────────────────────────────────────

	/**
	 * Delete all entities referenced in $manifest.
	 * Handles old manifests (missing keys) gracefully.
	 *
	 * @param array $manifest The value previously returned by seed().
	 */
	public static function cleanup( array $manifest ): void {
		global $wpdb;

		$user_ids = array_filter( array_map( 'absint', $manifest['users'] ?? array() ) );

		/**
		 * Remove the rows an extension's demo seed created, before the content they hang off is deleted.
		 *
		 * @since 2.2.0
		 *
		 * @param array $manifest What seed() returned (the extension's own keys are in it).
		 */
		do_action( 'jetonomy_demo_cleanup', $manifest );

		// --- Spaces and everything in them ---
		// Space_Purge is the one complete delete: topics, replies, votes, flags,
		// tag links, notifications, subscriptions, bookmarks, read state,
		// activity and Pro relations, plus the host-bell removal signals. Raw deletes
		// would leave notifications and bookmarks pointing at deleted topics.
		$space_ids = array_filter( array_map( 'absint', $manifest['spaces'] ?? array() ) );
		foreach ( $space_ids as $space_id ) {
			\Jetonomy\Space_Purge::purge( $space_id );
		}

		// --- Tag definitions the seeder created ---
		// Tracked ids only; tags that pre-existed the seed are left intact.
		$tags_t  = table( 'tags' );
		$tag_ids = array_filter( array_map( 'absint', $manifest['tags'] ?? array() ) );
		if ( $tag_ids && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tags_t ) ) === $tags_t ) {
			self::delete_in( $tags_t, 'id', $tag_ids );
		}

		// --- Categories ---

		$cat_ids = array_filter( array_map( 'absint', $manifest['categories'] ?? array() ) );
		if ( $cat_ids ) {
			// The owner's own spaces and sub-categories filed under a demo category stay,
			// uncategorized and top level, instead of pointing at a deleted category.
			$cat_ids = array_values( $cat_ids );
			$holders = implode( ',', array_fill( 0, count( $cat_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- $holders is only %d placeholders.
			$kept_spaces = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE category_id IN ({$holders})", table( 'spaces' ), ...$cat_ids ) );
			$kept_cats   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE parent_id IN ({$holders}) AND id NOT IN ({$holders})", table( 'categories' ), ...$cat_ids, ...$cat_ids ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
			foreach ( $kept_spaces as $sid ) {
				Space::update( (int) $sid, array( 'category_id' => 0 ) );
			}
			foreach ( $kept_cats as $cid ) {
				Category::update( (int) $cid, array( 'parent_id' => 0 ) );
			}
		}
		self::delete_in( table( 'categories' ), 'id', $cat_ids );

		// --- Users ---

		self::delete_demo_users( $user_ids );
	}

	/**
	 * Delete the users this seeder created, with their Jetonomy profiles.
	 *
	 * A manifest id is not proof: a 2.0.6 seed adopted any existing user whose
	 * login matched a demo name. Only a user carrying the seeder's marker, or
	 * its demo email (seeds made before the marker), is deleted.
	 *
	 * @param int[] $user_ids Ids from a demo manifest.
	 */
	private static function delete_demo_users( array $user_ids ): void {
		global $wpdb;
		$emails     = array_column( Demo_Content::users(), 'email' );
		$profiles_t = table( 'user_profiles' );
		// wp_delete_user() lives in wp-admin; REST and WP-CLI requests do not load it.
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $user_ids as $uid ) {
			$user = get_userdata( $uid );
			if ( ! $user || ( ! get_user_meta( $uid, self::USER_MARKER, true ) && ! in_array( $user->user_email, $emails, true ) ) ) {
				continue;
			}
			$wpdb->delete( $profiles_t, array( 'user_id' => $uid ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_delete_user( $uid );
		}
	}

	// ── Generation helpers ───────────────────────────────────────────────────

	/**
	 * Map a space type to its post type.
	 */
	private static function post_type_for( string $space_type ): string {
		switch ( $space_type ) {
			case 'qa':
				return 'question';
			case 'ideas':
				return 'idea';
			case 'feed':
				return 'status';
			case 'forum':
			default:
				return 'topic';
		}
	}

	/**
	 * Seed N replies on a post, distributing authorship and backdating each
	 * reply after the parent post's creation.
	 *
	 * @param int    $post_id    Parent post.
	 * @param string $post_dt    Parent created_at.
	 * @param int    $count      How many replies.
	 * @param array  $member_ids Candidate authors.
	 * @param array  $reply_pool Reply snippet pool.
	 * @param string $now        Upper datetime bound.
	 * @param array  $own        The topic's own replies ([author id, content]), posted first and in order.
	 * @return array<int, int> Created reply ids.
	 */
	private static function seed_replies( int $post_id, string $post_dt, int $count, array $member_ids, array $reply_pool, string $now, array $own = array() ): array {
		$ids       = array();
		$last_seen = array(); // author → true, to avoid back-to-back same author.

		// Dates in ascending order, so a reply that answers the one above it is posted after it.
		$dates = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$dates[] = self::after( $post_dt, $now );
		}
		sort( $dates );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $own[ $i ] ) && $own[ $i ]['author'] > 0 && '' !== $own[ $i ]['content'] ) {
				$rid = Reply::create(
					array(
						'post_id'       => $post_id,
						'author_id'     => (int) $own[ $i ]['author'],
						'content'       => $own[ $i ]['content'],
						'content_plain' => \jetonomy_content_to_plain( $own[ $i ]['content'] ),
						'status'        => 'publish',
						'created_at'    => $dates[ $i ],
					)
				);
				if ( ! is_wp_error( $rid ) && $rid ) {
					$ids[] = (int) $rid;
				}
				$last_seen['id'] = (int) $own[ $i ]['author'];
				continue;
			}

			// Pick an author distinct from the immediately previous one.
			$author = self::pick( $member_ids );
			if ( count( $member_ids ) > 1 ) {
				$guard = 0;
				while ( isset( $last_seen['id'] ) && $author === $last_seen['id'] && $guard < 5 ) {
					$author = self::pick( $member_ids );
					++$guard;
				}
			}
			$last_seen['id'] = $author;

			$body = $reply_pool[ array_rand( $reply_pool ) ];
			$rid  = Reply::create(
				array(
					'post_id'       => $post_id,
					'author_id'     => $author,
					'content'       => $body,
					'content_plain' => \jetonomy_content_to_plain( $body ),
					'status'        => 'publish',
					'created_at'    => $dates[ $i ],
				)
			);
			if ( ! is_wp_error( $rid ) && $rid ) {
				$ids[] = (int) $rid;
			}
		}

		return $ids;
	}

	/**
	 * Create 4 to 6 pending flags across posts for the moderation queue.
	 *
	 * @param array $post_ids   All seeded post ids.
	 * @param array $member_ids Candidate reporters.
	 * @return array<int, int> Created flag ids.
	 */
	private static function seed_flags( array $post_ids, array $member_ids ): array {
		if ( empty( $post_ids ) || empty( $member_ids ) ) {
			return array();
		}

		// Reasons map to the jt_flags.reason ENUM:
		// spam | offensive | off_topic | harassment | other.
		$reasons = array(
			array( 'spam', 'This reads like a promotion, not a contribution.' ),
			array( 'off_topic', 'This belongs in the Off-Topic Lounge, not here.' ),
			array( 'spam', 'No link or context for the resource being referenced.' ),
			array( 'offensive', 'The tone here feels dismissive toward newcomers.' ),
			array( 'off_topic', 'Interesting, but unrelated to this space.' ),
			array( 'other', 'Possible duplicate of an earlier topic.' ),
		);

		$targets = self::sample( $post_ids, wp_rand( 4, 6 ) );
		$flags   = array();
		foreach ( $targets as $i => $pid ) {
			$r       = $reasons[ $i % count( $reasons ) ];
			$flag_id = Flag::create(
				array(
					'object_type' => 'post',
					'object_id'   => $pid,
					'reporter_id' => self::pick( $member_ids ),
					'reason'      => $r[0],
					'description' => $r[1],
				)
			);
			if ( $flag_id ) {
				$flags[] = (int) $flag_id;
			}
		}

		return $flags;
	}

	/**
	 * Save what has been seeded so far, so a run that dies part way still
	 * shows Remove demo data and can be cleaned up.
	 *
	 * @param array $demo Manifest built so far.
	 */
	private static function checkpoint( array $demo ): void {
		update_option( 'jetonomy_demo_data', $demo, false );
	}

	/**
	 * Create the demo WordPress users (2 moderators + ~17 members) with
	 * Jetonomy profiles and varied trust levels / reputation / bios.
	 *
	 * @param string $now Current datetime.
	 * @return array<string, int> Map of login → user_id.
	 */
	private static function create_users( string $now ): array {
		global $wpdb;

		$profiles_t = table( 'user_profiles' );
		$users      = array();

		foreach ( Demo_Content::users() as $def ) {
			// Reuse only a user this seeder made (found by its demo email). A
			// real member who happens to be called "alice" is never adopted: the
			// demo user gets a free login instead, so cleanup cannot delete them.
			$uid = email_exists( $def['email'] );
			if ( ! $uid ) {
				$login = $def['login'];
				$n     = 1;
				while ( username_exists( $login ) ) {
					$login = $def['login'] . '-demo' . ( $n > 1 ? $n : '' );
					++$n;
				}
				$uid = wp_insert_user(
					array(
						'user_login'   => $login,
						'user_email'   => $def['email'],
						'display_name' => $def['display'],
						'user_pass'    => wp_generate_password( 24, true, true ),
						'role'         => 'subscriber',
					)
				);
				if ( is_wp_error( $uid ) ) {
					continue;
				}
			}
			update_user_meta( (int) $uid, self::USER_MARKER, 1 );

			UserProfile::find_or_create( (int) $uid );

			// Stagger the join date so the profile / leaderboard reads
			// realistically across the ~90-day window.
			$joined = self::backdate( $now );

			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$profiles_t,
				array(
					'trust_level' => $def['trust_level'],
					'reputation'  => $def['reputation'],
					'avatar_url'  => empty( $def['face'] ) ? '' : JETONOMY_URL . 'assets/images/demo-people/' . $def['face'] . '.webp',
					'created_at'  => $joined,
					'updated_at'  => $now,
				),
				array( 'user_id' => (int) $uid )
			);

			update_user_meta( (int) $uid, 'description', $def['bio'] ); // Bios live in WordPress's Biographical Info.

			$users[ $def['login'] ] = (int) $uid;
		}

		return $users;
	}

	/**
	 * Cast the same vote value for multiple users on one object.
	 *
	 * @param string $type      'post' or 'reply'.
	 * @param int    $object_id Target id.
	 * @param array  $user_ids  Voters.
	 * @param int    $value     Vote value (+1 / -1).
	 */
	private static function batch_vote( string $type, int $object_id, array $user_ids, int $value ): void {
		if ( ! $object_id ) {
			return;
		}
		foreach ( $user_ids as $uid ) {
			if ( $uid ) {
				$result = Vote::cast( $uid, $type, $object_id, $value );
				if ( is_wp_error( $result ) ) {
					continue;
				}
			}
		}
	}

	/**
	 * DELETE FROM $table WHERE $col IN ($ids) [$extra_sql].
	 *
	 * @param string $table     Full table name.
	 * @param string $col       Column to match.
	 * @param array  $ids       Integer ids.
	 * @param string $extra_sql Optional trailing predicate.
	 */
	/** @internal Shared with Jetonomy Pro's demo seeder. */
	public static function delete_in( string $table, string $col, array $ids, string $extra_sql = '' ): void {
		if ( empty( $ids ) ) {
			return;
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$col} IN ({$placeholders}) {$extra_sql}", ...$ids ) );
	}

	/**
	 * TRUNCATE a table by its full name. No-op when the table is absent; some
	 * installs predate (or skip) optional tables, and the dead space-tag tables
	 * were dropped in 1.5.0, so a blind TRUNCATE would only emit log noise.
	 *
	 * @param string $table Full table name (already prefixed).
	 */
	private static function truncate( string $table ): void {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	// ── Small RNG helpers (seeded via mt_srand in seed()) ─────────────────────

	/**
	 * Pick one element at random.
	 *
	 * @param array $items Candidates.
	 * @return mixed One element, or 0 if empty.
	 */
	/** @internal Shared with Jetonomy Pro's demo seeder. */
	public static function pick( array $items ) {
		if ( empty( $items ) ) {
			return 0;
		}
		return $items[ array_rand( $items ) ];
	}

	/**
	 * Take up to $n distinct random elements from $items.
	 *
	 * @param array $items Candidates.
	 * @param int   $n     How many.
	 * @return array Subset (order randomized).
	 */
	/** @internal Shared with Jetonomy Pro's demo seeder. */
	public static function sample( array $items, int $n ): array {
		$items = array_values( $items );
		$count = count( $items );
		if ( 0 === $count ) {
			return array();
		}
		$n    = min( $n, $count );
		$keys = (array) array_rand( $items, $n );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[] = $items[ $k ];
		}
		return $out;
	}

	/**
	 * Return a MySQL datetime backdated 1..SPREAD_DAYS days before $now.
	 *
	 * @param string $now Upper bound (MySQL UTC).
	 * @return string Backdated MySQL datetime.
	 */
	private static function backdate( string $now ): string {
		$ts     = strtotime( $now );
		$offset = wp_rand( DAY_IN_SECONDS, self::SPREAD_DAYS * DAY_IN_SECONDS );
		return gmdate( 'Y-m-d H:i:s', $ts - $offset );
	}

	/**
	 * Return a MySQL datetime randomly between $after and $now.
	 *
	 * @param string $after Lower bound (MySQL UTC).
	 * @param string $now   Upper bound (MySQL UTC).
	 * @return string Datetime between the two bounds.
	 */
	private static function after( string $after, string $now ): string {
		$lo = strtotime( $after );
		$hi = strtotime( $now );
		if ( $hi <= $lo ) {
			return $now;
		}
		return gmdate( 'Y-m-d H:i:s', wp_rand( $lo, $hi ) );
	}
}
