<?php
/**
 * Google Merchant feed: description cleanup, brand, variation pictures, gender,
 * product details, sale dates and the crawl hooks.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Google_Merchant_Feed;
use F2000CS\Marketplace_Category_Tree;
use F2000CS\Marketplace_Description_Cleanup;
use F2000CS\Marketplace_Job;
use F2000CS\Marketplace_Registry;
use F2000CS\Marketplace_Storage;
use F2000CS\Marketplace_Unit_Source;

/**
 * Source that serves fixed units, a page at a time.
 */
final class F2000CS_Google_Array_Source implements Marketplace_Unit_Source {

	/**
	 * Units.
	 *
	 * @var array<int,array>
	 */
	private $units;

	/**
	 * Constructor.
	 *
	 * @param array<int,array> $units Units.
	 */
	public function __construct( array $units ) {
		$this->units = $units;
	}

	/**
	 * Passes.
	 *
	 * @return array<int,string>
	 */
	public function phases(): array {
		return array( 'all' );
	}

	/**
	 * One page.
	 *
	 * @param string $phase  Phase.
	 * @param int    $offset Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function fetch( string $phase, int $offset, int $limit ): array {
		$page = array_slice( $this->units, $offset, $limit );

		return array(
			'units' => $page,
			'next'  => $offset + count( $page ),
			'done'  => $offset + count( $page ) >= count( $this->units ),
		);
	}
}

/**
 * Google Merchant feed tests.
 */
final class F2000CS_Unit_GoogleMerchantFeedTest extends F2000CS_Unit_TestCase {

	/**
	 * Description with the shop's own blocks.
	 */
	const DESCRIPTION = '<p>Міцна тактична футболка з бавовни.</p>'
		. '<p class="rechovyk-prod-guide"><strong>Корисний гайд:</strong> <a href="https://shop.test/guide/">Як обрати</a>.</p>'
		. '<p>Більш детальна інформація у розділі <a href="/poshyreni-pytannia/">«Поширені питання»</a>.</p>'
		. '<p>Догляд: прання при 30°.</p>';

	/**
	 * Simple product row.
	 *
	 * @param array<string,string> $extra Overrides.
	 * @return array<string,string>
	 */
	private function row( array $extra = array() ): array {
		return array_merge(
			array(
				'ID'                    => '10',
				'SKU'                   => 'VT_10',
				'Name'                  => 'Футболка тактична',
				'Published'             => '1',
				'In stock?'             => '1',
				'Regular price'         => '500',
				'Sale price'            => '',
				'Description'           => self::DESCRIPTION,
				'Categories'            => 'Одяг > Футболки',
				'Images'                => 'https://shop.test/a.jpg, https://shop.test/b.jpg',
				'Permalink'             => 'https://shop.test/product/futbolka/',
				'Attribute 1 name'      => 'Виробник',
				'Attribute 1 value(s)'  => 'Kiborg, Militex',
				'Attribute 1 visible'   => '1',
				'Attribute 2 name'      => 'Склад',
				'Attribute 2 value(s)'  => '100% бавовна',
				'Attribute 2 visible'   => '1',
				'Attribute 3 name'      => 'Сезон',
				'Attribute 3 value(s)'  => 'Літо',
				'Attribute 3 visible'   => '1',
				'Attribute 4 name'      => 'Колір',
				'Attribute 4 value(s)'  => 'Чорний',
				'Attribute 4 visible'   => '1',
				'Attribute 5 name'      => 'Службове',
				'Attribute 5 value(s)'  => 'не показувати',
				'Attribute 5 visible'   => '0',
			),
			$extra
		);
	}

	/**
	 * Items of one unit.
	 *
	 * @param array<string,mixed> $unit     Unit.
	 * @param array<string,mixed> $settings Settings.
	 * @return array<int,\SimpleXMLElement>
	 */
	private function items( array $unit, array $settings = array() ): array {
		$feed = new Google_Merchant_Feed();
		$res  = $feed->process_unit( $unit, new Marketplace_Category_Tree(), $settings );
		$doc  = simplexml_load_string( '<rss xmlns:g="http://base.google.com/ns/1.0"><channel>' . $res['xml'] . '</channel></rss>' );
		$out  = array();

		foreach ( $doc->channel->item as $item ) {
			$out[] = $item->children( 'http://base.google.com/ns/1.0' );
		}

		return $out;
	}

	/**
	 * Variable product with two variations.
	 *
	 * @param string $second_color Colour of the second variation.
	 * @return array<string,mixed>
	 */
	private function group( string $second_color ): array {
		$parent = $this->row(
			array(
				'ID'                   => '20',
				'Type'                 => 'variable',
				'Images'               => 'https://shop.test/main.jpg, https://shop.test/g1.jpg, https://shop.test/g2.jpg',
				'Attribute 4 name'     => 'Колір',
				'Attribute 4 value(s)' => 'Чорний, ' . $second_color,
				'Attribute 6 name'     => 'Розмір',
				'Attribute 6 value(s)' => 'M, L',
				'Attribute 6 visible'  => '1',
			)
		);
		$child  = static function ( string $id, string $color, string $size, string $image ): array {
			return array(
				'ID'                   => $id,
				'Type'                 => 'variation',
				'Name'                 => 'Футболка тактична - ' . $size,
				'Published'            => '1',
				'In stock?'            => '1',
				'Regular price'        => '500',
				'Images'               => $image,
				'Permalink'            => 'https://shop.test/product/futbolka/?attribute_pa_size=' . strtolower( $size ),
				'Attribute 1 name'     => 'Колір',
				'Attribute 1 value(s)' => $color,
				'Attribute 2 name'     => 'Розмір',
				'Attribute 2 value(s)' => $size,
			);
		};

		return array(
			'kind'     => 'group',
			'parent'   => $parent,
			'children' => array(
				$child( '21', 'Чорний', 'M', 'https://shop.test/main.jpg' ),
				$child( '22', $second_color, 'L', 'https://shop.test/v22.jpg' ),
			),
		);
	}

	/**
	 * Additional picture URLs of an item.
	 *
	 * @param \SimpleXMLElement $item Item (g: children).
	 * @return array<int,string>
	 */
	private function extra_images( $item ): array {
		$out = array();

		foreach ( $item->additional_image_link as $url ) {
			$out[] = (string) $url;
		}

		return $out;
	}

	// ------------------------------------------------------------------
	// Description cleanup
	// ------------------------------------------------------------------

	/**
	 * Rule kinds.
	 *
	 * @return void
	 */
	public function test_cleanup_rule_kinds() {
		$rules = Marketplace_Description_Cleanup::parse_rules( "  .rechovyk-prod-guide \n\n/poshyreni-pytannia/\r\nТекст для сайту\n" );

		$this->assertSame(
			array(
				array(
					'type'  => 'class',
					'value' => 'rechovyk-prod-guide',
				),
				array(
					'type'  => 'link',
					'value' => '/poshyreni-pytannia/',
				),
				array(
					'type'  => 'text',
					'value' => 'Текст для сайту',
				),
			),
			$rules
		);
		$this->assertSame( array(), Marketplace_Description_Cleanup::parse_rules( "\n \n" ) );
	}

	/**
	 * Each rule removes its block and nothing else.
	 *
	 * @return void
	 */
	public function test_cleanup_removes_only_the_named_blocks() {
		$html = self::DESCRIPTION . '<p>Див. <a href="https://shop.test/poshyreni-pytannia/">FAQ</a></p><div class="note rechovyk-prod-guide-x">лишити</div>';

		$this->assertSame( $html, Marketplace_Description_Cleanup::apply( $html, array() ), 'No rules: untouched' );

		$out = Marketplace_Description_Cleanup::apply( $html, Marketplace_Description_Cleanup::parse_rules( ".rechovyk-prod-guide\n/poshyreni-pytannia/" ) );

		$this->assertStringNotContainsString( 'Корисний гайд', $out );
		$this->assertStringNotContainsString( 'Поширені питання', $out );
		$this->assertStringNotContainsString( 'FAQ', $out, 'An absolute link to the same path goes too' );
		$this->assertStringContainsString( '<p>Міцна тактична футболка з бавовни.</p>', $out );
		$this->assertStringContainsString( '<p>Догляд: прання при 30°.</p>', $out );
		$this->assertStringContainsString( 'лишити', $out, 'Another class that only starts the same stays' );

		$out = Marketplace_Description_Cleanup::apply( $html, Marketplace_Description_Cleanup::parse_rules( 'Догляд:' ) );
		$this->assertStringNotContainsString( 'прання', $out );
		$this->assertStringContainsString( 'Міцна тактична', $out );
	}

	/**
	 * The feed applies the setting; without it the description is as before.
	 *
	 * @return void
	 */
	public function test_feed_description_cleanup() {
		$unit = array(
			'kind' => 'simple',
			'row'  => $this->row(),
		);

		$before = (string) $this->items( $unit )[0]->description;
		$this->assertStringContainsString( 'Корисний гайд', $before );

		$after = (string) $this->items( $unit, array( 'description_cleanup' => ".rechovyk-prod-guide\n/poshyreni-pytannia/" ) )[0]->description;
		$this->assertSame( 'Міцна тактична футболка з бавовни. Догляд: прання при 30°.', $after );
	}

	/**
	 * A description that is only a shop block falls back to the title.
	 *
	 * @return void
	 */
	public function test_cleaned_away_description_falls_back_to_title() {
		$unit = array(
			'kind' => 'simple',
			'row'  => $this->row( array( 'Description' => '<p class="rechovyk-prod-guide">Гайд</p>' ) ),
		);

		$this->assertSame( 'Футболка тактична', (string) $this->items( $unit, array( 'description_cleanup' => '.rechovyk-prod-guide' ) )[0]->description );
	}

	// ------------------------------------------------------------------
	// Brand
	// ------------------------------------------------------------------

	/**
	 * One brand out of several.
	 *
	 * @return void
	 */
	public function test_single_brand() {
		$this->assertSame( 'Kiborg', Google_Merchant_Feed::single_brand( 'Kiborg, Militex', '' ) );
		$this->assertSame( 'Militex', Google_Merchant_Feed::single_brand( 'Kiborg, Militex', 'militex, kiborg' ) );
		$this->assertSame( 'Helikon-Tex', Google_Merchant_Feed::single_brand( 'Без бренду, Helikon-Tex', '' ) );
		$this->assertSame( 'Brand, Inc', Google_Merchant_Feed::single_brand( 'Brand\\, Inc', '' ), 'An escaped comma is part of the name' );
		$this->assertSame( '', Google_Merchant_Feed::single_brand( 'N/A', '' ) );
		$this->assertSame( '', Google_Merchant_Feed::single_brand( '', 'Kiborg' ) );
	}

	/**
	 * The item carries one brand; the default fills an empty one.
	 *
	 * @return void
	 */
	public function test_item_brand() {
		$unit = array(
			'kind' => 'simple',
			'row'  => $this->row(),
		);

		$this->assertSame( 'Kiborg', (string) $this->items( $unit )[0]->brand );
		$this->assertSame( 'Militex', (string) $this->items( $unit, array( 'preferred_brands' => 'Militex' ) )[0]->brand );

		$unit['row']['Attribute 1 value(s)'] = '';
		$this->assertSame( 'Rechovyk', (string) $this->items( $unit, array( 'default_brand' => 'Rechovyk' ) )[0]->brand );
	}

	// ------------------------------------------------------------------
	// Variation pictures
	// ------------------------------------------------------------------

	/**
	 * Single-colour group: variations get the product gallery without duplicates.
	 *
	 * @return void
	 */
	public function test_variation_pictures_from_product_gallery() {
		$items = $this->items( $this->group( 'Чорний' ) );

		$this->assertCount( 2, $items );
		$this->assertSame( 'https://shop.test/main.jpg', (string) $items[0]->image_link );
		$this->assertSame( array( 'https://shop.test/g1.jpg', 'https://shop.test/g2.jpg' ), $this->extra_images( $items[0] ) );
		$this->assertSame( 'https://shop.test/v22.jpg', (string) $items[1]->image_link, 'The own picture stays the main one' );
		$this->assertSame( array( 'https://shop.test/main.jpg', 'https://shop.test/g1.jpg', 'https://shop.test/g2.jpg' ), $this->extra_images( $items[1] ) );

		$items = $this->items( $this->group( 'Чорний' ), array( 'variation_images' => 'never' ) );
		$this->assertSame( array(), $this->extra_images( $items[0] ) );
	}

	/**
	 * Groups of several colours keep the own picture only, unless "always".
	 *
	 * @return void
	 */
	public function test_variation_pictures_in_multicolour_group() {
		$items = $this->items( $this->group( 'Олива' ) );
		$this->assertSame( array(), $this->extra_images( $items[1] ) );
		$this->assertSame( 'Олива', (string) $items[1]->color );

		$items = $this->items( $this->group( 'Олива' ), array( 'variation_images' => 'always' ) );
		$this->assertCount( 3, $this->extra_images( $items[1] ) );
	}

	// ------------------------------------------------------------------
	// Gender
	// ------------------------------------------------------------------

	/**
	 * Attribute, then name and category, then the setting.
	 *
	 * @return void
	 */
	public function test_gender() {
		$this->assertSame( 'male', Google_Merchant_Feed::gender( 'Чоловіча', 'Футболка жіноча', 'unisex' ), 'The attribute wins' );
		$this->assertSame( 'female', Google_Merchant_Feed::gender( '', 'Футболка жіноча Одяг > Футболки', 'unisex' ) );
		$this->assertSame( 'female', Google_Merchant_Feed::gender( '', 'Футболка Жіночий одяг > Футболки', 'unisex' ) );
		$this->assertSame( 'male', Google_Merchant_Feed::gender( '', 'Штани чоловічі', 'unisex' ) );
		$this->assertSame( 'unisex', Google_Merchant_Feed::gender( '', 'Шкарпетки чоловічі та жіночі', 'unisex' ), 'Both: the setting' );
		$this->assertSame( 'unisex', Google_Merchant_Feed::gender( '', 'Рюкзак', 'unisex' ) );
		$this->assertSame( '', Google_Merchant_Feed::gender( '', 'Рюкзак', '' ) );

		$unit = array(
			'kind' => 'simple',
			'row'  => $this->row( array( 'Name' => 'Футболка жіноча' ) ),
		);
		$this->assertSame( 'female', (string) $this->items( $unit, array( 'gender' => 'unisex' ) )[0]->gender );
	}

	// ------------------------------------------------------------------
	// Product details
	// ------------------------------------------------------------------

	/**
	 * Visible attributes without a field of their own.
	 *
	 * @return void
	 */
	public function test_product_details() {
		$row = $this->row();

		$this->assertSame(
			array( array( 'Склад', '100% бавовна' ), array( 'Сезон', 'Літо' ) ),
			Google_Merchant_Feed::product_details( $row, null, array(), 'uk', 10 ),
			'Brand, colour and hidden attributes are left out'
		);
		$this->assertSame( array( array( 'Склад', '100% бавовна' ) ), Google_Merchant_Feed::product_details( $row, null, array(), 'uk', 1 ) );
		$this->assertSame( array(), Google_Merchant_Feed::product_details( $row, null, array(), 'uk', 0 ) );

		$items  = $this->items(
			array(
				'kind' => 'simple',
				'row'  => $row,
			)
		);
		$detail = $items[0]->product_detail[0];
		$this->assertSame( 'Характеристики', (string) $detail->section_name );
		$this->assertSame( 'Склад', (string) $detail->attribute_name );
		$this->assertSame( '100% бавовна', (string) $detail->attribute_value );
		$this->assertCount( 2, $items[0]->product_detail );
	}

	/**
	 * On a variation, a list of the parent's choices is not a detail.
	 *
	 * @return void
	 */
	public function test_variation_details_skip_choice_lists() {
		$parent                         = $this->row();
		$parent['Attribute 7 name']     = 'Довжина рукава';
		$parent['Attribute 7 value(s)'] = 'Короткий, Довгий';
		$parent['Attribute 7 visible']  = '1';

		$details = Google_Merchant_Feed::product_details( array( 'ID' => '11' ), $parent, array( array( 'Довжина рукава', 'Короткий' ) ), 'uk', 10 );

		$this->assertContains( array( 'Довжина рукава', 'Короткий' ), $details );
		$this->assertNotContains( array( 'Довжина рукава', 'Короткий, Довгий' ), $details );
	}

	// ------------------------------------------------------------------
	// Sale dates
	// ------------------------------------------------------------------

	/**
	 * A scheduled sale gets its dates.
	 *
	 * @return void
	 */
	public function test_sale_price_effective_date() {
		$row = $this->row(
			array(
				'Sale price'            => '400',
				'Sale price dates from' => '2026-12-01T00:00:00+02:00',
				'Sale price dates to'   => '2026-12-31T23:59:59+02:00',
			)
		);

		$item = $this->items(
			array(
				'kind' => 'simple',
				'row'  => $row,
			)
		)[0];
		$this->assertSame( '400.00 UAH', (string) $item->sale_price );
		$this->assertSame( '2026-12-01T00:00:00+02:00/2026-12-31T23:59:59+02:00', (string) $item->sale_price_effective_date );

		$this->assertSame( '', Google_Merchant_Feed::sale_dates( array( 'Sale price dates from' => '2026-12-01T00:00:00+02:00' ) ), 'No end: not sent' );
		$this->assertMatchesRegularExpression( '#^\d{4}-\d\d-\d\dT[\d:]+\+00:00/2026-12-31T23:59:59\+02:00$#', Google_Merchant_Feed::sale_dates( array( 'Sale price dates to' => '2026-12-31T23:59:59+02:00' ) ) );

		$item = $this->items(
			array(
				'kind' => 'simple',
				'row'  => $this->row( array( 'Sale price' => '400' ) ),
			)
		)[0];
		$this->assertCount( 0, $item->sale_price_effective_date, 'A sale without a schedule has no dates' );
	}

	// ------------------------------------------------------------------
	// Whole build
	// ------------------------------------------------------------------

	/**
	 * The real build job writes a well-formed feed with the new fields from the saved settings.
	 *
	 * @return void
	 */
	public function test_job_builds_the_feed() {
		Marketplace_Registry::reset();
		Marketplace_Registry::register( new Google_Merchant_Feed() );
		update_option(
			Google_Merchant_Feed::OPTION,
			array(
				'description_cleanup' => ".rechovyk-prod-guide\n/poshyreni-pytannia/",
				'preferred_brands'    => 'Militex',
			)
		);

		$feed   = Marketplace_Registry::get( 'google' );
		$source = new F2000CS_Google_Array_Source(
			array(
				array(
					'kind' => 'simple',
					'row'  => $this->row(),
				),
				$this->group( 'Чорний' ),
			)
		);

		try {
			$result = Marketplace_Job::run( 'google', 30, $source );

			$this->assertSame( 'done', $result['status'], (string) ( $result['message'] ?? '' ) );
			$this->assertSame( 3, (int) $result['exported'] );

			$path = Marketplace_Storage::path( $feed );
			$this->assertTrue( Marketplace_Job::is_well_formed( $path ) );

			$xml = (string) file_get_contents( $path );
			$this->assertStringNotContainsString( 'Корисний гайд', $xml );
			$this->assertSame( 3, substr_count( $xml, '<g:brand>Militex</g:brand>' ) );
			$this->assertSame( 0, substr_count( $xml, '<g:brand>Kiborg' ) );
			$this->assertStringContainsString( '<g:additional_image_link>https://shop.test/g1.jpg</g:additional_image_link>', $xml );
			$this->assertStringContainsString( '<g:attribute_name>Склад</g:attribute_name>', $xml );
		} finally {
			$base = Marketplace_Storage::base_dir();

			foreach ( is_dir( $base ) ? (array) glob( $base . '/*' ) : array() as $file ) {
				unlink( (string) $file );
			}

			if ( is_dir( $base ) ) {
				rmdir( $base );
			}

			Marketplace_Registry::reset();
		}
	}

	// ------------------------------------------------------------------
	// Settings and crawl hooks
	// ------------------------------------------------------------------

	/**
	 * Defaults and limits of the new settings.
	 *
	 * @return void
	 */
	public function test_new_setting_defaults() {
		$feed     = new Google_Merchant_Feed();
		$defaults = $feed->with_defaults( array() );

		$this->assertSame( '', $defaults['description_cleanup'] );
		$this->assertSame( 'single_color', $defaults['variation_images'] );
		$this->assertSame( '10', $defaults['product_details'] );
		$this->assertSame( '', $defaults['preferred_brands'] );
		$this->assertSame( '0', $defaults['crawl_variation_pages'] );

		$saved = $feed->sanitize(
			array(
				'product_details'  => '99',
				'variation_images' => 'bogus',
			)
		);
		$this->assertSame( '30', $saved['product_details'] );
		$this->assertSame( 'single_color', $saved['variation_images'] );
	}

	/**
	 * Allow lines go under "User-agent: *" once, only when the setting is on.
	 *
	 * @return void
	 */
	public function test_robots_txt() {
		$robots = "User-agent: *\nDisallow: /wp-admin/\n";

		$this->assertSame( $robots, Google_Merchant_Feed::filter_robots_txt( $robots, true ), 'Setting off' );

		update_option( Google_Merchant_Feed::OPTION, array( 'crawl_variation_pages' => '1' ) );

		$this->assertSame( "User-agent: *\nAllow: /product/*?attribute_pa_\nAllow: /*/product/*?attribute_pa_\nDisallow: /wp-admin/\n", Google_Merchant_Feed::filter_robots_txt( $robots, true ) );
		$this->assertSame( $robots, Google_Merchant_Feed::filter_robots_txt( $robots, false ), 'Private site' );

		$theme = "User-agent: *\nAllow: /product/*?attribute_pa_\nDisallow: /wp-admin/\n";
		$this->assertSame( "User-agent: *\nAllow: /*/product/*?attribute_pa_\nAllow: /product/*?attribute_pa_\nDisallow: /wp-admin/\n", Google_Merchant_Feed::filter_robots_txt( $theme, true ), 'A line already there is not repeated' );

		$this->assertSame( "Disallow: /x/\n\nUser-agent: *\nAllow: /product/*?attribute_pa_\nAllow: /*/product/*?attribute_pa_\n", Google_Merchant_Feed::filter_robots_txt( "Disallow: /x/\n", true ) );
	}

	/**
	 * A variation URL of a product page stays indexable.
	 *
	 * @return void
	 */
	public function test_rank_math_robots() {
		$noindex = array(
			'noindex' => 'noindex',
			'follow'  => 'follow',
		);

		F2000CS_Test_State::$is_product = true;
		$_GET                           = array( 'attribute_pa_size' => 'm' );

		$this->assertSame( $noindex, Google_Merchant_Feed::filter_rank_math_robots( $noindex ), 'Setting off' );

		update_option( Google_Merchant_Feed::OPTION, array( 'crawl_variation_pages' => '1' ) );

		$this->assertSame(
			array(
				'follow' => 'follow',
				'index'  => 'index',
			),
			Google_Merchant_Feed::filter_rank_math_robots( $noindex )
		);

		$_GET = array( 'filter_color' => 'black' );
		$this->assertSame( $noindex, Google_Merchant_Feed::filter_rank_math_robots( $noindex ), 'Other parameters keep noindex' );

		F2000CS_Test_State::$is_product = false;
		$_GET                           = array( 'attribute_pa_size' => 'm' );
		$this->assertSame( $noindex, Google_Merchant_Feed::filter_rank_math_robots( $noindex ), 'Not a product page' );
	}
}
