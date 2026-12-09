<?php
/**
 * Prom recommended attributes and site-attribute mapping.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Prom_Recommendations;

if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
	/**
	 * Small site attribute catalogue for the tests.
	 *
	 * @return array<int, object>
	 */
	function wc_get_attribute_taxonomies() {
		return array(
			(object) array(
				'attribute_name'  => 'gender',
				'attribute_label' => 'Стать',
				'attribute_type'  => 'select',
			),
			(object) array(
				'attribute_name'  => 'season',
				'attribute_label' => 'Сезон',
				'attribute_type'  => 'select',
			),
			(object) array(
				'attribute_name'  => 'color',
				'attribute_label' => 'Колір',
				'attribute_type'  => 'select',
			),
			(object) array(
				'attribute_name'  => 'product_kind',
				'attribute_label' => 'Вид виробу',
				'attribute_type'  => 'select',
			),
		);
	}
}

final class F2000CS_Unit_PromRecommendationsTest extends F2000CS_Unit_TestCase {

	/**
	 * Reset the loader between tests.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Prom_Recommendations::reset();
	}

	/**
	 * The bundled file is the full Prom list.
	 *
	 * @return void
	 */
	public function test_bundled_data_loads() {
		$all = Prom_Recommendations::all();

		$this->assertCount( 3123, $all );
		$this->assertArrayHasKey( '30807', $all );
		$this->assertSame( array( 'Стать', 'Сезон', 'Вид виробу' ), $all['30807']['attrs_uk'] );
		$this->assertSame( array( 'Пол', 'Сезон', 'Вид изделия' ), $all['30807']['attrs_ru'] );
	}

	/**
	 * A category lists Prom's recommended characteristics first, then every other one
	 * from the cabinet export, each once, with its type and unit.
	 *
	 * @return void
	 */
	public function test_selected_categories_have_recommended_attributes() {
		$categories = Prom_Recommendations::categories( array( '30807', '999999' ) );
		$attrs      = $categories['30807']['attrs'];
		$names      = array_column( $attrs, 'name' );

		$this->assertSame( array( 'Стать', 'Сезон', 'Вид виробу' ), array_slice( $names, 0, 3 ) );
		$this->assertSame( array( true, true, true ), array_slice( array_column( $attrs, 'recommended' ), 0, 3 ) );
		$this->assertSame( 'Пол', $attrs[0]['name_ru'] );
		$this->assertSame( 'singleselect', $attrs[0]['type'], 'A recommended one takes its type from the full list' );
		$this->assertCount( 14, $attrs, 'All 14 characteristics of the category' );
		$this->assertSame( $names, array_values( array_unique( $names ) ), 'Each characteristic once' );

		$colour = $attrs[ array_search( 'Колір', $names, true ) ];

		$this->assertFalse( $colour['recommended'] );
		$this->assertSame( 'Цвет', $colour['name_ru'] );

		$this->assertArrayHasKey( '999999', $categories );
		$this->assertSame( array(), $categories['999999']['attrs'] );
	}

	/**
	 * A category Prom gives no recommendations for still has its characteristics.
	 *
	 * @return void
	 */
	public function test_category_without_recommendations_has_every_characteristic() {
		$this->assertNull( Prom_Recommendations::category( '513' ) );

		$attrs = Prom_Recommendations::categories( array( '513' ) )['513']['attrs'];

		$this->assertCount( 27, $attrs );
		$this->assertSame( array( false ), array_values( array_unique( array_column( $attrs, 'recommended' ) ) ) );

		$weight = array_values(
			array_filter(
				Prom_Recommendations::category_attributes( '29' ),
				static function ( $attr ) {
					return 'Вага' === $attr['name'];
				}
			)
		);

		$this->assertSame( array( 'id' => '5', 'name' => 'Вага', 'name_ru' => 'Вес', 'type' => 'real', 'unit' => 'кг' ), $weight[0] );
	}

	/**
	 * Exact names match, including the Russian name as a fallback.
	 *
	 * @return void
	 */
	public function test_exact_name_matching() {
		$this->assertSame( 'pa_gender', Prom_Recommendations::match( 'Стать', 'Пол' ) );
		$this->assertSame( 'pa_season', Prom_Recommendations::match( 'Сезон', 'Сезон' ) );
		$this->assertSame( 'pa_product_kind', Prom_Recommendations::match( 'Вид виробу', 'Вид изделия' ) );
		$this->assertSame( '', Prom_Recommendations::match( 'Невідома характеристика', 'Неизвестная' ) );
	}

	/**
	 * A mapping is stored as compact UTF-8 JSON without empty rows.
	 *
	 * @return void
	 */
	public function test_mapping_is_sanitized_to_json() {
		$map = Prom_Recommendations::sanitize_map_array(
			array(
				'30807' => array(
					'Стать' => 'pa_gender',
					''      => 'pa_color',
				),
				'abc'   => array( 'Сезон' => 'pa_season' ),
			)
		);

		$this->assertSame( array( '30807' => array( 'Стать' => 'pa_gender' ) ), $map );
		$this->assertSame( '{"30807":{"Стать":"pa_gender"}}', Prom_Recommendations::sanitize_json( $map ) );
	}

	/**
	 * The feed schema stores the mapping as sanitized JSON.
	 *
	 * @return void
	 */
	public function test_feed_schema_sanitizes_the_mapping() {
		$feed = new \F2000CS\Prom_Feed();
		$out  = $feed->sanitize( array( 'prom_attribute_map' => '{"30807":{"Стать":"pa_gender","":"pa_color"}}' ) );

		$this->assertSame( '{"30807":{"Стать":"pa_gender"}}', $out['prom_attribute_map'] );
	}

	/**
	 * Mapped site attributes are renamed to the Prom characteristic, others stay.
	 *
	 * @return void
	 */
	public function test_feed_params_use_prom_names() {
		$settings = array(
			'prom_attribute_map' => json_encode(
				array(
					'30807' => array(
						'Стать'  => 'pa_gender',
						'Сезон'  => 'pa_season',
					),
				)
			),
		);

		$out = Prom_Recommendations::apply_params(
			array(
				array( 'Стать', 'Чоловіча' ),
				array( 'Стать', 'Чоловіча' ),
				array( 'Сезон', 'Літо' ),
				array( 'Матеріал', 'Бавовна' ),
			),
			'30807',
			$settings
		);

		$this->assertSame(
			array(
				array( 'Стать', 'Чоловіча' ),
				array( 'Сезон', 'Літо' ),
				array( 'Матеріал', 'Бавовна' ),
			),
			$out
		);
	}

	/**
	 * A different site label is renamed to the Prom name.
	 *
	 * @return void
	 */
	public function test_feed_renames_an_alias_to_the_prom_name() {
		add_filter(
			'f2000cs_prom_site_attributes',
			static function ( $attributes ) {
				$attributes['pa_gender']['label'] = 'Gender';

				return $attributes;
			}
		);

		$settings = array(
			'prom_attribute_map' => json_encode( array( '30807' => array( 'Стать' => 'pa_gender' ) ) ),
		);

		$this->assertSame(
			array( array( 'Стать', 'Чоловіча' ) ),
			Prom_Recommendations::apply_params( array( array( 'Gender', 'Чоловіча' ) ), '30807', $settings )
		);

		remove_filter( 'f2000cs_prom_site_attributes' );
	}

	/**
	 * Feed keeps all attributes when no category mapping exists.
	 *
	 * @return void
	 */
	public function test_without_mapping_params_are_untouched() {
		$params = array(
			array( 'Стать', 'Чоловіча' ),
			array( 'Сезон', 'Літо' ),
		);

		$this->assertSame( $params, Prom_Recommendations::apply_params( $params, '30807', array() ) );
	}
}
