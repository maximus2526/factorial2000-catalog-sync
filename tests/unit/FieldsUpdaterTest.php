<?php
/**
 * Fields_Updater tests (includes/parsers/class-fields-updater.php).
 *
 * Covers the field whitelist, constructor sanitization and per-offer update
 * dispatch decisions.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Fields_Updater;

if ( ! function_exists( 'wp_get_object_terms' ) ) {
	/**
	 * Stub: no terms in the database.
	 *
	 * @return array
	 */
	function wp_get_object_terms() {
		return array();
	}
}

/**
 * Fields updater tests.
 */
final class F2000CS_Unit_FieldsUpdaterTest extends F2000CS_Unit_TestCase {

	/**
	 * Reset stub state before every test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
	}

	/**
	 * The whitelist covers every field exposed in the admin UI.
	 *
	 * @return void
	 */
	public function test_allowed_fields_whitelist() {
		$this->assertSame(
			array(
				'name',
				'description',
				'short_description',
				'tags',
				'price',
				'oldprice',
				'status',
				'stock_quantity',
				'images',
				'attributes',
				'categories',
				'vendorCode',
			),
			Fields_Updater::ALLOWED_FIELDS
		);
	}

	/**
	 * Constructor keeps only whitelisted fields.
	 *
	 * @return void
	 */
	public function test_constructor_filters_fields() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'name', 'price', 'hack', '' ) );

		$this->assertSame( array( 'name', 'price' ), F2000CS_Test_Reflection::get( $updater, 'fields' ) );
	}

	/**
	 * Duplicate and out-of-order whitelist entries are normalized.
	 *
	 * @return void
	 */
	public function test_constructor_deduplicates_fields() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'price', 'price', 'status' ) );

		$this->assertSame( array( 'price', 'status' ), F2000CS_Test_Reflection::get( $updater, 'fields' ) );
	}

	/**
	 * update_fields with an empty field list finishes immediately.
	 *
	 * @return void
	 */
	public function test_update_fields_empty_fields_finishes() {
		$updater = new Fields_Updater( 'missing-file.xml', 'P_', array() );

		$result = $updater->update_fields( 0, 10 );

		$this->assertTrue( $result['finished'] );
		$this->assertSame( 0, $result['processed'] );
		$this->assertSame( 0, $result['updated'] );
	}

	/**
	 * Offers without an id are skipped.
	 *
	 * @return void
	 */
	public function test_update_single_offer_skips_missing_id() {
		$updater  = new Fields_Updater( 'x.xml', 'P_', array( 'name' ) );
		$offer    = simplexml_load_string( '<offer available="true"><name>X</name></offer>' );

		$result = F2000CS_Test_Reflection::invoke( $updater, 'update_single_offer', array( $offer ) );

		$this->assertSame( 'skipped', $result );
	}

	/**
	 * Offers whose SKU does not exist in the database are marked not found.
	 *
	 * @return void
	 */
	public function test_update_single_offer_not_found() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'name' ) );
		$offer   = simplexml_load_string( '<offer id="NOPE" available="true"><name>X</name></offer>' );

		$result = F2000CS_Test_Reflection::invoke( $updater, 'update_single_offer', array( $offer ) );

		$this->assertSame( 'not_found', $result );
	}

	/**
	 * Attribute extraction collects <param> elements and vendor fallback.
	 *
	 * @return void
	 */
	public function test_extract_attributes() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'attributes' ) );
		$offer   = simplexml_load_string(
			'<offer id="1"><param name="Колір">Синій</param><param name="Розмір">42</param><vendor>Acme</vendor></offer>'
		);

		$attributes = F2000CS_Test_Reflection::invoke( $updater, 'extract_attributes', array( $offer ) );

		$this->assertSame( 'Синій', $attributes['Колір'] );
		$this->assertSame( '42', $attributes['Розмір'] );
		$this->assertSame( 'Acme', $attributes['Виробник'] );
	}

	/**
	 * Empty params and vendor are skipped.
	 *
	 * @return void
	 */
	public function test_extract_attributes_skips_empty() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'attributes' ) );
		$offer   = simplexml_load_string( '<offer id="1"><param name=""></param><param name="X"></param></offer>' );

		$attributes = F2000CS_Test_Reflection::invoke( $updater, 'extract_attributes', array( $offer ) );

		$this->assertSame( array(), $attributes );
	}

	/**
	 * update_tags announces the offer's Prom.ua keywords by language, trimmed.
	 *
	 * @return void
	 */
	public function test_update_tags_announces_keywords_by_language() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'tags' ) );
		$offer   = simplexml_load_string( '<offer id="1"><keywords>  куртка, зима  </keywords><keywords_ua>куртка, зима</keywords_ua></offer>' );

		$seen     = array();
		$listener = static function ( $product_id, $by_lang ) use ( &$seen ) {
			$seen[] = array( $product_id, $by_lang );
		};
		add_action( 'f2000cs_offer_keywords', $listener, 10, 2 );

		F2000CS_Test_Reflection::invoke( $updater, 'update_tags', array( 42, $offer ) );

		remove_filter( 'f2000cs_offer_keywords', $listener, 10 );

		$this->assertSame(
			array(
				array( 42, array( 'ru' => 'куртка, зима', 'uk' => 'куртка, зима' ) ),
			),
			$seen
		);
	}

	/**
	 * A language without keywords is left out of the announcement.
	 *
	 * @return void
	 */
	public function test_update_tags_announces_only_present_languages() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'tags' ) );
		$offer   = simplexml_load_string( '<offer id="1"><keywords>a, b</keywords><keywords_ua> </keywords_ua></offer>' );

		$seen     = array();
		$listener = static function ( $product_id, $by_lang ) use ( &$seen ) {
			$seen[] = array( $product_id, $by_lang );
		};
		add_action( 'f2000cs_offer_keywords', $listener, 10, 2 );

		F2000CS_Test_Reflection::invoke( $updater, 'update_tags', array( 7, $offer ) );

		remove_filter( 'f2000cs_offer_keywords', $listener, 10 );

		$this->assertSame(
			array(
				array( 7, array( 'ru' => 'a, b' ) ),
			),
			$seen
		);
	}

	/**
	 * An offer without any keywords never announces the action.
	 *
	 * @return void
	 */
	public function test_update_tags_does_not_announce_empty_keywords() {
		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'tags' ) );
		$offer   = simplexml_load_string( '<offer id="1"><keywords> </keywords><keywords_ua></keywords_ua></offer>' );

		$seen     = array();
		$listener = static function ( $product_id, $by_lang ) use ( &$seen ) {
			$seen[] = array( $product_id, $by_lang );
		};
		add_action( 'f2000cs_offer_keywords', $listener, 10, 2 );

		F2000CS_Test_Reflection::invoke( $updater, 'update_tags', array( 1, $offer ) );

		remove_filter( 'f2000cs_offer_keywords', $listener, 10 );

		$this->assertSame( array(), $seen );
	}

	/**
	 * The currencies fallback temp file is removed by the finally block.
	 *
	 * @return void
	 */
	public function test_load_currencies_leaves_no_temp_file_behind() {
		$before = (array) glob( get_temp_dir() . 'f2000cs_*' );

		$missing = get_temp_dir() . 'f2000cs_missing-' . uniqid() . '.xml';
		F2000CS_Test_State::$http_get_responses[ $missing ] = array(
			'response' => array( 'code' => 200 ),
			'body'     => '<yml_catalog><shop><currencies><currency id="USD" rate="41.5"/></currencies></shop></yml_catalog>',
		);

		$updater    = new Fields_Updater( $missing, 'P_', array() );
		$currencies = F2000CS_Test_Reflection::invoke( $updater, 'load_currencies_from_xml' );

		$this->assertSame( 41.5, $currencies['USD'] ?? null );
		$this->assertSame(
			array(),
			array_values( array_diff( (array) glob( get_temp_dir() . 'f2000cs_*' ), $before ) ),
			'wp_tempnam() files must be deleted in finally'
		);
	}

	/**
	 * Quantity is written straight to stock meta without WC_Product::save().
	 *
	 * @return void
	 */
	public function test_stock_quantity_is_written_without_saving_the_product() {
		$product = new class() {
			/**
			 * Whether save() was called.
			 *
			 * @var bool
			 */
			public $saved = false;

			/**
			 * @return bool
			 */
			public function get_manage_stock() {
				return true;
			}

			/**
			 * @return int
			 */
			public function get_stock_quantity() {
				return 3;
			}

			/**
			 * @param bool $manage Manage stock.
			 * @return void
			 */
			public function set_manage_stock( $manage ) {
				unset( $manage );
			}

			/**
			 * @param int $quantity Quantity.
			 * @return void
			 */
			public function set_stock_quantity( $quantity ) {
				unset( $quantity );
			}

			/**
			 * @return void
			 */
			public function save() {
				$this->saved = true;
			}
		};

		F2000CS_Test_State::$products[42] = $product;
		update_post_meta( 42, '_manage_stock', 'yes' );
		update_post_meta( 42, '_stock', '3' );

		$updater = new Fields_Updater( 'x.xml', 'P_', array( 'stock_quantity' ) );
		$offer   = simplexml_load_string( '<offer id="1" available="true"><quantity_in_stock>7</quantity_in_stock></offer>' );

		$changed = F2000CS_Test_Reflection::invoke( $updater, 'update_stock_quantity', array( 42, $offer ) );

		$this->assertTrue( $changed );
		$this->assertFalse( $product->saved, 'No product save: it fires every product hook' );
		$this->assertSame( '7', get_post_meta( 42, '_stock', true ) );
	}

	/**
	 * An offer with &nbsp; in a shops.dtd feed is processed instead of crashing the batch.
	 *
	 * @return void
	 */
	public function test_update_fields_reads_offer_with_entity_under_shops_dtd() {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_fu_' );
		file_put_contents(
			$tmp,
			'<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE yml_catalog SYSTEM "shops.dtd"><yml_catalog><shop><offers>' .
			'<offer id="1" available="true"><name>Куртка&nbsp;XL</name><price>10</price></offer>' .
			'<offer id="2" available="true"><name>Куртка L</name><price>20</price></offer>' .
			'</offers></shop></yml_catalog>'
		);

		try {
			$result = ( new Fields_Updater( $tmp, 'P_', array( 'name' ) ) )->update_fields( 0, 10 );
		} finally {
			unlink( $tmp );
		}

		$this->assertSame( 2, $result['processed'] );
		$this->assertSame( 2, $result['not_found'] );
		$this->assertSame( 0, $result['skipped'] );
	}

	/**
	 * Product stub with managed stock.
	 *
	 * @param int    $quantity   Current quantity.
	 * @param string $backorders Backorders setting.
	 * @return object
	 */
	private function managed_product( int $quantity, string $backorders = 'no' ) {
		return new class( $quantity, $backorders ) {
			/** @var int */
			private $quantity;
			/** @var string */
			private $backorders;

			/**
			 * @param int    $quantity   Quantity.
			 * @param string $backorders Backorders.
			 */
			public function __construct( $quantity, $backorders ) {
				$this->quantity   = $quantity;
				$this->backorders = $backorders;
			}

			/** @return bool */
			public function get_manage_stock() {
				return true;
			}

			/** @return int */
			public function get_stock_quantity() {
				return $this->quantity;
			}

			/** @return string */
			public function get_backorders() {
				return $this->backorders;
			}
		};
	}

	/**
	 * The quantity field alone keeps the stock status in line with the quantity.
	 *
	 * @return void
	 */
	public function test_quantity_update_moves_the_stock_status() {
		$run = function ( int $old, string $status, int $new, array $fields = array( 'stock_quantity' ), string $backorders = 'no' ) {
			F2000CS_Test_State::$products[42] = $this->managed_product( $old, $backorders );
			update_post_meta( 42, '_stock_status', $status );
			$updater = new Fields_Updater( 'x.xml', 'P_', $fields );
			$offer   = simplexml_load_string( '<offer id="1" available="true"><quantity_in_stock>' . $new . '</quantity_in_stock></offer>' );
			$changed = F2000CS_Test_Reflection::invoke( $updater, 'update_stock_quantity', array( 42, $offer ) );

			return array( $changed, get_post_meta( 42, '_stock_status', true ) );
		};

		$this->assertSame( array( true, 'outofstock' ), $run( 3, 'instock', 0 ), 'Sold out' );
		$this->assertSame( array( true, 'instock' ), $run( 0, 'outofstock', 5 ), 'Restocked' );
		$this->assertSame( array( true, 'onbackorder' ), $run( 3, 'instock', 0, array( 'stock_quantity' ), 'notify' ), 'Backorders allowed' );
		$this->assertSame( array( true, 'outofstock' ), $run( 0, 'instock', 0 ), 'Left on sale with 0 by an earlier version' );
		$this->assertSame( array( false, 'outofstock' ), $run( 5, 'outofstock', 5 ), 'Same quantity: a status set elsewhere stays' );
		$this->assertSame( array( true, 'outofstock' ), $run( 0, 'outofstock', 5, array( 'status', 'stock_quantity' ) ), 'The status field follows «available»' );
	}
}
