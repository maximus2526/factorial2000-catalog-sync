<?php
/**
 * Dynamic prices for Prom.ua feed based on each product's ProSale category.
 *
 * Applies a per-category margin (%), markup (%) or fixed amount (UAH) on top of
 * the WooCommerce site price during Prom XML feed generation, leaving WooCommerce
 * prices untouched. Works alongside «Оновлення XML» supplier price adjustments:
 * supplier rules form the site price, and ProSale rules adjust the Prom feed price
 * on top of it.
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Dynamic pricing by ProSale category.
 */
class Prom_Dynamic_Pricing {

	const OPTION = 'f2000cs_prom_dynamic_pricing';
	const VIEW   = 'pricing';

	/**
	 * Supported adjustment types.
	 */
	const TYPES = array( 'margin', 'markup', 'fixed' );

	/**
	 * Supported rounding modes.
	 */
	const ROUNDINGS = array( 'none', '1', '5', '10' );

	/**
	 * Loaded ProSale commissions: id => array{standard:float, econom:?float, more_sales:?float, turbo:?float}.
	 *
	 * @var array<string,array{standard:float,econom:?float,more_sales:?float,turbo:?float}>|null
	 */
	private static $commissions = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_post_f2000cs_prom_pricing_save', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Path of the bundled ProSale commissions file.
	 *
	 * @return string
	 */
	public static function commissions_file(): string {
		/**
		 * Filters the TSV file with ProSale commissions per Prom category id.
		 *
		 * @param string $file Absolute path.
		 */
		return (string) apply_filters( 'f2000cs_prom_commissions_file', __DIR__ . '/data/prom-prosale-commissions.tsv' );
	}

	/**
	 * All bundled ProSale commissions indexed by category id.
	 *
	 * @return array<string,array{standard:float,econom:?float,more_sales:?float,turbo:?float}>
	 */
	public static function all_commissions(): array {
		if ( null !== self::$commissions ) {
			return self::$commissions;
		}

		self::$commissions = array();
		$file              = self::commissions_file();

		if ( ! is_readable( $file ) ) {
			return self::$commissions;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file -- Bundled read-only data file.
		foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}

			$parts = explode( "\t", $line );
			$id    = trim( (string) ( $parts[0] ?? '' ) );
			$std   = trim( (string) ( $parts[1] ?? '' ) );

			if ( ! ctype_digit( $id ) || '' === $std || ! is_numeric( $std ) ) {
				continue;
			}

			$to_float = static function ( $raw ) {
				$raw = trim( (string) $raw );

				return ( '' !== $raw && is_numeric( $raw ) ) ? round( (float) $raw, 2 ) : null;
			};

			self::$commissions[ $id ] = array(
				'standard'   => round( (float) $std, 2 ),
				'econom'     => $to_float( $parts[2] ?? '' ),
				'more_sales' => $to_float( $parts[3] ?? '' ),
				'turbo'      => $to_float( $parts[4] ?? '' ),
			);
		}

		return self::$commissions;
	}

	/**
	 * Forget cached commission list (for tests or after filter changes).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$commissions = null;
	}

	/**
	 * Commission rates for a Prom category id, or null when unknown.
	 *
	 * @param string|int $category_id Prom category id.
	 * @return array{standard:float,econom:?float,more_sales:?float,turbo:?float}|null
	 */
	public static function commission_rates( $category_id ): ?array {
		$id = Prom_Categories::sanitize_id( $category_id );

		if ( '' === $id ) {
			return null;
		}

		$all = self::all_commissions();

		return $all[ $id ] ?? null;
	}

	/**
	 * Commission percentage for a Prom category id (standard ProSale rate by default).
	 *
	 * @param string|int $category_id Prom category id.
	 * @param string     $mode        Mode: standard, econom, more_sales, turbo.
	 * @return float|null
	 */
	public static function commission( $category_id, string $mode = 'standard' ): ?float {
		$rates = self::commission_rates( $category_id );

		if ( ! $rates ) {
			return null;
		}

		if ( isset( $rates[ $mode ] ) && null !== $rates[ $mode ] ) {
			return (float) $rates[ $mode ];
		}

		return (float) $rates['standard'];
	}

	/**
	 * Default settings (0% margin, no rounding, no per-category rules).
	 *
	 * @return array{rounding:string,default:array{type:string,value:float},rules:array<string,array{type:string,value:float,commission:?float}>}
	 */
	public static function defaults(): array {
		return array(
			'rounding' => 'none',
			'default'  => array(
				'type'  => 'margin',
				'value' => 0.0,
			),
			'rules'    => array(),
		);
	}

	/**
	 * Saved dynamic pricing settings merged with defaults.
	 *
	 * @return array{rounding:string,default:array{type:string,value:float},rules:array<string,array{type:string,value:float,commission:?float}>}
	 */
	public static function settings(): array {
		$raw = get_option( self::OPTION, array() );

		return self::sanitize( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Sanitize a raw settings array.
	 *
	 * @param array<string,mixed> $raw Raw input.
	 * @return array{rounding:string,default:array{type:string,value:float},rules:array<string,array{type:string,value:float,commission:?float}>}
	 */
	public static function sanitize( array $raw ): array {
		$defaults = self::defaults();

		$rounding = isset( $raw['rounding'] ) ? (string) $raw['rounding'] : $defaults['rounding'];
		if ( ! in_array( $rounding, self::ROUNDINGS, true ) ) {
			$rounding = $defaults['rounding'];
		}

		$raw_default = isset( $raw['default'] ) && is_array( $raw['default'] ) ? $raw['default'] : array();
		$def_type    = self::sanitize_type( $raw_default['type'] ?? 'margin' );
		$def_value   = self::sanitize_value( $raw_default['value'] ?? 0, $def_type );

		$rules = array();
		if ( isset( $raw['rules'] ) && is_array( $raw['rules'] ) ) {
			foreach ( $raw['rules'] as $cat_id => $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}

				$cid = Prom_Categories::sanitize_id( $cat_id );
				if ( '' === $cid ) {
					continue;
				}

				$type       = self::sanitize_type( $rule['type'] ?? 'margin' );
				$value      = self::sanitize_value( $rule['value'] ?? 0, $type );
				$commission = null;

				if ( isset( $rule['commission'] ) && '' !== trim( (string) $rule['commission'] ) && is_numeric( str_replace( ',', '.', (string) $rule['commission'] ) ) ) {
					$parsed = round( max( 0.0, min( 99.99, (float) str_replace( ',', '.', (string) $rule['commission'] ) ) ), 2 );
					$known  = self::commission( $cid );
					if ( null === $known || abs( $parsed - $known ) > 0.001 ) {
						$commission = $parsed;
					}
				}

				// Keep a row only when it sets a non-zero adjustment, a non-default type with value, or a custom commission.
				if ( $value > 0 || null !== $commission ) {
					$rules[ $cid ] = array(
						'type'       => $type,
						'value'      => $value,
						'commission' => $commission,
					);
				}
			}
		}

		return array(
			'rounding' => $rounding,
			'default'  => array(
				'type'  => $def_type,
				'value' => $def_value,
			),
			'rules'    => $rules,
		);
	}

	/**
	 * Persist settings (not autoloaded).
	 *
	 * @param array<string,mixed> $raw Raw input.
	 * @return array{rounding:string,default:array{type:string,value:float},rules:array<string,array{type:string,value:float,commission:?float}>}
	 */
	public static function save_settings( array $raw ): array {
		$clean = self::sanitize( $raw );
		update_option( self::OPTION, $clean, false );

		return $clean;
	}

	/**
	 * Sanitize adjustment type.
	 *
	 * @param mixed $type Raw type.
	 * @return string
	 */
	public static function sanitize_type( $type ): string {
		$type = (string) $type;

		return in_array( $type, self::TYPES, true ) ? $type : 'margin';
	}

	/**
	 * Sanitize numeric adjustment value.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $type  Sanitized type.
	 * @return float
	 */
	public static function sanitize_value( $value, string $type ): float {
		$raw = str_replace( ',', '.', trim( (string) $value ) );

		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return 0.0;
		}

		$num = max( 0.0, (float) $raw );

		if ( 'margin' === $type ) {
			$num = min( 99.99, $num );
		}

		return round( $num, 2 );
	}

	/**
	 * Resolve the active pricing rule for a ProSale category id.
	 *
	 * @param string                                                $category_id Prom category id (may be '').
	 * @param array{rounding:string,default:array,rules:array}|null $settings    Optional preloaded settings.
	 * @return array{type:string,value:float}
	 */
	public static function rule_for_category( string $category_id, ?array $settings = null ): array {
		$settings = null !== $settings ? $settings : self::settings();
		$cid      = Prom_Categories::sanitize_id( $category_id );

		if ( '' !== $cid && isset( $settings['rules'][ $cid ] ) ) {
			$rule = $settings['rules'][ $cid ];
			if ( (float) ( $rule['value'] ?? 0 ) > 0 ) {
				return array(
					'type'  => self::sanitize_type( $rule['type'] ?? 'margin' ),
					'value' => (float) $rule['value'],
				);
			}
		}

		$default = $settings['default'] ?? array();

		return array(
			'type'  => self::sanitize_type( $default['type'] ?? 'margin' ),
			'value' => (float) ( $default['value'] ?? 0.0 ),
		);
	}

	/**
	 * Round a price according to the selected rounding mode.
	 *
	 * @param float  $price    Price.
	 * @param string $rounding Rounding mode: none, 1, 5, 10.
	 * @return float
	 */
	public static function round_price( float $price, string $rounding ): float {
		if ( $price <= 0 ) {
			return 0.0;
		}

		switch ( $rounding ) {
			case '1':
				return (float) round( $price, 0 );
			case '5':
				return (float) ( round( $price / 5 ) * 5 );
			case '10':
				return (float) ( round( $price / 10 ) * 10 );
			case 'none':
			default:
				return round( $price, 2 );
		}
	}

	/**
	 * Apply dynamic pricing (and rounding) to a pair of (price, old_price).
	 *
	 * When the resolved rule has value <= 0, prices pass through untouched so existing
	 * feeds are never altered unless the user configures a non-zero rule.
	 *
	 * @param float|null                                            $price       Selling price on site.
	 * @param float|null                                            $old_price   Regular (old) price on site, or null.
	 * @param string                                                $category_id ProSale category id.
	 * @param array{rounding:string,default:array,rules:array}|null $settings    Optional preloaded settings.
	 * @return array{0:?float,1:?float}
	 */
	public static function apply_pair( $price, $old_price, string $category_id, ?array $settings = null ): array {
		if ( null === $price || (float) $price <= 0 ) {
			return array( $price, $old_price );
		}

		$settings = null !== $settings ? $settings : self::settings();
		$rule     = self::rule_for_category( $category_id, $settings );

		if ( $rule['value'] <= 0 ) {
			return array( $price, $old_price );
		}

		$adjust = array(
			'type'      => $rule['type'],
			'direction' => 'add',
			'value'     => $rule['value'],
		);

		$had_discount = null !== $old_price && (float) $old_price > (float) $price;
		$old_in       = null !== $old_price ? (float) $old_price : 0.0;

		list( $new_price, $new_old ) = f2000cs_adjust_price_pair( (float) $price, $old_in, $adjust );

		$rounding = (string) ( $settings['rounding'] ?? 'none' );
		$rounded  = self::round_price( (float) $new_price, $rounding );

		// Rounding must not eat the surcharge: 4 UAH + 15 % = 4.71 would become 0 «до 10».
		// A price that would fall below the site's stays exact.
		if ( $rounded < (float) $price ) {
			$rounding = 'none';
			$rounded  = self::round_price( (float) $new_price, $rounding );
		}

		$new_price = $rounded;

		if ( null === $old_price || $old_in <= 0 ) {
			return array( $new_price, $old_price );
		}

		$new_old = self::round_price( (float) $new_old, $rounding );

		// Keep a real sale visible if rounding collapsed old_price onto price.
		if ( $had_discount && $new_old <= $new_price ) {
			$step    = 'none' === $rounding ? 0.01 : (float) $rounding;
			$new_old = round( $new_price + $step, 2 );
		}

		return array( $new_price, $new_old );
	}

	/**
	 * Fill margin rules for all site ProSale categories from the bundled commission table.
	 *
	 * @param string|null $rounding Optional rounding mode to set (none|1|5|10), null keeps current.
	 * @param string      $mode     Commission mode: standard, econom, more_sales, turbo.
	 * @return array{updated:int,missing:array<int,string>,settings:array}
	 */
	public static function apply_category_commissions( ?string $rounding = null, string $mode = 'standard' ): array {
		$settings = self::settings();

		if ( null !== $rounding && in_array( $rounding, self::ROUNDINGS, true ) ) {
			$settings['rounding'] = $rounding;
		}

		$updated = 0;
		$missing = array();

		foreach ( self::site_categories() as $row ) {
			$cid        = $row['id'];
			$commission = $row['commission'];

			if ( null === $commission ) {
				$commission = self::commission( $cid, $mode );
			}

			if ( null === $commission || $commission <= 0 ) {
				$missing[] = $cid;
				continue;
			}

			$existing                  = $settings['rules'][ $cid ] ?? array();
			$settings['rules'][ $cid ] = array(
				'type'       => 'margin',
				'value'      => $commission,
				'commission' => $existing['commission'] ?? null,
			);
			++$updated;
		}

		$saved = self::save_settings( $settings );

		return array(
			'updated'  => $updated,
			'missing'  => $missing,
			'settings' => $saved,
		);
	}

	/**
	 * URL of the «Динамічні ціни (ProSale)» screen.
	 *
	 * @return string
	 */
	public static function panel_url(): string {
		return add_query_arg(
			array(
				'page' => 'f2000cs-marketplaces',
				'tab'  => 'prom',
				'view' => self::VIEW,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Short summary shown in the Prom.ua card on the Marketplaces screen.
	 *
	 * @return string
	 */
	public static function summary(): string {
		$settings = self::settings();
		$active   = 0;

		foreach ( $settings['rules'] as $rule ) {
			if ( (float) ( $rule['value'] ?? 0 ) > 0 ) {
				++$active;
			}
		}

		$def_val = (float) ( $settings['default']['value'] ?? 0 );

		if ( 0 === $active && $def_val <= 0 ) {
			return __( 'Вимкнено (0% маржі — ціни у вигрузці як на сайті).', 'factorial2000-catalog-sync' );
		}

		$parts = array();

		if ( $active > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of categories */
				__( 'Налаштовано для %d категорій ProSale', 'factorial2000-catalog-sync' ),
				$active
			);
		}

		if ( $def_val > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: type label, 2: value */
				__( 'за замовчуванням: %1$s %2$s', 'factorial2000-catalog-sync' ),
				self::type_label( $settings['default']['type'] ),
				self::format_number( $def_val )
			);
		}

		$rounding_labels = self::rounding_labels();
		if ( 'none' !== $settings['rounding'] && isset( $rounding_labels[ $settings['rounding'] ] ) ) {
			$parts[] = $rounding_labels[ $settings['rounding'] ];
		}

		return implode( ' · ', $parts ) . '.';
	}

	/**
	 * Labels for adjustment types.
	 *
	 * @return array<string,string>
	 */
	public static function type_labels(): array {
		return array(
			'margin' => __( 'Маржа (%)', 'factorial2000-catalog-sync' ),
			'markup' => __( 'Націнка (%)', 'factorial2000-catalog-sync' ),
			/* translators: %s: currency, e.g. грн or USD */
			'fixed'  => sprintf( __( 'Стала ціна (+ %s)', 'factorial2000-catalog-sync' ), self::currency_label() ),
		);
	}

	/**
	 * Label for one type.
	 *
	 * @param string $type Adjustment type.
	 * @return string
	 */
	public static function type_label( string $type ): string {
		$labels = self::type_labels();

		return $labels[ $type ] ?? $labels['margin'];
	}

	/**
	 * Labels for rounding options.
	 *
	 * @return array<string,string>
	 */
	public static function rounding_labels(): array {
		$labels = array(
			'none' => __( 'Без округлення (копійки)', 'factorial2000-catalog-sync' ),
		);

		foreach ( array( '1', '5', '10' ) as $step ) {
			/* translators: 1: step, 2: currency, e.g. грн or USD */
			$labels[ $step ] = sprintf( __( 'Округлювати до %1$s %2$s', 'factorial2000-catalog-sync' ), $step, self::currency_label() );
		}

		return $labels;
	}

	/**
	 * Currency of the prices in the Prom feed: fixed amounts and rounding are in it.
	 *
	 * @return string грн, or the currency code.
	 */
	public static function currency_label(): string {
		$settings = Marketplace_Registry::settings( 'prom' );
		$currency = strtoupper( Marketplace_Form::resolve( (string) ( $settings['currency'] ?? '{wc_currency}' ) ) );

		return in_array( $currency, array( '', 'UAH' ), true ) ? __( 'грн', 'factorial2000-catalog-sync' ) : $currency;
	}

	/**
	 * Format float cleanly for inputs and labels (no trailing zeros).
	 *
	 * @param float $value Numeric value.
	 * @return string
	 */
	public static function format_number( float $value ): string {
		$formatted = number_format( $value, 2, '.', '' );
		$formatted = rtrim( rtrim( $formatted, '0' ), '.' );

		return '' === $formatted ? '0' : $formatted;
	}

	/**
	 * ProSale categories currently present on published WooCommerce products (plus saved rules).
	 *
	 * @return array<int,array{id:string,name:string,count:int,commission:?float,rates:?array,type:string,value:float}>
	 */
	public static function site_categories(): array {
		global $wpdb;

		$settings = self::settings();
		$by_id    = array();

		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_results' ) && ! empty( $wpdb->posts ) && ! empty( $wpdb->postmeta ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin settings table built from live product meta.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m1.meta_value AS cat_id, MAX(m2.meta_value) AS cat_name, COUNT(DISTINCT p.ID) AS cnt
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} m1 ON m1.post_id = p.ID AND m1.meta_key = %s AND m1.meta_value != ''
					LEFT JOIN {$wpdb->postmeta} m2 ON m2.post_id = p.ID AND m2.meta_key = %s
					WHERE p.post_type = 'product' AND p.post_status = 'publish'
					GROUP BY m1.meta_value
					ORDER BY cnt DESC",
					Prom_Category_Sync::META_ID,
					Prom_Category_Sync::META_NAME
				)
			);

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$cid = Prom_Categories::sanitize_id( $row->cat_id ?? '' );
					if ( '' === $cid ) {
						continue;
					}

					$path = Prom_Categories::path( $cid );
					$name = '' !== $path ? $path : trim( (string) ( $row->cat_name ?? '' ) );

					$by_id[ $cid ] = array(
						'id'    => $cid,
						'name'  => '' !== $name ? $name : '#' . $cid,
						'count' => (int) ( $row->cnt ?? 0 ),
					);
				}
			}
		}

		// Include any category that already has a saved rule even if 0 products are published right now.
		foreach ( $settings['rules'] as $cid => $rule ) {
			$cid = Prom_Categories::sanitize_id( $cid );
			if ( '' === $cid || isset( $by_id[ $cid ] ) ) {
				continue;
			}

			$path          = Prom_Categories::path( $cid );
			$by_id[ $cid ] = array(
				'id'    => $cid,
				'name'  => '' !== $path ? $path : '#' . $cid,
				'count' => 0,
			);
		}

		$out = array();
		foreach ( $by_id as $cid => $info ) {
			$rule       = $settings['rules'][ $cid ] ?? array();
			$rates      = self::commission_rates( $cid );
			$commission = isset( $rule['commission'] ) && null !== $rule['commission']
				? (float) $rule['commission']
				: ( $rates ? (float) $rates['standard'] : null );

			$out[] = array(
				'id'         => $cid,
				'name'       => $info['name'],
				'count'      => $info['count'],
				'commission' => $commission,
				'rates'      => $rates,
				'type'       => self::sanitize_type( $rule['type'] ?? 'margin' ),
				'value'      => (float) ( $rule['value'] ?? 0.0 ),
			);
		}

		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['count'] !== $b['count'] ) {
					return $b['count'] - $a['count'];
				}

				return strcmp( $a['name'], $b['name'] );
			}
		);

		return $out;
	}

	/**
	 * Render the «Динамічні ціни (ProSale)» screen.
	 *
	 * @return void
	 */
	public static function render_panel(): void {
		$settings        = self::settings();
		$rows            = self::site_categories();
		$type_labels     = self::type_labels();
		$rounding_labels = self::rounding_labels();
		$back_url        = add_query_arg(
			array(
				'page' => 'f2000cs-marketplaces',
				'tab'  => 'prom',
			),
			admin_url( 'admin.php' )
		);
		?>
		<p class="f2000cs-mp-back">
			<a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Назад до вигрузки Prom.ua', 'factorial2000-catalog-sync' ); ?></a>
		</p>

		<div class="card f2000cs-mp-card">
			<h2><?php esc_html_e( 'Динамічні ціни на основі категорії ProSale', 'factorial2000-catalog-sync' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Ці правила змінюють лише ціну у вигрузці XML для Prom.ua — ціни на вашому сайті WooCommerce залишаються без змін.', 'factorial2000-catalog-sync' ); ?>
			</p>
			<p class="description">
				<strong><?php esc_html_e( 'Сумісність з «Оновленням XML»:', 'factorial2000-catalog-sync' ); ?></strong>
				<?php esc_html_e( 'коригування цін у «Оновленні XML» формує ціну сайту від ціни постачальника, а «Динамічні ціни Prom» застосовуються послідовно поверх уже готової ціни сайту (тобто націнка/маржа сайту і націнка/маржа Prom накладаються одна на одну).', 'factorial2000-catalog-sync' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Маржа (%) рахується за формулою ціна / (1 − % / 100) і точно компенсує комісію Prom з ціни продажу: наприклад, при ціні сайту 1 000 грн і маржі 15% у вигрузку піде 1 176,47 грн — після списання 15% комісії Prom вам залишиться рівно 1 000 грн. Націнка (%) рахується як ціна × (1 + % / 100), стала ціна — додає фіксовану суму у валюті вигрузки.', 'factorial2000-catalog-sync' ); ?>
			</p>
			<?php if ( __( 'грн', 'factorial2000-catalog-sync' ) !== self::currency_label() ) : ?>
				<p class="description">
					<strong><?php echo esc_html( sprintf( /* translators: %s: currency code */ __( 'Ціни у вигрузці — в %s: стала сума й округлення теж у цій валюті, не в гривнях.', 'factorial2000-catalog-sync' ), self::currency_label() ) ); ?></strong>
				</p>
			<?php endif; ?>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="f2000cs-prom-pricing-form">
			<input type="hidden" name="action" value="f2000cs_prom_pricing_save">
			<?php wp_nonce_field( 'f2000cs_prom_pricing_save', 'f2000cs_prom_pricing_nonce' ); ?>
			<?php // The script packs the table into this one field: PHP drops form fields past max_input_vars. ?>
			<input type="hidden" name="prom_pricing_rules" value="" data-f2000cs-pricing-rules>

			<div class="card f2000cs-mp-card">
				<h3><?php esc_html_e( 'Загальні налаштування', 'factorial2000-catalog-sync' ); ?></h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="f2000cs-prom-pricing-rounding"><?php esc_html_e( 'Округлення ціни у вигрузці', 'factorial2000-catalog-sync' ); ?></label></th>
						<td>
							<select id="f2000cs-prom-pricing-rounding" name="prom_pricing[rounding]">
								<?php foreach ( $rounding_labels as $r_key => $r_label ) : ?>
									<option value="<?php echo esc_attr( $r_key ); ?>" <?php selected( $settings['rounding'], $r_key ); ?>><?php echo esc_html( $r_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Застосовується лише коли для товару діє ненульове правило коригування.', 'factorial2000-catalog-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Правило за замовчуванням', 'factorial2000-catalog-sync' ); ?></th>
						<td>
							<select name="prom_pricing[default][type]" aria-label="<?php esc_attr_e( 'Тип коригування за замовчуванням', 'factorial2000-catalog-sync' ); ?>">
								<?php foreach ( $type_labels as $t_key => $t_label ) : ?>
									<option value="<?php echo esc_attr( $t_key ); ?>" <?php selected( $settings['default']['type'], $t_key ); ?>><?php echo esc_html( $t_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<input type="number" step="0.01" min="0" class="small-text" name="prom_pricing[default][value]" value="<?php echo esc_attr( self::format_number( (float) $settings['default']['value'] ) ); ?>">
							<p class="description"><?php esc_html_e( 'Діє для товарів без категорії ProSale або якщо в таблиці нижче стоїть 0. За замовчуванням — 0% маржі.', 'factorial2000-catalog-sync' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="card f2000cs-mp-card">
				<h3>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of categories */
							__( 'Категорії ProSale на сайті (%d)', 'factorial2000-catalog-sync' ),
							count( $rows )
						)
					);
					?>
				</h3>

				<?php if ( ! $rows ) : ?>
					<p class="description">
						<?php esc_html_e( 'На сайті ще не синхронізовано категорії ProSale. Підключіть ключ у «Prom API» і запустіть синхронізацію «Категорії ProSale», щоб побачити тут усі категорії ваших товарів.', 'factorial2000-catalog-sync' ); ?>
					</p>
				<?php else : ?>
					<div class="f2000cs-prom-pricing-toolbar">
						<input type="search" class="regular-text f2000cs-prom-pricing-search" placeholder="<?php esc_attr_e( 'Пошук категорії або ID…', 'factorial2000-catalog-sync' ); ?>">
						<button type="button" class="button f2000cs-prom-pricing-apply-all"><?php esc_html_e( 'Поставити % як у категорії для всіх', 'factorial2000-catalog-sync' ); ?></button>
						<button type="button" class="button f2000cs-prom-pricing-reset-all"><?php esc_html_e( 'Скинути всі до 0%', 'factorial2000-catalog-sync' ); ?></button>
						<button type="submit" class="button button-primary f2000cs-prom-pricing-save-top"><?php esc_html_e( 'Зберегти динамічні ціни', 'factorial2000-catalog-sync' ); ?></button>
					</div>

					<div class="f2000cs-mp-scroll f2000cs-prom-pricing-scroll">
						<table class="widefat striped f2000cs-prom-pricing-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Категорія на сайті (ProSale)', 'factorial2000-catalog-sync' ); ?></th>
									<th class="f2000cs-mp-col-count"><?php esc_html_e( 'Товарів', 'factorial2000-catalog-sync' ); ?></th>
									<th class="f2000cs-prom-pricing-col-comm"><?php esc_html_e( 'Комісія Prom (%)', 'factorial2000-catalog-sync' ); ?></th>
									<th class="f2000cs-prom-pricing-col-type"><?php esc_html_e( 'Тип підняття', 'factorial2000-catalog-sync' ); ?></th>
									<th class="f2000cs-prom-pricing-col-val"><?php esc_html_e( 'Значення', 'factorial2000-catalog-sync' ); ?></th>
									<th class="f2000cs-prom-pricing-col-act"><?php esc_html_e( 'Дія', 'factorial2000-catalog-sync' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $rows as $row ) : ?>
									<?php
									$cid         = $row['id'];
									$comm_str    = null !== $row['commission'] ? self::format_number( (float) $row['commission'] ) : '';
									$rates_title = '';
									if ( is_array( $row['rates'] ) ) {
										$rates_title = sprintf(
											/* translators: 1: econom %, 2: standard %, 3: more sales %, 4: turbo % */
											__( 'Економ: %1$s%% · Єдина: %2$s%% · Більше продажів: %3$s%% · Турбо: %4$s%%', 'factorial2000-catalog-sync' ),
											null !== $row['rates']['econom'] ? self::format_number( (float) $row['rates']['econom'] ) : '—',
											self::format_number( (float) $row['rates']['standard'] ),
											null !== $row['rates']['more_sales'] ? self::format_number( (float) $row['rates']['more_sales'] ) : '—',
											null !== $row['rates']['turbo'] ? self::format_number( (float) $row['rates']['turbo'] ) : '—'
										);
									}
									?>
									<tr data-search="<?php echo esc_attr( Marketplace_Text::lower( $row['name'] . ' ' . $cid ) ); ?>">
										<td>
											<strong><?php echo esc_html( $row['name'] ); ?></strong>
											<span class="description">(#<?php echo esc_html( $cid ); ?>)</span>
										</td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['count'] ) ); ?></td>
										<td>
											<input type="number" step="0.01" min="0" max="99.99" class="small-text f2000cs-prom-pricing-comm" name="prom_pricing[rules][<?php echo esc_attr( $cid ); ?>][commission]" value="<?php echo esc_attr( $comm_str ); ?>" placeholder="—" title="<?php echo esc_attr( $rates_title ); ?>">
											<span class="description">%</span>
										</td>
										<td>
											<select class="f2000cs-prom-pricing-type" name="prom_pricing[rules][<?php echo esc_attr( $cid ); ?>][type]">
												<?php foreach ( $type_labels as $t_key => $t_label ) : ?>
													<option value="<?php echo esc_attr( $t_key ); ?>" <?php selected( $row['type'], $t_key ); ?>><?php echo esc_html( $t_label ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td>
											<input type="number" step="0.01" min="0" class="small-text f2000cs-prom-pricing-val" name="prom_pricing[rules][<?php echo esc_attr( $cid ); ?>][value]" value="<?php echo esc_attr( self::format_number( (float) $row['value'] ) ); ?>">
										</td>
										<td>
											<button type="button" class="button button-small f2000cs-prom-pricing-apply-row" <?php disabled( '' === $comm_str ); ?>>
												<?php esc_html_e( 'Як у категорії', 'factorial2000-catalog-sync' ); ?>
											</button>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>

			<?php submit_button( __( 'Зберегти динамічні ціни', 'factorial2000-catalog-sync' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Rules of the submitted table over the saved ones.
	 *
	 * A category the request does not carry in full (a form cut off at max_input_vars, or
	 * one that appeared after the page was opened) keeps its saved rule. A row reset to 0
	 * is in the request, so it is still removed.
	 *
	 * @param mixed  $fields Rows posted as form fields.
	 * @param string $packed The same rows as JSON ('' without JavaScript).
	 * @return array<string,array>
	 */
	public static function posted_rules( $fields, string $packed ): array {
		$decoded = '' !== $packed ? json_decode( $packed, true ) : null;
		$posted  = array();

		foreach ( is_array( $decoded ) ? $decoded : (array) $fields as $cid => $rule ) {
			if ( is_array( $rule ) && isset( $rule['commission'], $rule['type'], $rule['value'] ) ) {
				$posted[ $cid ] = $rule;
			}
		}

		// Ids are numeric: «+» keeps them, array_merge() would renumber.
		return $posted + self::settings()['rules'];
	}

	/**
	 * Handle saving dynamic pricing settings.
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		if ( ! isset( $_POST['f2000cs_prom_pricing_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['f2000cs_prom_pricing_nonce'] ) ), 'f2000cs_prom_pricing_save' ) ) {
			wp_die( esc_html__( 'Помилка перевірки безпеки (nonce). Оновіть сторінку.', 'factorial2000-catalog-sync' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) );
		}

		if ( function_exists( 'f2000cs_is_pro' ) && ! f2000cs_is_pro() ) {
			wp_die( esc_html__( 'Динамічні ціни доступні лише у Pro версії.', 'factorial2000-catalog-sync' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized field by field inside save_settings().
		$raw = isset( $_POST['prom_pricing'] ) && is_array( $_POST['prom_pricing'] ) ? wp_unslash( $_POST['prom_pricing'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, sanitized field by field inside save_settings().
		$packed = isset( $_POST['prom_pricing_rules'] ) ? (string) wp_unslash( $_POST['prom_pricing_rules'] ) : '';

		$raw['rules'] = self::posted_rules( $raw['rules'] ?? array(), $packed );
		self::save_settings( $raw );

		add_settings_error( 'f2000cs_marketplace', 'prom_pricing_saved', __( 'Динамічні ціни Prom збережено. Перегенеруйте вигрузку, щоб застосувати нові ціни у файлі.', 'factorial2000-catalog-sync' ), 'updated' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect(
			add_query_arg(
				array(
					'settings-updated' => 'true',
				),
				self::panel_url()
			)
		);
		exit;
	}
}

Prom_Dynamic_Pricing::init();
