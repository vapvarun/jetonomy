<?php
/**
 * Public global helpers for templates and integrations.
 *
 * Functions in this file deliberately live in the GLOBAL namespace so theme
 * authors and template overrides can call them without importing namespaces.
 * Namespaced internals belong in includes/functions.php (the Jetonomy\*
 * namespace), not here.
 *
 * @package Jetonomy
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'jetonomy_post_title_or_excerpt' ) ) {
	/**
	 * Return a displayable label for a post — title if present, otherwise a
	 * short excerpt of the body. Feed-space posts (introduced in 1.4.3) are
	 * stored with empty titles by design; every template that renders a
	 * post label runs through this helper so feed posts never display a
	 * blank string or a misleading placeholder.
	 *
	 * The excerpt strips tags, collapses whitespace, and appends an ellipsis
	 * when the body is longer than $len characters. Multi-byte safe.
	 *
	 * @param object $post Post row (must expose ->title and ->content).
	 * @param int    $len  Maximum visible length when falling back to an excerpt.
	 * @return string Plain-text label, never null.
	 */
	function jetonomy_post_title_or_excerpt( $post, int $len = 80 ): string {
		if ( ! is_object( $post ) ) {
			return '';
		}

		$title = isset( $post->title ) ? trim( (string) $post->title ) : '';
		if ( '' !== $title ) {
			return $title;
		}

		$body = isset( $post->content ) ? (string) $post->content : '';
		// Prefer content_plain if a model has already cached one, but tolerate
		// either field being absent on rows materialised by older code paths.
		if ( '' === $body && isset( $post->content_plain ) ) {
			$body = (string) $post->content_plain;
		}

		$plain = trim( wp_strip_all_tags( $body ) );
		if ( '' === $plain ) {
			return '';
		}

		return \Jetonomy\short_title( $plain, $len );
	}
}

if ( ! function_exists( 'jetonomy_admin_empty_state' ) ) {
	/**
	 * Render the canonical admin empty-state primitive.
	 *
	 * Every "no data yet" surface in wp-admin should call this helper instead
	 * of hand-writing <div class="jetonomy-empty-state">…</div> markup so that
	 * spacing, dark mode, RTL, and mobile breakpoints stay in sync as the
	 * design evolves.
	 *
	 * @param array $args {
	 *     Render args for the empty state.
	 *
	 *     @type string $icon     Dashicon slug without the 'dashicons-' prefix. Default 'info-outline'.
	 *     @type string $title    Optional headline. Default empty.
	 *     @type string $body     Supporting copy. Default empty.
	 *     @type array  $actions  Optional CTAs: list of { label, url, primary?, attrs? } arrays.
	 *     @type int    $colspan  When > 0, wraps output in <tr class="jetonomy-empty-row"><td colspan="N">…</td></tr>.
	 *     @type string $variant  'default' | 'success' | 'compact'. Default 'default'.
	 *     @type string $class    Extra CSS classes appended to the wrapper.
	 * }.
	 */
	function jetonomy_admin_empty_state( array $args = array() ): void {
		$args = array_merge(
			array(
				'icon'    => 'info-outline',
				'title'   => '',
				'body'    => '',
				'actions' => array(),
				'colspan' => 0,
				'variant' => 'default',
				'class'   => '',
			),
			$args
		);

		$classes = array( 'jetonomy-empty-state' );
		if ( in_array( $args['variant'], array( 'success', 'compact' ), true ) ) {
			$classes[] = 'jetonomy-empty-state--' . $args['variant'];
		}
		if ( '' !== $args['class'] ) {
			$classes[] = (string) $args['class'];
		}

		$colspan = (int) $args['colspan'];
		if ( $colspan > 0 ) {
			echo '<tr class="jetonomy-empty-row"><td colspan="' . absint( $colspan ) . '">';
		}

		echo '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">';

		if ( '' !== $args['icon'] ) {
			echo '<span class="dashicons dashicons-' . esc_attr( $args['icon'] ) . ' jetonomy-empty-state__icon" aria-hidden="true"></span>';
		}

		if ( '' !== $args['title'] ) {
			echo '<h2 class="jetonomy-empty-state__title">' . esc_html( $args['title'] ) . '</h2>';
		}

		if ( '' !== $args['body'] ) {
			echo '<p class="jetonomy-empty-state__body">' . esc_html( $args['body'] ) . '</p>';
		}

		if ( ! empty( $args['actions'] ) && is_array( $args['actions'] ) ) {
			$rendered = '';
			foreach ( $args['actions'] as $action ) {
				if ( empty( $action['label'] ) || empty( $action['url'] ) ) {
					continue;
				}
				$btn_class = 'button';
				if ( ! empty( $action['primary'] ) ) {
					$btn_class .= ' button-primary';
				}
				$attrs = '';
				if ( ! empty( $action['attrs'] ) && is_array( $action['attrs'] ) ) {
					foreach ( $action['attrs'] as $k => $v ) {
						$attrs .= ' ' . esc_attr( (string) $k ) . '="' . esc_attr( (string) $v ) . '"';
					}
				}
				$rendered .= sprintf(
					'<a href="%1$s" class="%2$s"%3$s>%4$s</a>',
					esc_url( (string) $action['url'] ),
					esc_attr( $btn_class ),
					$attrs,
					esc_html( (string) $action['label'] )
				);
			}
			if ( '' !== $rendered ) {
				echo '<div class="jetonomy-empty-state__actions">' . $rendered . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Internals already escaped per-field above.
			}
		}

		echo '</div>';

		if ( $colspan > 0 ) {
			echo '</td></tr>';
		}
	}
}

if ( ! function_exists( 'jetonomy_space_activity_label' ) ) {
	/**
	 * Human-readable "Active N ago" label for a space, from last_activity_at.
	 *
	 * Visitors decide where to engage by whether a space is alive — lifetime
	 * post/member totals can't tell a dormant space from a thriving one. This
	 * surfaces recency on the space cards (home + category listings).
	 *
	 * @since 1.5.0
	 * @param object $space Space row (expects ->last_activity_at, may be null/empty).
	 * @return string e.g. "Active 2 hours ago", or '' when no activity is recorded.
	 */
	function jetonomy_space_activity_label( $space ): string {
		$ts = isset( $space->last_activity_at ) ? (string) $space->last_activity_at : '';
		if ( '' === $ts || '0000-00-00 00:00:00' === $ts ) {
			return '';
		}
		$span = \Jetonomy\time_span( $ts );
		/* translators: %s: human-readable time difference, e.g. "2 hours". */
		return '' === $span ? '' : sprintf( __( 'Active %s ago', 'jetonomy' ), $span );
	}
}

if ( ! function_exists( 'jetonomy_community_pulse' ) ) {
	/**
	 * Community pulse stats for the home welcome block: members, total posts,
	 * and posts in the last 7 days. Cached in a 1-hour transient so the home
	 * page never runs the COUNT on the posts table per request (the plugin's
	 * extreme-scale rule — a single space can hold 10k+ posts).
	 *
	 * @since 1.5.0
	 * @return array{members:int, posts:int, posts_week:int}
	 */
	function jetonomy_community_pulse(): array {
		$cached = get_transient( 'jetonomy_community_pulse' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// The home shows the pulse to logged-out visitors only, so the topic
		// counts are a guest's: topics in private and hidden spaces are left
		// out (they were counted, 258 shown where a guest can read 244).
		$pulse = array(
			// Total posts: sum the denormalised per-space counter (cheap) rather
			// than COUNT the posts table.
			'posts'      => \Jetonomy\Models\Space::sum_post_counts( 0 ),
			'members'    => \Jetonomy\Models\UserProfile::count_members(),
			'posts_week' => \Jetonomy\Models\Post::count_published_since( gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ), 0 ),
		);

		set_transient( 'jetonomy_community_pulse', $pulse, HOUR_IN_SECONDS );
		return $pulse;
	}
}

if ( ! function_exists( 'jetonomy_after_content_allowed_html' ) ) {
	/**
	 * Shared kses allow-list for the post/reply after-content filter slots
	 * (`jetonomy_after_post_content` / `jetonomy_after_reply_content`).
	 *
	 * Extends the 'post' set with the form inputs + IA directives the polls
	 * widget relies on AND the attachment-card markup (image link, PDF trigger
	 * button, download chip, inline SVG icons). One source of truth so the two
	 * slots (single-post.php and reply-card.php) never drift. Superset of the
	 * former inline allow-list in single-post.php — nothing the poll widget
	 * needed is dropped.
	 *
	 * @return array kses allowed-HTML map.
	 */
	function jetonomy_after_content_allowed_html(): array {
		$tags = wp_kses_allowed_html( 'post' );

		$tags['input']                = array(
			'type'                   => true,
			'name'                   => true,
			'value'                  => true,
			'checked'                => true,
			'disabled'               => true,
			'class'                  => true,
			'id'                     => true,
			'aria-label'             => true,
			'aria-checked'           => true,
			'data-wp-on--click'      => true,
			'data-wp-on--change'     => true,
			'data-wp-bind--checked'  => true,
			'data-wp-bind--disabled' => true,
		);
		$tags['button']               = array(
			'type'              => true,
			'class'             => true,
			'aria-label'        => true,
			'aria-pressed'      => true,
			'title'             => true,
			'data-jt-pdf-url'   => true,
			'data-jt-pdf-name'  => true,
			'data-jt-pdf-pages' => true,
			'data-wp-on--click' => true,
		);
		$tags['a']['download']        = true;
		$tags['a']['rel']             = true;
		$tags['a']['data-jt-pdf-url'] = true;
		$tags['img']['loading']       = true;
		$tags['img']['decoding']      = true;
		$tags['svg']                  = array(
			'viewbox'         => true,
			'width'           => true,
			'height'          => true,
			'fill'            => true,
			'aria-hidden'     => true,
			'class'           => true,
			'xmlns'           => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
		);
		$tags['path']                 = array(
			'd'      => true,
			'fill'   => true,
			'stroke' => true,
		);
		$tags['line']                 = array(
			'x1' => true,
			'y1' => true,
			'x2' => true,
			'y2' => true,
		);
		$tags['polyline']             = array( 'points' => true );
		$tags['rect']                 = array(
			'x'      => true,
			'y'      => true,
			'width'  => true,
			'height' => true,
			'rx'     => true,
		);
		$tags['figure']               = array( 'class' => true );
		$tags['figcaption']           = array( 'class' => true );
		$tags['textarea']             = array(
			'name'        => true,
			'class'       => true,
			'rows'        => true,
			'cols'        => true,
			'placeholder' => true,
		);
		$tags['select']               = array(
			'name'  => true,
			'class' => true,
		);
		$tags['option']               = array(
			'value'    => true,
			'selected' => true,
		);

		// IA directives on structural tags (mirrors the poll widget's needs).
		foreach ( array( 'div', 'span', 'button', 'label', 'a', 'form', 'select', 'option', 'textarea' ) as $t ) {
			if ( isset( $tags[ $t ] ) ) {
				$tags[ $t ]['data-wp-interactive']    = true;
				$tags[ $t ]['data-wp-context']        = true;
				$tags[ $t ]['data-wp-on--click']      = true;
				$tags[ $t ]['data-wp-on--change']     = true;
				$tags[ $t ]['data-wp-on--submit']     = true;
				$tags[ $t ]['data-wp-bind--hidden']   = true;
				$tags[ $t ]['data-wp-bind--disabled'] = true;
				$tags[ $t ]['data-wp-class--active']  = true;
			}
		}
		return $tags;
	}
}

if ( ! defined( 'JETONOMY_MAX_OFFSET' ) ) {
	// Ceiling for any SQL OFFSET built from a request: half of PHP_INT_MAX, so offset + page size still fits an int.
	define( 'JETONOMY_MAX_OFFSET', intdiv( PHP_INT_MAX, 2 ) );
}

if ( ! function_exists( 'jetonomy_page_offset' ) ) {
	/**
	 * SQL OFFSET of a 1-based page, safe for any page number a request sends.
	 *
	 * ( $page - 1 ) * $per_page leaves the int range for a page like
	 * 9223372036854775807 and turns into a float: a typed model argument then
	 * fatals and $wpdb->prepare() writes a negative OFFSET into the SQL. The
	 * result is capped at JETONOMY_MAX_OFFSET instead, which is far past any
	 * real row count (so the page is empty, as it would be anyway) and leaves
	 * room to add a page size without overflowing.
	 *
	 * @param int $page     1-based page number; below 1 reads as 1.
	 * @param int $per_page Rows per page; below 1 reads as 1.
	 * @return int Offset between 0 and JETONOMY_MAX_OFFSET.
	 */
	function jetonomy_page_offset( int $page, int $per_page ): int {
		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );
		if ( $page - 1 > intdiv( JETONOMY_MAX_OFFSET, $per_page ) ) {
			return JETONOMY_MAX_OFFSET;
		}
		return ( $page - 1 ) * $per_page;
	}
}

if ( ! function_exists( 'jetonomy_reorder_offset' ) ) {
	/**
	 * Absolute index of the first row on a paginated admin screen.
	 *
	 * Drag-reorder handlers must persist ABSOLUTE positions. Writing the row's
	 * index within the submitted batch looks right on page 1 and silently
	 * corrupts every later page: the batch index restarts at 0, so page 2 is
	 * renumbered over the top of page 1 and the two collide (reproduced with 28 categories, where a drop-in-place on
	 * page 2 rewrote sort_order 20-27 to 0-7).
	 *
	 * @param int $paged    1-based page number from the request.
	 * @param int $per_page Rows per page from the request.
	 * @return int Offset to add to each batch index.
	 */
	function jetonomy_reorder_offset( int $paged, int $per_page ): int {
		if ( ! in_array( $per_page, array( 20, 50, 100 ), true ) ) {
			$per_page = 20;
		}

		return jetonomy_page_offset( $paged, $per_page );
	}
}

if ( ! function_exists( 'jetonomy_apply_manual_order' ) ) {
	/**
	 * Persist a drag-reorder as absolute positions.
	 *
	 * THE shared reorder primitive. Categories and spaces both sort by a
	 * `sort_order` column and both expose drag handles on paginated screens, so
	 * they share this rather than each hand-rolling the index arithmetic - which
	 * is how the page-relative bug reached production in the first place.
	 *
	 * @param array    $ordered_ids Row ids in their new on-screen order.
	 * @param int      $offset      Absolute index of the first row. {@see jetonomy_reorder_offset()}
	 * @param callable $persist     function( int $id, int $position ): void
	 * @return int Number of rows written.
	 */
	function jetonomy_apply_manual_order( array $ordered_ids, int $offset, callable $persist ): int {
		$written = 0;

		foreach ( array_values( $ordered_ids ) as $index => $row_id ) {
			$row_id = absint( $row_id );
			if ( ! $row_id ) {
				continue;
			}

			$persist( $row_id, $offset + (int) $index );
			++$written;
		}

		return $written;
	}
}

if ( ! function_exists( 'jetonomy_admin_sort_header' ) ) {
	/**
	 * A sortable column header in WP core's list-table markup (core CSS draws
	 * the arrows). The link keeps every other query arg (filters, search) and
	 * goes back to page 1.
	 *
	 * @param string $orderby  Value this column sorts by.
	 * @param string $label    Column label (unescaped).
	 * @param string $current  The current orderby.
	 * @param string $order    The current order, ASC or DESC.
	 * @param string $th_class Classes for the <th>.
	 */
	function jetonomy_admin_sort_header( string $orderby, string $label, string $current, string $order, string $th_class ): void {
		$is_current = $current === $orderby;
		$order      = 'DESC' === strtoupper( $order ) ? 'desc' : 'asc';
		$next       = $is_current && 'asc' === $order ? 'DESC' : 'ASC';
		$url        = add_query_arg(
			array(
				'orderby' => $orderby,
				'order'   => $next,
				'paged'   => false,
			)
		);
		$aria       = $is_current ? ' aria-sort="' . ( 'asc' === $order ? 'ascending' : 'descending' ) . '"' : '';
		printf(
			'<th scope="col" class="%1$s"%2$s><a href="%3$s"><span>%4$s</span><span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span></a></th>',
			esc_attr( $th_class . ( $is_current ? ' sorted ' . $order : ' sortable ' . ( 'asc' === strtolower( $next ) ? 'desc' : 'asc' ) ) ),
			$aria, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal.
			esc_url( $url ),
			esc_html( $label )
		);
	}
}

if ( ! function_exists( 'jetonomy_admin_table' ) ) {
	/**
	 * Render an admin data table that satisfies the responsive contract.
	 *
	 * THE shared list-table primitive for Free and Pro admin screens
	 * Hand-rolled `<table>` markup kept omitting the
	 * core small-screen semantics (`column-primary`, `data-colname`,
	 * `.toggle-row`), so the shared responsive CSS could never activate and
	 * every non-compliant screen clipped or overflowed on mobile/iPad. This
	 * renderer emits WP core's own list-table contract - the same markup
	 * wp-admin's common.js/CSS collapse natively at 782px - so a view that
	 * uses it is responsive by construction. bin/audit-admin-tables.php
	 * fails the release build when a new admin view bypasses it.
	 *
	 * Column widths are CLASSES applied desktop-only (`.jt-col-xs|s|m|l|xl`),
	 * never inline pixel styles - fixed inline widths were the second half
	 * of the mobile breakage.
	 *
	 * @param array $args {
	 *     Table definition.
	 *
	 *     @type array    $columns   Required. key => { label, primary?, width?, class? }.
	 *                               Exactly one column may set primary; defaults
	 *                               to the FIRST column. width: 'xs'|'s'|'m'|'l'|'xl'.
	 *     @type iterable $rows      Row items (arrays or objects).
	 *     @type callable $cell      Required. function( $row, string $key ): void - ECHOES cell content.
	 *     @type callable $row_attrs Optional. function( $row ): array of attr => value for the <tr>.
	 *     @type array    $empty     jetonomy_admin_empty_state() args when $rows is empty
	 *                               (colspan is filled in automatically).
	 *     @type string   $class     Extra classes for the <table>.
	 *     @type string   $table_id  Optional id="" for the <table> (JS hooks).
	 *     @type array    $table_attrs Optional attr => value pairs for the <table>
	 *                               (JS hooks that read off the table node).
	 *     @type string   $tbody_id  Optional id="" for the <tbody> (JS hooks).
	 *     @type bool     $wrap      Wrap in .jt-content-table-wrap. Default true.
	 *     @type array    $sort      Optional { orderby, order }: the current server-side
	 *                               sort. A column with 'sortable' => '<orderby value>'
	 *                               then renders as a core sortable header.
	 * }
	 */
	function jetonomy_admin_table( array $args ): void {
		$columns = isset( $args['columns'] ) && is_array( $args['columns'] ) ? $args['columns'] : array();
		$cell    = $args['cell'] ?? null;
		if ( ! $columns || ! is_callable( $cell ) ) {
			_doing_it_wrong( __FUNCTION__, 'columns and a cell renderer are required.', '1.9.0' );
			return;
		}

		$rows      = $args['rows'] ?? array();
		$row_attrs = isset( $args['row_attrs'] ) && is_callable( $args['row_attrs'] ) ? $args['row_attrs'] : null;
		$wrap      = ! isset( $args['wrap'] ) || (bool) $args['wrap'];

		// Optional full-width row emitted after each data row - the expandable
		// detail pattern (revisions' inline diff). The callback owns the <tr>
		// so it can carry its own id/hidden/class, and is handed the colspan so
		// it cannot drift when a column is added or removed. Without this a
		// view needing a detail row had to keep a hand-rolled <table> and fall
		// out of the responsive contract entirely, which is the drift this
		// helper exists to stop.
		$after_row = isset( $args['after_row'] ) && is_callable( $args['after_row'] ) ? $args['after_row'] : null;

		// Resolve the primary column: exactly one, defaulting to the first.
		$primary = '';
		foreach ( $columns as $key => $col ) {
			if ( ! empty( $col['primary'] ) ) {
				$primary = (string) $key;
				break;
			}
		}
		if ( '' === $primary ) {
			$primary = (string) array_key_first( $columns );
		}

		// CONTAINMENT BY CONSTRUCTION: every table gets a scroll container.
		// wrap=false call sites (tables living inside their own card) get the scroll
		// container too: in the 783-960px squeeze band a bare <table> lets the desktop
		// width classes push the document wide. A width the layout cannot absorb scrolls
		// inside the container instead of widening the page - at ANY viewport, for every
		// current and future call site.
		echo $wrap ? '<div class="jt-content-table-wrap">' : '<div class="jt-table-scroll">';
		$table_id = ! empty( $args['table_id'] ) ? ' id="' . esc_attr( (string) $args['table_id'] ) . '"' : '';
		$tbody_id = ! empty( $args['tbody_id'] ) ? ' id="' . esc_attr( (string) $args['tbody_id'] ) . '"' : '';

		// Extra attributes for the <table> itself, for views whose JS reads a
		// value off the table node (e.g. the invite list's data-space-id).
		// Without this a call site would have to keep a hand-rolled <table>
		// purely to carry one attribute, which is how views drift back out of
		// the responsive contract.
		$table_attrs = '';
		if ( ! empty( $args['table_attrs'] ) && is_array( $args['table_attrs'] ) ) {
			foreach ( $args['table_attrs'] as $attr => $value ) {
				$table_attrs .= ' ' . esc_attr( (string) $attr ) . '="' . esc_attr( (string) $value ) . '"';
			}
		}

		echo '<table' . $table_id . $table_attrs . ' class="wp-list-table widefat fixed striped' . ( ! empty( $args['class'] ) ? ' ' . esc_attr( (string) $args['class'] ) : '' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- id and attrs escaped above.

		echo '<thead><tr>';
		foreach ( $columns as $key => $col ) {
			$th_class = 'manage-column column-' . sanitize_html_class( (string) $key );
			if ( (string) $key === $primary ) {
				$th_class .= ' column-primary';
			}
			if ( ! empty( $col['width'] ) && in_array( $col['width'], array( 'xs', 's', 'm', 'l', 'xl' ), true ) ) {
				$th_class .= ' jt-col-' . $col['width'];
			}
			if ( ! empty( $col['class'] ) ) {
				$th_class .= ' ' . (string) $col['class'];
			}
			if ( ! empty( $col['sortable'] ) && isset( $args['sort'] ) ) {
				jetonomy_admin_sort_header( (string) $col['sortable'], (string) ( $col['label'] ?? '' ), (string) ( $args['sort']['orderby'] ?? '' ), (string) ( $args['sort']['order'] ?? 'ASC' ), $th_class );
				continue;
			}
			echo '<th scope="col" class="' . esc_attr( $th_class ) . '">' . esc_html( (string) ( $col['label'] ?? '' ) ) . '</th>';
		}
		echo '</tr></thead><tbody' . $tbody_id . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- id escaped above.

		$row_count = 0;
		foreach ( $rows as $row ) {
			++$row_count;
			$attrs = '';
			if ( $row_attrs ) {
				foreach ( (array) $row_attrs( $row ) as $a_key => $a_val ) {
					$attrs .= ' ' . esc_attr( (string) $a_key ) . '="' . esc_attr( (string) $a_val ) . '"';
				}
			}
			echo '<tr' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs escaped per pair above.
			foreach ( $columns as $key => $col ) {
				$is_primary = (string) $key === $primary;
				$td_class   = 'column-' . sanitize_html_class( (string) $key ) . ( $is_primary ? ' column-primary' : '' );
				if ( $is_primary ) {
					echo '<td class="' . esc_attr( $td_class ) . '">';
					$cell( $row, (string) $key );
					// Core's small-screen expander: common.js toggles
					// tr.is-expanded, the shared CSS renders the sheet.
					// aria-expanded is ours to manage (core never sets it) -
					// admin-settings.js syncs it on toggle.
					echo '<button type="button" class="toggle-row" aria-expanded="false"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'jetonomy' ) . '</span></button>';
					echo '</td>';
				} else {
					echo '<td class="' . esc_attr( $td_class ) . '" data-colname="' . esc_attr( (string) ( $col['label'] ?? '' ) ) . '">';
					$cell( $row, (string) $key );
					echo '</td>';
				}
			}
			echo '</tr>';

			if ( $after_row ) {
				$after_row( $row, count( $columns ) );
			}
		}

		if ( 0 === $row_count ) {
			$empty            = isset( $args['empty'] ) && is_array( $args['empty'] ) ? $args['empty'] : array( 'title' => __( 'Nothing here yet', 'jetonomy' ) );
			$empty['colspan'] = count( $columns );
			jetonomy_admin_empty_state( $empty );
		}

		echo '</tbody></table>';
		echo '</div>'; // Closes .jt-content-table-wrap or .jt-table-scroll.
	}
}

if ( ! function_exists( 'jetonomy_register_token_style' ) ) {
	/**
	 * Register the shared --jt-* token stylesheet and return its handle.
	 *
	 * THE single registration point for `jetonomy-tokens`. Every stylesheet
	 * Jetonomy ships consumes `--jt-*` custom properties but declares none of
	 * them (jetonomy-tokens.css is the one place they are declared), so any
	 * surface that enqueues one of those stylesheets without this handle in its
	 * dependency array renders with every token unresolved: `var(--jt-bg)`
	 * computes to nothing, the element falls back to transparent, and the
	 * screen looks empty rather than broken.
	 *
	 * That is exactly how the space-delete dialog shipped invisible in wp-admin
	 * in 1.9.3 - the front end declared the dependency,
	 * wp-admin did not, and the two enqueues had drifted apart because each one
	 * open-coded its own wp_register_style() call. Registration is idempotent
	 * (WordPress dedupes by handle), so every caller can call this
	 * unconditionally and no caller has to know whether another already did.
	 *
	 * Call this, then put the returned handle in the `$deps` array:
	 *
	 *     wp_enqueue_style( 'jetonomy', $url, array( jetonomy_register_token_style() ), $ver );
	 *
	 * @since 1.9.3
	 *
	 * @return string The token stylesheet handle, for use in a $deps array.
	 */
	function jetonomy_register_token_style(): string {
		if ( ! wp_style_is( 'jetonomy-tokens', 'registered' ) ) {
			wp_register_style(
				'jetonomy-tokens',
				JETONOMY_URL . 'assets/css/jetonomy-tokens.css',
				array(),
				JETONOMY_VERSION
			);
		}

		return 'jetonomy-tokens';
	}
}

if ( ! function_exists( 'jetonomy_render_space_grid' ) ) {
	/**
	 * Render a grid of space cards: the one renderer for home, category and
	 * search (since 2.1.0 search no longer keeps its own copy).
	 *
	 * With $view_all_url the grid is a preview: the first N cards (6, filter
	 * jetonomy_space_preview_limit) and a "View all X" link to the page that
	 * lists them all, so a category with hundreds of spaces stays one short
	 * section on the community home.
	 *
	 * Each card is an <li>: the title is the only link, stretched over the card
	 * (`.jt-space-card-link::after`), so the whole card stays clickable while
	 * the Follow button beside the title is a real button. Since 2.1.0.
	 *
	 * @param object[] $spaces
	 * @param string   $base         Community base URL (kept for compatibility).
	 * @param string   $view_all_url Optional page listing every space in the group.
	 * @param array    $args {
	 *     Optional. Since 2.1.0.
	 *
	 *     @type callable|null $highlight     Turns raw text into escaped HTML (search marks the terms). Default esc_html.
	 *     @type int           $excerpt_words Trim the description to this many words. Default 0 (CSS clamps it to two lines).
	 *     @type int           $heading_level Heading level of each card title, 2 to 6. Default 3.
	 *     @type int           $total         Since 2.2.0. True space count when $spaces is a capped preview; drives "View all N".
	 *     @type bool          $cards         Since 2.2.2. The Cards layout: each card carries the space label, and a card
	 *                                        without a cover shows its icon on $accent instead.
	 *     @type string        $accent        Since 2.2.2. Hex colour behind a cover-less card's icon (the category's colour).
	 * }
	 */
	function jetonomy_render_space_grid( array $spaces, string $base, string $view_all_url = '', array $args = array() ): void {
		unset( $base );
		// `total` (2.2.0): the category's true count when $spaces is already the capped preview.
		$total = max( count( $spaces ), (int) ( $args['total'] ?? 0 ) );
		if ( '' !== $view_all_url ) {
			$spaces = array_slice( $spaces, 0, \Jetonomy\Models\Space::preview_limit() );
		}
		if ( empty( $spaces ) ) {
			/* translators: %s: the plural space label, lowercase (e.g. spaces). */
			echo '<p class="jt-cat-empty">' . esc_html( sprintf( __( 'No %s here yet.', 'jetonomy' ), \Jetonomy\space_label( true, true ) ) ) . '</p>';
			return;
		}

		$highlight = isset( $args['highlight'] ) && is_callable( $args['highlight'] ) ? $args['highlight'] : 'esc_html';
		$words     = max( 0, (int) ( $args['excerpt_words'] ?? 0 ) );
		$level     = min( 6, max( 2, (int) ( $args['heading_level'] ?? 3 ) ) );
		$cards     = ! empty( $args['cards'] );
		$accent    = $cards ? (string) sanitize_hex_color( (string) ( $args['accent'] ?? '' ) ) : '';

		// The rendered slice only: one query each for the viewer's role
		// (member marker), their space bans (read check) and their follows.
		$viewer = get_current_user_id();
		$ids    = array_map( static fn( $s ) => (int) $s->id, $spaces );
		\Jetonomy\Models\SpaceMember::warm_viewer_roles( $viewer, $ids );
		\Jetonomy\Models\Post::warm_hidden_counts( $ids, $viewer );
		if ( $viewer ) {
			// The Follow button's read check: rows, bans and access rules in bulk.
			// ponytail: a private space with membership rules still asks its
			// membership adapter once per card (bounded by the slice size).
			\Jetonomy\Models\Space::prime( $ids );
			\Jetonomy\Models\AccessRule::prime_for_spaces( $ids );
			\Jetonomy\Models\Restriction::prime_space_bans( $viewer, $ids );
			\Jetonomy\Models\Subscription::warm_viewer_subscriptions( $viewer, 'space', $ids );
		}

		echo '<ul class="jt-space-grid' . ( $cards ? ' jt-space-grid--cards' : '' ) . '" role="list"' . ( '' !== $accent ? ' style="--jt-card-fallback-bg:' . esc_attr( $accent ) . '"' : '' ) . '>';
		foreach ( $spaces as $space ) {
			$jt_cover  = (string) ( $space->cover_image ?? '' );
			$jt_follow = $viewer && \Jetonomy\Permissions\Permission_Engine::can( $viewer, 'read', (int) $space->id );
			$jt_on     = $jt_follow && \Jetonomy\Models\Subscription::is_subscribed( $viewer, 'space', (int) $space->id );
			$jt_desc   = (string) ( $space->description ?? '' );
			// Each button names its space: a page of identical "Follow" buttons is
			// unusable from a screen reader's button list. The visible word stays in the name.
			/* translators: %s: the name of the space or category being followed. */
			$jt_label_off = sprintf( __( 'Follow %s', 'jetonomy' ), (string) $space->title );
			/* translators: %s: the name of what is followed: a space or category name, or the space label. */
			$jt_label_on = sprintf( __( 'Following %s', 'jetonomy' ), (string) $space->title );
			?>
			<li class="jt-card jt-space-card<?php echo '' !== $jt_cover || $cards ? ' jt-space-card--cover' : ''; ?>">
				<?php if ( '' !== $jt_cover ) : ?>
					<div class="jt-space-card-cover" aria-hidden="true"><img src="<?php echo esc_url( $jt_cover ); ?>" alt="" width="600" height="144" loading="lazy" decoding="async"></div>
				<?php elseif ( $cards ) : ?>
					<div class="jt-space-card-cover jt-card-fallback" aria-hidden="true"><?php jetonomy_render_space_icon( $space->icon ?? '', 28, 'jt-card-fallback-icon', $space->type ?? '' ); ?></div>
				<?php endif; ?>
				<?php if ( $cards ) : ?>
					<span class="jt-card-label"><?php echo esc_html( \Jetonomy\space_label() ); ?></span>
				<?php endif; ?>
				<div class="jt-space-card-head">
					<?php
					// Always route through the icon helper so a stored "message-circle"
					// renders as the Lucide SVG (not as the literal text).
					jetonomy_render_space_icon( $space->icon ?? '', 24, 'jt-space-card-icon', $space->type ?? '' );
					printf( '<h%d class="jt-space-card-title">', (int) $level );
					?>
					<a class="jt-space-card-link" href="<?php echo esc_url( \Jetonomy\route_url( 'space', $space->slug ) ); ?>" dir="auto"><?php echo $highlight( (string) $space->title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html or search's highlighter, which escapes every segment. ?></a>
					<?php printf( '</h%d>', (int) $level ); ?>
					<?php if ( $jt_follow ) : ?>
						<button type="button" class="jt-btn jt-btn-sm jt-follow-space-btn <?php echo esc_attr( $jt_on ? 'jt-btn-fill jt-following' : 'jt-btn-ghost' ); ?>"
							data-wp-interactive="jetonomy"
							data-wp-on--click="actions.followSpace"
							data-space-id="<?php echo absint( $space->id ); ?>"
							data-following="<?php echo esc_attr( $jt_on ? '1' : '0' ); ?>"
							aria-label="<?php echo esc_attr( $jt_on ? $jt_label_on : $jt_label_off ); ?>"
							data-label-off="<?php echo esc_attr( $jt_label_off ); ?>"
							data-label-on="<?php echo esc_attr( $jt_label_on ); ?>"
							title="<?php /* translators: %s: space title. */ echo esc_attr( sprintf( __( 'Get notified about new activity in %s', 'jetonomy' ), $space->title ) ); ?>">
							<?php jetonomy_echo_icon( 'bell', 14 ); ?>
							<span class="jt-follow-label"><?php echo $jt_on ? esc_html__( 'Following', 'jetonomy' ) : esc_html__( 'Follow', 'jetonomy' ); ?></span>
						</button>
					<?php endif; ?>
				</div>
				<div class="jt-space-card-badges">
					<?php jetonomy_render_space_meta_badges( $space ); ?>
				</div>
				<?php if ( '' !== $jt_desc ) : ?>
					<p class="jt-space-card-excerpt" dir="auto"><?php echo $highlight( $words ? wp_trim_words( $jt_desc, $words ) : $jt_desc ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see the title. ?></p>
				<?php endif; ?>
				<div class="jt-space-card-stats">
					<span class="jt-space-card-stat">
						<?php echo wp_kses( sprintf( esc_html( \Jetonomy\count_label_format( \Jetonomy\Models\Space::visible_post_count( $space ), 'topic' ) ), '<strong>' . esc_html( number_format_i18n( \Jetonomy\Models\Space::visible_post_count( $space ) ) ) . '</strong>' ), array( 'strong' => array() ) ); ?>
					</span>
					<span class="jt-space-card-stat">
						<?php echo wp_kses( sprintf( esc_html( \Jetonomy\count_label_format( (int) $space->member_count, 'member' ) ), '<strong>' . esc_html( number_format_i18n( (int) $space->member_count ) ) . '</strong>' ), array( 'strong' => array() ) ); ?>
					</span>
					<?php
					// Recency tells a newcomer the space is alive.
					$jt_activity = jetonomy_space_activity_label( $space );
					if ( '' !== $jt_activity ) :
						?>
						<span class="jt-space-card-stat jt-space-card-activity"><?php echo esc_html( $jt_activity ); ?></span>
					<?php endif; ?>
				</div>
				<?php
				/**
				 * Fires at the end of each space card in the home, category and
				 * search grids.
				 *
				 * Append a custom badge, button, or note. Since 2.1.0 it fires
				 * INSIDE the card's <li>, after the stats and outside any link, so
				 * interactive markup stays valid; give it `position: relative` to
				 * sit above the card's stretched title link. Before 2.1.0 it fired
				 * after the card's <a> wrapper.
				 *
				 * @since 1.5.0
				 *
				 * @param object $space The space being rendered.
				 */
				do_action( 'jetonomy_space_card_after', $space );
				?>
			</li>
			<?php
		}
		echo '</ul>';
		if ( '' !== $view_all_url && $total > count( $spaces ) ) {
			echo '<p class="jt-space-grid-more"><a class="jt-btn jt-btn-sm jt-btn-ghost" href="' . esc_url( $view_all_url ) . '">';
			/* translators: %s: the owner-configured noun (space, topic, reply, member or category), sometimes with a count such as "14 spaces". */
			echo esc_html( sprintf( __( 'View %s', 'jetonomy' ), \Jetonomy\count_label( $total, 'space' ) ) );
			echo '</a></p>';
		}
	}
}

if ( ! function_exists( 'jetonomy_sidebar_widgets' ) ) {
	/**
	 * The community sidebar widgets in display order, as the owner set them on
	 * Settings > Appearance (default: Trending, Top Members, Popular Tags, all on).
	 *
	 * @since 2.1.0
	 *
	 * @return array<int, array{id: string, enabled: bool}>
	 */
	function jetonomy_sidebar_widgets(): array {
		$settings = get_option( 'jetonomy_settings', array() );
		$widgets  = \Jetonomy\Settings::sidebar_widgets( is_array( $settings ) ? ( $settings['sidebar_widgets'] ?? null ) : null );

		/**
		 * Filters the sidebar widget list after the owner's setting is applied.
		 *
		 * The `jetonomy_show_sidebar_{id}` filters can only hide a widget the owner
		 * switched on; use this filter to switch one on that the owner turned off,
		 * or to change the order. Unknown ids are ignored.
		 *
		 * @since 2.1.0
		 *
		 * @param array<int, array{id: string, enabled: bool}> $widgets Widgets in display order.
		 */
		/** @var mixed $filtered A filter may return anything; only known ids survive. */
		$filtered = apply_filters( 'jetonomy_sidebar_widgets', $widgets );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $row ) {
			$id = is_array( $row ) ? (string) ( $row['id'] ?? '' ) : '';
			if ( in_array( $id, \Jetonomy\Settings::SIDEBAR_WIDGETS, true ) && ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'      => $id,
					'enabled' => ! empty( $row['enabled'] ),
				);
			}
		}
		return array_values( $out );
	}
}

