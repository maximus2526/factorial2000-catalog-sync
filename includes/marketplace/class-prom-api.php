<?php
/**
 * Prom.ua seller API: the key, its check and the «Prom API» screen.
 *
 * One place for everything that needs the key (Marketplaces → Prom.ua → «Prom API»):
 * - the key itself (option, or the F2000CS_PROM_API_TOKEN constant in wp-config.php)
 *   and a check that reads one product and the key's expiry date;
 * - «Категорії ProSale» (Prom_Category_Sync): the current marketplace category of each product;
 * - «Купити на Prom» (Prom_Id_Fill): the button settings and filling empty Prom product ids.
 *
 * The key is never printed, logged or sent anywhere but my.prom.ua.
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Prom API key and screen.
 */
class Prom_Api {

	const API_BASE      = 'https://my.prom.ua/api/v1';
	const PAGE_LIMIT    = 100;
	const TOKEN_OPTION  = 'f2000cs_prom_api_token';
	const STATUS_OPTION = 'f2000cs_prom_api_status';
	const CONSTANT      = 'F2000CS_PROM_API_TOKEN';
	const VIEW          = 'api';

	/**
	 * Seconds the lock of a sync step lives; renewed after every page, and longer than the
	 * slowest page (four attempts of 60 s with pauses).
	 */
	const LOCK_TTL = 300;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_post_f2000cs_prom_api_save', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * API key: the constant (wp-config.php) wins over the option.
	 *
	 * @return string
	 */
	public static function token(): string {
		if ( self::token_from_constant() ) {
			return trim( (string) constant( self::CONSTANT ) );
		}

		return trim( (string) get_option( self::TOKEN_OPTION, '' ) );
	}

	/**
	 * Whether the key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function token_from_constant(): bool {
		return defined( self::CONSTANT ) && '' !== trim( (string) constant( self::CONSTANT ) );
	}

	/**
	 * Save the key (never autoloaded). Empty deletes it. The last check no longer applies.
	 *
	 * @param string $token API key.
	 * @return void
	 */
	public static function save_token( string $token ): void {
		$token = trim( $token );

		delete_option( self::STATUS_OPTION );

		if ( '' === $token ) {
			delete_option( self::TOKEN_OPTION );
			return;
		}

		update_option( self::TOKEN_OPTION, $token, false );
	}

	/**
	 * User-Agent of the API requests.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'Factorial2000-Catalog-Sync/' . ( defined( 'F2000CS_VERSION' ) ? F2000CS_VERSION : '1' );
	}

	/**
	 * GET a path of the API. Retries 429 and 5xx a few times.
	 *
	 * @param string $path     Path from /api/v1, with the query string.
	 * @param int    $pause_ms Base pause between retries.
	 * @return array|\WP_Error array{code:int, data:array, expires:string}
	 */
	public static function get( string $path, int $pause_ms = 1000 ) {
		if ( '' === self::token() ) {
			return new \WP_Error( 'f2000cs_prom_no_key', 'No Prom API key.' );
		}

		$url = self::API_BASE . $path;

		for ( $attempt = 0; $attempt < 4; $attempt++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'    => 60,
					// Prom answers «WordPress/…» clients with an empty 200, so send our own name.
					'user-agent' => self::user_agent(),
					'headers'    => array(
						'Authorization' => 'Bearer ' . self::token(),
						'Accept'        => 'application/json',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				// The message is WP's own (no headers), so it never carries the key.
				$error = new \WP_Error( 'f2000cs_prom_http', 'Prom API request failed: ' . $response->get_error_message() );
				self::pause( $pause_ms * ( $attempt + 1 ) );
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( 401 === $code || 403 === $code ) {
				return new \WP_Error( 'f2000cs_prom_auth', 'Prom API rejected the key (HTTP ' . $code . ').' );
			}

			if ( 429 === $code || $code >= 500 ) {
				$error = new \WP_Error( 'f2000cs_prom_http', 'Prom API HTTP ' . $code . '.' );
				self::pause( max( $pause_ms, 1000 ) * ( $attempt + 2 ) );
				continue;
			}

			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

			if ( 200 !== $code || ! is_array( $data ) ) {
				return new \WP_Error( 'f2000cs_prom_response', 'Unexpected Prom API response (HTTP ' . $code . ').' );
			}

			return array(
				'code'    => $code,
				'data'    => $data,
				'expires' => (string) wp_remote_retrieve_header( $response, 'x-api-token-expires-at' ),
			);
		}

		return $error ?? new \WP_Error( 'f2000cs_prom_http', 'Prom API request failed.' );
	}

	/**
	 * One page of products/list (newest first; last_id = the last id of the previous page).
	 *
	 * @param int $last_id  Last Prom id of the previous page (0 = first page).
	 * @param int $pause_ms Base pause between retries.
	 * @return array|\WP_Error Products.
	 */
	public static function products_page( int $last_id, int $pause_ms = 1000 ) {
		$result = self::get( '/products/list?limit=' . self::PAGE_LIMIT . ( $last_id > 0 ? '&last_id=' . $last_id : '' ), $pause_ms );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! isset( $result['data']['products'] ) || ! is_array( $result['data']['products'] ) ) {
			return new \WP_Error( 'f2000cs_prom_response', 'Unexpected Prom API response (HTTP ' . $result['code'] . ').' );
		}

		return array_values( $result['data']['products'] );
	}

	/**
	 * Ask PHP for enough time for one sync step and its last page (best effort).
	 *
	 * @param float $budget Seconds of the step.
	 * @return void
	 */
	public static function extend_time_limit( float $budget ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( (int) ceil( $budget ) + self::LOCK_TTL ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort.
		}
	}

	/**
	 * Sleep between requests (Prom answers 429 to fast paging).
	 *
	 * @param int $ms Milliseconds.
	 * @return void
	 */
	public static function pause( int $ms ): void {
		if ( $ms > 0 ) {
			usleep( $ms * 1000 );
		}
	}

	/**
	 * Check the key: read one product, keep the result and the key's expiry date.
	 *
	 * @return array{ok:bool,checked:int,expires:string,message:string}
	 */
	public static function check(): array {
		$result = self::get( '/products/list?limit=1', 0 );
		$status = array(
			'ok'      => ! is_wp_error( $result ),
			'checked' => time(),
			'expires' => '',
			'message' => '',
		);

		if ( is_wp_error( $result ) ) {
			$status['message'] = $result->get_error_message();
		} else {
			$status['expires'] = sanitize_text_field( $result['expires'] );
		}

		update_option( self::STATUS_OPTION, $status, false );

		return $status;
	}

	/**
	 * Last key check.
	 *
	 * @return array{ok:bool,checked:int,expires:string,message:string}|array{}
	 */
	public static function status(): array {
		$status = get_option( self::STATUS_OPTION, array() );

		return is_array( $status ) ? $status : array();
	}

	/**
	 * Expiry date of the key from the last check, as d.m.Y ('' when unknown).
	 *
	 * @return string
	 */
	public static function expires_label(): string {
		$expires = (string) ( self::status()['expires'] ?? '' );
		$time    = '' !== $expires ? strtotime( $expires ) : false;

		return false !== $time ? wp_date( 'd.m.Y', $time ) : '';
	}

	/*
	 * ---------------------------------------------------------------------
	 * Admin: the «Prom API» screen.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The screen: Marketplaces → Prom.ua → «Prom API».
	 *
	 * @param array  $args     Extra query args.
	 * @param string $fragment Section anchor without #, e.g. prosale.
	 * @return string
	 */
	public static function panel_url( array $args = array(), string $fragment = '' ): string {
		$url = add_query_arg(
			array_merge(
				array(
					'page' => 'f2000cs-marketplaces',
					'tab'  => 'prom',
					'view' => self::VIEW,
				),
				$args
			),
			admin_url( 'admin.php' )
		);

		return '' !== $fragment ? $url . '#' . $fragment : $url;
	}

	/**
	 * One line for the Prom.ua card on the Marketplaces page.
	 *
	 * @return string Plain text.
	 */
	public static function summary(): string {
		if ( '' === self::token() ) {
			return __( 'Ключ не задано: «Категорії ProSale» і заповнення ID для «Купити на Prom» не працюють.', 'factorial2000-catalog-sync' );
		}

		$status = self::status();

		if ( empty( $status['checked'] ) ) {
			return __( 'Ключ задано, ще не перевірено.', 'factorial2000-catalog-sync' );
		}

		if ( empty( $status['ok'] ) ) {
			return __( 'Ключ задано, остання перевірка з помилкою.', 'factorial2000-catalog-sync' );
		}

		$expires = self::expires_label();

		return '' !== $expires
			/* translators: %s: date */
			? sprintf( __( 'Ключ працює, діє до %s.', 'factorial2000-catalog-sync' ), $expires )
			: __( 'Ключ працює.', 'factorial2000-catalog-sync' );
	}

	/**
	 * The screen, rendered inside the Marketplaces page.
	 *
	 * @return void
	 */
	public static function render_panel(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag after a redirect.
		$notice = isset( $_GET['f2000cs_notice'] ) ? sanitize_key( wp_unslash( $_GET['f2000cs_notice'] ) ) : '';
		$back   = add_query_arg(
			array(
				'page' => 'f2000cs-marketplaces',
				'tab'  => 'prom',
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="f2000cs-prom-api">
			<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'Prom.ua', 'factorial2000-catalog-sync' ); ?></a></p>
			<h2><?php esc_html_e( 'Prom API', 'factorial2000-catalog-sync' ); ?></h2>
			<?php self::render_notice( $notice ); ?>
			<p><?php esc_html_e( 'Ключ API кабінету Prom і все, що з ним працює. Плагін лише читає товари з Prom; вигрузку для Prom це не змінює.', 'factorial2000-catalog-sync' ); ?></p>

			<?php self::render_key_section(); ?>

			<?php if ( class_exists( Prom_Category_Sync::class ) ) : ?>
				<hr>
				<?php Prom_Category_Sync::render_section(); ?>
			<?php endif; ?>

			<?php if ( class_exists( Prom_Id_Fill::class ) ) : ?>
				<hr>
				<?php Prom_Id_Fill::render_section(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Notice after a redirect from one of the screen's forms.
	 *
	 * @param string $notice Notice flag.
	 * @return void
	 */
	private static function render_notice( string $notice ): void {
		$messages = array(
			'saved'         => array( 'success', __( 'Збережено.', 'factorial2000-catalog-sync' ) ),
			'key_ok'        => array( 'success', __( 'Ключ збережено й перевірено: Prom API відповідає.', 'factorial2000-catalog-sync' ) ),
			'key_bad'       => array( 'error', __( 'Prom API не прийняв запит з цим ключем — деталі в розділі «Ключ API».', 'factorial2000-catalog-sync' ) ),
			'continued'     => array( 'info', __( 'Синхронізацію категорій запущено; решта товарів оновиться у фоні протягом кількох хвилин.', 'factorial2000-catalog-sync' ) ),
			'ran'           => array( 'info', __( 'Синхронізацію категорій виконано, результат нижче.', 'factorial2000-catalog-sync' ) ),
			'ids_continued' => array( 'info', __( 'Заповнення ID запущено; решта товарів Prom прочитається у фоні протягом кількох хвилин.', 'factorial2000-catalog-sync' ) ),
			'ids_done'      => array( 'info', __( 'Заповнення ID виконано, результат нижче.', 'factorial2000-catalog-sync' ) ),
			'ids_locked'    => array( 'warning', __( 'Заповнення ID вже триває.', 'factorial2000-catalog-sync' ) ),
			'ids_error'     => array( 'error', __( 'Заповнення ID зупинилось з помилкою, деталі нижче.', 'factorial2000-catalog-sync' ) ),
			'buy_saved'     => array( 'success', __( 'Налаштування кнопки «Купити на Prom» збережено.', 'factorial2000-catalog-sync' ) ),
			'needs_key'     => array( 'error', __( 'Спершу задайте ключ API.', 'factorial2000-catalog-sync' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		echo '<div class="notice notice-' . esc_attr( $messages[ $notice ][0] ) . ' is-dismissible"><p>' . esc_html( $messages[ $notice ][1] ) . '</p></div>';
	}

	/**
	 * «Ключ API» section.
	 *
	 * @return void
	 */
	private static function render_key_section(): void {
		$status  = self::status();
		$expires = self::expires_label();
		?>
		<h3 id="key"><?php esc_html_e( 'Ключ API', 'factorial2000-catalog-sync' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="f2000cs_prom_api_save">
			<?php wp_nonce_field( 'f2000cs_prom_api_save', 'f2000cs_prom_api_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="f2000cs-prom-api-token"><?php esc_html_e( 'API-ключ Prom', 'factorial2000-catalog-sync' ); ?></label></th>
					<td>
						<?php if ( self::token_from_constant() ) : ?>
							<p><?php esc_html_e( 'Ключ задано в wp-config.php (F2000CS_PROM_API_TOKEN).', 'factorial2000-catalog-sync' ); ?></p>
						<?php else : ?>
							<input type="password" id="f2000cs-prom-api-token" name="f2000cs_prom_api_token" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== self::token() ? __( 'Ключ збережено — залиште порожнім, щоб не міняти', 'factorial2000-catalog-sync' ) : '' ); ?>">
							<?php if ( '' !== self::token() ) : ?>
								<label><input type="checkbox" name="f2000cs_prom_api_token_clear" value="1"> <?php esc_html_e( 'Видалити ключ', 'factorial2000-catalog-sync' ); ?></label>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Кабінет Prom → Налаштування → Керування API-токенами. Досить прав на читання товарів.', 'factorial2000-catalog-sync' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Стан', 'factorial2000-catalog-sync' ); ?></th>
					<td>
						<?php if ( '' === self::token() ) : ?>
							<?php esc_html_e( 'Ключ не задано.', 'factorial2000-catalog-sync' ); ?>
						<?php elseif ( empty( $status['checked'] ) ) : ?>
							<?php esc_html_e( 'Ще не перевірено.', 'factorial2000-catalog-sync' ); ?>
						<?php elseif ( ! empty( $status['ok'] ) ) : ?>
							<span class="f2000cs-mp-ok"><?php esc_html_e( 'Працює', 'factorial2000-catalog-sync' ); ?></span>
							<?php if ( '' !== $expires ) : ?>
								· <?php echo esc_html( sprintf( /* translators: %s: date */ __( 'діє до %s', 'factorial2000-catalog-sync' ), $expires ) ); ?>
							<?php endif; ?>
						<?php else : ?>
							<span class="f2000cs-mp-error"><?php echo esc_html( (string) ( $status['message'] ?? '' ) ); ?></span>
						<?php endif; ?>
						<?php if ( ! empty( $status['checked'] ) ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date and time */ __( 'Перевірено: %s', 'factorial2000-catalog-sync' ), wp_date( 'd.m.Y H:i', (int) $status['checked'] ) ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<p class="submit">
				<?php submit_button( __( 'Зберегти й перевірити', 'factorial2000-catalog-sync' ), 'primary', 'submit', false ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Save the key and check it.
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) );
		}

		check_admin_referer( 'f2000cs_prom_api_save', 'f2000cs_prom_api_nonce' );

		if ( ! self::token_from_constant() ) {
			if ( ! empty( $_POST['f2000cs_prom_api_token_clear'] ) ) {
				self::save_token( '' );
			} elseif ( isset( $_POST['f2000cs_prom_api_token'] ) ) {
				$token = sanitize_text_field( wp_unslash( $_POST['f2000cs_prom_api_token'] ) );
				if ( '' !== $token ) {
					self::save_token( $token );
				}
			}
		}

		$notice = 'saved';

		if ( '' !== self::token() ) {
			$notice = self::check()['ok'] ? 'key_ok' : 'key_bad';
		}

		if ( class_exists( Prom_Category_Sync::class ) ) {
			Prom_Category_Sync::sync_schedule();
		}

		wp_safe_redirect( self::panel_url( array( 'f2000cs_notice' => $notice ), 'key' ) );
		exit;
	}
}

Prom_Api::init();
