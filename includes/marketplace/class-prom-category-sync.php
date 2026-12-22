<?php
/**
 * «Категорія ProSale»: the Prom marketplace category each product currently sits in.
 *
 * Pages through the Prom.ua seller API (products/list), maps every Prom product to
 * a WooCommerce product or variation (external_id = Woo id, then the exact SKU) and
 * keeps the marketplace category Prom shows for it (product.category — the one on
 * /cms/category and the one ProSale commissions go by) in product meta.
 *
 * Read-only towards Prom and towards the feed: the per-product override
 * _f2000cs_prom_category_id is never written, so the Prom feed does not change.
 *
 * The API key, the HTTP calls and the settings screen are Prom_Api's: this class
 * renders the «Категорії ProSale» section of the «Prom API» screen.
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Prom marketplace category sync.
 */
class Prom_Category_Sync {

	const CRON_HOOK       = 'f2000cs_prom_category_sync';
	const CONT_HOOK       = 'f2000cs_prom_category_sync_continue';
	const STATE_OPTION    = 'f2000cs_prom_cat_sync_state';
	const TOKEN_OPTION    = Prom_Api::TOKEN_OPTION;
	const SETTINGS_OPTION = 'f2000cs_prom_cat_sync';
	const LAST_OPTION     = 'f2000cs_prom_cat_sync_last';
	const LOCK            = 'f2000cs_prom_cat_sync_lock';
	const API_BASE        = Prom_Api::API_BASE;
	const PAGE_LIMIT      = Prom_Api::PAGE_LIMIT;

	/**
	 * Meta: Prom marketplace category id the product is in right now.
	 */
	const META_ID = '_f2000cs_prom_current_category_id';

	/**
	 * Meta: that category's name (caption from the API).
	 */
	const META_NAME = '_f2000cs_prom_current_category_name';

	/**
	 * Meta: Prom product id the Woo product was matched to.
	 */
	const META_PROM_ID = '_f2000cs_prom_product_id';

	/**
	 * Meta: unix time of the sync that last saw the product on Prom.
	 */
	const META_SYNCED = '_f2000cs_prom_current_category_synced';

	/**
	 * How often the sync may run.
	 */
	const FREQUENCIES = array( 'once', 'twicedaily', 'daily', 'weekly' );

	/**
	 * Changes kept in the saved last-run report.
	 */
	const SAVED_CHANGES = 100;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_run' ) );
		add_action( self::CONT_HOOK, array( __CLASS__, 'cron_continue' ) );
		add_action( 'admin_init', array( __CLASS__, 'sync_schedule' ) );
		add_action( 'admin_post_f2000cs_prom_cat_sync_save', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * API key (Prom_Api::token()).
	 *
	 * @return string
	 */
	public static function token(): string {
		return Prom_Api::token();
	}

	/**
	 * Whether the key comes from wp-config.php (Prom_Api::token_from_constant()).
	 *
	 * @return bool
	 */
	public static function token_from_constant(): bool {
		return Prom_Api::token_from_constant();
	}

	/**
	 * Save the key (Prom_Api::save_token()).
	 *
	 * @param string $token API key.
	 * @return void
	 */
	public static function save_token( string $token ): void {
		Prom_Api::save_token( $token );
	}

	/**
	 * Settings: enabled (pull categories from Prom on a schedule) and frequency.
	 *
	 * @return array{enabled:bool,frequency:string}
	 */
	public static function settings(): array {
		$raw = get_option( self::SETTINGS_OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();

		$frequency = (string) ( $raw['frequency'] ?? 'daily' );

		return array(
			'enabled'   => ! empty( $raw['enabled'] ),
			'frequency' => in_array( $frequency, self::FREQUENCIES, true ) ? $frequency : 'daily',
		);
	}

	/**
	 * Save settings and bring the schedule in line.
	 *
	 * «once» schedules a single run a minute later, unless the form runs it now.
	 *
	 * @param bool   $enabled   Pull categories on a schedule.
	 * @param string $frequency One of FREQUENCIES.
	 * @param bool   $run_now   The form runs a sync right away.
	 * @return void
	 */
	public static function save_settings( bool $enabled, string $frequency, bool $run_now = false ): void {
		update_option(
			self::SETTINGS_OPTION,
			array(
				'enabled'   => $enabled,
				'frequency' => in_array( $frequency, self::FREQUENCIES, true ) ? $frequency : 'daily',
			),
			false
		);

		self::sync_schedule();

		if ( ! $run_now && 'once' === self::settings()['frequency'] && self::is_active() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
	}

	/**
	 * Whether the scheduled sync should run: enabled, a key and Pro.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::settings()['enabled'] && '' !== self::token() && function_exists( 'f2000cs_is_pro' ) && f2000cs_is_pro();
	}

	/**
	 * Schedule, reschedule or clear the cron event to match the settings.
	 *
	 * @return void
	 */
	public static function sync_schedule(): void {
		if ( ! self::is_active() ) {
			if ( wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
			return;
		}

		$frequency = self::settings()['frequency'];

		// «Один раз»: no recurring event; the single one comes from save_settings().
		if ( 'once' === $frequency ) {
			if ( false !== wp_get_schedule( self::CRON_HOOK ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
			return;
		}

		if ( wp_next_scheduled( self::CRON_HOOK ) && wp_get_schedule( self::CRON_HOOK ) === $frequency ) {
			return;
		}

		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, $frequency, self::CRON_HOOK );
	}

	/**
	 * WP-Cron callback: a fresh sync, cut into time-limited steps.
	 *
	 * @return void
	 */
	public static function cron_run(): void {
		if ( ! self::is_active() ) {
			return;
		}

		self::run(
			array(
				'budget' => self::time_budget(),
				'resume' => false,
			)
		);
	}

	/**
	 * WP-Cron callback: the next step of a sync that ran out of time.
	 *
	 * Also continues a manual run from the settings page, so only the key and Pro
	 * are required, not the schedule.
	 *
	 * @return void
	 */
	public static function cron_continue(): void {
		if ( '' === self::token() || ! function_exists( 'f2000cs_is_pro' ) || ! f2000cs_is_pro() ) {
			delete_option( self::STATE_OPTION );
			return;
		}

		$report = self::run(
			array(
				'budget' => self::time_budget(),
				'resume' => true,
			)
		);

		// Another step still holds the lock: this event is spent, so look again later.
		if ( 'locked' === $report['status'] && ! wp_next_scheduled( self::CONT_HOOK ) ) {
			wp_schedule_single_event( time() + Prom_Api::LOCK_TTL, self::CONT_HOOK );
		}
	}

	/**
	 * Seconds one web request may spend on the sync before handing over to the next event.
	 *
	 * @return float
	 */
	public static function time_budget(): float {
		/**
		 * Filters the time budget (seconds) of one WP-Cron step of the Prom category sync.
		 *
		 * @param float $seconds Default 40.
		 */
		return (float) apply_filters( 'f2000cs_prom_cat_sync_time_budget', 40 );
	}

	/**
	 * Run the sync.
	 *
	 * Each page is written as soon as it is read, so a sync cut short (time limit,
	 * API error) leaves correct data for the products it reached. With a budget
	 * the run stops after that many seconds, keeps its position and counters and
	 * schedules CONT_HOOK; WP-CLI runs without a budget.
	 *
	 * @param array $opts dry_run (bool), max_pages (int, 0 = all), pause_ms (int),
	 *                    budget (float seconds, 0 = none), resume (bool).
	 * @return array Report: status (done|continued|locked|error), message, counts, changes.
	 */
	public static function run( array $opts = array() ): array {
		$dry_run   = ! empty( $opts['dry_run'] );
		$max_pages = max( 0, (int) ( $opts['max_pages'] ?? 0 ) );
		$budget    = (float) ( $opts['budget'] ?? 0 );
		$pause_ms  = (int) ( $opts['pause_ms'] ?? apply_filters( 'f2000cs_prom_cat_sync_pause_ms', 1000 ) );
		$clock     = microtime( true );

		$report = self::fresh_report( $dry_run );

		if ( '' === self::token() ) {
			$report['message'] = 'No Prom API key.';
			return self::finish( $report );
		}

		if ( ! $dry_run ) {
			if ( get_transient( self::LOCK ) ) {
				$report['status']  = 'locked';
				$report['message'] = 'Another sync is running.';
				return $report;
			}
			set_transient( self::LOCK, 1, Prom_Api::LOCK_TTL );

			$state = get_option( self::STATE_OPTION, array() );

			if ( ! empty( $opts['resume'] ) && is_array( $state ) && isset( $state['last_id'] ) && (int) ( $state['started'] ?? 0 ) > time() - DAY_IN_SECONDS ) {
				$report = array_merge( $report, $state );
			}
			delete_option( self::STATE_OPTION );
		}

		$resumable = ! $dry_run && $budget > 0;

		if ( $resumable ) {
			Prom_Api::extend_time_limit( $budget );
			self::checkpoint( $report );
		}

		$touched = array();

		while ( true ) {
			$batch = self::fetch_page( (int) $report['last_id'], $pause_ms );

			if ( is_wp_error( $batch ) ) {
				$report['message'] = $batch->get_error_message();
				return self::finish( $report );
			}

			++$report['pages'];

			foreach ( $batch as $item ) {
				self::process( is_array( $item ) ? $item : array(), $report, $touched );
			}

			$next = empty( $batch ) ? 0 : (int) ( end( $batch )['id'] ?? 0 );

			if ( count( $batch ) < self::PAGE_LIMIT || $next <= 0 || $next === (int) $report['last_id'] || ( $max_pages && $report['pages'] >= $max_pages ) ) {
				break;
			}

			$report['last_id'] = $next;

			if ( ! $dry_run && $budget > 0 && microtime( true ) - $clock >= $budget ) {
				return self::hand_over( $report );
			}

			if ( $resumable ) {
				self::checkpoint( $report );
			} elseif ( ! $dry_run ) {
				set_transient( self::LOCK, 1, Prom_Api::LOCK_TTL );
			}

			self::pause( $pause_ms );
		}

		self::apply_pending( $report, $touched );
		$report['status'] = 'done';

		return self::finish( $report );
	}

	/**
	 * Save the position after a page, so a step the server kills goes on from here.
	 *
	 * The continuation is scheduled in advance, for after the lock of a dead step has
	 * expired; a step that ends normally replaces or clears it.
	 *
	 * @param array $report Report so far.
	 * @return void
	 */
	private static function checkpoint( array $report ): void {
		$state           = $report;
		$state['status'] = 'continued';
		++$state['steps'];

		$state['changes'] = array_slice( $state['changes'], 0, self::SAVED_CHANGES );

		update_option( self::STATE_OPTION, $state, false );
		set_transient( self::LOCK, 1, Prom_Api::LOCK_TTL );

		if ( ! wp_next_scheduled( self::CONT_HOOK ) ) {
			wp_schedule_single_event( time() + Prom_Api::LOCK_TTL + MINUTE_IN_SECONDS, self::CONT_HOOK );
		}
	}

	/**
	 * Empty report.
	 *
	 * @param bool $dry_run Dry run.
	 * @return array
	 */
	private static function fresh_report( bool $dry_run ): array {
		return array(
			'status'           => 'error',
			'message'          => '',
			'dry_run'          => $dry_run,
			'started'          => time(),
			'finished'         => 0,
			'last_id'          => 0,
			'steps'            => 1,
			'pages'            => 0,
			'prom_total'       => 0,
			'matched'          => 0,
			'by_external'      => 0,
			'by_sku'           => 0,
			'unmatched'        => 0,
			'no_category'      => 0,
			'posts'            => 0,
			'new'              => 0,
			'changed'          => 0,
			'unchanged'        => 0,
			'changes'          => array(),
			'unmatched_sample' => array(),
			'pending'          => array(),
		);
	}

	/**
	 * Out of time: keep position and counters, continue in a new event.
	 *
	 * @param array $report Report so far.
	 * @return array
	 */
	private static function hand_over( array $report ): array {
		$report['status']  = 'continued';
		$report['changes'] = array_slice( $report['changes'], 0, self::SAVED_CHANGES );

		$state = $report;
		++$state['steps'];
		update_option( self::STATE_OPTION, $state, false );

		// Sooner than the safety continuation of checkpoint().
		wp_clear_scheduled_hook( self::CONT_HOOK );
		wp_schedule_single_event( time() + 30, self::CONT_HOOK );

		delete_transient( self::LOCK );

		return $report;
	}

	/**
	 * Map one Prom product and write its category to the Woo post(s).
	 *
	 * @param array $item    Prom product.
	 * @param array $report  Report (by reference).
	 * @param array $touched post_id => 'direct' written in this request (by reference).
	 * @return void
	 */
	private static function process( array $item, array &$report, array &$touched ): void {
		++$report['prom_total'];

		list( $post_id, $how ) = self::match( $item );

		if ( ! $post_id ) {
			++$report['unmatched'];
			if ( count( $report['unmatched_sample'] ) < 20 ) {
				$report['unmatched_sample'][] = array(
					'prom_id'     => (int) ( $item['id'] ?? 0 ),
					'external_id' => (string) ( $item['external_id'] ?? '' ),
					'sku'         => (string) ( $item['sku'] ?? '' ),
				);
			}
			return;
		}

		++$report['matched'];
		++$report[ 'external' === $how ? 'by_external' : 'by_sku' ];

		$category = is_array( $item['category'] ?? null ) ? $item['category'] : array();
		$cat_id   = isset( $category['id'] ) ? (string) (int) $category['id'] : '';

		if ( '' === $cat_id || '0' === $cat_id ) {
			++$report['no_category'];
			return;
		}

		$entry = array(
			'category_id'   => $cat_id,
			'category_name' => sanitize_text_field( (string) ( $category['caption'] ?? ( $category['name'] ?? '' ) ) ),
			'prom_id'       => (int) ( $item['id'] ?? 0 ),
		);

		if ( 'direct' !== ( $touched[ $post_id ] ?? '' ) ) {
			self::write( $post_id, $entry, $report );
			$touched[ $post_id ] = 'direct';
		}

		// A variation also tells its parent the category; written at the end, and only
		// when the parent itself is not on Prom (then its own category wins).
		if ( 'product_variation' === get_post_type( $post_id ) ) {
			$parent = (int) wp_get_post_parent_id( $post_id );

			if ( $parent > 0 && ! isset( $report['pending'][ $parent ] ) ) {
				$report['pending'][ $parent ] = array( $entry['category_id'], $entry['category_name'] );
			}
		}
	}

	/**
	 * Parents known only through their variations: write them unless matched directly in this sync.
	 *
	 * @param array $report  Report (by reference).
	 * @param array $touched Posts written directly in this request.
	 * @return void
	 */
	private static function apply_pending( array &$report, array $touched ): void {
		foreach ( $report['pending'] as $parent => $category ) {
			$parent = (int) $parent;

			if ( isset( $touched[ $parent ] ) || (int) get_post_meta( $parent, self::META_SYNCED, true ) >= (int) $report['started'] ) {
				continue;
			}

			self::write(
				$parent,
				array(
					'category_id'   => (string) $category[0],
					'category_name' => (string) $category[1],
					'prom_id'       => 0,
				),
				$report
			);
		}

		$report['pending'] = array();
	}

	/**
	 * Woo post for a Prom product: external_id = Woo id, then the exact SKU.
	 *
	 * external_id may come from another system that filled the Prom shop before, and then
	 * equal the id of an unrelated post. So when both sides have an article and they
	 * differ, the external_id is not trusted.
	 *
	 * @param array $item Prom product.
	 * @return array{0:int,1:string} Post id (0 = none) and how it matched.
	 */
	public static function match( array $item ): array {
		$external = trim( (string) ( $item['external_id'] ?? '' ) );
		$sku      = trim( (string) ( $item['sku'] ?? '' ) );

		if ( '' !== $external && ctype_digit( $external ) ) {
			$id = (int) $external;

			if ( $id > 0 && in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) && self::sku_fits( $id, $sku ) ) {
				return array( $id, 'external' );
			}
		}

		if ( '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$id = (int) wc_get_product_id_by_sku( $sku );

			if ( $id > 0 ) {
				return array( $id, 'sku' );
			}
		}

		return array( 0, '' );
	}

	/**
	 * Whether a Prom article can belong to a Woo post.
	 *
	 * The feed sends the post's own SKU; the main offer of a variable product carries the
	 * SKU of one of its variations, and a variation without a SKU its parent's.
	 *
	 * @param int    $post_id Product or variation id.
	 * @param string $sku     Article on Prom.
	 * @return bool True also when there is nothing to compare.
	 */
	private static function sku_fits( int $post_id, string $sku ): bool {
		if ( '' === $sku ) {
			return true;
		}

		$same = static function ( string $own ) use ( $sku ): bool {
			return in_array( Marketplace_Text::lower( $sku ), array( Marketplace_Text::lower( $own ), Marketplace_Text::lower( Prom_Feed::prom_article( $own ) ) ), true );
		};

		$own = trim( (string) get_post_meta( $post_id, '_sku', true ) );

		if ( '' !== $own && $same( $own ) ) {
			return true;
		}

		if ( 'product_variation' === get_post_type( $post_id ) ) {
			if ( '' !== $own ) {
				return false;
			}

			$parent_sku = trim( (string) get_post_meta( (int) wp_get_post_parent_id( $post_id ), '_sku', true ) );

			return '' === $parent_sku || $same( $parent_sku );
		}

		$variation_skus = self::variation_skus( $post_id );

		if ( '' === $own && ! $variation_skus ) {
			return true;
		}

		foreach ( $variation_skus as $variation_sku ) {
			if ( $same( $variation_sku ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * SKUs of a product's variations.
	 *
	 * @param int $post_id Product id.
	 * @return array<int,string>
	 */
	private static function variation_skus( int $post_id ): array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;

		if ( ! is_object( $product ) || ! method_exists( $product, 'get_children' ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variable' ) ) {
			return array();
		}

		$skus = array();

		foreach ( (array) $product->get_children() as $child_id ) {
			$skus[] = trim( (string) get_post_meta( (int) $child_id, '_sku', true ) );
		}

		return array_values( array_filter( $skus, 'strlen' ) );
	}

	/**
	 * Write (or, in a dry run, only count) one post's category.
	 *
	 * @param int   $post_id Post id.
	 * @param array $entry   category_id, category_name, prom_id (0 = keep).
	 * @param array $report  Report (by reference).
	 * @return void
	 */
	private static function write( int $post_id, array $entry, array &$report ): void {
		$old = (string) get_post_meta( $post_id, self::META_ID, true );

		++$report['posts'];

		if ( '' === $old ) {
			++$report['new'];
		} elseif ( $old !== $entry['category_id'] ) {
			++$report['changed'];
			$report['changes'][] = array(
				'post_id'  => $post_id,
				'old_id'   => $old,
				'old_name' => (string) get_post_meta( $post_id, self::META_NAME, true ),
				'new_id'   => $entry['category_id'],
				'new_name' => $entry['category_name'],
			);
		} else {
			++$report['unchanged'];
		}

		if ( $report['dry_run'] ) {
			return;
		}

		if ( $old !== $entry['category_id'] ) {
			update_post_meta( $post_id, self::META_ID, $entry['category_id'] );
		}
		if ( (string) get_post_meta( $post_id, self::META_NAME, true ) !== $entry['category_name'] ) {
			update_post_meta( $post_id, self::META_NAME, $entry['category_name'] );
		}
		if ( $entry['prom_id'] > 0 && (int) get_post_meta( $post_id, self::META_PROM_ID, true ) !== $entry['prom_id'] ) {
			update_post_meta( $post_id, self::META_PROM_ID, $entry['prom_id'] );
		}
		update_post_meta( $post_id, self::META_SYNCED, time() );
	}

	/**
	 * Close the report: save it (not for dry runs), release the lock, log.
	 *
	 * @param array $report Report.
	 * @return array
	 */
	private static function finish( array $report ): array {
		$report['finished'] = time();

		if ( $report['dry_run'] ) {
			return $report;
		}

		delete_transient( self::LOCK );
		delete_option( self::STATE_OPTION );
		wp_clear_scheduled_hook( self::CONT_HOOK );

		$saved            = $report;
		$saved['changes'] = array_slice( $report['changes'], 0, self::SAVED_CHANGES );
		unset( $saved['pending'] );
		update_option( self::LAST_OPTION, $saved, false );

		if ( function_exists( 'f2000cs_log' ) ) {
			f2000cs_log(
				'done' === $report['status']
					? sprintf( 'Prom categories: %d Prom products, %d matched, %d unmatched, %d new, %d changed.', $report['prom_total'], $report['matched'], $report['unmatched'], $report['new'], $report['changed'] )
					: 'Prom categories sync failed: ' . $report['message'],
				'done' === $report['status'] ? 'info' : 'error'
			);
		}

		return $report;
	}

	/**
	 * One page of products/list (Prom_Api::products_page()).
	 *
	 * @param int $last_id  Last Prom id of the previous page (0 = first page).
	 * @param int $pause_ms Base pause between retries.
	 * @return array|\WP_Error Products.
	 */
	public static function fetch_page( int $last_id, int $pause_ms = 1000 ) {
		return Prom_Api::products_page( $last_id, $pause_ms );
	}

	/**
	 * Sleep between requests (Prom answers 429 to fast paging).
	 *
	 * @param int $ms Milliseconds.
	 * @return void
	 */
	private static function pause( int $ms ): void {
		Prom_Api::pause( $ms );
	}

	/**
	 * Last saved run report.
	 *
	 * @return array
	 */
	public static function last_report(): array {
		$report = get_option( self::LAST_OPTION, array() );

		return is_array( $report ) ? $report : array();
	}

	/*
	 * ---------------------------------------------------------------------
	 * Admin: settings page and the product box.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The settings: section «Категорії ProSale» of the «Prom API» screen (Marketplaces → Prom.ua).
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function panel_url( array $args = array() ): string {
		return Prom_Api::panel_url( $args, 'prosale' );
	}

	/**
	 * One line for the Prom.ua card on the Marketplaces page.
	 *
	 * @return string Plain text.
	 */
	public static function summary(): string {
		if ( '' === self::token() ) {
			return __( 'Не налаштовано: потрібен API-ключ Prom.', 'factorial2000-catalog-sync' );
		}

		$settings = self::settings();
		$last     = self::last_report();
		$state    = __( 'Вимкнено', 'factorial2000-catalog-sync' );

		if ( $settings['enabled'] ) {
			$state = 'once' === $settings['frequency']
				? __( 'Один раз', 'factorial2000-catalog-sync' )
				: __( 'Увімкнено', 'factorial2000-catalog-sync' );
		}

		if ( empty( $last['finished'] ) ) {
			return $state . ' · ' . __( 'ще не запускалось', 'factorial2000-catalog-sync' );
		}

		if ( 'done' !== ( $last['status'] ?? '' ) ) {
			return $state . ' · ' . __( 'остання спроба з помилкою', 'factorial2000-catalog-sync' );
		}

		return $state . ' · ' . sprintf(
			/* translators: 1: date, 2: products with a category, 3: changed */
			__( '%1$s: категорія у %2$d товарів, змінилось %3$d', 'factorial2000-catalog-sync' ),
			wp_date( 'd.m.Y H:i', (int) $last['finished'] ),
			(int) $last['posts'],
			(int) $last['changed']
		);
	}

	/**
	 * The old screen of its own: now the «Prom API» screen, which shows this section.
	 *
	 * @return void
	 */
	public static function render_panel(): void {
		Prom_Api::render_panel();
	}

	/**
	 * Section «Категорії ProSale» of the «Prom API» screen.
	 *
	 * @return void
	 */
	public static function render_section(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = self::settings();
		$last     = self::last_report();
		$next     = wp_next_scheduled( self::CRON_HOOK );
		$labels   = array(
			'once'       => __( 'Один раз (без розкладу)', 'factorial2000-catalog-sync' ),
			'twicedaily' => __( 'Двічі на день', 'factorial2000-catalog-sync' ),
			'daily'      => __( 'Раз на день', 'factorial2000-catalog-sync' ),
			'weekly'     => __( 'Раз на тиждень', 'factorial2000-catalog-sync' ),
		);
		?>
		<div class="f2000cs-prosale">
			<h3 id="prosale"><?php esc_html_e( 'Категорії ProSale', 'factorial2000-catalog-sync' ); ?></h3>
			<p><?php esc_html_e( 'Плагін читає з Prom.ua API, у якій категорії маркетплейсу (ту, за якою рахується комісія ProSale) зараз стоїть кожен товар, і показує її в товарі в блоці «Prom.ua — категорія і характеристики». Вигрузку для Prom це не змінює.', 'factorial2000-catalog-sync' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="f2000cs_prom_cat_sync_save">
				<?php wp_nonce_field( 'f2000cs_prom_cat_sync_save', 'f2000cs_prom_cat_sync_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Завантажувати з Prom', 'factorial2000-catalog-sync' ); ?></th>
						<td><label><input type="checkbox" name="f2000cs_prom_cat_sync_enabled" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Записувати поточну категорію Prom у кожен товар за розкладом', 'factorial2000-catalog-sync' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="f2000cs-prom-cat-sync-frequency"><?php esc_html_e( 'Як часто', 'factorial2000-catalog-sync' ); ?></label></th>
						<td>
							<select id="f2000cs-prom-cat-sync-frequency" name="f2000cs_prom_cat_sync_frequency">
								<?php foreach ( $labels as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['frequency'] === $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( $next ) : ?>
								<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date and time */ __( 'Наступний запуск: %s', 'factorial2000-catalog-sync' ), wp_date( 'Y-m-d H:i', (int) $next ) ) ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<p class="submit">
					<?php submit_button( __( 'Зберегти', 'factorial2000-catalog-sync' ), 'primary', 'submit', false ); ?>
					<?php submit_button( __( 'Зберегти й запустити зараз', 'factorial2000-catalog-sync' ), 'secondary', 'f2000cs_prom_cat_sync_run', false ); ?>
				</p>
			</form>
			<?php
			$state = get_option( self::STATE_OPTION, array() );
			if ( is_array( $state ) && ! empty( $state['prom_total'] ) ) :
				?>
				<p><strong><?php echo esc_html( sprintf( /* translators: %d: products read so far */ __( 'Синхронізація триває: прочитано %d товарів Prom.', 'factorial2000-catalog-sync' ), (int) $state['prom_total'] ) ); ?></strong></p>
			<?php endif; ?>
			<?php self::render_last_report( $last ); ?>
		</div>
		<?php
	}

	/**
	 * Last run summary.
	 *
	 * @param array $last Saved report.
	 * @return void
	 */
	private static function render_last_report( array $last ): void {
		if ( empty( $last['finished'] ) ) {
			return;
		}
		?>
		<h4><?php esc_html_e( 'Останній запуск', 'factorial2000-catalog-sync' ); ?></h4>
		<p>
			<?php
			echo esc_html(
				'done' === ( $last['status'] ?? '' )
					? sprintf(
						/* translators: 1: date, 2: Prom products, 3: matched, 4: unmatched, 5: new, 6: changed, 7: without category */
						__( '%1$s: товарів на Prom %2$d, знайдено на сайті %3$d, не знайдено %4$d; нових категорій %5$d, змінилося %6$d, без категорії на Prom %7$d.', 'factorial2000-catalog-sync' ),
						wp_date( 'Y-m-d H:i', (int) $last['finished'] ),
						(int) $last['prom_total'],
						(int) $last['matched'],
						(int) $last['unmatched'],
						(int) $last['new'],
						(int) $last['changed'],
						(int) $last['no_category']
					)
					: sprintf(
						/* translators: 1: date, 2: error */
						__( '%1$s: помилка — %2$s', 'factorial2000-catalog-sync' ),
						wp_date( 'Y-m-d H:i', (int) $last['finished'] ),
						(string) ( $last['message'] ?? '' )
					)
			);
			?>
		</p>
		<?php if ( ! empty( $last['changes'] ) ) : ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Товар', 'factorial2000-catalog-sync' ); ?></th><th><?php esc_html_e( 'Було', 'factorial2000-catalog-sync' ); ?></th><th><?php esc_html_e( 'Стало', 'factorial2000-catalog-sync' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $last['changes'] as $change ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $change['post_id'] . '&action=edit' ) ); ?>">#<?php echo (int) $change['post_id']; ?></a></td>
						<td><?php echo esc_html( $change['old_name'] . ' (#' . $change['old_id'] . ')' ); ?></td>
						<td><?php echo esc_html( $change['new_name'] . ' (#' . $change['new_id'] . ')' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		endif;
	}

	/**
	 * Save the settings form (and optionally run now).
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) );
		}

		check_admin_referer( 'f2000cs_prom_cat_sync_save', 'f2000cs_prom_cat_sync_nonce' );

		$frequency = isset( $_POST['f2000cs_prom_cat_sync_frequency'] ) ? sanitize_key( wp_unslash( $_POST['f2000cs_prom_cat_sync_frequency'] ) ) : 'daily';
		$run_now   = ! empty( $_POST['f2000cs_prom_cat_sync_run'] ) && '' !== self::token();
		self::save_settings( ! empty( $_POST['f2000cs_prom_cat_sync_enabled'] ), $frequency, $run_now );

		$notice = 'saved';

		if ( $run_now ) {
			// One step in this request; the rest continues in WP-Cron (see cron_continue()).
			$result = self::run( array( 'budget' => min( 20.0, self::time_budget() ) ) );
			$notice = 'continued' === $result['status'] ? 'continued' : 'ran';
		}

		wp_safe_redirect( self::panel_url( array( 'f2000cs_notice' => $notice ) ) );
		exit;
	}
}

Prom_Category_Sync::init();
