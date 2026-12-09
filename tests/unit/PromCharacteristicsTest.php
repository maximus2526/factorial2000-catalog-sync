<?php
/**
 * «Характеристики Prom» of a product: overrides over the category mapping.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Marketplace_Registry;
use F2000CS\Marketplace_Text;
use F2000CS\Prom_Characteristics;
use F2000CS\Prom_Characteristics_Admin;
use F2000CS\Prom_Feed;
use F2000CS\Prom_Recommendations;

require_once __DIR__ . '/../../admin/class-prom-characteristics-admin.php';

final class F2000CS_Unit_PromCharacteristicsTest extends F2000CS_Unit_TestCase {

	/**
	 * Fresh caches.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Prom_Recommendations::reset();
		Prom_Characteristics::reset();
		Marketplace_Registry::reset();
	}

	/**
	 * Settings mapping «Колір» and «Сезон» of 30807 to site attributes.
	 *
	 * @return array<string,string>
	 */
	private function settings(): array {
		return array(
			'prom_attribute_map' => json_encode(
				array(
					'30807' => array(
						'Колір' => 'pa_color',
						'Сезон' => 'pa_season',
					),
				),
				JSON_UNESCAPED_UNICODE
			),
		);
	}

	/**
	 * Stored JSON reads back; null is ignored, true is «Так», keys stay strings.
	 *
	 * @return void
	 */
	public function test_parse_and_encode() {
		$parsed = Prom_Characteristics::parse( '{"4846":" Чорний ","12971":["Поліестер","","Поліестер","Бавовна"],"5":1.5,"4917":false,"9":null,"140":true}' );

		$this->assertSame(
			array(
				'4846'  => 'Чорний',
				'12971' => array( 'Поліестер', 'Бавовна' ),
				'5'     => '1.5',
				'4917'  => false,
				'140'   => 'Так',
			),
			$parsed
		);

		$this->assertSame( '{"4846":"Чорний","12971":["Поліестер","Бавовна"],"5":"1.5","4917":false,"140":"Так"}', Prom_Characteristics::encode( $parsed ) );
		$this->assertSame( '{"0":"a"}', Prom_Characteristics::encode( array( 'a' ) ), 'Always an object' );
		$this->assertSame( '', Prom_Characteristics::encode( array() ) );
		$this->assertSame( array(), Prom_Characteristics::parse( 'not json' ) );
	}

	/**
	 * A category's characteristics are keyed by the Prom attribute id, recommended first.
	 *
	 * @return void
	 */
	public function test_attributes_of_a_category() {
		$attrs = Prom_Characteristics::attributes( '30807' );
		$keys  = array_column( $attrs, 'key' );

		$this->assertSame( array( '1315', '4469', '4917' ), array_slice( $keys, 0, 3 ), 'Стать, Сезон, Вид виробу are recommended' );
		$this->assertTrue( $attrs[0]['recommended'] );
		$this->assertContains( '4846', $keys );
		$this->assertSame( array(), Prom_Characteristics::attributes( '999999' ) );
	}

	/**
	 * Values are checked against the official list of the category, by type.
	 *
	 * @return void
	 */
	public function test_clean_by_type() {
		$color = array(
			'id'      => '4846',
			'name'    => 'Колір',
			'name_ru' => 'Цвет',
			'type'    => 'singleselect',
		);

		$this->assertSame( 'Чорний', Prom_Characteristics::clean( $color, 'чорний', '30807' ) );
		$this->assertSame( 'Чорний', Prom_Characteristics::clean( $color, 'Черный', '30807' ), 'Russian name' );
		$this->assertSame( 'Чорний', Prom_Characteristics::clean( $color, '30810', '30807' ), 'Value id' );
		$this->assertNull( Prom_Characteristics::clean( $color, 'Мультикам', '30807' ), 'Not on the list' );

		$grill = array(
			'id'      => '137',
			'name'    => 'Тип гриля',
			'name_ru' => 'Тип гриля',
			'type'    => 'multiselect',
		);

		$this->assertSame( 'електричний, газовий', Prom_Characteristics::clean( $grill, array( 'Електричний', 'газовый', 'вигаданий' ), '29' ) );
		$this->assertSame( 'газовий', Prom_Characteristics::clean( $grill, 'газовий|вигаданий', '29' ) );
		$this->assertNull( Prom_Characteristics::clean( $grill, 'вигаданий', '29' ) );

		$weight = array(
			'id'   => '5',
			'name' => 'Вага',
			'type' => 'real',
		);

		$this->assertSame( '1.5', Prom_Characteristics::clean( $weight, '1,50', '29' ) );
		$this->assertNull( Prom_Characteristics::clean( $weight, 'легка', '29' ) );

		$warranty = array(
			'id'   => '100',
			'name' => 'Гарантійний термін',
			'type' => 'integer',
		);

		$this->assertSame( '12', Prom_Characteristics::clean( $warranty, '12', '29' ) );
		$this->assertNull( Prom_Characteristics::clean( $warranty, '1.5', '29' ) );

		$steam = array(
			'id'   => '140',
			'name' => 'Приготування на пару',
			'type' => 'bool',
		);

		$this->assertSame( 'Так', Prom_Characteristics::clean( $steam, 'да', '29' ) );
		$this->assertSame( 'Ні', Prom_Characteristics::clean( $steam, 'ні', '29' ) );
		$this->assertNull( Prom_Characteristics::clean( $steam, 'може', '29' ) );

		$this->assertSame( '94% поліестер, 6% спандекс', Prom_Characteristics::clean( array( 'type' => 'free' ), '94% поліестер, 6% спандекс', '30807' ) );
	}

	/**
	 * Overrides replace mapped values; false removes one; values that do not fit
	 * the category are not sent.
	 *
	 * @return void
	 */
	public function test_apply_replaces_removes_and_skips_what_does_not_fit() {
		$row = array(
			Prom_Characteristics::COLUMN => '{"4469":"зима","4846":false,"2715":"Неіснуюча","Вид виробу":"Куртка","999":"x"}',
		);

		$params = Prom_Characteristics::apply_overrides(
			array(
				array( 'Колір', 'Чорний' ),
				array( 'Сезон', 'Літо' ),
				array( 'Матеріал', 'Бавовна' ),
			),
			'30807',
			$this->settings(),
			$row
		);

		$this->assertSame(
			array(
				array( 'Матеріал', 'Бавовна' ),
				array( 'Сезон', 'Зима' ),
				array( 'Вид виробу', 'Куртка' ),
			),
			$params
		);
	}

	/**
	 * A characteristic the variations differ by stays theirs, even when the product overrides it.
	 *
	 * @return void
	 */
	public function test_apply_leaves_variation_axes_alone() {
		$parent = array(
			Prom_Characteristics::COLUMN      => '{"4846":"Олива","4469":"Зима"}',
			Prom_Characteristics::AXES_COLUMN => 'Колір|Розмір',
		);

		$params = Prom_Characteristics::apply_overrides(
			array( array( 'Колір', 'Чорний' ) ),
			'30807',
			$this->settings(),
			array( 'ID' => '11' ),
			$parent
		);

		$this->assertSame( array( array( 'Колір', 'Чорний' ), array( 'Сезон', 'Зима' ) ), $params );
	}

	/**
	 * The feed sends the override under the Prom name.
	 *
	 * @return void
	 */
	public function test_feed_offer_uses_overrides() {
		$settings = array_merge(
			$this->settings(),
			array(
				'shop_name'                  => 'Shop',
				'company_name'               => 'Shop Ltd',
				'site_url'                   => 'https://shop.test',
				'currency'                   => 'UAH',
				'default_portal_category_id' => '30807',
			)
		);

		$row = array(
			'ID'                         => '10',
			'Type'                       => 'simple',
			'SKU'                        => 'SKU-10',
			'Name'                       => 'Куртка',
			'Published'                  => '1',
			'In stock?'                  => '1',
			'Regular price'              => '1000',
			'Categories'                 => 'Одяг > Куртки',
			'Images'                     => 'https://shop.test/a.jpg',
			'Attribute 1 name'           => 'Колір',
			'Attribute 1 value(s)'       => 'Чорний',
			'Attribute 1 visible'        => '1',
			'Attribute 2 name'           => 'Матеріал',
			'Attribute 2 value(s)'       => 'Бавовна',
			'Attribute 2 visible'        => '1',
			Prom_Characteristics::COLUMN => '{"4469":"Зима","4846":false}',
		);

		$res = ( new Prom_Feed() )->process_unit(
			array(
				'kind' => 'simple',
				'row'  => $row,
			),
			new \F2000CS\Marketplace_Category_Tree(),
			$settings
		);

		$this->assertSame( 1, $res['exported'] );
		$this->assertStringContainsString( '<param name="Сезон">Зима</param>', $res['xml'] );
		$this->assertStringContainsString( '<param name="Матеріал">Бавовна</param>', $res['xml'] );
		$this->assertStringNotContainsString( 'name="Колір"', $res['xml'] );
	}

	/**
	 * Each characteristic says where its value comes from.
	 *
	 * @return void
	 */
	public function test_product_rows_states() {
		$data = Prom_Characteristics::product_rows(
			'30807',
			array(
				array( 'Колір', 'Чорний' ),
				array( 'Стать', 'Чоловіча' ),
				array( 'Розмір чоловічого одягу (UA)', '48, 50' ),
			),
			Prom_Characteristics::parse( '{"4469":"Зима","1315":false,"2715":"Неіснуюча","999":"x"}' ),
			$this->settings(),
			'Розмір чоловічого одягу (UA)'
		);

		$rows = array_column( $data['rows'], null, 'key' );

		$this->assertSame( 'mapped', $rows['4846']['state'] );
		$this->assertSame( 'Чорний', $rows['4846']['mapped'] );
		$this->assertSame( 'Колір', $rows['4846']['mapped_from'] );
		$this->assertSame( 'pa_color', $rows['4846']['mapped_key'] );
		$this->assertTrue( $rows['4846']['mapped_official'] );
		$this->assertSame( 'manual', $rows['4469']['state'] );
		$this->assertSame( 'Зима', $rows['4469']['manual'] );
		$this->assertSame( 'off', $rows['1315']['state'] );
		$this->assertSame( 'empty', $rows['4917']['state'] );
		$this->assertSame( 'axis', $rows['5100']['state'] );
		$this->assertSame( array( '2715', '999' ), array_map( 'strval', array_keys( $data['stale'] ) ) );
		$this->assertSame( 'invalid', $data['stale']['2715']['reason'] );
		$this->assertSame( 'missing', $data['stale']['999']['reason'] );
	}

	/**
	 * A multi-choice value set by hand comes back as its list of official values,
	 * so the editor preselects them without splitting the text on commas.
	 *
	 * @return void
	 */
	public function test_product_rows_keep_multi_choice_list() {
		$data = Prom_Characteristics::product_rows( '29', array(), Prom_Characteristics::parse( '{"137":["Електричний","газовый","вигаданий"]}' ), array() );
		$rows = array_column( $data['rows'], null, 'key' );

		$this->assertSame( 'manual', $rows['137']['state'] );
		$this->assertSame( 'електричний, газовий', $rows['137']['manual'] );
		$this->assertSame( array( 'електричний', 'газовий' ), $rows['137']['manual_values'] );
		$this->assertSame( '{"a":"Чорний/Білий"}', Marketplace_Text::json( array( 'a' => 'Чорний/Білий' ), JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Saving keeps what the form did not show and drops what it was asked to.
	 *
	 * @return void
	 */
	public function test_save_characteristics() {
		Prom_Characteristics::save( 7, array( 'Сезон' => 'Літо', '999' => 'з іншої категорії', '888' => 'стара' ) );

		Prom_Characteristics_Admin::save_characteristics(
			7,
			array(
				'f2000cs_prom_chars_cat'  => '30807',
				'f2000cs_prom_chars_keys' => '["4469","4846","1315","12971","2715"]',
				'f2000cs_prom_chars'      => array(
					'4469'  => 'Зима',
					'4846'  => '',
					'1315'  => '__off',
					'2715'  => array( 'Софтшел', '' ),
					'12971' => '',
				),
				'f2000cs_prom_chars_off'  => array( '12971' => '1' ),
				'f2000cs_prom_chars_drop' => array( '888' ),
			)
		);

		$this->assertSame(
			array(
				'999'   => 'з іншої категорії',
				'1315'  => false,
				'12971' => false,
				'2715'  => array( 'Софтшел' ),
				'4469'  => 'Зима',
			),
			$this->sorted_like( Prom_Characteristics::load( 7 ), array( '999', '1315', '12971', '2715', '4469' ) )
		);
	}

	/**
	 * The mapped category stores nothing; another one is set by hand.
	 *
	 * @return void
	 */
	public function test_save_category() {
		Prom_Characteristics_Admin::save_category(
			8,
			array(
				'f2000cs_prom_cat'        => '35402',
				'f2000cs_prom_cat_mapped' => '30807',
			)
		);
		$this->assertSame( '35402', get_post_meta( 8, '_f2000cs_prom_category_id', true ) );

		Prom_Characteristics_Admin::save_category(
			8,
			array(
				'f2000cs_prom_cat'        => '30807',
				'f2000cs_prom_cat_mapped' => '30807',
			)
		);
		$this->assertSame( '', get_post_meta( 8, '_f2000cs_prom_category_id', true ) );

		update_post_meta( 8, '_f2000cs_prom_category_id', '35402' );
		Prom_Characteristics_Admin::save_category(
			8,
			array(
				'f2000cs_prom_cat'        => 'map',
				'f2000cs_prom_cat_mapped' => '30807',
			)
		);
		$this->assertSame( '', get_post_meta( 8, '_f2000cs_prom_category_id', true ) );
	}

	/**
	 * The table: mapped value first in the list, «Не передавати», statuses, folded rest.
	 *
	 * @return void
	 */
	public function test_rows_html() {
		$data = Prom_Characteristics::product_rows(
			'30807',
			array( array( 'Колір', 'Чорний' ) ),
			Prom_Characteristics::parse( '{"4469":"Зима","2715":"Неіснуюча"}' ),
			$this->settings()
		);

		$html = Prom_Characteristics_Admin::rows_html( $data, '30807' );

		$this->assertStringContainsString( 'name="f2000cs_prom_chars_cat" value="30807"', $html );
		$this->assertStringContainsString( '<optgroup label="З мапінгу"><option value="" selected>Чорний</option></optgroup>', $html );
		$this->assertStringContainsString( '<option value="Зима" selected>Зима</option>', $html );
		$this->assertStringContainsString( '<option value="__off">Не передавати на Prom</option>', $html );
		$this->assertStringContainsString( 'data-key="4846" data-type="singleselect" data-state="mapped"', $html );
		$this->assertStringContainsString( 'f2000cs-prom-badge is-manual', $html );
		$this->assertStringContainsString( 'f2000cs-prom-chars__more', $html, 'Unfilled optional characteristics are folded' );
		$this->assertStringContainsString( 'name="f2000cs_prom_chars_drop[]" value="2715"', $html );
		$this->assertStringContainsString( 'name="f2000cs_prom_chars[12971]"', $html, 'Free text input for «Склад»' );
		$this->assertStringContainsString( 'заповнено <strong data-f2000cs-filled>2</strong> з <span data-f2000cs-total>14</span>', $html );

		$none = Prom_Characteristics_Admin::rows_html( array( 'rows' => array(), 'stale' => array() ), '302121' );
		$this->assertStringContainsString( 'ще немає списку характеристик', $none );
	}

	/**
	 * Order an array by the given keys (for a stable comparison).
	 *
	 * @param array<string,mixed> $arr  Array.
	 * @param array<int,string>   $keys Keys.
	 * @return array<string,mixed>
	 */
	private function sorted_like( array $arr, array $keys ): array {
		$out = array();

		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $arr ) ) {
				$out[ $key ] = $arr[ $key ];
			}
		}

		$this->assertCount( count( $out ), $arr, 'No other keys' );

		return $out;
	}
}
