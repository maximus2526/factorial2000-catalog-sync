<?php
/**
 * «Prom API» screen: the key (class-prom-api.php) and the Prom id fill for «Купити на Prom»
 * (class-prom-id-fill.php).
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Buy_On_Prom;
use F2000CS\Prom_Api;
use F2000CS\Prom_Id_Fill;

/**
 * Prom API key and Prom id fill tests.
 */
final class F2000CS_Unit_PromIdFillTest extends F2000CS_Unit_TestCase {

	/**
	 * Key, no pauses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		update_option( Prom_Api::TOKEN_OPTION, 'secret-key' );
		add_filter( 'f2000cs_prom_cat_sync_pause_ms', '__return_false' );
	}

	/**
	 * Stub one products/list page.
	 *
	 * @param int   $last_id  last_id of the request (0 = first page).
	 * @param array $products Products.
	 * @param int   $code     HTTP code.
	 * @param array $headers  Response headers.
	 * @return void
	 */
	private function page( int $last_id, array $products, int $code = 200, array $headers = array() ): void {
		$url = Prom_Api::API_BASE . '/products/list?limit=100' . ( $last_id > 0 ? '&last_id=' . $last_id : '' );

		F2000CS_Test_State::$http_get_responses[ $url ] = array(
			'response' => array( 'code' => $code ),
			'headers'  => $headers,
			'body'     => (string) json_encode( array( 'products' => $products ) ),
		);
	}

	/**
	 * Prom product.
	 *
	 * @param int    $id       Prom id.
	 * @param string $external external_id.
	 * @param string $status   Prom status.
	 * @param int    $base     variation_base_id (0 = not a variation).
	 * @return array
	 */
	private function item( int $id, string $external, string $status = 'on_display', int $base = 0 ): array {
		return array(
			'id'                => $id,
			'external_id'       => $external,
			'sku'               => '',
			'status'            => $status,
			'is_variation'      => $base > 0,
			'variation_base_id' => $base > 0 ? $base : null,
		);
	}

	/**
	 * Empty fields get the Prom id; a hand-set id stays; variations give their parent the group page.
	 *
	 * @return void
	 */
	public function test_fills_only_empty_ids() {
		F2000CS_Test_State::$post_types[10] = 'product';
		F2000CS_Test_State::$post_types[11] = 'product';
		F2000CS_Test_State::$post_types[20] = 'product';
		F2000CS_Test_State::$post_types[21] = 'product_variation';
		F2000CS_Test_State::$post_types[22] = 'product_variation';
		F2000CS_Test_State::$post_parents[21] = 20;
		F2000CS_Test_State::$post_parents[22] = 20;
		F2000CS_Test_State::$post_types[30]   = 'product';
		F2000CS_Test_State::$post_types[999]  = '';
		update_post_meta( 11, Buy_On_Prom::META_PROM_ID, '555' );

		$this->page(
			0,
			array(
				$this->item( 9010, '10' ),
				$this->item( 9011, '11' ),
				$this->item( 9021, '21', 'on_display', 9000 ),
				$this->item( 9022, '22', 'on_display', 9000 ),
				$this->item( 9030, '30', 'not_on_display' ),
				$this->item( 9999, '999' ),
			)
		);

		$report = Prom_Id_Fill::run();

		$this->assertSame( 'done', $report['status'] );
		$this->assertSame( 6, $report['prom_total'] );
		$this->assertSame( 2, $report['filled'] );
		$this->assertSame( 1, $report['from_groups'] );
		$this->assertSame( 1, $report['already_set'] );
		$this->assertSame( 1, $report['hidden'] );
		$this->assertSame( 1, $report['unmatched'] );
		$this->assertSame( '9010', get_post_meta( 10, Buy_On_Prom::META_PROM_ID, true ) );
		$this->assertSame( '555', get_post_meta( 11, Buy_On_Prom::META_PROM_ID, true ), 'A hand-set id is never changed' );
		$this->assertSame( '9000', get_post_meta( 20, Buy_On_Prom::META_PROM_ID, true ), 'The parent gets the group page' );
		$this->assertSame( '', get_post_meta( 21, Buy_On_Prom::META_PROM_ID, true ), 'Variations get nothing' );
		$this->assertSame( '', get_post_meta( 30, Buy_On_Prom::META_PROM_ID, true ), 'Hidden on Prom: no button' );
		$this->assertArrayNotHasKey( 'seen', $report );
		$this->assertSame( 2, get_option( Prom_Id_Fill::LAST_OPTION )['filled'] );
		$this->assertFalse( get_transient( Prom_Id_Fill::LOCK ) );
	}

	/**
	 * A dry run counts and writes nothing.
	 *
	 * @return void
	 */
	public function test_dry_run_writes_nothing() {
		F2000CS_Test_State::$post_types[10] = 'product';
		$this->page( 0, array( $this->item( 9010, '10' ) ) );

		$report = Prom_Id_Fill::run( array( 'dry_run' => true ) );

		$this->assertSame( 1, $report['filled'] );
		$this->assertSame( '', get_post_meta( 10, Buy_On_Prom::META_PROM_ID, true ) );
		$this->assertFalse( get_option( Prom_Id_Fill::LAST_OPTION ) );
	}

	/**
	 * Out of time: position and counters are kept and the next step finishes.
	 *
	 * @return void
	 */
	public function test_budget_hands_over_and_continue_finishes() {
		$this->enable_pro();
		$first = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			F2000CS_Test_State::$post_types[ $i ] = 'product';
			$first[]                              = $this->item( 1000 - $i, (string) $i );
		}
		F2000CS_Test_State::$post_types[200] = 'product';
		$this->page( 0, $first );
		$this->page( 900, array( $this->item( 800, '200' ) ) );

		$report = Prom_Id_Fill::run( array( 'budget' => 0.000001 ) );

		$this->assertSame( 'continued', $report['status'] );
		$this->assertNotFalse( wp_next_scheduled( Prom_Id_Fill::CONT_HOOK ) );
		$this->assertSame( 900, get_option( Prom_Id_Fill::STATE_OPTION )['last_id'] );

		Prom_Id_Fill::cron_continue();

		$last = Prom_Id_Fill::last_report();
		$this->assertSame( 'done', $last['status'] );
		$this->assertSame( 101, $last['filled'] );
		$this->assertSame( 2, $last['steps'] );
		$this->assertSame( '800', get_post_meta( 200, Buy_On_Prom::META_PROM_ID, true ) );
		$this->assertFalse( get_option( Prom_Id_Fill::STATE_OPTION ) );
	}

	/**
	 * No key: an error, nothing read.
	 *
	 * @return void
	 */
	public function test_no_key_is_an_error() {
		delete_option( Prom_Api::TOKEN_OPTION );

		$report = Prom_Id_Fill::run();

		$this->assertSame( 'error', $report['status'] );
		$this->assertSame( 'No Prom API key.', $report['message'] );
	}

	/**
	 * A rejected key stops the run with a message that does not carry the key.
	 *
	 * @return void
	 */
	public function test_rejected_key_stops() {
		$this->page( 0, array(), 401 );

		$report = Prom_Id_Fill::run();

		$this->assertSame( 'error', $report['status'] );
		$this->assertStringContainsString( '401', $report['message'] );
		$this->assertStringNotContainsString( 'secret-key', $report['message'] );
	}

	/**
	 * The key check keeps the expiry date from the response header.
	 *
	 * @return void
	 */
	public function test_check_reads_expiry() {
		F2000CS_Test_State::$http_get_responses[ Prom_Api::API_BASE . '/products/list?limit=1' ] = array(
			'response' => array( 'code' => 200 ),
			'headers'  => array( 'X-Api-Token-Expires-At' => '2027-10-15T19:00:29.934685Z' ),
			'body'     => '{"products":[],"group_id":null}',
		);

		$status = Prom_Api::check();

		$this->assertTrue( $status['ok'] );
		$this->assertSame( '2027-10-15T19:00:29.934685Z', Prom_Api::status()['expires'] );
		$this->assertSame( '15.10.2027', Prom_Api::expires_label() );
		$this->assertStringContainsString( '15.10.2027', Prom_Api::summary() );
	}

	/**
	 * A new key drops the old check.
	 *
	 * @return void
	 */
	public function test_save_token_resets_check() {
		update_option( Prom_Api::STATUS_OPTION, array( 'ok' => true, 'checked' => time() ) );

		Prom_Api::save_token( 'other-key' );

		$this->assertSame( 'other-key', Prom_Api::token() );
		$this->assertSame( array(), Prom_Api::status() );
		$this->assertStringContainsString( 'ще не перевірено', Prom_Api::summary() );

		Prom_Api::save_token( '' );
		$this->assertSame( '', Prom_Api::token() );
		$this->assertStringContainsString( 'Ключ не задано', Prom_Api::summary() );
	}

	/**
	 * The screen: key never printed, all three sections, the fill button.
	 *
	 * @return void
	 */
	public function test_panel_has_all_sections_and_hides_key() {
		update_option( Buy_On_Prom::OPTION_SHOP, 'shop.prom.ua' );

		$html = $this->capture( array( Prom_Api::class, 'render_panel' ) );

		$this->assertStringNotContainsString( 'secret-key', $html );
		$this->assertStringContainsString( 'name="f2000cs_prom_api_token"', $html );
		$this->assertStringContainsString( 'f2000cs_prom_api_save', $html );
		$this->assertStringContainsString( 'id="prosale"', $html );
		$this->assertStringContainsString( 'id="buy-on-prom"', $html );
		$this->assertStringContainsString( 'f2000cs_buy_on_prom_save', $html );
		$this->assertStringContainsString( 'value="shop.prom.ua"', $html );
		$this->assertStringContainsString( 'f2000cs_prom_id_fill_run', $html );
		$this->assertStringContainsString( 'Заповнити порожні ID зараз', $html );
	}

	/**
	 * Screen URL: Marketplaces → Prom.ua → view=api, with an optional anchor.
	 *
	 * @return void
	 */
	public function test_panel_url() {
		$url = Prom_Api::panel_url( array( 'f2000cs_notice' => 'saved' ), 'buy-on-prom' );

		$this->assertStringContainsString( 'page=f2000cs-marketplaces', $url );
		$this->assertStringContainsString( 'tab=prom', $url );
		$this->assertStringContainsString( 'view=api', $url );
		$this->assertStringEndsWith( '#buy-on-prom', $url );
	}

	/**
	 * The server kills a step: the filled ids and the position are kept.
	 *
	 * @return void
	 */
	public function test_killed_step_continues_from_the_last_page() {
		$this->enable_pro();
		$first = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			F2000CS_Test_State::$post_types[ $i ] = 'product';
			$first[]                              = $this->item( 1000 - $i, (string) $i );
		}
		F2000CS_Test_State::$post_types[200] = 'product';
		$this->page( 0, $first );
		$this->page( 900, array( $this->item( 800, '200' ) ) );

		F2000CS_Test_State::$http_get_hook = static function ( $url ) {
			if ( false !== strpos( (string) $url, 'last_id=900' ) ) {
				throw new \RuntimeException( 'killed' );
			}
		};

		try {
			Prom_Id_Fill::run( array( 'budget' => 1000 ) );
			$this->fail( 'The step was expected to die.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 900, get_option( Prom_Id_Fill::STATE_OPTION )['last_id'] );
		}

		$this->assertNotFalse( wp_next_scheduled( Prom_Id_Fill::CONT_HOOK ) );

		F2000CS_Test_State::$http_get_hook = null;
		delete_transient( Prom_Id_Fill::LOCK );
		Prom_Id_Fill::cron_continue();

		$last = Prom_Id_Fill::last_report();
		$this->assertSame( 'done', $last['status'] );
		$this->assertSame( 101, $last['filled'] );
		$this->assertFalse( wp_next_scheduled( Prom_Id_Fill::CONT_HOOK ) );
	}
}
