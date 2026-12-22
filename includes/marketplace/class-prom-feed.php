<?php
/**
 * Prom.ua YML feed.
 *
 * Port of wc_to_prom_yml.py: WooCommerce product rows → Prom YML offers,
 * including Prom's variation ("різновиди") rules (see Prom_Variations).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Prom.ua feed.
 */
class Prom_Feed extends Marketplace_Feed {

	/**
	 * Currencies Prom accepts in a feed (its import error list).
	 */
	const CURRENCIES = array( 'UAH', 'USD', 'EUR', 'CHF', 'RUB', 'GBP', 'JPY', 'PLZ', 'BYN', 'KZT', 'MDL' );

	/**
	 * Why rows of the unit being processed were left out.
	 *
	 * @var array<string,array{count:int,examples:array<int,string>}>
	 */
	private $reasons = array();

	/**
	 * Machine id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'prom';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Prom.ua';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'YML-вигрузка товарів WooCommerce для Prom.ua: основні товари, різновиди (розмір / колір), фото, характеристики, бренд, артикул. Посилання на готовий файл вказується в кабінеті Prom як джерело імпорту.', 'factorial2000-catalog-sync' );
	}

	/**
	 * Section titles of the settings form.
	 *
	 * @return array<string,string>
	 */
	public function groups(): array {
		return array(
			'basic'      => __( 'Магазин', 'factorial2000-catalog-sync' ),
			'products'   => __( 'Товари', 'factorial2000-catalog-sync' ),
			'brand'      => __( 'Виробник (бренд)', 'factorial2000-catalog-sync' ),
			'categories' => __( 'Категорії на Prom', 'factorial2000-catalog-sync' ),
			'advanced'   => __( 'Додатково', 'factorial2000-catalog-sync' ),
		);
	}

	/**
	 * Settings schema.
	 *
	 * Most fields are presets with a "custom" option, so the common choices are one
	 * click and anything unusual is still possible. Tokens like {site_name} follow
	 * the site settings instead of freezing today's value.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'shop_name'                    => array(
				'group'   => 'basic',
				'type'    => 'preset',
				'label'   => __( 'Назва магазину', 'factorial2000-catalog-sync' ),
				'default' => '{site_name}',
				'options' => array( '{site_name}' => __( 'Назва сайту (з налаштувань WordPress)', 'factorial2000-catalog-sync' ) ),
				'custom'  => array(
					'type'  => 'text',
					'label' => __( 'Своя назва…', 'factorial2000-catalog-sync' ),
				),
			),
			'company_name'                 => array(
				'group'   => 'basic',
				'type'    => 'preset',
				'label'   => __( 'Назва компанії', 'factorial2000-catalog-sync' ),
				'default' => '{site_name}',
				'options' => array( '{site_name}' => __( 'Назва сайту (з налаштувань WordPress)', 'factorial2000-catalog-sync' ) ),
				'custom'  => array(
					'type'  => 'text',
					'label' => __( 'Своя назва…', 'factorial2000-catalog-sync' ),
				),
			),
			'site_url'                     => array(
				'group'   => 'basic',
				'type'    => 'preset',
				'label'   => __( 'Адреса сайту', 'factorial2000-catalog-sync' ),
				'default' => '{site_url}',
				'options' => array( '{site_url}' => __( 'Адреса сайту (з налаштувань WordPress)', 'factorial2000-catalog-sync' ) ),
				'custom'  => array(
					'type'  => 'text',
					'label' => __( 'Інша адреса…', 'factorial2000-catalog-sync' ),
				),
			),
			'currency'                     => array(
				'group'   => 'basic',
				'type'    => 'preset',
				'label'   => __( 'Валюта цін', 'factorial2000-catalog-sync' ),
				'default' => '{wc_currency}',
				'options' => array(
					'{wc_currency}' => __( 'Валюта магазину WooCommerce', 'factorial2000-catalog-sync' ),
					'UAH'           => __( 'UAH — гривня', 'factorial2000-catalog-sync' ),
					'USD'           => __( 'USD — долар', 'factorial2000-catalog-sync' ),
					'EUR'           => __( 'EUR — євро', 'factorial2000-catalog-sync' ),
				),
				'custom'  => array(
					'type'  => 'text',
					'label' => __( 'Інша валюта…', 'factorial2000-catalog-sync' ),
				),
			),
			'max_pictures'                 => array(
				'group'       => 'products',
				'type'        => 'preset',
				'label'       => __( 'Фото на товар', 'factorial2000-catalog-sync' ),
				'description' => __( 'Prom приймає до 10 фото на товар.', 'factorial2000-catalog-sync' ),
				'default'     => '10',
				'options'     => array(
					'10' => __( 'До 10 (максимум Prom)', 'factorial2000-catalog-sync' ),
					'5'  => __( 'До 5', 'factorial2000-catalog-sync' ),
					'3'  => __( 'До 3', 'factorial2000-catalog-sync' ),
					'1'  => __( 'Лише головне фото', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'number',
					'label' => __( 'Інша кількість…', 'factorial2000-catalog-sync' ),
					'min'   => 1,
					'max'   => 10,
				),
			),
			'include_unpublished'          => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Неопубліковані товари', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Додавати у вигрузку й чернетки', 'factorial2000-catalog-sync' ),
				'description' => __( 'За замовчуванням у вигрузку потрапляють лише опубліковані товари.', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'regular_price_only'           => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Знижки', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Не передавати знижки — лише основну ціну', 'factorial2000-catalog-sync' ),
				'description' => __( 'Справжня знижка сайту (<oldprice>) на Prom не передається. Без фейкової знижки в <price> іде звичайна ціна товару, навіть якщо на сайті діє акція; з фейковою знижкою — поточна ціна сайту (з акцією).', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'fake_discount_percent'        => array(
				'group'       => 'products',
				'type'        => 'number',
				'label'       => __( 'Фейкова знижка для Prom, %', 'factorial2000-catalog-sync' ),
				'description' => __( 'Працює лише разом із «Не передавати знижки — лише основну ціну». У <price> іде поточна ціна товару на сайті (якщо діє акція — акційна), а <oldprice> підбирається так, щоб Prom показав саме цю знижку: ціна 1000 і 20% → <price>1000</price>, <oldprice>1250</oldprice> (−20 %). Справжня стара ціна сайту на Prom не передається. Prom покаже знижку лише для товарів у наявності.', 'factorial2000-catalog-sync' ),
				'min'         => 0,
				'max'         => 90,
				'default'     => '0',
				'show_if'     => array(
					'field' => 'regular_price_only',
					'value' => '1',
				),
			),
			'fake_discount_spread'         => array(
				'group'       => 'products',
				'type'        => 'text',
				'label'       => __( 'Розкид фейкової знижки, %', 'factorial2000-catalog-sync' ),
				'description' => __( 'Необов’язково. Перелічіть знижки через кому, наприклад 30, 40, 50 (можна писати -30%, -40%, -50%) — саме такі відсотки покаже Prom. Кожен товар стабільно отримає один із них, тому знижки виглядають різними, але не змінюються при кожній перегенерації. Для групи різновидів — один відсоток на всю групу. Якщо поле заповнене, воно замінює фіксований відсоток вище.', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'show_if'     => array(
					'field' => 'regular_price_only',
					'value' => '1',
				),
			),
			'ready_for_shipment'           => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Готово до відправки', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Позначати товари в наявності як «Готово до відправки»', 'factorial2000-catalog-sync' ),
				'description' => __( 'Додає в <offer> атрибут in_stock="true" товарам, які справді є в наявності. Prom показує їх як «Готово до відправки» й піднімає у видачі. Статус доступний лише продавцям із високими показниками обслуговування; товари під замовлення й без залишку його не отримують.', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'description_fallback_snippet' => array(
				'group'       => 'products',
				'type'        => 'preset',
				'label'       => __( 'Якщо в товара немає опису', 'factorial2000-catalog-sync' ),
				'description' => __( 'Prom вимагає опис. Фраза додається після назви товару.', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'options'     => array(
					''                => __( 'Лише назва товару', 'factorial2000-catalog-sync' ),
					'Деталі товару вказані в параметрах нижче.' => __( '«Деталі товару вказані в параметрах нижче.»', 'factorial2000-catalog-sync' ),
					'Опис незабаром.' => __( '«Опис незабаром.»', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Свій текст…', 'factorial2000-catalog-sync' ),
				),
			),
			'description_cleanup'          => self::description_cleanup_field( 'products' ),
			'default_vendor'               => array(
				'group'       => 'brand',
				'type'        => 'preset',
				'label'       => __( 'Виробник, якщо бренд не вказано', 'factorial2000-catalog-sync' ),
				'description' => __( 'Підставляється товарам без бренду. Назва має збігатися з довідником Prom.', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'options'     => array(
					''                   => __( 'Не вказувати', 'factorial2000-catalog-sync' ),
					'Власне виробництво' => __( 'Власне виробництво', 'factorial2000-catalog-sync' ),
					'Без бренду'         => __( 'Без бренду', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Інший виробник…', 'factorial2000-catalog-sync' ),
				),
			),
			'vendors_fallback_to_default'  => array(
				'group'       => 'brand',
				'type'        => 'checkbox',
				'label'       => __( 'Завжди цей виробник', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Підставляти його навіть тоді, коли бренд товара відомий', 'factorial2000-catalog-sync' ),
				'description' => __( 'Зазвичай не потрібно: тоді всі бренди замінюються одним значенням.', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'vendor_aliases'               => array(
				'group'        => 'brand',
				'type'         => 'pairs',
				'label'        => __( 'Назви брендів у Prom', 'factorial2000-catalog-sync' ),
				'description'  => __( 'Потрібно лише якщо ви хочете, щоб бренди в Prom відрізнялись від тих, що на сайті (наприклад «Adidas Originals» → «Adidas»). Інакше залиште порожнім: бренд піде в Prom так, як він названий на сайті.', 'factorial2000-catalog-sync' ),
				'left_label'   => __( 'Бренд на сайті', 'factorial2000-catalog-sync' ),
				'right_label'  => __( 'Бренд у Prom', 'factorial2000-catalog-sync' ),
				'left_suggest' => 'brands',
				'default'      => '',
			),
			'preferred_brands'             => self::preferred_brands_field( 'brand' ),
			'default_portal_category_id'   => array(
				'group'       => 'categories',
				'type'        => 'prom_category',
				'label'       => __( 'Категорія Prom за замовчуванням', 'factorial2000-catalog-sync' ),
				'description' => __( 'Категорія маркетплейсу Prom (portal_category_id) для всіх товарів, у яких немає свого правила нижче чи поля «Категорія Prom» у картці товару. Почніть вводити назву — номер підставиться сам. Можна залишити порожнім.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'portal_category_rules'        => array(
				'group'       => 'categories',
				'type'        => 'category_map',
				'label'       => __( 'Категорії магазину → категорії Prom', 'factorial2000-catalog-sync' ),
				'description' => __( 'Навпроти категорії магазину натисніть на поле, почніть вводити назву категорії Prom (або початок її номера) і виберіть її зі списку — номер підставиться сам. Правило для батьківської категорії діє й на вкладені, якщо в них немає власного. Поле «Категорія Prom» у картці товару важливіше за ці правила.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'prom_attribute_map'           => array(
				'group'       => 'categories',
				'type'        => 'prom_attribute_map',
				'label'       => __( 'Рекомендовані характеристики', 'factorial2000-catalog-sync' ),
				'description' => __( 'Підберіть, які атрибути сайту передавати замість рекомендованих характеристик Prom. У фід піде назва Prom, значення — з атрибута товару.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'mpn_meta_key'                 => array(
				'group'       => 'advanced',
				'type'        => 'preset',
				'label'       => __( 'Код постачальника (MPN)', 'factorial2000-catalog-sync' ),
				'description' => __( 'Звідки брати значення для <mpn> у Prom.', 'factorial2000-catalog-sync' ),
				'default'     => 'f2000cs-updater-vendor',
				'options'     => array(
					'f2000cs-updater-vendor'  => __( 'Код постачальника з синхронізації Factorial2000', 'factorial2000-catalog-sync' ),
					'prom-xml-updater-vendor' => __( 'Код із плагіна prom-xml-updater', 'factorial2000-catalog-sync' ),
					''                        => __( 'Не передавати', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Інше мета-поле…', 'factorial2000-catalog-sync' ),
				),
			),
		);
	}

	// ------------------------------------------------------------------
	// Document
	// ------------------------------------------------------------------

	/**
	 * XML head (declaration → currencies).
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return string
	 */
	public function head( array $settings ): string {
		$s = $this->with_defaults( $settings );

		foreach ( array( 'shop_name', 'company_name', 'site_url', 'currency' ) as $key ) {
			$s[ $key ] = Marketplace_Form::resolve( $s[ $key ] );
		}

		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<!DOCTYPE yml_catalog SYSTEM "shops.dtd">' . "\n"
			. "<yml_catalog>\n"
			. "  <shop>\n"
			. '    <name>' . Marketplace_Text::xml_text( $s['shop_name'] ) . "</name>\n"
			. '    <company>' . Marketplace_Text::xml_text( $s['company_name'] ) . "</company>\n"
			. '    <url>' . Marketplace_Text::xml_text( $s['site_url'] ) . "</url>\n"
			. "    <currencies>\n"
			. '      <currency id="' . Marketplace_Text::xml_attr( $s['currency'] ) . '" rate="1" />' . "\n"
			. "    </currencies>\n";
	}

	/**
	 * XML tail.
	 *
	 * @return string
	 */
	public function tail(): string {
		return "    </offers>\n  </shop>\n</yml_catalog>\n";
	}

	// ------------------------------------------------------------------
	// Row helpers (ported)
	// ------------------------------------------------------------------

	/**
	 * Price and regular price of a row.
	 *
	 * @param array<string,string> $row Row.
	 * @return array{0:?float,1:?float}
	 */
	public static function pick_price( array $row ): array {
		$sale    = Marketplace_Text::parse_float( $row['Sale price'] ?? '' );
		$regular = Marketplace_Text::parse_float( $row['Regular price'] ?? '' );

		if ( null !== $sale && $sale > 0 ) {
			return array( $sale, $regular );
		}

		if ( null !== $regular && $regular > 0 ) {
			return array( $regular, $regular );
		}

		return array( null, $regular );
	}

	/**
	 * Whether a row is really in stock (backorders do not count).
	 *
	 * @param array<string,string> $row Row.
	 * @return bool
	 */
	public static function row_in_stock( array $row ): bool {
		// WooCommerce: is_in_stock() is also true on backorder, its stock status is not.
		$status = Marketplace_Text::clean( $row['Stock status'] ?? '' );

		if ( '' !== $status ) {
			return 'instock' === $status;
		}

		$in_stock = Marketplace_Text::parse_bool( $row['In stock?'] ?? '' );
		$count    = Marketplace_Text::parse_float( $row['Stock'] ?? '' );
		$count    = null === $count ? 0.0 : $count;

		return $in_stock || $count > 0;
	}

	/**
	 * Whether a row is purchasable (stock, quantity or backorders).
	 *
	 * @param array<string,string> $row Row.
	 * @return bool
	 */
	public static function row_available( array $row ): bool {
		if ( self::row_in_stock( $row ) ) {
			return true;
		}

		$bo = Marketplace_Text::lower( Marketplace_Text::clean( $row['Backorders allowed?'] ?? '' ) );

		return in_array( $bo, array( '1', 'true', 'yes', 'notify' ), true );
	}

	/**
	 * Add a fake old price when the feed sends no real discounts.
	 *
	 * The current price stays the selling price. The old price is chosen so that Prom
	 * shows exactly the configured discount: 1000 at 20 % → old price 1250 (−20 %).
	 *
	 * @param float|null          $price     Selling price.
	 * @param float|null          $old_price Real old price, if any.
	 * @param array<string,mixed> $settings  Feed settings.
	 * @param string              $seed      Stable seed for the spread (product or group id).
	 * @return array{0:?float,1:?float}
	 */
	public static function with_fake_discount( $price, $old_price, array $settings, string $seed = '' ): array {
		if ( null === $price || '1' !== (string) ( $settings['regular_price_only'] ?? '0' ) ) {
			return array( $price, $old_price );
		}

		$percent = self::fake_discount_percent( $settings, $seed );

		if ( $percent <= 0 ) {
			return array( $price, $old_price );
		}

		$price    = (float) number_format( (float) $price, 2, '.', '' );
		$inflated = (float) number_format( $price / ( 1 - $percent / 100 ), 2, '.', '' );

		return array( $price, $inflated > $price ? $inflated : $price );
	}

	/**
	 * Whether the feed adds a fake discount (regular-price-only mode with a percentage or a spread).
	 *
	 * @param array<string,mixed> $settings Feed settings.
	 * @return bool
	 */
	public static function fake_discount_enabled( array $settings ): bool {
		if ( '1' !== (string) ( $settings['regular_price_only'] ?? '0' ) ) {
			return false;
		}

		if ( self::parse_fake_discount_spread( (string) ( $settings['fake_discount_spread'] ?? '' ) ) ) {
			return true;
		}

		return self::fake_discount_percent( $settings ) > 0;
	}

	/**
	 * Percentage used for this offer: the spread wins over the fixed value.
	 *
	 * The spread is picked by a hash of the seed, so a product keeps its
	 * percentage between builds instead of changing on every regeneration.
	 *
	 * @param array<string,mixed> $settings Feed settings.
	 * @param string              $seed     Stable seed.
	 * @return float
	 */
	public static function fake_discount_percent( array $settings, string $seed = '' ): float {
		$spread = self::parse_fake_discount_spread( (string) ( $settings['fake_discount_spread'] ?? '' ) );

		if ( $spread ) {
			$index = (int) hexdec( substr( md5( '' !== $seed ? $seed : '0' ), 0, 6 ) ) % count( $spread );

			return (float) $spread[ $index ];
		}

		return max( 0, min( 90, (float) ( $settings['fake_discount_percent'] ?? 0 ) ) );
	}

	/**
	 * Parse "30, 40, 50" into valid percentages (1–90), sorted and unique.
	 *
	 * @param string $value Stored text.
	 * @return array<int,float>
	 */
	private static function parse_fake_discount_spread( string $value ): array {
		$out = array();

		foreach ( (array) preg_split( '/[\s,;]+/', $value ) as $part ) {
			$part = str_replace( '%', '', (string) $part );

			if ( ! is_numeric( $part ) ) {
				continue;
			}

			$num = abs( (float) $part );

			if ( $num <= 0 ) {
				continue;
			}

			$out[] = min( 90, $num );
		}

		$out = array_values( array_unique( $out ) );
		sort( $out );

		return $out;
	}

	/**
	 * Cheapest price among children.
	 *
	 * @param array<int, array<string,string>> $children Rows.
	 * @return array{0:?float,1:?float}
	 */
	public static function min_price_from_children( array $children ): array {
		$best_price   = null;
		$best_regular = null;

		foreach ( $children as $row ) {
			list( $price, $regular ) = self::pick_price( $row );

			if ( null === $price ) {
				continue;
			}

			if ( null === $best_price || $price < $best_price ) {
				$best_price   = $price;
				$best_regular = $regular;
			}
		}

		return array( $best_price, $best_regular );
	}

	/**
	 * Any child purchasable?
	 *
	 * @param array<int, array<string,string>> $children Rows.
	 * @return bool
	 */
	public static function any_child_available( array $children ): bool {
		foreach ( $children as $row ) {
			if ( self::row_available( $row ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Any child really in stock?
	 *
	 * @param array<int, array<string,string>> $children Rows.
	 * @return bool
	 */
	public static function any_child_in_stock( array $children ): bool {
		foreach ( $children as $row ) {
			if ( self::row_in_stock( $row ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drop raw line breaks from HTML: Prom would show them as literal \n.
	 *
	 * @param string $raw HTML.
	 * @return string
	 */
	public static function normalize_description_html( $raw ): string {
		$raw = (string) $raw;

		if ( '' === $raw ) {
			return $raw;
		}

		// Block editor comments and registered shortcodes mean nothing to the marketplace
		// (other bracketed text such as "[XL]" is product text and stays).
		$raw = strip_shortcodes( Marketplace_Text::replace( '/<!--.*?-->/su', '', $raw ) );

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filter raw description HTML before links are unwrapped and whitespace is normalized.
			 *
			 * Runs after the «Прибрати з описів» setting of the feed (see pick_descriptions()).
			 *
			 * @param string $raw Description HTML.
			 */
			$raw = (string) apply_filters( 'f2000cs_prom_description_html', $raw );
		}

		// Prom.ua rules forbid external store links in descriptions, and relative
		// hrefs become broken 404s on the marketplace: unwrap <a> tags keeping anchor text.
		$raw = Marketplace_Text::replace( '/<a\b[^>]*>(.*?)<\/a>/isu', '$1', $raw );
		$raw = Marketplace_Text::replace( '/<\/?a\b[^>]*>/iu', '', $raw );

		// A classic description is plain text with line breaks: keep them as paragraphs.
		if ( ! preg_match( '/<(?:p|br|div|ul|ol|li|h[1-6]|table)\b/i', $raw ) ) {
			$raw = wpautop( $raw );
		}

		$text = str_replace( array( "\r\n", "\r", "\n" ), ' ', $raw );
		$text = str_replace( array( '\\n', '\\r' ), ' ', $text );
		$text = Marketplace_Text::replace( '/>\s+</u', '><', $text );
		$text = Marketplace_Text::replace( '/\s+/u', ' ', $text );

		return Marketplace_Text::clean( $text );
	}

	/**
	 * Whether an HTML fragment contains visible text.
	 *
	 * @param string $fragment HTML.
	 * @return bool
	 */
	public static function html_text_meaningful( $fragment ): bool {
		if ( '' === Marketplace_Text::clean( $fragment ) ) {
			return false;
		}

		$text = (string) preg_replace( '/\s+/u', ' ', Marketplace_Text::strip_tags_to_space( $fragment ) );

		return '' !== Marketplace_Text::clean( $text );
	}

	/**
	 * Description: own, own short, parent's, parent's short, else a fallback line.
	 *
	 * @param array<string,string>      $row          Row.
	 * @param array<string,string>|null $parent_data       Parent row.
	 * @param string                    $product_name Product name.
	 * @param array<string,mixed>       $settings     Settings.
	 * @return string
	 */
	public static function pick_description_html( array $row, $parent_data, $product_name, array $settings ): string {
		$rules = Marketplace_Description_Cleanup::parse_rules( (string) ( $settings['description_cleanup'] ?? '' ) );

		foreach ( self::raw_descriptions( $row, $parent_data ) as $raw ) {
			$raw = Marketplace_Description_Cleanup::apply( $raw, $rules );

			if ( ! $rules || self::html_text_meaningful( $raw ) ) {
				return self::description_or_fallback( $raw, (string) $product_name, $settings );
			}
		}

		return self::fallback_description_html( $product_name, $settings );
	}

	/**
	 * First description with visible text: own, own short, parent's, parent's short.
	 *
	 * Returned as stored (may be a translator-tagged string); '' when there is none.
	 *
	 * @param array<string,string>      $row         Row.
	 * @param array<string,string>|null $parent_data Parent row.
	 * @return string
	 */
	public static function pick_raw_description( array $row, $parent_data ): string {
		foreach ( self::raw_descriptions( $row, $parent_data ) as $raw ) {
			return $raw;
		}

		return '';
	}

	/**
	 * Description of each language, as stored but without what the «description_cleanup»
	 * setting cuts out.
	 *
	 * The rules run on one language at a time and before anything touches the markup: they
	 * need the classes and links that the feeds drop later. When nothing is left of a
	 * description, the language takes the next one: own short, parent's, parent's short.
	 *
	 * @param array<string,string>      $row         Row.
	 * @param array<string,string>|null $parent_data Parent row.
	 * @param array<string,mixed>       $settings    Feed settings.
	 * @return array{0:string,1:string} Main and Ukrainian variants; '' when there is none.
	 */
	public static function pick_descriptions( array $row, $parent_data, array $settings ): array {
		$rules = Marketplace_Description_Cleanup::parse_rules( (string) ( $settings['description_cleanup'] ?? '' ) );

		if ( ! $rules ) {
			return self::split_languages( self::pick_raw_description( $row, $parent_data ) );
		}

		$out = array( '', '' );

		foreach ( self::raw_descriptions( $row, $parent_data ) as $raw ) {
			foreach ( self::split_languages( $raw ) as $i => $text ) {
				if ( '' !== $out[ $i ] ) {
					continue;
				}

				$text = Marketplace_Description_Cleanup::apply( $text, $rules );

				if ( self::html_text_meaningful( $text ) ) {
					$out[ $i ] = $text;
				}
			}

			if ( '' !== $out[0] && '' !== $out[1] ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Descriptions with visible text, in the order they are used.
	 *
	 * @param array<string,string>      $row         Row.
	 * @param array<string,string>|null $parent_data Parent row.
	 * @return \Generator<int,string>
	 */
	private static function raw_descriptions( array $row, $parent_data ): \Generator {
		$chain = array(
			array( 'Description', $row ),
			array( 'Short description', $row ),
		);

		if ( $parent_data ) {
			$chain[] = array( 'Description', $parent_data );
			$chain[] = array( 'Short description', $parent_data );
		}

		foreach ( $chain as $item ) {
			$raw = Marketplace_Text::clean( $item[1][ $item[0] ] ?? '' );

			if ( self::html_text_meaningful( $raw ) ) {
				yield $raw;
			}
		}
	}

	/**
	 * Normalized description, or the fallback line when nothing to show is left of it
	 * (the settings, a filter or shortcodes may take all the text away).
	 *
	 * @param string              $raw          Description of one language.
	 * @param string              $product_name Product name.
	 * @param array<string,mixed> $settings     Settings.
	 * @return string
	 */
	private static function description_or_fallback( string $raw, string $product_name, array $settings ): string {
		$html = self::normalize_description_html( $raw );

		if ( self::html_text_meaningful( $html ) || false !== stripos( $html, '<img' ) ) {
			return $html;
		}

		return self::fallback_description_html( $product_name, $settings );
	}

	/**
	 * Fallback description line: the product name plus the settings snippet.
	 *
	 * @param string              $product_name Product name.
	 * @param array<string,mixed> $settings     Settings.
	 * @return string
	 */
	public static function fallback_description_html( string $product_name, array $settings ): string {
		$extra = (string) ( $settings['description_fallback_snippet'] ?? '' );
		$inner = '' !== $extra
			? Marketplace_Text::html_escape( $product_name ) . '. ' . Marketplace_Text::html_escape( $extra )
			: Marketplace_Text::html_escape( $product_name );

		return '<p>' . $inner . '</p>';
	}

	/**
	 * Split a possibly multilingual field into the Prom main and `_ua` variants.
	 *
	 * With the Factorial2000 Translator active and both Russian and Ukrainian
	 * enabled, the main Prom fields carry the Russian text and the `_ua` fields
	 * the Ukrainian one; a missing Russian translation falls back to the main
	 * language (as the translator reads it). Without the translator, or without
	 * both languages, the value is used as it is for both fields.
	 *
	 * @param string $text Field value (may be a translator-tagged string).
	 * @return array{0:string,1:string} Main and Ukrainian variants.
	 */
	public static function split_languages( $text ): array {
		$text = (string) $text;

		if ( ! class_exists( '\F2000TR\Strings' ) || ! class_exists( '\F2000TR\Languages' ) ) {
			return array( $text, $text );
		}

		$languages = \F2000TR\Languages::get_languages();

		if ( ! is_array( $languages ) || ! isset( $languages['ru'], $languages['uk'] ) ) {
			return array( $text, $text );
		}

		return array(
			self::translate_language( $text, 'ru' ),
			self::translate_language( $text, 'uk' ),
		);
	}

	/**
	 * One language of a possibly tagged field.
	 *
	 * The translator's group-wise reader is preferred: it keeps text outside
	 * the language tags, e.g. variation name suffixes like " - S".
	 * Strings::translate() is the fallback for translator builds without it.
	 *
	 * @param string $text Field value.
	 * @param string $lang Language code.
	 * @return string
	 */
	private static function translate_language( string $text, string $lang ): string {
		if ( class_exists( '\F2000TR\WooCommerce' ) && method_exists( '\F2000TR\WooCommerce', 'translate_display' ) ) {
			return (string) \F2000TR\WooCommerce::translate_display( $text, $lang );
		}

		return (string) \F2000TR\Strings::translate( $text, $lang );
	}

	/**
	 * Brand of a row (own, parent's, then "Виробник"/"Бренд" attributes).
	 *
	 * @param array<string,string>      $row    Row.
	 * @param array<string,string>|null $parent_data Parent row.
	 * @return string
	 */
	public static function extract_vendor( array $row, $parent_data = null ): string {
		$vendor = Marketplace_Text::clean( $row['Brands'] ?? '' );

		if ( '' !== $vendor ) {
			return $vendor;
		}

		if ( $parent_data ) {
			$parent_vendor = Marketplace_Text::clean( $parent_data['Brands'] ?? '' );

			if ( '' !== $parent_vendor ) {
				return $parent_vendor;
			}
		}

		foreach ( array_filter( array( $row, $parent_data ) ) as $source ) {
			for ( $idx = 1; $idx <= 13; $idx++ ) {
				$name  = Marketplace_Text::clean( $source[ "Attribute {$idx} name" ] ?? '' );
				$value = Marketplace_Text::clean( $source[ "Attribute {$idx} value(s)" ] ?? '' );

				if ( in_array( Marketplace_Text::lower( $name ), array( 'виробник', 'бренд' ), true ) && '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	/**
	 * Reduce a possibly multi-brand vendor to a single registered brand.
	 *
	 * Prom rejects unknown combined values like "Brand A, Brand B", so a
	 * product needs one brand: placeholders ("Без бренду") are dropped, then
	 * any preferred brands (the `f2000cs_prom_preferred_vendors` filter, then the
	 * setting) take priority, otherwise the first remaining brand is returned.
	 *
	 * @param string $vendor    Raw vendor string.
	 * @param string $preferred Preferred brands of the feed settings, comma-separated.
	 * @return string
	 */
	public static function single_vendor( $vendor, string $preferred = '' ): string {
		// The Ukrainian name of a multilingual brand, before the list is split.
		$parts = self::split_brands( self::split_languages( $vendor )[1] );

		if ( count( $parts ) <= 1 ) {
			return $parts[0] ?? '';
		}

		$filtered = function_exists( 'apply_filters' )
			? array_values( (array) apply_filters( 'f2000cs_prom_preferred_vendors', array() ) )
			: array();

		return self::pick_brand( $parts, array_merge( $filtered, self::split_brands( $preferred ) ) );
	}

	/**
	 * Brand as it must appear in Prom (aliases, default).
	 *
	 * @param string              $extracted Brand from the product.
	 * @param array<string,mixed> $settings  Settings.
	 * @return string
	 */
	public static function apply_vendor_for_prom( $extracted, array $settings ): string {
		$v       = self::single_vendor( $extracted, (string) ( $settings['preferred_brands'] ?? '' ) );
		$aliases = self::parse_pairs( (string) ( $settings['vendor_aliases'] ?? '' ) );
		$default = Marketplace_Text::clean( $settings['default_vendor'] ?? '' );

		if ( '' !== $v ) {
			if ( isset( $aliases[ $v ] ) ) {
				return Marketplace_Text::clean( $aliases[ $v ] );
			}

			$lv = Marketplace_Text::lower( $v );

			foreach ( $aliases as $src => $tgt ) {
				if ( Marketplace_Text::lower( Marketplace_Text::clean( (string) $src ) ) === $lv ) {
					return Marketplace_Text::clean( $tgt );
				}
			}

			if ( '1' === (string) ( $settings['vendors_fallback_to_default'] ?? '0' ) && '' !== $default ) {
				return $default;
			}

			return $v;
		}

		return $default;
	}

	/**
	 * Supplier code (MPN) of a row or its parent.
	 *
	 * @param array<string,string>      $row    Row.
	 * @param array<string,string>|null $parent_data Parent row.
	 * @return string
	 */
	public static function extract_mpn( array $row, $parent_data = null ): string {
		foreach ( array( 'Meta: mpn', 'Meta: prom-xml-updater-vendor', 'meta:prom-xml-updater-vendor', 'prom-xml-updater-vendor' ) as $key ) {
			$val = Marketplace_Text::clean( $row[ $key ] ?? '' );

			if ( '' !== $val ) {
				return $val;
			}
		}

		if ( null !== $parent_data ) {
			return self::extract_mpn( $parent_data, null );
		}

		return '';
	}

	/**
	 * Portal category id from rules (prefix of the category path, whole segments), else the default.
	 *
	 * The rule "одяг" matches "Одяг" and "Одяг > Куртки" but not "Дитячий одяг".
	 *
	 * @param array<int, array<int, string>> $paths    Category paths.
	 * @param array<string,mixed>            $settings Settings.
	 * @return string
	 */
	public static function portal_category_for_paths( array $paths, array $settings ): string {
		$normalized = array();

		foreach ( $paths as $path ) {
			$segments = array();

			foreach ( $path as $seg ) {
				$seg = Marketplace_Text::clean( $seg );

				if ( '' !== $seg ) {
					$segments[] = Marketplace_Text::lower( $seg );
				}
			}

			$normalized[] = implode( '>', $segments );
		}

		foreach ( self::parse_pairs( (string) ( $settings['portal_category_rules'] ?? '' ) ) as $sub => $cid ) {
			$sub = Marketplace_Form::normalize_path( (string) $sub );
			$cid = Marketplace_Text::clean( $cid );

			if ( '' === $sub || '' === $cid ) {
				continue;
			}

			foreach ( $normalized as $path ) {
				if ( $path === $sub || 0 === strpos( $path, $sub . '>' ) ) {
					return $cid;
				}
			}
		}

		return Marketplace_Text::clean( $settings['default_portal_category_id'] ?? '' );
	}

	/**
	 * Portal category of an offer: the product's own «Категорія Prom» field (a variation
	 * takes its parent's), else the category rules and the default.
	 *
	 * Prom gives the offer-level <portal_category_id> priority over the group's portal_id,
	 * so a product-level choice always wins.
	 *
	 * @param array<string,string>           $row        Row.
	 * @param array<string,string>|null      $parent_row Parent row.
	 * @param array<int, array<int, string>> $paths      Category paths of the offer.
	 * @param array<string,mixed>            $settings   Settings.
	 * @return string
	 */
	public static function portal_category_for_row( array $row, $parent_row, array $paths, array $settings ): string {
		foreach ( array( $row, $parent_row ) as $source ) {
			$own = is_array( $source ) ? Prom_Categories::sanitize_id( $source[ Marketplace_WC_Source::PROM_CATEGORY_COLUMN ] ?? '' ) : '';

			if ( '' !== $own ) {
				return $own;
			}
		}

		return Prom_Categories::sanitize_id( self::portal_category_for_paths( $paths, $settings ) );
	}

	/**
	 * ProSale category id used for dynamic pricing: the live category synced from Prom API
	 * (a variation takes its parent's), falling back to the feed's portal category.
	 *
	 * @param array<string,string>           $row        Row.
	 * @param array<string,string>|null      $parent_row Parent row.
	 * @param array<int, array<int, string>> $paths      Category paths of the offer.
	 * @param array<string,mixed>            $settings   Settings.
	 * @return string
	 */
	public static function prosale_category_for_row( array $row, $parent_row, array $paths, array $settings ): string {
		foreach ( array( $row, $parent_row ) as $source ) {
			$synced = is_array( $source ) ? Prom_Categories::sanitize_id( $source[ Marketplace_WC_Source::PROM_CURRENT_CATEGORY_COLUMN ] ?? '' ) : '';

			if ( '' !== $synced ) {
				return $synced;
			}
		}

		return self::portal_category_for_row( $row, $parent_row, $paths, $settings );
	}

	// ------------------------------------------------------------------
	// Offers
	// ------------------------------------------------------------------

	/**
	 * Build one <offer>. Returns array( xml|null, skipped ).
	 *
	 * @param Marketplace_Category_Tree $tree           Category tree.
	 * @param array<string,mixed>       $settings       Settings.
	 * @param array<string,string>      $row            Row.
	 * @param array<string,string>|null $parent_row     Parent row (title/description/price/pictures fallbacks).
	 * @param string                    $group_id       Group id or ''.
	 * @param array|null                $params         Params override.
	 * @param array|null                $price_override array( price, old price ).
	 * @param array<string,string>|null $images_fallback_row Row whose pictures/categories are used as a last resort.
	 * @param bool|null                 $available_override  Forced availability.
	 * @param bool|null                 $in_stock_override   Forced in-stock flag (backorders are not in stock).
	 * @param string|null               $sku_override   Forced vendorCode.
	 * @return array{0:?string,1:int}
	 */
	public function compose_offer( Marketplace_Category_Tree $tree, array $settings, array $row, $parent_row, string $group_id, $params = null, $price_override = null, $images_fallback_row = null, $available_override = null, $in_stock_override = null, $sku_override = null ): array {
		$name_raw = Marketplace_Text::clean( $row['Name'] ?? '' );

		if ( '' === $name_raw && $parent_row ) {
			$name_raw = Marketplace_Text::clean( $parent_row['Name'] ?? '' );
		}

		list( $name, $name_ua ) = self::split_languages( $name_raw );
		list( $name, $name_ua ) = self::apply_prom_title( $name, $name_ua, $row, $parent_row );

		// Prom rejects a name without letters (only digits, dashes or spaces).
		if ( ! preg_match( '/\p{L}/u', $name ) ) {
			$this->skip( 'no_name', $row, $parent_row );

			return array( null, 1 );
		}

		list( $description, $description_ua ) = self::pick_descriptions( $row, $parent_row, $settings );

		$description    = self::description_or_fallback( $description, $name, $settings );
		$description_ua = self::description_or_fallback( $description_ua, $name_ua, $settings );

		if ( null !== $price_override ) {
			list( $price, $old_price ) = $price_override;
		} else {
			list( $price, $old_price ) = self::pick_price( $row );

			if ( null === $price && $parent_row ) {
				list( $price, $old_price ) = self::pick_price( $parent_row );
			}
		}

		if ( null === $price ) {
			$this->skip( 'no_price', $row, $parent_row );

			return array( null, 1 );
		}

		$max    = (int) ( $settings['max_pictures'] ?? 10 );
		$images = Marketplace_Text::parse_image_list( $row['Images'] ?? '', $max );

		if ( ! $images && $parent_row ) {
			$images = Marketplace_Text::parse_image_list( $parent_row['Images'] ?? '', $max );
		}

		if ( ! $images && $images_fallback_row ) {
			$images = Marketplace_Text::parse_image_list( $images_fallback_row['Images'] ?? '', $max );
		}

		if ( ! $images ) {
			$this->skip( 'no_pictures', $row, $parent_row );

			return array( null, 1 );
		}

		$category_paths = Marketplace_Text::parse_category_paths( $row['Categories'] ?? '' );

		if ( ! $category_paths && $parent_row ) {
			$category_paths = Marketplace_Text::parse_category_paths( $parent_row['Categories'] ?? '' );
		}

		if ( ! $category_paths && $images_fallback_row ) {
			$category_paths = Marketplace_Text::parse_category_paths( $images_fallback_row['Categories'] ?? '' );
		}

		$category_id = $tree->add_paths( $category_paths );

		if ( null === $category_id ) {
			$this->skip( 'no_category', $row, $parent_row );

			return array( null, 1 );
		}

		if ( class_exists( Prom_Dynamic_Pricing::class ) ) {
			$prosale_cat               = self::prosale_category_for_row( $row, $parent_row, $category_paths, $settings );
			list( $price, $old_price ) = Prom_Dynamic_Pricing::apply_pair( $price, $old_price, $prosale_cat );
		}

		$discount_seed = '' !== $group_id ? $group_id : (string) ( $row['ID'] ?? $row['SKU'] ?? '' );

		list( $price, $old_price ) = self::with_fake_discount( $price, $old_price, $settings, $discount_seed );

		$offer_id = Marketplace_Text::clean( $row['ID'] ?? '' );

		if ( '' === $offer_id ) {
			$offer_id = Marketplace_Text::clean( $row['SKU'] ?? '' );
		}

		if ( '' === $offer_id ) {
			$this->skip( 'no_id', $row, $parent_row );

			return array( null, 1 );
		}

		$available = null !== $available_override ? (bool) $available_override : self::row_available( $row );
		$in_stock  = null !== $in_stock_override ? (bool) $in_stock_override : self::row_in_stock( $row );
		$ready     = $available && $in_stock && '1' === (string) ( $settings['ready_for_shipment'] ?? '0' );

		$ind  = '      ';
		$ind2 = '        ';
		$attr = ' id="' . Marketplace_Text::xml_attr( $offer_id ) . '" available="' . ( $available ? 'true' : 'false' ) . '"';

		if ( $ready ) {
			$attr .= ' in_stock="true"';
		}

		if ( '' !== $group_id ) {
			$attr .= ' group_id="' . Marketplace_Text::xml_attr( $group_id ) . '"';
		}

		$xml  = $ind . '<offer' . $attr . ">\n";
		$xml .= $ind2 . '<name>' . Marketplace_Text::xml_text( $name ) . "</name>\n";
		$xml .= $ind2 . '<name_ua>' . Marketplace_Text::xml_text( $name_ua ) . "</name_ua>\n";

		$url = self::pick_url( $row, $parent_row );

		if ( '' !== $url ) {
			$xml .= $ind2 . '<url>' . Marketplace_Text::xml_text( $url ) . "</url>\n";
		}
		$xml .= $ind2 . '<price>' . Marketplace_Text::money( (float) $price ) . "</price>\n";
		$xml .= $ind2 . '<currencyId>' . Marketplace_Text::xml_text( Marketplace_Form::resolve( $settings['currency'] ?? 'UAH' ) ) . "</currencyId>\n";
		$xml .= $ind2 . '<categoryId>' . (int) $category_id . "</categoryId>\n";

		$portal = self::portal_category_for_row( $row, $parent_row, $category_paths, $settings );

		if ( '' !== $portal ) {
			$xml .= $ind2 . '<portal_category_id>' . Marketplace_Text::xml_text( $portal ) . "</portal_category_id>\n";
		}

		$xml .= $ind2 . '<description>' . Marketplace_Text::xml_text( $description ) . "</description>\n";
		$xml .= $ind2 . '<description_ua>' . Marketplace_Text::xml_text( $description_ua ) . "</description_ua>\n";

		list( $keywords, $keywords_ua ) = self::pick_keywords( $row, $parent_row );

		if ( '' !== $keywords ) {
			$xml .= $ind2 . '<keywords>' . Marketplace_Text::xml_text( $keywords ) . "</keywords>\n";
		}

		if ( '' !== $keywords_ua ) {
			$xml .= $ind2 . '<keywords_ua>' . Marketplace_Text::xml_text( $keywords_ua ) . "</keywords_ua>\n";
		}

		$sku = Marketplace_Text::clean( null !== $sku_override ? $sku_override : '' );

		if ( '' === $sku ) {
			$sku = Marketplace_Text::clean( $row['SKU'] ?? '' );
		}

		if ( '' === $sku && $parent_row ) {
			$sku = Marketplace_Text::clean( $parent_row['SKU'] ?? '' );
		}

		$article = self::prom_article( $sku );

		if ( '' !== $article ) {
			$xml .= $ind2 . '<vendorCode>' . Marketplace_Text::xml_text( $article ) . "</vendorCode>\n";
		}

		$vendor = self::apply_vendor_for_prom( self::extract_vendor( $row, $parent_row ), $settings );

		if ( '' !== $vendor ) {
			$xml .= $ind2 . '<vendor>' . Marketplace_Text::xml_text( $vendor ) . "</vendor>\n";
		}

		$mpn = self::extract_mpn( $row, $parent_row );

		if ( '' !== $mpn ) {
			$xml .= $ind2 . '<mpn>' . Marketplace_Text::xml_text( $mpn ) . "</mpn>\n";
		}

		$gtin = Marketplace_Text::clean( $row['GTIN, UPC, EAN, or ISBN'] ?? '' );

		if ( '' !== $gtin ) {
			// Prom reads <barcode> as an alias of the article (vendorCode); the product code is <gtin>.
			$xml .= $ind2 . '<gtin>' . Marketplace_Text::xml_text( $gtin ) . "</gtin>\n";
		}

		// Prom accepts a discount only for items that are in stock or on backorder.
		if ( $available && null !== $old_price && $old_price > $price ) {
			$xml .= $ind2 . '<oldprice>' . Marketplace_Text::money( (float) $old_price ) . "</oldprice>\n";
		}

		foreach ( $images as $url ) {
			$xml .= $ind2 . '<picture>' . Marketplace_Text::xml_text( $url ) . "</picture>\n";
		}

		if ( null === $params ) {
			$params = Prom_Variations::collect_params( $row, false );
		}

		$params = Prom_Recommendations::apply_params( $params, $portal, $settings, $row, $parent_row );
		$params = Prom_Characteristics::apply_overrides( $params, $portal, $settings, $row, $parent_row );

		$seen = array();

		foreach ( $params as $pair ) {
			$key = Marketplace_Text::lower( trim( $pair[0] ) ) . "\x1f" . Marketplace_Text::lower( trim( $pair[1] ) );

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$xml         .= $ind2 . '<param name="' . Marketplace_Text::xml_attr( $pair[0] ) . '">' . Marketplace_Text::xml_text( $pair[1] ) . "</param>\n";
		}

		$xml .= $ind . "</offer>\n";

		return array( $xml, 0 );
	}

	/**
	 * Page of the product on the shop (a variation's own address, else its parent's).
	 *
	 * @param array<string,string>      $row        Row.
	 * @param array<string,string>|null $parent_row Parent row.
	 * @return string http(s) URL or ''
	 */
	public static function pick_url( array $row, $parent_row ): string {
		foreach ( array( $row, $parent_row ? $parent_row : array() ) as $source ) {
			$url = Marketplace_Text::clean( $source['Permalink'] ?? '' );

			if ( preg_match( '#^https?://#i', $url ) ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Names of an offer with the product's «Заголовок для Prom» (per language) when it is set.
	 *
	 * The title lives on the product; a variation uses its parent's. A language left empty
	 * takes the other language's title, so the name and name_ua always match the override.
	 *
	 * @param string                    $name       Main (Russian) name.
	 * @param string                    $name_ua    Ukrainian name.
	 * @param array<string,string>      $row        Row.
	 * @param array<string,string>|null $parent_row Parent row.
	 * @return array{0:string,1:string}
	 */
	public static function apply_prom_title( string $name, string $name_ua, array $row, $parent_row ): array {
		foreach ( array( $row, $parent_row ? $parent_row : array() ) as $source ) {
			$tagged = Marketplace_Text::clean( $source['Meta: prom_title'] ?? '' );

			if ( '' === $tagged ) {
				continue;
			}

			list( $main, $ua ) = self::split_languages( $tagged );

			$main = Marketplace_Text::clean( $main );
			$ua   = Marketplace_Text::clean( $ua );

			if ( '' !== $main || '' !== $ua ) {
				return array( '' !== $main ? $main : $ua, '' !== $ua ? $ua : $main );
			}
		}

		return array( $name, $name_ua );
	}

	/**
	 * Search keywords of an offer: the translator's per-language Prom keywords, else product tags.
	 *
	 * @param array<string,string>      $row        Row.
	 * @param array<string,string>|null $parent_row Parent row (keywords live on the product).
	 * @return array{0:string,1:string} Main and Ukrainian keywords.
	 */
	public static function pick_keywords( array $row, $parent_row ): array {
		$sources = array( $row, $parent_row ? $parent_row : array() );

		foreach ( $sources as $source ) {
			$tagged = Marketplace_Text::clean( $source['Meta: prom_keywords'] ?? '' );

			if ( '' !== $tagged ) {
				list( $main, $ua ) = self::split_languages( $tagged );

				$main = self::format_keywords( $main );
				$ua   = self::format_keywords( $ua );

				if ( '' !== $main || '' !== $ua ) {
					return array( '' !== $main ? $main : $ua, '' !== $ua ? $ua : $main );
				}
			}
		}

		foreach ( $sources as $source ) {
			$tags = self::format_keywords( implode( ',', Marketplace_Text::split_escaped( (string) ( $source['Tags'] ?? '' ) ) ) );

			if ( '' !== $tags ) {
				return array( $tags, $tags );
			}
		}

		return array( '', '' );
	}

	/**
	 * Comma-separated unique keywords, at most 255 characters (Prom's limit), cut on a whole keyword.
	 *
	 * @param string $text Keywords separated by commas or semicolons.
	 * @return string
	 */
	private static function format_keywords( string $text ): string {
		$result = '';
		$seen   = array();

		foreach ( (array) preg_split( '/[,;]+/u', $text ) as $word ) {
			$word = Marketplace_Text::clean( (string) $word );
			$key  = Marketplace_Text::lower( $word );

			if ( '' === $word || isset( $seen[ $key ] ) ) {
				continue;
			}

			$next = '' === $result ? $word : $result . ', ' . $word;

			if ( mb_strlen( $next ) > 255 ) {
				break;
			}

			$seen[ $key ] = true;
			$result       = $next;
		}

		return $result;
	}

	/**
	 * Article (vendorCode) as Prom accepts it: up to 25 characters, only digits, Cyrillic and
	 * Latin letters and - _ . / and spaces. A longer or odd SKU would fail the whole offer.
	 *
	 * @param string $sku SKU.
	 * @return string
	 */
	public static function prom_article( string $sku ): string {
		$article = (string) preg_replace( '/[^\p{Cyrillic}A-Za-z0-9\-_.\/ ]+/u', '', $sku );
		$article = trim( (string) preg_replace( '/\s+/u', ' ', $article ) );

		return trim( mb_substr( $article, 0, 25 ) );
	}

	/**
	 * Whether a row may be exported given the "unpublished" setting.
	 *
	 * @param array<string,string> $row      Row.
	 * @param array<string,mixed>  $settings Settings.
	 * @return bool
	 */
	public static function publish_ok( array $row, array $settings ): bool {
		return '1' === (string) ( $settings['include_unpublished'] ?? '0' ) || Marketplace_Text::parse_bool( $row['Published'] ?? '' );
	}

	// ------------------------------------------------------------------
	// Units
	// ------------------------------------------------------------------

	/**
	 * Convert one unit to offer XML.
	 *
	 * @param array<string,mixed>       $unit     Unit.
	 * @param Marketplace_Category_Tree $tree     Category tree.
	 * @param array<string,mixed>       $settings Settings.
	 * @return array{xml:string,exported:int,skipped:int,excluded:array<int,string>,used_ids:array<int,string>,reasons:array<string,array{count:int,examples:array<int,string>}>}
	 */
	public function process_unit( array $unit, Marketplace_Category_Tree $tree, array $settings ): array {
		$settings = $this->with_defaults( $settings );
		// With a fake discount the Prom price is the current site price (an active
		// sale included); the real old price is replaced by the inflated one later.
		$unit          = self::fake_discount_enabled( $settings ) ? $unit : self::without_sale_prices( $unit, $settings );
		$this->reasons = array();

		$tree->use_stable_ids( (bool) apply_filters( 'f2000cs_prom_stable_category_ids', true ) );

		switch ( $unit['kind'] ?? '' ) {
			case 'group':
				$res = $this->process_group( $unit['parent'] ?? null, (array) ( $unit['children'] ?? array() ), $tree, $settings );
				break;

			case 'lone':
				$res = $this->process_lone( (array) $unit['row'], $unit['parent'] ?? null, $tree, $settings );
				break;

			case 'simple':
				$res = $this->process_simple( (array) $unit['row'], $tree, $settings );
				break;

			default:
				$res = $this->result();
		}

		$res['reasons'] = $this->reasons;

		return $res;
	}

	/**
	 * Record why a row was left out (shown on the admin page after the build).
	 *
	 * @param string                    $reason     Reason key (see skip_reason_labels()).
	 * @param array<string,string>|null $row        Row.
	 * @param array<string,string>|null $parent_row Parent row (its SKU names a variation without one).
	 * @param int                       $count      Offers left out.
	 * @return void
	 */
	private function skip( string $reason, $row, $parent_row = null, int $count = 1 ): void {
		$label = '';

		foreach ( array( $row, $parent_row ) as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}

			$label = Marketplace_Text::clean( $source['SKU'] ?? '' );

			if ( '' === $label && '' !== Marketplace_Text::clean( $source['ID'] ?? '' ) ) {
				$label = 'ID ' . Marketplace_Text::clean( $source['ID'] );
			}

			if ( '' !== $label ) {
				break;
			}
		}

		$this->reasons = self::merge_reasons(
			$this->reasons,
			array(
				$reason => array(
					'count'    => $count,
					'examples' => '' !== $label ? array( $label ) : array(),
				),
			)
		);
	}

	/**
	 * Labels of the skip reasons, Prom-specific ones included.
	 *
	 * @return array<string,string>
	 */
	public function skip_reason_labels(): array {
		return parent::skip_reason_labels() + array(
			'duplicate_variations' => __( 'різновиди з однаковими характеристиками', 'factorial2000-catalog-sync' ),
			'variation_axis_unset' => __( 'різновид без власного розміру чи кольору («будь-який»)', 'factorial2000-catalog-sync' ),
			'variations_untold'    => __( 'різновиди, що відрізняються лише розміром чи кольором, якого немає в їхніх атрибутах', 'factorial2000-catalog-sync' ),
		);
	}

	/**
	 * Empty result.
	 *
	 * @return array{xml:string,exported:int,skipped:int,excluded:array<int,string>,used_ids:array<int,string>}
	 */
	private function result(): array {
		return array(
			'xml'          => '',
			'exported'     => 0,
			'skipped'      => 0,
			'excluded'     => array(),
			'used_ids'     => array(),
			// Product id => variation id a main offer was exported as for the first time;
			// stored only once the file is published (see after_publish()).
			'publish_data' => array(),
		);
	}

	/**
	 * Simple product.
	 *
	 * @param array<string,string>      $row      Row.
	 * @param Marketplace_Category_Tree $tree     Tree.
	 * @param array<string,mixed>       $settings Settings.
	 * @return array
	 */
	private function process_simple( array $row, Marketplace_Category_Tree $tree, array $settings ): array {
		$res = $this->result();

		if ( ! self::publish_ok( $row, $settings ) ) {
			$res['skipped'] = 1;
			$this->skip( 'unpublished', $row );

			return $res;
		}

		list( $xml, $sk ) = $this->compose_offer( $tree, $settings, $row, null, '' );

		if ( null !== $xml ) {
			$res['xml']      = $xml;
			$res['exported'] = 1;
		} else {
			$res['skipped'] = $sk;
		}

		return $res;
	}

	/**
	 * Variation whose group could not be built.
	 *
	 * @param array<string,string>      $row        Variation row.
	 * @param array<string,string>|null $parent_row Parent row.
	 * @param Marketplace_Category_Tree $tree       Tree.
	 * @param array<string,mixed>       $settings   Settings.
	 * @return array
	 */
	private function process_lone( array $row, $parent_row, Marketplace_Category_Tree $tree, array $settings ): array {
		$res = $this->result();

		if ( ! self::publish_ok( $row, $settings ) ) {
			$res['skipped'] = 1;
			$this->skip( 'unpublished', $row );

			return $res;
		}

		$vid = Marketplace_Text::clean( $row['ID'] ?? '' );
		$gid = $parent_row ? Marketplace_Text::clean( $parent_row['ID'] ?? '' ) : '';

		if ( $parent_row ) {
			$hints = Prom_Variations::infer_size_hints( $parent_row, array( $row ) );
			$sh    = $hints[ $vid ] ?? null;
			$axes  = Prom_Variations::group_variation_axis_list( $parent_row, array( $row ) );
			$pv    = Prom_Variations::params_pick_for_variation( $parent_row, $row, $sh, $axes );
		} else {
			$pv = Prom_Variations::collect_params( $row, false );
		}

		list( $xml, $sk ) = $this->compose_offer( $tree, $settings, $row, $parent_row, $gid, $pv );

		if ( null !== $xml ) {
			$res['xml']      = $xml;
			$res['exported'] = 1;

			if ( '' !== $vid ) {
				$res['used_ids'][] = $vid;
			}
		} else {
			$res['skipped'] = $sk;
		}

		return $res;
	}

	/**
	 * Drop the variations whose characteristics repeat the main offer or another variation.
	 *
	 * Of two identical variations the one in stock is kept. The dropped ones are marked
	 * as used (they are not exported on their own either) and counted one by one.
	 *
	 * @param array<string,string>                       $parent_row  Parent row.
	 * @param array<int,array{0:string,1:string}>        $main_params Main offer params.
	 * @param array<int,array{0:string,1:array,2:array}> $entries Entries [vid, row, params].
	 * @param array<string,mixed>                        $res         Unit result (by reference).
	 * @param array|null                                 $main_entry  Main variation entry (by reference): an
	 *                                                                identical variation in stock replaces one that is not.
	 * @param bool                                       $with_main   Whether a main offer with $main_params is exported
	 *                                                                (a variation equal to it is a duplicate too).
	 * @return array<int,array{0:string,1:array,2:array}> Entries without duplicates.
	 */
	private function without_duplicate_variations( $parent_row, array $main_params, array $entries, array &$res, &$main_entry = null, bool $with_main = true ): array {
		$seen = $with_main ? array( Prom_Variations::effective_param_signature( $main_params, $main_params ) => -1 ) : array();
		$kept = array();

		foreach ( $entries as $entry ) {
			$sig = Prom_Variations::effective_param_signature( $main_params, $entry[2] );

			if ( ! isset( $seen[ $sig ] ) ) {
				$seen[ $sig ] = count( $kept );
				$kept[]       = $entry;
				continue;
			}

			$at      = $seen[ $sig ];
			$dropped = $entry;

			if ( $at >= 0 && ! self::row_in_stock( $kept[ $at ][1] ) && self::row_in_stock( $entry[1] ) ) {
				$dropped     = $kept[ $at ];
				$kept[ $at ] = $entry;
			} elseif ( $at < 0 && is_array( $main_entry ) && ! self::row_in_stock( $main_entry[1] ) && self::row_in_stock( $entry[1] ) ) {
				$dropped    = $main_entry;
				$main_entry = $entry;
			}

			$res['used_ids'][] = $dropped[0];
			++$res['skipped'];
			$this->skip( 'duplicate_variations', $dropped[1], $parent_row );
		}

		return $kept;
	}

	/**
	 * Leave out the variations that cannot be told apart.
	 *
	 * When the parent lists sizes (or colours) its variations do not carry, variations
	 * that look identical are different sizes nobody knows. None of them is offered as a
	 * definite size; nor is the main offer when its variation is one of them.
	 *
	 * @param array<string,string>                       $parent_row  Parent row.
	 * @param array<int,array{0:string,1:string}>        $main_params Main offer params.
	 * @param array<int,array{0:string,1:array,2:array}> $entries     Entries [vid, row, params].
	 * @param array|null                                 $main_entry  Main variation entry, if any.
	 * @param array<string,mixed>                        $res         Unit result (by reference).
	 * @return array{0:array<int,array{0:string,1:array,2:array}>,1:bool} Entries left, and
	 *                                                                    whether the main one is untold.
	 */
	private function without_untold_variations( $parent_row, array $main_params, array $entries, $main_entry, array &$res ): array {
		$count = array();
		$sigs  = array();

		foreach ( array_merge( $main_entry ? array( $main_entry ) : array(), $entries ) as $entry ) {
			$sig               = Prom_Variations::effective_param_signature( $main_params, $entry[2] );
			$sigs[ $entry[0] ] = $sig;
			$count[ $sig ]     = ( $count[ $sig ] ?? 0 ) + 1;
		}

		$kept = array();

		foreach ( $entries as $entry ) {
			if ( $count[ $sigs[ $entry[0] ] ] < 2 ) {
				$kept[] = $entry;
				continue;
			}

			$res['used_ids'][] = $entry[0];
			++$res['skipped'];
			$this->skip( 'variations_untold', $entry[1], $parent_row );
		}

		$main_untold = $main_entry && $count[ $sigs[ $main_entry[0] ] ] > 1;

		if ( $main_untold ) {
			$res['used_ids'][] = $main_entry[0];
			++$res['skipped'];
			$this->skip( 'variations_untold', $main_entry[1], $parent_row );
		}

		return array( $kept, $main_untold );
	}

	/**
	 * Index of the variation the group's main offer was exported as before, if it is still
	 * there and could still be picked (aligned params, or params equal to the parent's).
	 *
	 * @param string                                      $vid          Remembered variation id.
	 * @param array<int, array{0:string,1:array,2:array}> $slot_entries Variation entries.
	 * @param array<string, array>                        $full_by_vid  Aligned params by variation id.
	 * @param array<int, array{0:string,1:string}>        $main_params  Parent params.
	 * @return int|null
	 */
	private static function remembered_main_index( string $vid, array $slot_entries, array $full_by_vid, array $main_params ) {
		foreach ( $slot_entries as $i => $entry ) {
			if ( (string) $entry[0] !== $vid ) {
				continue;
			}

			if ( isset( $full_by_vid[ $vid ] ) || 0 === Prom_Variations::pick_main_variation_index( array( $entry ), $main_params ) ) {
				return $i;
			}

			return null;
		}

		return null;
	}

	/**
	 * After the file is published: remember which variation each new main offer stands for.
	 *
	 * Only now, not while building: a build that is never published must not tie the main
	 * offer to a variation Prom has not received.
	 *
	 * @param array<string|int,mixed> $data Product id => variation id.
	 * @return void
	 */
	public function after_publish( array $data ): void {
		if ( ! function_exists( 'update_post_meta' ) ) {
			return;
		}

		foreach ( $data as $pid => $vid ) {
			if ( (int) $pid > 0 && '' !== (string) $vid ) {
				update_post_meta( (int) $pid, Marketplace_WC_Source::PROM_MAIN_VARIATION_META, (string) $vid );
			}
		}
	}

	/**
	 * Variable product: main offer + variations.
	 *
	 * @param array<string,string>|null        $parent_row Parent row.
	 * @param array<int, array<string,string>> $raw_children Variation rows.
	 * @param Marketplace_Category_Tree        $tree       Tree.
	 * @param array<string,mixed>              $settings   Settings.
	 * @return array
	 */
	private function process_group( $parent_row, array $raw_children, Marketplace_Category_Tree $tree, array $settings ): array {
		$res  = $this->result();
		$used = array();

		$children = array();

		foreach ( $raw_children as $c ) {
			if ( self::publish_ok( $c, $settings ) ) {
				$children[] = $c;
			}
		}

		$children = Prom_Variations::sort_rows_by_id( $children );

		if ( ! $children ) {
			return $res;
		}

		$gid = $parent_row ? Marketplace_Text::clean( $parent_row['ID'] ?? '' ) : '';

		$hints     = array();
		$axis_list = array();

		if ( $parent_row ) {
			$hints     = Prom_Variations::infer_size_hints( $parent_row, $children );
			$axis_list = Prom_Variations::group_variation_axis_list( $parent_row, $children );
		}

		$slot_entries = array();
		$full_by_vid  = array();

		foreach ( $children as $child ) {
			$vid = Marketplace_Text::clean( $child['ID'] ?? '' );

			if ( '' === $vid ) {
				++$res['skipped'];
				$this->skip( 'no_id', $child, $parent_row );
				continue;
			}

			if ( isset( $used[ $vid ] ) ) {
				continue;
			}

			if ( $parent_row ) {
				$full = array();

				if ( $axis_list ) {
					$full = Prom_Variations::params_aligned_for_group( $parent_row, $child, $hints[ $vid ] ?? null, $axis_list, false );

					// No own value on one of the group's axes ("any size"): the variation is
					// not one size or colour, and none is made up for it.
					if ( count( $full ) < count( $axis_list ) ) {
						++$res['skipped'];
						$res['used_ids'][] = $vid;
						$this->skip( 'variation_axis_unset', $child, $parent_row );
						continue;
					}
				}

				if ( $full ) {
					$full_by_vid[ $vid ] = $full;
					$pv                  = $full;
				} else {
					$pv = Prom_Variations::params_for_variation( $parent_row, $child, $hints[ $vid ] ?? null );
				}
			} else {
				$pv = Prom_Variations::collect_params( $child, false );
			}

			$slot_entries[] = array( $vid, $child, $pv );
		}

		$try_parent = $parent_row && self::publish_ok( $parent_row, $settings ) && '' !== $gid;

		// Axis values collapse to one option only to find the variation the main offer
		// stands for; they are then that variation's own (or all options, see below).
		$main_params = $parent_row ? Prom_Variations::build_parent_prom_params( $parent_row, $axis_list ) : array();

		// Prom keeps the size it first got under the main offer's id and later only takes
		// its stock: the main offer stays on that variation. Once that one is gone, the
		// main offer is out of stock; it never moves to another size. Without axes the
		// main offer stands for no size, nothing is kept.
		$remembered = $parent_row && $axis_list ? Marketplace_Text::clean( $parent_row['Meta: prom_main_variation'] ?? '' ) : '';
		$main_gone  = false;

		// The main Prom offer is a real variation (its size, stock, price and SKU),
		// which is then not exported again on its own.
		$main_idx = null;

		if ( $try_parent && '' !== $remembered ) {
			$main_idx  = self::remembered_main_index( $remembered, $slot_entries, $full_by_vid, $main_params );
			$main_gone = null === $main_idx;
		} elseif ( $try_parent && $slot_entries ) {
			$main_idx = Prom_Variations::pick_main_variation_index( $slot_entries, $main_params );

			if ( null === $main_idx ) {
				$candidates = array();

				foreach ( $slot_entries as $i => $entry ) {
					if ( isset( $full_by_vid[ $entry[0] ] ) ) {
						$candidates[] = $i;
					}
				}

				$available_candidates = array();

				foreach ( $candidates as $i ) {
					if ( self::row_available( $slot_entries[ $i ][1] ) ) {
						$available_candidates[] = $i;
					}
				}

				$pool = $available_candidates ? $available_candidates : $candidates;

				if ( $pool ) {
					$main_idx = $pool[0];
				}
			}
		}

		if ( null !== $main_idx ) {
			$main_vid = $slot_entries[ $main_idx ][0];

			if ( isset( $full_by_vid[ $main_vid ] ) ) {
				$main_params = Prom_Variations::override_params( $main_params, $full_by_vid[ $main_vid ] );
			}
		} elseif ( $parent_row ) {
			// Not one variation: no single size or colour is claimed for the main offer.
			$main_params = Prom_Variations::build_parent_prom_params( $parent_row, array() );
		}

		// NOTE: variation offers keep their full aligned param sets on purpose.
		// Dropping values equal to the main offer produced groups whose members
		// were built on different characteristics ({Колір} vs {Колір, Розмір}),
		// and Prom rejects such groups entirely. Uniform sets are required.
		$main_entry = null;

		if ( null !== $main_idx ) {
			$main_entry = $slot_entries[ $main_idx ];
			array_splice( $slot_entries, $main_idx, 1 );
		}

		if ( $parent_row && $axis_list && Prom_Variations::has_dimension_outside_axes( $parent_row, $axis_list ) ) {
			list( $slot_entries, $main_untold ) = $this->without_untold_variations( $parent_row, $main_params, $slot_entries, $main_entry, $res );

			if ( $main_untold ) {
				$main_entry = null;
			}
		}

		// The main offer stands for one variation of a group with axes; with none left
		// (gone, untold, or no variation has all axes) it is out of stock, not the
		// stock of whichever variation of whatever size.
		$main_gone = $main_gone || ( $axis_list && null === $main_entry );

		// Prom rejects a group whose members share the same characteristics. Only the
		// duplicate is left out (the one in stock is kept); the product and its other
		// variations stay on Prom. Nothing is invented to tell duplicates apart.
		if ( $try_parent ) {
			$slot_entries = $this->without_duplicate_variations( $parent_row, $main_params, $slot_entries, $res, $main_entry );
		} elseif ( '' !== $gid && count( $slot_entries ) > 1 ) {
			// No main offer (the parent cannot be published), but the variations still share
			// one group_id on Prom: identical ones would get the whole group rejected.
			$no_main      = null;
			$slot_entries = $this->without_duplicate_variations( $parent_row, array(), $slot_entries, $res, $no_main, false );
		}

		if ( $try_parent ) {
			$main_child = $main_entry ? $main_entry[1] : null;

			if ( $main_gone ) {
				list( $min_p, $min_old ) = self::min_price_from_children( $children );

				$available_main = false;
				$in_stock_main  = false;
				$sku_main       = null;
			} elseif ( $main_child ) {
				list( $min_p, $min_old ) = self::pick_price( $main_child );

				$available_main = self::row_available( $main_child );
				$in_stock_main  = self::row_in_stock( $main_child );
				$sku_main       = '' !== Marketplace_Text::clean( $main_child['SKU'] ?? '' ) ? Marketplace_Text::clean( $main_child['SKU'] ?? '' ) : null;
			} else {
				list( $min_p, $min_old ) = self::min_price_from_children( $children );

				$available_main = self::any_child_available( $children );
				$in_stock_main  = self::any_child_in_stock( $children );
				$sku_main       = null;
			}

			if ( null === $min_p ) {
				list( $min_p, $min_old ) = self::pick_price( $parent_row );
			}

			if ( null === $min_p ) {
				list( $min_p, $min_old ) = self::pick_price( $children[0] );
			}

			if ( null === $min_p ) {
				++$res['skipped'];
				$this->skip( 'no_price', $parent_row );
			} else {
				list( $xml, $sk ) = $this->compose_offer(
					$tree,
					$settings,
					$parent_row,
					null,
					$gid,
					$main_params,
					array( $min_p, $min_old ),
					$main_child ? $main_child : $children[0],
					$available_main,
					$in_stock_main,
					$sku_main
				);

				if ( null !== $xml ) {
					$res['xml'] .= $xml;
					++$res['exported'];

					if ( $main_entry ) {
						$used[ $main_entry[0] ] = true;

						if ( '' === $remembered && $axis_list && array_key_exists( 'Meta: prom_main_variation', $parent_row ) ) {
							$res['publish_data'][ $gid ] = (string) $main_entry[0];
						}
					}
				} else {
					$res['skipped'] += $sk;
				}
			}
		}

		if ( $main_entry && ! isset( $used[ $main_entry[0] ] ) ) {
			array_unshift( $slot_entries, $main_entry );
		}

		foreach ( $slot_entries as $entry ) {
			list( $vid, $child, $pv ) = $entry;

			if ( isset( $used[ $vid ] ) ) {
				continue;
			}

			list( $xml, $sk ) = $this->compose_offer( $tree, $settings, $child, $parent_row, $gid, $pv );

			if ( null !== $xml ) {
				$res['xml'] .= $xml;
				++$res['exported'];
				$used[ $vid ] = true;
			} else {
				$res['skipped'] += $sk;
			}
		}

		$res['used_ids'] = array_values( array_unique( array_merge( $res['used_ids'], array_map( 'strval', array_keys( $used ) ) ) ) );

		return $res;
	}
}
