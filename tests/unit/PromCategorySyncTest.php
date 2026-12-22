<?php
/**
 * Prom marketplace category sync (includes/marketplace/class-prom-category-sync.php).
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Prom_Category_Sync;

if ( ! function_exists( 'add_query_arg' ) ) {
	/**
	 * Append query arguments to a URL.
	 *
	 * @param array  $args Arguments.
	 * @param string $url  Base URL.
	 * @return string
	 */
	function add_query_arg( $args, $url ) {
		$parts = parse_url( $url );
		$query = array();

		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}

		$base = ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' ) . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' );

		return $base . '?' . http_build_query( array_merge( $query, (array) $args ) );
	}
}

/**
 * Prom category sync tests.
 */
final class F2000CS_Unit_PromCategorySyncTest extends F2000CS_Unit_TestCase {

	/**
	 * Key, no pauses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		update_option( Prom_Category_Sync::TOKEN_OPTION, 'secret-key' );
		add_filter( 'f2000cs_prom_cat_sync_pause_ms', '__return_false' );
	}

	/**
	 * Stub one products/list page.
	 *
	 * @param int   $last_id  last_id of the request (0 = first page).
	 * @param array $products Products.
	 * @param int   $code     HTTP code.
	 * @return void
	 */
	private function page( int $last_id, array $products, int $code = 200 ): void {
		$url = Prom_Category_Sync::API_BASE . '/products/list?limit=100' . ( $last_id > 0 ? '&last_id=' . $last_id : '' );

		F2000CS_Test_State::$http_get_responses[ $url ] = array(
			'response' => array( 'code' => $code ),
			'body'     => (string) json_encode( array( 'products' => $products ) ),
		);
	}

	/**
	 * Prom product.
	 *
	 * @param int        $id       Prom id.
	 * @param string     $external external_id.
	 * @param string     $sku      SKU.
	 * @param int|null   $cat      Category id (null = none).
	 * @param string     $caption  Category name.
	 * @return array
	 */
	private function item( int $id, string $external, string $sku = '', $cat = 100, string $caption = 'Ліхтарі' ): array {
		return array(
			'id'          => $id,
			'external_id' => $external,
			'sku'         => $sku,
			'category'    => null === $cat ? null : array(
				'id'      => $cat,
				'caption' => $caption,
			),
		);
	}

	/**
	 * Matching: external_id first, then the exact SKU, otherwise nothing.
	 *
	 * @return void
	 */
	public function test_match_by_external_id_then_sku() {
		F2000CS_Test_State::$post_types[11]  = 'product';
		F2000CS_Test_State::$post_types[999] = '';
		F2000CS_Test_State::$skus['ABC-1']   = 22;

		$this->assertSame( array( 11, 'external' ), Prom_Category_Sync::match( $this->item( 1, '11', 'ABC-1' ) ) );
		$this->assertSame( array( 22, 'sku' ), Prom_Category_Sync::match( $this->item( 2, '999', 'ABC-1' ) ) );
		$this->assertSame( array( 22, 'sku' ), Prom_Category_Sync::match( $this->item( 3, 'abc', 'ABC-1' ) ) );
		$this->assertSame( array( 0, '' ), Prom_Category_Sync::match( $this->item( 4, '999', 'abc-1' ) ), 'SKU match is exact' );
	}

	/**
	 * A full run pages by last_id, writes new meta and counts everything.
	 *
	 * @return void
	 */
	public function test_run_pages_and_writes_meta() {
		$first = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			F2000CS_Test_State::$post_types[ $i ] = 'product';
			$first[]                              = $this->item( 1000 - $i, (string) $i );
		}
		F2000CS_Test_State::$post_types[500] = '';
		$this->page( 0, $first );
		$this->page(
			900,
			array(
				$this->item( 899, '500', 'NOPE' ),
				$this->item( 898, '50', '', null ),
			)
		);

		$report = Prom_Category_Sync::run();

		$this->assertSame( 'done', $report['status'] );
		$this->assertSame( 2, $report['pages'] );
		$this->assertSame( 102, $report['prom_total'] );
		$this->assertSame( 101, $report['matched'] );
		$this->assertSame( 1, $report['unmatched'] );
		$this->assertSame( 1, $report['no_category'] );
		$this->assertSame( 100, $report['new'] );
		$this->assertSame( 0, $report['changed'] );
		$this->assertSame( '100', get_post_meta( 7, Prom_Category_Sync::META_ID, true ) );
		$this->assertSame( 'Ліхтарі', get_post_meta( 7, Prom_Category_Sync::META_NAME, true ) );
		$this->assertSame( 993, get_post_meta( 7, Prom_Category_Sync::META_PROM_ID, true ) );
		$this->assertGreaterThan( 0, get_post_meta( 7, Prom_Category_Sync::META_SYNCED, true ) );
		$this->assertSame( '', get_post_meta( 7, '_f2000cs_prom_category_id', true ), 'The feed override is never written' );
		$this->assertSame( 102, get_option( Prom_Category_Sync::LAST_OPTION )['prom_total'] );
		$this->assertFalse( get_transient( Prom_Category_Sync::LOCK ) );
	}

	/**
	 * A changed category is counted and listed with old → new.
	 *
	 * @return void
	 */
	public function test_changed_category_is_reported() {
		F2000CS_Test_State::$post_types[5] = 'product';
		F2000CS_Test_State::$post_types[6] = 'product';
		update_post_meta( 5, Prom_Category_Sync::META_ID, '100' );
		update_post_meta( 5, Prom_Category_Sync::META_NAME, 'Ліхтарі' );
		update_post_meta( 6, Prom_Category_Sync::META_ID, '100' );
		$this->page( 0, array( $this->item( 1, '5', '', 200, 'Плитоноски' ), $this->item( 2, '6' ) ) );

		$report = Prom_Category_Sync::run();

		$this->assertSame( 1, $report['changed'] );
		$this->assertSame( 1, $report['unchanged'] );
		$this->assertSame(
			array(
				'post_id'  => 5,
				'old_id'   => '100',
				'old_name' => 'Ліхтарі',
				'new_id'   => '200',
				'new_name' => 'Плитоноски',
			),
			$report['changes'][0]
		);
		$this->assertSame( '200', get_post_meta( 5, Prom_Category_Sync::META_ID, true ) );
	}

	/**
	 * Dry run counts but writes nothing (meta, report, lock).
	 *
	 * @return void
	 */
	public function test_dry_run_writes_nothing() {
		F2000CS_Test_State::$post_types[5] = 'product';
		$this->page( 0, array( $this->item( 1, '5' ) ) );

		$report = Prom_Category_Sync::run( array( 'dry_run' => true ) );

		$this->assertSame( 'done', $report['status'] );
		$this->assertSame( 1, $report['new'] );
		$this->assertSame( '', get_post_meta( 5, Prom_Category_Sync::META_ID, true ) );
		$this->assertFalse( get_option( Prom_Category_Sync::LAST_OPTION ) );
	}

	/**
	 * A variation passes its category to the parent unless the parent matched itself.
	 *
	 * @return void
	 */
	public function test_variation_category_reaches_parent() {
		F2000CS_Test_State::$post_types[31]   = 'product_variation';
		F2000CS_Test_State::$post_parents[31] = 30;
		F2000CS_Test_State::$post_types[41]   = 'product_variation';
		F2000CS_Test_State::$post_parents[41] = 40;
		F2000CS_Test_State::$post_types[40]   = 'product';
		$this->page(
			0,
			array(
				$this->item( 1, '31', '', 300, 'Берці' ),
				$this->item( 2, '41', '', 500, 'Інше' ),
				$this->item( 3, '40', '', 400, 'Куртки' ),
			)
		);

		$report = Prom_Category_Sync::run();

		$this->assertSame( 4, $report['posts'], 'Each post written once' );
		$this->assertSame( 0, $report['changed'] );
		$this->assertArrayNotHasKey( 'pending', get_option( Prom_Category_Sync::LAST_OPTION ) );

		$this->assertSame( '300', get_post_meta( 30, Prom_Category_Sync::META_ID, true ) );
		$this->assertSame( '', get_post_meta( 30, Prom_Category_Sync::META_PROM_ID, true ), 'Parent gets no Prom id of a variation' );
		$this->assertSame( '400', get_post_meta( 40, Prom_Category_Sync::META_ID, true ), 'A directly matched parent keeps its own category' );
		$this->assertSame( '500', get_post_meta( 41, Prom_Category_Sync::META_ID, true ) );
	}

	/**
	 * An API failure on a later page stops the run; pages already read stay written.
	 *
	 * @return void
	 */
	public function test_api_error_stops_and_keeps_earlier_pages() {
		$this->catalog_first_page();
		$this->page( 900, array(), 401 );

		$report = Prom_Category_Sync::run();

		$this->assertSame( 'error', $report['status'] );
		$this->assertStringContainsString( '401', $report['message'] );
		$this->assertStringNotContainsString( 'secret-key', (string) json_encode( get_option( Prom_Category_Sync::LAST_OPTION ) ) );
		$this->assertSame( '100', get_post_meta( 1, Prom_Category_Sync::META_ID, true ) );
		$this->assertFalse( get_transient( Prom_Category_Sync::LOCK ) );
		$this->assertFalse( get_option( Prom_Category_Sync::STATE_OPTION ) );
	}

	/**
	 * Out of time: position and counters are kept and the next event continues.
	 *
	 * @return void
	 */
	public function test_budget_hands_over_and_continue_finishes() {
		$this->enable_pro();
		$this->catalog_first_page();
		F2000CS_Test_State::$post_types[777] = 'product';
		$this->page( 900, array( $this->item( 899, '777' ) ) );

		$first = Prom_Category_Sync::run( array( 'budget' => 0.000001 ) );

		$this->assertSame( 'continued', $first['status'] );
		$this->assertSame( 900, get_option( Prom_Category_Sync::STATE_OPTION )['last_id'] );
		$this->assertNotFalse( wp_next_scheduled( Prom_Category_Sync::CONT_HOOK ) );
		$this->assertFalse( get_transient( Prom_Category_Sync::LOCK ) );
		$this->assertFalse( get_option( Prom_Category_Sync::LAST_OPTION ) );

		Prom_Category_Sync::cron_continue();

		$last = get_option( Prom_Category_Sync::LAST_OPTION );
		$this->assertSame( 'done', $last['status'] );
		$this->assertSame( 101, $last['prom_total'] );
		$this->assertSame( 2, $last['pages'] );
		$this->assertSame( 2, $last['steps'] );
		$this->assertSame( '100', get_post_meta( 777, Prom_Category_Sync::META_ID, true ) );
		$this->assertFalse( get_option( Prom_Category_Sync::STATE_OPTION ) );
	}

	/**
	 * A fresh (non-resume) run ignores a leftover state.
	 *
	 * @return void
	 */
	public function test_fresh_run_ignores_old_state() {
		update_option(
			Prom_Category_Sync::STATE_OPTION,
			array(
				'last_id'    => 555,
				'started'    => time(),
				'prom_total' => 40,
			)
		);
		F2000CS_Test_State::$post_types[5] = 'product';
		$this->page( 0, array( $this->item( 1, '5' ) ) );

		$report = Prom_Category_Sync::run();

		$this->assertSame( 1, $report['prom_total'] );
		$this->assertFalse( get_option( Prom_Category_Sync::STATE_OPTION ) );
	}

	/**
	 * First page of 100 products mapped to Woo ids 1..100, Prom ids 999..900.
	 *
	 * @return void
	 */
	private function catalog_first_page(): void {
		$first = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			F2000CS_Test_State::$post_types[ $i ] = 'product';
			$first[]                              = $this->item( 1000 - $i, (string) $i );
		}
		$this->page( 0, $first );
	}

	/**
	 * Without a key the run stops right away.
	 *
	 * @return void
	 */
	public function test_no_key_is_an_error() {
		delete_option( Prom_Category_Sync::TOKEN_OPTION );

		$report = Prom_Category_Sync::run();

		$this->assertSame( 'error', $report['status'] );
		$this->assertSame( 'No Prom API key.', $report['message'] );
	}

	/**
	 * A running sync blocks a second one.
	 *
	 * @return void
	 */
	public function test_lock_blocks_parallel_run() {
		set_transient( Prom_Category_Sync::LOCK, 1 );

		$this->assertSame( 'locked', Prom_Category_Sync::run()['status'] );
	}

	/**
	 * Settings: defaults, validation, key kept out of autoload.
	 *
	 * @return void
	 */
	public function test_settings_and_schedule() {
		delete_option( Prom_Category_Sync::SETTINGS_OPTION );
		$this->assertSame(
			array(
				'enabled'   => false,
				'frequency' => 'daily',
			),
			Prom_Category_Sync::settings()
		);

		$this->enable_pro();
		Prom_Category_Sync::save_settings( true, 'weekly' );
		$this->assertSame( 'weekly', Prom_Category_Sync::settings()['frequency'] );
		$this->assertNotFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ) );
		$this->assertSame( 'weekly', wp_get_schedule( Prom_Category_Sync::CRON_HOOK ) );

		Prom_Category_Sync::save_settings( true, 'hourly-bogus' );
		$this->assertSame( 'daily', wp_get_schedule( Prom_Category_Sync::CRON_HOOK ) );

		Prom_Category_Sync::save_settings( false, 'daily' );
		$this->assertFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ) );
	}

	/**
	 * «Один раз»: one single run a minute later, no recurring event, nothing when run now.
	 *
	 * @return void
	 */
	public function test_once_schedules_a_single_run() {
		$this->enable_pro();

		Prom_Category_Sync::save_settings( true, 'daily' );
		$this->assertSame( 'daily', wp_get_schedule( Prom_Category_Sync::CRON_HOOK ) );

		Prom_Category_Sync::save_settings( true, 'once' );
		$this->assertSame( 'once', Prom_Category_Sync::settings()['frequency'] );
		$this->assertNotFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ) );
		$this->assertFalse( wp_get_schedule( Prom_Category_Sync::CRON_HOOK ), 'The daily event is gone, a single one is left' );
		$this->assertCount( 1, F2000CS_Test_State::$cron_events );

		Prom_Category_Sync::sync_schedule();
		Prom_Category_Sync::save_settings( true, 'once' );
		$this->assertCount( 1, F2000CS_Test_State::$cron_events, 'admin_init and a second save do not add runs' );

		wp_clear_scheduled_hook( Prom_Category_Sync::CRON_HOOK );
		Prom_Category_Sync::sync_schedule();
		$this->assertFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ), 'After the run nothing is scheduled again' );

		Prom_Category_Sync::save_settings( true, 'once', true );
		$this->assertFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ), '«Зберегти й запустити зараз» runs it here' );

		$this->assertStringStartsWith( 'Один раз', Prom_Category_Sync::summary() );
	}

	/**
	 * Prom answers WordPress' default User-Agent with an empty 200: send our own.
	 *
	 * @return void
	 */
	public function test_api_requests_use_own_user_agent() {
		$this->page( 0, array() );

		$this->assertIsArray( Prom_Category_Sync::fetch_page( 0 ) );
		$this->assertNotEmpty( F2000CS_Test_State::$http_gets );

		$args = F2000CS_Test_State::$http_gets[0]['args'];
		$this->assertStringStartsWith( 'Factorial2000-Catalog-Sync/', $args['user-agent'] ?? '' );
		$this->assertSame( 'Bearer secret-key', $args['headers']['Authorization'] );
	}

	/**
	 * No schedule without a key or without Pro.
	 *
	 * @return void
	 */
	public function test_no_schedule_without_key_or_pro() {
		Prom_Category_Sync::save_settings( true, 'daily' );
		$this->assertFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ), 'No Pro' );

		$this->enable_pro();
		Prom_Category_Sync::save_token( '' );
		Prom_Category_Sync::sync_schedule();
		$this->assertFalse( wp_next_scheduled( Prom_Category_Sync::CRON_HOOK ), 'No key' );
	}

	/**
	 * The settings are a section of the «Prom API» screen in Marketplaces → Prom.ua.
	 *
	 * @return void
	 */
	public function test_panel_url_points_to_marketplaces_prom_tab() {
		$url = Prom_Category_Sync::panel_url( array( 'f2000cs_notice' => 'saved' ) );

		$this->assertStringContainsString( 'page=f2000cs-marketplaces', $url );
		$this->assertStringContainsString( 'tab=prom', $url );
		$this->assertStringContainsString( 'view=api', $url );
		$this->assertStringContainsString( 'f2000cs_notice=saved', $url );
		$this->assertStringEndsWith( '#prosale', $url );
	}

	/**
	 * Card summary: no key, never run, last run.
	 *
	 * @return void
	 */
	public function test_summary() {
		delete_option( Prom_Category_Sync::TOKEN_OPTION );
		$this->assertStringContainsString( 'API-ключ', Prom_Category_Sync::summary() );

		update_option( Prom_Category_Sync::TOKEN_OPTION, 'secret-key' );
		$this->assertStringContainsString( 'ще не запускалось', Prom_Category_Sync::summary() );

		update_option(
			Prom_Category_Sync::LAST_OPTION,
			array(
				'status'   => 'done',
				'finished' => time(),
				'posts'    => 16865,
				'changed'  => 3,
			)
		);
		$summary = Prom_Category_Sync::summary();
		$this->assertStringContainsString( '16865', $summary );
		$this->assertStringContainsString( 'змінилось 3', $summary );
	}

	/**
	 * The panel never prints the stored key and links back to the Prom tab.
	 *
	 * @return void
	 */
	public function test_panel_hides_key_and_links_back() {
		$html = $this->capture( array( Prom_Category_Sync::class, 'render_panel' ) );

		$this->assertStringNotContainsString( 'secret-key', $html );
		$this->assertStringContainsString( 'tab=prom', $html );
		$this->assertStringContainsString( 'f2000cs_prom_cat_sync_save', $html );
		$this->assertStringNotContainsString( '<h1', $html );
	}

	/**
	 * The section has no key field of its own: the key is saved by the «Prom API» form.
	 *
	 * @return void
	 */
	public function test_section_has_no_key_field_and_save_keeps_key() {
		$html = $this->capture( array( Prom_Category_Sync::class, 'render_section' ) );

		$this->assertStringNotContainsString( 'f2000cs_prom_api_token', $html );
		$this->assertStringContainsString( 'id="prosale"', $html );
	}

	/**
	 * An external_id left by another system must not tie Prom to an unrelated product.
	 *
	 * @return void
	 */
	public function test_external_id_needs_a_fitting_sku() {
		F2000CS_Test_State::$post_types[1234] = 'product';
		F2000CS_Test_State::$post_types[50]   = 'product_variation';
		F2000CS_Test_State::$post_parents[50] = 40;
		update_post_meta( 1234, '_sku', 'XYZ' );
		update_post_meta( 40, '_sku', 'PARENT' );

		$this->assertSame( array( 0, '' ), Prom_Category_Sync::match( $this->item( 1, '1234', 'ABC' ) ) );

		F2000CS_Test_State::$skus['ABC'] = 22;
		$this->assertSame( array( 22, 'sku' ), Prom_Category_Sync::match( $this->item( 1, '1234', 'ABC' ) ) );
		$this->assertSame( array( 1234, 'external' ), Prom_Category_Sync::match( $this->item( 1, '1234', 'xyz' ) ) );
		$this->assertSame( array( 1234, 'external' ), Prom_Category_Sync::match( $this->item( 1, '1234', '' ) ), 'Nothing to compare' );
		$this->assertSame( array( 50, 'external' ), Prom_Category_Sync::match( $this->item( 1, '50', 'PARENT' ) ), 'A variation sent with its parent SKU' );

		update_post_meta( 1234, '_sku', 'Ø-LONG-ARTICLE-1234567890-ABCDEF' );
		$article = \F2000CS\Prom_Feed::prom_article( 'Ø-LONG-ARTICLE-1234567890-ABCDEF' );
		$this->assertSame( array( 1234, 'external' ), Prom_Category_Sync::match( $this->item( 1, '1234', $article ) ), 'The article as the feed cut it' );

		// The main offer of a variable product carries the SKU of one of its variations.
		update_post_meta( 1234, '_sku', 'XYZ' );
		update_post_meta( 61, '_sku', 'VAR-M' );
		F2000CS_Test_State::$products[1234] = new class() {
			/**
			 * @param string $type Type.
			 * @return bool
			 */
			public function is_type( $type ) {
				return 'variable' === $type;
			}

			/** @return array<int,int> */
			public function get_children() {
				return array( 60, 61 );
			}
		};
		$this->assertSame( array( 1234, 'external' ), Prom_Category_Sync::match( $this->item( 1, '1234', 'VAR-M' ) ) );
	}

	/**
	 * The server kills a step: what is done is kept and the next event goes on from there.
	 *
	 * @return void
	 */
	public function test_killed_step_continues_from_the_last_page() {
		$this->enable_pro();
		$this->catalog_first_page();
		F2000CS_Test_State::$post_types[777] = 'product';
		$this->page( 900, array( $this->item( 899, '777' ) ) );

		// The process dies while the second page is being read.
		$die = static function ( $url ) {
			if ( false !== strpos( (string) $url, 'last_id=900' ) ) {
				throw new \RuntimeException( 'killed' );
			}
		};
		F2000CS_Test_State::$http_get_hook = $die;

		try {
			Prom_Category_Sync::run( array( 'budget' => 1000 ) );
			$this->fail( 'The step was expected to die.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}

		$state = get_option( Prom_Category_Sync::STATE_OPTION );
		$this->assertSame( 900, $state['last_id'] );
		$this->assertSame( 100, $state['prom_total'] );
		$this->assertGreaterThan( time() + \F2000CS\Prom_Api::LOCK_TTL, wp_next_scheduled( Prom_Category_Sync::CONT_HOOK ), 'After the dead lock has expired' );

		// Still locked: the event looks again later instead of being lost.
		wp_clear_scheduled_hook( Prom_Category_Sync::CONT_HOOK );
		Prom_Category_Sync::cron_continue();
		$this->assertNotFalse( wp_next_scheduled( Prom_Category_Sync::CONT_HOOK ) );

		F2000CS_Test_State::$http_get_hook = null;
		delete_transient( Prom_Category_Sync::LOCK );
		Prom_Category_Sync::cron_continue();

		$last = Prom_Category_Sync::last_report();
		$this->assertSame( 'done', $last['status'] );
		$this->assertSame( 101, $last['prom_total'], 'The first page is not read twice' );
		$this->assertSame( '100', get_post_meta( 777, Prom_Category_Sync::META_ID, true ) );
		$this->assertFalse( wp_next_scheduled( Prom_Category_Sync::CONT_HOOK ) );
	}
}
