<?php
/**
 * Unit tests for Prom_Dynamic_Pricing and its integration with Prom_Feed.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Marketplace_Category_Tree;
use F2000CS\Marketplace_WC_Source;
use F2000CS\Prom_Dynamic_Pricing;
use F2000CS\Prom_Feed;

class PromDynamicPricingTest extends F2000CS_Unit_TestCase {

	protected function setUp(): void {
		parent::setUp();
		Prom_Dynamic_Pricing::reset();
	}

	public function test_bundled_commissions_load_known_categories(): void {
		$all = Prom_Dynamic_Pricing::all_commissions();
		$this->assertGreaterThan( 4000, count( $all ) );

		$this->assertSame( 1.0, Prom_Dynamic_Pricing::commission( '30807' ) );
		$this->assertSame( 20.19, Prom_Dynamic_Pricing::commission( '35506' ) );
		$this->assertSame( 10.1, Prom_Dynamic_Pricing::commission( '35506', 'econom' ) );
		$this->assertSame( 25.24, Prom_Dynamic_Pricing::commission( '35506', 'more_sales' ) );
		$this->assertSame( 30.29, Prom_Dynamic_Pricing::commission( '35506', 'turbo' ) );
		$this->assertNull( Prom_Dynamic_Pricing::commission( '999999999' ) );
	}

	public function test_default_zero_margin_leaves_prices_untouched(): void {
		$settings = Prom_Dynamic_Pricing::settings();
		$this->assertSame( 'none', $settings['rounding'] );
		$this->assertSame( 'margin', $settings['default']['type'] );
		$this->assertSame( 0.0, $settings['default']['value'] );

		$this->assertSame( array( 1000.0, 1200.0 ), Prom_Dynamic_Pricing::apply_pair( 1000.0, 1200.0, '35506' ) );
		$this->assertSame( array( 1000.0, null ), Prom_Dynamic_Pricing::apply_pair( 1000.0, null, '35506' ) );
	}

	public function test_margin_markup_and_fixed_calculations(): void {
		Prom_Dynamic_Pricing::save_settings(
			array(
				'rounding' => 'none',
				'rules'    => array(
					'35506' => array(
						'type'  => 'margin',
						'value' => 15,
					),
					'30503' => array(
						'type'  => 'markup',
						'value' => 15,
					),
					'30807' => array(
						'type'  => 'fixed',
						'value' => 100,
					),
				),
			)
		);

		// Margin 15%: 1000 / 0.85 = 1176.47.
		$this->assertSame( array( 1176.47, null ), Prom_Dynamic_Pricing::apply_pair( 1000.0, null, '35506' ) );
		// Markup 15%: 1000 * 1.15 = 1150.
		$this->assertSame( array( 1150.0, 1380.0 ), Prom_Dynamic_Pricing::apply_pair( 1000.0, 1200.0, '30503' ) );
		// Fixed +100: 1000 + 100 = 1100.
		$this->assertSame( array( 1100.0, 1300.0 ), Prom_Dynamic_Pricing::apply_pair( 1000.0, 1200.0, '30807' ) );
	}

	public function test_rounding_modes_and_discount_preservation(): void {
		$this->assertSame( 1176.47, Prom_Dynamic_Pricing::round_price( 1176.47, 'none' ) );
		$this->assertSame( 1176.0, Prom_Dynamic_Pricing::round_price( 1176.47, '1' ) );
		$this->assertSame( 1175.0, Prom_Dynamic_Pricing::round_price( 1176.47, '5' ) );
		$this->assertSame( 1180.0, Prom_Dynamic_Pricing::round_price( 1176.47, '10' ) );

		// Small real discount should not collapse onto the same price after 10 UAH rounding.
		Prom_Dynamic_Pricing::save_settings(
			array(
				'rounding' => '10',
				'default'  => array(
					'type'  => 'margin',
					'value' => 10,
				),
			)
		);

		list( $new_price, $new_old ) = Prom_Dynamic_Pricing::apply_pair( 100.0, 102.0, '' );
		$this->assertSame( 110.0, $new_price );
		$this->assertSame( 120.0, $new_old );
	}

	public function test_sanitize_clamps_margin_and_keeps_custom_commission(): void {
		$saved = Prom_Dynamic_Pricing::save_settings(
			array(
				'rounding' => 'invalid',
				'default'  => array(
					'type'  => 'bogus',
					'value' => -5,
				),
				'rules'    => array(
					'30807' => array(
						'type'       => 'margin',
						'value'      => 150,
						'commission' => '1', // Same as TSV -> normalized to null.
					),
					'35506' => array(
						'type'       => 'margin',
						'value'      => '0',
						'commission' => '18.5', // Differs from TSV (20.19) -> kept.
					),
				),
			)
		);

		$this->assertSame( 'none', $saved['rounding'] );
		$this->assertSame( 'margin', $saved['default']['type'] );
		$this->assertSame( 0.0, $saved['default']['value'] );
		$this->assertSame( 99.99, $saved['rules']['30807']['value'] );
		$this->assertNull( $saved['rules']['30807']['commission'] );
		$this->assertSame( 18.5, $saved['rules']['35506']['commission'] );
	}

	public function test_prom_feed_applies_dynamic_pricing_using_synced_prosale_category_and_fake_discount(): void {
		Prom_Dynamic_Pricing::save_settings(
			array(
				'rounding' => '1',
				'rules'    => array(
					'35506' => array(
						'type'  => 'margin',
						'value' => 20,
					),
				),
			)
		);

		$feed = new Prom_Feed();
		$tree = new Marketplace_Category_Tree();

		$row = array(
			'ID'                                          => '101',
			'SKU'                                         => 'TSHIRT-1',
			'Name'                                        => 'Футболка тактична',
			'Description'                                 => 'Опис товару',
			'Regular price'                               => '800',
			'Sale price'                                  => '',
			'Images'                                      => 'https://example.org/img.jpg',
			'Categories'                                  => 'Одяг > Футболки',
			'In stock?'                                   => '1',
			Marketplace_WC_Source::PROM_CATEGORY_COLUMN         => '30807',
			Marketplace_WC_Source::PROM_CURRENT_CATEGORY_COLUMN => '35506',
		);

		$settings = array(
			'currency'               => 'UAH',
			'regular_price_only'     => '1',
			'fake_discount_percent'  => '20',
			'max_pictures'           => 10,
		);

		list( $xml, $skipped ) = $feed->compose_offer( $tree, $settings, $row, null, '' );

		$this->assertSame( 0, $skipped );
		$this->assertNotNull( $xml );
		// 800 / (1 - 0.20) = 1000; fake discount 20% on top -> oldprice 1250.
		$this->assertStringContainsString( '<price>1000</price>', $xml );
		$this->assertStringContainsString( '<oldprice>1250</oldprice>', $xml );
	}

	public function test_apply_category_commissions_and_render_panel_smoke(): void {
		global $wpdb;
		$wpdb->results_queue[] = array(
			(object) array(
				'cat_id'   => '30807',
				'cat_name' => 'Тактическая и форменная одежда',
				'cnt'      => 100,
			),
			(object) array(
				'cat_id'   => '35506',
				'cat_name' => 'Мужские футболки и майки',
				'cnt'      => 50,
			),
		);

		$res = Prom_Dynamic_Pricing::apply_category_commissions( '1' );
		$this->assertSame( 2, $res['updated'] );
		$this->assertSame( array(), $res['missing'] );
		$this->assertSame( '1', $res['settings']['rounding'] );
		$this->assertSame( 1.0, $res['settings']['rules']['30807']['value'] );
		$this->assertSame( 20.19, $res['settings']['rules']['35506']['value'] );

		$this->assertStringContainsString( '2', Prom_Dynamic_Pricing::summary() );

		$wpdb->results_queue[] = array(
			(object) array(
				'cat_id'   => '35506',
				'cat_name' => 'Мужские футболки и майки',
				'cnt'      => 50,
			),
		);
		$html = $this->capture(
			static function () {
				Prom_Dynamic_Pricing::render_panel();
			}
		);
		$this->assertStringContainsString( 'f2000cs_prom_pricing_save', $html );
		$this->assertStringContainsString( '20.19', $html );
		$this->assertStringContainsString( 'f2000cs-prom-pricing-apply-all', $html );
	}

	public function test_rounding_never_goes_below_the_site_price(): void {
		Prom_Dynamic_Pricing::save_settings(
			array(
				'rounding' => '10',
				'default'  => array(
					'type'  => 'margin',
					'value' => 15,
				),
			)
		);

		$this->assertSame( array( 4.71, null ), Prom_Dynamic_Pricing::apply_pair( 4.0, null, '' ) );
		$this->assertSame( array( 4.71, 5.88 ), Prom_Dynamic_Pricing::apply_pair( 4.0, 5.0, '' ) );
		$this->assertSame( array( 120.0, null ), Prom_Dynamic_Pricing::apply_pair( 100.0, null, '' ) );

		foreach ( array( '1', '5', '10' ) as $rounding ) {
			foreach ( array( 0.3, 1, 4, 7, 12, 101, 999 ) as $price ) {
				$settings = array(
					'rounding' => $rounding,
					'default'  => array(
						'type'  => 'markup',
						'value' => 1.0,
					),
					'rules'    => array(),
				);
				$this->assertGreaterThanOrEqual( (float) $price, Prom_Dynamic_Pricing::apply_pair( (float) $price, null, '', $settings )[0], $price . ' / ' . $rounding );
			}
		}
	}

	public function test_fixed_amount_and_rounding_name_the_feed_currency(): void {
		$this->assertStringContainsString( 'грн', Prom_Dynamic_Pricing::type_labels()['fixed'] );

		\F2000CS\Marketplace_Registry::save_settings( 'prom', array( 'currency' => 'USD' ) );
		$this->assertSame( 'USD', Prom_Dynamic_Pricing::currency_label() );
		$this->assertStringContainsString( '+ USD', Prom_Dynamic_Pricing::type_labels()['fixed'] );
		$this->assertStringContainsString( '10 USD', Prom_Dynamic_Pricing::rounding_labels()['10'] );
	}

	public function test_rules_cut_off_from_the_form_are_kept(): void {
		$row = static function ( $value ): array {
			return array(
				'commission' => '',
				'type'       => 'margin',
				'value'      => $value,
			);
		};

		Prom_Dynamic_Pricing::save_settings(
			array(
				'rules' => array(
					'30807' => $row( 5 ),
					'35506' => $row( 7 ),
					'30503' => $row( 9 ),
				),
			)
		);

		// The form ends in the middle of the second row; the first is reset to 0.
		$rules = Prom_Dynamic_Pricing::posted_rules(
			array(
				'30807' => $row( '0' ),
				'35506' => array( 'commission' => '' ),
			),
			''
		);
		$saved = Prom_Dynamic_Pricing::save_settings( array( 'rules' => $rules ) )['rules'];
		$this->assertArrayNotHasKey( '30807', $saved );
		$this->assertSame( 7.0, $saved['35506']['value'] );
		$this->assertSame( 9.0, $saved['30503']['value'] );

		// The packed field carries every row and wins over the form fields.
		$many = array();
		for ( $i = 1; $i <= 500; $i++ ) {
			$many[ 40000 + $i ] = $row( '3' );
		}
		$rules = Prom_Dynamic_Pricing::posted_rules( array( '35506' => $row( '1' ) ), (string) json_encode( $many ) );
		$saved = Prom_Dynamic_Pricing::save_settings( array( 'rules' => $rules ) )['rules'];
		$this->assertCount( 502, $saved );
		$this->assertSame( 3.0, $saved['40500']['value'] );
		$this->assertSame( 7.0, $saved['35506']['value'] );
	}
}
