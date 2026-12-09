<?php
/**
 * Bulk export / import of «Характеристики Prom» (includes/marketplace/class-prom-chars-exchange.php).
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Marketplace_Registry;
use F2000CS\Prom_Characteristics;
use F2000CS\Prom_Chars_Exchange;
use F2000CS\Prom_Recommendations;

require_once __DIR__ . '/../../admin/class-prom-characteristics-admin.php';

final class F2000CS_Unit_PromCharsExchangeTest extends F2000CS_Unit_TestCase {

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
	 * Context of a product in 30807 with «Колір» on the site.
	 *
	 * @param int    $id       Product id.
	 * @param string $category Prom category.
	 * @return array
	 */
	private function ctx( int $id = 7, string $category = '30807' ): array {
		return array(
			'id'       => $id,
			'settings' => array(),
			'row'      => array(
				'ID'                    => (string) $id,
				'Type'                  => 'variable',
				'SKU'                   => 'VT_1',
				'Name'                  => 'Куртка тактична софтшел',
				'Description'           => '<p>Куртка з <b>софтшелу</b>, для осені й весни.</p>[gallery ids="1"]',
				'Short description'     => '',
				'Permalink'             => 'https://example.com/kurtka/',
				'Brands'                => 'Helikon',
				'Attribute 1 name'      => 'Колір',
				'Attribute 1 value(s)'  => 'Чорний',
				'Attribute 1 visible'   => '1',
				'Meta: prom_axes'       => '',
			),
			'mapped'   => $category,
			'manual'   => '',
			'category' => $category,
		);
	}

	/**
	 * The export line lists what is empty, what is known, and plain text.
	 *
	 * @return void
	 */
	public function test_export_item() {
		Prom_Characteristics::save( 7, array( '4469' => 'Зима' ) );

		$item = Prom_Chars_Exchange::export_item( $this->ctx() );
		$fill = array_column( $item['fill'], null, 'key' );

		$this->assertSame( 7, $item['id'] );
		$this->assertSame( '30807', $item['category']['id'] );
		$this->assertSame( 'mapped', $item['category']['source'] );
		$this->assertSame( 'Куртка з софтшелу, для осені й весни.', $item['text'] );
		$this->assertSame( array( 'Колір' => 'Чорний' ), $item['site_attributes'] );
		$this->assertSame( 'Чорний', $item['known']['Колір'], 'Mapped values are context' );
		$this->assertSame( 'Зима', $item['known']['Сезон'], 'Hand-set values are context' );
		$this->assertArrayHasKey( '1315', $fill );
		$this->assertArrayNotHasKey( '4846', $fill, 'Mapped: not to fill' );
		$this->assertArrayNotHasKey( '4469', $fill, 'Set by hand: not to fill' );
		$this->assertTrue( $fill['1315']['recommended'] );
		$this->assertSame( '1315', $item['fill'][0]['key'], 'Recommended first' );

		$this->assertNull( Prom_Chars_Exchange::export_item( $this->ctx( 8, '' ) ), 'No Prom category' );
	}

	/**
	 * The dictionary has the official values of every characteristic of the category.
	 *
	 * @return void
	 */
	public function test_dictionary() {
		$dict = Prom_Chars_Exchange::dictionary( '30807' );

		$this->assertSame( 'Стать', $dict['1315']['name'] );
		$this->assertSame( array( 'Унісекс', 'Жіноча', 'Чоловіча' ), $dict['1315']['values'] );
		$this->assertContains( 'Чорний', $dict['4846']['values'] );
	}

	/**
	 * Only empty characteristics are filled, with official values; the rest is reported.
	 *
	 * @return void
	 */
	public function test_import_fills_only_empty_and_checks_values() {
		Prom_Characteristics::save( 7, array( '4469' => 'Літо' ) );

		$values = array(
			'1315'   => 'чоловіча',
			'Сезон'  => 'Зима',
			'4846'   => 'Білий',
			'4917'   => 'Скафандр',
			'999999' => 'x',
			'5100'   => null,
		);

		$dry = Prom_Chars_Exchange::import_item( $this->ctx(), $values, true );
		$this->assertSame( 'would_change', $dry['status'] );
		$this->assertSame( array( '4469' => 'Літо' ), Prom_Characteristics::load( 7 ), 'Dry run writes nothing' );

		$report = Prom_Chars_Exchange::import_item( $this->ctx(), $values );

		$this->assertSame( 'changed', $report['status'] );
		$this->assertSame( '{"4469":"Літо"}', $report['before'] );
		$this->assertSame( array( array( '1315', 'Стать', '', 'Чоловіча' ) ), $report['changes'] );
		$this->assertSame( array( '4469', '4846' ), array_column( $report['skipped'], 0 ), 'Hand-set and mapped are kept' );
		$this->assertSame( array( '4917', '999999' ), array_column( $report['rejected'], 0 ) );
		$this->assertSame(
			array(
				'4469' => 'Літо',
				'1315' => 'Чоловіча',
			),
			Prom_Characteristics::load( 7 )
		);

		$again = Prom_Chars_Exchange::import_item( $this->ctx(), array( '1315' => 'Жіноча' ) );
		$this->assertSame( 'unchanged', $again['status'], 'A filled value is not replaced' );

		$forced = Prom_Chars_Exchange::import_item( $this->ctx(), array( '1315' => 'Жіноча' ), false, true );
		$this->assertSame( 'changed', $forced['status'] );
		$this->assertSame( 'Жіноча', Prom_Characteristics::load( 7 )['1315'] );
	}

	/**
	 * Restore puts the meta back as it was, or removes it.
	 *
	 * @return void
	 */
	public function test_restore() {
		Prom_Characteristics::save( 7, array( '1315' => 'Жіноча' ) );

		Prom_Chars_Exchange::restore( 7, '{"4469":"Літо"}' );
		$this->assertSame( array( '4469' => 'Літо' ), Prom_Characteristics::load( 7 ) );

		Prom_Chars_Exchange::restore( 7, '' );
		$this->assertSame( '', get_post_meta( 7, Prom_Characteristics::META, true ) );
	}
}
