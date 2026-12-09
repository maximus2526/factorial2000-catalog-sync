<?php
/**
 * Admin page smoke tests.
 *
 * Loads the admin module files and calls key render / registration
 * functions inside output buffering to verify they run without fatal errors
 * and produce meaningful HTML.
 *
 * AJAX nonce/cap/Pro gates are covered by AdminSourceTest (behavioral).
 *
 * @package Factorial2000_Catalog_Sync
 */

/**
 * Admin smoke tests.
 */
final class F2000CS_Unit_AdminSmokeTest extends F2000CS_Unit_TestCase {

	/**
	 * Absolute path to the admin/ directory.
	 *
	 * @var string
	 */
	private $admin_dir;

	/**
	 * Load admin modules and set up WP globals for the settings API.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->admin_dir = dirname( __DIR__, 2 ) . '/admin';

		require_once $this->admin_dir . '/admin-menu.php';
		require_once $this->admin_dir . '/settings-fields.php';
		require_once $this->admin_dir . '/pro-settings.php';
		require_once $this->admin_dir . '/page-update.php';
		require_once $this->admin_dir . '/page-import.php';
		require_once $this->admin_dir . '/page-export.php';
		require_once $this->admin_dir . '/xml-editor.php';
		require_once $this->admin_dir . '/images-settings.php';
		require_once $this->admin_dir . '/prom-category-field.php';
		require_once $this->admin_dir . '/page-marketplaces.php';
		require_once $this->admin_dir . '/admin-assets.php';

		$GLOBALS['wp_settings_sections'] = array();
		$GLOBALS['wp_settings_fields']   = array();
	}

	/**
	 * Simulate being on a specific plugin admin page.
	 *
	 * @param string $page_slug e.g. 'f2000cs-import'.
	 * @return void
	 */
	private function set_admin_page( string $page_slug ): void {
		$_GET['page'] = $page_slug;

		$screen     = new stdClass();
		$screen->id = 'catalog-sync_page_' . $page_slug;
		F2000CS_Test_State::$current_screen = $screen;
	}

	// ---------------------------------------------------------------- export

	public function test_export_page_shows_pro_gate_on_free(): void {
		$html = $this->capture( 'f2000cs_export_page' );

		$this->assertStringContainsString( 'доступні лише у Pro версії', $html );
	}

	public function test_export_page_renders_fully_on_pro(): void {
		$this->enable_pro();

		$html = $this->capture( 'f2000cs_export_page' );

		$this->assertStringContainsString( 'Фільтр XML вигрузки', $html );
		$this->assertStringContainsString( 'create_filtered_xml', $html );
		$this->assertStringContainsString( 'Редактор вигрузок XML', $html,
			'Editor card must be embedded on the export page' );
	}

	// ---------------------------------------------------------------- import

	/**
	 * The stock quantity import checkbox is enabled for Pro and locked for Free.
	 *
	 * @return void
	 */
	public function test_import_page_stock_qty_checkbox_pro_gating(): void {
		$this->enable_pro();
		$html = $this->capture( 'f2000cs_import_page' );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="import_stock_qty"(?![^>]*disabled)[^>]*>/', $html );

		unset( F2000CS_Test_State::$hooks['f2000cs_is_pro'] );
		add_filter( 'f2000cs_is_pro', '__return_false' );
		$html = $this->capture( 'f2000cs_import_page' );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="import_stock_qty"[^>]*disabled/', $html );
	}

	public function test_import_page_renders(): void {
		$html = $this->capture( 'f2000cs_import_page' );

		$this->assertStringContainsString( 'Імпорт', $html );
		$this->assertStringContainsString( 'import_xml_url', $html );
		$this->assertStringContainsString( 'import_sku_prefix', $html );
		$this->assertStringContainsString( 'start-import', $html );
		$this->assertStringContainsString( 'update-fields', $html );
		$this->assertStringContainsString( 'Зображення при імпорті', $html );
		$this->assertStringContainsString( 'f2000cs_img_png_convert', $html );
		$this->assertStringNotContainsString( 'Відкрити налаштування', $html );
	}

	// ---------------------------------------------------------------- update

	public function test_update_page_renders(): void {
		$html = $this->capture( 'f2000cs_update_page' );

		$this->assertStringContainsString( 'Оновлення', $html );
		$this->assertStringContainsString( 'Запуск оновлення', $html );
		$this->assertStringContainsString( 'run_script', $html );
	}

	// ---------------------------------------------------------------- editor

	public function test_editor_card_renders(): void {
		$html = $this->capture( 'f2000cs_xml_editor_render_card' );

		$this->assertStringContainsString( 'Редактор вигрузок XML', $html );
		$this->assertStringContainsString( 'f2000cs-xml-editor-load', $html );
		$this->assertStringContainsString( 'f2000cs-xml-editor-tree', $html );
		$this->assertStringContainsString( 'Умови', $html );
	}

	// ---------------------------------------------------------------- settings

	public function test_settings_includes_core_options(): void {
		f2000cs_settings_init();

		$registered = F2000CS_Test_State::$registered_settings['f2000cs_settings'] ?? array();

		$core = array( 'f2000cs_url', 'f2000cs_sku_prefix_1', 'f2000cs_skip_price_1',
			'f2000cs_ignore_discounts_1', 'f2000cs_update_interval', 'f2000cs_show_vendor_code',
			'f2000cs_telegram_token_id', 'f2000cs_telegram_user_ids' );

		foreach ( $core as $option ) {
			$this->assertContains( $option, $registered, "Core option {$option} must be registered" );
		}
	}

	public function test_supplier_card_renders_ignore_discounts_option(): void {
		update_option( 'f2000cs_ignore_discounts_1', '1' );

		$html = $this->capture(
			static function () {
				f2000cs_render_supplier_card( 1 );
			}
		);

		$this->assertStringContainsString( 'name="f2000cs_ignore_discounts_1"', $html );
		$this->assertMatchesRegularExpression( '/name="f2000cs_ignore_discounts_1"[^>]*value="1"[^>]*checked/', $html );
	}

	public function test_settings_includes_pro_options(): void {
		f2000cs_settings_init();
		f2000cs_register_pro_settings();

		$registered = F2000CS_Test_State::$registered_settings['f2000cs_settings'] ?? array();

		$pro = array( 'f2000cs_skip_price_1', 'f2000cs_update_stock_qty_1',
			'f2000cs_hide_variable_low_instock', 'f2000cs_variable_low_instock_max' );

		foreach ( $pro as $option ) {
			$this->assertContains( $option, $registered, "Pro option {$option} must be registered" );
		}
	}

	public function test_settings_includes_image_options(): void {
		f2000cs_settings_init();
		f2000cs_register_image_settings();

		$registered = F2000CS_Test_State::$registered_settings['f2000cs_import_images'] ?? array();

		$img = array( 'f2000cs_img_max_dimension', 'f2000cs_img_png_convert',
			'f2000cs_img_optimize', 'f2000cs_img_quality' );

		foreach ( $img as $option ) {
			$this->assertContains( $option, $registered, "Image option {$option} must be registered under import group" );
		}
	}

	// ---------------------------------------------------------------- assets

	public function test_admin_assets_base_enqueue(): void {
		$this->set_admin_page( 'f2000cs-update' );
		f2000cs_enqueue_admin_assets( '' );

		$this->assertArrayHasKey( 'f2000cs-admin-settings',
			F2000CS_Test_State::$enqueued_styles );
		$this->assertArrayHasKey( 'f2000cs-admin-settings',
			F2000CS_Test_State::$enqueued_scripts );
		$this->assertArrayHasKey( 'f2000csAdmin',
			F2000CS_Test_State::$localized['f2000cs-admin-settings'] ?? array() );
	}

	public function test_import_page_enqueues_import_js(): void {
		$this->set_admin_page( 'f2000cs-import' );
		f2000cs_enqueue_admin_assets( '' );

		$this->assertArrayHasKey( 'f2000cs-admin-import',
			F2000CS_Test_State::$enqueued_scripts );
		$this->assertArrayHasKey( 'f2000csImport',
			F2000CS_Test_State::$localized['f2000cs-admin-import'] ?? array() );
	}

	public function test_export_page_enqueues_editor_js(): void {
		$this->set_admin_page( 'f2000cs-export' );
		f2000cs_enqueue_admin_assets( '' );

		$this->assertArrayHasKey( 'f2000cs-admin-xml-editor',
			F2000CS_Test_State::$enqueued_scripts );
		$this->assertArrayHasKey( 'f2000csXmlEditor',
			F2000CS_Test_State::$localized['f2000cs-admin-xml-editor'] ?? array() );
	}

	// ---------------------------------------------------------------- resolve source

	public function test_resolve_source_empty_url_error(): void {
		$r = f2000cs_xml_editor_resolve_source( 'url', '', array() );
		$this->assertSame( '', $r['content'] );
		$this->assertNotSame( '', $r['error'] );
	}

	public function test_resolve_source_local_file(): void {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_src_' );
		file_put_contents( $tmp, '<yml_catalog><shop><offers><offer id="1"/></offers></shop></yml_catalog>' );
		$r = f2000cs_xml_editor_resolve_source( 'url', $tmp, array() );
		$this->assertSame( '', $r['error'] );
		$this->assertStringContainsString( 'yml_catalog', $r['content'] );
		unlink( $tmp );
	}

	public function test_resolve_source_invalid_url(): void {
		$r = f2000cs_xml_editor_resolve_source( 'url', 'not-a-url', array() );
		$this->assertNotSame( '', $r['error'] );
	}

	public function test_resolve_source_file_upload(): void {
		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_up_' );
		file_put_contents( $tmp, '<yml_catalog><shop><offers><offer id="1"/></offers></shop></yml_catalog>' );
		$_FILES['xml_file'] = array( 'error' => 0, 'name' => 'test.xml', 'tmp_name' => $tmp, 'size' => filesize( $tmp ) );
		$r = f2000cs_xml_editor_resolve_source( 'file', '', $_FILES['xml_file'] );
		$this->assertSame( '', $r['error'] );
		$this->assertStringContainsString( 'yml_catalog', $r['content'] );
		$this->assertSame( 'test.xml', $r['label'] );
		unlink( $tmp );
		unset( $_FILES['xml_file'] );
	}

	public function test_resolve_source_non_xml_rejected(): void {
		$_FILES['xml_file'] = array( 'error' => 0, 'name' => 'test.txt', 'tmp_name' => __FILE__, 'size' => 0 );
		$r = f2000cs_xml_editor_resolve_source( 'file', '', $_FILES['xml_file'] );
		$this->assertNotSame( '', $r['error'] );
		$this->assertStringContainsString( 'xml', strtolower( $r['error'] ) );
		unset( $_FILES['xml_file'] );
	}

	public function test_resolve_source_http_200(): void {
		F2000CS_Test_State::$http_get_responses['http://stub.test/feed.xml'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => '<yml_catalog><shop><offers><offer id="1"/></offers></shop></yml_catalog>',
		);
		$r = f2000cs_xml_editor_resolve_source( 'url', 'http://stub.test/feed.xml', array() );
		$this->assertSame( '', $r['error'] );
		$this->assertStringContainsString( 'yml_catalog', $r['content'] );
	}

	public function test_resolve_source_http_404(): void {
		F2000CS_Test_State::$http_get_responses['http://stub.test/404.xml'] = array(
			'response' => array( 'code' => 404 ), 'body' => '' );
		$r = f2000cs_xml_editor_resolve_source( 'url', 'http://stub.test/404.xml', array() );
		$this->assertNotSame( '', $r['error'] );
		$this->assertStringContainsString( '404', $r['error'] );
	}

	public function test_resolve_source_http_error(): void {
		F2000CS_Test_State::$http_get_responses['http://stub.test/fail.xml'] = new WP_Error( 'http_failure', 'Connection refused' );
		$r = f2000cs_xml_editor_resolve_source( 'url', 'http://stub.test/fail.xml', array() );
		$this->assertNotSame( '', $r['error'] );
		$this->assertStringContainsString( 'Connection refused', $r['error'] );
	}

	// ---------------------------------------------------------------- session token

	/**
	 * The session token issued by 'load' must resolve back to the same
	 * session file once sanitized.
	 *
	 * f2000cs_xml_editor_sanitize_token() runs every subsequent request's
	 * token through sanitize_key(), which lowercases it. wp_generate_password()
	 * returns mixed-case strings, so an unlowercased token would build a
	 * session path that never matches the saved file on a case-sensitive
	 * (Linux) filesystem — the editor would then report "Сесію не знайдено"
	 * the moment a category or product is selected, even though 'load' itself
	 * succeeded. Regression test for that bug.
	 *
	 * @return void
	 */
	public function test_session_token_survives_sanitize_key_round_trip(): void {
		$this->enable_pro();

		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_tok_' );
		file_put_contents( $tmp, '<yml_catalog><shop><categories><category id="1">Cat</category></categories><offers><offer id="1" available="true"><name>P</name><price>10</price><categoryId>1</categoryId></offer></offers></shop></yml_catalog>' );

		$_POST['source_type'] = 'file';
		$_FILES['xml_file']   = array( 'error' => 0, 'name' => 'feed.xml', 'tmp_name' => $tmp, 'size' => filesize( $tmp ) );

		try {
			f2000cs_xml_editor_ajax_load();
			$this->fail( 'Expected wp_send_json_success to abort the handler' );
		} catch ( F2000CS_JsonResponseException $response ) {
			$this->assertTrue( $response->success, (string) ( $response->data['message'] ?? '' ) );
			$token = $response->data['token'];
		}

		unset( $_FILES['xml_file'] );

		// String-level check (OS-independent): a case-insensitive filesystem
		// (e.g. Windows/NTFS, used to run this suite locally) would make
		// f2000cs_xml_editor_session_path() succeed below even with a
		// mixed-case token, masking the bug that only shows up on Linux.
		$this->assertSame(
			$token,
			f2000cs_xml_editor_sanitize_token( $token ),
			'Token returned by load must already be sanitize_key()-safe (lowercase a-z0-9), or every later request (offers/generate) fails to resolve the session on case-sensitive (Linux) filesystems.'
		);

		$this->assertNotSame(
			'',
			f2000cs_xml_editor_session_path( $token ),
			'Token returned by load must resolve to a session file after sanitize_key().'
		);
	}

	/**
	 * End-to-end: selecting a category right after loading must return
	 * offers, not a "session not found" error caused by the token casing bug.
	 *
	 * @return void
	 */
	public function test_offers_request_succeeds_right_after_load(): void {
		$this->enable_pro();

		$tmp = tempnam( sys_get_temp_dir(), 'f2000cs_tok_' );
		file_put_contents( $tmp, '<yml_catalog><shop><categories><category id="1">Cat</category></categories><offers><offer id="1" available="true"><name>P</name><price>10</price><categoryId>1</categoryId></offer></offers></shop></yml_catalog>' );

		$_POST['source_type'] = 'file';
		$_FILES['xml_file']   = array( 'error' => 0, 'name' => 'feed.xml', 'tmp_name' => $tmp, 'size' => filesize( $tmp ) );

		try {
			f2000cs_xml_editor_ajax_load();
			$this->fail( 'Expected wp_send_json_success to abort the handler' );
		} catch ( F2000CS_JsonResponseException $response ) {
			$token = $response->data['token'];
		}

		unset( $_FILES['xml_file'] );

		$_POST['token']        = $token;
		$_POST['category_ids'] = array( '1' );

		try {
			f2000cs_xml_editor_ajax_offers();
			$this->fail( 'Expected wp_send_json_success to abort the handler' );
		} catch ( F2000CS_JsonResponseException $response ) {
			$this->assertTrue( $response->success, 'Offers request must succeed: ' . ( $response->data['message'] ?? '' ) );
			$this->assertCount( 1, $response->data['offers'] );
		}
	}

	/**
	 * The fake discount row is rendered but hidden until regular-price-only mode is on.
	 *
	 * @return void
	 */
	public function test_prom_recommended_attributes_modal_renders(): void {
		$html = $this->capture(
			static function () {
				f2000cs_marketplace_render_prom_attribute_map(
					'prom_attribute_map',
					array( 'label' => 'Recommended' ),
					'',
					array(
						'default_portal_category_id' => '',
						'portal_category_rules'      => '',
						'prom_attribute_map'         => '',
					)
				);
			}
		);

		$this->assertStringContainsString( 'f2000cs-mp-open-attributes', $html );
		$this->assertStringContainsString( 'f2000cs-prom-attrs-dialog', $html );
		$this->assertStringContainsString( 'f2000cs-prom-attrs-table', $html );
	}

	public function test_prom_recommended_attributes_modal_lists_selected_categories(): void {
		$html = $this->capture(
			static function () {
				f2000cs_marketplace_render_prom_attribute_map(
					'prom_attribute_map',
					array( 'label' => 'Recommended' ),
					'{"30807":{"Стать":"pa_gender"}}',
					array(
						'default_portal_category_id' => '',
						'portal_category_rules'      => 'x=30807',
						'prom_attribute_map'         => '{"30807":{"Стать":"pa_gender"}}',
					)
				);
			}
		);

		// The page carries the stored mapping and the shared options; the table itself
		// (thousands of rows) is built when the dialog is opened.
		$this->assertStringContainsString( 'data-f2000cs-prom-lazy', $html );
		$this->assertStringContainsString( '{&quot;30807&quot;:{&quot;Стать&quot;:&quot;pa_gender&quot;}}', $html );
		$this->assertStringContainsString( '<template data-f2000cs-prom-options>', $html );
		$this->assertStringNotContainsString( 'data-f2000cs-prom-row ', $html );

		$rows = f2000cs_marketplace_prom_attribute_rows( array( '30807' ), array( '30807' => array( 'Стать' => 'pa_gender' ) ) );

		$this->assertStringContainsString( 'data-category="30807"', $rows );
		$this->assertStringContainsString( 'data-prom="Стать"', $rows );
		$this->assertStringContainsString( 'data-recommended="1"', $rows );
		$this->assertStringContainsString( 'data-prom="Колір"', $rows, 'Every characteristic, not only the recommended ones' );
		$this->assertStringContainsString( '<option value="pa_gender"', $rows );
		$this->assertLessThan( 4, substr_count( explode( 'data-prom="Сезон"', $rows )[0], '<option' ) - substr_count( explode( 'data-prom="Стать"', $rows )[0], '<option' ), 'A select carries only its own value, not every site attribute' );
	}

	public function test_fake_discount_row_is_conditional(): void {
		$field = ( new \F2000CS\Prom_Feed() )->fields()['fake_discount_percent'];

		$hidden = $this->capture(
			static function () use ( $field ) {
				f2000cs_marketplace_render_field( 'fake_discount_percent', $field, '0', array( 'regular_price_only' => '0' ) );
			}
		);

		$this->assertStringContainsString( 'f2000cs-mp-show-if', $hidden );
		$this->assertStringContainsString( 'data-show-if-field="regular_price_only"', $hidden );
		$this->assertStringContainsString( 'style="display:none"', $hidden );

		$shown = $this->capture(
			static function () use ( $field ) {
				f2000cs_marketplace_render_field( 'fake_discount_percent', $field, '20', array( 'regular_price_only' => '1' ) );
			}
		);

		$this->assertStringNotContainsString( 'style="display:none"', $shown );
		$this->assertStringContainsString( 'value="20"', $shown );
	}
}
