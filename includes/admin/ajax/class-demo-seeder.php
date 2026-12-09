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
 * Demo_Seeder — generates a realistic, multi-user model community.
 *
 * Consumes the curated data arrays in {@see Demo_Content} and builds the
 * 4-category / 20-space "model community" used for documentation screenshots
 * and the media kit: ~20 members, ~220 topics, ~700–900 replies spread over
 * ~90 days of backdated timestamps, with a fixed seed for reproducible builds.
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

	/** Fixed RNG seed — keeps the generated model community reproducible. */
	private const SEED = 20260613;

	/** Number of days the seeded content is backdated across. */
	private const SPREAD_DAYS = 90;

	/** Target topics per space (anchors + templated backfill). */
	private const TOPICS_PER_SPACE = 11;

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
	 * Delete the demo set recorded in `jetonomy_demo_data`. Owner content is
	 * never touched: only ids the seeder recorded are deleted.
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
	 * Seed the full model-community dataset and return a manifest for cleanup.
	 *
	 * @param int $admin_id WP user ID of the site administrator.
	 * @return array Manifest keyed by entity type.
	 */
	public static function seed( int $admin_id ): array {
		// Deterministic output — same seed every run for reproducible builds.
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

		foreach ( $space_meta as $space_id => $meta ) {
			$joiners = $meta['private']
				? array_merge( array( $admin_id ), $insider_subset )
				: $all_ids;

			foreach ( $joiners as $i => $uid ) {
				$role   = ( 0 === $i ) ? 'admin' : 'member';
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
		$tag_id_pool = array_values( $tag_ids );

		$anchors          = Demo_Content::anchor_topics();
		$accepted_bodies  = Demo_Content::accepted_answers();
		$reply_pool       = Demo_Content::reply_pool();
		$accepted_cursor  = 0;
		$idea_status_ring = array( 'planned', 'in_progress', 'completed' );
		$idea_status_idx  = 0;

		// Track post ids that should receive long-tail votes / flags later.
		$votable_posts   = array();
		$votable_replies = array();

		foreach ( $space_meta as $space_id => $meta ) {
			$type        = $meta['type'];
			$slug        = $meta['slug'];
			$title       = $meta['title'];
			$post_type   = self::post_type_for( $type );
			$space_posts = self::build_space_topics( $slug, $title, $type, $anchors );

			$topic_index = 0;
			foreach ( $space_posts as $topic ) {
				++$topic_index;
				$author_id  = $by_login[ $topic['author'] ] ?? self::pick( $member_ids );
				$created_at = self::backdate( $now );

				// The title is stored exactly as curated — clean, with no numeric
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

				// Attach 1–3 relevant tags to most topics (deterministic 5-in-6
				// keyed on the topic index so a handful stay untagged — a real
				// community is never 100% tagged). Tag::attach_to_post() inserts
				// the jt_post_tags link (INSERT IGNORE) and bumps post_count.
				if ( ! empty( $tag_id_pool ) && 0 !== $topic_index % 6 ) {
					$how_many = wp_rand( 1, 3 );
					$chosen   = self::sample( $tag_id_pool, $how_many );
					foreach ( $chosen as $tid ) {
						Tag::attach_to_post( (int) $post_id, (int) $tid );
						$demo['post_tags'][] = array(
							'post_id' => (int) $post_id,
							'tag_id'  => (int) $tid,
						);
					}
				}

				// Roadmap statuses on idea spaces — spread across the kanban.
				if ( 'idea' === $post_type && 0 === $topic_index % 2 ) {
					$status = $idea_status_ring[ $idea_status_idx % count( $idea_status_ring ) ];
					++$idea_status_idx;
					Post::set_idea_status( (int) $post_id, $status );
				}

				// One "hero thread" per space (the first topic) gets 20–40
				// replies for the single-topic screenshot; the rest get 1–6.
				$is_hero     = ( 1 === $topic_index );
				$reply_count = $is_hero ? wp_rand( 20, 40 ) : wp_rand( 1, 6 );

				// Feed-type status posts stay short — no reply storms.
				if ( 'status' === $post_type ) {
					$reply_count = $is_hero ? wp_rand( 4, 8 ) : wp_rand( 0, 3 );
				}

				$thread_reply_ids = self::seed_replies(
					(int) $post_id,
					$created_at,
					$reply_count,
					$member_ids,
					$reply_pool,
					$now
				);
				foreach ( $thread_reply_ids as $rid ) {
					$demo['replies'][] = $rid;
				}

				// Q&A: ~40% of questions get an accepted answer. Deterministic
				// 2-in-5 selection keyed on the topic index so the ratio is
				// stable across reproducible builds.
				$accepted_bodies_count = count( $accepted_bodies );
				if ( 'question' === $post_type && ! empty( $thread_reply_ids ) && $topic_index % 5 < 2 ) {
					$body = $accepted_bodies[ $accepted_cursor % $accepted_bodies_count ];
					++$accepted_cursor;
					$answer_author = self::pick( $member_ids );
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

		// ── Pending flags for the moderation queue (~4–6) ─────────────────────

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
		 * @param array  $demo       Manifest built so far (posts and replies are in it).
		 * @param string $now        Current UTC datetime.
		 */
		$demo = array_merge( $demo, (array) apply_filters( 'jetonomy_demo_seed_extra', array(), $admin_id, $u, $demo, $now ) );
		self::checkpoint( $demo );

		// ── Recount ────────────────────────────────────────────────────────────
		// Rebuild every denormalized counter from the canonical tables so the
		// seeded site never ships drifted stats. The
		// content above goes through the models, but votes/backdating touch rows
		// directly, and a bulk seed is exactly the "explicit recount after bulk"
		// path the Recount service exists for.
		\Jetonomy\Recount::run( 'all' );

		return $demo;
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
	 * Build the topic list for one space: curated anchors first, then
	 * templated backfill up to TOPICS_PER_SPACE.
	 *
	 * @param string $slug    Space slug (anchor key).
	 * @param string $title   Space title (template subject).
	 * @param string $type    Space type (pool selector).
	 * @param array  $anchors All anchor topics keyed by slug.
	 * @return array<int, array{author:string,title:string,content:string}>
	 */
	private static function build_space_topics( string $slug, string $title, string $type, array $anchors ): array {
		$topics     = $anchors[ $slug ] ?? array();
		$pool       = Demo_Content::topic_pool( $type );
		$pool_count = count( $pool );
		$pool_i     = 0;

		// Lowercase the subject for natural-reading templated titles.
		$subject     = strtolower( $title );
		$topic_total = count( $topics );

		while ( $topic_total < self::TOPICS_PER_SPACE && $pool_count > 0 ) {
			$tpl = $pool[ $pool_i % $pool_count ];
			++$pool_i;
			++$topic_total;
			$topics[] = array(
				'author'  => '', // Generator assigns a random member.
				'title'   => sprintf( $tpl['title'], $subject ),
				'content' => $tpl['content'],
			);
		}

		return $topics;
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
	 * @return array<int, int> Created reply ids.
	 */
	private static function seed_replies( int $post_id, string $post_dt, int $count, array $member_ids, array $reply_pool, string $now ): array {
		$ids       = array();
		$last_seen = array(); // author → true, to avoid back-to-back same author.

		for ( $i = 0; $i < $count; $i++ ) {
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
					'created_at'    => self::after( $post_dt, $now ),
				)
			);
			if ( ! is_wp_error( $rid ) && $rid ) {
				$ids[] = (int) $rid;
			}
		}

		return $ids;
	}

	/**
	 * Create 4–6 pending flags across posts for the moderation queue.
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
	 * TRUNCATE a table by its full name. No-op when the table is absent — some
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
