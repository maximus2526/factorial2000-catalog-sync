<?php
/**
 * Prom vendor normalization: one brand per offer.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Prom_Feed;

final class F2000CS_Unit_PromVendorTest extends F2000CS_Unit_TestCase {

	/**
	 * Without preferred-vendor overrides, the first non-placeholder brand wins.
	 *
	 * @return void
	 */
	public function test_multi_brand_picks_first_by_default() {
		$this->assertSame( 'Alpha', Prom_Feed::apply_vendor_for_prom( 'Alpha, Beta', array() ) );
		$this->assertSame( 'Beta', Prom_Feed::apply_vendor_for_prom( 'Beta, Alpha', array() ) );
	}

	/**
	 * Placeholders drop out and the real brand stays.
	 *
	 * @return void
	 */
	public function test_placeholder_brand_is_dropped() {
		$this->assertSame( 'Acme', Prom_Feed::apply_vendor_for_prom( 'Без бренду, Acme', array() ) );
		$this->assertSame( 'Acme', Prom_Feed::apply_vendor_for_prom( 'Невідомий виробник, Acme', array() ) );
	}

	/**
	 * Single vendors are untouched.
	 *
	 * @return void
	 */
	public function test_single_vendor_is_untouched() {
		$this->assertSame( 'Acme', Prom_Feed::apply_vendor_for_prom( 'Acme', array() ) );
		$this->assertSame( 'Власне виробництво', Prom_Feed::apply_vendor_for_prom( '', array( 'default_vendor' => 'Власне виробництво' ) ) );
	}
}
