<?php
/**
 * Plugin Name:       Factorial2000 Catalog Sync for Prom.ua
 * Description:       Імпорт і синхронізація товарів WooCommerce з XML постачальників (YML/Prom.ua): оновлення наявності й цін за розкладом, імпорт простих і варіативних товарів з фото, атрибутами й категоріями, SKU-префікси, конвертація валют, коригування цін, Telegram-сповіщення. Pro: кілька постачальників, часті оновлення, кількість на складі, оновлення окремих полів, обробка зображень, редактор вигрузок XML, нові товари з вигрузки постачальника, фіди для Prom.ua, ROZETKA і Google Merchant Center з автооновленням. Free назавжди + Pro-тріал 14 днів без карти.
 * Version:           0.7.11
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            KMax (Maxim Kliakhin)
 * Author URI:        https://github.com/maximus2526
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       factorial2000-catalog-sync
 *
 * @fs_premium_only /includes/pro-features.php, /admin/pro-settings.php, /includes/class-image-processor.php, /includes/class-buy-on-prom.php, /assets/css/buy-on-prom.css, /includes/class-xml-editor.php, /includes/class-xml-export-filter.php, /includes/trait-xml-rebuilder.php, /includes/parsers/class-fields-updater.php, /includes/parsers/class-missing-offers-importer.php, /admin/xml-editor.php, /admin/images-settings.php, /admin/page-export.php, /assets/js/admin-xml-editor.js, /includes/marketplace/, /admin/page-marketplaces.php, /assets/js/admin-marketplaces.js, /assets/css/admin-marketplaces.css, /admin/prom-category-field.php, /admin/class-prom-term-values-admin.php, /admin/class-prom-characteristics-admin.php, /assets/js/admin-prom-characteristics.js, /assets/css/admin-prom-characteristics.css, /assets/js/admin-prom-category.js, /assets/css/admin-prom-category.css, /assets/css/admin-export.css, /assets/js/admin-prom-term-values.js
 */

defined( 'ABSPATH' ) || exit;

/**
 * Freemius free/premium conflict resolution.
 * If another copy already defined the helper, register this file's basename with it.
 *
 * Which build this file belongs to is read from the files on disk (premium-only
 * files exist only in the Pro build), so it stays correct in the wp.org copy that
 * is not run through the Freemius processor.
 *
 * @see https://freemius.com/help/documentation/wordpress-sdk/
 */
if ( function_exists( 'f2000cs_fs' ) ) {
	$f2000cs_fs = f2000cs_fs();
	if ( $f2000cs_fs ) {
		$f2000cs_fs->set_basename( is_file( __DIR__ . '/includes/class-xml-editor.php' ), __FILE__ );
	}

	/*
	 * The other build is running, so this file's own activation hook (below) is
	 * never registered. Freemius deactivates the other build on activation, which
	 * clears the stock cron through its deactivation hook — schedule it again.
	 * Registered after set_basename(), so it runs after the Freemius hook.
	 */
	if ( function_exists( 'f2000cs_activate' ) ) {
		register_activation_hook( __FILE__, 'f2000cs_activate' );
	}
} else {

	define( 'F2000CS_VERSION', '0.7.11' );
	define( 'F2000CS_DB_VERSION', 1 ); // Increment when DB migrations are needed.
	define( 'F2000CS_PATH', plugin_dir_path( __FILE__ ) );
	define( 'F2000CS_URL', plugin_dir_url( __FILE__ ) );
	define( 'F2000CS_BASENAME', plugin_basename( __FILE__ ) );

	require_once F2000CS_PATH . 'includes/class-page-cache.php';
	require_once F2000CS_PATH . 'includes/class-cron-job.php';
	require_once F2000CS_PATH . 'includes/class-stock-updater.php';
	require_once F2000CS_PATH . 'includes/parsers/class-xml-parser.php';
	require_once F2000CS_PATH . 'includes/functions.php';
	require_once F2000CS_PATH . 'includes/uninstall-cleanup.php';
	require_once F2000CS_PATH . 'includes/class-licensing.php';
	require_once F2000CS_PATH . 'includes/freemius-uk-i18n.php';
	require_once F2000CS_PATH . 'includes/class-frontend-display.php';

	/*
	 * Pro modules. These files are listed in the @fs_premium_only header above, so
	 * Freemius removes them from the free (wp.org) build; the free build shows
	 * placeholders from admin/premium-upsell.php instead.
	 */
	if ( f2000cs_has_premium_code() ) {
		require_once F2000CS_PATH . 'includes/pro-features.php';
		require_once F2000CS_PATH . 'admin/pro-settings.php';
		require_once F2000CS_PATH . 'includes/parsers/class-fields-updater.php';
		require_once F2000CS_PATH . 'includes/parsers/class-missing-offers-importer.php';
		require_once F2000CS_PATH . 'includes/trait-xml-rebuilder.php';
		require_once F2000CS_PATH . 'includes/class-xml-export-filter.php';
		require_once F2000CS_PATH . 'includes/class-xml-editor.php';
		require_once F2000CS_PATH . 'includes/class-image-processor.php';
		require_once F2000CS_PATH . 'includes/class-buy-on-prom.php';
		\F2000CS\Buy_On_Prom::init();
		require_once F2000CS_PATH . 'admin/xml-editor.php';
		require_once F2000CS_PATH . 'admin/images-settings.php';
		require_once F2000CS_PATH . 'admin/page-export.php';

		// Marketplace feeds (Prom.ua; Rozetka / Hotline can be added through Marketplace_Registry).
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-text.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-category-tree.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-feed.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-variations.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-categories.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-values.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-recommendations.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-characteristics.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-term-values.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-feed.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-description-cleanup.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-google-taxonomy.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-google-merchant-feed.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-rozetka-feed.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-form.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-registry.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-storage.php';
		require_once F2000CS_PATH . 'includes/marketplace/interface-marketplace-unit-source.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-wc-source.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-job.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-cli.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-marketplace-fields.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-api.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-category-sync.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-dynamic-pricing.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-id-fill.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-chars-exchange.php';
		require_once F2000CS_PATH . 'includes/marketplace/class-prom-cli.php';
		require_once F2000CS_PATH . 'admin/prom-category-field.php';
		require_once F2000CS_PATH . 'admin/class-prom-term-values-admin.php';
		require_once F2000CS_PATH . 'admin/class-prom-characteristics-admin.php';
		require_once F2000CS_PATH . 'admin/page-marketplaces.php';
		\F2000CS\Prom_Term_Values_Admin::init();
		\F2000CS\Marketplace_Fields::init();
		\F2000CS\Google_Merchant_Feed::init();
	}
	require_once F2000CS_PATH . 'admin/premium-upsell.php';

	require_once F2000CS_PATH . 'admin/settings-page.php';
	require_once F2000CS_PATH . 'admin/admin-assets.php';
	require_once F2000CS_PATH . 'admin/support-widget.php';

	/**
	 * Initialize Freemius immediately.
	 *
	 * During plugin activation this file is included AFTER plugins_loaded
	 * has already fired, so the deferred f2000cs_fs_init() would be too
	 * late: the SDK would never register its activation hook and the
	 * post-activation opt-in wizard would silently never appear.
	 */
	if ( function_exists( 'f2000cs_fs' ) ) {
		f2000cs_fs();
	}

	register_activation_hook( __FILE__, 'f2000cs_activate' );
	register_deactivation_hook( __FILE__, 'f2000cs_deactivate' );

	// Early so cron/front can see migrated SKU prefixes before first admin visit.
	add_action( 'plugins_loaded', 'f2000cs_maybe_run_migrations', 5 );
	add_action( 'admin_init', 'f2000cs_maybe_run_migrations' );
	add_action( 'plugins_loaded', 'f2000cs_init' );

	/**
	 * Initialize plugin on plugins_loaded action.
	 */
	function f2000cs_init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', 'f2000cs_woocommerce_missing_notice' );
			return;
		}

		add_action( \F2000CS\Cron_Job::CRON_HOOK, array( 'F2000CS\Cron_Job', 'update_stock' ) );
		add_action( 'init', array( 'F2000CS\Cron_Job', 'sync_schedule' ) );

		if ( class_exists( 'F2000CS\Frontend_Display' ) ) {
			\F2000CS\Frontend_Display::init();
		}

		add_action( 'admin_notices', 'f2000cs_check_resources' );

		add_action( 'admin_init', 'f2000cs_check_requirements' );
	}

	/**
	 * Admin notice when WooCommerce is not active.
	 */
	function f2000cs_woocommerce_missing_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo '<strong>Factorial2000 Catalog Sync:</strong> ';
		echo esc_html__( 'Цей плагін потребує встановленого та активного WooCommerce.', 'factorial2000-catalog-sync' );
		echo '</p></div>';
	}

	/**
	 * Plugin activation hook.
	 */
	function f2000cs_activate() {
		\F2000CS\Cron_Job::activate();

		if ( ! get_option( 'f2000cs_update_interval' ) ) {
			update_option( 'f2000cs_update_interval', 'hourly' );
		}

		f2000cs_maybe_run_migrations();

		// Deactivation cleared the marketplace events; bring back the saved schedules.
		if ( class_exists( 'F2000CS\Marketplace_Job' ) ) {
			\F2000CS\Marketplace_Job::ensure_schedules();
		}

		set_transient( 'f2000cs_activated', true, 60 );
	}

	/**
	 * Plugin deactivation hook: stop the stock and marketplace cron events.
	 */
	function f2000cs_deactivate() {
		\F2000CS\Cron_Job::deactivate();
		f2000cs_clear_marketplace_cron();
	}

	/**
	 * Add admin notice if server resources are not optimal.
	 */
	function f2000cs_check_resources() {
		if ( get_transient( 'f2000cs_activated' ) ) {
			echo '<div class="notice notice-success is-dismissible">';
			echo '<p><strong>Factorial2000 Catalog Sync:</strong> ' . esc_html__( 'Плагін активовано. Налаштуйте параметри, щоб розпочати оновлення наявності.', 'factorial2000-catalog-sync' ) . '</p>';
			echo '</div>';
			delete_transient( 'f2000cs_activated' );
		}

		$screen = get_current_screen();
		if ( ! $screen || strpos( $screen->id, 'f2000cs-' ) === false ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check for an admin notice, no data is processed.
		$current_page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		if ( ! f2000cs_is_configured() && 'f2000cs-update' === $current_page ) {
			echo '<div class="notice notice-warning">';
			echo '<p><strong>Factorial2000 Catalog Sync:</strong> ' . esc_html__( 'Вкажіть URL XML, щоб розпочати оновлення наявності.', 'factorial2000-catalog-sync' ) . '</p>';
			echo '</div>';
		}
	}

	/**
	 * Check if required PHP extensions are installed.
	 */
	function f2000cs_check_requirements() {
		$missing = array();

		if ( ! extension_loaded( 'xml' ) ) {
			$missing[] = 'XML';
		}

		if ( ! extension_loaded( 'simplexml' ) ) {
			$missing[] = 'SimpleXML';
		}

		if ( ! extension_loaded( 'curl' ) ) {
			$missing[] = 'cURL';
		}

		if ( ! empty( $missing ) ) {
			add_action(
				'admin_notices',
				function () use ( $missing ) {
					echo '<div class="notice notice-error">';
					echo '<p><strong>Factorial2000 Catalog Sync:</strong> ' .
					esc_html__( 'Потрібні такі розширення PHP: ', 'factorial2000-catalog-sync' ) .
					esc_html( implode( ', ', $missing ) ) . '</p>';
					echo '</div>';
				}
			);
		}
	}

} // End Freemius set_basename else.
