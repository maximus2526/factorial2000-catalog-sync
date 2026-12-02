<?php
/**
 * Batch invalidation of the page cache.
 *
 * Product pages are purged exactly, once after the update. Category, shop and
 * front-page caches are not purged per product: they get a short LiteSpeed TTL
 * and refresh themselves.
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers changed products and purges their pages once per run.
 */
final class Page_Cache {

	/**
	 * LiteSpeed allows a 32 KB response header; 1 200 tags stay well below it.
	 */
	const MAX_LITESPEED_TAGS = 1200;

	/**
	 * Nesting level of begin_batch()/end_batch().
	 *
	 * @var int
	 */
	private static $batch_depth = 0;

	/**
	 * Changed product IDs (id => true).
	 *
	 * @var array<int,bool>
	 */
	private static $changed_product_ids = array();

	/**
	 * LiteSpeed callbacks removed for the current batch.
	 *
	 * @var array<int,array{hook:string,callback:callable,priority:int,accepted_args:int}>
	 */
	private static $removed_litespeed_hooks = array();

	/**
	 * Start collecting changes. Nested calls are counted.
	 *
	 * @return void
	 */
	public static function begin_batch(): void {
		++self::$batch_depth;

		if ( 1 === self::$batch_depth ) {
			self::remove_litespeed_hooks();
		}
	}

	/**
	 * Finish collecting changes and purge them once.
	 *
	 * @return void
	 */
	public static function end_batch(): void {
		if ( self::$batch_depth <= 0 ) {
			return;
		}

		--self::$batch_depth;

		if ( self::$batch_depth > 0 ) {
			return;
		}

		try {
			self::restore_litespeed_hooks();
		} finally {
			self::purge_changed_products();
		}
	}

	/**
	 * Remember that a product changed.
	 *
	 * A variation is stored as its parent product: the storefront only caches
	 * the parent page.
	 *
	 * @param int  $product_id     Product or variation ID.
	 * @param bool $status_changed Whether the product was just published or drafted.
	 * @return void
	 */
	public static function mark_changed( int $product_id, bool $status_changed = false ): void {
		$product_id = self::parent_product_id( $product_id );

		if ( $product_id <= 0 || ! self::appears_on_storefront( $product_id, $status_changed ) ) {
			return;
		}

		self::$changed_product_ids[ $product_id ] = true;

		if ( 0 === self::$batch_depth ) {
			self::purge_changed_products();
		}
	}

	/**
	 * Forget pending changes and restore LiteSpeed hooks.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$batch_depth         = 0;
		self::$changed_product_ids = array();

		self::restore_litespeed_hooks();
	}

	/**
	 * Short TTL for product archives and the shop; longer for the front page.
	 *
	 * LiteSpeed calls this while building a cacheable response.
	 *
	 * @return void
	 */
	public static function apply_frontend_ttl(): void {
		$is_shop    = function_exists( 'is_shop' ) && is_shop();
		$is_archive = function_exists( 'is_product_taxonomy' ) && is_product_taxonomy();

		if ( $is_shop || $is_archive ) {
			self::set_ttl(
				(int) apply_filters( 'f2000cs_cache_archive_ttl', 5 * MINUTE_IN_SECONDS ),
				'cache-ttl_pub',
				'product archive'
			);
			return;
		}

		if ( function_exists( 'is_front_page' ) && ( is_front_page() || is_home() ) ) {
			self::set_ttl(
				(int) apply_filters( 'f2000cs_cache_front_ttl', 15 * MINUTE_IN_SECONDS ),
				'cache-ttl_frontpage',
				'front page'
			);
		}
	}

	/**
	 * Resolve a variation to its parent product.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return int
	 */
	private static function parent_product_id( int $product_id ): int {
		if ( $product_id <= 0 ) {
			return 0;
		}

		if ( 'product_variation' === get_post_type( $product_id ) ) {
			return (int) wp_get_post_parent_id( $product_id );
		}

		return $product_id;
	}

	/**
	 * Whether the product can be shown on the storefront.
	 *
	 * A product drafted during the sync keeps its old cached page, so a status
	 * change also counts. A product created as a draft has no page to purge.
	 *
	 * @param int  $product_id     Product ID.
	 * @param bool $status_changed Whether the product was just published or drafted.
	 * @return bool
	 */
	private static function appears_on_storefront( int $product_id, bool $status_changed ): bool {
		$status = (string) get_post_status( $product_id );

		if ( 'publish' === $status ) {
			return true;
		}

		return $status_changed && 'draft' === $status;
	}

	/**
	 * Send one purge for every product remembered in this batch.
	 *
	 * @return void
	 */
	private static function purge_changed_products(): void {
		$product_ids = array_keys( self::$changed_product_ids );

		self::$changed_product_ids = array();

		if ( empty( $product_ids ) ) {
			return;
		}

		$max_tags = max( 1, (int) apply_filters( 'f2000cs_litespeed_max_tags', self::MAX_LITESPEED_TAGS ) );

		if ( count( $product_ids ) > $max_tags ) {
			$tags = array( 'product' );
		} else {
			$tags = array();

			foreach ( $product_ids as $product_id ) {
				$tags[] = 'Po.' . $product_id;
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's public purge API.
		do_action( 'litespeed_purge', $tags );

		self::purge_wp_rocket( $product_ids, $max_tags );

		// Other cache plugins can hook here; their purge rules are not mixed with the LiteSpeed TTL.
		do_action( 'f2000cs_purged_changed_products', $product_ids );
	}

	/**
	 * Purge the same product pages in WP Rocket, when it is active.
	 *
	 * Above the tag limit one domain purge is cheaper than thousands of
	 * per-page purges.
	 *
	 * @param array<int,int> $product_ids Changed product IDs.
	 * @param int            $max_tags    Per-page purge limit.
	 * @return void
	 */
	private static function purge_wp_rocket( array $product_ids, int $max_tags ): void {
		if ( count( $product_ids ) <= $max_tags && function_exists( 'rocket_clean_post' ) ) {
			foreach ( $product_ids as $product_id ) {
				\rocket_clean_post( $product_id );
			}

			return;
		}

		if ( function_exists( 'rocket_clean_domain' ) ) {
			\rocket_clean_domain();
		}
	}

	/**
	 * Shorten the LiteSpeed TTL of the current page.
	 *
	 * A TTL the site owner already set shorter in LiteSpeed is kept: the plugin
	 * only makes catalog pages refresh sooner, never later.
	 *
	 * @param int    $ttl        TTL in seconds.
	 * @param string $option_key LiteSpeed option holding the owner's TTL for this page type.
	 * @param string $reason     Debug reason.
	 * @return void
	 */
	private static function set_ttl( int $ttl, string $option_key, string $reason ): void {
		if ( $ttl <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's public option API.
		$configured = apply_filters( 'litespeed_conf', $option_key );

		if ( is_numeric( $configured ) && (int) $configured > 0 && (int) $configured <= $ttl ) {
			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's public cache-control API.
		do_action( 'litespeed_control_set_ttl', $ttl, $reason );
	}

	/**
	 * Hooks LiteSpeed uses to purge the page cache.
	 *
	 * Only hooks that a stock/price update can trigger are listed. Other
	 * plugins' callbacks are never touched.
	 *
	 * @return array<int,string>
	 */
	private static function litespeed_purge_hooks(): array {
		return array(
			'transition_post_status',
			'edit_post',
			'delete_post',
			'wp_trash_post',
			'create_term',
			'edit_terms',
			'delete_term',
			'delete_term_relationships',
			'woocommerce_product_set_stock',
			'woocommerce_variation_set_stock',
			'woocommerce_product_set_stock_status',
			'woocommerce_variation_set_stock_status',
		);
	}

	/**
	 * Remove LiteSpeed callbacks so a bulk update cannot purge the store mid-run.
	 *
	 * @return void
	 */
	private static function remove_litespeed_hooks(): void {
		foreach ( self::litespeed_purge_hooks() as $hook ) {
			foreach ( self::hook_callbacks( $hook ) as $callback ) {
				if ( ! self::is_litespeed_callback( $callback['function'] ) ) {
					continue;
				}

				remove_filter( $hook, $callback['function'], $callback['priority'] );

				self::$removed_litespeed_hooks[] = array(
					'hook'          => $hook,
					'callback'      => $callback['function'],
					'priority'      => $callback['priority'],
					'accepted_args' => $callback['accepted_args'],
				);
			}
		}
	}

	/**
	 * Put the removed LiteSpeed callbacks back.
	 *
	 * @return void
	 */
	private static function restore_litespeed_hooks(): void {
		foreach ( self::$removed_litespeed_hooks as $callback ) {
			add_filter( $callback['hook'], $callback['callback'], $callback['priority'], $callback['accepted_args'] );
		}

		self::$removed_litespeed_hooks = array();
	}

	/**
	 * Callbacks registered on a hook, in a shape tests and WordPress both provide.
	 *
	 * @param string $hook Hook name.
	 * @return array<int,array{function:callable,priority:int,accepted_args:int}>
	 */
	private static function hook_callbacks( string $hook ): array {
		$callbacks = array();

		if ( class_exists( 'F2000CS_Test_State' ) && ! empty( \F2000CS_Test_State::$hooks[ $hook ] ) ) {
			foreach ( \F2000CS_Test_State::$hooks[ $hook ] as $callback ) {
				$callbacks[] = array(
					'function'      => $callback['callback'],
					'priority'      => (int) $callback['priority'],
					'accepted_args' => (int) $callback['args'],
				);
			}

			return $callbacks;
		}

		if ( empty( $GLOBALS['wp_filter'][ $hook ] ) || ! is_object( $GLOBALS['wp_filter'][ $hook ] ) ) {
			return $callbacks;
		}

		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $priority_callbacks ) {
			foreach ( $priority_callbacks as $callback ) {
				$callbacks[] = array(
					'function'      => $callback['function'],
					'priority'      => (int) $priority,
					'accepted_args' => (int) ( $callback['accepted_args'] ?? 1 ),
				);
			}
		}

		return $callbacks;
	}

	/**
	 * Whether a callback belongs to LiteSpeed Cache.
	 *
	 * @param mixed $callback Hook callback.
	 * @return bool
	 */
	private static function is_litespeed_callback( $callback ): bool {
		if ( is_string( $callback ) ) {
			$class = $callback;
		} elseif ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		} else {
			return false;
		}

		$class = ltrim( $class, '\\' );

		return 0 === strpos( $class, 'LiteSpeed\\' ) || 0 === strpos( $class, 'LiteSpeed_Cache' );
	}
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's public cache-control hook.
add_action( 'litespeed_control_finalize', array( __NAMESPACE__ . '\\Page_Cache', 'apply_frontend_ttl' ) );
