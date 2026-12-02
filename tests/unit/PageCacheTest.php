<?php
/**
 * Page_Cache tests (includes/class-page-cache.php).
 *
 * Product pages are purged exactly. Category, shop and front-page caches are
 * refreshed by a short LiteSpeed TTL instead of per-product purge tags.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Page_Cache;

if ( ! function_exists( 'rocket_clean_post' ) ) {
	/**
	 * WP Rocket stub: records the purged post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	function rocket_clean_post( $post_id ) {
		$GLOBALS['f2000cs_rocket_calls'][] = 'post:' . (int) $post_id;
	}
}

if ( ! function_exists( 'rocket_clean_domain' ) ) {
	/**
	 * WP Rocket stub: records a domain purge.
	 *
	 * @return void
	 */
	function rocket_clean_domain() {
		$GLOBALS['f2000cs_rocket_calls'][] = 'domain';
	}
}

/**
 * Page cache tests.
 */
final class F2000CS_Unit_PageCacheTest extends F2000CS_Unit_TestCase {

	/**
	 * Purge calls captured from the litespeed_purge action.
	 *
	 * @var array<int, array<int, string>>
	 */
	private $purges = array();

	/**
	 * TTL calls captured from litespeed_control_set_ttl.
	 *
	 * @var array<int, array{0:int,1:string}>
	 */
	private $ttls = array();

	/**
	 * Register the capture callbacks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->purges                     = array();
		$this->ttls                       = array();
		$GLOBALS['f2000cs_rocket_calls'] = array();

		add_action( 'litespeed_purge', array( $this, 'capture_purge' ), 10, 1 );
		add_action( 'litespeed_control_set_ttl', array( $this, 'capture_ttl' ), 10, 2 );
	}

	/**
	 * Remove the capture callbacks.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'litespeed_purge', array( $this, 'capture_purge' ), 10 );
		remove_filter( 'litespeed_control_set_ttl', array( $this, 'capture_ttl' ), 10 );
		parent::tearDown();
	}

	/**
	 * Capture one purge call.
	 *
	 * @param array<int, string> $tags Purged tags.
	 * @return void
	 */
	public function capture_purge( $tags ) {
		$this->purges[] = array_values( (array) $tags );
	}

	/**
	 * Capture one TTL call.
	 *
	 * @param int    $ttl    TTL in seconds.
	 * @param string $reason Reason.
	 * @return void
	 */
	public function capture_ttl( $ttl, $reason = '' ) {
		$this->ttls[] = array( (int) $ttl, (string) $reason );
	}

	/**
	 * One changed product purges only its own page.
	 *
	 * @return void
	 */
	public function test_product_change_purges_only_its_page() {
		Page_Cache::mark_changed( 10 );

		$this->assertSame( array( array( 'Po.10' ) ), $this->purges );
	}

	/**
	 * Changes inside a batch are collected and sent once at the end.
	 *
	 * @return void
	 */
	public function test_batch_waits_until_the_end() {
		Page_Cache::begin_batch();
		Page_Cache::mark_changed( 10 );
		Page_Cache::mark_changed( 11 );

		$this->assertSame( array(), $this->purges, 'Nothing may be purged while the batch runs' );

		Page_Cache::end_batch();

		$this->assertSame( array( array( 'Po.10', 'Po.11' ) ), $this->purges );
	}

	/**
	 * A batch without changes sends no purge at all.
	 *
	 * @return void
	 */
	public function test_empty_batch_sends_nothing() {
		Page_Cache::begin_batch();
		Page_Cache::end_batch();

		$this->assertSame( array(), $this->purges );
	}

	/**
	 * A variation is purged through its parent product page.
	 *
	 * @return void
	 */
	public function test_variation_is_purged_through_its_parent() {
		F2000CS_Test_State::$post_types[55]   = 'product_variation';
		F2000CS_Test_State::$post_parents[55] = 10;

		Page_Cache::mark_changed( 55 );

		$this->assertSame( array( array( 'Po.10' ) ), $this->purges );
	}

	/**
	 * Private products are not visible on the storefront.
	 *
	 * @return void
	 */
	public function test_private_product_is_ignored() {
		F2000CS_Test_State::$post_statuses[10] = 'private';

		Page_Cache::mark_changed( 10 );

		$this->assertSame( array(), $this->purges );
	}

	/**
	 * A new draft product is not visible, so there is nothing to purge.
	 *
	 * @return void
	 */
	public function test_new_draft_is_ignored() {
		F2000CS_Test_State::$post_statuses[10] = 'draft';

		Page_Cache::mark_changed( 10 );

		$this->assertSame( array(), $this->purges );
	}

	/**
	 * A product drafted during the sync is purged: its old page may still be cached.
	 *
	 * @return void
	 */
	public function test_drafted_product_is_purged_after_a_status_change() {
		F2000CS_Test_State::$post_statuses[10] = 'draft';

		Page_Cache::mark_changed( 10, true );

		$this->assertSame( array( array( 'Po.10' ) ), $this->purges );
	}

	/**
	 * Too many changed products collapse into the product page-type tag.
	 *
	 * @return void
	 */
	public function test_too_many_changed_products_fall_back_to_the_product_tag() {
		Page_Cache::begin_batch();

		for ( $id = 1; $id <= 1201; $id++ ) {
			Page_Cache::mark_changed( $id );
		}

		Page_Cache::end_batch();

		$this->assertSame( array( array( 'product' ) ), $this->purges );
	}

	/**
	 * LiteSpeed callbacks are removed only while a batch is open, and restored after.
	 *
	 * @return void
	 */
	public function test_litespeed_hooks_are_restored_after_the_batch() {
		$other = new class() {
			/**
			 * Fake third-party callback.
			 *
			 * @return void
			 */
			public function save() {}
		};

		add_action( 'transition_post_status', 'LiteSpeed\\Purge::purge_publish', 10, 3 );
		add_action( 'transition_post_status', array( $other, 'save' ), 20, 3 );
		add_action( 'create_term', 'LiteSpeed\\Purge::purge_all', 10, 1 );

		Page_Cache::begin_batch();

		$this->assertFalse( has_filter( 'transition_post_status', 'LiteSpeed\\Purge::purge_publish' ), 'LiteSpeed post hook is suspended' );
		$this->assertFalse( has_filter( 'create_term', 'LiteSpeed\\Purge::purge_all' ), 'LiteSpeed term hook is suspended' );
		$this->assertSame( 20, has_filter( 'transition_post_status', array( $other, 'save' ) ), 'Other plugins are untouched' );

		Page_Cache::end_batch();

		$this->assertSame( 10, has_filter( 'transition_post_status', 'LiteSpeed\\Purge::purge_publish' ) );
		$this->assertSame( 10, has_filter( 'create_term', 'LiteSpeed\\Purge::purge_all' ) );

		remove_filter( 'transition_post_status', 'LiteSpeed\\Purge::purge_publish', 10 );
		remove_filter( 'transition_post_status', array( $other, 'save' ), 20 );
		remove_filter( 'create_term', 'LiteSpeed\\Purge::purge_all', 10 );
	}

	/**
	 * Nested batches send exactly one purge on the outer end.
	 *
	 * @return void
	 */
	public function test_nested_batches_send_one_purge() {
		Page_Cache::begin_batch();
		Page_Cache::mark_changed( 10 );

		Page_Cache::begin_batch();
		Page_Cache::mark_changed( 11 );
		Page_Cache::end_batch();

		$this->assertSame( array(), $this->purges, 'The inner batch must not flush' );

		Page_Cache::end_batch();

		$this->assertSame( array( array( 'Po.10', 'Po.11' ) ), $this->purges );
	}

	/**
	 * Reset drops pending changes and state from a previous test/request.
	 *
	 * @return void
	 */
	public function test_reset_clears_pending_changes() {
		Page_Cache::begin_batch();
		Page_Cache::mark_changed( 10 );
		Page_Cache::reset();

		Page_Cache::begin_batch();
		Page_Cache::end_batch();

		$this->assertSame( array(), $this->purges );
	}

	/**
	 * The shop page gets a short TTL.
	 *
	 * @return void
	 */
	public function test_shop_page_gets_a_five_minute_ttl() {
		F2000CS_Test_State::$is_shop = true;

		Page_Cache::apply_frontend_ttl();

		$this->assertSame( array( array( 300, 'product archive' ) ), $this->ttls );
	}

	/**
	 * Product category/tag archives get a short TTL.
	 *
	 * @return void
	 */
	public function test_product_archive_gets_a_five_minute_ttl() {
		F2000CS_Test_State::$is_product_taxonomy = true;

		Page_Cache::apply_frontend_ttl();

		$this->assertSame( array( array( 300, 'product archive' ) ), $this->ttls );
	}

	/**
	 * The front page gets a longer TTL than the archives.
	 *
	 * @return void
	 */
	public function test_front_page_gets_a_fifteen_minute_ttl() {
		F2000CS_Test_State::$is_front_page = true;

		Page_Cache::apply_frontend_ttl();

		$this->assertSame( array( array( 900, 'front page' ) ), $this->ttls );
	}

	/**
	 * A normal product page keeps the store's default TTL.
	 *
	 * @return void
	 */
	public function test_product_page_keeps_the_default_ttl() {
		Page_Cache::apply_frontend_ttl();

		$this->assertSame( array(), $this->ttls );
	}

	/**
	 * A shorter TTL the owner set in LiteSpeed is not made longer.
	 *
	 * @return void
	 */
	public function test_shorter_litespeed_ttl_is_kept() {
		$conf = static function ( $key ) {
			return 'cache-ttl_pub' === $key ? '120' : $key;
		};
		add_filter( 'litespeed_conf', $conf, 10, 1 );
		F2000CS_Test_State::$is_shop = true;

		Page_Cache::apply_frontend_ttl();

		remove_filter( 'litespeed_conf', $conf, 10 );

		$this->assertSame( array(), $this->ttls );
	}

	/**
	 * A longer TTL configured in LiteSpeed is shortened for the front page.
	 *
	 * @return void
	 */
	public function test_longer_litespeed_ttl_is_shortened() {
		$conf = static function ( $key ) {
			return 'cache-ttl_frontpage' === $key ? '604800' : $key;
		};
		add_filter( 'litespeed_conf', $conf, 10, 1 );
		F2000CS_Test_State::$is_front_page = true;

		Page_Cache::apply_frontend_ttl();

		remove_filter( 'litespeed_conf', $conf, 10 );

		$this->assertSame( array( array( 900, 'front page' ) ), $this->ttls );
	}

	/**
	 * WP Rocket purges the same product pages, not the whole domain.
	 *
	 * @return void
	 */
	public function test_wp_rocket_purges_only_changed_pages() {
		Page_Cache::begin_batch();
		Page_Cache::mark_changed( 10 );
		Page_Cache::mark_changed( 11 );
		Page_Cache::end_batch();

		$this->assertSame( array( 'post:10', 'post:11' ), $GLOBALS['f2000cs_rocket_calls'] );
	}

	/**
	 * An unchanged run does not touch WP Rocket at all.
	 *
	 * @return void
	 */
	public function test_wp_rocket_untouched_without_changes() {
		Page_Cache::begin_batch();
		Page_Cache::end_batch();

		$this->assertSame( array(), $GLOBALS['f2000cs_rocket_calls'] );
	}

	/**
	 * Above the limit WP Rocket gets one domain purge.
	 *
	 * @return void
	 */
	public function test_wp_rocket_falls_back_to_a_domain_purge() {
		$limit = static function () {
			return 2;
		};
		add_filter( 'f2000cs_litespeed_max_tags', $limit );

		Page_Cache::begin_batch();
		Page_Cache::mark_changed( 10 );
		Page_Cache::mark_changed( 11 );
		Page_Cache::mark_changed( 12 );
		Page_Cache::end_batch();

		remove_filter( 'f2000cs_litespeed_max_tags', $limit );

		$this->assertSame( array( array( 'product' ) ), $this->purges );
		$this->assertSame( array( 'domain' ), $GLOBALS['f2000cs_rocket_calls'] );
	}

	/**
	 * LiteSpeed's WooCommerce stock hooks are suspended too, and restored after.
	 *
	 * @return void
	 */
	public function test_litespeed_woocommerce_stock_hooks_are_suspended() {
		add_action( 'woocommerce_product_set_stock', 'LiteSpeed\\Thirdparty\\WooCommerce::purge_product', 10, 1 );

		Page_Cache::begin_batch();

		$this->assertFalse( has_filter( 'woocommerce_product_set_stock', 'LiteSpeed\\Thirdparty\\WooCommerce::purge_product' ) );

		Page_Cache::end_batch();

		$this->assertSame( 10, has_filter( 'woocommerce_product_set_stock', 'LiteSpeed\\Thirdparty\\WooCommerce::purge_product' ) );

		remove_filter( 'woocommerce_product_set_stock', 'LiteSpeed\\Thirdparty\\WooCommerce::purge_product', 10 );
	}

	/**
	 * An exception inside a batch still restores LiteSpeed and sends the purge.
	 *
	 * @return void
	 */
	public function test_exception_inside_a_batch_restores_hooks() {
		add_action( 'create_term', 'LiteSpeed\\Purge::purge_all', 10, 1 );

		try {
			Page_Cache::begin_batch();
			try {
				Page_Cache::mark_changed( 10 );
				throw new RuntimeException( 'feed failed' );
			} finally {
				Page_Cache::end_batch();
			}
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'feed failed', $e->getMessage() );
		}

		$this->assertSame( 10, has_filter( 'create_term', 'LiteSpeed\\Purge::purge_all' ) );
		$this->assertSame( array( array( 'Po.10' ) ), $this->purges );

		remove_filter( 'create_term', 'LiteSpeed\\Purge::purge_all', 10 );
	}
}
