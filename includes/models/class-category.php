<?php
/**
 * Category model.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Models;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Cache;
use function Jetonomy\now;

class Category extends Model {

	protected static function table_name(): string {
		return 'categories';
	}

	/**
	 * Create a new category.
	 *
	 * @param array $data Column data. created_at and sort_order are set automatically if absent.
	 * @return int Inserted row ID.
	 */
	public static function create( array $data ): int {
		$data = array_merge(
			array(
				'sort_order' => 0,
				'created_at' => now(),
			),
			$data
		);

		// Interactive callers reject a bad parent with parent_error() first;
		// this keeps machine writers (importers, seeders) inside the two-level
		// rule instead of failing a long import over one deep forum.
		if ( ! empty( $data['parent_id'] ) ) {
			$data['parent_id'] = self::top_level_ancestor( (int) $data['parent_id'] );
		}

		// Every writer (wp-admin, REST, setup wizard, seeder, importers) gets a
		// free slug here: a second "General" under another parent would otherwise fail on
		// the UNIQUE key. Same rule as wp_insert_term(): suffix, never refuse.
		$data['slug'] = self::unique_slug( (string) ( $data['slug'] ?? '' ) ?: (string) ( $data['name'] ?? '' ) );
		$data         = self::normalize_color( $data, (int) ( $data['parent_id'] ?? 0 ) );
		$data         = self::normalize_cover( $data );

		$id = static::insert( $data );
		Space::bump_tree_generation();
		return $id;
	}

	/**
	 * A slug no other category uses: `$base`, then `$base-1`, `$base-2`...
	 *
	 * Checks every row, whatever its visibility. find_by_slug() filters by the
	 * viewer, so it could not see a hidden category's slug and the insert
	 * still hit the UNIQUE key.
	 *
	 * @param string $base       Requested slug or name; sanitized here.
	 * @param int    $exclude_id Row being updated (0 on create).
	 * @return string
	 */
	public static function unique_slug( string $base, int $exclude_id = 0 ): string {
		$base = sanitize_title( $base );
		if ( '' === $base ) {
			$base = 'category';
		}

		$slug = $base;
		$n    = 1;
		while ( self::slug_taken( $slug, $exclude_id ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}
		return $slug;
	}

	/**
	 * Whether another category already uses `$slug`.
	 *
	 * @param string $slug       Slug.
	 * @param int    $exclude_id Row being updated (0 on create).
	 * @return bool
	 */
	private static function slug_taken( string $slug, int $exclude_id ): bool {
		$table = static::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the model.
		return (bool) static::db()->get_var( static::db()->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id <> %d LIMIT 1", $slug, $exclude_id ) );
	}

	/**
	 * Colour is a top-level accent only (owner decision):
	 * it shows beside the category on the community home and nowhere else, so a
	 * sub-category never stores one. Anything that is not a hex colour is
	 * dropped rather than stored as free text.
	 *
	 * @param array $data      Column data; only touched when it carries `color` or a parent.
	 * @param int   $parent_id Effective parent after this write (0 = top level).
	 * @return array
	 */
	private static function normalize_color( array $data, int $parent_id ): array {
		if ( $parent_id > 0 ) {
			if ( array_key_exists( 'color', $data ) || array_key_exists( 'parent_id', $data ) ) {
				$data['color'] = null;
			}
			return $data;
		}
		if ( array_key_exists( 'color', $data ) ) {
			$data['color'] = sanitize_hex_color( (string) $data['color'] ) ?: null;
		}
		return $data;
	}

	/**
	 * A cover is an http(s) URL or nothing: an empty or unusable value is stored as NULL. Callers that answer a person
	 * (REST, wp-admin) refuse a bad URL with http_url() first; this keeps machine writers inside the same rule.
	 *
	 * @since 2.2.2
	 *
	 * @param array $data Column data; only touched when it carries `cover_image`.
	 * @return array
	 */
	private static function normalize_cover( array $data ): array {
		if ( array_key_exists( 'cover_image', $data ) ) {
			$data['cover_image'] = \Jetonomy\http_url( (string) $data['cover_image'] ) ?: null;
		}
		return $data;
	}

	/**
	 * Categories whose cover contains a text fragment (e.g. an upload's file path), so the media cleanup keeps it.
	 *
	 * @since 2.2.2
	 *
	 * @param string $fragment Literal text, LIKE-escaped here.
	 * @return int
	 */
	public static function count_images_containing( string $fragment ): int {
		$like = '%' . static::db()->esc_like( $fragment ) . '%';
		return (int) static::db()->get_var(
			static::db()->prepare( 'SELECT COUNT(*) FROM ' . static::table() . ' WHERE cover_image LIKE %s OR icon LIKE %s', $like, $like )
		);
	}

	/**
	 * Update a category, refusing a parent that breaks the two-level rule.
	 *
	 * @param int   $id   Category id.
	 * @param array $data Column => value pairs.
	 * @return bool|\WP_Error
	 */
	public static function update( int $id, array $data ): bool|\WP_Error {
		if ( array_key_exists( 'parent_id', $data ) ) {
			$error = self::parent_error( $id, (int) $data['parent_id'] );
			if ( $error ) {
				return $error;
			}
		}

		if ( array_key_exists( 'slug', $data ) ) {
			$slug = sanitize_title( (string) $data['slug'] );
			if ( '' === $slug ) {
				// Clearing the field means "derive it again", as on create.
				$slug = self::unique_slug( (string) ( $data['name'] ?? static::find( $id )->name ?? '' ), $id );
			} elseif ( self::slug_taken( $slug, $id ) ) {
				// An explicit slug is the owner's choice (it is in shared links),
				// so say why instead of quietly renaming it - wp_update_term() rule.
				return new \WP_Error(
					'jetonomy_slug_taken',
					/* translators: 1: the slug the owner typed, 2: the singular Space or Category label, lowercase. */
					sprintf( __( 'The slug "%1$s" is already used by another %2$s.', 'jetonomy' ), $slug, \Jetonomy\jetonomy_label( 'category', false, true ) ),
					array( 'status' => 409 )
				);
			}
			$data['slug'] = $slug;
		}

		if ( array_key_exists( 'color', $data ) || array_key_exists( 'parent_id', $data ) ) {
			$parent = array_key_exists( 'parent_id', $data ) ? (int) $data['parent_id'] : (int) ( static::find( $id )->parent_id ?? 0 );
			$data   = self::normalize_color( $data, $parent );
		}

		$data    = self::normalize_cover( $data );
		$before  = array_key_exists( 'visibility', $data ) ? (string) ( static::find( $id )->visibility ?? '' ) : null;
		$updated = parent::update( $id, $data );
		// The cached space tree is grouped by category and filtered by its
		// visibility, so a rename, move or visibility change must retire it.
		Space::bump_tree_generation();
		if ( true === $updated && null !== $before && (string) $data['visibility'] !== $before ) {
			/**
			 * Fires when a category's visibility really changed. A hidden category conceals
			 * every space filed under it, though no space row was written.
			 *
			 * @since 2.2.0
			 *
			 * @param int    $id   Category ID.
			 * @param string $from Previous visibility.
			 * @param string $to   New visibility.
			 */
			do_action( 'jetonomy_category_updated', $id, $before, (string) $data['visibility'] );
		}
		return $updated;
	}

	/**
	 * Delete a category only when nothing is filed under it.
	 *
	 * The one guard every caller routes through, so REST cannot delete a parent and
	 * leave its sub-categories pointing at a missing row or its spaces filed under
	 * nothing. Live spaces (anything not archived, locked included) and sub-categories
	 * block the delete; archived spaces are moved to uncategorised so a restore does
	 * not land in a deleted category.
	 *
	 * @param int $id Category id.
	 * @return bool|\WP_Error 409 WP_Error while spaces or sub-categories remain.
	 */
	public static function delete( int $id ): bool|\WP_Error {
		$spaces = \Jetonomy\table( 'spaces' );
		if ( (int) static::db()->get_var( static::db()->prepare( "SELECT COUNT(*) FROM {$spaces} WHERE category_id = %d AND status <> 'archived'", $id ) ) > 0 ) {
			return new \WP_Error( 'jetonomy_category_has_spaces', sprintf( /* translators: 1: the singular Category label, lowercase, 2: the plural Space label, lowercase. */ __( 'Cannot delete this %1$s while it contains %2$s. Move or delete the %2$s first.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ), \Jetonomy\space_label( true, true ) ), array( 'status' => 409 ) );
		}

		if ( static::count( array( 'parent_id' => $id ) ) > 0 ) {
			return new \WP_Error( 'jetonomy_category_has_children', sprintf( /* translators: 1: the singular Category label, lowercase, 2: the plural Category label, lowercase. */ __( 'Cannot delete this %1$s while it has sub-%2$s. Delete them first.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ), \Jetonomy\jetonomy_label( 'category', true, true ) ), array( 'status' => 409 ) );
		}

		$parked = static::db()->get_col(
			static::db()->prepare( "SELECT id FROM {$spaces} WHERE category_id = %d AND status = 'archived'", $id )
		);
		foreach ( $parked as $space_id ) {
			Space::update( (int) $space_id, array( 'category_id' => 0 ) );
		}

		$deleted = parent::delete( $id );
		// Members who followed this category keep no row pointing at nothing.
		static::db()->delete(
			\Jetonomy\table( 'subscriptions' ),
			array(
				'object_type' => 'category',
				'object_id'   => $id,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Subscription::reset_memo();
		Space::bump_tree_generation();
		return $deleted;
	}

	/**
	 * Why `$parent_id` cannot be the parent of category `$id`, or null if it can.
	 *
	 * Categories nest two levels deep: a top-level category and its
	 * sub-categories. A parent must exist, must itself be top-level, and a
	 * category that already has sub-categories cannot become one. Those rules
	 * also rule out self-parenting and cycles.
	 *
	 * @param int $id        Category being written (0 when creating).
	 * @param int $parent_id Proposed parent (0 = top level).
	 * @return \WP_Error|null
	 */
	public static function parent_error( int $id, int $parent_id ): ?\WP_Error {
		if ( $parent_id <= 0 ) {
			return null;
		}

		$message = null;
		$parent  = static::find( $parent_id );
		if ( $parent_id === $id ) {
			$message = sprintf( /* translators: %s: the singular Category label, lowercase. */ __( 'This %s cannot be its own parent.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) );
		} elseif ( ! $parent ) {
			$message = sprintf( /* translators: %s: the singular Category or Space label, lowercase. */ __( 'The parent %s does not exist.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ) );
		} elseif ( (int) $parent->parent_id > 0 ) {
			$message = sprintf( /* translators: 1: the plural Category label, 2: the singular Category label, lowercase. */ __( '%1$s nest two levels deep. Choose a top-level %2$s as the parent.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', true ), \Jetonomy\jetonomy_label( 'category', false, true ) );
		} elseif ( $id > 0 && static::count( array( 'parent_id' => $id ) ) > 0 ) {
			$message = sprintf( /* translators: 1: the singular Category label, lowercase, 2: the plural Category label, lowercase. */ __( 'This %1$s has sub-%2$s, so it cannot become a sub-%1$s itself.', 'jetonomy' ), \Jetonomy\jetonomy_label( 'category', false, true ), \Jetonomy\jetonomy_label( 'category', true, true ) );
		}

		return $message ? new \WP_Error( 'jetonomy_invalid_parent', $message, array( 'status' => 400 ) ) : null;
	}

	/**
	 * The top-level category `$id` sits under: itself when already top-level,
	 * the highest existing ancestor when a parent row is missing, 0 when `$id`
	 * itself is missing or the chain loops.
	 *
	 * Visited-set walk so pre-2.0.1 rows with a cycle cannot loop.
	 *
	 * @param int $id Category id.
	 * @return int
	 */
	public static function top_level_ancestor( int $id ): int {
		$seen = array();
		$last = 0;
		while ( $id > 0 && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			$row         = static::find( $id );
			if ( ! $row ) {
				return $last;
			}
			$last = $id;
			if ( (int) $row->parent_id <= 0 ) {
				return $id;
			}
			$id = (int) $row->parent_id;
		}
		return 0;
	}

	/**
	 * Visibility predicate for category listings.
	 *
	 * `jt_categories.visibility` was written by the admin UI from the start but
	 * read by nothing: no listing, no lookup and no REST response filtered on
	 * it, so a category the owner marked `hidden` was served to anonymous
	 * visitors on the directory AND by `GET /categories`, which additionally
	 * disclosed the `visibility` field itself. The route's `permission_callback`
	 * (`Visibility::rest_check`) could not help — it is a global "is this
	 * community public" gate, not a per-row filter, and says so.
	 *
	 * Deliberately mirrors {@see Space::listing_visibility_sql()}, including its
	 * semantics: `private` stays discoverable by design, `hidden` is the state
	 * that conceals. Categories have no membership table, so there is no
	 * per-member branch — the member case differs from the guest case only in
	 * seeing `private`.
	 *
	 * Owners keep full sight of their own categories: anyone who can manage
	 * them gets `1=1`, so the admin screens are unaffected by this filter.
	 *
	 * @param int|null $user_id Viewer ID (null resolves to the current user, 0 for guests).
	 * @param string   $alias   Categories-table alias without trailing dot.
	 * @return array{0:string,1:array} [ SQL fragment, bind values ].
	 */
	public static function listing_visibility_sql( ?int $user_id = null, string $alias = '' ): array {
		$user_id = $user_id ?? get_current_user_id();
		$col     = '' !== $alias ? $alias . '.' : '';

		if ( $user_id > 0 && ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'jetonomy_manage_categories' ) ) ) {
			$result = array( '1=1', array() );
		} else {
			$allowed = $user_id <= 0 ? "'public'" : "'public','private'";
			// A hidden parent hides its whole branch: a sub-category is visible
			// only when its parent is too. Categories nest two levels deep, so
			// one parent check covers the tree.
			$result = array(
				"{$col}visibility IN ({$allowed}) AND ( {$col}parent_id IS NULL OR {$col}parent_id = 0 OR {$col}parent_id IN ( SELECT jt_vp.id FROM " . \Jetonomy\table( 'categories' ) . " jt_vp WHERE jt_vp.visibility IN ({$allowed}) ) )",
				array(),
			);
		}

		/**
		 * Filter the category-listing visibility SQL predicate.
		 *
		 * @param array{0:string,1:array} $result  [ SQL fragment, bind values ].
		 * @param int                     $user_id Viewer ID (resolved; 0 for guest).
		 * @param string                  $alias   Categories-table alias without trailing dot.
		 */
		return apply_filters( 'jetonomy_category_listing_visibility_sql', $result, $user_id, $alias );
	}

	/**
	 * A top-level category with exactly this name, whatever its visibility, so
	 * an admin writer (the setup wizard) reuses it instead of adding a twin.
	 *
	 * @param string $name Category name.
	 * @return object|null
	 */
	public static function find_top_level_by_name( string $name ): ?object {
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . ' WHERE name = %s AND (parent_id IS NULL OR parent_id = 0) ORDER BY id ASC LIMIT 1',
				$name
			)
		);
		return $row ?: null;
	}

	/**
	 * Category visibility for a reader: listing_visibility_sql() plus "holds at
	 * least one space this viewer can see", directly or in a sub-category.
	 *
	 * A category whose spaces are all hidden from the viewer has nothing to
	 * open, and serving it (page 200, REST 200 with space_count 0, a card on
	 * home) disclosed that the hidden content exists. The space rule is
	 * Space::listing_visibility_sql(), the one the category's own space list
	 * uses, so a listed category always shows at least one card. Managers
	 * (listing predicate 1=1) see every category, empty ones included.
	 *
	 * Kept out of listing_visibility_sql() on purpose: Space's parent-category
	 * clause composes that predicate, and composing this one would recurse.
	 *
	 * @param int|null $user_id Viewer ID (null resolves to the current user, 0 for guests).
	 * @param string   $alias   Categories-table alias without trailing dot ('' = unaliased).
	 * @return array{0:string,1:array} [ SQL fragment, bind values ].
	 */
	public static function viewer_visibility_sql( ?int $user_id = null, string $alias = '' ): array {
		$user_id                    = $user_id ?? get_current_user_id();
		[ $cat_where, $cat_values ] = self::listing_visibility_sql( $user_id, $alias );

		if ( '1=1' === $cat_where ) {
			return array( $cat_where, $cat_values );
		}

		$outer                          = ( '' !== $alias ? $alias : static::table() ) . '.id';
		[ $space_where, $space_values ] = Space::listing_visibility_sql( $user_id, 'jt_vs' );

		$exists = 'EXISTS ( SELECT 1 FROM ' . \Jetonomy\table( 'spaces' ) . " jt_vs WHERE ( jt_vs.category_id = {$outer} OR jt_vs.category_id IN ( SELECT jt_vc.id FROM " . static::table() . " jt_vc WHERE jt_vc.parent_id = {$outer} ) ) AND {$space_where} )";

		return array( "{$cat_where} AND {$exists}", array_merge( $cat_values, $space_values ) );
	}

	/**
	 * Find a category by its slug.
	 *
	 * Visibility-filtered: a `hidden` category is not resolvable by slug for a
	 * viewer who may not see it, so direct-URL access cannot bypass the
	 * listings the same predicate governs.
	 *
	 * Memoised per request: the category route resolves the same slug from
	 * the template, the document title and the SEO paths. The key carries the
	 * tree generation every category write bumps, so a write in the same
	 * request is seen by the next lookup.
	 *
	 * @param string   $slug
	 * @param int|null $user_id Viewer ID (null resolves to the current user).
	 * @return object|null
	 */
	public static function find_by_slug( string $slug, ?int $user_id = null ): ?object {
		static $memo = array();

		$user_id = $user_id ?? get_current_user_id();
		$key     = $slug . '|' . $user_id . '|' . (int) Cache::get( 'cat_tree_gen' );
		if ( array_key_exists( $key, $memo ) ) {
			return $memo[ $key ] ? clone $memo[ $key ] : null;
		}

		[ $vis_where, $vis_values ] = self::viewer_visibility_sql( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where is literal SQL plus %d placeholders from viewer_visibility_sql().
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . " WHERE slug = %s AND {$vis_where}",
				$slug,
				...$vis_values
			)
		);

		$memo[ $key ] = $row ? clone $row : null;
		return $row ?: null;
	}

	/**
	 * Find a category by id, but only if the viewer may see it.
	 *
	 * The id twin of {@see self::find_by_slug()}. Model::find() is the raw
	 * fetch and stays unfiltered because internal callers (breadcrumbs on a
	 * space the viewer already reached, admin screens behind a capability
	 * check) legitimately need the row. Anything answering an untrusted id -
	 * REST, a shortcode attribute - asks this instead. Without it, GET
	 * /categories/{id} answered 200 with a `hidden` category's name to a guest
	 * while the collection beside it correctly withheld the same row.
	 *
	 * @param int      $id      Category id.
	 * @param int|null $user_id Viewer ID (null resolves to the current user).
	 * @return object|null
	 */
	public static function find_visible( int $id, ?int $user_id = null ): ?object {
		if ( $id <= 0 ) {
			return null;
		}

		[ $vis_where, $vis_values ] = self::viewer_visibility_sql( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where is literal SQL plus %d placeholders from viewer_visibility_sql().
		$row = static::db()->get_row(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . " WHERE id = %d AND {$vis_where}",
				$id,
				...$vis_values
			)
		);
		return $row ?: null;
	}

	/**
	 * List all top-level categories (parent_id IS NULL or 0).
	 *
	 * @param int|null $user_id     Viewer ID (null resolves to the current user).
	 * @param bool     $with_spaces Only categories holding a space the viewer can see
	 *                              (false for pickers filing a space into a category).
	 * @return object[]
	 */
	public static function list_top_level( ?int $user_id = null, bool $with_spaces = true ): array {
		[ $vis_where, $vis_values ] = $with_spaces ? self::viewer_visibility_sql( $user_id ) : self::listing_visibility_sql( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where is literal SQL plus %d placeholders from viewer_visibility_sql().
		$sql = 'SELECT * FROM ' . static::table() . " WHERE (parent_id IS NULL OR parent_id = 0) AND {$vis_where} ORDER BY sort_order ASC, name ASC";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return static::db()->get_results(
			empty( $vis_values ) ? $sql : static::db()->prepare( $sql, ...$vis_values )
		) ?: array();
	}

	/**
	 * List child categories for a given parent.
	 *
	 * @param int $parent_id
	 * @return object[]
	 */
	public static function list_children( int $parent_id, ?int $user_id = null ): array {
		[ $vis_where, $vis_values ] = self::viewer_visibility_sql( $user_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vis_where is literal SQL plus %d placeholders from viewer_visibility_sql().
		return static::db()->get_results(
			static::db()->prepare(
				'SELECT * FROM ' . static::table() . " WHERE parent_id = %d AND {$vis_where} ORDER BY sort_order ASC, name ASC",
				$parent_id,
				...$vis_values
			)
		) ?: array();
	}

	/**
	 * Visible sub-categories grouped by parent id, in one query.
	 *
	 * Categories nest two levels deep, so this plus list_top_level() is the
	 * whole tree. Replaces one list_children() query per parent on the
	 * directory, the category page, the navigation block and the admin list.
	 *
	 * @param int|null $user_id    Viewer ID (null resolves to the current user).
	 * @param int[]    $parent_ids Limit to these parents (empty = every parent).
	 * @param bool     $with_spaces See list_top_level().
	 * @return array<int, object[]> Parent id => children ordered like list_children().
	 */
	public static function children_by_parent( ?int $user_id = null, array $parent_ids = array(), bool $with_spaces = true ): array {
		[ $vis_where, $vis_values ] = $with_spaces ? self::viewer_visibility_sql( $user_id ) : self::listing_visibility_sql( $user_id );

		$parent_ids = array_values( array_filter( array_map( 'intval', $parent_ids ) ) );
		$in         = '';
		if ( ! empty( $parent_ids ) ) {
			$in         = ' AND parent_id IN (' . implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) ) . ')';
			$vis_values = array_merge( $parent_ids, $vis_values );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is %d placeholders, $vis_where literal SQL plus %d placeholders from viewer_visibility_sql().
		$sql = 'SELECT * FROM ' . static::table() . " WHERE parent_id > 0{$in} AND {$vis_where} ORDER BY sort_order ASC, name ASC";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = static::db()->get_results( empty( $vis_values ) ? $sql : static::db()->prepare( $sql, ...$vis_values ) ) ?: array();

		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ (int) $row->parent_id ][] = $row;
		}
		return $grouped;
	}

	/**
	 * Every visible category in display order (each parent followed by its
	 * sub-categories), with a `depth` of 0 or 1 for indenting a picker.
	 *
	 * `$keep_id` is always included (appended if the viewer cannot see it), so a
	 * picker for an existing space never drops the category it is already in
	 * and a save cannot silently unfile it.
	 *
	 * @param int|null $user_id Viewer ID (null resolves to the current user).
	 * @param int      $keep_id Category that must stay selectable (0 = none).
	 * @return object[]
	 */
	public static function list_tree( ?int $user_id = null, int $keep_id = 0 ): array {
		$children = self::children_by_parent( $user_id, array(), false );
		$tree     = array();
		foreach ( self::list_top_level( $user_id, false ) as $top ) {
			$top->depth = 0;
			$tree[]     = $top;
			foreach ( $children[ (int) $top->id ] ?? array() as $child ) {
				$child->depth = 1;
				$tree[]       = $child;
			}
		}
		if ( $keep_id > 0 && ! in_array( $keep_id, array_map( 'intval', array_column( $tree, 'id' ) ), true ) ) {
			$kept = static::find( $keep_id );
			if ( $kept ) {
				$kept->depth = 0;
				$tree[]      = $kept;
			}
		}
		return $tree;
	}

	/**
	 * A category's name indented by its list_tree() depth, for a <select>.
	 *
	 * Three non-breaking spaces per level, as wp_dropdown_categories() does.
	 *
	 * @param object $category Row from list_tree().
	 * @return string Unescaped.
	 */
	public static function picker_label( object $category ): string {
		return str_repeat( "\u{00A0}", 3 * (int) ( $category->depth ?? 0 ) ) . $category->name;
	}

	/**
	 * Paginated list of top-level categories for the admin page.
	 *
	 * @param string $search   Optional LIKE filter against name.
	 * @param string $orderby  One of: id, name, slug, sort_order. Falls back to sort_order.
	 * @param string $order    ASC|DESC.
	 * @param int    $per_page Rows per page (capped 1..100).
	 * @param int    $offset   SQL offset.
	 * @return array{rows: object[], total: int}
	 */
	public static function list_paginated( string $search = '', string $orderby = 'sort_order', string $order = 'ASC', int $per_page = 20, int $offset = 0 ): array {
		$allowed  = array( 'id', 'name', 'slug', 'sort_order' );
		$orderby  = in_array( $orderby, $allowed, true ) ? $orderby : 'sort_order';
		$order    = strtoupper( $order ) === 'DESC' ? 'DESC' : 'ASC';
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, $offset );

		[ $vis_where, $vis_values ] = self::listing_visibility_sql();

		// Anyone who can reach this screen can manage categories, so the
		// predicate resolves to 1=1 for them and nothing changes here. It is
		// applied anyway so there is exactly one rule for reading this table
		// rather than one rule plus a remembered exception.
		$where  = "WHERE (parent_id IS NULL OR parent_id = 0) AND {$vis_where}";
		$values = $vis_values;
		if ( '' !== $search ) {
			$where   .= ' AND name LIKE %s';
			$values[] = '%' . static::db()->esc_like( $search ) . '%';
		}

		$table     = static::table();
		$secondary = 'sort_order' === $orderby ? ', name ASC' : '';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count_sql = "SELECT COUNT(*) FROM {$table} {$where}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$total = empty( $values ) ? (int) static::db()->get_var( $count_sql ) : (int) static::db()->get_var( static::db()->prepare( $count_sql, ...$values ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data_sql = "SELECT * FROM {$table} {$where} ORDER BY {$orderby} {$order}{$secondary} LIMIT %d OFFSET %d";
		$args     = array_merge( $values, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = static::db()->get_results( static::db()->prepare( $data_sql, ...$args ) ) ?: array();

		// Hydrate children inline (children share parent's page; usually a small
		// number per parent, no need to paginate those) - one query for the page.
		$children = self::children_by_parent( null, array_column( $rows, 'id' ) );
		foreach ( $rows as $row ) {
			$row->children = $children[ (int) $row->id ] ?? array();
		}

		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * Increment (or decrement) the space_count for a category.
	 *
	 * @param int $id Category ID.
	 * @param int $by Amount to add (use negative value to decrement).
	 */
	public static function increment_space_count( int $id, int $by = 1 ): void {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		static::db()->query(
			static::db()->prepare(
				'UPDATE ' . static::table() . ' SET space_count = GREATEST(space_count + %d, 0) WHERE id = %d',
				$by,
				$id
			)
		);
	}
}
