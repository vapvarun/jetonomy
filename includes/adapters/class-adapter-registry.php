<?php
/**
 * Adapter registry.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Adapters;

defined( 'ABSPATH' ) || exit;

class Adapter_Registry {

	private static array $membership = array();
	private static array $search     = array();
	private static array $email      = array();
	private static array $ai         = array();

	/**
	 * Request-scoped cache for membership_level_owners().
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $level_owners = null;

	public static function register_membership( string $id, Membership_Adapter $adapter ): void {
		self::$membership[ $id ] = $adapter;
		self::$level_owners      = null;
	}

	/**
	 * Display names for the membership adapters, keyed by adapter id.
	 *
	 * Deliberately adapter-level, not entity-level: one adapter can expose
	 * several kinds of thing (Learnomy courses AND memberships, LearnDash
	 * courses AND groups), so an entity-specific name here would be wrong for
	 * half the ids it labels. The level's own label carries the specifics.
	 *
	 * @return array<string, string>
	 */
	public static function membership_labels(): array {
		/**
		 * Filter the display names shown for membership adapters.
		 *
		 * Lets a third-party adapter name itself in the access-rules UI.
		 *
		 * @param array<string, string> $labels Adapter id => display name.
		 */
		return apply_filters(
			'jetonomy_membership_adapter_labels',
			array(
				'wp-roles'      => __( 'WP Role', 'jetonomy' ),
				'memberpress'   => __( 'MemberPress', 'jetonomy' ),
				'pmpro'         => __( 'PMPro', 'jetonomy' ),
				'woocommerce'   => __( 'WooCommerce', 'jetonomy' ),
				'rcp'           => __( 'RCP', 'jetonomy' ),
				'learndash'     => __( 'LearnDash', 'jetonomy' ),
				'tutor'         => __( 'Tutor LMS', 'jetonomy' ),
				'lifterlms'     => __( 'LifterLMS', 'jetonomy' ),
				'sensei'        => __( 'Sensei', 'jetonomy' ),
				'masterstudy'   => __( 'MasterStudy', 'jetonomy' ),
				'learnomy'      => __( 'Learnomy', 'jetonomy' ),
				'suremembers'   => __( 'SureMembers', 'jetonomy' ),
				'buddynext-pro' => __( 'BuddyNext Pro Tier', 'jetonomy' ),
				'wpfusion'      => __( 'WP Fusion Tag', 'jetonomy' ),
			)
		);
	}

	/**
	 * Map every level id an active adapter exposes to that adapter's id.
	 *
	 * Asking the adapters which ids they own, instead of a hardcoded prefix table, means a
	 * new adapter (WP Fusion, SureMembers, ...) never renders as a raw `wpfusion_123` /
	 * `suremembers_5` on the Access Rules screen. A registry lookup cannot drift.
	 *
	 * `wp-roles` is skipped: its ids are bare role slugs with no prefix, it is
	 * excluded from the membership picker, and a `membership` rule should never
	 * resolve to a WP role. Adapters that declare `level_prefixes()` are skipped
	 * too: level_owner() resolves them by prefix, so their full catalog (every
	 * product or course) is never listed just to name one rule.
	 *
	 * @return array<string, string> Level id => adapter id.
	 */
	public static function membership_level_owners(): array {
		if ( null !== self::$level_owners ) {
			return self::$level_owners;
		}

		$owners = array();
		foreach ( self::$membership as $adapter_id => $adapter ) {
			if ( 'wp-roles' === $adapter_id || method_exists( $adapter, 'level_prefixes' ) || ! $adapter->is_active() ) {
				continue;
			}
			foreach ( $adapter->get_all_levels() as $level ) {
				$level_id = isset( $level['id'] ) ? (string) $level['id'] : '';
				if ( '' !== $level_id ) {
					$owners[ $level_id ] = $adapter_id;
				}
			}
		}

		self::$level_owners = $owners;

		return $owners;
	}

	/**
	 * Human-readable type + value for a membership rule value.
	 *
	 * Falls back to the raw level id when no active adapter claims it — an
	 * adapter whose plugin has been deactivated still has rules on disk, and
	 * showing the stored value beats showing nothing.
	 *
	 * @param string $level_id Stored `rule_value`, e.g. `wpfusion_102`.
	 * @return array{type: string, value: string, kind: string}
	 */
	public static function describe_membership_level( string $level_id ): array {
		$fallback = array(
			'type'  => __( 'Membership', 'jetonomy' ),
			'value' => $level_id,
			'kind'  => '',
		);

		$owner   = self::level_owner( $level_id );
		$adapter = self::$membership[ $owner['adapter'] ] ?? null;
		if ( ! $adapter ) {
			return $fallback;
		}

		$labels = self::membership_labels();
		$label  = $adapter->get_level_label( $level_id );

		return array(
			'type'  => $labels[ $owner['adapter'] ] ?? ucfirst( $owner['adapter'] ),
			'value' => '' !== $label ? $label : $level_id,
			'kind'  => $owner['kind'],
		);
	}

	/**
	 * The active adapter that owns one level id, and what kind of level it is.
	 *
	 * Adapters that declare `level_prefixes()` (prefix => kind label, optional
	 * like `get_level_url()`) are matched by prefix: no catalog scan, and a
	 * course that was trashed or unpublished still resolves to its adapter.
	 * Adapters without it fall back to the membership_level_owners() scan.
	 *
	 * @param string $level_id Stored `rule_value`, e.g. `ld_group_12`.
	 * @return array{adapter: string, kind: string} Empty strings when no adapter claims it.
	 */
	public static function level_owner( string $level_id ): array {
		foreach ( self::$membership as $adapter_id => $adapter ) {
			/** @var Membership_Adapter $adapter */
			if ( ! method_exists( $adapter, 'level_prefixes' ) || ! $adapter->is_active() ) {
				continue;
			}
			foreach ( (array) $adapter->level_prefixes() as $prefix => $kind ) {
				if ( str_starts_with( $level_id, (string) $prefix ) ) {
					return array(
						'adapter' => $adapter_id,
						'kind'    => (string) $kind,
					);
				}
			}
		}

		return array(
			'adapter' => self::membership_level_owners()[ $level_id ] ?? '',
			'kind'    => '',
		);
	}

	/**
	 * Up to $limit levels of one adapter whose label matches $query.
	 *
	 * Adapters whose catalog is capped for the picker preload (LearnDash,
	 * WooCommerce) declare an optional `search_levels( $query, $limit )` that
	 * queries the database, so level 501 and beyond stay selectable. Others
	 * have their full list preloaded and are filtered in the browser.
	 *
	 * @param string $adapter_id Membership adapter id.
	 * @param string $query      Search text.
	 * @param int    $limit      Max rows.
	 * @return array<int, array{id: string, label: string}>
	 */
	public static function search_levels( string $adapter_id, string $query, int $limit = 20 ): array {
		$adapter = self::$membership[ $adapter_id ] ?? null;
		if ( ! $adapter || ! $adapter->is_active() || '' === $query || ! method_exists( $adapter, 'search_levels' ) ) {
			return array();
		}
		return array_slice( array_values( (array) $adapter->search_levels( $query, $limit ) ), 0, $limit );
	}

	/**
	 * Whether a level is bought (a subscription or plan that can lapse) rather
	 * than joined (a course or group). Adapters opt in with an optional
	 * `level_is_purchase( string $level_id ): bool`; a level with no kind
	 * (a plain plan) counts as bought, any other as joined.
	 *
	 * @param string $level_id Stored rule value.
	 * @return bool
	 */
	public static function membership_level_is_purchase( string $level_id ): bool {
		if ( '' === $level_id ) {
			return true;
		}
		$owner   = self::level_owner( $level_id );
		$adapter = self::$membership[ $owner['adapter'] ] ?? null;
		if ( $adapter && method_exists( $adapter, 'level_is_purchase' ) ) {
			return (bool) $adapter->level_is_purchase( $level_id );
		}
		return '' === $owner['kind'];
	}

	/**
	 * Whether a membership level can still be bought or joined: false for a
	 * trashed, unpublished or deleted course, product or plan. Adapters may
	 * implement an optional `level_available( string $level_id ): bool`; without
	 * it, a level the adapter cannot name (get_level_label() falls back to the
	 * raw id, e.g. a deleted PMPro level "pmpro_999") counts as gone. With no
	 * adapter registered the level counts as available.
	 *
	 * @param string $level_id Stored rule value.
	 * @return bool
	 */
	public static function membership_level_available( string $level_id ): bool {
		$adapter_id = '' !== $level_id ? self::level_owner( $level_id )['adapter'] : '';
		$adapter    = self::$membership[ $adapter_id ] ?? null;
		if ( ! $adapter ) {
			return true;
		}
		return method_exists( $adapter, 'level_available' ) ? (bool) $adapter->level_available( $level_id ) : $adapter->get_level_label( $level_id ) !== $level_id;
	}

	/**
	 * For the site owner: why a level that still exists lets nobody in right now (closed on the provider's side),
	 * or '' when the adapter has nothing to say, in which case an unavailable level is a deleted one. Adapters may
	 * implement an optional `level_closed_note( string $level_id ): string`.
	 *
	 * @param string $level_id Stored rule value.
	 */
	public static function membership_level_closed_note( string $level_id ): string {
		$adapter_id = '' !== $level_id ? self::level_owner( $level_id )['adapter'] : '';
		$adapter    = self::$membership[ $adapter_id ] ?? null;
		return $adapter && method_exists( $adapter, 'level_closed_note' ) ? (string) $adapter->level_closed_note( $level_id ) : '';
	}

	/**
	 * Where a visitor goes to BUY the membership level a space requires.
	 *
	 * Telling somebody "this needs the VIP tier" without a way to get it is
	 * half an answer, so the gate needs a link. There is no purchase URL on
	 * the Membership_Adapter interface and adding a required method would
	 * break all fourteen adapters, so this is opt-in two ways:
	 *
	 *   1. the owning adapter may implement `get_level_url( $level_id )`
	 *      (BuddyNext Pro does, resolving to that tier's plan page);
	 *   2. otherwise `jetonomy_membership_upgrade_url` lets a site point any
	 *      level at whatever page sells it.
	 *
	 * Returns '' when neither answers, and the caller then renders the
	 * requirement without a button rather than a link to nowhere.
	 *
	 * @param string $level_id Stored `rule_value`, e.g. `bnp_tier_3`.
	 * @return string Absolute URL, or '' when nothing can resolve one.
	 */
	public static function membership_level_url( string $level_id ): string {
		$url = '';

		if ( '' !== $level_id ) {
			$adapter_id = self::level_owner( $level_id )['adapter'];
			$adapter    = self::$membership[ $adapter_id ] ?? null;

			if ( $adapter && method_exists( $adapter, 'get_level_url' ) ) {
				$url = (string) $adapter->get_level_url( $level_id );
			}

			/**
			 * Filter the purchase/upgrade URL for a membership level.
			 *
			 * @since 1.9.0
			 *
			 * @param string $url        Resolved URL ('' when the adapter offers none).
			 * @param string $level_id   Stored rule value.
			 * @param string $adapter_id Owning adapter id ('' when unknown).
			 */
			$url = (string) apply_filters( 'jetonomy_membership_upgrade_url', $url, $level_id, $adapter_id );
		}

		return '' !== $url ? esc_url_raw( $url ) : '';
	}

	public static function register_search( string $id, Search_Adapter $adapter ): void {
		self::$search[ $id ] = $adapter;
	}

	public static function register_email( string $id, Email_Adapter $adapter ): void {
		self::$email[ $id ] = $adapter;
	}

	public static function get_membership( string $id = '' ): ?Membership_Adapter {
		if ( $id ) {
			return self::$membership[ $id ] ?? null;
		}
		// Return first active adapter
		foreach ( self::$membership as $adapter ) {
			if ( $adapter->is_active() ) {
				return $adapter;
			}
		}
		return null;
	}

	public static function get_email(): ?Email_Adapter {
		foreach ( self::$email as $adapter ) {
			if ( $adapter->is_active() ) {
				return $adapter;
			}
		}
		return null;
	}

	/**
	 * The search adapter in use: the one the site names on
	 * `jetonomy_search_adapter`, else any active adapter a plugin registered,
	 * else the built-in 'fulltext' one. Registration order does not decide: the built-in
	 * adapter registers first, so a Meilisearch or Elasticsearch adapter would otherwise
	 * be shadowed by it.
	 */
	public static function get_search(): ?Search_Adapter {
		/**
		 * Choose the search adapter by the id it was registered with.
		 *
		 * @since 2.0.1
		 *
		 * @param string $id Adapter id, '' to let Jetonomy pick (a plugin's
		 *                   active adapter over the built-in 'fulltext').
		 */
		$id = (string) apply_filters( 'jetonomy_search_adapter', '' );
		if ( '' !== $id && isset( self::$search[ $id ] ) && self::$search[ $id ]->is_active() ) {
			return self::$search[ $id ];
		}

		$fallback = null;
		foreach ( self::$search as $key => $adapter ) {
			if ( ! $adapter->is_active() ) {
				continue;
			}
			if ( 'fulltext' !== $key ) {
				return $adapter;
			}
			$fallback = $adapter;
		}
		return $fallback;
	}

	/**
	 * The adapter that serves REST /search, the search page and the app. Only
	 * an adapter implementing Search_Query_Adapter can carry their filters,
	 * so one that implements the narrow interface alone leaves them on the
	 * built-in MySQL search instead of answering with the filters ignored.
	 */
	public static function get_search_query(): Search_Query_Adapter {
		$adapter = self::get_search();
		if ( ! $adapter instanceof Search_Query_Adapter ) {
			$adapter = self::$search['fulltext'] ?? null;
		}
		if ( ! $adapter instanceof Search_Query_Adapter ) {
			return new \Jetonomy\Search\Fulltext_Search();
		}
		// Only the exact built-in engine applies the read rules in its own SQL; any other is re-checked, whatever id
		// it was registered under.
		return \Jetonomy\Search\Fulltext_Search::class === get_class( $adapter ) ? $adapter : new \Jetonomy\Search\Readable_Search( $adapter );
	}

	public static function get_all_membership(): array {
		return self::$membership;
	}

	public static function register_ai( string $id, AI_Adapter $adapter ): void {
		self::$ai[ $id ] = $adapter;
	}

	public static function get_ai( string $id = '' ): ?AI_Adapter {
		if ( $id ) {
			return self::$ai[ $id ] ?? null;
		}
		foreach ( self::$ai as $adapter ) {
			if ( $adapter->is_active() ) {
				return $adapter;
			}
		}
		return null;
	}

	public static function get_all_ai(): array {
		return self::$ai;
	}

	/**
	 * Initialize default adapters.
	 */
	public static function init_defaults(): void {
		self::register_membership( 'wp-roles', new WP_Roles_Adapter() );
		self::register_email( 'wp-mail', new WP_Mail_Adapter() );
	}
}
