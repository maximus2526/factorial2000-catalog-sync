<?php
/**
 * XML_Stock_Updater tests (includes/class-stock-updater.php).
 *
 * Covers constructor normalization, price adjustments (margin/markup/fixed),
 * memory-limit parsing and the end-to-end stock update flow against a local
 * XML fixture with stubbed database lookups.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\XML_Stock_Updater;

/**
 * Stock updater tests.
 */
final class F2000CS_Unit_StockUpdaterTest extends F2000CS_Unit_TestCase {

	/**
	 * Purge calls captured from the litespeed_purge action.
	 *
	 * @var array<int, array<int, string>>
	 */
	private $purges = array();

	/**
	 * Reset stub state and register the purge capture callback.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->purges = array();
		add_action( 'litespeed_purge', array( $this, 'capture_purge' ), 10, 1 );
	}

	/**
	 * Remove the purge capture callback.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'litespeed_purge', array( $this, 'capture_purge' ), 10 );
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
	 * Constructor normalizes options, flags and price adjustment settings.
	 *
	 * @return void
	 */
	public function test_constructor_normalization() {
		$updater = new XML_Stock_Updater(
			'http://shop.test/feed.xml',
			'SUP_',
			'yes',
			array(
				'type'      => 'bad_type',
				'direction' => 'weird',
				'value'     => -5,
			),
			'on'
		);

		$this->assertSame( 'SUP_', F2000CS_Test_Reflection::get( $updater, 'sku_prefix' ) );
		$this->assertTrue( F2000CS_Test_Reflection::get( $updater, 'skip_price_updates' ) );
		$this->assertTrue( F2000CS_Test_Reflection::get( $updater, 'update_stock_qty' ) );
		$this->assertSame( 'markup', F2000CS_Test_Reflection::get( $updater, 'price_adjust_type' ) );
		$this->assertSame( 'add', F2000CS_Test_Reflection::get( $updater, 'price_adjust_direction' ) );
		$this->assertEquals( 0.0, F2000CS_Test_Reflection::get( $updater, 'price_adjust_value' ), 'Negative adjustment values must be clamped to 0' );
	}

	/**
	 * Markup adjustment adds or subtracts a percentage.
	 *
	 * @return void
	 */
	public function test_price_adjustment_markup() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'markup', 'value' => 10 ) );
		$apply   = function ( $price ) use ( $updater ) {
			return F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( $price ) );
		};

		$this->assertSame( 110.0, $apply( 100 ) );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'markup', 'direction' => 'subtract', 'value' => 10 ) );
		$this->assertSame( 90.0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 100 ) ) );
	}

	/**
	 * Margin is profit relative to the final price: cost / (1 - margin%).
	 *
	 * @return void
	 */
	public function test_price_adjustment_margin() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'margin', 'value' => 20 ) );

		$this->assertSame( 100.0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 80 ) ) );
	}

	/**
	 * Margin is clamped to 99.99% (never a division by zero / negative result).
	 *
	 * @return void
	 */
	public function test_price_adjustment_margin_clamped() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'margin', 'value' => 150 ) );

		$result = F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 80 ) );

		$this->assertGreaterThan( 700000, $result );
	}

	/**
	 * Fixed adjustment adds or subtracts a flat currency amount.
	 *
	 * @return void
	 */
	public function test_price_adjustment_fixed() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'fixed', 'value' => 5 ) );
		$this->assertSame( 105.0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 100 ) ) );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'fixed', 'direction' => 'subtract', 'value' => 5 ) );
		$this->assertSame( 95.0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 100 ) ) );
	}

	/**
	 * Zero/negative prices and zero adjustment values are returned unchanged.
	 *
	 * @return void
	 */
	public function test_price_adjustment_noop() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'markup', 'value' => 10 ) );

		$this->assertSame( 0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 0 ) ) );
		$this->assertSame( -5, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( -5 ) ) );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'markup', 'value' => 0 ) );
		$this->assertSame( 100, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 100 ) ) );
	}

	/**
	 * Results are rounded to 2 decimals and never negative.
	 *
	 * @return void
	 */
	public function test_price_adjustment_rounding() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'fixed', 'direction' => 'subtract', 'value' => 200 ) );

		$this->assertSame( 100.0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 100 ) ), 'A fixed subtraction above 5 % keeps the supplier price' );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', '', false, array( 'type' => 'markup', 'value' => 33 ) );
		$this->assertSame( 133.0, F2000CS_Test_Reflection::invoke( $updater, 'apply_price_adjustment', array( 100 ) ) );
	}

	/**
	 * Memory limit strings parse to bytes (M, G units).
	 *
	 * @return void
	 */
	public function test_memory_limit_parsing() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml' );

		$previous = ini_get( 'memory_limit' );

		ini_set( 'memory_limit', '128M' );
		$this->assertSame( 128 * 1024 * 1024, F2000CS_Test_Reflection::invoke( $updater, 'get_memory_limit_in_bytes' ) );

		ini_set( 'memory_limit', '1G' );
		$this->assertSame( 1024 * 1024 * 1024, F2000CS_Test_Reflection::invoke( $updater, 'get_memory_limit_in_bytes' ) );

		ini_set( 'memory_limit', '512M' );
		$this->assertSame( 512 * 1024 * 1024, F2000CS_Test_Reflection::invoke( $updater, 'get_memory_limit_in_bytes' ) );

		ini_set( 'memory_limit', (string) $previous );
	}

	/**
	 * End-to-end flow: two offers from a local XML file are parsed and
	 * reported as not found (no matching SKUs in the database).
	 *
	 * @return void
	 */
	public function test_update_products_stock_status_flow() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="101" available="true" group_id="10"><price>100</price><oldprice>120</oldprice><vendorCode>V1</vendorCode></offer>' .
			'<offer id="102" available="false" group_id="10"><price>90</price></offer>' .
			'</offers></shop></yml_catalog>'
		);

		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );

		$updater = new XML_Stock_Updater(
			$tmp,
			'',
			false,
			array( 'type' => 'markup', 'value' => 10 )
		);

		$updater->update_products_stock_status();

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}
		$all = implode( "\n", $texts );

		$this->assertStringContainsString( '[OK]', $all );
		$this->assertStringContainsString( 'У вигрузці: 2', $all );
		$this->assertStringContainsString( 'Немає на сайті: 2', $all );

		unlink( $tmp );
	}

	/**
	 * Offers that matched no product go to the missing-offers importer (without prefix),
	 * and its counts land in the short report.
	 *
	 * @return void
	 */
	public function test_not_found_offers_are_handed_to_the_importer() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="50297" available="true" group_id="21461381"><price>600</price></offer>' .
			'</offers></shop></yml_catalog>'
		);
		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );

		$seen     = array();
		$importer = function ( $result, $args ) use ( &$seen ) {
			$seen = $args;
			return array(
				'products'   => 1,
				'variations' => 2,
				'left'       => 3,
			);
		};
		add_filter( 'f2000cs_import_missing_offers', $importer, 10, 2 );

		$updater = new XML_Stock_Updater( $tmp, 'VT_' );
		$updater->set_slot( 3 );
		$updater->update_products_stock_status();

		remove_filter( 'f2000cs_import_missing_offers', $importer );
		unlink( $tmp );

		$this->assertSame( 3, $seen['slot'] );
		$this->assertSame( 'VT_', $seen['sku_prefix'] );
		$this->assertSame( array( '50297' ), $seen['skus'] );

		$all = '';
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$all .= $post['args']['body']['text'] . "\n";
		}
		$this->assertStringContainsString( 'Нові з вигрузки: товарів 1 (приватні) · варіацій 2 · у черзі ще 3', $all );
	}

	/**
	 * A feed URL that matches no supplier slot never imports anything.
	 *
	 * @return void
	 */
	public function test_updater_without_slot_does_not_import() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents( $tmp, '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>1</price></offer></offers></shop></yml_catalog>' );

		$called   = false;
		$importer = function ( $result ) use ( &$called ) {
			$called = true;
			return $result;
		};
		add_filter( 'f2000cs_import_missing_offers', $importer );

		( new XML_Stock_Updater( $tmp, 'VT_' ) )->update_products_stock_status();

		remove_filter( 'f2000cs_import_missing_offers', $importer );
		unlink( $tmp );

		$this->assertFalse( $called );
	}

	/**
	 * The stock updater of a supplier slot knows its slot.
	 *
	 * @return void
	 */
	public function test_factory_sets_the_slot() {
		$updater = f2000cs_make_stock_updater( 3, 'x.xml', 'VT_' );

		$this->assertSame( 3, F2000CS_Test_Reflection::get( $updater, 'slot' ) );
	}

	/**
	 * An XML file without offers produces the "no data" message.
	 *
	 * @return void
	 */
	public function test_update_products_stock_status_empty_xml() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents( $tmp, '<?xml version="1.0"?><yml_catalog><shop><offers></offers></shop></yml_catalog>' );

		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );

		$updater = new XML_Stock_Updater( $tmp );
		$updater->update_products_stock_status();

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}

		$this->assertStringContainsString( '[ERROR]', implode( "\n", $texts ) );
		$this->assertStringContainsString( 'немає жодної пропозиції', implode( "\n", $texts ) );
	}

	/**
	 * Stock quantity is parsed from <quantity> or <stock_quantity> when enabled.
	 *
	 * @return void
	 */
	public function test_update_parses_quantity_when_enabled() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><price>10</price><quantity>7</quantity></offer>' .
			'</offers></shop></yml_catalog>'
		);

		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		update_option( 'f2000cs_telegram_debug', '1' );

		$updater = new XML_Stock_Updater( $tmp, '', false, array(), true );
		$updater->update_products_stock_status();

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}
		$all = implode( "\n", $texts );

		$this->assertStringContainsString( '(кількість оновлюється)', $all, 'Start message must mention quantity updates' );
	}

	/**
	 * Build a minimal WC_Product stand-in for republish tests.
	 *
	 * @param int    $id     Product ID.
	 * @param string $status Post status.
	 * @return object
	 */
	private function fake_product( $id, $status ) {
		return new class( $id, $status ) {
			private $id;
			private $status;

			public function __construct( $id, $status ) {
				$this->id     = $id;
				$this->status = $status;
			}

			public function get_id() {
				return $this->id;
			}

			public function get_status() {
				return $this->status;
			}
		};
	}

	/**
	 * A product the plugin drafted comes back when the feed lists it again.
	 *
	 * @return void
	 */
	public function test_republishes_product_drafted_by_the_plugin() {
		update_post_meta( 42, XML_Stock_Updater::AUTO_DRAFT_META, 1700000000 );

		$updater = new XML_Stock_Updater( 'x.xml', 'P_' );
		$result  = F2000CS_Test_Reflection::invoke( $updater, 'maybe_republish_product', array( $this->fake_product( 42, 'draft' ) ) );

		$this->assertTrue( $result );
		$this->assertSame( array( array( 'ID' => 42, 'post_status' => 'publish' ) ), F2000CS_Test_State::$updated_posts );
		$this->assertEmpty( get_post_meta( 42, XML_Stock_Updater::AUTO_DRAFT_META, true ), 'The marker must be cleared after republishing' );
	}

	/**
	 * A private product (e.g. imported by cron for review) goes back to private, not to publish.
	 *
	 * @return void
	 */
	public function test_returned_private_product_stays_private() {
		update_post_meta( 43, XML_Stock_Updater::AUTO_DRAFT_META, 1700000000 );
		update_post_meta( 43, XML_Stock_Updater::AUTO_DRAFT_FROM_META, 'private' );

		$updater = new XML_Stock_Updater( 'x.xml', 'P_' );
		F2000CS_Test_Reflection::invoke( $updater, 'maybe_republish_product', array( $this->fake_product( 43, 'draft' ) ) );

		$this->assertSame( array( array( 'ID' => 43, 'post_status' => 'private' ) ), F2000CS_Test_State::$updated_posts );
		$this->assertEmpty( get_post_meta( 43, XML_Stock_Updater::AUTO_DRAFT_FROM_META, true ) );
	}

	/**
	 * Drafting a vanished product remembers the status it had.
	 *
	 * @return void
	 */
	public function test_drafting_remembers_the_previous_status() {
		F2000CS_Test_State::$products[44] = new class() {
			public function get_type() {
				return 'simple';
			}

			public function get_status() {
				return 'private';
			}
		};

		$updater = new XML_Stock_Updater( 'x.xml', 'P_' );
		F2000CS_Test_Reflection::invoke( $updater, 'convert_missing_products_to_draft', array( array( (object) array( 'ID' => 44 ) ) ) );

		$this->assertSame( 'private', get_post_meta( 44, XML_Stock_Updater::AUTO_DRAFT_FROM_META, true ) );
	}

	/**
	 * Products an administrator drafted (no marker) are never published automatically.
	 *
	 * @return void
	 */
	public function test_does_not_republish_manually_drafted_or_published_products() {
		$updater = new XML_Stock_Updater( 'x.xml', 'P_' );

		$manual = F2000CS_Test_Reflection::invoke( $updater, 'maybe_republish_product', array( $this->fake_product( 7, 'draft' ) ) );
		update_post_meta( 8, XML_Stock_Updater::AUTO_DRAFT_META, 1700000000 );
		$live = F2000CS_Test_Reflection::invoke( $updater, 'maybe_republish_product', array( $this->fake_product( 8, 'publish' ) ) );

		$this->assertFalse( $manual );
		$this->assertFalse( $live );
		$this->assertSame( array(), F2000CS_Test_State::$updated_posts );
	}

	/**
	 * The behavior can be switched off with a filter.
	 *
	 * @return void
	 */
	public function test_republish_can_be_disabled_by_filter() {
		update_post_meta( 9, XML_Stock_Updater::AUTO_DRAFT_META, 1700000000 );
		add_filter( 'f2000cs_republish_returned_products', '__return_false' );

		$updater = new XML_Stock_Updater( 'x.xml', 'P_' );
		$result  = F2000CS_Test_Reflection::invoke( $updater, 'maybe_republish_product', array( $this->fake_product( 9, 'draft' ) ) );

		// Hooks are not reset between tests: do not leak the filter.
		remove_filter( 'f2000cs_republish_returned_products', '__return_false' );

		$this->assertFalse( $result );
		$this->assertSame( array(), F2000CS_Test_State::$updated_posts );
	}

	/**
	 * Missing-product detection reports SKUs present in the DB but absent
	 * from the XML feed (prefix-filtered).
	 *
	 * @return void
	 */
	public function test_missing_products_detection() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="AAA" available="true"><price>10</price></offer>' .
			'<offer id="BBB" available="true"><price>20</price></offer>' .
			'</offers></shop></yml_catalog>'
		);

		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );

		$GLOBALS['wpdb']->col_queue = array(
			array( 'SUP_ZZZ' ), // db_skus LIKE SUP_%
			array(),             // missing variation ids
		);
		$GLOBALS['wpdb']->results_queue = array( array() ); // missing product details

		$updater = new XML_Stock_Updater( $tmp, 'SUP_' );
		$updater->update_products_stock_status();

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}
		$all = implode( "\n", $texts );

		$this->assertStringContainsString( 'Зникли з вигрузки: 1', $all, 'The short report counts products missing from the feed' );

		unlink( $tmp );
	}

	/**
	 * Run an update against feed contents and return the Telegram text.
	 *
	 * @param string $xml    Feed contents.
	 * @param string $prefix SKU prefix.
	 * @param array  $rows   Rows the "products with this prefix" query returns.
	 * @return string All Telegram messages.
	 */
	private function run_with_feed( string $xml, string $prefix, array $rows, bool $keep_managed = false ): string {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents( $tmp, $xml );

		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		$GLOBALS['wpdb']->results_queue = array( $rows );

		( new XML_Stock_Updater( $tmp, $prefix, false, array(), false, $keep_managed ) )->update_products_stock_status();
		unlink( $tmp );

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}

		return implode( "\n", $texts );
	}

	/**
	 * Rows as the DB query returns them.
	 *
	 * @return array<int,object>
	 */
	private function supplier_rows(): array {
		return array(
			(object) array( 'id' => 11, 'type' => 'product', 'parent' => 0 ),
			(object) array( 'id' => 12, 'type' => 'product_variation', 'parent' => 11 ),
		);
	}

	/**
	 * A truncated feed takes the supplier's products out of stock.
	 *
	 * @return void
	 */
	public function test_truncated_feed_sets_everything_out_of_stock() {
		update_post_meta( 11, '_stock_status', 'instock' );
		update_post_meta( 12, '_stock_status', 'instock' );

		$all = $this->run_with_feed(
			'<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer><offer id="2" avail',
			'SUP_',
			$this->supplier_rows()
		);

		$this->assertStringContainsString( '[ERROR]', $all );
		$this->assertSame( 'outofstock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'outofstock', get_post_meta( 12, '_stock_status', true ) );
		$this->assertStringNotContainsString( 'У вигрузці:', $all, 'No updates are applied from a broken feed' );
		$this->assertSame( array( array( 'Po.11' ) ), $this->purges, 'Products taken off sale are purged once' );
	}

	/**
	 * Products already out of stock are not rewritten or purged by a repeated broken feed.
	 *
	 * @return void
	 */
	public function test_repeated_broken_feed_leaves_out_of_stock_products_alone() {
		update_post_meta( 11, '_stock_status', 'outofstock' );
		update_post_meta( 12, '_stock_status', 'outofstock' );
		$this->purges = array();

		$this->run_with_feed(
			'<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer><offer id="2" avail',
			'SUP_',
			$this->supplier_rows()
		);

		$this->assertSame( array(), $this->purges, 'Nothing changed, so nothing is purged' );
		$this->assertSame( 'outofstock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'outofstock', get_post_meta( 12, '_stock_status', true ) );
	}

	/**
	 * A well-formed feed without offers is invalid as well.
	 *
	 * @return void
	 */
	public function test_feed_without_offers_sets_everything_out_of_stock() {
		update_post_meta( 11, '_stock_status', 'instock' );

		$all = $this->run_with_feed( '<?xml version="1.0"?><yml_catalog><shop><offers></offers></shop></yml_catalog>', 'SUP_', $this->supplier_rows() );

		$this->assertStringContainsString( 'немає жодної пропозиції', $all );
		$this->assertSame( 'outofstock', get_post_meta( 11, '_stock_status', true ) );
	}

	/**
	 * Without a SKU prefix the whole shop would be affected: nothing is changed.
	 *
	 * @return void
	 */
	public function test_invalid_feed_without_prefix_changes_nothing() {
		update_post_meta( 11, '_stock_status', 'instock' );

		$all = $this->run_with_feed( '<yml_catalog><shop>', '', $this->supplier_rows() );

		$this->assertStringContainsString( 'SKU-префікс не задано', $all );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
	}

	/**
	 * A valid feed never triggers the out-of-stock path.
	 *
	 * @return void
	 */
	public function test_valid_feed_keeps_statuses() {
		update_post_meta( 11, '_stock_status', 'instock' );

		$all = $this->run_with_feed(
			'<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>',
			'SUP_',
			array()
		);

		$this->assertStringContainsString( 'У вигрузці: 1', $all );
		$this->assertStringNotContainsString( '[ERROR]', $all );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
	}

	/**
	 * A WC_Product stand-in whose prices are read from post meta, like WC does.
	 *
	 * @param int $id Product ID.
	 * @return object
	 */
	private function meta_priced_product( int $id, int $parent_id = 0 ) {
		return new class( $id, $parent_id ) {
			/**
			 * Product ID.
			 *
			 * @var int
			 */
			private $id;

			/**
			 * Parent ID (a variation when not 0).
			 *
			 * @var int
			 */
			private $parent_id;

			/**
			 * @param int $id        Product ID.
			 * @param int $parent_id Parent ID.
			 */
			public function __construct( $id, $parent_id ) {
				$this->id        = $id;
				$this->parent_id = $parent_id;
			}

			/**
			 * @param string $type Type.
			 * @return bool
			 */
			public function is_type( $type ) {
				return ( $this->parent_id ? 'variation' : 'simple' ) === $type;
			}

			/**
			 * @return int
			 */
			public function get_parent_id() {
				return $this->parent_id;
			}

			/**
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * @return string
			 */
			public function get_regular_price() {
				return (string) get_post_meta( $this->id, '_regular_price', true );
			}

			/**
			 * @return string
			 */
			public function get_sale_price() {
				return (string) get_post_meta( $this->id, '_sale_price', true );
			}

			/**
			 * @return string
			 */
			public function get_status() {
				return 'publish';
			}

			/**
			 * @return string
			 */
			public function get_stock_status() {
				return (string) get_post_meta( $this->id, '_stock_status', true );
			}

			/**
			 * @return string
			 */
			public function get_type() {
				return $this->parent_id ? 'variation' : 'simple';
			}

			/**
			 * @return bool
			 */
			public function managing_stock() {
				return false;
			}
		};
	}

	/**
	 * When the supplier ends a promotion by restoring the old price, the sale ends too.
	 *
	 * @return void
	 */
	public function test_sale_ends_when_oldprice_disappears_and_price_returns_to_regular() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		$product = $this->meta_priced_product( 21 );

		// Run 1: promotion — price 80, oldprice 100.
		F2000CS_Test_Reflection::invoke( $updater, 'update_product_price', array( $product, 80, 100 ) );
		$this->assertSame( '100.00', get_post_meta( 21, '_regular_price', true ) );
		$this->assertSame( '80.00', get_post_meta( 21, '_sale_price', true ) );

		// Run 2: promotion over — price back to 100, no oldprice.
		$changed = F2000CS_Test_Reflection::invoke( $updater, 'update_product_price', array( $product, 100, 0 ) );

		$this->assertTrue( $changed );
		$this->assertSame( '', (string) get_post_meta( 21, '_sale_price', true ), 'The sale price must be removed' );
		$this->assertSame( '100.00', get_post_meta( 21, '_price', true ), 'The active price must be the regular price again' );
		$this->assertSame( '100.00', get_post_meta( 21, '_regular_price', true ) );
	}

	/**
	 * With «ignore supplier discounts» the old price becomes the regular one and no sale is created.
	 *
	 * @return void
	 */
	public function test_ignore_discounts_uses_oldprice_as_regular_price() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><price>80</price><oldprice>100</oldprice></offer>' .
			'</offers></shop></yml_catalog>'
		);

		$updater = new XML_Stock_Updater( $tmp, '', false, array(), false, false, true );
		$updates = F2000CS_Test_Reflection::invoke( $updater, 'extract_data_from_xml' );

		unlink( $tmp );

		$this->assertEqualsWithDelta( 100.0, $updates['1']['price'], 0.001, 'The old price is the price to charge' );
		$this->assertEqualsWithDelta( 0.0, $updates['1']['old_price'], 0.001, 'No sale is left to write' );
	}

	/**
	 * The price adjustment is applied to the old price, which becomes the regular price.
	 *
	 * @return void
	 */
	public function test_ignore_discounts_applies_adjustment_to_oldprice() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><price>80</price><oldprice>100</oldprice></offer>' .
			'</offers></shop></yml_catalog>'
		);

		$updater = new XML_Stock_Updater( $tmp, '', false, array( 'type' => 'markup', 'value' => 10 ), false, false, true );
		$updates = F2000CS_Test_Reflection::invoke( $updater, 'extract_data_from_xml' );

		unlink( $tmp );

		$this->assertEqualsWithDelta( 110.0, $updates['1']['price'], 0.001, 'Markup is calculated from the old price' );
		$this->assertEqualsWithDelta( 0.0, $updates['1']['old_price'], 0.001 );
	}

	/**
	 * A malformed offer without a current price never borrows the old price.
	 *
	 * @return void
	 */
	public function test_ignore_discounts_keeps_zero_price_offers_untouched() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><price>0</price><oldprice>100</oldprice></offer>' .
			'</offers></shop></yml_catalog>'
		);

		$updater = new XML_Stock_Updater( $tmp, '', false, array(), false, false, true );
		$updates = F2000CS_Test_Reflection::invoke( $updater, 'extract_data_from_xml' );

		unlink( $tmp );

		$this->assertEqualsWithDelta( 0.0, $updates['1']['price'], 0.001, 'Without a current price the offer is not written' );
		$this->assertEqualsWithDelta( 100.0, $updates['1']['old_price'], 0.001 );
	}

	/**
	 * The per-supplier option is wired through the stock updater factory.
	 *
	 * @return void
	 */
	public function test_supplier_option_ignore_discounts_runs_through_factory() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><price>80</price><oldprice>100</oldprice></offer>' .
			'</offers></shop></yml_catalog>'
		);

		update_option( 'f2000cs_ignore_discounts_1', '1' );
		update_post_meta( 50, '_regular_price', '100.00' );
		update_post_meta( 50, '_sale_price', '80.00' );
		update_post_meta( 50, '_price', '80.00' );
		update_post_meta( 50, '_stock_status', 'instock' );

		F2000CS_Test_State::$products[50] = $this->meta_priced_product( 50 );
		$GLOBALS['wpdb']->results_queue   = array( array( (object) array( 'sku' => '1', 'ID' => 50 ) ) );

		f2000cs_make_stock_updater( 1, $tmp )->update_products_stock_status();

		unlink( $tmp );

		$this->assertSame( '100.00', get_post_meta( 50, '_regular_price', true ) );
		$this->assertSame( '', (string) get_post_meta( 50, '_sale_price', true ), 'The supplier sale is gone' );
		$this->assertSame( '100.00', get_post_meta( 50, '_price', true ) );
	}

	/**
	 * A sale the owner scheduled in the product editor survives the discount-free sync.
	 *
	 * @return void
	 */
	public function test_ignore_discounts_keeps_the_owner_scheduled_sale() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0"?><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><price>80</price><oldprice>100</oldprice></offer>' .
			'</offers></shop></yml_catalog>'
		);

		update_option( 'f2000cs_ignore_discounts_1', '1' );
		update_post_meta( 51, '_regular_price', '100.00' );
		update_post_meta( 51, '_sale_price', '70.00' );
		update_post_meta( 51, '_price', '70.00' );
		update_post_meta( 51, '_sale_price_dates_to', (string) ( time() + DAY_IN_SECONDS ) );
		update_post_meta( 51, '_stock_status', 'instock' );

		F2000CS_Test_State::$products[51] = $this->meta_priced_product( 51 );
		$GLOBALS['wpdb']->results_queue   = array( array( (object) array( 'sku' => '1', 'ID' => 51 ) ) );

		f2000cs_make_stock_updater( 1, $tmp )->update_products_stock_status();

		unlink( $tmp );

		$this->assertSame( '70.00', get_post_meta( 51, '_sale_price', true ), 'The owner promotion is not replaced' );
		$this->assertSame( '70.00', get_post_meta( 51, '_price', true ) );
		$this->assertSame( '100.00', get_post_meta( 51, '_regular_price', true ) );
	}

	/**
	 * A supplier sale with dates (left from an import or an earlier run) is ended with its dates.
	 *
	 * @return void
	 */
	public function test_sale_end_clears_past_sale_dates() {
		update_post_meta( 23, '_regular_price', '100.00' );
		update_post_meta( 23, '_sale_price', '85.00' );
		update_post_meta( 23, '_price', '85.00' );
		update_post_meta( 23, '_sale_price_dates_from', (string) ( time() - 2 * DAY_IN_SECONDS ) );
		update_post_meta( 23, '_sale_price_dates_to', (string) ( time() - DAY_IN_SECONDS ) );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		$changed = F2000CS_Test_Reflection::invoke( $updater, 'update_product_price', array( $this->meta_priced_product( 23 ), 100, 0 ) );

		$this->assertTrue( $changed );
		$this->assertSame( '', (string) get_post_meta( 23, '_sale_price', true ) );
		$this->assertSame( '', (string) get_post_meta( 23, '_sale_price_dates_from', true ) );
		$this->assertSame( '', (string) get_post_meta( 23, '_sale_price_dates_to', true ) );
		$this->assertSame( '100.00', get_post_meta( 23, '_price', true ) );
	}

	/**
	 * A sale the owner scheduled with an end date ahead stays; only the regular price follows the feed.
	 *
	 * @return void
	 */
	public function test_owner_scheduled_sale_is_kept() {
		update_post_meta( 24, '_regular_price', '100.00' );
		update_post_meta( 24, '_sale_price', '70.00' );
		update_post_meta( 24, '_price', '70.00' );
		update_post_meta( 24, '_sale_price_dates_to', (string) ( time() + DAY_IN_SECONDS ) );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		$changed = F2000CS_Test_Reflection::invoke( $updater, 'update_product_price', array( $this->meta_priced_product( 24 ), 110, 0 ) );

		$this->assertTrue( $changed );
		$this->assertSame( '70.00', get_post_meta( 24, '_sale_price', true ) );
		$this->assertSame( '70.00', get_post_meta( 24, '_price', true ) );
		$this->assertSame( '110.00', get_post_meta( 24, '_regular_price', true ) );
	}

	/**
	 * A variation whose sale ended queues its parent for a price resync.
	 *
	 * @return void
	 */
	public function test_variation_price_change_queues_parent_sync() {
		update_post_meta( 25, '_regular_price', '100.00' );
		update_post_meta( 25, '_sale_price', '60.00' );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		F2000CS_Test_Reflection::invoke( $updater, 'update_product_price', array( $this->meta_priced_product( 25, 90 ), 100, 0 ) );

		$this->assertSame( array( 90 => true ), F2000CS_Test_Reflection::get( $updater, 'price_changed_parents' ) );
	}

	/**
	 * An offer matching a variable parent is skipped; the parent's stock status is recounted
	 * from its variations directly, without a product save and without queueing a resync.
	 *
	 * @return void
	 */
	public function test_offer_matching_variable_parent_recounts_its_stock() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		$parent  = new class() {
			public $saved = false;

			public function is_type( $type ) {
				return 'variable' === $type;
			}

			public function get_id() {
				return 77;
			}

			public function save() {
				$this->saved = true;
			}
		};
		$simple  = new class() {
			public function is_type( $type ) {
				return 'simple' === $type;
			}

			public function get_id() {
				return 78;
			}
		};

		update_post_meta( 77, '_stock_status', 'outofstock' );
		$GLOBALS['wpdb']->var_queue = array( 3 ); // Three variations in stock.

		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'skip_variable_parent', array( $parent ) ) );
		$this->assertSame( 'instock', get_post_meta( 77, '_stock_status', true ), 'The parent follows its variations' );
		$this->assertFalse( $parent->saved );
		$this->assertSame( array(), F2000CS_Test_Reflection::get( $updater, 'price_changed_parents' ), 'No product save is queued' );
		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'skip_variable_parent', array( $simple ) ) );
	}

	/**
	 * Queued parents are resynced through the global WooCommerce class (the updater lives in a namespace).
	 *
	 * @return void
	 */
	public function test_queued_parents_are_synced() {
		if ( ! class_exists( '\WC_Product_Variable' ) ) {
			eval( 'class WC_Product_Variable { public static $synced = array(); public static function sync( $id ) { self::$synced[] = $id; } }' );
		}
		\WC_Product_Variable::$synced = array();

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		F2000CS_Test_Reflection::set( $updater, 'price_changed_parents', array( 90 => true, 91 => true ) );
		F2000CS_Test_Reflection::invoke( $updater, 'sync_price_changed_parents' );

		$this->assertSame( array( 90, 91 ), \WC_Product_Variable::$synced );
		$this->assertSame( array(), F2000CS_Test_Reflection::get( $updater, 'price_changed_parents' ) );
	}

	/**
	 * The lookup row's «on sale» flag follows the sale price.
	 *
	 * @return void
	 */
	public function test_price_lookup_clears_onsale_flag() {
		update_post_meta( 26, '_regular_price', '100.00' );
		update_post_meta( 26, '_price', '100.00' );
		$GLOBALS['wpdb']->var_queue = array( 26 );

		f2000cs_sync_price_lookup( 26 );

		$this->assertSame( 0, $GLOBALS['wpdb']->last_update_data['onsale'] );

		update_post_meta( 26, '_sale_price', '80.00' );
		$GLOBALS['wpdb']->var_queue = array( 26 );

		f2000cs_sync_price_lookup( 26 );

		$this->assertSame( 1, $GLOBALS['wpdb']->last_update_data['onsale'] );
	}

	/**
	 * The stock lookup write is a single upsert, so an unchanged row never causes «Duplicate entry».
	 *
	 * @return void
	 */
	public function test_stock_lookup_is_upsert() {
		$GLOBALS['wpdb']->queries = array();

		f2000cs_sync_single_lookup_stock( 27, 'instock' );

		$this->assertCount( 1, $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $GLOBALS['wpdb']->queries[0] );
	}

	/**
	 * memory_limit -1 (WP-CLI) means no limit and is never lowered.
	 *
	 * @return void
	 */
	public function test_unlimited_memory_is_not_lowered() {
		$before = ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '-1' );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		F2000CS_Test_Reflection::invoke( $updater, 'increase_memory_limit' );
		$after = ini_get( 'memory_limit' );

		ini_set( 'memory_limit', $before );

		$this->assertSame( '-1', $after );
	}

	/**
	 * A run cut short by the time limit keeps its position instead of starting over.
	 *
	 * @return void
	 */
	public function test_interrupted_run_keeps_resume_position() {
		$url = 'http://shop.test/resume.xml';
		$key = 'f2000cs_resume_' . md5( $url );
		update_option( $key, 2 );

		$updater = new XML_Stock_Updater( $url, 'SUP_' );
		F2000CS_Test_Reflection::set( $updater, 'batch_size', 1 );
		F2000CS_Test_Reflection::set( $updater, 'max_execution_time', 1.0E-9 );

		$updates = array();
		foreach ( array( 'SUP_1', 'SUP_2', 'SUP_3', 'SUP_4' ) as $sku ) {
			$updates[ $sku ] = array( 'stock_status' => 'instock', 'price' => 10, 'old_price' => 0 );
		}

		F2000CS_Test_Reflection::invoke( $updater, 'process_updates_in_batches', array( $updates ) );
		$this->assertSame( 2, (int) get_option( $key ), 'Cut short before any batch: the next run starts from the same place' );

		F2000CS_Test_Reflection::set( $updater, 'max_execution_time', 0 );
		F2000CS_Test_Reflection::invoke( $updater, 'process_updates_in_batches', array( $updates ) );
		$this->assertFalse( get_option( $key ), 'A finished run clears the position' );
	}

	/**
	 * Without a sale and with an unchanged price nothing is written.
	 *
	 * @return void
	 */
	public function test_unchanged_regular_price_without_sale_writes_nothing() {
		update_post_meta( 22, '_regular_price', '100.00' );
		update_post_meta( 22, '_price', '100.00' );

		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_' );
		$changed = F2000CS_Test_Reflection::invoke( $updater, 'update_product_price', array( $this->meta_priced_product( 22 ), 100, 0 ) );

		$this->assertFalse( $changed );
	}

	/**
	 * Feeds with a DOCTYPE and a named entity (&nbsp;) in an offer are valid YML.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function entity_feeds(): array {
		$offers = '<shop><offers>'
			. '<offer id="1" available="true"><name>Куртка&nbsp;XL</name><price>10</price></offer>'
			. '<offer id="2" available="true"><price>20</price></offer>'
			. '</offers></shop></yml_catalog>';

		return array(
			'external shops.dtd' => array( '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE yml_catalog SYSTEM "shops.dtd"><yml_catalog date="2026-10-24">' . $offers ),
			'internal subset'    => array( '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE yml_catalog [<!ENTITY nbsp "&#160;">]><yml_catalog date="2026-10-24">' . $offers ),
		);
	}

	/**
	 * A named entity inside an offer must not make the whole feed "broken".
	 *
	 * @dataProvider entity_feeds
	 * @param string $xml Feed contents.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'entity_feeds' )]
	public function test_entity_in_offer_keeps_the_feed_valid( string $xml ) {
		update_post_meta( 11, '_stock_status', 'instock' );
		update_post_meta( 12, '_stock_status', 'instock' );

		$all = $this->run_with_feed( $xml, 'SUP_', array() );

		$this->assertStringNotContainsString( '[ERROR]', $all );
		$this->assertStringContainsString( 'У вигрузці: 2', $all, 'Both offers are read, including the one with &nbsp;' );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'instock', get_post_meta( 12, '_stock_status', true ) );
	}

	/**
	 * Run an update against a feed URL that cannot be fetched at all.
	 *
	 * @param string $url  Unreachable feed location.
	 * @param array  $rows Rows the "products with this prefix" query returns.
	 * @return string All Telegram messages.
	 */
	private function run_unreachable( string $url, array $rows ): string {
		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		$GLOBALS['wpdb']->results_queue = array( $rows );

		( new XML_Stock_Updater( $url, 'SUP_' ) )->update_products_stock_status();

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}

		return implode( "\n", $texts );
	}

	/**
	 * A feed location that neither XMLReader nor the HTTP fallback can open.
	 *
	 * @return string
	 */
	private function unreachable_url(): string {
		return get_temp_dir() . 'f2000cs_unreachable-' . uniqid() . '.xml';
	}

	/**
	 * A download shorter than its Content-Length is a cut transfer: the feed counts as
	 * unreachable (stock kept), not as broken (everything out of stock).
	 *
	 * @return void
	 */
	public function test_short_download_is_an_unreachable_feed() {
		update_post_meta( 11, '_stock_status', 'instock' );
		update_post_meta( 12, '_stock_status', 'instock' );
		$url  = $this->unreachable_url();
		$body = '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer><offer id="2" avail';

		F2000CS_Test_State::$http_get_responses[ $url ] = array(
			'response' => array( 'code' => 200 ),
			'headers'  => array( 'Content-Length' => (string) ( strlen( $body ) + 5000 ) ),
			'body'     => $body,
		);

		$all = $this->run_unreachable( $url, $this->supplier_rows() );

		$this->assertStringContainsString( 'обірване завантаження', $all );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'instock', get_post_meta( 12, '_stock_status', true ) );
	}

	/**
	 * A compressed transfer is not compared with Content-Length (the length is of the
	 * compressed body), and a full download passes the check.
	 *
	 * @return void
	 */
	public function test_content_length_check_skips_compressed_and_full_downloads() {
		$body = '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>';

		foreach ( array(
			'gzip' => array( 'Content-Length' => '10', 'Content-Encoding' => 'gzip' ),
			'full' => array( 'Content-Length' => (string) strlen( $body ) ),
		) as $case => $headers ) {
			$url = $this->unreachable_url();

			F2000CS_Test_State::$http_get_responses[ $url ] = array(
				'response' => array( 'code' => 200 ),
				'headers'  => $headers,
				'body'     => $body,
			);

			$updater = new XML_Stock_Updater( $url, 'SUP_' );
			$ok      = F2000CS_Test_Reflection::invoke( $updater, 'prepare_feed_source' );

			$this->assertTrue( $ok, $case . ': the download is accepted' );
			$temp = F2000CS_Test_Reflection::get( $updater, 'feed_temp' );
			if ( $temp && file_exists( $temp ) ) {
				unlink( $temp );
			}
		}
	}

	/**
	 * A feed that cannot be downloaded keeps the current stock and only alerts.
	 *
	 * @return void
	 */
	public function test_unreachable_feed_keeps_stock_and_alerts() {
		update_post_meta( 11, '_stock_status', 'instock' );
		update_post_meta( 12, '_stock_status', 'instock' );
		$url = $this->unreachable_url();

		$all = $this->run_unreachable( $url, $this->supplier_rows() );

		$this->assertStringContainsString( 'недоступна', $all );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'instock', get_post_meta( 12, '_stock_status', true ) );
		$this->assertGreaterThan( 0, (int) get_option( 'f2000cs_feed_down_' . md5( $url ) ), 'The start of the outage is remembered' );
	}

	/**
	 * A feed that stays unreachable past the grace period takes the products off sale.
	 *
	 * @return void
	 */
	public function test_unreachable_feed_past_grace_takes_products_off_sale() {
		update_post_meta( 11, '_stock_status', 'instock' );
		update_post_meta( 12, '_stock_status', 'instock' );
		$url = $this->unreachable_url();
		update_option( 'f2000cs_feed_down_' . md5( $url ), time() - 13 * HOUR_IN_SECONDS );

		$this->run_unreachable( $url, $this->supplier_rows() );

		$this->assertSame( 'outofstock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'outofstock', get_post_meta( 12, '_stock_status', true ) );
	}

	/**
	 * A feed that is reachable again ends the outage.
	 *
	 * @return void
	 */
	public function test_valid_feed_clears_the_outage_mark() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents( $tmp, '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>' );
		update_option( 'f2000cs_feed_down_' . md5( $tmp ), time() - HOUR_IN_SECONDS );
		$GLOBALS['wpdb']->results_queue = array( array() );

		( new XML_Stock_Updater( $tmp, 'SUP_' ) )->update_products_stock_status();
		unlink( $tmp );

		$this->assertFalse( get_option( 'f2000cs_feed_down_' . md5( $tmp ) ) );
	}

	/**
	 * A product that manages its own stock keeps it on a broken feed while quantities are frozen:
	 * later valid runs do not write its status, so it could never come back.
	 *
	 * @return void
	 */
	public function test_broken_feed_keeps_managed_stock_when_quantities_are_frozen() {
		$managed = new class() {
			/**
			 * @return bool
			 */
			public function managing_stock() {
				return true;
			}
		};
		$plain   = new class() {
			/**
			 * @return bool
			 */
			public function managing_stock() {
				return false;
			}
		};

		F2000CS_Test_State::$products[31] = $managed;
		F2000CS_Test_State::$products[32] = $plain;
		update_post_meta( 31, '_stock_status', 'instock' );
		update_post_meta( 32, '_stock_status', 'instock' );

		$this->run_with_feed(
			'<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" avail',
			'SUP_',
			array(
				(object) array( 'id' => 31, 'type' => 'product', 'parent' => 0 ),
				(object) array( 'id' => 32, 'type' => 'product', 'parent' => 0 ),
			),
			true
		);

		$this->assertSame( 'instock', get_post_meta( 31, '_stock_status', true ), 'Managed stock is left to its quantity' );
		$this->assertSame( 'outofstock', get_post_meta( 32, '_stock_status', true ) );
	}

	/**
	 * The wp_tempnam() fallback file of a broken feed is removed by the finally block.
	 *
	 * @return void
	 */
	public function test_broken_feed_leaves_no_temp_file_behind() {
		$before = (array) glob( get_temp_dir() . 'f2000cs_*' );

		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		$GLOBALS['wpdb']->results_queue = array( $this->supplier_rows() );

		// A local path that cannot be opened: XMLReader falls back to the fetch + temp file path.
		$missing = get_temp_dir() . 'f2000cs_missing-' . uniqid() . '.xml';
		F2000CS_Test_State::$http_get_responses[ $missing ] = array(
			'response' => array( 'code' => 200 ),
			'body'     => '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer><offer id="2" avail',
		);

		( new XML_Stock_Updater( $missing, 'SUP_' ) )->update_products_stock_status();

		$leftover = array_values( array_diff( (array) glob( get_temp_dir() . 'f2000cs_*' ), $before ) );

		$this->assertSame( array(), $leftover, 'wp_tempnam() fallback files must be deleted in finally' );
	}

	/**
	 * Resource cleanup does not flush the shared/persistent object cache.
	 *
	 * @return void
	 */
	public function test_cleanup_resources_does_not_flush_the_shared_cache() {
		$updater = new XML_Stock_Updater( 'x.xml', 'SUP_' );

		F2000CS_Test_Reflection::invoke( $updater, 'cleanup_resources' );

		$this->assertSame( 0, F2000CS_Test_State::$cache_flush_calls, 'No global object-cache flush' );
		$this->assertSame( array(), F2000CS_Test_State::$cache_flushed_groups, 'No shared object-cache group is flushed' );
	}

	/**
	 * A run with no product changes must not purge anything.
	 *
	 * @return void
	 */
	public function test_unchanged_run_sends_no_purge() {
		update_post_meta( 11, '_stock_status', 'instock' );
		F2000CS_Test_State::$products[11] = $this->cache_product( 11, 'instock' );

		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents( $tmp, '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>' );
		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		$GLOBALS['wpdb']->results_queue = array( array( (object) array( 'sku' => 'SUP_1', 'ID' => 11 ) ) );

		( new XML_Stock_Updater( $tmp, 'SUP_', true ) )->update_products_stock_status();
		unlink( $tmp );

		$this->assertSame( array(), $this->purges, 'No change means no cache purge' );
	}

	/**
	 * A stock change purges only the product page; archives refresh by TTL.
	 *
	 * @return void
	 */
	public function test_stock_change_purges_only_the_product_page() {
		update_post_meta( 11, '_stock_status', 'outofstock' );
		F2000CS_Test_State::$products[11] = $this->cache_product( 11, 'outofstock' );

		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_' );
		file_put_contents( $tmp, '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>' );
		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		$GLOBALS['wpdb']->results_queue = array( array( (object) array( 'sku' => 'SUP_1', 'ID' => 11 ) ) );

		( new XML_Stock_Updater( $tmp, 'SUP_', true ) )->update_products_stock_status();
		unlink( $tmp );

		$this->assertSame( array( array( 'Po.11' ) ), $this->purges, 'One exact flush, no shop or archive tags' );
	}

	/**
	 * Resource cleanup frees the in-process (runtime) object cache so a long
	 * run does not hold every loaded product in memory until the end.
	 *
	 * @return void
	 */
	public function test_cleanup_resources_frees_the_runtime_cache() {
		$updater = new XML_Stock_Updater( 'x.xml', 'SUP_' );

		F2000CS_Test_Reflection::invoke( $updater, 'cleanup_resources' );

		$this->assertSame( 1, F2000CS_Test_State::$cache_runtime_flush_calls, 'cleanup_resources() must free the runtime cache' );
		$this->assertSame( 0, F2000CS_Test_State::$cache_flush_calls, 'Still no global object-cache flush' );
	}

	/**
	 * A stock run frees the runtime cache periodically while batches are
	 * processed, not only once at the end.
	 *
	 * @return void
	 */
	public function test_stock_run_frees_the_runtime_cache() {
		$this->run_with_feed(
			'<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>',
			'SUP_',
			array()
		);

		// Once for the first batch (every 10 batches) + once in cleanup_resources().
		$this->assertSame( 2, F2000CS_Test_State::$cache_runtime_flush_calls );
	}
	/**
	 * Run a full update against a remote URL served by the HTTP stub.
	 *
	 * @param string         $url      Feed URL.
	 * @param array|WP_Error $response Stubbed response.
	 * @param array          $rows     Rows the "products with this prefix" query returns.
	 * @return string All Telegram messages.
	 */
	private function run_remote( string $url, $response, array $rows = array() ): string {
		update_option( 'f2000cs_telegram_token_id', '123:abc' );
		update_option( 'f2000cs_telegram_user_ids', '111' );
		$GLOBALS['wpdb']->results_queue = array( $rows );

		if ( null !== $response ) {
			F2000CS_Test_State::$http_get_responses[ $url ] = $response;
		}

		( new XML_Stock_Updater( $url, 'SUP_' ) )->update_products_stock_status();

		$texts = array();
		foreach ( F2000CS_Test_State::$http_posts as $post ) {
			$texts[] = $post['args']['body']['text'];
		}

		return implode( "\n", $texts );
	}

	/**
	 * A remote feed is downloaded in full to a temp file, parsed from it, and the file is removed.
	 *
	 * @return void
	 */
	public function test_remote_feed_is_downloaded_then_parsed() {
		$before = (array) glob( get_temp_dir() . 'f2000cs_*' );

		$all = $this->run_remote(
			'https://supplier.test/feed.xml',
			array(
				'response' => array( 'code' => 200 ),
				'body'     => '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>',
			)
		);

		$this->assertStringContainsString( 'У вигрузці: 1', $all );
		$this->assertSame( array(), array_values( array_diff( (array) glob( get_temp_dir() . 'f2000cs_*' ), $before ) ), 'The downloaded copy is deleted' );
	}

	/**
	 * A download cut half way (curl error 18) is an unreachable feed: the stock stays,
	 * instead of a «truncated XML» that would take every product off sale.
	 *
	 * @return void
	 */
	public function test_cut_download_keeps_stock() {
		update_post_meta( 11, '_stock_status', 'instock' );
		update_post_meta( 12, '_stock_status', 'instock' );

		$all = $this->run_remote(
			'https://supplier.test/cut.xml',
			new WP_Error( 'http_request_failed', 'cURL error 18: transfer closed with 1048576 bytes remaining to read' ),
			$this->supplier_rows()
		);

		$this->assertStringContainsString( 'недоступна', $all );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
		$this->assertSame( 'instock', get_post_meta( 12, '_stock_status', true ) );
	}

	/**
	 * An HTTP error page is an unreachable feed too, not a broken one.
	 *
	 * @return void
	 */
	public function test_http_error_keeps_stock() {
		update_post_meta( 11, '_stock_status', 'instock' );

		$all = $this->run_remote(
			'https://supplier.test/503.xml',
			array(
				'response' => array( 'code' => 503 ),
				'body'     => '<html>Service Unavailable</html>',
			),
			$this->supplier_rows()
		);

		$this->assertStringContainsString( 'HTTP 503', $all );
		$this->assertSame( 'instock', get_post_meta( 11, '_stock_status', true ) );
	}

	/**
	 * A feed that suddenly lists far fewer offers than last time leaves the missing
	 * products alone for one run; the next run with the same size trusts it.
	 *
	 * @return void
	 */
	public function test_shrunk_feed_skips_missing_products_once() {
		$updater = new XML_Stock_Updater( 'https://supplier.test/feed.xml', 'SUP_' );

		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 1000 ) ), 'First run: nothing to compare with' );
		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 950 ) ), 'A normal change' );
		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 100 ) ), 'Less than half of the last run' );
		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 100 ) ), 'Same size again: the shrink is real' );
		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 1000 ) ), 'Growing back is fine' );
	}

	/**
	 * Small feeds are not guarded: a few offers can come and go.
	 *
	 * @return void
	 */
	public function test_small_feed_is_not_guarded() {
		$updater = new XML_Stock_Updater( 'https://supplier.test/small.xml', 'SUP_' );

		F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 20 ) );

		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'feed_shrank', array( 3 ) ) );
	}

	/**
	 * Two runs of the same feed never overlap: the second one stops at once.
	 *
	 * @return void
	 */
	public function test_parallel_run_of_the_same_feed_is_skipped() {
		$url = 'https://supplier.test/locked.xml';
		update_option( 'f2000cs_sync_lock_' . md5( $url ), time() );

		$all = $this->run_remote(
			$url,
			array(
				'response' => array( 'code' => 200 ),
				'body'     => '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>',
			)
		);

		$this->assertStringContainsString( 'вже виконується', $all );
		$this->assertStringNotContainsString( 'У вигрузці:', $all );
		$this->assertNotFalse( get_option( 'f2000cs_sync_lock_' . md5( $url ) ), 'The other run keeps its lock' );
	}

	/**
	 * A run releases only its own lock: when a newer run took the lock over (after the
	 * TTL), the old run's end leaves that lock alone.
	 *
	 * @return void
	 */
	public function test_run_releases_only_its_own_lock() {
		$updater = new XML_Stock_Updater( 'https://supplier.test/own-lock.xml', 'SUP_' );
		$option  = 'f2000cs_sync_lock_' . md5( 'https://supplier.test/own-lock.xml' );

		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'acquire_run_lock' ) );
		$this->assertStringContainsString( '|', (string) get_option( $option ), 'The lock holds «time|token»' );

		update_option( $option, time() . '|newer-run' );
		F2000CS_Test_Reflection::invoke( $updater, 'release_run_lock' );

		$this->assertSame( time() . '|newer-run', get_option( $option ), 'The newer run keeps its lock' );

		delete_option( $option );
		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'acquire_run_lock' ) );
		F2000CS_Test_Reflection::invoke( $updater, 'release_run_lock' );
		$this->assertFalse( get_option( $option ), 'Its own lock is released' );
	}

	/**
	 * A second updater of the same feed cannot take a fresh lock.
	 *
	 * @return void
	 */
	public function test_second_updater_cannot_take_a_held_lock() {
		$url = 'https://supplier.test/held.xml';
		$a   = new XML_Stock_Updater( $url, 'SUP_' );
		$b   = new XML_Stock_Updater( $url, 'SUP_' );

		$this->assertTrue( F2000CS_Test_Reflection::invoke( $a, 'acquire_run_lock' ) );
		$this->assertFalse( F2000CS_Test_Reflection::invoke( $b, 'acquire_run_lock' ) );

		F2000CS_Test_Reflection::invoke( $b, 'release_run_lock' );
		$this->assertNotFalse( get_option( 'f2000cs_sync_lock_' . md5( $url ) ), 'The run without the lock releases nothing' );

		F2000CS_Test_Reflection::invoke( $a, 'release_run_lock' );
	}

	/**
	 * A lock left by a run that died long ago is taken over; the run releases it at the end.
	 *
	 * @return void
	 */
	public function test_stale_lock_is_taken_over_and_released() {
		$url = 'https://supplier.test/stale.xml';
		update_option( 'f2000cs_sync_lock_' . md5( $url ), time() - 3 * HOUR_IN_SECONDS );

		$all = $this->run_remote(
			$url,
			array(
				'response' => array( 'code' => 200 ),
				'body'     => '<?xml version="1.0"?><yml_catalog><shop><offers><offer id="1" available="true"><price>10</price></offer></offers></shop></yml_catalog>',
			)
		);

		$this->assertStringContainsString( 'У вигрузці: 1', $all );
		$this->assertFalse( get_option( 'f2000cs_sync_lock_' . md5( $url ) ), 'Released after the run' );
	}
	/**
	 * A WC_Product stand-in for the cache-invalidation tests.
	 *
	 * @param int    $id           Product ID.
	 * @param string $stock_status Current stock status.
	 * @return object
	 */
	private function cache_product( int $id, string $stock_status ) {
		return new class( $id, $stock_status ) {
			/**
			 * Product ID.
			 *
			 * @var int
			 */
			private $id;

			/**
			 * Current stock status.
			 *
			 * @var string
			 */
			private $stock_status;

			/**
			 * @param int    $id           Product ID.
			 * @param string $stock_status Stock status.
			 */
			public function __construct( $id, $stock_status ) {
				$this->id           = (int) $id;
				$this->stock_status = (string) $stock_status;
			}

			/**
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * @return string
			 */
			public function get_status() {
				return 'publish';
			}

			/**
			 * @return string
			 */
			public function get_type() {
				return 'simple';
			}

			/**
			 * @param string $type Type.
			 * @return bool
			 */
			public function is_type( $type ) {
				return 'simple' === $type;
			}

			/**
			 * @return string
			 */
			public function get_stock_status() {
				return $this->stock_status;
			}
		};
	}

	/**
	 * A WC_Product stand-in for quantity writes: reads stock props from post meta and
	 * fails the test if save() is called (save() fires every product hook on the site).
	 *
	 * @param int $id Product ID.
	 * @return object
	 */
	private function quantity_product( int $id ) {
		return new class( $id ) {
			public $saved = false;
			private $id;

			public function __construct( $id ) {
				$this->id = $id;
			}

			public function get_id() {
				return $this->id;
			}

			public function get_manage_stock() {
				return 'yes' === get_post_meta( $this->id, '_manage_stock', true );
			}

			public function get_stock_quantity() {
				$v = get_post_meta( $this->id, '_stock', true );

				return '' === $v ? null : (int) $v;
			}

			public function save() {
				$this->saved = true;
			}
		};
	}

	/**
	 * The supplier quantity is written straight to the stock meta, without WC_Product::save().
	 *
	 * @return void
	 */
	public function test_quantity_is_written_without_saving_the_product() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_', false, array(), true );
		$product = $this->quantity_product( 41 );

		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'update_product_quantity', array( $product, 36 ) ) );
		$this->assertSame( 'yes', get_post_meta( 41, '_manage_stock', true ) );
		$this->assertSame( '36', (string) get_post_meta( 41, '_stock', true ) );
		$this->assertFalse( $product->saved, 'No save(): other plugins must not see 14 000 product updates' );

		$this->assertFalse( F2000CS_Test_Reflection::invoke( $updater, 'update_product_quantity', array( $product, 36 ) ), 'Same quantity: nothing written' );
		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'update_product_quantity', array( $product, -2 ) ) );
		$this->assertSame( '0', (string) get_post_meta( 41, '_stock', true ), 'Never negative' );
	}

	/**
	 * A quantity-only change must not purge the shop or category archives.
	 *
	 * @return void
	 */
	public function test_quantity_change_purges_only_the_product_page() {
		$updater = new XML_Stock_Updater( 'http://shop.test/feed.xml', 'SUP_', false, array(), true );
		$product = $this->quantity_product( 41 );

		update_post_meta( 41, '_manage_stock', 'yes' );
		update_post_meta( 41, '_stock', '5' );

		$this->assertTrue( F2000CS_Test_Reflection::invoke( $updater, 'update_product_quantity', array( $product, 6 ) ) );
		$this->assertSame( array( array( 'Po.41' ) ), $this->purges );
	}
}
