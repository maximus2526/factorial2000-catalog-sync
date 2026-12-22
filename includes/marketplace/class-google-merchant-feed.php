<?php
/**
 * Google Merchant Center product feed (RSS 2.0 with the g: namespace).
 *
 * Every purchasable product and every variation is one <item>; variations of a variable
 * product share <g:item_group_id> and carry their own colour and size.
 *
 * Spec: https://support.google.com/merchants/answer/7052112
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Google Merchant feed.
 */
class Google_Merchant_Feed extends Marketplace_Feed {

	/**
	 * Limits of the Google specification.
	 */
	const MAX_ID                = 50;
	const MAX_TITLE             = 150;
	const MAX_DESCRIPTION       = 5000;
	const MAX_BRAND             = 70;
	const MAX_MPN               = 70;
	const MAX_COLOR_PART        = 40;
	const MAX_COLOR             = 100;
	const MAX_SIZE              = 100;
	const MAX_MATERIAL          = 200;
	const MAX_PATTERN           = 100;
	const MAX_PRODUCT_TYPE      = 750;
	const MAX_ADDITIONAL_IMAGES = 10;
	const MAX_DETAIL_NAME       = 140;
	const MAX_DETAIL_VALUE      = 1000;
	const MAX_PRODUCT_DETAILS   = 30;

	/**
	 * Brand values Google rejects as placeholders.
	 */
	const PLACEHOLDER_BRANDS = array( 'n/a', 'na', 'generic', 'no brand', 'nobrand', 'none', 'unknown', '-', 'без бренду', 'без бренда', 'невідомий виробник', 'невідомий', 'неизвестный производитель', 'неизвестный' );

	/**
	 * Attribute names (normalized: no spaces) that carry the brand, not a product detail.
	 */
	const BRAND_KEYS = array( 'виробник', 'бренд', 'производитель', 'brand', 'торговамарка', 'торговаямарка' );

	/**
	 * Word stems that tell the gender in a product name or category.
	 */
	const FEMALE_WORDS = array( 'жіноч', 'женск', 'для жінок', 'для женщин' );
	const MALE_WORDS   = array( 'чоловіч', 'мужск', 'для чоловіків', 'для мужчин' );
	const UNISEX_WORDS = array( 'унісекс', 'унисекс', 'unisex' );

	/**
	 * Gender setting: read it from the attribute, the name and the category.
	 */
	const GENDER_AUTO = 'auto';

	/**
	 * What a setting added after 0.7.11 means for a feed whose settings were saved without it:
	 * the feed stays as it was until the owner changes the setting.
	 */
	const VALUES_BEFORE = array(
		'variation_images' => 'never',
		'product_details'  => '0',
		'sale_dates'       => '0',
	);

	/**
	 * Normalized attribute names for the optional apparel attributes.
	 */
	const MATERIAL_KEYS = array( 'матеріал', 'материал', 'material', 'тканина', 'ткань' );
	const PATTERN_KEYS  = array( 'візерунок', 'узор', 'pattern', 'малюнок', 'рисунок' );
	const GENDER_KEYS   = array( 'стать', 'пол', 'gender' );

	/**
	 * Skip reasons collected while one unit is processed.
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
		return 'google';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Google Merchant';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Фід товарів для Google Merchant Center (безкоштовні лістинги й Shopping-реклама): RSS 2.0 з простором імен g:. Кожен товар і кожен різновид — окремий item з кольором, розміром, брендом, ціною, знижкою й наявністю; різновиди одного товару зв’язані через item_group_id. Посилання на файл вказується в Merchant Center як джерело даних.', 'factorial2000-catalog-sync' );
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
			'content'    => __( 'Опис, фото й характеристики', 'factorial2000-catalog-sync' ),
			'brand'      => __( 'Бренд', 'factorial2000-catalog-sync' ),
			'apparel'    => __( 'Одяг і взуття', 'factorial2000-catalog-sync' ),
			'categories' => __( 'Категорії Google', 'factorial2000-catalog-sync' ),
			'advanced'   => __( 'Додатково', 'factorial2000-catalog-sync' ),
		);
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'shop_name'             => array(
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
			'shop_description'      => array(
				'group'       => 'basic',
				'type'        => 'text',
				'label'       => __( 'Опис магазину', 'factorial2000-catalog-sync' ),
				'description' => __( 'Потрапляє в заголовок фіда (channel). Якщо порожньо, береться назва магазину.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'site_url'              => array(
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
			'language'              => array(
				'group'       => 'basic',
				'type'        => 'preset',
				'label'       => __( 'Мова фіда', 'factorial2000-catalog-sync' ),
				'description' => __( 'Назви, описи й категорії беруться цією мовою (потрібен плагін Factorial2000 Translator; без нього — як є на сайті). Мова має збігатися з мовою сайту, на який веде посилання.', 'factorial2000-catalog-sync' ),
				'default'     => 'uk',
				'options'     => array(
					'uk' => __( 'Українська', 'factorial2000-catalog-sync' ),
					'ru' => __( 'Російська', 'factorial2000-catalog-sync' ),
				),
			),
			'currency'              => array(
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
			'id_prefix'             => array(
				'group'       => 'products',
				'type'        => 'preset',
				'label'       => __( 'Префікс ID товару', 'factorial2000-catalog-sync' ),
				'description' => __( 'g:id = префікс + ID товару на сайті. Якщо ви переходите з іншого плагіна фідів, залиште той самий префікс: інакше Google вважатиме товари новими, а старі зникнуть. «gla_» використовують Google for WooCommerce (Google Listings & Ads) і CTX Feed.', 'factorial2000-catalog-sync' ),
				'default'     => 'gla_',
				'options'     => array(
					'gla_' => __( 'gla_ (як у Google for WooCommerce і CTX Feed)', 'factorial2000-catalog-sync' ),
					''     => __( 'Без префікса', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Свій префікс…', 'factorial2000-catalog-sync' ),
				),
			),
			'include_unpublished'   => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Неопубліковані товари', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Додавати у фід і чернетки', 'factorial2000-catalog-sync' ),
				'description' => __( 'За замовчуванням у фід потрапляють лише опубліковані товари.', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'regular_price_only'    => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Знижки', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Не передавати знижки — лише основну ціну', 'factorial2000-catalog-sync' ),
				'description' => __( 'У g:price іде звичайна ціна товару, g:sale_price не додається, навіть якщо на сайті діє акційна ціна.', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'sale_dates'            => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Строк акції', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Передавати дати запланованої знижки', 'factorial2000-catalog-sync' ),
				'description' => __( 'Якщо в товара вказано дату завершення акції, Google сам прибере акційну ціну в цей день.', 'factorial2000-catalog-sync' ),
				'default'     => '1',
			),
			'exclude_out_of_stock'  => array(
				'group'       => 'products',
				'type'        => 'checkbox',
				'label'       => __( 'Товари, яких немає в наявності', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Не додавати у фід товари без наявності', 'factorial2000-catalog-sync' ),
				'description' => __( 'За замовчуванням вони потрапляють у фід зі статусом out_of_stock, і Google показує їх як «немає в наявності» без переоцінювання.', 'factorial2000-catalog-sync' ),
				'default'     => '0',
			),
			'description_cleanup'   => array(
				'group'       => 'content',
				'type'        => 'textarea',
				'label'       => __( 'Прибрати з описів', 'factorial2000-catalog-sync' ),
				'description' => __( 'Блоки, які мають сенс лише на сайті (гайди, посилання на FAQ). По одному правилу в рядку: «.назва-класу» — елемент з цим CSS-класом; «/шлях/» — абзац з посиланням на адресу, що містить цей шлях; будь-який інший текст — абзац, у якому він є.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'variation_images'      => array(
				'group'       => 'content',
				'type'        => 'preset',
				'label'       => __( 'Додаткові фото різновидів', 'factorial2000-catalog-sync' ),
				'description' => __( 'Різновид WooCommerce має одне своє фото. Решту можна взяти з галереї товару. Якщо різновиди відрізняються не лише розміром (а й кольором, смаком, візерунком), на фото галереї може бути інший варіант товару. Головне фото іншого варіанта не додається ніколи.', 'factorial2000-catalog-sync' ),
				'default'     => 'size_only',
				'options'     => array(
					'size_only' => __( 'З галереї товару, якщо різновиди відрізняються лише розміром', 'factorial2000-catalog-sync' ),
					'always'    => __( 'Завжди з галереї товару', 'factorial2000-catalog-sync' ),
					'never'     => __( 'Лише власні фото різновиду', 'factorial2000-catalog-sync' ),
				),
			),
			'product_details'       => array(
				'group'       => 'content',
				'type'        => 'checkbox',
				'label'       => __( 'Характеристики', 'factorial2000-catalog-sync' ),
				'checkbox'    => __( 'Передавати характеристики товару', 'factorial2000-catalog-sync' ),
				'description' => __( 'Атрибути, які видно на сторінці товару (склад, сезон, країна тощо). Колір, розмір, стать і бренд ідуть окремими полями.', 'factorial2000-catalog-sync' ),
				'default'     => '1',
			),
			'default_brand'         => array(
				'group'       => 'brand',
				'type'        => 'preset',
				'label'       => __( 'Бренд, якщо його не вказано', 'factorial2000-catalog-sync' ),
				'description' => __( 'Підставляється товарам без бренду. Google не приймає значення на кшталт «N/A», «Generic» чи «No brand»: для товарів без бренду краще нічого не вказувати.', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'options'     => array(
					''            => __( 'Не вказувати', 'factorial2000-catalog-sync' ),
					'{site_name}' => __( 'Назва сайту (з налаштувань WordPress)', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Свій бренд…', 'factorial2000-catalog-sync' ),
				),
			),
			'preferred_brands'      => array(
				'group'       => 'brand',
				'type'        => 'text',
				'label'       => __( 'Пріоритетні бренди', 'factorial2000-catalog-sync' ),
				'description' => __( 'Google приймає один бренд на товар. Якщо в товара їх кілька («Бренд А, Бренд Б»), береться перший із цього списку, а якщо жодного немає в списку — перший у товара. Через кому, без урахування регістру.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'gender'                => array(
				'group'       => 'apparel',
				'type'        => 'preset',
				'label'       => __( 'Стать (gender)', 'factorial2000-catalog-sync' ),
				'description' => __( 'Для одягу Google вимагає стать. Якщо у товара є атрибут «Стать», береться він; інакше — це значення для всіх товарів. «Визначати автоматично» шукає стать у назві, а потім у категорії («жіноча», «чоловічі», «унісекс»).', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'options'     => array(
					''       => __( 'Не вказувати', 'factorial2000-catalog-sync' ),
					'auto'   => __( 'Визначати автоматично за назвою й категорією', 'factorial2000-catalog-sync' ),
					'unisex' => __( 'unisex — унісекс', 'factorial2000-catalog-sync' ),
					'male'   => __( 'male — чоловіча', 'factorial2000-catalog-sync' ),
					'female' => __( 'female — жіноча', 'factorial2000-catalog-sync' ),
				),
			),
			'age_group'             => array(
				'group'       => 'apparel',
				'type'        => 'preset',
				'label'       => __( 'Вікова група (age_group)', 'factorial2000-catalog-sync' ),
				'description' => __( 'Для одягу Google вимагає вікову групу. Значення діє для всіх товарів.', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'options'     => array(
					''        => __( 'Не вказувати', 'factorial2000-catalog-sync' ),
					'adult'   => __( 'adult — дорослі', 'factorial2000-catalog-sync' ),
					'kids'    => __( 'kids — діти', 'factorial2000-catalog-sync' ),
					'toddler' => __( 'toddler — малюки', 'factorial2000-catalog-sync' ),
					'infant'  => __( 'infant — немовлята', 'factorial2000-catalog-sync' ),
					'newborn' => __( 'newborn — новонароджені', 'factorial2000-catalog-sync' ),
				),
			),
			'google_category'       => array(
				'group'       => 'categories',
				'taxonomy'    => 'google',
				'type'        => 'preset',
				'label'       => __( 'Категорія Google за замовчуванням', 'factorial2000-catalog-sync' ),
				'description' => __( 'Таксономія Google (google_product_category): номер або повний шлях англійською. Список: https://www.google.com/basepages/producttype/taxonomy-with-ids.en-US.txt', 'factorial2000-catalog-sync' ),
				'default'     => '',
				'options'     => array(
					''     => __( 'Не вказувати (Google визначить сам)', 'factorial2000-catalog-sync' ),
					'166'  => __( '166 — Apparel & Accessories (одяг і аксесуари)', 'factorial2000-catalog-sync' ),
					'1604' => __( '1604 — Apparel & Accessories > Clothing (одяг)', 'factorial2000-catalog-sync' ),
					'187'  => __( '187 — Apparel & Accessories > Shoes (взуття)', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Інша категорія…', 'factorial2000-catalog-sync' ),
				),
			),
			'google_category_rules' => array(
				'group'       => 'categories',
				'taxonomy'    => 'google_rules',
				'type'        => 'textarea',
				'label'       => __( 'Правила: категорія магазину → категорія Google', 'factorial2000-catalog-sync' ),
				'description' => __( 'По одному правилу в рядку: частина шляху категорії=номер Google, наприклад «одяг>куртки=5598» або «взуття=187». Спрацьовує перше правило, що збіглося; решті товарів дістається категорія за замовчуванням. Правило з номером, якого немає в таксономії Google, пропускається.', 'factorial2000-catalog-sync' ),
				'default'     => '',
			),
			'mpn_meta_key'          => array(
				'group'       => 'advanced',
				'type'        => 'preset',
				'label'       => __( 'Код постачальника (MPN)', 'factorial2000-catalog-sync' ),
				'description' => __( 'Звідки брати значення для g:mpn. Google вимагає MPN, якщо у товара немає GTIN.', 'factorial2000-catalog-sync' ),
				'default'     => 'f2000cs-updater-vendor',
				'options'     => array(
					'f2000cs-updater-vendor'       => __( 'Код постачальника з синхронізації Factorial2000', 'factorial2000-catalog-sync' ),
					Marketplace_WC_Source::MPN_SUPPLIER_THEN_SKU => __( 'Код постачальника, а якщо його немає — артикул (SKU)', 'factorial2000-catalog-sync' ),
					Marketplace_WC_Source::MPN_SKU => __( 'Артикул (SKU) товару — як у CTX Feed', 'factorial2000-catalog-sync' ),
					'prom-xml-updater-vendor'      => __( 'Код із плагіна prom-xml-updater', 'factorial2000-catalog-sync' ),
					''                             => __( 'Не передавати', 'factorial2000-catalog-sync' ),
				),
				'custom'      => array(
					'type'  => 'text',
					'label' => __( 'Інше мета-поле…', 'factorial2000-catalog-sync' ),
				),
			),
		);
	}

	/**
	 * Saved settings over the defaults; a saved feed keeps its old output for the settings
	 * it was saved without (VALUES_BEFORE).
	 *
	 * @param array<string,mixed> $saved Saved settings.
	 * @return array<string,mixed>
	 */
	public function with_defaults( array $saved ): array {
		return parent::with_defaults( $saved ? $saved + self::VALUES_BEFORE : $saved );
	}

	/**
	 * Unit after the filter rules. A group keeps the variations the rules dropped under
	 * 'siblings': their pictures must not come back from the product gallery.
	 *
	 * @param array<string,mixed> $unit     Unit.
	 * @param array<string,mixed> $settings Settings.
	 * @return array{0:?array,1:int,2:array<string,array{count:int,examples:array<int,string>}>}
	 */
	public function apply_exclusions( array $unit, array $settings ): array {
		$out = parent::apply_exclusions( $unit, $settings );

		if ( $out[1] && is_array( $out[0] ) && 'group' === ( $unit['kind'] ?? '' ) ) {
			$out[0]['siblings'] = (array) ( $unit['children'] ?? array() );
		}

		return $out;
	}

	// ------------------------------------------------------------------
	// Document
	// ------------------------------------------------------------------

	/**
	 * Head: declaration, <rss> and the <channel> header.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return string
	 */
	public function head( array $settings ): string {
		$s = $this->with_defaults( $settings );

		foreach ( array( 'shop_name', 'site_url' ) as $key ) {
			$s[ $key ] = Marketplace_Form::resolve( $s[ $key ] );
		}

		$description = Marketplace_Text::clean( $s['shop_description'] );

		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<rss xmlns:g="http://base.google.com/ns/1.0" version="2.0">' . "\n"
			. "  <channel>\n"
			. '    <title>' . Marketplace_Text::xml_text( $s['shop_name'] ) . "</title>\n"
			. '    <link>' . Marketplace_Text::xml_text( $s['site_url'] ) . "</link>\n"
			. '    <description>' . Marketplace_Text::xml_text( '' !== $description ? $description : $s['shop_name'] ) . "</description>\n";
	}

	/**
	 * The channel has no category list: the document starts with the first item.
	 *
	 * @param array<string,mixed>       $settings Settings.
	 * @param Marketplace_Category_Tree $tree     Unused.
	 * @return string
	 */
	public function document_head( array $settings, Marketplace_Category_Tree $tree ): string {
		return $this->head( $settings );
	}

	/**
	 * Tail.
	 *
	 * @return string
	 */
	public function tail(): string {
		return "  </channel>\n</rss>\n";
	}

	/**
	 * Line that opens an item.
	 *
	 * @return string
	 */
	public function offer_line_prefix(): string {
		return '      <item>';
	}

	/**
	 * Group of an item block (its g:item_group_id).
	 *
	 * @param string $block One item.
	 * @return string
	 */
	public function offer_group_id( string $block ): string {
		return preg_match( '/<g:item_group_id>([^<]*)</', $block, $m ) ? $m[1] : '';
	}

	/**
	 * Labels of the skip reasons.
	 *
	 * @return array<string,string>
	 */
	public function skip_reason_labels(): array {
		return parent::skip_reason_labels() + array(
			'no_link'      => __( 'немає посилання на товар', 'factorial2000-catalog-sync' ),
			'out_of_stock' => __( 'немає в наявності (виключено в налаштуваннях)', 'factorial2000-catalog-sync' ),
		);
	}

	// ------------------------------------------------------------------
	// Units
	// ------------------------------------------------------------------

	/**
	 * Convert one unit to items.
	 *
	 * @param array<string,mixed>       $unit     Unit.
	 * @param Marketplace_Category_Tree $tree     Unused (Google has no category list).
	 * @param array<string,mixed>       $settings Settings.
	 * @return array{xml:string,exported:int,skipped:int,excluded:array<int,string>,used_ids:array<int,string>,reasons:array<string,array{count:int,examples:array<int,string>}>}
	 */
	public function process_unit( array $unit, Marketplace_Category_Tree $tree, array $settings ): array {
		$settings      = $this->with_defaults( $settings );
		$unit          = self::without_sale_prices( $unit, $settings );
		$this->reasons = array();
		$res           = $this->result();

		switch ( $unit['kind'] ?? '' ) {
			case 'group':
				$this->process_group( $res, $unit['parent'] ?? null, (array) ( $unit['children'] ?? array() ), $settings, (array) ( $unit['siblings'] ?? array() ) );
				break;

			case 'lone':
				$lone   = (array) $unit['row'];
				$parent = $unit['parent'] ?? null;
				$this->add_item( $res, $lone, $parent, null, $settings, self::gallery_images( $lone, $parent, array( $lone ), $settings ) );
				break;

			case 'simple':
				$this->add_item( $res, (array) $unit['row'], null, null, $settings );
				break;
		}

		$res['reasons'] = $this->reasons;

		return $res;
	}

	/**
	 * Empty result.
	 *
	 * @return array{xml:string,exported:int,skipped:int,excluded:array<int,string>,used_ids:array<int,string>}
	 */
	private function result(): array {
		return array(
			'xml'      => '',
			'exported' => 0,
			'skipped'  => 0,
			'excluded' => array(),
			'used_ids' => array(),
		);
	}

	/**
	 * Variable product: one item per published variation.
	 *
	 * @param array<string,mixed>              $res          Result (changed).
	 * @param array<string,string>|null        $parent_row   Parent row.
	 * @param array<int, array<string,string>> $raw_children Variation rows.
	 * @param array<string,mixed>              $settings     Settings.
	 * @param array<int, array<string,string>> $siblings     Every variation, also those the filter rules dropped.
	 * @return void
	 */
	private function process_group( array &$res, $parent_row, array $raw_children, array $settings, array $siblings = array() ): void {
		$children = array();

		foreach ( $raw_children as $child ) {
			if ( Prom_Feed::publish_ok( $child, $settings ) ) {
				$children[] = $child;
			}
		}

		if ( ! $children ) {
			return;
		}

		$children  = Prom_Variations::sort_rows_by_id( $children );
		$hints     = array();
		$axis_list = array();

		if ( $parent_row ) {
			$hints     = Prom_Variations::infer_size_hints( $parent_row, $children );
			$axis_list = Prom_Variations::group_variation_axis_list( $parent_row, $children );
		}

		$siblings = $siblings ? $siblings : $raw_children;

		foreach ( $children as $child ) {
			$vid    = Marketplace_Text::clean( $child['ID'] ?? '' );
			$params = array();

			if ( $parent_row ) {
				if ( $axis_list ) {
					$params = Prom_Variations::params_aligned_for_group( $parent_row, $child, $hints[ $vid ] ?? null, $axis_list, false );
				}

				if ( ! $params ) {
					$params = Prom_Variations::params_for_variation( $parent_row, $child, $hints[ $vid ] ?? null );
				}
			}

			$this->add_item( $res, $child, $parent_row, $params, $settings, self::gallery_images( $child, $parent_row, $siblings, $settings ) );
		}
	}

	// ------------------------------------------------------------------
	// Variation pictures
	// ------------------------------------------------------------------

	/**
	 * Attributes the variations are chosen by, as normalized names.
	 *
	 * From the product itself (WooCommerce source); rows without that column (a CSV) name them
	 * through the attributes their variations carry.
	 *
	 * @param array<string,string>             $parent_row Parent row.
	 * @param array<int, array<string,string>> $variations Variation rows.
	 * @return array<string,bool>
	 */
	private static function axis_keys( array $parent_row, array $variations ): array {
		$keys = array();

		if ( isset( $parent_row[ Prom_Characteristics::AXES_COLUMN ] ) ) {
			foreach ( explode( '|', (string) $parent_row[ Prom_Characteristics::AXES_COLUMN ] ) as $name ) {
				$keys[ Prom_Variations::normalized_attr_key( $name ) ] = true;
			}
		} else {
			foreach ( $variations as $row ) {
				foreach ( Prom_Variations::collect_params( $row, true ) as $pair ) {
					$keys[ Prom_Variations::normalized_attr_key( $pair[0] ) ] = true;
				}
			}
		}

		unset( $keys[''] );

		return $keys;
	}

	/**
	 * Whether the product's variations differ by size and nothing else.
	 *
	 * Judged by the options of the product: the variations at hand may be only a part of them
	 * (the others unpublished or dropped by the filter rules), while the gallery shows them all.
	 *
	 * @param array<string,string> $parent_row Parent row.
	 * @param array<string,bool>   $axes       Axes (axis_keys()).
	 * @return bool
	 */
	private static function differ_by_size_only( array $parent_row, array $axes ): bool {
		$options = Prom_Variations::raw_parent_value_by_normalized( $parent_row );

		foreach ( array_keys( $axes ) as $key ) {
			$key = (string) $key;

			// An axis the product row does not list: nothing is known about its options.
			if ( ! isset( $options[ $key ] ) ) {
				return false;
			}

			if ( ! self::is_size( $key, $options[ $key ][0] ) && Prom_Variations::is_multi_choice_value( $options[ $key ][1] ) ) {
				return false;
			}
		}

		return array() !== $axes;
	}

	/**
	 * How a variation looks: its values of every axis but the size.
	 *
	 * @param array<string,string> $row  Variation row.
	 * @param array<string,bool>   $axes Axes (axis_keys()).
	 * @return string
	 */
	private static function look( array $row, array $axes ): string {
		$look = array();

		foreach ( Prom_Variations::collect_params( $row, true ) as $pair ) {
			$key = Prom_Variations::normalized_attr_key( $pair[0] );

			if ( isset( $axes[ $key ] ) && ! self::is_size( $key, $pair[0] ) ) {
				$look[ $key ] = $key . '=' . Marketplace_Text::lower( $pair[1] );
			}
		}

		ksort( $look );

		return implode( '|', $look );
	}

	/**
	 * Pictures of the product gallery a variation may show besides its own.
	 *
	 * @param array<string,string>             $row        Variation row.
	 * @param array<string,string>|null        $parent_row Parent row.
	 * @param array<int, array<string,string>> $siblings   Every known variation of the product.
	 * @param array<string,mixed>              $settings   Settings.
	 * @return array<int,string>
	 */
	private static function gallery_images( array $row, $parent_row, array $siblings, array $settings ): array {
		$mode = (string) $settings['variation_images'];

		if ( ! $parent_row || ! in_array( $mode, array( 'size_only', 'always' ), true ) ) {
			return array();
		}

		$axes = self::axis_keys( $parent_row, $siblings );

		if ( 'size_only' === $mode && ! self::differ_by_size_only( $parent_row, $axes ) ) {
			return array();
		}

		$look   = self::look( $row, $axes );
		$others = array();

		foreach ( $siblings as $sibling ) {
			if ( self::look( $sibling, $axes ) !== $look ) {
				$others = array_merge( $others, Marketplace_Text::parse_image_list( $sibling['Images'] ?? '', 1 ) );
			}
		}

		return array_values( array_diff( Marketplace_Text::parse_image_list( $parent_row['Images'] ?? '', PHP_INT_MAX ), $others ) );
	}

	/**
	 * Feed language.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return string "ru" or "uk"
	 */
	private static function feed_language( array $settings ): string {
		return 'ru' === ( $settings['language'] ?? '' ) ? 'ru' : 'uk';
	}

	/**
	 * Attribute pairs of an item: resolved variation values first, then its own, then the parent's.
	 *
	 * @param array<string,string>                 $row        Row.
	 * @param array<string,string>|null            $parent_row Parent row.
	 * @param array<int, array{0:string,1:string}> $params     Resolved variation attributes.
	 * @return array<int, array{0:string,1:string}>
	 */
	private static function attribute_candidates( array $row, $parent_row, array $params ): array {
		$candidates = $params;

		foreach ( Prom_Variations::collect_params( $row, true ) as $pair ) {
			$candidates[] = $pair;
		}

		if ( $parent_row ) {
			foreach ( Prom_Variations::collect_params( $parent_row, true ) as $pair ) {
				$candidates[] = $pair;
			}
		}

		return $candidates;
	}

	/**
	 * Build one item and add it to the result.
	 *
	 * @param array<string,mixed>                       $res        Result (changed).
	 * @param array<string,string>                      $row        Product or variation row.
	 * @param array<string,string>|null                 $parent_row Parent row of a variation.
	 * @param array<int, array{0:string,1:string}>|null $params     Resolved variation attributes.
	 * @param array<string,mixed>                       $settings   Settings.
	 * @param array<int,string>                         $gallery    Pictures of the product gallery to add.
	 * @return void
	 */
	private function add_item( array &$res, array $row, $parent_row, $params, array $settings, array $gallery = array() ): void {
		if ( ! Prom_Feed::publish_ok( $row, $settings ) ) {
			$this->skip( $res, 'unpublished', $row, $parent_row );

			return;
		}

		list( $item, $reason ) = $this->compose_item( $row, $parent_row, null === $params ? array() : $params, $settings, $gallery );

		if ( null === $item ) {
			$this->skip( $res, $reason, $row, $parent_row );

			return;
		}

		$res['xml']       .= $item;
		$res['exported']  += 1;
		$res['used_ids'][] = Marketplace_Text::clean( $row['ID'] ?? '' );
	}

	/**
	 * Record why a row was left out.
	 *
	 * @param array<string,mixed>       $res        Result (changed).
	 * @param string                    $reason     Reason key.
	 * @param array<string,string>      $row        Row.
	 * @param array<string,string>|null $parent_row Parent row.
	 * @return void
	 */
	private function skip( array &$res, string $reason, array $row, $parent_row ): void {
		$res['skipped'] += 1;
		$label           = '';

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
					'count'    => 1,
					'examples' => '' !== $label ? array( $label ) : array(),
				),
			)
		);
	}

	// ------------------------------------------------------------------
	// Item
	// ------------------------------------------------------------------

	/**
	 * XML of one item, or the skip reason when the product cannot be listed.
	 *
	 * @param array<string,string>                 $row        Row.
	 * @param array<string,string>|null            $parent_row Parent row of a variation.
	 * @param array<int, array{0:string,1:string}> $params     Resolved variation attributes.
	 * @param array<string,mixed>                  $settings   Settings.
	 * @param array<int,string>                    $gallery    Pictures of the product gallery to add.
	 * @return array{0:?string,1:string} Item XML (null when skipped) and the skip reason.
	 */
	private function compose_item( array $row, $parent_row, array $params, array $settings, array $gallery = array() ): array {
		$lang = self::feed_language( $settings );

		// Name.
		$name_raw = Marketplace_Text::clean( $row['Name'] ?? '' );

		if ( '' === $name_raw && $parent_row ) {
			$name_raw = Marketplace_Text::clean( $parent_row['Name'] ?? '' );
		}

		$title = Marketplace_Text::clean( self::plain_text( self::pick_language( $name_raw, $lang ) ) );

		if ( ! preg_match( '/\p{L}/u', $title ) ) {
			return array( null, 'no_name' );
		}

		// Id.
		$offer_id = Marketplace_Text::clean( $row['ID'] ?? '' );

		if ( '' === $offer_id ) {
			$offer_id = Marketplace_Text::clean( $row['SKU'] ?? '' );
		}

		if ( '' === $offer_id ) {
			return array( null, 'no_id' );
		}

		$prefix = preg_replace( '/[^A-Za-z0-9_\-.]/', '', Marketplace_Form::resolve( $settings['id_prefix'] ) );
		$id     = mb_substr( $prefix . $offer_id, 0, self::MAX_ID );

		// Price.
		list( $price, $regular ) = Prom_Feed::pick_price( $row );
		$price_row               = $row;

		if ( null === $price && $parent_row ) {
			list( $price, $regular ) = Prom_Feed::pick_price( $parent_row );
			$price_row               = $parent_row;
		}

		if ( null === $price || $price <= 0 ) {
			return array( null, 'no_price' );
		}

		// Link.
		$link = self::first_url( $row['Permalink'] ?? '', $parent_row ? ( $parent_row['Permalink'] ?? '' ) : '' );

		if ( '' === $link ) {
			return array( null, 'no_link' );
		}

		// Pictures.
		$images = Marketplace_Text::parse_image_list( $row['Images'] ?? '', 1 + self::MAX_ADDITIONAL_IMAGES );

		if ( ! $images && $parent_row ) {
			// Without a picture of its own it needs one of the product's; more only by the setting.
			$images = Marketplace_Text::parse_image_list( $parent_row['Images'] ?? '', 'never' === $settings['variation_images'] ? 1 + self::MAX_ADDITIONAL_IMAGES : 1 );
		}

		if ( ! $images ) {
			return array( null, 'no_pictures' );
		}

		// A variation has one picture of its own: the rest may come from the product gallery.
		if ( $gallery ) {
			$images = array_slice( array_values( array_unique( array_merge( $images, $gallery ) ) ), 0, 1 + self::MAX_ADDITIONAL_IMAGES );
		}

		// Availability.
		$availability = self::availability( $row );

		if ( 'out_of_stock' === $availability && '1' === (string) $settings['exclude_out_of_stock'] ) {
			return array( null, 'out_of_stock' );
		}

		// Attributes.
		$candidates = self::attribute_candidates( $row, $parent_row, $params );
		$color      = self::color( self::pick_attribute( $candidates, 'color', $lang ) );
		$size       = self::truncate( self::pick_attribute( $candidates, 'size', $lang ), self::MAX_SIZE );
		$material   = self::truncate( self::pick_attribute( $candidates, 'material', $lang ), self::MAX_MATERIAL );
		$pattern    = self::truncate( self::pick_attribute( $candidates, 'pattern', $lang ), self::MAX_PATTERN );
		$name_text  = $title;

		// A variation title must tell the variants apart.
		if ( $parent_row ) {
			foreach ( array( $color, $size ) as $variant ) {
				if ( '' !== $variant && false === mb_stripos( $title, $variant ) ) {
					$title .= ' - ' . $variant;
				}
			}
		}

		$title = self::truncate( $title, self::MAX_TITLE );

		// Description: plain text, never empty.
		$cleanup     = Marketplace_Description_Cleanup::parse_rules( (string) $settings['description_cleanup'] );
		$description = self::description_text( $row, $parent_row, $cleanup, $lang );
		$description = self::truncate( '' !== $description ? $description : $title, self::MAX_DESCRIPTION );

		// Categories.
		$cats = Marketplace_Text::clean( $row['Categories'] ?? '' );

		if ( '' === $cats && $parent_row ) {
			$cats = Marketplace_Text::clean( $parent_row['Categories'] ?? '' );
		}

		$paths     = Marketplace_Text::parse_category_paths( self::pick_language( $cats, $lang ) );
		$deepest   = $paths ? $paths[ count( $paths ) - 1 ] : array();
		$path_text = implode( ' > ', $deepest );

		$gender = self::gender( self::pick_attribute( $candidates, 'gender', $lang ), $name_text, $path_text, (string) $settings['gender'], self::attribute_values( $candidates, self::GENDER_KEYS, $lang ) );

		// Identifiers.
		$brand = self::brand( $row, $parent_row, $settings );
		$gtin  = self::valid_gtin( $row['GTIN, UPC, EAN, or ISBN'] ?? '' );
		$mpn   = mb_substr( Prom_Feed::extract_mpn( $row, $parent_row ), 0, self::MAX_MPN );

		// Money.
		$currency = strtoupper( Marketplace_Form::resolve( $settings['currency'] ) );
		$fmt      = static function ( float $value ) use ( $currency ): string {
			return number_format( $value, 2, '.', '' ) . ' ' . $currency;
		};

		$group_id = $parent_row ? Marketplace_Text::clean( $parent_row['ID'] ?? '' ) : '';
		$ind      = '        ';
		$xml      = "      <item>\n";
		$xml     .= self::tag( $ind, 'g:id', $id );
		$xml     .= self::tag( $ind, 'g:title', $title );
		$xml     .= self::tag( $ind, 'g:description', $description );

		if ( '' !== $group_id ) {
			$xml .= self::tag( $ind, 'g:item_group_id', mb_substr( $group_id, 0, self::MAX_ID ) );
		}

		$xml .= self::tag( $ind, 'link', $link );

		if ( '' !== $path_text ) {
			$xml .= self::tag( $ind, 'g:product_type', mb_substr( $path_text, 0, self::MAX_PRODUCT_TYPE ) );
		}

		$google_category = $this->google_category( $path_text, $settings );

		if ( '' !== $google_category ) {
			$xml .= self::tag( $ind, 'g:google_product_category', $google_category );
		}

		$xml .= self::tag( $ind, 'g:image_link', $images[0] );
		$xml .= self::tag( $ind, 'g:condition', 'new' );
		$xml .= self::tag( $ind, 'g:availability', $availability );

		// g:price is the regular price; g:sale_price only while the product is really discounted.
		if ( null !== $regular && $regular > $price ) {
			$xml .= self::tag( $ind, 'g:price', $fmt( $regular ) );
			$xml .= self::tag( $ind, 'g:sale_price', $fmt( $price ) );

			$sale_dates = '1' === (string) $settings['sale_dates'] ? self::sale_dates( $price_row ) : '';

			if ( '' !== $sale_dates ) {
				$xml .= self::tag( $ind, 'g:sale_price_effective_date', $sale_dates );
			}
		} else {
			$xml .= self::tag( $ind, 'g:price', $fmt( $price ) );
		}

		if ( '' !== $gtin ) {
			$xml .= self::tag( $ind, 'g:gtin', $gtin );
		}

		if ( '' !== $mpn ) {
			$xml .= self::tag( $ind, 'g:mpn', $mpn );
		}

		if ( '' !== $brand ) {
			$xml .= self::tag( $ind, 'g:brand', $brand );
		}

		// A variation URL carries the chosen attributes: the product page is its canonical.
		$canonical = $parent_row ? self::first_url( $parent_row['Permalink'] ?? '', '' ) : '';

		if ( '' !== $canonical && $canonical !== $link ) {
			$xml .= self::tag( $ind, 'g:canonical_link', $canonical );
		}

		foreach ( array_slice( $images, 1, self::MAX_ADDITIONAL_IMAGES ) as $url ) {
			$xml .= self::tag( $ind, 'g:additional_image_link', $url );
		}

		// Google treats the identifiers as present unless told otherwise.
		if ( '' === $gtin && '' === $mpn ) {
			$xml .= self::tag( $ind, 'g:identifier_exists', 'no' );
		}

		if ( '' !== $color ) {
			$xml .= self::tag( $ind, 'g:color', $color );
		}

		if ( '' !== $size ) {
			$xml .= self::tag( $ind, 'g:size', $size );
		}

		if ( '' !== $gender ) {
			$xml .= self::tag( $ind, 'g:gender', $gender );
		}

		$age_group = (string) $settings['age_group'];

		if ( in_array( $age_group, array( 'newborn', 'infant', 'toddler', 'kids', 'adult' ), true ) ) {
			$xml .= self::tag( $ind, 'g:age_group', $age_group );
		}

		if ( '' !== $material ) {
			$xml .= self::tag( $ind, 'g:material', $material );
		}

		if ( '' !== $pattern ) {
			$xml .= self::tag( $ind, 'g:pattern', $pattern );
		}

		$details = '1' === (string) $settings['product_details'] ? self::product_details( $row, $parent_row, $params, $lang, '' !== $material, '' !== $pattern ) : array();

		foreach ( $details as $detail ) {
			$xml .= $ind . "<g:product_detail>\n";
			$xml .= self::tag( $ind . '  ', 'g:section_name', 'Характеристики' );
			$xml .= self::tag( $ind . '  ', 'g:attribute_name', $detail[0] );
			$xml .= self::tag( $ind . '  ', 'g:attribute_value', $detail[1] );
			$xml .= $ind . "</g:product_detail>\n";
		}

		return array( $xml . "      </item>\n", '' );
	}

	/**
	 * Plain-text description: the first of own, own short, parent's, parent's short.
	 *
	 * One the cleanup rules leave empty gives way to the next.
	 *
	 * @param array<string,string>                        $row        Row.
	 * @param array<string,string>|null                   $parent_row Parent row.
	 * @param array<int, array{type:string,value:string}> $cleanup    Cleanup rules.
	 * @param string                                      $lang       Feed language.
	 * @return string
	 */
	private static function description_text( array $row, $parent_row, array $cleanup, string $lang ): string {
		foreach ( array_filter( array( $row, $parent_row ) ) as $source ) {
			foreach ( array( 'Description', 'Short description' ) as $column ) {
				$raw = Prom_Feed::pick_raw_description( array( 'Description' => $source[ $column ] ?? '' ), null );

				if ( '' === $raw ) {
					continue;
				}

				$text = self::plain_text( Marketplace_Description_Cleanup::apply( self::pick_language( $raw, $lang ), $cleanup ) );

				if ( '' !== $text || ! $cleanup ) {
					return $text;
				}
			}
		}

		return '';
	}

	/**
	 * Product details: visible attributes that have no field of their own.
	 *
	 * The product's (or parent's) visible attributes, then the values the variation is chosen by.
	 * Colour, size, gender and brand are left out, so are the options the variations are chosen
	 * from. Material and pattern are left out only when the item has them in their own field:
	 * a list ("Бавовна, Поліестер") does not fit there.
	 *
	 * @param array<string,string>                 $row        Row.
	 * @param array<string,string>|null            $parent_row Parent row.
	 * @param array<int, array{0:string,1:string}> $params     Resolved variation attributes.
	 * @param string                               $lang       Feed language.
	 * @param bool                                 $has_material Whether the item has g:material.
	 * @param bool                                 $has_pattern  Whether the item has g:pattern.
	 * @return array<int, array{0:string,1:string}> Name and value pairs.
	 */
	public static function product_details( array $row, $parent_row, array $params, string $lang, bool $has_material = true, bool $has_pattern = true ): array {
		$pairs = Prom_Variations::collect_params( $row, false );
		$axes  = $parent_row ? self::axis_keys( $parent_row, array( $row ) ) : array();

		if ( $parent_row ) {
			$pairs = array_merge( Prom_Variations::collect_params( $parent_row, false ), $pairs, $params );
		}

		$out  = array();
		$seen = array();

		foreach ( $pairs as $pair ) {
			$axis = isset( $axes[ Prom_Variations::normalized_attr_key( (string) $pair[0] ) ] );
			$name = Marketplace_Text::clean( self::plain_text( self::pick_language( (string) $pair[0], $lang ) ) );
			$nk   = Prom_Variations::normalized_attr_key( $name );

			if ( '' === $name || isset( $seen[ $nk ] ) ) {
				continue;
			}

			$mapped = Prom_Variations::is_color_related_axis( $nk, $name )
				|| self::is_size( $nk, $name )
				|| ( $has_material && in_array( $nk, self::MATERIAL_KEYS, true ) )
				|| ( $has_pattern && in_array( $nk, self::PATTERN_KEYS, true ) )
				|| in_array( $nk, self::GENDER_KEYS, true )
				|| in_array( $nk, self::BRAND_KEYS, true );

			if ( $mapped ) {
				continue;
			}

			$value = Marketplace_Text::clean( self::plain_text( self::pick_language( (string) $pair[1], $lang ) ) );

			// The options of an axis are the choice among variations, not this item's value.
			if ( '' === $value || ( $axis && Prom_Variations::is_multi_choice_value( $value ) ) ) {
				continue;
			}

			$seen[ $nk ] = true;
			$out[]       = array( self::truncate( $name, self::MAX_DETAIL_NAME ), self::truncate( str_replace( '\\,', ',', $value ), self::MAX_DETAIL_VALUE ) );

			if ( count( $out ) >= self::MAX_PRODUCT_DETAILS ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Sale price effective date (g:sale_price_effective_date) of a scheduled sale: "start/end", ISO 8601.
	 *
	 * Google needs both ends: a sale without an end date is not sent; one without a start date starts today.
	 *
	 * @param array<string,string> $row Row the price comes from.
	 * @return string
	 */
	public static function sale_dates( array $row ): string {
		$to   = Marketplace_Text::clean( $row['Sale price dates to'] ?? '' );
		$ends = '' !== $to ? date_create_immutable( $to ) : false;

		if ( ! $ends ) {
			return '';
		}

		$from   = Marketplace_Text::clean( $row['Sale price dates from'] ?? '' );
		$starts = '' !== $from ? date_create_immutable( $from ) : false;

		// Midnight, not this minute: builds of one day give the same file.
		if ( ! $starts ) {
			$starts = ( new \DateTimeImmutable( 'now', $ends->getTimezone() ) )->setTime( 0, 0 );
		}

		return $starts < $ends ? $starts->format( 'Y-m-d\TH:i:sP' ) . '/' . $ends->format( 'Y-m-d\TH:i:sP' ) : '';
	}

	/**
	 * One element line.
	 *
	 * @param string $indent Indent.
	 * @param string $name   Element name.
	 * @param string $value  Text.
	 * @return string
	 */
	private static function tag( string $indent, string $name, string $value ): string {
		return $indent . '<' . $name . '>' . Marketplace_Text::xml_text( $value ) . '</' . $name . ">\n";
	}

	// ------------------------------------------------------------------
	// Field helpers
	// ------------------------------------------------------------------

	/**
	 * Language variant of a possibly translator-tagged text.
	 *
	 * @param string $text Text.
	 * @param string $lang "ru" or "uk".
	 * @return string
	 */
	private static function pick_language( string $text, string $lang ): string {
		list( $main, $ukrainian ) = Prom_Feed::split_languages( $text );

		return 'ru' === $lang ? $main : $ukrainian;
	}

	/**
	 * HTML to plain text: tags dropped, entities decoded, white space collapsed.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain_text( $html ): string {
		$html = (string) preg_replace( '/<!--.*?-->/su', '', (string) $html );
		$html = strip_shortcodes( $html );
		$html = (string) preg_replace( '~<(?:/(?:p|div|li|ul|ol|h[1-6]|tr|table)|br\s*/?)\s*>~iu', ' ', $html );
		$text = html_entity_decode( Marketplace_Text::strip_tags_to_space( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xC2\xA0", ' ', $text );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Cut a text to a number of characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function truncate( string $text, int $max ): string {
		return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max ) ) : $text;
	}

	/**
	 * First well-formed http(s) URL.
	 *
	 * @param string $first  Preferred URL.
	 * @param string $second Fallback URL.
	 * @return string
	 */
	private static function first_url( $first, $second ): string {
		foreach ( array( $first, $second ) as $url ) {
			$url = Marketplace_Text::clean( $url );

			if ( preg_match( '#^https?://#i', $url ) ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Google availability of a row.
	 *
	 * @param array<string,string> $row Row.
	 * @return string in_stock, backorder or out_of_stock
	 */
	public static function availability( array $row ): string {
		if ( ! Prom_Feed::row_available( $row ) ) {
			return 'out_of_stock';
		}

		$count    = Marketplace_Text::parse_float( $row['Stock'] ?? '' );
		$in_stock = Marketplace_Text::parse_bool( $row['In stock?'] ?? '' );

		// Purchasable only because backorders are allowed.
		return ( ! $in_stock && ( null === $count || $count <= 0 ) ) ? 'backorder' : 'in_stock';
	}

	/**
	 * Brand: the product's own, else the default; placeholders are dropped.
	 *
	 * @param array<string,string>      $row        Row.
	 * @param array<string,string>|null $parent_row Parent row.
	 * @param array<string,mixed>       $settings   Settings.
	 * @return string
	 */
	private static function brand( array $row, $parent_row, array $settings ): string {
		$own = self::single_brand( self::own_brand( $row, $parent_row ), (string) ( $settings['preferred_brands'] ?? '' ) );

		foreach ( array( $own, Marketplace_Text::clean( Marketplace_Form::resolve( $settings['default_brand'] ?? '' ) ) ) as $brand ) {
			$brand = Marketplace_Text::clean( $brand );

			if ( '' !== $brand && ! in_array( Marketplace_Text::lower( $brand ), self::PLACEHOLDER_BRANDS, true ) ) {
				return mb_substr( $brand, 0, self::MAX_BRAND );
			}
		}

		return '';
	}

	/**
	 * Brand cell of a product: the brand taxonomy or attribute, by any of the names in BRAND_KEYS.
	 *
	 * @param array<string,string>      $row        Row.
	 * @param array<string,string>|null $parent_row Parent row.
	 * @return string
	 */
	private static function own_brand( array $row, $parent_row ): string {
		$vendor = Prom_Feed::extract_vendor( $row, $parent_row );

		if ( '' !== $vendor ) {
			return $vendor;
		}

		foreach ( self::attribute_candidates( $row, $parent_row, array() ) as $pair ) {
			if ( in_array( Prom_Variations::normalized_attr_key( $pair[0] ), self::BRAND_KEYS, true ) ) {
				return $pair[1];
			}
		}

		return '';
	}

	/**
	 * One brand out of a list: Google takes a single brand per product.
	 *
	 * Placeholders are dropped, then the first preferred brand the product has wins,
	 * else its first brand. Commas escaped as "\," belong to the brand name.
	 *
	 * @param string $value     Brand cell, may hold several brands separated by commas.
	 * @param string $preferred Preferred brands, comma-separated.
	 * @return string
	 */
	public static function single_brand( string $value, string $preferred ): string {
		$brands = array();

		foreach ( Marketplace_Text::split_escaped( $value ) as $part ) {
			if ( ! in_array( Marketplace_Text::lower( $part ), self::PLACEHOLDER_BRANDS, true ) ) {
				$brands[] = $part;
			}
		}

		if ( ! $brands ) {
			return '';
		}

		foreach ( Marketplace_Text::split_escaped( $preferred ) as $wanted ) {
			foreach ( $brands as $brand ) {
				if ( Marketplace_Text::lower( $brand ) === Marketplace_Text::lower( $wanted ) ) {
					return $brand;
				}
			}
		}

		return $brands[0];
	}

	/**
	 * GTIN when it is 8, 12, 13 or 14 digits with a valid GS1 check digit.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function valid_gtin( $value ): string {
		$digits = (string) preg_replace( '/\D+/', '', (string) $value );
		$length = strlen( $digits );

		if ( ! in_array( $length, array( 8, 12, 13, 14 ), true ) ) {
			return '';
		}

		$sum = 0;

		for ( $i = 0; $i < $length - 1; $i++ ) {
			$digit = (int) $digits[ $length - 2 - $i ];
			$sum  += $digit * ( 0 === $i % 2 ? 3 : 1 );
		}

		return ( ( 10 - $sum % 10 ) % 10 ) === (int) $digits[ $length - 1 ] ? $digits : '';
	}

	/**
	 * Whether an attribute is a size.
	 *
	 * Prom's rule takes every name with "взуття" for a size, which is only right when nothing
	 * else is said: "Взуття EU" is one, "Вид взуття" and "Матеріал взуття" are not.
	 *
	 * @param string $nk   Normalized name.
	 * @param string $name Name.
	 * @return bool
	 */
	private static function is_size( string $nk, string $name ): bool {
		if ( ! Prom_Variations::is_size_related_axis( $nk, $name ) ) {
			return false;
		}

		return 1 === preg_match( '/розмір|розмер|размер|razmer|size/u', $nk )
			|| 1 === preg_match( '/^(?:взуття|обуви|обувь|eu|us|uk|ua|cm|см|євро|евро|номер|[^\p{L}])+$/u', $nk );
	}

	/**
	 * Value of one kind of attribute among name/value pairs; the first single-valued match.
	 *
	 * @param array<int, array{0:string,1:string}> $pairs Attribute name/value pairs.
	 * @param string                               $kind  color, size, material, pattern or gender.
	 * @param string                               $lang  Feed language.
	 * @return string
	 */
	private static function pick_attribute( array $pairs, string $kind, string $lang ): string {
		foreach ( $pairs as $pair ) {
			$name = (string) $pair[0];
			$nk   = Prom_Variations::normalized_attr_key( $name );

			switch ( $kind ) {
				case 'color':
					$match = Prom_Variations::is_color_related_axis( $nk, $name );
					break;

				case 'size':
					$match = self::is_size( $nk, $name );
					break;

				case 'material':
					$match = in_array( $nk, self::MATERIAL_KEYS, true );
					break;

				case 'pattern':
					$match = in_array( $nk, self::PATTERN_KEYS, true );
					break;

				default:
					$match = in_array( $nk, self::GENDER_KEYS, true );
			}

			if ( ! $match ) {
				continue;
			}

			$value = Marketplace_Text::clean( self::pick_language( (string) $pair[1], $lang ) );

			// A list of values is a choice among variations, not the value of this item.
			if ( '' === $value || Prom_Variations::is_multi_choice_value( $value ) ) {
				continue;
			}

			return $value;
		}

		return '';
	}

	/**
	 * Colour in Google's form: at most 40 characters per colour, no hex codes or bare numbers.
	 *
	 * @param string $value Raw colour.
	 * @return string
	 */
	private static function color( string $value ): string {
		$parts = array();

		foreach ( (array) preg_split( '#\s*/\s*#u', $value ) as $part ) {
			$part = Marketplace_Text::clean( $part );

			$is_hex_code = 1 === preg_match( '/^#[0-9a-f]{3,8}$/i', $part );

			if ( '' === $part || $is_hex_code || ctype_digit( $part ) ) {
				continue;
			}

			$parts[] = self::truncate( $part, self::MAX_COLOR_PART );
		}

		return self::truncate( implode( '/', array_slice( $parts, 0, 3 ) ), self::MAX_COLOR );
	}

	/**
	 * Values of the attributes with the given names, lists included.
	 *
	 * @param array<int, array{0:string,1:string}> $pairs Attribute name/value pairs.
	 * @param array<int,string>                    $keys  Normalized names.
	 * @param string                               $lang  Feed language.
	 * @return string
	 */
	private static function attribute_values( array $pairs, array $keys, string $lang ): string {
		$values = array();

		foreach ( $pairs as $pair ) {
			if ( in_array( Prom_Variations::normalized_attr_key( (string) $pair[0] ), $keys, true ) ) {
				$values[] = self::pick_language( (string) $pair[1], $lang );
			}
		}

		return implode( '|', $values );
	}

	/**
	 * Gender: from the product attribute when it can be read, else the setting. The "auto"
	 * setting reads an attribute with several values, then the name, then the category.
	 *
	 * @param string $attribute Attribute value ('' when it lists several).
	 * @param string $name      Product name.
	 * @param string $category  Category path.
	 * @param string $setting   Setting: '', auto, male, female or unisex.
	 * @param string $listed    Every value of the attribute.
	 * @return string male, female, unisex or ''
	 */
	public static function gender( string $attribute, string $name, string $category, string $setting, string $listed = '' ): string {
		$gender = self::gender_from_attribute( $attribute );

		if ( '' !== $gender ) {
			return $gender;
		}

		if ( self::GENDER_AUTO !== $setting ) {
			return in_array( $setting, array( 'male', 'female', 'unisex' ), true ) ? $setting : '';
		}

		$found = array();

		foreach ( Prom_Variations::split_param_tokens( $listed ) as $value ) {
			$found[] = self::has_word( $value, self::UNISEX_WORDS ) ? 'unisex' : self::gender_from_attribute( $value );
		}

		$found = array_values( array_unique( array_filter( $found ) ) );

		if ( $found ) {
			return 1 === count( $found ) ? $found[0] : 'unisex';
		}

		$gender = self::gender_from_text( $name );

		if ( '' !== $gender ) {
			return $gender;
		}

		// A category for both ("Чоловічий та жіночий одяг") says nothing about one product.
		$gender = self::gender_from_text( $category );

		return 'unisex' === $gender && ! self::has_word( $category, self::UNISEX_WORDS ) ? '' : $gender;
	}

	/**
	 * Gender a text names; both at once is unisex.
	 *
	 * @param string $text Text.
	 * @return string male, female, unisex or ''
	 */
	private static function gender_from_text( string $text ): string {
		$female = self::has_word( $text, self::FEMALE_WORDS );
		$male   = self::has_word( $text, self::MALE_WORDS );

		if ( ( $female && $male ) || self::has_word( $text, self::UNISEX_WORDS ) ) {
			return 'unisex';
		}

		if ( $female ) {
			return 'female';
		}

		return $male ? 'male' : '';
	}

	/**
	 * Whether a text has one of the word stems.
	 *
	 * @param string            $text  Text.
	 * @param array<int,string> $words Stems, lower case.
	 * @return bool
	 */
	private static function has_word( string $text, array $words ): bool {
		$text = Marketplace_Text::lower( $text );

		foreach ( $words as $word ) {
			if ( false !== strpos( $text, $word ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Gender from the product attribute.
	 *
	 * @param string $attribute Attribute value.
	 * @return string male, female, unisex or ''
	 */
	private static function gender_from_attribute( string $attribute ): string {
		$value = Marketplace_Text::lower( $attribute );

		if ( '' !== $value ) {
			if ( false !== strpos( $value, 'уніс' ) || false !== strpos( $value, 'unisex' ) ) {
				return 'unisex';
			}

			if ( false !== strpos( $value, 'жін' ) || false !== strpos( $value, 'жен' ) || 'female' === $value ) {
				return 'female';
			}

			if ( false !== strpos( $value, 'чолов' ) || false !== strpos( $value, 'муж' ) || 'male' === $value ) {
				return 'male';
			}
		}

		return '';
	}

	/**
	 * Google category of a product: the first matching rule, else the default.
	 *
	 * A number that is not in Google's taxonomy is never sent. A rule with such a number
	 * counts as a rule without a value: it is passed over and the search goes on with the
	 * next matching rule, exactly as parse_pairs() already treats "path=" lines. Rules go
	 * from narrow to broad ("gear>lamps", then "gear"), so the next match is normally the
	 * parent category: less exact but true. Jumping straight to the default would be
	 * worse, because the default describes the shop as a whole and can be a different
	 * kind of goods. An unknown default is left out, and Google picks the category itself.
	 *
	 * @param string              $path     Category path "A > B".
	 * @param array<string,mixed> $settings Settings.
	 * @return string
	 */
	private function google_category( string $path, array $settings ): string {
		$normalize = static function ( string $text ): string {
			return (string) preg_replace( '/\s*>\s*/u', '>', Marketplace_Text::lower( Marketplace_Text::clean( $text ) ) );
		};

		$haystack = $normalize( $path );

		if ( '' !== $haystack ) {
			foreach ( self::parse_pairs( (string) $settings['google_category_rules'] ) as $part => $category ) {
				$needle = $normalize( (string) $part );

				if ( '' !== $needle && false !== strpos( $haystack, $needle ) && Google_Taxonomy::is_sendable( $category ) ) {
					return $category;
				}
			}
		}

		$default = Marketplace_Text::clean( $settings['google_category'] );

		return Google_Taxonomy::is_sendable( $default ) ? $default : '';
	}
}
