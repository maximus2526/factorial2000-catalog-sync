<?php
/**
 * Marketplace module tests: text helpers, category tree, Prom feed rules,
 * registry / settings, storage and the chunked build job.
 *
 * The Prom logic is a port of wc_to_prom_yml.py and was verified against the
 * original tool on a 13k-row catalog (tests/integration/prom-golden-compare.php);
 * these tests pin the individual rules.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Marketplace_Category_Tree;
use F2000CS\Marketplace_Feed;
use F2000CS\Marketplace_Form;
use F2000CS\Marketplace_Job;
use F2000CS\Marketplace_Registry;
use F2000CS\Marketplace_Storage;
use F2000CS\Marketplace_Text;
use F2000CS\Marketplace_Unit_Source;
use F2000CS\Marketplace_WC_Source;
use F2000CS\Prom_Feed;
use F2000CS\Rozetka_Feed;
use F2000CS\Prom_Variations;

/**
 * In-memory unit source.
 */
final class F2000CS_Fake_Unit_Source implements Marketplace_Unit_Source {

	/**
	 * Units per phase.
	 *
	 * @var array<string, array<int, array>>
	 */
	private $by_phase;

	/**
	 * Constructor.
	 *
	 * @param array<string, array<int, array>> $by_phase Units per phase.
	 */
	public function __construct( array $by_phase ) {
		$this->by_phase = $by_phase;
	}

	/**
	 * Phases.
	 *
	 * @return array<int,string>
	 */
	public function phases(): array {
		return array_keys( $this->by_phase );
	}

	/**
	 * Page of units.
	 *
	 * @param string $phase  Phase.
	 * @param int    $offset Cursor (row index here).
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function fetch( string $phase, int $offset, int $limit ): array {
		$slice = array_slice( $this->by_phase[ $phase ], $offset, $limit );

		return array(
			'units' => $slice,
			'next'  => $offset + count( $slice ),
			'done'  => count( $slice ) < $limit,
		);
	}
}

/**
 * Source paged by an id cursor; some rows vanish after the first page is read.
 */
final class F2000CS_Fake_Cursor_Source implements Marketplace_Unit_Source {

	/**
	 * Product ids.
	 *
	 * @var array<int,int>
	 */
	public $ids;

	/**
	 * Ids removed after the first fetch.
	 *
	 * @var array<int,int>
	 */
	private $vanish;

	/**
	 * Ids handed out so far.
	 *
	 * @var array<int,int>
	 */
	public $seen = array();

	/**
	 * Constructor.
	 *
	 * @param array<int,int> $ids    Ids.
	 * @param array<int,int> $vanish Ids that disappear after the first page.
	 */
	public function __construct( array $ids, array $vanish ) {
		$this->ids    = $ids;
		$this->vanish = $vanish;
	}

	/**
	 * Phases.
	 *
	 * @return array<int,string>
	 */
	public function phases(): array {
		return array( 'simple' );
	}

	/**
	 * Page after the cursor.
	 *
	 * @param string $phase  Phase.
	 * @param int    $offset Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function fetch( string $phase, int $offset, int $limit ): array {
		$after = array();

		foreach ( $this->ids as $id ) {
			if ( $id > $offset ) {
				$after[] = $id;
			}
		}

		$page  = array_slice( $after, 0, $limit );
		$units = array();

		foreach ( $page as $id ) {
			$this->seen[] = $id;
			$units[]      = array(
				'kind' => 'simple',
				'row'  => array(
					'ID'            => (string) $id,
					'SKU'           => 'S' . $id,
					'Name'          => 'Товар ' . $id,
					'Published'     => '1',
					'In stock?'     => '1',
					'Regular price' => '10',
					'Categories'    => 'Одяг',
					'Images'        => 'https://shop.test/a.jpg',
				),
			);
		}

		$this->ids = array_values( array_diff( $this->ids, $this->vanish ) );

		return array(
			'units' => $units,
			'next'  => $page ? max( $page ) : $offset,
			'done'  => count( $page ) < $limit,
		);
	}
}

/**
 * Marketplace module tests.
 */
final class F2000CS_Unit_MarketplacePromFeedTest extends F2000CS_Unit_TestCase {

	/**
	 * Settings used by most tests.
	 *
	 * @var array<string,mixed>
	 */
	private $settings;

	/**
	 * Fresh state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Marketplace_Registry::reset();

		$this->settings = array(
			'shop_name'    => 'Shop',
			'company_name' => 'Shop Ltd',
			'site_url'     => 'https://shop.test',
			'currency'     => 'UAH',
			'max_pictures' => 10,
		);
	}

	/**
	 * Basic row of a simple product.
	 *
	 * @param array<string,string> $extra Overrides.
	 * @return array<string,string>
	 */
	private function simple_row( array $extra = array() ): array {
		return array_merge(
			array(
				'ID'            => '10',
				'Type'          => 'simple',
				'SKU'           => 'SKU-10',
				'Name'          => 'Куртка',
				'Published'     => '1',
				'Description'   => "<p>Тепла\nкуртка</p>",
				'In stock?'     => '1',
				'Regular price' => '1000',
				'Sale price'    => '',
				'Categories'    => 'Одяг > Куртки',
				'Images'        => 'https://shop.test/a.jpg, https://shop.test/b.jpg',
			),
			$extra
		);
	}

	/**
	 * Run one unit through the Prom feed.
	 *
	 * @param array                    $unit Unit.
	 * @param Marketplace_Category_Tree $tree Tree.
	 * @return array
	 */
	private function process( array $unit, ?Marketplace_Category_Tree $tree = null ): array {
		$tree = $tree ? $tree : new Marketplace_Category_Tree();

		return ( new Prom_Feed() )->process_unit( $unit, $tree, $this->settings );
	}

	// ---------------------------------------------------------------- text helpers

	/**
	 * Python-compatible helpers.
	 *
	 * @return void
	 */
	public function test_text_helpers() {
		$this->assertSame( 'a b', Marketplace_Text::clean( "\xC2\xA0 a b \t" ), 'NBSP is trimmed like Python str.strip()' );
		$this->assertSame( 1.5, Marketplace_Text::parse_float( '1,5' ) );
		$this->assertNull( Marketplace_Text::parse_float( 'abc' ) );
		$this->assertTrue( Marketplace_Text::parse_bool( 'TRUE' ) );
		$this->assertFalse( Marketplace_Text::parse_bool( '-1' ) );
		$this->assertSame( array( 'a,b', 'c' ), Marketplace_Text::split_escaped( 'a\\,b, c' ) );
		$this->assertSame( array( array( 'A', 'B' ), array( 'C' ) ), Marketplace_Text::parse_category_paths( 'A > B, C' ) );
		$this->assertSame( '120', Marketplace_Text::money( 120.0 ) );
		$this->assertSame( '120.50', Marketplace_Text::money( 120.5 ) );
		$this->assertSame( 'a &amp; b &lt;c&gt;', Marketplace_Text::xml_text( 'a & b <c>' ) );
		$this->assertSame( 'ab', Marketplace_Text::xml_safe( "a\x01b" ), 'Illegal XML control characters are dropped' );
		$this->assertSame( 'Tom&#x27;s', Marketplace_Text::html_escape( "Tom's" ) );
	}

	/**
	 * Sorting is stable and compares keys like Python tuples.
	 *
	 * @return void
	 */
	public function test_sorted_by_is_stable() {
		$items  = array( array( 'b', 1 ), array( 'a', 1 ), array( 'c', 0 ) );
		$sorted = Marketplace_Text::sorted_by(
			$items,
			static function ( $i ) {
				return array( $i[1] );
			}
		);

		$this->assertSame( array( array( 'c', 0 ), array( 'b', 1 ), array( 'a', 1 ) ), $sorted );
	}

	/**
	 * Size tokens sort like sizes, not alphabetically.
	 *
	 * @return void
	 */
	public function test_size_tokens_order() {
		$this->assertSame(
			array( '2XL', '3XL', 'S', 'M', 'L', 'XL' ),
			Prom_Variations::sorted_size_tokens( array( 'XL', 'S', '3XL', 'M', '2XL', 'L' ) ),
			'Numeric-prefixed XL sizes come first, then S < M < L < XL (rule of the Python tool)'
		);
		$this->assertSame( array( '36', '38', '40' ), Prom_Variations::sorted_size_tokens( array( '40', '36', '38' ) ) );
	}

	// ---------------------------------------------------------------- category tree

	/**
	 * Sequential ids, parents and a state round trip.
	 *
	 * @return void
	 */
	public function test_category_tree() {
		$tree = new Marketplace_Category_Tree();

		$this->assertSame( 2, $tree->add_paths( array( array( 'Одяг', 'Куртки' ) ) ) );
		$this->assertSame( 3, $tree->add_paths( array( array( 'Взуття' ) ) ) );
		$this->assertSame( 2, $tree->add_paths( array( array( 'Одяг', 'Куртки' ) ) ), 'Existing path reuses its id' );
		$this->assertNull( $tree->add_paths( array() ) );

		$restored = Marketplace_Category_Tree::from_array( $tree->to_array() );

		$this->assertSame( 3, $restored->count() );
		$this->assertSame( 0, $restored->broken_parents() );
		$this->assertSame( 4, $restored->add_paths( array( array( 'Одяг', 'Штани' ) ) ), 'Sequence continues after restore' );
		$this->assertStringContainsString( '<category id="2" parentId="1">Куртки</category>', $restored->to_xml() );
		$this->assertStringContainsString( '<category id="1">Одяг</category>', $restored->to_xml() );
	}

	/**
	 * Stable ids depend only on the path, not on the order categories were added.
	 *
	 * @return void
	 */
	public function test_stable_category_ids_are_order_independent() {
		$tree = new Marketplace_Category_Tree();
		$tree->use_stable_ids();

		$boots = $tree->add_paths( array( array( 'Взуття', 'Черевики зимові' ) ) );
		$women = $tree->add_paths( array( array( 'Жіночий одяг' ) ) );

		$this->assertIsInt( $boots );
		$this->assertGreaterThanOrEqual( 100000000, $boots );
		$this->assertLessThanOrEqual( 999999999, $boots );
		$this->assertNotSame( $boots, $women );
		$this->assertSame( $boots, $tree->add_paths( array( array( 'Взуття', 'Черевики зимові' ) ) ) );

		$other = new Marketplace_Category_Tree();
		$other->use_stable_ids();
		$other->add_paths( array( array( 'Жіночий одяг' ) ) );

		$this->assertSame(
			$boots,
			$other->add_paths( array( array( 'Взуття', 'Черевики зимові' ) ) ),
			'A new category does not shift the ids of the existing ones'
		);

		$restored = Marketplace_Category_Tree::from_array( $tree->to_array() );
		$restored->use_stable_ids();

		$this->assertSame( $boots, $restored->add_paths( array( array( 'Взуття', 'Черевики зимові' ) ) ) );
	}

	// ---------------------------------------------------------------- simple offers

	/**
	 * A simple product becomes a complete Prom offer.
	 *
	 * @return void
	 */
	public function test_simple_offer_xml() {
		$tree = new Marketplace_Category_Tree();
		$tree->use_stable_ids();
		$category_id = $tree->add_paths( array( array( 'Одяг', 'Куртки' ) ) );

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Brands' => 'Acme', 'GTIN, UPC, EAN, or ISBN' => '123', 'Meta: mpn' => 'SUP-1', 'Attribute 1 name' => 'Матеріал', 'Attribute 1 value(s)' => 'Бавовна', 'Attribute 1 visible' => '1' ) ) ), $tree );

		$this->assertSame( 1, $res['exported'] );
		$this->assertSame( 0, $res['skipped'] );

		$xml = $res['xml'];

		$this->assertStringContainsString( '<offer id="10" available="true">', $xml );
		$this->assertStringContainsString( '<price>1000</price>', $xml );
		$this->assertStringContainsString( '<categoryId>' . $category_id . '</categoryId>', $xml );
		$this->assertStringContainsString( '<vendorCode>SKU-10</vendorCode>', $xml );
		$this->assertStringContainsString( '<vendor>Acme</vendor>', $xml );
		$this->assertStringContainsString( '<mpn>SUP-1</mpn>', $xml );
		$this->assertStringContainsString( '<gtin>123</gtin>', $xml );
		$this->assertStringNotContainsString( '<barcode>', $xml, 'Prom treats <barcode> as an article alias' );
		$this->assertStringContainsString( '<picture>https://shop.test/b.jpg</picture>', $xml );
		$this->assertStringContainsString( '<param name="Матеріал">Бавовна</param>', $xml );
		$this->assertStringContainsString( '&lt;p&gt;Тепла куртка&lt;/p&gt;', $xml, 'Raw line breaks are folded out of the HTML description' );
		$this->assertStringNotContainsString( 'group_id', $xml );
		$this->assertStringNotContainsString( 'oldprice', $xml );

		$this->assertTrue( simplexml_load_string( '<offers>' . $xml . '</offers>' ) instanceof SimpleXMLElement, 'Offer XML is well-formed' );
	}

	/**
	 * Sale price becomes price + oldprice, but only for purchasable items.
	 *
	 * @return void
	 */
	public function test_sale_price_and_availability() {
		$sale = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Sale price' => '800' ) ) ) );

		$this->assertStringContainsString( '<price>800</price>', $sale['xml'] );
		$this->assertStringContainsString( '<oldprice>1000</oldprice>', $sale['xml'] );

		$out = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Sale price' => '800', 'In stock?' => '0', 'Stock' => '0' ) ) ) );

		$this->assertStringContainsString( 'available="false"', $out['xml'] );
		$this->assertStringNotContainsString( 'oldprice', $out['xml'], 'Prom rejects a discount on unavailable items' );

		$back = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'In stock?' => '0', 'Backorders allowed?' => 'notify' ) ) ) );

		$this->assertStringContainsString( 'available="true"', $back['xml'], 'Backorders count as available' );
	}

	/**
	 * Fake discount: the current price is sold and the old price is inflated by the percentage.
	 *
	 * @return void
	 */
	public function test_fake_discount_inflates_old_price() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '20';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );

		$this->assertStringContainsString( '<price>1000</price>', $res['xml'] );
		$this->assertStringContainsString( '<oldprice>1250</oldprice>', $res['xml'], 'Prom shows exactly −20 %: 1000 of 1250' );

		$this->settings['fake_discount_percent'] = '0';

		$plain = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );

		$this->assertStringNotContainsString( 'oldprice', $plain['xml'], 'No percentage, no fake discount' );

		$this->settings['fake_discount_percent'] = '20';

		$out = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'In stock?' => '0', 'Stock' => '0' ) ) ) );

		$this->assertStringNotContainsString( 'oldprice', $out['xml'], 'Prom rejects a discount on unavailable items' );
	}

	/**
	 * A fake discount starts from the price the site sells at now: an active sale
	 * price is the Prom price, and the real old price is replaced by the inflated one.
	 *
	 * @return void
	 */
	public function test_fake_discount_starts_from_current_sale_price() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '20';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Sale price' => '800' ) ) ) );

		$this->assertStringContainsString( '<price>800</price>', $res['xml'], 'Prom gets the current site price, not the regular (RRP) one' );
		$this->assertStringContainsString( '<oldprice>1000</oldprice>', $res['xml'], 'The fake old price is built on the current price: 800 is −20 % of 1000' );
	}

	/**
	 * Variations on sale: each offer gets its current price; the group shares the percentage.
	 *
	 * @return void
	 */
	public function test_fake_discount_on_group_uses_current_prices() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '10';

		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		foreach ( $unit['children'] as $i => $child ) {
			$unit['children'][ $i ]['Sale price'] = '200';
		}

		$res = $this->process( $unit );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$this->assertCount( 2, $xml->offer );

		foreach ( $xml->offer as $offer ) {
			$this->assertSame( '200', (string) $offer->price );
			$this->assertSame( '222.22', (string) $offer->oldprice );
		}
	}

	/**
	 * Without a fake discount the "regular price only" mode still sends the regular price.
	 *
	 * @return void
	 */
	public function test_regular_price_only_without_fake_discount_keeps_regular_price() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '0';
		$this->settings['fake_discount_spread']  = '';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Sale price' => '800' ) ) ) );

		$this->assertStringContainsString( '<price>1000</price>', $res['xml'] );
		$this->assertStringNotContainsString( 'oldprice', $res['xml'] );
	}

	/**
	 * A fake discount needs the "regular price only" mode; otherwise the real sale price wins.
	 *
	 * @return void
	 */
	public function test_fake_discount_ignored_without_regular_price_only() {
		$this->settings['fake_discount_percent'] = '20';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Sale price' => '800' ) ) ) );

		$this->assertStringContainsString( '<price>800</price>', $res['xml'] );
		$this->assertStringContainsString( '<oldprice>1000</oldprice>', $res['xml'], 'The real sale price is used unchanged' );
	}

	/**
	 * The fake discount applies to the main group offer and its variations.
	 *
	 * @return void
	 */
	public function test_fake_discount_on_group_offers() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '10';

		$res = $this->process( $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) ) );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$this->assertCount( 2, $xml->offer );
		$this->assertCount( 2, $xml->xpath( '//oldprice[text()="333.33"]' ) );

		foreach ( $xml->offer as $offer ) {
			$this->assertSame( '300', (string) $offer->price );
		}
	}

	/**
	 * A percentage list gives products different, stable fake discounts.
	 *
	 * @return void
	 */
	public function test_fake_discount_spread_varies_and_stays_stable() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '20';
		$this->settings['fake_discount_spread']  = '30, 40, 50';

		$ratios = array();

		for ( $i = 0; $i < 12; $i++ ) {
			$row = $this->simple_row(
				array(
					'ID'            => (string) ( 2000 + $i ),
					'SKU'           => 'SKU-' . ( 2000 + $i ),
					'Regular price' => '1000',
				)
			);

			$res = $this->process( array( 'kind' => 'simple', 'row' => $row ) );
			$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

			$ratio = round( 1 - (float) $xml->offer[0]->price / (float) $xml->offer[0]->oldprice, 2 );

			$this->assertContains( $ratio, array( 0.3, 0.4, 0.5 ) );
			$ratios[] = $ratio;
		}

		$this->assertGreaterThan( 1, count( array_unique( $ratios ) ), 'The spread gives products different percentages' );

		$again = $this->process( array( 'kind' => 'simple', 'row' => $row ) );
		$again = simplexml_load_string( '<offers>' . $again['xml'] . '</offers>' );

		$this->assertSame(
			$ratio,
			round( 1 - (float) $again->offer[0]->price / (float) $again->offer[0]->oldprice, 2 ),
			'The same product keeps its percentage on the next build'
		);
	}

	/**
	 * A group is one product on Prom, so its variations share one percentage.
	 *
	 * @return void
	 */
	public function test_fake_discount_spread_is_same_for_a_group() {
		$this->settings['regular_price_only']   = '1';
		$this->settings['fake_discount_spread'] = '30,40,50';

		$res = $this->process( $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) ) );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$this->assertCount( 2, $xml->offer );

		$ratio = round( 1 - (float) $xml->offer[0]->price / (float) $xml->offer[0]->oldprice, 2 );

		$this->assertContains( $ratio, array( 0.3, 0.4, 0.5 ) );

		foreach ( $xml->offer as $offer ) {
			$this->assertSame( $ratio, round( 1 - (float) $offer->price / (float) $offer->oldprice, 2 ) );
		}
	}

	/**
	 * An unusable spread list falls back to the fixed percentage.
	 *
	 * @return void
	 */
	public function test_fake_discount_spread_falls_back_to_fixed() {
		$this->settings['regular_price_only']    = '1';
		$this->settings['fake_discount_percent'] = '20';
		$this->settings['fake_discount_spread']  = 'abc';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );

		$this->assertStringContainsString( '<oldprice>1250</oldprice>', $res['xml'] );
	}

	/**
	 * The spread accepts the way shop owners write discounts: -30%, -40%, -50%.
	 *
	 * @return void
	 */
	public function test_fake_discount_spread_accepts_minus_and_percent_signs() {
		$this->settings['regular_price_only']   = '1';
		$this->settings['fake_discount_spread'] = '-30%, -40%, -50%';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$ratio = round( 1 - (float) $xml->offer[0]->price / (float) $xml->offer[0]->oldprice, 2 );

		$this->assertContains( $ratio, array( 0.3, 0.4, 0.5 ) );
	}

	/**
	 * The fake discount field is an opt-in number that only appears with regular-price-only mode.
	 *
	 * @return void
	 */
	public function test_fake_discount_field_is_conditional() {
		$field  = ( new Prom_Feed() )->fields()['fake_discount_percent'];
		$spread = ( new Prom_Feed() )->fields()['fake_discount_spread'];

		$this->assertSame( 'number', $field['type'] );
		$this->assertSame( '0', $field['default'] );
		$this->assertSame( 'regular_price_only', $field['show_if']['field'] );
		$this->assertSame( '1', $field['show_if']['value'] );

		$this->assertSame( 'text', $spread['type'] );
		$this->assertSame( 'regular_price_only', $spread['show_if']['field'] );
	}

	/**
	 * «Готово до відправки»: in_stock="true" only for offers that are really in stock.
	 *
	 * @return void
	 */
	public function test_ready_for_shipment_attribute() {
		$plain = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );

		$this->assertStringNotContainsString( 'in_stock=', $plain['xml'], 'The status is opt-in' );

		$this->settings['ready_for_shipment'] = '1';

		$in = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );

		$this->assertStringContainsString( '<offer id="10" available="true" in_stock="true">', $in['xml'] );

		$out = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'In stock?' => '0', 'Stock' => '0' ) ) ) );

		$this->assertStringContainsString( 'available="false"', $out['xml'] );
		$this->assertStringNotContainsString( 'in_stock=', $out['xml'] );

		$back = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'In stock?' => '0', 'Stock' => '0', 'Backorders allowed?' => 'notify' ) ) ) );

		$this->assertStringContainsString( 'available="true"', $back['xml'] );
		$this->assertStringNotContainsString( 'in_stock=', $back['xml'], 'Backorders are not ready for shipment' );
	}

	/**
	 * The main group offer follows the variation it represents, not the parent's stock flag.
	 *
	 * @return void
	 */
	public function test_ready_for_shipment_on_group_main_offer() {
		$this->settings['ready_for_shipment'] = '1';

		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		$unit['parent']['In stock?']       = '0';
		$unit['children'][1]['In stock?']  = '0';
		$unit['children'][1]['Stock']      = '0';

		$res = $this->process( $unit );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$ready = 0;

		foreach ( $xml->offer as $offer ) {
			if ( 'true' === (string) $offer['in_stock'] ) {
				++$ready;
			}
		}

		$this->assertSame( 1, $ready, 'Only the in-stock variation is ready for shipment' );
	}

	/**
	 * The main offer stays on the remembered variation even when it sold out.
	 *
	 * @return void
	 */
	public function test_main_offer_sticks_to_remembered_variation() {
		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );

		$unit['parent']['Meta: prom_main_variation'] = '101';
		$unit['children'][0]['In stock?']            = '0';
		$unit['children'][0]['Stock']                = '0';

		$res = $this->process( $unit );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$main = null;

		foreach ( $xml->offer as $offer ) {
			if ( '100' === (string) $offer['id'] ) {
				$main = $offer;
			}
		}

		$this->assertNotNull( $main );
		$this->assertSame( 'P-100-S', (string) $main->vendorCode, 'Main offer keeps size S' );
		$this->assertSame( 'false', (string) $main['available'], 'and takes S stock, not the group\'s' );
		$this->assertCount( 3, $xml->offer, 'M and L are exported as their own offers' );
	}

	/**
	 * The variation picked for the main offer is handed over with the result and stored
	 * on the parent only once the file is published.
	 *
	 * @return void
	 */
	public function test_main_offer_choice_is_remembered() {
		F2000CS_Test_State::$post_meta = array();

		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		$unit['parent']['Meta: prom_main_variation'] = '';

		$res  = $this->process( $unit );
		$xml  = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );
		$skus = array( 'P-100-S' => '101', 'P-100-M' => '102' );
		$main = '';

		foreach ( $xml->offer as $offer ) {
			if ( '100' === (string) $offer['id'] ) {
				$main = $skus[ (string) $offer->vendorCode ];
			}
		}

		$this->assertNotSame( '', $main );
		$this->assertSame( array( '100' => $main ), $res['publish_data'], 'The exported main variation is handed over' );
		$this->assertSame( array(), F2000CS_Test_State::$post_meta, 'Nothing is stored while building' );

		( new Prom_Feed() )->after_publish( $res['publish_data'] );

		$this->assertSame( $main, get_post_meta( 100, Marketplace_WC_Source::PROM_MAIN_VARIATION_META, true ), 'Stored once published' );

		// Without the column (not the WooCommerce source) nothing is handed over.
		unset( $unit['parent']['Meta: prom_main_variation'] );

		$this->assertSame( array(), $this->process( $unit )['publish_data'] );
	}

	/**
	 * Offers of a processed group keyed by offer id.
	 *
	 * @param array $res Result of process().
	 * @return array<string, array{vendor:string, available:string, params:array<string,string>}>
	 */
	private function offers_by_id( array $res ): array {
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );
		$out = array();

		foreach ( $xml->offer as $offer ) {
			$id = (string) $offer['id'];

			$this->assertArrayNotHasKey( $id, $out, 'Offer id ' . $id . ' is exported once' );

			$params = array();

			foreach ( $offer->param as $param ) {
				$params[ (string) $param['name'] ] = (string) $param;
			}

			$out[ $id ] = array(
				'vendor'    => (string) $offer->vendorCode,
				'available' => (string) $offer['available'],
				'params'    => $params,
			);
		}

		return $out;
	}

	/**
	 * Size param of an offer, whatever name the feed gives it.
	 *
	 * @param array{params:array<string,string>} $offer Offer.
	 * @return string
	 */
	private static function offer_size( array $offer ): string {
		foreach ( $offer['params'] as $name => $value ) {
			if ( false !== mb_stripos( $name, 'розмір' ) ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Group shaped like the rechovyk product BM_32993: the parent lists a size with no
	 * variation (M) and has maker and colour; the variations carry the size only.
	 *
	 * @return array
	 */
	private function supplier_group_unit(): array {
		$unit = $this->group_unit( array( 's1' => 'L', 's2' => 'XL', 's3' => 'XXL', 's4' => 'XXXL' ) );

		$unit['parent']['Attribute 1 value(s)'] = 'L, M, XL, XXL, XXXL';
		$unit['parent']['Attribute 2 name']     = 'Виробник';
		$unit['parent']['Attribute 2 value(s)'] = 'BuyMe';
		$unit['parent']['Attribute 2 visible']  = '1';
		$unit['parent']['Attribute 3 name']     = 'Колір';
		$unit['parent']['Attribute 3 value(s)'] = 'Чорний';
		$unit['parent']['Attribute 3 visible']  = '1';

		$unit['parent']['Meta: prom_main_variation'] = '';

		return $unit;
	}

	/**
	 * The rechovyk bug: L was the main offer on Prom, sold out, and the main offer moved to
	 * XXXL in stock; Prom kept showing L with XXXL's stock. Now the main offer stays L.
	 *
	 * @return void
	 */
	public function test_sold_out_main_size_does_not_hand_its_offer_to_another_size() {
		F2000CS_Test_State::$post_meta = array();

		$unit = $this->supplier_group_unit();

		$res   = $this->process( $unit );
		$first = $this->offers_by_id( $res );

		$this->assertSame( 'L', self::offer_size( $first['100'] ), 'All in stock: main offer is L' );
		$this->assertSame( array( '100' => '101' ), $res['publish_data'] );

		foreach ( array( 0, 1, 2 ) as $i ) {
			$unit['children'][ $i ]['In stock?'] = '0';
			$unit['children'][ $i ]['Stock']     = '0';
		}

		$unit['parent']['Meta: prom_main_variation'] = '101';

		$second = $this->offers_by_id( $this->process( $unit ) );

		$this->assertSame( 'L', self::offer_size( $second['100'] ), 'Main offer is still L' );
		$this->assertSame( 'P-100-s1', $second['100']['vendor'] );
		$this->assertSame( 'false', $second['100']['available'], 'L is sold out' );

		$by_size = array();

		foreach ( $second as $offer ) {
			$by_size[ self::offer_size( $offer ) ] = $offer['available'];
		}

		ksort( $by_size );
		$this->assertSame(
			array(
				'L'    => 'false',
				'XL'   => 'false',
				'XXL'  => 'false',
				'XXXL' => 'true',
			),
			$by_size,
			'Every size reports its own stock, each once'
		);
		$this->assert_each_variation_once( $second, $unit );
	}

	/**
	 * Every variation of a group is exported exactly once (as the main offer or on its own).
	 *
	 * @param array $offers Offers by id.
	 * @param array $unit   Group unit.
	 * @return void
	 */
	private function assert_each_variation_once( array $offers, array $unit ): void {
		$vendors = array_column( $offers, 'vendor' );
		$skus    = array_column( $unit['children'], 'SKU' );

		sort( $vendors );
		sort( $skus );

		$this->assertSame( $skus, $vendors, 'Each variation exported once' );
	}

	/**
	 * Main offer of the group: same size and SKU over runs while the stock moves.
	 *
	 * @return void
	 */
	public function test_main_offer_stays_on_its_size_when_stock_changes() {
		F2000CS_Test_State::$post_meta = array();

		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );

		$unit['parent']['Meta: prom_main_variation'] = '';

		$res   = $this->process( $unit );
		$first = $this->offers_by_id( $res );
		$size  = self::offer_size( $first['100'] );
		$vid   = (string) ( $res['publish_data']['100'] ?? '' );

		$this->assertNotSame( '', $vid, 'Choice stored on the first run' );
		$this->assertNotSame( '', $size );

		// That size sells out, the others stay: the old code moved the main offer to another size.
		$at = (int) $vid - 101;

		$unit['children'][ $at ]['In stock?']        = '0';
		$unit['children'][ $at ]['Stock']            = '0';
		$unit['parent']['Meta: prom_main_variation'] = $vid;

		$res    = $this->process( $unit );
		$second = $this->offers_by_id( $res );

		$this->assertSame( $size, self::offer_size( $second['100'] ), 'Main offer keeps its size' );
		$this->assertSame( $first['100']['vendor'], $second['100']['vendor'], 'and its SKU' );
		$this->assertSame( 'false', $second['100']['available'], 'and reports that size as sold out' );
		$this->assertSame( array(), $res['publish_data'], 'Nothing new to remember' );

		foreach ( $second as $id => $offer ) {
			if ( '100' !== (string) $id ) {
				$this->assertSame( 'true', $offer['available'], 'Other sizes keep their own stock' );
				$this->assertNotSame( $size, self::offer_size( $offer ), 'No other offer claims the main size' );
			}
		}

		$this->assert_each_variation_once( $second, $unit );

		// Back in stock later: still the same variation.
		$unit['children'][ $at ]['In stock?'] = '1';
		$unit['children'][ $at ]['Stock']     = '';

		$third = $this->offers_by_id( $this->process( $unit ) );

		$this->assertSame( $first['100']['vendor'], $third['100']['vendor'] );
		$this->assertSame( 'true', $third['100']['available'] );
	}

	/**
	 * A remembered variation that is gone (deleted, unpublished, or no longer one size):
	 * Prom still shows its size under the main offer, so the main offer goes out of stock
	 * instead of taking another size's stock.
	 *
	 * @return void
	 */
	public function test_remembered_variation_gone_marks_main_out_of_stock() {
		foreach ( array( 'deleted' => '999', 'unpublished' => '101', 'any size' => '101' ) as $label => $remembered ) {
			$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

			$unit['parent']['Meta: prom_main_variation'] = $remembered;

			if ( 'unpublished' === $label ) {
				$unit['children'][0]['Published'] = '0';
			} elseif ( 'any size' === $label ) {
				$unit['children'][0]['Attribute 1 value(s)'] = '';
				$unit['children'][0]['Name']                 = 'Футболка';
			} else {
				array_shift( $unit['children'] );
			}

			$res    = $this->process( $unit );
			$offers = $this->offers_by_id( $res );

			$this->assertArrayHasKey( '100', $offers, $label . ': main offer still exported' );
			$this->assertSame( 'false', $offers['100']['available'], $label . ': and out of stock' );
			$this->assertSame( 'P-100', $offers['100']['vendor'], $label . ': with no variation\'s SKU' );
			$this->assertSame( 'S, M', self::offer_size( $offers['100'] ), $label . ': claiming no single size' );
			$this->assertSame( 'true', $offers['102']['available'], $label . ': M keeps its own offer' );
			$this->assertSame( 'M', self::offer_size( $offers['102'] ) );
			$this->assertCount( 2, $offers, $label . ': nothing exported for S' );
			$this->assertSame( array(), $res['publish_data'], $label . ': the old choice stays' );
		}
	}

	/**
	 * No meta write when the stored choice is the one used.
	 *
	 * @return void
	 */
	public function test_main_offer_meta_not_rewritten_when_unchanged() {
		F2000CS_Test_State::$post_meta = array( '100:' . Marketplace_WC_Source::PROM_MAIN_VARIATION_META => 'sentinel' );

		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		$unit['parent']['Meta: prom_main_variation'] = '102';

		$offers = $this->offers_by_id( $this->process( $unit ) );

		$this->assertSame( 'P-100-M', $offers['100']['vendor'] );
		$this->assertSame( 'sentinel', get_post_meta( 100, Marketplace_WC_Source::PROM_MAIN_VARIATION_META, true ), 'Not written again' );
		$this->assertSame( array(), $this->process( $unit )['publish_data'] );
	}

	/**
	 * Remembered main among identical variations: the size stays, the one in stock carries it.
	 *
	 * @return void
	 */
	public function test_remembered_main_with_identical_variation_keeps_size() {
		F2000CS_Test_State::$post_meta = array();

		$unit = $this->group_unit( array( 'M1' => 'M', 'L' => 'L', 'M2' => 'M' ) );

		$unit['parent']['Meta: prom_main_variation'] = '101';
		$unit['children'][0]['In stock?']            = '0';
		$unit['children'][0]['Stock']                = '0';

		$offers = $this->offers_by_id( $this->process( $unit ) );

		$this->assertSame( 'M', self::offer_size( $offers['100'] ), 'Main offer stays M' );
		$this->assertSame( 'true', $offers['100']['available'], 'carried by the M in stock' );
		$this->assertCount( 2, $offers, 'Main M + L; the duplicate M is dropped' );
	}

	/**
	 * A remembered main offer carries its own characteristics, SKU and stock.
	 *
	 * @return void
	 */
	public function test_remembered_main_carries_its_own_params() {
		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );

		$unit['children'][2]['In stock?'] = '0';
		$unit['children'][2]['Stock']     = '0';

		foreach ( array( 101, 102, 103 ) as $vid ) {
			F2000CS_Test_State::$post_meta = array();

			$unit['parent']['Meta: prom_main_variation'] = (string) $vid;

			$offers = $this->offers_by_id( $this->process( $unit ) );
			$child  = $unit['children'][ $vid - 101 ];

			$this->assertSame( $child['Attribute 1 value(s)'], self::offer_size( $offers['100'] ), 'Size of ' . $vid );
			$this->assertSame( $child['SKU'], $offers['100']['vendor'] );
			$this->assertSame( '1' === $child['In stock?'] ? 'true' : 'false', $offers['100']['available'], 'Stock of ' . $vid );
			$this->assert_each_variation_once( $offers, $unit );
		}
	}

	/**
	 * Parent without the variation attribute: the group goes out as one offer with the stock
	 * of any variation. A remembered variation must not narrow it down to one size.
	 *
	 * @return void
	 */
	public function test_remembered_main_ignored_when_parent_has_no_axis() {
		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		foreach ( array( 'name', 'value(s)', 'visible' ) as $k ) {
			unset( $unit['parent'][ 'Attribute 1 ' . $k ] );
		}

		// M sold out, S in stock.
		$unit['children'][1]['In stock?'] = '0';
		$unit['children'][1]['Stock']     = '0';

		$before = $this->process( $unit );

		F2000CS_Test_State::$post_meta = array();

		$unit['parent']['Meta: prom_main_variation'] = '102';

		$after  = $this->process( $unit );
		$offers = $this->offers_by_id( $after );

		$this->assertSame( $before['xml'], $after['xml'], 'Same feed as without the column' );
		$this->assertSame( 'true', $offers['100']['available'], 'S is still for sale' );
		$this->assertSame( array(), F2000CS_Test_State::$post_meta, 'Nothing stored' );
	}

	/**
	 * Review finding: a variation with no size of its own (VT_27410 before its size was
	 * imported) was given the parent's smallest size and became the main offer: Prom showed
	 * XS with that variation's stock. Such a variation is left out; no size is made up.
	 *
	 * @return void
	 */
	public function test_variation_without_own_size_is_left_out_not_given_one() {
		$unit = $this->group_unit( array( 'XS' => 'XS', 'S' => 'S', 'M' => 'M', 'L' => 'L', 'XL' => 'XL' ) );

		$unit['parent']['Attribute 2 name']     = 'Колір';
		$unit['parent']['Attribute 2 value(s)'] = 'Чорний';
		$unit['parent']['Attribute 2 visible']  = '1';

		// 101: black, no size, in stock. 102: black S, sold out. The rest are gone.
		$unit['children'] = array_slice( $unit['children'], 0, 2 );

		foreach ( $unit['children'] as $i => $child ) {
			$unit['children'][ $i ]['Attribute 2 name']     = 'Колір';
			$unit['children'][ $i ]['Attribute 2 value(s)'] = 'Чорний';
			$unit['children'][ $i ]['Attribute 2 visible']  = '1';
		}

		$unit['children'][0]['Attribute 1 value(s)'] = '';
		$unit['children'][0]['Name']                 = 'Футболка - Чорний';
		$unit['children'][1]['In stock?']            = '0';
		$unit['children'][1]['Stock']                = '0';

		$res    = $this->process( $unit );
		$offers = $this->offers_by_id( $res );

		$this->assertSame( array( '100' ), array_map( 'strval', array_keys( $offers ) ), 'Only the main offer' );
		$this->assertSame( 'P-100-S', $offers['100']['vendor'], 'standing for S' );
		$this->assertSame( 'S', self::offer_size( $offers['100'] ) );
		$this->assertSame( 'false', $offers['100']['available'], 'with S stock' );
		$this->assertStringNotContainsString( '>XS<', $res['xml'], 'No XS is made up' );
		$this->assertSame( 1, $res['reasons']['variation_axis_unset']['count'] );
	}

	/**
	 * Review finding: a made-up size collided with a real sold-out one and the in-stock twin
	 * won, so the sold-out size was sold with another variation's stock.
	 *
	 * @return void
	 */
	public function test_sold_out_size_is_not_carried_by_a_variation_without_size() {
		$unit = $this->group_unit( array( 'XS' => 'XS', 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );

		$unit['parent']['Meta: prom_main_variation'] = '101';

		// 102 (S) sold out; 103 has no size and is in stock.
		$unit['children'][1]['In stock?']            = '0';
		$unit['children'][1]['Stock']                = '0';
		$unit['children'][2]['Attribute 1 value(s)'] = '';
		$unit['children'][2]['Name']                 = 'Футболка';

		$offers = $this->offers_by_id( $this->process( $unit ) );

		$this->assertSame( 'false', $offers['102']['available'], 'S is sold out' );
		$this->assertSame( 'P-100-S', $offers['102']['vendor'], 'and carried by S itself' );
		$this->assertArrayNotHasKey( '103', $offers );
		$this->assertNotContains( 'P-100-M', array_column( $offers, 'vendor' ) );

		foreach ( $offers as $offer ) {
			$this->assertSame( $offer['vendor'], 'P-100-' . self::offer_size( $offer ), 'Every offer shows its own size' );
		}
	}

	/**
	 * Review finding: an informational parent attribute ("Колір підошви: Білий, Чорний")
	 * became an axis and each variation got a made-up value of it.
	 *
	 * @return void
	 */
	public function test_parent_attribute_not_used_by_variations_is_no_axis() {
		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );

		$unit['parent']['Attribute 2 name']     = 'Колір підошви';
		$unit['parent']['Attribute 2 value(s)'] = 'Білий, Чорний';
		$unit['parent']['Attribute 2 visible']  = '1';
		$unit['parent']['Attribute 3 name']     = 'Колір';
		$unit['parent']['Attribute 3 value(s)'] = 'Оливковий';
		$unit['parent']['Attribute 3 visible']  = '1';

		$offers = $this->offers_by_id( $this->process( $unit ) );

		$this->assertCount( 3, $offers );
		$this->assertSame( 'Білий, Чорний', $offers['100']['params']['Колір підошви'], 'The main offer lists both, choosing none' );

		foreach ( $offers as $offer ) {
			$this->assertSame( 'Оливковий', $offer['params']['Колір'] ?? '', 'A single option is every variation\'s own' );
		}

		foreach ( $offers as $id => $offer ) {
			$this->assertSame( $offer['vendor'], 'P-100-' . self::offer_size( $offer ) );

			if ( '100' !== (string) $id ) {
				$this->assertArrayNotHasKey( 'Колір підошви', $offer['params'], 'Not made up per variation' );
			}
		}
	}

	/**
	 * Rechovyk group 142399: the parent lists sizes, its variations carry only a colour.
	 * The remembered main (wolf grey, sold out) has wolf grey twins in stock, which are
	 * other sizes nobody knows: the main offer must not take their stock, and they are
	 * not offered as any size.
	 *
	 * @return void
	 */
	public function test_main_offer_never_takes_the_stock_of_a_twin_of_unknown_size() {
		$unit = $this->group_unit( array( 'g1' => 'S', 'g2' => 'M', 'k1' => 'L' ) );

		$unit['parent']['Attribute 1 value(s)'] = 'S, M, L, XL';
		$unit['parent']['Attribute 2 name']     = 'Колір';
		$unit['parent']['Attribute 2 value(s)'] = 'Вовчий сірий, Койот';
		$unit['parent']['Attribute 2 visible']  = '1';

		$unit['parent']['Meta: prom_main_variation'] = '101';

		foreach ( array( 'Вовчий сірий', 'Вовчий сірий', 'Койот' ) as $i => $color ) {
			unset( $unit['children'][ $i ]['Attribute 1 name'], $unit['children'][ $i ]['Attribute 1 value(s)'], $unit['children'][ $i ]['Attribute 1 visible'] );

			$unit['children'][ $i ]['Attribute 2 name']     = 'Колір';
			$unit['children'][ $i ]['Attribute 2 value(s)'] = $color;
			$unit['children'][ $i ]['Attribute 2 visible']  = '1';
			$unit['children'][ $i ]['Name']                 = 'Футболка - ' . $color;
		}

		$unit['children'][0]['In stock?'] = '0';
		$unit['children'][0]['Stock']     = '0';

		$res    = $this->process( $unit );
		$offers = $this->offers_by_id( $res );

		$this->assertSame( 'false', $offers['100']['available'], 'Main offer out of stock, not carried by its twin' );
		$this->assertSame( 'P-100', $offers['100']['vendor'] );
		$this->assertArrayNotHasKey( '102', $offers, 'The twin is no definite size' );
		$this->assertSame( 'true', $offers['103']['available'], 'The only coyote one is told apart by its colour' );
		$this->assertSame( 2, $res['reasons']['variations_untold']['count'] );

		// Same group once the sizes are on the variations: the twin is a size of its own.
		foreach ( array( 'S', 'M', 'L' ) as $i => $size ) {
			$unit['children'][ $i ]['Attribute 1 name']     = 'Розмір';
			$unit['children'][ $i ]['Attribute 1 value(s)'] = $size;
			$unit['children'][ $i ]['Attribute 1 visible']  = '1';
		}

		$offers = $this->offers_by_id( $this->process( $unit ) );

		$this->assertSame( 'P-100-g1', $offers['100']['vendor'] );
		$this->assertSame( 'false', $offers['100']['available'], 'S is sold out' );
		$this->assertSame( 'true', $offers['102']['available'], 'M keeps its own stock' );
		$this->assertSame( 'M', self::offer_size( $offers['102'] ) );
	}

	/**
	 * Review finding: WooCommerce's is_in_stock() is true on backorder. The stock status
	 * decides: on backorder the item can be ordered but is not in stock.
	 *
	 * @return void
	 */
	public function test_backorder_is_not_in_stock() {
		$row = $this->simple_row(
			array(
				'In stock?'           => '1',
				'Stock status'        => 'onbackorder',
				'Stock'               => '0',
				'Backorders allowed?' => '1',
			)
		);

		$this->assertFalse( Prom_Feed::row_in_stock( $row ) );
		$this->assertTrue( Prom_Feed::row_available( $row ), 'Still for order' );
		$this->assertTrue( Prom_Feed::row_in_stock( array( 'Stock status' => 'instock' ) ) );
		$this->assertFalse( Prom_Feed::row_in_stock( array( 'Stock status' => 'outofstock', 'In stock?' => '1' ) ) );

		$this->settings['ready_for_shipment'] = '1';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $row ) );

		$this->assertStringContainsString( 'available="true"', $res['xml'] );
		$this->assertStringNotContainsString( 'in_stock=', $res['xml'], 'Not ready for shipment' );
	}

	/**
	 * Review finding: the main offer's choice was stored while building, so a build that is
	 * never published tied it to a variation Prom had not received.
	 *
	 * @return void
	 */
	public function test_main_variation_stored_only_when_published() {
		$this->enable_pro();
		F2000CS_Test_State::$post_meta = array();

		$group = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		$group['parent']['Meta: prom_main_variation'] = '';

		$simple = function ( int $count ): array {
			$units = array();

			for ( $i = 1; $i <= $count; $i++ ) {
				$units[] = array(
					'kind' => 'simple',
					'row'  => $this->simple_row(
						array(
							'ID'  => (string) $i,
							'SKU' => 'S' . $i,
						)
					),
				);
			}

			return $units;
		};

		$this->assertSame( 'done', Marketplace_Job::run( 'prom', 30, new F2000CS_Fake_Unit_Source( array( 'simple' => $simple( 20 ) ) ) )['status'] );

		$bad = Marketplace_Job::run(
			'prom',
			30,
			new F2000CS_Fake_Unit_Source(
				array(
					'simple'   => $simple( 1 ),
					'variable' => array( $group ),
				)
			)
		);

		$this->assertSame( 'error', $bad['status'], 'Collapsed build is not published' );
		$this->assertSame( '', get_post_meta( 100, Marketplace_WC_Source::PROM_MAIN_VARIATION_META, true ), 'so nothing is stored' );

		$ok = Marketplace_Job::run(
			'prom',
			30,
			new F2000CS_Fake_Unit_Source(
				array(
					'simple'   => $simple( 20 ),
					'variable' => array( $group ),
				)
			)
		);

		$this->assertSame( 'done', $ok['status'] );
		$this->assertSame( '101', get_post_meta( 100, Marketplace_WC_Source::PROM_MAIN_VARIATION_META, true ), 'Stored once published' );
	}

	/**
	 * Without the column (another source) the pick works as before and nothing is stored.
	 *
	 * @return void
	 */
	public function test_main_offer_pick_without_column_is_unchanged() {
		F2000CS_Test_State::$post_meta = array();

		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );

		$unit['children'][0]['In stock?'] = '0';
		$unit['children'][0]['Stock']     = '0';

		$offers = $this->offers_by_id( $this->process( $unit ) );
		$stock  = array_column( $unit['children'], 'In stock?', 'SKU' );

		$this->assertSame( '1' === $stock[ $offers['100']['vendor'] ] ? 'true' : 'false', $offers['100']['available'], 'Main offer reports its own size' );
		$this->assert_each_variation_once( $offers, $unit );
		$this->assertSame( array(), F2000CS_Test_State::$post_meta, 'Nothing stored' );
	}

	/**
	 * Offers Prom cannot accept are skipped and counted.
	 *
	 * @return void
	 */
	public function test_skipped_rows() {
		foreach ( array(
			'no price'    => array( 'Regular price' => '' ),
			'no images'   => array( 'Images' => '' ),
			'no category' => array( 'Categories' => '' ),
			'no name'     => array( 'Name' => '' ),
			'unpublished' => array( 'Published' => '0' ),
		) as $label => $override ) {
			$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( $override ) ) );

			$this->assertSame( 0, $res['exported'], $label );
			$this->assertSame( 1, $res['skipped'], $label );
			$this->assertSame( '', $res['xml'], $label );
		}

		$this->settings['include_unpublished'] = '1';
		$res                                   = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Published' => '0' ) ) ) );

		$this->assertSame( 1, $res['exported'], 'include_unpublished exports drafts' );
	}

	/**
	 * Description fallback, vendor aliases / default and portal category rules.
	 *
	 * @return void
	 */
	public function test_description_vendor_and_portal_rules() {
		$this->settings['description_fallback_snippet'] = "Деталі в характеристиках";
		$this->settings['default_vendor']               = 'Власне виробництво';
		$this->settings['vendor_aliases']               = "acme=ACME Ukraine";
		$this->settings['portal_category_rules']        = "одяг>куртки=555\nвзуття=777";
		$this->settings['default_portal_category_id']   = '999';

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Description' => '<p> </p>', 'Brands' => 'Acme' ) ) ) );

		$this->assertStringContainsString( '&lt;p&gt;Куртка. Деталі в характеристиках&lt;/p&gt;', $res['xml'] );
		$this->assertStringContainsString( '<vendor>ACME Ukraine</vendor>', $res['xml'], 'Aliases match case-insensitively' );
		$this->assertStringContainsString( '<portal_category_id>555</portal_category_id>', $res['xml'] );

		$noVendor = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Categories' => 'Інше' ) ) ) );

		$this->assertStringContainsString( '<vendor>Власне виробництво</vendor>', $noVendor['xml'] );
		$this->assertStringContainsString( '<portal_category_id>999</portal_category_id>', $noVendor['xml'] );
	}

	// ---------------------------------------------------------------- translator languages

	/**
	 * Enable the stubbed translator with Russian and Ukrainian.
	 *
	 * @return void
	 */
	private function enable_ru_uk_translator(): void {
		F2000CS_Test_State::$f2000tr_languages = array(
			'uk' => array( 'name' => 'Українська', 'locale' => 'uk_UA' ),
			'ru' => array( 'name' => 'Русский', 'locale' => 'ru_RU' ),
		);
	}

	/**
	 * With the translator active and ru+uk enabled, the Russian text goes to the
	 * main Prom fields and the Ukrainian one to the _ua fields.
	 *
	 * @return void
	 */
	public function test_translator_languages_split_name_and_description() {
		$this->enable_ru_uk_translator();

		$res = $this->process(
			array(
				'kind' => 'simple',
				'row'  => $this->simple_row(
					array(
						'Name'        => '[:uk]Куртка[:ru]Курточка[:]',
						'Description' => '[:uk]<p>Тепла куртка</p>[:ru]<p>Теплая курточка</p>[:]',
					)
				),
			)
		);

		$this->assertSame( 1, $res['exported'] );
		$this->assertStringContainsString( '<name>Курточка</name>', $res['xml'] );
		$this->assertStringContainsString( '<name_ua>Куртка</name_ua>', $res['xml'] );
		$this->assertStringContainsString( '&lt;p&gt;Теплая курточка&lt;/p&gt;', $res['xml'] );
		$this->assertStringContainsString( '&lt;p&gt;Тепла куртка&lt;/p&gt;', $res['xml'] );
		$this->assertStringNotContainsString( '[:', $res['xml'], 'No language tags leak into the feed' );
	}

	/**
	 * A missing Russian translation falls back to the main language for the main fields.
	 *
	 * @return void
	 */
	public function test_translator_languages_fall_back_when_translation_missing() {
		$this->enable_ru_uk_translator();

		$res = $this->process(
			array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Name' => '[:uk]Куртка[:]' ) ) )
		);

		$this->assertSame( 1, $res['exported'] );
		$this->assertStringContainsString( '<name>Куртка</name>', $res['xml'] );
		$this->assertStringContainsString( '<name_ua>Куртка</name_ua>', $res['xml'] );
	}

	/**
	 * Without both Russian and Ukrainian the feed does not split the value
	 * (tags, if any, stay as they are).
	 *
	 * @return void
	 */
	public function test_translator_languages_other_set_keeps_the_value() {
		F2000CS_Test_State::$f2000tr_languages = array(
			'uk' => array( 'name' => 'Українська', 'locale' => 'uk_UA' ),
			'en' => array( 'name' => 'English', 'locale' => 'en_US' ),
		);

		$res = $this->process(
			array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Name' => '[:uk]Куртка[:en]Jacket[:]' ) ) )
		);

		$this->assertSame( 1, $res['exported'] );
		$this->assertStringContainsString( '<name>[:uk]Куртка[:en]Jacket[:]</name>', $res['xml'] );
	}

	/**
	 * A tagged name without letters is rejected like a plain one: tag letters
	 * must not satisfy the name check.
	 *
	 * @return void
	 */
	public function test_translator_tagged_name_without_letters_is_skipped() {
		$this->enable_ru_uk_translator();

		$res = $this->process(
			array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Name' => '[:uk]123-456[:ru]123-456[:]' ) ) )
		);

		$this->assertSame( 0, $res['exported'], 'Tag letters must not pass the name check' );
		$this->assertSame( 1, $res['skipped'] );
	}

	/**
	 * Text outside the language tags (variation suffixes like " - S") survives
	 * the per-language split.
	 *
	 * @return void
	 */
	public function test_translator_languages_keep_variation_suffix() {
		$this->enable_ru_uk_translator();

		$res = $this->process(
			array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Name' => '[:uk]Рукавички ALPHA[:ru]Рукавицы ALPHA[:] - S' ) ) )
		);

		$this->assertStringContainsString( '<name>Рукавицы ALPHA - S</name>', $res['xml'] );
		$this->assertStringContainsString( '<name_ua>Рукавички ALPHA - S</name_ua>', $res['xml'] );
	}

	// ---------------------------------------------------------------- variable products

	/**
	 * A variable product with size variations.
	 *
	 * @param array<string,string> $sizes SKU suffix => size.
	 * @return array<string,mixed>
	 */
	private function group_unit( array $sizes ): array {
		$parent = array(
			'ID'                  => '100',
			'Type'                => 'variable',
			'SKU'                 => 'P-100',
			'Name'                => 'Футболка',
			'Published'           => '1',
			'Description'         => '<p>Футболка</p>',
			'In stock?'           => '1',
			'Categories'          => 'Одяг > Футболки',
			'Images'              => 'https://shop.test/p.jpg',
			'Attribute 1 name'    => 'Розмір',
			'Attribute 1 value(s)' => implode( ', ', array_values( $sizes ) ),
			'Attribute 1 visible' => '1',
		);

		$children = array();
		$id       = 101;

		foreach ( $sizes as $suffix => $size ) {
			$children[] = array(
				'ID'                   => (string) $id++,
				'Type'                 => 'variation',
				'SKU'                  => 'P-100-' . $suffix,
				'Name'                 => 'Футболка - ' . $size,
				'Published'            => '1',
				'In stock?'            => '1',
				'Regular price'        => '300',
				'Parent'               => 'P-100',
				'Attribute 1 name'     => 'Розмір',
				'Attribute 1 value(s)' => $size,
				'Attribute 1 visible'  => '1',
			);
		}

		return array(
			'kind'     => 'group',
			'parent'   => $parent,
			'children' => $children,
		);
	}

	/**
	 * Two variations with the same characteristics: Prom would reject the group, so only
	 * the duplicate is left out; the product and its other variations stay on Prom.
	 *
	 * @return void
	 */
	public function test_duplicate_variation_drops_only_the_duplicate() {
		$unit = $this->group_unit( array( 'M1' => 'M', 'M2' => 'M', 'L' => 'L' ) );

		$res = $this->process( $unit );
		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$this->assertSame( 2, $res['exported'], 'One offer per distinct set: M and L' );
		$this->assertCount( 2, $xml->offer );
		$this->assertSame( 1, $res['reasons']['duplicate_variations']['count'] ?? 0, 'Exactly one variation is counted as dropped' );

		$sizes = array();
		foreach ( $xml->offer as $offer ) {
			foreach ( $offer->param as $param ) {
				if ( 'Розмір' === (string) $param['name'] || 'Міжнародний розмір' === (string) $param['name'] ) {
					$sizes[] = (string) $param;
				}
			}
		}
		sort( $sizes );
		$this->assertSame( array( 'L', 'M' ), $sizes, 'Real sizes, nothing invented' );
	}

	/**
	 * Without a main offer (the parent is not published) the variations still share one
	 * group on Prom: identical ones are left out there too.
	 *
	 * @return void
	 */
	public function test_duplicate_variation_dropped_without_main_offer() {
		$unit = $this->group_unit( array( 'M1' => 'M', 'M2' => 'M', 'L' => 'L' ) );

		$unit['parent']['Published'] = '0';

		$res = $this->process( $unit );

		$this->assertStringNotContainsString( '<vendorCode>P-100</vendorCode>', $res['xml'], 'No main offer' );
		$this->assertSame( 2, substr_count( $res['xml'], '<offer ' ), 'M and L only' );
		$this->assertSame( 1, $res['reasons']['duplicate_variations']['count'] ?? 0 );
	}

	/**
	 * Of two identical variations the one in stock is kept.
	 *
	 * @return void
	 */
	public function test_duplicate_variation_keeps_the_one_in_stock() {
		$unit = $this->group_unit( array( 'L' => 'L', 'M1' => 'M', 'M2' => 'M' ) );

		$unit['children'][1]['In stock?'] = '0';
		$unit['children'][1]['Stock']     = '0';

		$res = $this->process( $unit );

		$this->assertStringContainsString( '<vendorCode>P-100-M2</vendorCode>', $res['xml'] );
		$this->assertStringNotContainsString( '<vendorCode>P-100-M1</vendorCode>', $res['xml'] );
	}

	/**
	 * Main offer + one offer per variation, all in one group.
	 *
	 * @return void
	 */
	public function test_variable_product_group() {
		$res = $this->process( $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) ) );

		$this->assertSame( 3, $res['exported'], 'The main offer is one of the variations, not an extra offer' );
		$this->assertSame( array(), $res['excluded'] );

		$xml = simplexml_load_string( '<offers>' . $res['xml'] . '</offers>' );

		$this->assertCount( 3, $xml->offer );

		$sizes = array();

		foreach ( $xml->offer as $offer ) {
			$this->assertSame( '100', (string) $offer['group_id'] );
			$this->assertSame( 1, count( $offer->param ), 'One size param per offer' );
			$sizes[] = (string) $offer->param;
		}

		sort( $sizes );
		$this->assertSame( array( 'L', 'M', 'S' ), $sizes, 'Every size appears exactly once' );
		$this->assertSame( '100', (string) $xml->offer[0]['id'], 'The group main offer carries the parent id' );
		$this->assertSame( '300', (string) $xml->offer[0]->price );
	}

	/**
	 * Prom rejects groups with identical characteristics: the product still goes to Prom
	 * with one of the identical variations, the other is left out.
	 *
	 * @return void
	 */
	public function test_group_with_identical_variations_keeps_one() {
		$unit = $this->group_unit( array( 'A' => 'M', 'B' => 'M' ) );

		// Parent offers a single size so no axis can tell the two variations apart.
		$unit['parent']['Attribute 1 value(s)'] = 'M';

		$res = $this->process( $unit );

		$this->assertSame( 1, $res['exported'] );
		$this->assertSame( array(), $res['excluded'] );
		$this->assertSame( 1, $res['skipped'] );
	}

	/**
	 * Keywords come from the translator's meta, else from the product tags.
	 *
	 * @return void
	 */
	public function test_offer_carries_keywords() {
		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Meta: prom_keywords' => 'куртка; Куртка, тактична' ) ) ) );

		$this->assertStringContainsString( '<keywords>куртка, тактична</keywords>', $res['xml'] );
		$this->assertStringContainsString( '<keywords_ua>куртка, тактична</keywords_ua>', $res['xml'] );

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Tags' => 'зима, тепла\\, легка' ) ) ) );

		$this->assertStringContainsString( '<keywords>зима, тепла, легка</keywords>', $res['xml'], 'Tags are the fallback' );

		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row() ) );

		$this->assertStringNotContainsString( '<keywords', $res['xml'], 'No keywords, no element' );
	}

	/**
	 * Keywords are cut on a whole word at Prom's 255 character limit.
	 *
	 * @return void
	 */
	public function test_keywords_are_capped_at_255_characters() {
		$words = array();

		for ( $i = 0; $i < 60; $i++ ) {
			$words[] = 'слово' . $i;
		}

		list( $keywords ) = Prom_Feed::pick_keywords( array( 'Tags' => implode( ',', $words ) ), null );

		$this->assertLessThanOrEqual( 255, mb_strlen( $keywords ) );
		$this->assertStringStartsWith( 'слово0, слово1, ', $keywords );
		$this->assertStringEndsNotWith( ',', $keywords );
	}

	/**
	 * A variation without keywords uses its parent's.
	 *
	 * @return void
	 */
	public function test_variation_keywords_fall_back_to_parent() {
		$this->assertSame(
			array( 'a, b', 'a, b' ),
			Prom_Feed::pick_keywords( array( 'ID' => '1' ), array( 'Meta: prom_keywords' => 'a,b' ) )
		);
	}

	/**
	 * Unpublished variations are not exported.
	 *
	 * @return void
	 */
	public function test_unpublished_variations_are_skipped() {
		$unit                          = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );
		$unit['children'][1]['Published'] = '0';

		$res = $this->process( $unit );

		$this->assertSame( 2, $res['exported'] );
		$this->assertStringNotContainsString( '>M</param>', $res['xml'] );
	}

	// ---------------------------------------------------------------- registry / settings

	/**
	 * Prom is registered; other feeds can be added through the filter.
	 *
	 * @return void
	 */
	public function test_registry_and_extension_point() {
		$this->assertArrayHasKey( 'prom', Marketplace_Registry::all() );
		$this->assertInstanceOf( Prom_Feed::class, Marketplace_Registry::get( 'prom' ) );
		$this->assertInstanceOf( Rozetka_Feed::class, Marketplace_Registry::get( 'rozetka' ), 'ROZETKA is built in' );
		$this->assertNull( Marketplace_Registry::get( 'epicentr' ) );

		$epicentr = new class() extends Marketplace_Feed {
			public function id(): string {
				return 'epicentr';
			}
			public function label(): string {
				return 'Epicentr';
			}
			public function fields(): array {
				return array( 'shop_name' => array( 'type' => 'text', 'default' => 'X' ) );
			}
			public function head( array $settings ): string {
				return '';
			}
			public function tail(): string {
				return '';
			}
			public function process_unit( array $unit, \F2000CS\Marketplace_Category_Tree $tree, array $settings ): array {
				return array( 'xml' => '', 'exported' => 0, 'skipped' => 0, 'excluded' => array(), 'used_ids' => array() );
			}
		};

		Marketplace_Registry::reset();
		add_filter(
			'f2000cs_marketplace_feeds',
			static function ( $feeds ) use ( $epicentr ) {
				$feeds[ $epicentr->id() ] = $epicentr;

				return $feeds;
			}
		);

		$this->assertSame( array( 'prom', 'google', 'rozetka', 'epicentr' ), array_keys( Marketplace_Registry::all() ) );
	}

	/**
	 * Settings are sanitized by the schema and stored without autoload.
	 *
	 * @return void
	 */
	public function test_settings_are_sanitized_and_defaults_applied() {
		$saved = Marketplace_Registry::save_settings(
			'prom',
			array(
				'shop_name'           => Marketplace_Form::CUSTOM,
				'max_pictures'        => Marketplace_Form::CUSTOM,
				'__custom'            => array( 'shop_name' => 'Shop', 'max_pictures' => '99' ),
				'include_unpublished' => '1',
				'vendor_aliases'      => "a=b\n\n  c=d  ",
				'schedule'            => 'every_second',
			)
		);

		$this->assertSame( 'Shop', $saved['shop_name'] );
		$this->assertSame( '10', $saved['max_pictures'], 'Capped to the schema maximum' );
		$this->assertSame( '1', $saved['include_unpublished'] );
		$this->assertSame( "a=b\nc=d", $saved['vendor_aliases'] );
		$this->assertSame( 'off', $saved['schedule'], 'Unknown schedules fall back to off' );

		$loaded = Marketplace_Registry::settings( 'prom' );

		$this->assertSame( 'Shop', $loaded['shop_name'] );
		$this->assertSame( 'f2000cs-updater-vendor', $loaded['mpn_meta_key'], 'Missing keys get defaults' );
	}

	// ---------------------------------------------------------------- storage

	/**
	 * Public file name carries a stable secret token.
	 *
	 * @return void
	 */
	public function test_storage_token_is_stable_and_in_the_url() {
		$feed = Marketplace_Registry::get( 'prom' );

		$token = Marketplace_Storage::token( 'prom' );

		$this->assertMatchesRegularExpression( '/^[a-z0-9]{24}$/', $token );
		$this->assertSame( $token, Marketplace_Storage::token( 'prom' ) );
		$this->assertStringEndsWith( "/f2000cs-feeds/prom-{$token}.xml", Marketplace_Storage::url( $feed ) );
	}

	/**
	 * Without Pro an outdated feed file is withdrawn, a fresh one is kept.
	 *
	 * @return void
	 */
	public function test_stale_feed_is_withdrawn_without_pro() {
		$path = Marketplace_Storage::path( Marketplace_Registry::get( 'prom' ) );

		file_put_contents( $path, '<yml_catalog/>' );
		$this->assertFalse( Marketplace_Job::withdraw_stale_feed( 'prom' ), 'A fresh feed must stay' );
		$this->assertFileExists( $path );

		touch( $path, time() - Marketplace_Job::STALE_AFTER - 60 );
		clearstatcache();
		$this->assertTrue( Marketplace_Job::withdraw_stale_feed( 'prom' ) );
		$this->assertFileDoesNotExist( $path );
	}

	/**
	 * Without Pro a stock update withdraws an outdated feed even when it has no schedule.
	 *
	 * @return void
	 */
	public function test_stock_update_withdraws_stale_feed_without_pro() {
		Marketplace_Registry::save_settings( 'prom', array( 'after_sync' => '1' ) );
		$path = Marketplace_Storage::path( Marketplace_Registry::get( 'prom' ) );
		file_put_contents( $path, '<yml_catalog/>' );
		touch( $path, time() - Marketplace_Job::STALE_AFTER - 60 );
		clearstatcache();

		do_action( 'f2000cs_stock_update_complete' );

		$this->assertFileDoesNotExist( $path );
		$this->assertFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ) );
	}

	/**
	 * Deactivation / uninstall clear marketplace events whatever their feed argument.
	 *
	 * @return void
	 */
	public function test_marketplace_cron_is_cleared() {
		wp_schedule_event( time(), 'daily', Marketplace_Job::CRON_HOOK, array( 'prom' ) );
		wp_schedule_single_event( time(), Marketplace_Job::CONT_HOOK, array( 'prom' ) );
		$this->assertTrue( f2000cs_has_marketplace_events() );

		f2000cs_clear_marketplace_cron();

		$this->assertFalse( f2000cs_has_marketplace_events() );
	}

	/**
	 * «Після оновлення наявності» is off by default and saved as a boolean.
	 *
	 * @return void
	 */
	public function test_after_sync_setting() {
		$this->assertFalse( Marketplace_Registry::settings( 'prom' )['after_sync'] );

		Marketplace_Registry::save_settings( 'prom', array( 'after_sync' => '1' ) );
		$this->assertTrue( Marketplace_Registry::settings( 'prom' )['after_sync'] );

		Marketplace_Registry::save_settings( 'prom', array( 'after_sync' => '0' ) );
		$this->assertFalse( Marketplace_Registry::settings( 'prom' )['after_sync'] );
	}

	/**
	 * A finished stock update queues one rebuild of the feeds that ask for it (Pro only).
	 *
	 * @return void
	 */
	public function test_stock_update_queues_feed_rebuild() {
		Marketplace_Registry::save_settings( 'prom', array( 'after_sync' => '1' ) );

		do_action( 'f2000cs_stock_update_complete' );
		$this->assertFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ), 'Free plan: no rebuild' );

		$this->enable_pro();
		do_action( 'f2000cs_stock_update_complete' );
		do_action( 'f2000cs_stock_update_complete' );

		$this->assertNotFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ) );
		$this->assertCount(
			1,
			array_filter(
				F2000CS_Test_State::$cron_events,
				static function ( $event ) {
					return Marketplace_Job::SYNC_HOOK === $event['hook'];
				}
			),
			'Repeated syncs must not stack rebuilds'
		);
		$this->assertTrue( has_filter( Marketplace_Job::SYNC_HOOK ) );
	}

	/**
	 * A requested rebuild that hits a running build is retried, not dropped.
	 *
	 * @return void
	 */
	public function test_locked_rebuild_is_retried() {
		$this->enable_pro();
		set_transient( 'f2000cs_mp_lock_prom', 1, 60 );

		Marketplace_Job::cron_build( 'prom' );

		$this->assertNotFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ) );
		delete_transient( 'f2000cs_mp_lock_prom' );
	}

	/**
	 * A locked continuation is not turned into a fresh rebuild, and a pending
	 * retry is not duplicated.
	 *
	 * @return void
	 */
	public function test_locked_retry_boundaries() {
		$this->enable_pro();
		set_transient( 'f2000cs_mp_lock_prom', 1, 60 );

		Marketplace_Job::cron_continue( 'prom' );
		$this->assertFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ), 'Continuation: the running build continues itself' );

		Marketplace_Job::cron_build( 'prom' );
		Marketplace_Job::cron_build( 'prom' );
		$retries = array_filter(
			F2000CS_Test_State::$cron_events,
			static function ( $event ) {
				return Marketplace_Job::SYNC_HOOK === $event['hook'];
			}
		);
		$this->assertCount( 1, $retries );

		delete_transient( 'f2000cs_mp_lock_prom' );
	}

	/**
	 * A category rule is a prefix of the path made of whole segments, not a substring.
	 *
	 * @return void
	 */
	public function test_portal_rule_matches_path_prefix_not_substring() {
		$settings = array(
			'portal_category_rules'      => "одяг=100\nодяг>куртки=200",
			'default_portal_category_id' => '999',
		);

		$this->assertSame( '100', Prom_Feed::portal_category_for_paths( array( array( 'Одяг' ) ), $settings ) );
		$this->assertSame( '100', Prom_Feed::portal_category_for_paths( array( array( 'Одяг', 'Штани' ) ), $settings ) );
		$this->assertSame( '999', Prom_Feed::portal_category_for_paths( array( array( 'Дитячий одяг' ) ), $settings ) );
		$this->assertSame( '999', Prom_Feed::portal_category_for_paths( array( array( 'Спорт', 'Спортивний одяг' ) ), $settings ) );
		$this->assertSame( '999', Prom_Feed::portal_category_for_paths( array( array( 'Одяг для дому' ) ), $settings ) );
	}

	/**
	 * Cyrillic and spaces in picture URLs are percent-encoded; existing escapes stay.
	 *
	 * @return void
	 */
	public function test_picture_urls_are_encoded() {
		$this->assertSame(
			'https://shop.test/wp-content/uploads/%D0%BA%D1%83%D1%80%D1%82%D0%BA%D0%B0%20a.jpg?x=1&y=%20',
			Marketplace_Text::encode_url( 'https://shop.test/wp-content/uploads/куртка a.jpg?x=1&y=%20' )
		);
		$this->assertSame( 'https://shop.test/a.jpg', Marketplace_Text::encode_url( 'https://shop.test/a.jpg' ) );
	}

	/**
	 * Fake source producing a fixed number of simple offers.
	 *
	 * @param int $count Offers.
	 * @return F2000CS_Fake_Unit_Source
	 */
	private function source_with_offers( int $count ): F2000CS_Fake_Unit_Source {
		$units = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$units[] = array(
				'kind' => 'simple',
				'row'  => $this->simple_row(
					array(
						'ID'  => (string) $i,
						'SKU' => 'S' . $i,
					)
				),
			);
		}

		return new F2000CS_Fake_Unit_Source( array( 'simple' => $units ) );
	}

	/**
	 * A build that suddenly has far fewer offers does not replace the published feed.
	 *
	 * @return void
	 */
	public function test_collapsed_build_does_not_replace_feed() {
		$this->enable_pro();
		$path = Marketplace_Storage::path( Marketplace_Registry::get( 'prom' ) );

		$ok = Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 10 ) );
		$this->assertSame( 'done', $ok['status'] );
		$good = file_get_contents( $path );

		$bad = Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 2 ) );
		$this->assertSame( 'error', $bad['status'] );
		$this->assertSame( $good, file_get_contents( $path ), 'Previous feed is kept' );
		$this->assertSame( 10, (int) get_option( Marketplace_Job::published_option( 'prom' ) ), 'Baseline is not lowered by a rejected build' );

		$smaller = Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 6 ) );
		$this->assertSame( 'done', $smaller['status'], 'A moderate shrink is accepted' );
	}

	/**
	 * A sync during a running build flags it as dirty instead of restarting it.
	 *
	 * @return void
	 */
	public function test_rebuild_request_during_build_sets_dirty_flag() {
		$this->enable_pro();

		Marketplace_Job::start( Marketplace_Registry::get( 'prom' ) );
		$state           = Marketplace_Job::state( 'prom' );
		$state['offset'] = 40;
		update_option( Marketplace_Job::state_option( 'prom' ), $state, false );

		Marketplace_Job::cron_build( 'prom' );

		$this->assertSame( 40, (int) Marketplace_Job::state( 'prom' )['offset'], 'Progress is not reset' );
		$this->assertNotEmpty( get_option( Marketplace_Job::dirty_option( 'prom' ) ) );
		$this->assertNotFalse( wp_next_scheduled( Marketplace_Job::CONT_HOOK, array( 'prom' ) ) );
	}

	/**
	 * When a dirty build finishes, one more build is queued and a fresh start clears the flag.
	 *
	 * @return void
	 */
	public function test_dirty_build_queues_a_fresh_one() {
		$this->enable_pro();
		$feed = Marketplace_Registry::get( 'prom' );

		Marketplace_Job::start( $feed );
		update_option( Marketplace_Job::dirty_option( 'prom' ), time(), false );

		$res = Marketplace_Job::step( 'prom', 30, $this->source_with_offers( 3 ) );

		$this->assertSame( 'done', $res['status'] );
		$this->assertNotFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ) );

		Marketplace_Job::start( $feed );
		$this->assertFalse( get_option( Marketplace_Job::dirty_option( 'prom' ), false ) );
	}

	/**
	 * A source that returns a cursor is paged by it, so rows vanishing between steps skip nothing.
	 *
	 * @return void
	 */
	public function test_cursor_paging_survives_removed_rows() {
		$this->enable_pro();

		$source = new F2000CS_Fake_Cursor_Source( array( 3, 5, 8, 9, 12, 15, 21, 22, 30, 31, 40, 41, 50, 51, 52, 60, 61, 70, 71, 72, 80, 81, 90 ), array( 3, 5, 8 ) );

		$res = Marketplace_Job::run( 'prom', 30, $source );

		$this->assertSame( 'done', $res['status'] );
		$this->assertSame( array( 80, 81, 90 ), array_slice( $source->seen, -3 ), 'Nothing after the removed rows is skipped' );
		$this->assertCount( 23, $source->seen );
	}

	/**
	 * Shortcodes and block comments are dropped; plain-text line breaks survive as paragraphs.
	 *
	 * @return void
	 */
	public function test_description_cleanup() {
		$this->assertSame(
			'<p>Один [XL]</p><p>Два<br /> Три</p>',
			Prom_Feed::normalize_description_html( "[gallery ids=\"1,2\"]Один [XL]\n\nДва\nТри" )
		);
		$this->assertSame(
			'<p>Текст</p>',
			Prom_Feed::normalize_description_html( "<!-- wp:paragraph -->\n<p>Текст</p>\n<!-- /wp:paragraph -->" )
		);
	}

	/**
	 * A variation without a size is not given the one size nobody else has: ids say
	 * nothing about sizes. Its title still does.
	 *
	 * @return void
	 */
	public function test_size_hint_never_guessed_by_position() {
		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L' ) );

		// The middle variation is "any size" and its title says nothing.
		$unit['children'][1]['Attribute 1 value(s)'] = '';
		$unit['children'][1]['Name']                 = 'Футболка';

		$this->assertSame( array(), Prom_Variations::infer_size_hints( $unit['parent'], $unit['children'] ) );

		$unit['children'][1]['Name'] = 'Футболка - M';

		$hints = Prom_Variations::infer_size_hints( $unit['parent'], $unit['children'] );

		$this->assertSame( 'M', $hints['102'][1], 'From the title' );
		$this->assertArrayNotHasKey( '101', $hints, 'Own sizes need no hint' );
	}

	/**
	 * When the free sizes cannot be matched one to one, nothing is guessed.
	 *
	 * @return void
	 */
	public function test_size_hint_is_not_guessed_when_ambiguous() {
		$unit = $this->group_unit( array( 'S' => 'S', 'M' => 'M', 'L' => 'L', 'XL' => 'XL' ) );

		// Parent offers four sizes, one variation has S, two have none: three free sizes for two variations.
		foreach ( array( 1, 2 ) as $i ) {
			$unit['children'][ $i ]['Attribute 1 value(s)'] = '';
			$unit['children'][ $i ]['Name']                 = 'Футболка';
		}
		unset( $unit['children'][3] );

		$hints = Prom_Variations::infer_size_hints( $unit['parent'], array_values( $unit['children'] ) );

		$this->assertArrayNotHasKey( '102', $hints );
		$this->assertArrayNotHasKey( '103', $hints );
	}

	/**
	 * Skipped offers are counted by reason with example SKUs, and the totals reach the build result.
	 *
	 * @return void
	 */
	public function test_skip_reasons_are_reported() {
		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Images' => '' ) ) ) );

		$this->assertSame( 1, $res['skipped'] );
		$this->assertSame( 1, $res['reasons']['no_pictures']['count'] );
		$this->assertSame( array( 'SKU-10' ), $res['reasons']['no_pictures']['examples'] );

		$next = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Regular price' => '' ) ) ) );
		$this->assertSame( array( 'no_price' ), array_keys( $next['reasons'] ), 'Reasons do not leak between units' );

		$this->enable_pro();
		$units = array(
			array( 'kind' => 'simple', 'row' => $this->simple_row() ),
			array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'ID' => '11', 'SKU' => 'S-11', 'Categories' => '' ) ) ),
			array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'ID' => '12', 'SKU' => 'S-12', 'Categories' => '' ) ) ),
		);
		$built = Marketplace_Job::run( 'prom', 30, new F2000CS_Fake_Unit_Source( array( 'simple' => $units ) ) );

		$this->assertSame( 'done', $built['status'] );
		$this->assertSame( 2, $built['reasons']['no_category']['count'] );
		$this->assertSame( array( 'S-11', 'S-12' ), $built['reasons']['no_category']['examples'] );
		$this->assertArrayHasKey( 'no_category', ( new Prom_Feed() )->skip_reason_labels() );
	}

	/**
	 * Waiting for another process's build never starts a new one.
	 *
	 * @return void
	 */
	public function test_resume_only_reports_the_finished_build() {
		$this->enable_pro();

		$done = Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 3 ) );
		$this->assertSame( 'done', $done['status'] );

		$res = Marketplace_Job::step( 'prom', 5, $this->source_with_offers( 1 ), false, true );

		$this->assertSame( 'done', $res['status'] );
		$this->assertSame( 3, $res['exported'], 'The result of the finished build, not a new build' );
		$this->assertSame( array(), Marketplace_Job::state( 'prom' ) );
	}

	/**
	 * «The shrink is expected» publishes the next build once, then the check is back.
	 *
	 * @return void
	 */
	public function test_accepted_drop_is_published_once() {
		$this->enable_pro();

		Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 10 ) );
		$held = Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 2 ) );
		$this->assertTrue( $held['drop'] );

		update_option( Marketplace_Job::accept_drop_option( 'prom' ), time(), false );
		$this->assertSame( 'done', Marketplace_Job::run( 'prom', 30, $this->source_with_offers( 2 ) )['status'] );
		$this->assertFalse( get_option( Marketplace_Job::accept_drop_option( 'prom' ), false ), 'One-off' );
		$this->assertSame( 2, (int) get_option( Marketplace_Job::published_option( 'prom' ) ) );
	}

	/**
	 * The article follows Prom's limits (25 characters, allowed symbols); a name needs a letter.
	 *
	 * @return void
	 */
	public function test_prom_article_and_name_rules() {
		$this->assertSame( 'ABC-12_3.4/5 x', Prom_Feed::prom_article( 'ABC-12_3.4/5 x' ) );
		$this->assertSame( 'Арт-1', Prom_Feed::prom_article( 'Арт-1' ), 'Cyrillic is allowed' );
		$this->assertSame( 'AB12', Prom_Feed::prom_article( 'A#B$1%2' ), 'Other symbols are dropped' );
		$this->assertSame( 25, strlen( Prom_Feed::prom_article( str_repeat( 'A', 40 ) ) ) );

		$long = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'SKU' => 'PREFIX_' . str_repeat( 'Z', 30 ) ) ) ) );
		$this->assertMatchesRegularExpression( '#<vendorCode>[^<]{1,25}</vendorCode>#', $long['xml'] );

		$digits = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Name' => '12345 - 678' ) ) ) );
		$this->assertSame( 0, $digits['exported'], 'A name without letters is rejected by Prom' );
		$this->assertSame( 1, $digits['reasons']['no_name']['count'] );
	}

	/**
	 * The working file is not guessable from the feed id.
	 *
	 * @return void
	 */
	public function test_build_file_name_carries_the_token() {
		$feed = Marketplace_Registry::get( 'prom' );

		$this->assertStringContainsString( Marketplace_Storage::token( 'prom' ), basename( Marketplace_Storage::build_path( $feed ) ) );
	}

	/**
	 * Withdrawal never creates the feeds folder or a token when no feed was built.
	 *
	 * @return void
	 */
	public function test_withdraw_without_feeds_folder_creates_nothing() {
		$dir = wp_upload_dir()['basedir'] . '/f2000cs-feeds';
		// scandir(), not glob(): glob() skips some hidden files on Windows.
		foreach ( is_dir( $dir ) ? (array) scandir( $dir ) : array() as $name ) {
			if ( is_file( $dir . '/' . $name ) ) {
				unlink( $dir . '/' . $name );
			}
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}

		$this->assertFalse( Marketplace_Job::withdraw_stale_feed( 'prom' ) );
		$this->assertFalse( Marketplace_Job::withdraw_stale_feed( 'no-such-feed' ) );
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertFalse( get_option( 'f2000cs_mp_token_prom', false ), 'No token created' );
	}

	/**
	 * Exactly at the limit the feed stays; one second later it goes.
	 *
	 * @return void
	 */
	public function test_withdraw_age_boundary() {
		$path = Marketplace_Storage::path( Marketplace_Registry::get( 'prom' ) );
		file_put_contents( $path, '<yml_catalog/>' );

		touch( $path, time() - Marketplace_Job::STALE_AFTER + 5 );
		clearstatcache();
		$this->assertFalse( Marketplace_Job::withdraw_stale_feed( 'prom' ) );

		touch( $path, time() - Marketplace_Job::STALE_AFTER - 1 );
		clearstatcache();
		$this->assertTrue( Marketplace_Job::withdraw_stale_feed( 'prom' ) );
	}

	/**
	 * A recurring build lost on deactivation is recreated from the saved schedule.
	 *
	 * @return void
	 */
	public function test_missing_schedule_is_recreated() {
		Marketplace_Registry::save_settings( 'prom', array( 'schedule' => 'daily' ) );
		$this->assertFalse( wp_next_scheduled( Marketplace_Job::CRON_HOOK, array( 'prom' ) ) );

		Marketplace_Job::ensure_schedules();
		$this->assertNotFalse( wp_next_scheduled( Marketplace_Job::CRON_HOOK, array( 'prom' ) ) );

		Marketplace_Registry::save_settings( 'prom', array( 'schedule' => 'off' ) );
		Marketplace_Job::reschedule( 'prom' );
		Marketplace_Job::ensure_schedules();
		$this->assertFalse( wp_next_scheduled( Marketplace_Job::CRON_HOOK, array( 'prom' ) ), 'Off stays off' );
	}

	/**
	 * Feeds without the option are not rebuilt after a stock update.
	 *
	 * @return void
	 */
	public function test_stock_update_skips_feeds_without_option() {
		$this->enable_pro();
		Marketplace_Registry::save_settings( 'prom', array( 'after_sync' => '0' ) );

		do_action( 'f2000cs_stock_update_complete' );

		$this->assertFalse( wp_next_scheduled( Marketplace_Job::SYNC_HOOK, array( 'prom' ) ) );
	}

	// ---------------------------------------------------------------- build job

	/**
	 * A chunked build produces one well-formed feed with its categories.
	 *
	 * @return void
	 */
	public function test_job_builds_a_complete_feed() {
		$feed = Marketplace_Registry::get( 'prom' );
		@unlink( Marketplace_Storage::path( $feed ) );

		Marketplace_Registry::save_settings(
			'prom',
			array(
				'shop_name' => Marketplace_Form::CUSTOM,
				'site_url'  => Marketplace_Form::CUSTOM,
				'currency'  => 'UAH',
				'__custom'  => array(
					'shop_name' => 'Test shop',
					'site_url'  => 'https://shop.test',
				),
			)
		);

		$source = new F2000CS_Fake_Unit_Source(
			array(
				'variable' => array( $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) ) ),
				'simple'   => array(
					array( 'kind' => 'simple', 'row' => $this->simple_row() ),
					array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'ID' => '11', 'SKU' => 'SKU-11', 'Categories' => 'Взуття' ) ) ),
					array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'ID' => '12', 'Regular price' => '' ) ) ),
				),
			)
		);

		$result = Marketplace_Job::run( 'prom', 30, $source, true );

		$this->assertSame( 'done', $result['status'], (string) ( $result['message'] ?? '' ) );
		$this->assertSame( 4, $result['exported'] );
		$this->assertSame( 1, $result['skipped'] );

		$path = Marketplace_Storage::path( $feed );

		$this->assertFileExists( $path );
		$this->assertTrue( Marketplace_Job::is_well_formed( $path ) );
		$this->assertSame( array(), Marketplace_Job::state( 'prom' ), 'State is cleared after a build' );

		$doc = simplexml_load_file( $path );

		$this->assertSame( 'Test shop', (string) $doc->shop->name );
		$this->assertCount( 4, $doc->shop->offers->offer );
		$this->assertGreaterThanOrEqual( 4, count( $doc->shop->categories->category ) );

		$category_ids = array();
		foreach ( $doc->shop->categories->category as $cat ) {
			$category_ids[] = (string) $cat['id'];
		}
		foreach ( $doc->shop->offers->offer as $offer ) {
			$this->assertContains( (string) $offer->categoryId, $category_ids, 'Every offer points to an existing category' );
		}

		$this->assertSame( 4, Marketplace_Job::last_result( 'prom' )['exported'] );
	}

	/**
	 * An empty result never replaces the published feed.
	 *
	 * @return void
	 */
	public function test_empty_build_keeps_the_previous_feed() {
		$feed = Marketplace_Registry::get( 'prom' );
		$path = Marketplace_Storage::path( $feed );

		file_put_contents( $path, '<previous/>' );

		$source = new F2000CS_Fake_Unit_Source( array( 'simple' => array( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Regular price' => '' ) ) ) ) ) );
		$result = Marketplace_Job::run( 'prom', 30, $source, true );

		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( '<previous/>', file_get_contents( $path ) );
	}

	/**
	 * A second step while one is running reports "locked".
	 *
	 * @return void
	 */
	public function test_concurrent_step_is_locked_out() {
		set_transient( 'f2000cs_mp_lock_prom', 1, 60 );

		$result = Marketplace_Job::step( 'prom', 5, new F2000CS_Fake_Unit_Source( array( 'simple' => array() ) ) );

		$this->assertSame( 'locked', $result['status'] );

		delete_transient( 'f2000cs_mp_lock_prom' );
	}

	/**
	 * A slice with a tiny budget leaves resumable state.
	 *
	 * @return void
	 */
	public function test_build_is_resumable() {
		$units = array();

		for ( $i = 1; $i <= 45; $i++ ) {
			$units[] = array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'ID' => (string) ( 1000 + $i ), 'SKU' => 'S' . $i ) ) );
		}

		$source = new F2000CS_Fake_Unit_Source( array( 'simple' => $units ) );

		// Budget 0 → the loop exits after the first page is not guaranteed; run steps until done.
		$result = Marketplace_Job::step( 'prom', 1, $source, true );
		$steps  = 1;

		while ( 'running' === $result['status'] && $steps < 50 ) {
			$result = Marketplace_Job::step( 'prom', 1, $source );
			++$steps;
		}

		$this->assertSame( 'done', $result['status'] );
		$this->assertSame( 45, $result['exported'] );
	}

	/**
	 * «Заголовок для Prom» replaces the product name in <name> and <name_ua>.
	 *
	 * @return void
	 */
	public function test_prom_title_overrides_the_name() {
		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Meta: prom_title' => 'Куртка зимова тактична' ) ) ) );

		$this->assertStringContainsString( '<name>Куртка зимова тактична</name>', $res['xml'] );
		$this->assertStringContainsString( '<name_ua>Куртка зимова тактична</name_ua>', $res['xml'] );
		$this->assertStringNotContainsString( '<name>Куртка</name>', $res['xml'] );
	}

	/**
	 * Without a Prom title the product name stays.
	 *
	 * @return void
	 */
	public function test_empty_prom_title_keeps_the_name() {
		$res = $this->process( array( 'kind' => 'simple', 'row' => $this->simple_row( array( 'Meta: prom_title' => '  ' ) ) ) );

		$this->assertStringContainsString( '<name>Куртка</name>', $res['xml'] );
	}

	/**
	 * Variations take the Prom title of their product.
	 *
	 * @return void
	 */
	public function test_prom_title_applies_to_variations() {
		$unit                                 = $this->group_unit( array( 'S' => 'S', 'M' => 'M' ) );
		$unit['parent']['Meta: prom_title'] = 'Футболка бавовняна Prom';

		$res = $this->process( $unit );

		$this->assertSame( 2, $res['exported'] );
		$this->assertSame( 2, substr_count( $res['xml'], '<name>Футболка бавовняна Prom</name>' ), 'Every offer of the group' );
		$this->assertSame( 2, substr_count( $res['xml'], '<name_ua>Футболка бавовняна Prom</name_ua>' ) );
	}

	/**
	 * One language filled: both names take it.
	 *
	 * @return void
	 */
	public function test_prom_title_one_language_fills_both() {
		$this->assertSame( array( 'Назва', 'Назва' ), Prom_Feed::apply_prom_title( 'A', 'B', array( 'Meta: prom_title' => 'Назва' ), null ) );
		$this->assertSame( array( 'A', 'B' ), Prom_Feed::apply_prom_title( 'A', 'B', array(), array( 'Meta: prom_title' => '' ) ) );
		$this->assertSame( array( 'P', 'P' ), Prom_Feed::apply_prom_title( 'A', 'B', array(), array( 'Meta: prom_title' => 'P' ) ), 'From the parent' );
	}

	/**
	 * External and relative anchor tags are unwrapped while preserving anchor text and images.
	 *
	 * @return void
	 */
	public function test_normalize_description_unwraps_links_and_keeps_images() {
		$html = '<p>Дивіться <a href="https://shop.example/cat/" target="_blank">інші моделі</a> та <a href="/faq/">FAQ</a>.</p>'
			. '<p><img src="https://shop.example/size.jpg" alt="Сітка" /></p>';

		$out = Prom_Feed::normalize_description_html( $html );

		$this->assertStringNotContainsString( '<a', $out );
		$this->assertStringNotContainsString( '</a>', $out );
		$this->assertStringContainsString( 'Дивіться інші моделі та FAQ.', $out );
		$this->assertStringContainsString( '<img src="https://shop.example/size.jpg" alt="Сітка" />', $out );
	}

	/**
	 * Decimal commas inside numeric values (e.g. shoe size "46,5") are not split into two tokens.
	 *
	 * @return void
	 */
	public function test_split_param_tokens_preserves_decimal_comma() {
		$this->assertSame( array( '46,5' ), \F2000CS\Prom_Variations::split_param_tokens( '46,5' ) );
		$this->assertFalse( \F2000CS\Prom_Variations::is_multi_choice_value( '46,5' ) );
		$this->assertSame( array( '39,5', '46,5' ), \F2000CS\Prom_Variations::split_param_tokens( '39,5, 46,5' ) );
		$this->assertSame( array( 'S', 'M', 'L' ), \F2000CS\Prom_Variations::split_param_tokens( 'S,M,L' ) );
		$this->assertSame( array( '42', '43' ), \F2000CS\Prom_Variations::split_param_tokens( '42|43' ) );
	}
}
