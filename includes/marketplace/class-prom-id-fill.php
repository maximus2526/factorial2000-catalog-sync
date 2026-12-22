<?php
/**
 * «Купити на Prom»: button settings and filling empty «ID товару на Prom» from the Prom API.
 *
 * The button (Buy_On_Prom) needs the Prom product id in each product. On a click
 * this reads every product of the Prom shop (products/list, 100 per page) and
 * writes the id only into products whose field is empty; an id set by hand is
 * never changed.
 *
 * Matching is the category sync's (Prom_Category_Sync::match): external_id = Woo
 * id, then the exact SKU. On Prom a variable product is a group of variations;
 * its parent gets the group's page (variation_base_id; a /ua/p{id}-… address of
 * the base opens the group). Only products shown on Prom (status on_display) are
 * used, so the button never leads to a hidden card.
 *
 * Long runs are cut into WP-Cron steps (state in STATE_OPTION, continued by
 * CONT_HOOK), like the category sync.
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Buy on Prom settings and the Prom id fill.
 */
class Prom_Id_Fill {

	const CONT_HOOK    = 'f2000cs_prom_id_fill_continue';
	const STATE_OPTION = 'f2000cs_prom_id_fill_state';
	const LAST_OPTION  = 'f2000cs_prom_id_fill_last';
	const LOCK         = 'f2000cs_prom_id_fill_lock';

	/**
	 * Filled products kept in the saved report.
	 */
	const SAVED_FILLED = 100;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::CONT_HOOK, array( __CLASS__, 'cron_continue' ) );
		add_action( 'admin_post_f2000cs_buy_on_prom_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_f2000cs_prom_id_fill_run', array( __CLASS__, 'handle_run' ) );
	}

	/**
	 * Seconds one web request may spend before handing over to the next event.
	 *
	 * @return float
	 */
	public static function time_budget(): float {
		/**
		 * Filters the time budget (seconds) of one WP-Cron step of the Prom id fill.
		 *
		 * @param float $seconds Default 40.
		 */
		return (float) apply_filters( 'f2000cs_prom_id_fill_time_budget', 40 );
	}

	/**
	 * WP-Cron callback: the next step of a fill that ran out of time.
	 *
	 * @return void
	 */
	public static function cron_continue(): void {
		if ( '' === Prom_Api::token() || ! function_exists( 'f2000cs_is_pro' ) || ! f2000cs_is_pro() ) {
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
	 * Fill empty Prom ids.
	 *
	 * Each page is written as soon as it is read. With a budget the run stops
	 * after that many seconds, keeps its position and counters and schedules
	 * CONT_HOOK; WP-CLI runs without a budget.
	 *
	 * @param array $opts dry_run (bool), max_pages (int, 0 = all), pause_ms (int),
	 *                    budget (float seconds, 0 = none), resume (bool).
	 * @return array Report: status (done|continued|locked|error), message, counts, filled.
	 */
	public static function run( array $opts = array() ): array {
		$dry_run   = ! empty( $opts['dry_run'] );
		$max_pages = max( 0, (int) ( $opts['max_pages'] ?? 0 ) );
		$budget    = (float) ( $opts['budget'] ?? 0 );
		$pause_ms  = (int) ( $opts['pause_ms'] ?? apply_filters( 'f2000cs_prom_cat_sync_pause_ms', 1000 ) );
		$clock     = microtime( true );

		$report = self::fresh_report( $dry_run );

		if ( '' === Prom_Api::token() ) {
			$report['message'] = 'No Prom API key.';
			return self::finish( $report );
		}

		if ( ! $dry_run ) {
			if ( get_transient( self::LOCK ) ) {
				$report['status']  = 'locked';
				$report['message'] = 'Another fill is running.';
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

		while ( true ) {
			$batch = Prom_Api::products_page( (int) $report['last_id'], $pause_ms );

			if ( is_wp_error( $batch ) ) {
				$report['message'] = $batch->get_error_message();
				return self::finish( $report );
			}

			++$report['pages'];

			foreach ( $batch as $item ) {
				self::process( is_array( $item ) ? $item : array(), $report );
			}

			$next = empty( $batch ) ? 0 : (int) ( end( $batch )['id'] ?? 0 );

			if ( count( $batch ) < Prom_Api::PAGE_LIMIT || $next <= 0 || $next === (int) $report['last_id'] || ( $max_pages && $report['pages'] >= $max_pages ) ) {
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

			Prom_Api::pause( $pause_ms );
		}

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
			'status'      => 'error',
			'message'     => '',
			'dry_run'     => $dry_run,
			'started'     => time(),
			'finished'    => 0,
			'last_id'     => 0,
			'steps'       => 1,
			'pages'       => 0,
			'prom_total'  => 0,
			'hidden'      => 0,
			'unmatched'   => 0,
			'filled'      => 0,
			'from_groups' => 0,
			'already_set' => 0,
			'filled_list' => array(),
		);
	}

	/**
	 * Out of time: keep position and counters, continue in a new event.
	 *
	 * @param array $report Report so far.
	 * @return array
	 */
	private static function hand_over( array $report ): array {
		$report['status']      = 'continued';
		$report['filled_list'] = array_slice( $report['filled_list'], 0, self::SAVED_FILLED );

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
	 * One Prom product: the Woo product it belongs to, and its Prom id when the field is empty.
	 *
	 * @param array $item   Prom product.
	 * @param array $report Report (by reference).
	 * @return void
	 */
	private static function process( array $item, array &$report ): void {
		++$report['prom_total'];

		if ( isset( $item['status'] ) && 'on_display' !== $item['status'] ) {
			++$report['hidden'];
			return;
		}

		list( $post_id ) = Prom_Category_Sync::match( $item );

		if ( ! $post_id ) {
			++$report['unmatched'];
			return;
		}

		$prom_id = (int) ( $item['id'] ?? 0 );
		$group   = false;

		// The button lives on the product page: a variation stands for its parent, shown as the Prom group.
		if ( 'product_variation' === get_post_type( $post_id ) ) {
			$post_id = (int) wp_get_post_parent_id( $post_id );
			$base    = (int) ( $item['variation_base_id'] ?? 0 );
			$prom_id = $base > 0 ? $base : $prom_id;
			$group   = true;
		}

		if ( $post_id <= 0 || $prom_id <= 0 || 'product' !== get_post_type( $post_id ) ) {
			++$report['unmatched'];
			return;
		}

		if ( '' !== Buy_On_Prom::get_product_prom_id( $post_id ) || isset( $report['seen'][ $post_id ] ) ) {
			// Variations of one product come one by one: count the product once.
			if ( ! isset( $report['seen'][ $post_id ] ) ) {
				++$report['already_set'];
				$report['seen'][ $post_id ] = 1;
			}
			return;
		}

		$report['seen'][ $post_id ] = 1;
		++$report['filled'];
		$report['from_groups'] += $group ? 1 : 0;

		if ( count( $report['filled_list'] ) < self::SAVED_FILLED ) {
			$report['filled_list'][] = array(
				'post_id' => $post_id,
				'prom_id' => $prom_id,
			);
		}

		if ( ! $report['dry_run'] ) {
			update_post_meta( $post_id, Buy_On_Prom::META_PROM_ID, (string) $prom_id );
		}
	}

	/**
	 * Close the report: save it (not for dry runs), release the lock, log.
	 *
	 * @param array $report Report.
	 * @return array
	 */
	private static function finish( array $report ): array {
		$report['finished'] = time();
		unset( $report['seen'] );

		if ( $report['dry_run'] ) {
			return $report;
		}

		delete_transient( self::LOCK );
		delete_option( self::STATE_OPTION );
		wp_clear_scheduled_hook( self::CONT_HOOK );
		update_option( self::LAST_OPTION, $report, false );

		if ( function_exists( 'f2000cs_log' ) ) {
			f2000cs_log(
				'done' === $report['status']
					? sprintf( 'Prom ids for «Купити на Prom»: %d Prom products, %d filled (%d from variation groups), %d already set, %d hidden, %d unmatched.', $report['prom_total'], $report['filled'], $report['from_groups'], $report['already_set'], $report['hidden'], $report['unmatched'] )
					: 'Prom id fill failed: ' . $report['message'],
				'done' === $report['status'] ? 'info' : 'error'
			);
		}

		return $report;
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
	 * Admin: the «Купити на Prom» section of the «Prom API» screen.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * One line for the Prom.ua card on the Marketplaces page.
	 *
	 * @return string Plain text.
	 */
	public static function summary(): string {
		$state = Buy_On_Prom::is_enabled()
			? __( 'Кнопка «Купити на Prom» увімкнена', 'factorial2000-catalog-sync' )
			: __( 'Кнопка «Купити на Prom» вимкнена', 'factorial2000-catalog-sync' );
		$last  = self::last_report();

		if ( empty( $last['finished'] ) || 'done' !== ( $last['status'] ?? '' ) ) {
			return $state;
		}

		return $state . ' · ' . sprintf(
			/* translators: 1: date, 2: products that got an id */
			__( 'ID заповнено %1$s: %2$d товарів', 'factorial2000-catalog-sync' ),
			wp_date( 'd.m.Y H:i', (int) $last['finished'] ),
			(int) $last['filled']
		);
	}

	/**
	 * Section content.
	 *
	 * @return void
	 */
	public static function render_section(): void {
		$state = get_option( self::STATE_OPTION, array() );
		// A step older than a day is abandoned (run() starts over then), so it no longer blocks the button.
		$running = is_array( $state ) && ! empty( $state['prom_total'] ) && (int) ( $state['started'] ?? 0 ) > time() - DAY_IN_SECONDS;
		$has_key = '' !== Prom_Api::token();
		?>
		<h3 id="buy-on-prom"><?php esc_html_e( 'Купити на Prom', 'factorial2000-catalog-sync' ); ?></h3>
		<p><?php esc_html_e( 'Кнопка веде зі сторінки товару на той самий товар у вашому магазині на Prom.ua. Вставте шорткод [f2000cs_buy_on_prom] у single product layout. Товар без «ID товару на Prom» (бокова панель товару, блок «Prom.ua — кнопка») кнопку не показує.', 'factorial2000-catalog-sync' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="f2000cs_buy_on_prom_save">
			<?php wp_nonce_field( 'f2000cs_buy_on_prom_save', 'f2000cs_buy_on_prom_settings_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Кнопка', 'factorial2000-catalog-sync' ); ?></th>
					<td>
						<label><input type="checkbox" name="f2000cs_buy_on_prom_enabled" value="1" <?php checked( Buy_On_Prom::is_enabled() ); ?>> <?php esc_html_e( 'Показувати кнопку «Купити на Prom» (шорткод [f2000cs_buy_on_prom])', 'factorial2000-catalog-sync' ); ?></label>
						<p class="description"><?php esc_html_e( 'За замовчуванням вимкнено.', 'factorial2000-catalog-sync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="f2000cs-buy-on-prom-shop"><?php esc_html_e( 'Домен магазину на Prom', 'factorial2000-catalog-sync' ); ?></label></th>
					<td>
						<input type="text" id="f2000cs-buy-on-prom-shop" name="f2000cs_buy_on_prom_shop" value="<?php echo esc_attr( Buy_On_Prom::get_shop() ); ?>" placeholder="<?php esc_attr_e( 'myshop.prom.ua', 'factorial2000-catalog-sync' ); ?>" class="regular-text">
						<p class="description"><?php esc_html_e( 'Тільки домен, без https://. Посилання завжди ведуть на українську версію картки: https://домен/ua/p{ID}-{slug}.html.', 'factorial2000-catalog-sync' ); ?></p>
					</td>
				</tr>
			</table>
			<p class="submit"><?php submit_button( __( 'Зберегти', 'factorial2000-catalog-sync' ), 'primary', 'submit', false ); ?></p>
		</form>

		<h4><?php esc_html_e( 'ID товару на Prom', 'factorial2000-catalog-sync' ); ?></h4>
		<p><?php esc_html_e( 'Заповнює порожні «ID товару на Prom» з Prom API: товар знаходиться за external_id (ID товару на сайті), потім за артикулом; для варіативного товару береться сторінка групи варіацій. Заповнені ID не змінюються. Беруться лише товари, які показуються на Prom. Прохід по всьому магазину Prom займає кілька хвилин і продовжується у фоні.', 'factorial2000-catalog-sync' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="f2000cs_prom_id_fill_run">
			<?php wp_nonce_field( 'f2000cs_prom_id_fill_run', 'f2000cs_prom_id_fill_nonce' ); ?>
			<p>
				<?php
				submit_button(
					__( 'Заповнити порожні ID зараз', 'factorial2000-catalog-sync' ),
					'secondary',
					'submit',
					false,
					$has_key && ! $running ? array() : array( 'disabled' => 'disabled' )
				);
				?>
			</p>
			<?php if ( ! $has_key ) : ?>
				<p class="description"><?php esc_html_e( 'Потрібен ключ API (розділ «Ключ API» вище).', 'factorial2000-catalog-sync' ); ?></p>
			<?php endif; ?>
		</form>
		<?php if ( $running ) : ?>
			<p><strong><?php echo esc_html( sprintf( /* translators: 1: products read so far, 2: ids filled so far */ __( 'Заповнення триває: прочитано %1$d товарів Prom, заповнено %2$d ID.', 'factorial2000-catalog-sync' ), (int) $state['prom_total'], (int) ( $state['filled'] ?? 0 ) ) ); ?></strong></p>
		<?php endif; ?>
		<?php
		self::render_last_report( self::last_report() );
	}

	/**
	 * Last run, with the products that got an id.
	 *
	 * @param array $last Last report.
	 * @return void
	 */
	private static function render_last_report( array $last ): void {
		if ( empty( $last['finished'] ) ) {
			return;
		}

		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %s: date and time */
				__( 'Останнє заповнення: %s', 'factorial2000-catalog-sync' ),
				wp_date( 'd.m.Y H:i', (int) $last['finished'] )
			)
		) . '</strong></p>';

		if ( 'done' !== ( $last['status'] ?? '' ) ) {
			echo '<p class="f2000cs-mp-error">' . esc_html( (string) ( $last['message'] ?? '' ) ) . '</p>';
			return;
		}

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: Prom products, 2: filled, 3: of them from variation groups, 4: already set, 5: hidden on Prom, 6: not found on the site */
				__( 'Товарів на Prom: %1$d. Заповнено ID: %2$d (з них варіативних: %3$d). Вже мали ID: %4$d. Приховані на Prom: %5$d. Не знайдено на сайті: %6$d.', 'factorial2000-catalog-sync' ),
				(int) $last['prom_total'],
				(int) $last['filled'],
				(int) $last['from_groups'],
				(int) $last['already_set'],
				(int) $last['hidden'],
				(int) $last['unmatched']
			)
		) . '</p>';

		$list = (array) ( $last['filled_list'] ?? array() );

		if ( ! $list ) {
			return;
		}
		?>
		<details>
			<summary><?php echo esc_html( sprintf( /* translators: %d: products listed */ __( 'Заповнені товари (перші %d)', 'factorial2000-catalog-sync' ), count( $list ) ) ); ?></summary>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Товар', 'factorial2000-catalog-sync' ); ?></th><th><?php esc_html_e( 'ID на Prom', 'factorial2000-catalog-sync' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $list as $row ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( (string) get_edit_post_link( (int) $row['post_id'] ) ); ?>">#<?php echo (int) $row['post_id']; ?></a> <?php echo esc_html( (string) get_the_title( (int) $row['post_id'] ) ); ?></td>
							<td><?php echo (int) $row['prom_id']; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</details>
		<?php
	}

	/**
	 * Save the button settings.
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) );
		}

		check_admin_referer( 'f2000cs_buy_on_prom_save', 'f2000cs_buy_on_prom_settings_nonce' );

		update_option( Buy_On_Prom::OPTION_ENABLED, empty( $_POST['f2000cs_buy_on_prom_enabled'] ) ? '0' : '1' );
		update_option( Buy_On_Prom::OPTION_SHOP, Buy_On_Prom::sanitize_shop( isset( $_POST['f2000cs_buy_on_prom_shop'] ) ? sanitize_text_field( wp_unslash( $_POST['f2000cs_buy_on_prom_shop'] ) ) : '' ) );

		wp_safe_redirect( Prom_Api::panel_url( array( 'f2000cs_notice' => 'buy_saved' ), 'buy-on-prom' ) );
		exit;
	}

	/**
	 * «Заповнити порожні ID зараз»: one step in this request, the rest in WP-Cron.
	 *
	 * @return void
	 */
	public static function handle_run(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) );
		}

		check_admin_referer( 'f2000cs_prom_id_fill_run', 'f2000cs_prom_id_fill_nonce' );

		if ( '' === Prom_Api::token() ) {
			$notice = 'needs_key';
		} else {
			$result = self::run( array( 'budget' => min( 20.0, self::time_budget() ) ) );
			$notice = array(
				'continued' => 'ids_continued',
				'done'      => 'ids_done',
				'locked'    => 'ids_locked',
			)[ $result['status'] ] ?? 'ids_error';
		}

		wp_safe_redirect( Prom_Api::panel_url( array( 'f2000cs_notice' => $notice ), 'buy-on-prom' ) );
		exit;
	}
}

Prom_Id_Fill::init();
