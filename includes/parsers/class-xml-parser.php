<?php

namespace F2000CS;

use Exception;
use XMLReader;
use SimpleXMLElement;
use WC_Product_Variable;

defined( 'ABSPATH' ) || exit;

/**
 * Class XML_Parser
 *
 * Imports products from an XML file into WooCommerce.
 * Optimized for weak hosting use.
 */
class XML_Parser {
	protected string $xml_url;
	protected array $categories            = array(); // Cache for categories
	private array $term_cache              = array(); // Cache for terms
	private array $sku_cache               = array(); // Cache for product SKUs
	private bool $new_category             = false;
	private bool $new_category_subcats     = false;
	private bool $import_stock_qty         = false; // Import <quantity>/<qty_stock> and enable stock management (Pro).
	private bool $in_stock_only            = false; // Skip offers that are out of stock.
	private ?int $new_arrivals_term_id     = null; // Cache for the "Новинки" term ID.
	private array $new_category_term_cache = array(); // Cache for terms nested under "Новинки".
	protected string $sku_prefix           = '';
	protected array $currencies            = array(); // Cache for currency rates (id => rate)
	protected string $product_status       = 'publish'; // post_status of new products (variations are always published).

	/**
	 * XML_Parser constructor.
	 *
	 * @param string $file_path Path to the XML file.
	 * @param bool   $new_category Whether to add new products to "New" category.
	 * @param string $sku_prefix Prefix to add to SKU values.
	 * @param bool   $new_category_subcats Whether the feed's own categories should be nested
	 *                                     under "Новинки" as subcategories (only relevant when
	 *                                     $new_category is true).
	 * @param bool   $import_stock_qty Whether to import the stock quantity from the XML.
	 * @param bool   $in_stock_only Import only offers that are in stock (a variable product
	 *                              gets only its in-stock variations).
	 */
	public function __construct( string $file_path, bool $new_category, string $sku_prefix = '', bool $new_category_subcats = false, bool $import_stock_qty = false, bool $in_stock_only = false ) {
		$this->xml_url              = $file_path;
		$this->new_category         = $new_category;
		$this->sku_prefix           = $sku_prefix;
		$this->new_category_subcats = $new_category_subcats;
		$this->import_stock_qty     = $import_stock_qty;
		$this->in_stock_only        = $in_stock_only;
	}

	/**
	 * Status of the products this parser creates ('publish', 'private' or 'draft').
	 *
	 * New variations of an existing product are always published: they show only
	 * under their parent, which keeps its own status.
	 *
	 * @param string $status Post status.
	 * @return void
	 */
	public function set_product_status( string $status ): void {
		$this->product_status = in_array( $status, array( 'publish', 'private', 'draft' ), true ) ? $status : 'publish';
	}

	/**
	 * Hook to adjust offer data right after it is read from the feed (prices etc.).
	 *
	 * @param array $offer_data Offer data from extract_offer_data().
	 * @return array
	 */
	protected function prepare_offer_data( array $offer_data ): array {
		return $offer_data;
	}

	/**
	 * What already exists on the site for the given offers.
	 *
	 * @param string[] $skus Offer SKUs without prefix.
	 * @return array<string,array{id:int,kind:string,parent:int}> SKU => id, kind
	 *         ('simple', 'variable' or 'variation') and parent id (variations only).
	 */
	protected function lookup_existing( array $skus ): array {
		$skus = array_values( array_unique( array_map( 'strval', $skus ) ) );
		if ( empty( $skus ) ) {
			return array();
		}

		$existing = array();

		foreach ( $this->get_product_ids_by_skus( $skus ) as $sku => $id ) {
			$id = (int) $id;

			if ( 'product_variation' === get_post_type( $id ) ) {
				$existing[ (string) $sku ] = array(
					'id'     => $id,
					'kind'   => 'variation',
					'parent' => (int) wp_get_post_parent_id( $id ),
				);
				continue;
			}

			$existing[ (string) $sku ] = array(
				'id'     => $id,
				'kind'   => has_term( 'variable', 'product_type', $id ) ? 'variable' : 'simple',
				'parent' => 0,
			);
		}

		return $existing;
	}

	/**
	 * How the missing offers of a feed group must be added to the site.
	 *
	 * - 'variations': the group already is a variable product → add its new offers as variations;
	 * - 'simple':     the group's offers were imported as separate simple products → add the new
	 *                 ones as simple products too (a new variable parent would duplicate them);
	 * - 'new':        nothing of the group is on the site → create a variable product.
	 *
	 * @param string $group_id Group id from the feed.
	 * @param array  $offers   All offers of the group (each with 'sku' without prefix).
	 * @param array  $existing Result of lookup_existing() for these offers.
	 * @return array{mode:string,parent:int}
	 */
	protected function classify_group( string $group_id, array $offers, array $existing ): array {
		$parent = $this->find_group_parent( $group_id, $offers );
		if ( $parent > 0 ) {
			return array(
				'mode'   => 'variations',
				'parent' => $parent,
			);
		}

		$has_simple = false;

		foreach ( $offers as $offer ) {
			$found = $existing[ (string) ( $offer['sku'] ?? '' ) ] ?? null;
			if ( ! $found ) {
				continue;
			}

			if ( 'variation' === $found['kind'] && $found['parent'] > 0 ) {
				return array(
					'mode'   => 'variations',
					'parent' => (int) $found['parent'],
				);
			}

			if ( 'variable' === $found['kind'] ) {
				return array(
					'mode'   => 'variations',
					'parent' => (int) $found['id'],
				);
			}

			$has_simple = true;
		}

		return array(
			'mode'   => $has_simple ? 'simple' : 'new',
			'parent' => 0,
		);
	}

	/**
	 * Add the offers that are not on the site yet as variations of an existing variable product.
	 *
	 * The new values are added to the parent's variation attribute. An offer without a value
	 * for that attribute, or with a value another variation already has, is skipped: it would
	 * make a variation nobody can select.
	 *
	 * @param int   $parent_id Variable product ID.
	 * @param array $offers    Offers of the group (each with 'sku' without prefix).
	 * @return int Number of variations created.
	 */
	protected function add_variations_to_parent( int $parent_id, array $offers ): int {
		$existing = $this->get_product_ids_by_skus( array_map( 'strval', array_column( $offers, 'sku' ) ) );
		$offers   = array_values(
			array_filter(
				$offers,
				static function ( $offer ) use ( $existing ) {
					return ! isset( $existing[ (string) ( $offer['sku'] ?? '' ) ] );
				}
			)
		);

		if ( empty( $offers ) ) {
			return 0;
		}

		$product_attributes = get_post_meta( $parent_id, '_product_attributes', true );
		$product_attributes = is_array( $product_attributes ) ? $product_attributes : array();

		// Feed attribute name of every variation taxonomy of the parent.
		$variation_attributes = array();
		foreach ( $product_attributes as $taxonomy => $attribute ) {
			if ( empty( $attribute['is_variation'] ) || empty( $attribute['is_taxonomy'] ) ) {
				continue;
			}

			foreach ( $offers as $offer ) {
				foreach ( array_keys( (array) ( $offer['attributes'] ?? array() ) ) as $attr_name ) {
					$attr_name = (string) $attr_name;
					// A parent made by an older import may use the transliterated taxonomy.
					if ( in_array( (string) $taxonomy, array( $this->attribute_taxonomy( $attr_name ), $this->legacy_attribute_taxonomy( $attr_name ) ), true ) ) {
						$variation_attributes[ $attr_name ]              = array();
						$this->attribute_taxonomy_override[ $attr_name ] = (string) $taxonomy;
					}
				}
			}
		}

		try {
			return $this->add_variations_with_attributes( $parent_id, $offers, $variation_attributes );
		} finally {
			$this->attribute_taxonomy_override = array();
		}
	}

	/**
	 * Second half of add_variations_to_parent(), with the parent's taxonomies pinned.
	 *
	 * @param int   $parent_id            Variable product ID.
	 * @param array $offers               New offers of the group.
	 * @param array $variation_attributes Feed attribute name => [] for each variation taxonomy.
	 * @return int Number of variations created.
	 */
	private function add_variations_with_attributes( int $parent_id, array $offers, array $variation_attributes ): int {
		if ( empty( $variation_attributes ) ) {
			f2000cs_log( sprintf( 'Cannot add variations to product #%d: its variation attribute is missing in the new offers', $parent_id ) );
			return 0;
		}

		$taken = $this->taken_variation_values( $parent_id, $variation_attributes );
		$valid = array();

		foreach ( $offers as $offer ) {
			$key = array();

			foreach ( array_keys( $variation_attributes ) as $attr_name ) {
				$value = (string) ( $offer['attributes'][ $attr_name ] ?? '' );
				if ( '' === $value ) {
					f2000cs_log( sprintf( 'Skipping new variation %s of product #%d: no "%s" value', (string) $offer['sku'], $parent_id, $attr_name ) );
					continue 2;
				}
				// Variations store the term slug; a value without a term cannot be taken yet.
				$term  = $this->find_attribute_term( $value, $this->attribute_taxonomy( (string) $attr_name ) );
				$key[] = $term ? (string) $term->slug : "\0new:" . $value;
			}

			$key = implode( '|', $key );
			if ( isset( $taken[ $key ] ) ) {
				f2000cs_log( sprintf( 'Skipping new variation %s of product #%d: another variation has the same value', (string) $offer['sku'], $parent_id ) );
				continue;
			}

			$taken[ $key ] = true;
			$valid[]       = $offer;

			foreach ( array_keys( $variation_attributes ) as $attr_name ) {
				$variation_attributes[ $attr_name ][] = (string) $offer['attributes'][ $attr_name ];
			}
		}

		if ( empty( $valid ) ) {
			return 0;
		}

		foreach ( $variation_attributes as $attr_name => $values ) {
			$taxonomy = $this->ensure_attribute_taxonomy( $attr_name );
			$term_ids = array();

			foreach ( array_unique( $values ) as $value ) {
				$term = $this->attribute_term( (string) $value, $taxonomy );
				if ( $term ) {
					$term_ids[] = (int) $term->term_id;
				}
			}

			if ( $term_ids ) {
				wp_set_object_terms( $parent_id, $term_ids, $taxonomy, true );
			}
		}

		$created = $this->create_product_variations( $parent_id, $valid, $variation_attributes );

		if ( $created > 0 ) {
			f2000cs_log( sprintf( 'Added %d new variation(s) to product #%d', $created, $parent_id ) );

			// New in-stock children can bring an out-of-stock parent back on sale.
			if ( class_exists( '\WC_Product_Variable' ) ) {
				\WC_Product_Variable::sync( $parent_id );
			}

			Page_Cache::mark_changed( (int) $parent_id );
		}

		return $created;
	}

	/**
	 * Attribute value combinations (slugs joined with "|") the parent's variations already use.
	 *
	 * @param int   $parent_id            Variable product ID.
	 * @param array $variation_attributes Feed attribute name => values.
	 * @return array<string,bool>
	 */
	protected function taken_variation_values( int $parent_id, array $variation_attributes ): array {
		global $wpdb;

		$keys = array();
		foreach ( array_keys( $variation_attributes ) as $attr_name ) {
			$keys[] = 'attribute_' . $this->attribute_taxonomy( (string) $attr_name );
		}

		$taken = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh read of the parent's children.
		$children = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' AND post_status IN ('publish','private')",
				$parent_id
			)
		);

		foreach ( (array) $children as $child_id ) {
			$key = array();
			foreach ( $keys as $meta_key ) {
				$key[] = (string) get_post_meta( (int) $child_id, $meta_key, true );
			}
			$taken[ implode( '|', $key ) ] = true;
		}

		return $taken;
	}

	/**
	 * Russian (and alternative) feed parameter names => Ukrainian attribute label.
	 *
	 * Feeds like Vik-Tailor name their params in Russian ("Размер", "Цвет"); the shop's
	 * attributes carry Ukrainian labels ("Розмір" = pa_size). Without this the import made
	 * a parallel pa_razmer the theme and filters know nothing about.
	 */
	const ATTRIBUTE_LABEL_SYNONYMS = array(
		'размер'               => 'розмір',
		'размеры'              => 'розмір',
		'розміри'              => 'розмір',
		'цвет'                 => 'колір',
		'материал'             => 'матеріал',
		'производитель'        => 'виробник',
		'пол'                  => 'стать',
		'страна производитель' => 'країна виробник',
		'страна-производитель' => 'країна виробник',
		'страна производства'  => 'країна виробник',
		'состав'               => 'склад',
		'международный размер' => 'міжнародний розмір',
		'размер обуви'         => 'розмір взуття',
		'длина'                => 'довжина',
		'утеплитель'           => 'утеплювач',
		'гарантия'             => 'гарантія',
	);

	/**
	 * Language tags of the translator: "[:uk]Колір[:ru]Цвет[:]".
	 */
	const LANGUAGE_TAG_PATTERN = '/\[:[a-z]{2}(?:_[a-z]{2})?\]|\[:\]/i';

	/**
	 * Per-call overrides: feed attribute name => taxonomy (an existing parent's taxonomy).
	 *
	 * @var array<string,string>
	 */
	protected $attribute_taxonomy_override = array();

	/**
	 * Request cache: normalized label => attribute name (without pa_).
	 *
	 * @var array<string,string>|null
	 */
	private $attribute_labels = null;

	/**
	 * Normalize an attribute label for matching: lower case, single spaces, е for ё.
	 *
	 * @param string $label Label.
	 * @return string
	 */
	protected function normalize_attribute_label( string $label ): string {
		$label = mb_strtolower( trim( wp_strip_all_tags( $label ) ) );
		$label = str_replace( 'ё', 'е', $label );

		return (string) preg_replace( '/\s+/u', ' ', $label );
	}

	/**
	 * Existing WooCommerce attributes by every language of their label.
	 *
	 * Read from the table, not wc_get_attribute_taxonomies(): its transient can be stale
	 * right after an attribute was created.
	 *
	 * @return array<string,string> Normalized label => attribute name.
	 */
	protected function attribute_labels(): array {
		if ( null !== $this->attribute_labels ) {
			return $this->attribute_labels;
		}

		global $wpdb;
		$this->attribute_labels = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh attribute list (the WC transient can be stale).
		$rows = $wpdb->get_results( "SELECT attribute_name, attribute_label FROM {$wpdb->prefix}woocommerce_attribute_taxonomies ORDER BY attribute_id ASC" );

		foreach ( (array) $rows as $row ) {
			$name = (string) $row->attribute_name;
			// "[:uk]Колір[:ru]Цвет[:]" matches in either language.
			$parts = preg_split( self::LANGUAGE_TAG_PATTERN, (string) $row->attribute_label );
			foreach ( (array) $parts as $part ) {
				$key = $this->normalize_attribute_label( (string) $part );
				// The oldest attribute wins a shared label.
				if ( '' !== $key && ! isset( $this->attribute_labels[ $key ] ) ) {
					$this->attribute_labels[ $key ] = $name;
				}
			}
		}

		return $this->attribute_labels;
	}

	/**
	 * WooCommerce taxonomy of a feed attribute name.
	 *
	 * An existing attribute is reused when its label matches the name, or the Ukrainian
	 * label the name is a synonym of ("Размер" => "Розмір"); the Ukrainian label is tried
	 * first, so a Russian duplicate made by an older import is not picked. Otherwise
	 * pa_ + transliterated slug (max 32 chars), as before.
	 *
	 * @param string $attr_name Feed attribute name.
	 * @return string
	 */
	protected function attribute_taxonomy( string $attr_name ): string {
		if ( isset( $this->attribute_taxonomy_override[ $attr_name ] ) ) {
			return $this->attribute_taxonomy_override[ $attr_name ];
		}

		$labels = $this->attribute_labels();
		$key    = $this->normalize_attribute_label( $attr_name );

		$candidates = array();
		if ( isset( self::ATTRIBUTE_LABEL_SYNONYMS[ $key ] ) ) {
			$candidates[] = self::ATTRIBUTE_LABEL_SYNONYMS[ $key ];
		}
		$candidates[] = $key;

		foreach ( $candidates as $candidate ) {
			if ( isset( $labels[ $candidate ] ) ) {
				return substr( 'pa_' . $labels[ $candidate ], 0, 32 );
			}
		}

		return $this->legacy_attribute_taxonomy( $attr_name );
	}

	/**
	 * Taxonomy older imports used for a feed attribute name: pa_ + transliterated slug.
	 *
	 * @param string $attr_name Feed attribute name.
	 * @return string
	 */
	protected function legacy_attribute_taxonomy( string $attr_name ): string {
		return substr( 'pa_' . $this->sanitize_for_taxonomy( $attr_name ), 0, 32 );
	}

	/**
	 * Taxonomy of a feed attribute, created and registered for this request when missing.
	 *
	 * @param string $attr_name Feed attribute name.
	 * @return string
	 */
	protected function ensure_attribute_taxonomy( string $attr_name ): string {
		$taxonomy = $this->attribute_taxonomy( $attr_name );

		if ( ! taxonomy_exists( $taxonomy ) ) {
			$this->ensure_global_attribute( $attr_name, substr( $taxonomy, 3 ) );
			register_taxonomy(
				$taxonomy,
				array( 'product' ),
				array(
					'labels'       => array( 'name' => $attr_name ),
					'hierarchical' => false,
					'show_ui'      => true,
					'query_var'    => true,
					'rewrite'      => false,
				)
			);
			$this->attribute_labels = null;
		}

		return $taxonomy;
	}

	/**
	 * Find an attribute term by its name or by the slug the import gives it.
	 *
	 * The name alone is not enough: with the translator active a stored name can be
	 * "[:ru]S[:]", which get_term_by( 'name', 'S' ) never finds. The slug alone is not
	 * enough either: "XL+" and "XL" (or "7½" and "7") share one, so a term found by its
	 * slug counts only when its name, in any language, is the feed value.
	 *
	 * @param string $value    Term name from the feed.
	 * @param string $taxonomy Taxonomy.
	 * @return \WP_Term|null
	 */
	protected function find_attribute_term( string $value, string $taxonomy ) {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		$term = get_term_by( 'name', $value, $taxonomy );
		if ( is_object( $term ) && ! empty( $term->term_id ) ) {
			return $term;
		}

		$slug = $this->sanitize_slug( $value );
		if ( '' !== $slug ) {
			$term = get_term_by( 'slug', $slug, $taxonomy );
			if ( is_object( $term ) && ! empty( $term->term_id ) && $this->term_has_name( $term, $value ) ) {
				return $term;
			}
		}

		// term_exists() matches the slug too, hence the same check.
		$found = term_exists( $value, $taxonomy );
		if ( is_array( $found ) && ! empty( $found['term_id'] ) ) {
			$term = $this->term_object( (int) $found['term_id'], $taxonomy, $value );
			if ( $this->term_has_name( $term, $value ) ) {
				return $term;
			}
		}

		// A tagged name whose slug belongs to another term ("[:uk]XL+[:]" with the slug xl-2).
		if ( f2000cs_translator_active() && function_exists( 'get_terms' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'search'     => $value,
				)
			);

			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( is_object( $term ) && $this->term_has_name( $term, $value ) ) {
					return $term;
				}
			}
		}

		return null;
	}

	/**
	 * Whether a term's name, in any of its languages, is the given value.
	 *
	 * @param object $term  Term.
	 * @param string $value Feed value.
	 * @return bool
	 */
	private function term_has_name( $term, string $value ): bool {
		$want  = $this->normalize_attribute_label( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
		$parts = preg_split( self::LANGUAGE_TAG_PATTERN, html_entity_decode( (string) ( $term->name ?? '' ), ENT_QUOTES, 'UTF-8' ) );

		foreach ( (array) $parts as $part ) {
			if ( '' !== trim( (string) $part ) && $this->normalize_attribute_label( (string) $part ) === $want ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Term of an attribute value, created when missing.
	 *
	 * @param string $value    Term name from the feed.
	 * @param string $taxonomy Taxonomy.
	 * @return \WP_Term|object|null Object with term_id and slug.
	 */
	protected function attribute_term( string $value, string $taxonomy ) {
		$term = $this->find_attribute_term( $value, $taxonomy );
		if ( $term ) {
			return $term;
		}

		$created = $this->insert_term_with_slug( trim( $value ), $taxonomy );
		$term_id = 0;
		if ( is_wp_error( $created ) ) {
			// The translator answers "exists" for a term it found under another language.
			$term_id = 'term_exists' === $created->get_error_code() ? (int) $created->get_error_data() : 0;
		} elseif ( is_array( $created ) ) {
			$term_id = (int) $created['term_id'];
		}

		return $term_id ? $this->term_object( $term_id, $taxonomy, $value ) : null;
	}

	/**
	 * Term by ID, or a minimal stand-in (term_id, slug) when it cannot be loaded.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $value    Feed value (for the slug of the stand-in).
	 * @return object
	 */
	private function term_object( int $term_id, string $taxonomy, string $value ) {
		$term = function_exists( 'get_term' ) ? get_term( $term_id, $taxonomy ) : null;
		if ( is_object( $term ) && ! is_wp_error( $term ) && ! empty( $term->term_id ) ) {
			return $term;
		}

		return (object) array(
			'term_id' => $term_id,
			'slug'    => $this->sanitize_slug( $value ),
		);
	}

	/**
	 * Transliterate Cyrillic (and similar) text to a URL-safe ASCII slug.
	 *
	 * Used for product post_name, category/attribute term slugs, and (with a
	 * shorter max length) WooCommerce attribute taxonomy names.
	 *
	 * @param string $text       Text to sanitize.
	 * @param int    $max_length Max slug length (WC attribute names need <=28).
	 * @return string Sanitized slug.
	 */
	protected function sanitize_slug( $text, int $max_length = 200 ) {
		// Транслітерація кирилиці в латиницю
		$translit = array(
			'а' => 'a',
			'б' => 'b',
			'в' => 'v',
			'г' => 'g',
			'ґ' => 'g',
			'д' => 'd',
			'е' => 'e',
			'є' => 'ie',
			'ж' => 'zh',
			'з' => 'z',
			'и' => 'y',
			'і' => 'i',
			'ї' => 'i',
			'й' => 'i',
			'к' => 'k',
			'л' => 'l',
			'м' => 'm',
			'н' => 'n',
			'о' => 'o',
			'п' => 'p',
			'р' => 'r',
			'с' => 's',
			'т' => 't',
			'у' => 'u',
			'ф' => 'f',
			'х' => 'h',
			'ц' => 'ts',
			'ч' => 'ch',
			'ш' => 'sh',
			'щ' => 'shch',
			'ь' => '',
			'ю' => 'iu',
			'я' => 'ia',
			'А' => 'A',
			'Б' => 'B',
			'В' => 'V',
			'Г' => 'G',
			'Ґ' => 'G',
			'Д' => 'D',
			'Е' => 'E',
			'Є' => 'Ie',
			'Ж' => 'Zh',
			'З' => 'Z',
			'И' => 'Y',
			'І' => 'I',
			'Ї' => 'I',
			'Й' => 'I',
			'К' => 'K',
			'Л' => 'L',
			'М' => 'M',
			'Н' => 'N',
			'О' => 'O',
			'П' => 'P',
			'Р' => 'R',
			'С' => 'S',
			'Т' => 'T',
			'У' => 'U',
			'Ф' => 'F',
			'Х' => 'H',
			'Ц' => 'Ts',
			'Ч' => 'Ch',
			'Ш' => 'Sh',
			'Щ' => 'Shch',
			'Ь' => '',
			'Ю' => 'Iu',
			'Я' => 'Ia',
			'ы' => 'y',
			'э' => 'e',
			'ъ' => '',
			'Ы' => 'Y',
			'Э' => 'E',
			'Ъ' => '',
		);

		$text = strtr( (string) $text, $translit );
		$text = strtolower( $text );
		$text = preg_replace( '/[^a-z0-9_\-]/', '_', $text );
		$text = preg_replace( '/_+/', '_', $text );
		$text = trim( (string) $text, '_' );

		$max_length = max( 1, $max_length );

		return substr( (string) $text, 0, $max_length );
	}

	/**
	 * Sanitize string for WooCommerce attribute taxonomy name (max 28 chars).
	 *
	 * @param string $text Text to sanitize.
	 * @return string Sanitized text.
	 */
	protected function sanitize_for_taxonomy( $text ) {
		return $this->sanitize_slug( $text, 28 );
	}

	/**
	 * Insert a taxonomy term with an explicit transliterated slug.
	 *
	 * @param string               $name     Term name (kept as Cyrillic for display).
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $args     Extra wp_insert_term args (parent, etc.).
	 * @return array|\WP_Error
	 */
	protected function insert_term_with_slug( string $name, string $taxonomy, array $args = array() ) {
		$slug = $this->sanitize_slug( $name );
		if ( '' !== $slug ) {
			$args['slug'] = $slug;
		}

		return wp_insert_term( $name, $taxonomy, $args );
	}

	/**
	 * Ensure WooCommerce global attribute exists in wc table so it appears in admin/UI.
	 * Falls back to direct DB insert if Woo helper is unavailable.
	 *
	 * @param string $attribute_label Human-readable label (e.g., "Колір").
	 * @param string $attribute_slug  Sanitized slug without 'pa_' prefix (e.g., "kolir").
	 * @return void
	 */
	protected function ensure_global_attribute( string $attribute_label, string $attribute_slug ): void {
		global $wpdb;

		if ( empty( $attribute_slug ) ) {
			return;
		}

		// Trim to WC limits
		$attribute_slug = substr( $attribute_slug, 0, 28 );

		$attr_tax_table = $wpdb->prefix . 'woocommerce_attribute_taxonomies';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $attr_tax_table is the internal WC attribute table name (built from $wpdb->prefix), value is bound via prepare().
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT attribute_id FROM {$attr_tax_table} WHERE attribute_name = %s LIMIT 1", $attribute_slug ) );
		if ( $existing ) {
			return;
		}

		// Prefer Woo helper if available
		if ( function_exists( 'wc_create_attribute' ) ) {
			$args = array(
				'name'         => $attribute_label,
				'slug'         => $attribute_slug,
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => false,
			);

			try {
				$attr_id = wc_create_attribute( $args );
				if ( is_wp_error( $attr_id ) ) {
					// Fallback to direct insert.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert into internal WC attribute table; no caching applicable.
					$wpdb->insert(
						$attr_tax_table,
						array(
							'attribute_label'   => $attribute_label,
							'attribute_name'    => $attribute_slug,
							'attribute_type'    => 'select',
							'attribute_orderby' => 'menu_order',
							'attribute_public'  => 0,
						)
					);
				}
			} catch ( Exception $e ) {
				// Fallback to direct insert on any exception.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert into internal WC attribute table; no caching applicable.
				$wpdb->insert(
					$attr_tax_table,
					array(
						'attribute_label'   => $attribute_label,
						'attribute_name'    => $attribute_slug,
						'attribute_type'    => 'select',
						'attribute_orderby' => 'menu_order',
						'attribute_public'  => 0,
					)
				);
			}
		} else {
			// No Woo helper: direct insert.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert into internal WC attribute table; no caching applicable.
			$wpdb->insert(
				$attr_tax_table,
				array(
					'attribute_label'   => $attribute_label,
					'attribute_name'    => $attribute_slug,
					'attribute_type'    => 'select',
					'attribute_orderby' => 'menu_order',
					'attribute_public'  => 0,
				)
			);
		}

		// Clear cached attribute taxonomies so WC registers taxonomy on next init
		delete_transient( 'wc_attribute_taxonomies' );
	}

	/**
	 * Imports products from XML.
	 *
	 * @param int $offset Offset for pagination.
	 * @param int $limit Number of products to import.
	 *
	 * @return array Import results.
	 * @throws Exception If the XML file can't be opened.
	 */
	public function import_products( int $offset = 0, int $limit = 10 ): array {
		Page_Cache::begin_batch();

		try {
			return f2000cs_with_import_language(
				function () use ( $offset, $limit ) {
					return $this->run_import_products( $offset, $limit );
				}
			);
		} finally {
			Page_Cache::end_batch();
		}
	}

	/**
	 * Import one chunk while the cache batch is open.
	 *
	 * @param int $offset Number of offers already processed.
	 * @param int $limit  Number of offers to process in this chunk.
	 * @return array{processed:int,total:int,finished:bool,imported:int}
	 * @throws Exception If the XML file can't be opened.
	 */
	private function run_import_products( int $offset = 0, int $limit = 10 ): array {
		$this->ensure_categories_loaded();

		// Check if variable products import is enabled (from transient during import session)
		$import_variations_transient = get_transient( 'f2000cs_import_variations_temp' );
		$import_variations           = $import_variations_transient === '1';

		$reader = new XMLReader();

		if ( ! $reader->open( $this->xml_url, null, LIBXML_NONET ) ) {
			throw new Exception( 'Failed to open XML file.' );
		}

		// First pass: Group products by group_id
		$simple_products         = array();
		$grouped_products        = array();
		$total_offers            = 0;
		$offers_with_group_id    = 0;
		$offers_without_group_id = 0;

		// Entity warnings (e.g. &nbsp; under an unloaded shops.dtd) are not failures.
		$previous_errors = libxml_use_internal_errors( true );
		$dom             = new \DOMDocument();

		while ( $reader->read() ) {
			if ( $reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'offer' ) {
				continue;
			}

			$offer = f2000cs_reader_element( $reader, $dom );
			if ( null === $offer ) {
				continue;
			}
			++$total_offers;

			$offer_data = $this->prepare_offer_data( $this->extract_offer_data( $offer ) );

			// empty( '0' ) === true in PHP — treat any non-empty string as a real group_id.
			$has_group_id = '' !== trim( (string) $offer_data['group_id'] );

			if ( $import_variations ) {
				// Variable mode: only offers with group_id.
				if ( $has_group_id ) {
					$grouped_products[ $offer_data['group_id'] ][] = $offer_data;
					++$offers_with_group_id;
				} else {
					++$offers_without_group_id;
				}
			} elseif ( ! $has_group_id ) {
				// Simple mode: offers without group_id.
				$simple_products[] = $offer_data;
				++$offers_without_group_id;
			} else {
				// Simple mode: keep grouped offers only to promote single-offer groups to simple.
				$grouped_products[ $offer_data['group_id'] ][] = $offer_data;
				++$offers_with_group_id;
			}
		}

		$reader->close();
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );

		if ( ! $import_variations ) {
			// Promote lone group_id offers to simple; never create variable products in this mode.
			foreach ( $grouped_products as $group_id => $variations ) {
				if ( 1 === count( $variations ) ) {
					$simple_products[] = $variations[0];
				}
			}

			// A group whose offers were imported as separate simple products earlier (one per
			// color, say) gets its new offers as simple products too; variable mode would add a
			// second parent next to them. One lookup for all groups keeps the AJAX steps cheap.
			$multi = array_filter(
				$grouped_products,
				static function ( $variations ) {
					return count( $variations ) > 1;
				}
			);

			if ( $multi ) {
				$existing = $this->lookup_existing( array_merge( ...array_map( fn( $v ) => array_column( $v, 'sku' ), array_values( $multi ) ) ) );

				foreach ( $multi as $group_id => $variations ) {
					if ( ! array_intersect_key( $existing, array_flip( array_map( 'strval', array_column( $variations, 'sku' ) ) ) ) ) {
						continue;
					}

					if ( 'simple' === $this->classify_group( (string) $group_id, $variations, $existing )['mode'] ) {
						foreach ( $variations as $offer_data ) {
							$simple_products[] = $offer_data;
						}
					}
				}
			}
			$grouped_products = array();
		} else {
			// Variable mode: analyze/import only groups with 2+ offers.
			foreach ( $grouped_products as $group_id => $variations ) {
				if ( count( $variations ) < 2 ) {
					unset( $grouped_products[ $group_id ] );
				}
			}
		}

		// Filtered after grouping, so a group keeps its type: an out-of-stock size
		// never turns its in-stock sibling into a separate simple product.
		if ( $this->in_stock_only ) {
			$simple_products = array_values( array_filter( $simple_products, array( $this, 'offer_in_stock' ) ) );

			foreach ( $grouped_products as $group_id => $variations ) {
				$variations = array_values( array_filter( $variations, array( $this, 'offer_in_stock' ) ) );

				if ( $variations ) {
					$grouped_products[ $group_id ] = $variations;
				} else {
					unset( $grouped_products[ $group_id ] );
				}
			}
		}

		// Second pass: Create products.
		$imported       = 0;
		$skipped        = 0;
		$processed      = 0;
		$current_offset = 0;

		if ( $import_variations ) {
			$total_products      = count( $grouped_products );
			$items_to_process    = $grouped_products;
			$process_as_variable = true;
		} else {
			$total_products      = count( $simple_products );
			$items_to_process    = $simple_products;
			$process_as_variable = false;
		}

		if ( $process_as_variable ) {
			foreach ( $items_to_process as $group_id => $variations_data ) {
				if ( $current_offset < $offset ) {
					++$current_offset;
					continue;
				}

				if ( $processed >= $limit ) {
					break;
				}

				$result = $this->import_variable_product( (string) $group_id, $variations_data );
				if ( $result ) {
					++$imported;
				} else {
					++$skipped;
				}

				++$processed;
				++$current_offset;
			}
		} else {
			foreach ( $items_to_process as $offer_data ) {
				if ( $current_offset < $offset ) {
					++$current_offset;
					continue;
				}

				if ( $processed >= $limit ) {
					break;
				}

				$result = $this->import_simple_product( $offer_data );
				if ( $result ) {
					++$imported;
				} else {
					++$skipped;
				}

				++$processed;
				++$current_offset;
			}
		}

		return array(
			'imported'  => $imported,
			'skipped'   => $skipped,
			'processed' => $processed,
			'total'     => $total_products,
			'finished'  => ( $offset + $processed ) >= $total_products,
		);
	}

	/**
	 * Whether an offer is in stock.
	 *
	 * @param array $offer_data Offer data from extract_offer_data().
	 * @return bool
	 */
	protected function offer_in_stock( array $offer_data ): bool {
		return 'instock' === ( $offer_data['available'] ?? '' );
	}

	/**
	 * Load categories from the XML (once) and preload matching term cache.
	 *
	 * @return void
	 */
	protected function ensure_categories_loaded(): void {
		if ( ! empty( $this->categories ) ) {
			return;
		}

		$this->categories = $this->load_categories_from_xml();
		$this->preload_category_terms();

		if ( empty( $this->currencies ) ) {
			$this->currencies = $this->load_currencies_from_xml();
		}
	}

	/**
	 * Extract offer data from SimpleXMLElement.
	 *
	 * @param SimpleXMLElement $offer Offer element.
	 * @return array Offer data.
	 */
	protected function extract_offer_data( $offer ): array {
		$sku      = (string) $offer['id'];
		$group_id = isset( $offer['group_id'] ) ? (string) $offer['group_id'] : '';
		$title    = (string) $offer->name;
		$title_ru = '';

		// With a _ua variant the plain <name>/<description> is the Russian text.
		if ( ! empty( $offer->name_ua ) ) {
			$title_ru = $title;
			$title    = (string) $offer->name_ua;
		}

		$price     = f2000cs_parse_price( (string) $offer->price );
		$old_price = isset( $offer->oldprice ) ? f2000cs_parse_price( (string) $offer->oldprice ) : 0;

		// Apply currency conversion if the offer uses a different currency.
		$store_currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'UAH';
		if ( isset( $offer->currencyId ) ) {
			$offer_currency = (string) $offer->currencyId;
			if ( $offer_currency !== $store_currency && isset( $this->currencies[ $offer_currency ] ) ) {
				$rate = $this->currencies[ $offer_currency ];
				if ( $rate > 0 && $rate !== 1.0 ) {
					$price     = round( $price * $rate, 2 );
					$old_price = round( $old_price * $rate, 2 );
				}
			}
		}
		$desc    = (string) $offer->description;
		$desc_ru = '';

		if ( ! empty( $offer->description_ua ) ) {
			$desc_ru = $desc;
			$desc    = (string) $offer->description_ua;
		}

		// Support multiple <categoryId> elements (YML allows several per offer).
		$categories = array();
		if ( isset( $offer->categoryId ) ) {
			foreach ( $offer->categoryId as $cid ) {
				$cid_str = trim( (string) $cid );
				if ( '' !== $cid_str ) {
					$categories[] = $cid_str;
				}
			}
		}
		$category = ! empty( $categories ) ? implode( ',', $categories ) : '';
		$vendor   = isset( $offer->vendor ) ? (string) $offer->vendor : '';

		// Get all product images
		$images = array();
		foreach ( $offer->picture as $picture ) {
			$images[] = (string) $picture;
		}

		// Get all product attributes (supports multiple values per name and unit attribute).
		$attributes = array();
		if ( isset( $offer->param ) ) {
			foreach ( $offer->param as $param ) {
				$name  = (string) $param['name'];
				$value = (string) $param;
				if ( ! empty( $name ) && '' !== $value ) {
					$unit       = isset( $param['unit'] ) ? ' ' . trim( (string) $param['unit'] ) : '';
					$full_value = $value . $unit;

					if ( isset( $attributes[ $name ] ) ) {
						$attributes[ $name ] .= '; ' . $full_value;
					} else {
						$attributes[ $name ] = $full_value;
					}
				}
			}
		}

		// Add vendor to attributes if available
		if ( ! empty( $vendor ) && ! isset( $attributes['Виробник'] ) ) {
			$attributes['Виробник'] = $vendor;
		}

		// Physical product fields.
		$weight     = isset( $offer->weight ) ? f2000cs_parse_price( (string) $offer->weight ) : 0;
		$barcode    = isset( $offer->barcode ) ? (string) $offer->barcode : '';
		$dimensions = isset( $offer->dimensions ) ? (string) $offer->dimensions : '';

		// Stock quantity from XML (<quantity>, <stock_quantity> or <qty_stock>).
		$quantity = f2000cs_parse_offer_quantity( $offer );

		// A present available="" attribute means out of stock; absent falls back to quantity.
		$available = f2000cs_resolve_stock_status( isset( $offer['available'] ) ? (string) $offer['available'] : null, $quantity );

		return array(
			'sku'        => $sku,
			'group_id'   => $group_id,
			'title'      => $title,
			'title_ru'   => $title_ru,
			'price'      => $price,
			'old_price'  => $old_price,
			'desc'       => $desc,
			'desc_ru'    => $desc_ru,
			'category'   => $category,
			'available'  => $available,
			'vendor'     => $vendor,
			'images'     => $images,
			'attributes' => $attributes,
			'weight'     => $weight,
			'barcode'    => $barcode,
			'dimensions' => $dimensions,
			'quantity'   => $quantity,
		);
	}

	/**
	 * Import a simple product.
	 *
	 * @param array $offer_data Offer data.
	 * @return bool True if imported, false if skipped.
	 */
	protected function import_simple_product( array $offer_data ): bool {
		$sku        = $offer_data['sku'];
		$title      = $offer_data['title'];
		$price      = $offer_data['price'];
		$old_price  = $offer_data['old_price'];
		$desc       = $offer_data['desc'];
		$category   = $offer_data['category'];
		$available  = $offer_data['available'];
		$images     = $offer_data['images'];
		$attributes = $offer_data['attributes'];
		$weight     = isset( $offer_data['weight'] ) ? (float) $offer_data['weight'] : 0;
		$barcode    = isset( $offer_data['barcode'] ) ? (string) $offer_data['barcode'] : '';
		$dimensions = isset( $offer_data['dimensions'] ) ? (string) $offer_data['dimensions'] : '';
		$quantity   = isset( $offer_data['quantity'] ) ? $offer_data['quantity'] : null;

		if ( empty( $sku ) || empty( $title ) || $price <= 0 ) {
			return false;
		}

		// Feed content is third-party: strip unsafe tags from titles and
		// sanitize descriptions against the post_content allowed set.
		$title    = wp_strip_all_tags( (string) $title );
		$desc     = wp_kses_post( (string) $desc );
		$title_ru = wp_strip_all_tags( (string) ( $offer_data['title_ru'] ?? '' ) );
		$desc_ru  = wp_kses_post( (string) ( $offer_data['desc_ru'] ?? '' ) );

		// Check if product already exists (передаємо SKU без префіксу)
		$existing_product = $this->get_product_ids_by_skus( array( $sku ) );
		if ( ! empty( $existing_product ) && isset( $existing_product[ $sku ] ) ) {
			return false;
		}

		// Apply SKU prefix для створення
		$original_sku = $sku;
		if ( ! empty( $this->sku_prefix ) ) {
			$sku = $this->sku_prefix . $sku;
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => f2000cs_translated_text( $title, $title_ru ),
				'post_name'    => $this->sanitize_slug( $title ),
				'post_content' => f2000cs_translated_text( $desc, $desc_ru ),
				'post_status'  => $this->product_status,
				'post_type'    => 'product',
			)
		);

		if ( is_wp_error( $post_id ) ) {
			return false;
		}

		update_post_meta( $post_id, '_sku', $sku );

		if ( $old_price > 0 && $old_price > $price ) {
			update_post_meta( $post_id, '_regular_price', number_format( $old_price, 2, '.', '' ) );
			update_post_meta( $post_id, '_sale_price', number_format( $price, 2, '.', '' ) );
			update_post_meta( $post_id, '_price', number_format( $price, 2, '.', '' ) );
		} else {
			update_post_meta( $post_id, '_regular_price', number_format( $price, 2, '.', '' ) );
			update_post_meta( $post_id, '_price', number_format( $price, 2, '.', '' ) );
		}

		f2000cs_update_stock_status( $post_id, $available );

		// Set manage_stock and quantity based on XML data (opt-in).
		if ( $this->import_stock_qty && null !== $quantity ) {
			update_post_meta( $post_id, '_manage_stock', 'yes' );
			update_post_meta( $post_id, '_stock', $quantity );
		} else {
			update_post_meta( $post_id, '_manage_stock', 'no' );
		}

		if ( $weight > 0 ) {
			update_post_meta( $post_id, '_weight', $weight );
		}
		if ( '' !== $barcode ) {
			update_post_meta( $post_id, '_barcode', $barcode );
		}
		if ( '' !== $dimensions ) {
			update_post_meta( $post_id, '_dimensions', $dimensions );
		}

		// Handle product attributes
		if ( ! empty( $attributes ) ) {
			$this->set_product_attributes( $post_id, $attributes );
		}

		// Handle product images
		if ( ! empty( $images ) ) {
			$this->handle_product_images( $post_id, $images );
		}

		if ( $this->new_category ) {
			$this->assign_new_arrivals_category( $post_id, $category );
		} else {
			$this->set_product_category( $post_id, $category );
		}

		Page_Cache::mark_changed( (int) $post_id );

		return true;
	}

	/**
	 * Import a variable product with variations.
	 *
	 * @param string $group_id Group ID for the variable product.
	 * @param array  $variations_data Array of variation data.
	 * @return bool True if imported, false if skipped.
	 */
	protected function import_variable_product( string $group_id, array $variations_data ): bool {
		if ( empty( $variations_data ) ) {
			return false;
		}

		$plan = $this->classify_group(
			$group_id,
			$variations_data,
			$this->lookup_existing( array_column( $variations_data, 'sku' ) )
		);

		// The group is on the site already: add only what is new, never a second parent.
		if ( 'variations' === $plan['mode'] ) {
			return $this->add_variations_to_parent( $plan['parent'], $variations_data ) > 0;
		}

		if ( 'simple' === $plan['mode'] ) {
			$imported = false;
			foreach ( $variations_data as $offer_data ) {
				$imported = $this->import_simple_product( $offer_data ) || $imported;
			}
			return $imported;
		}

		$parent_sku = $this->group_parent_sku( $group_id, $variations_data );

		// Use first variation as base for parent product
		$base_data = $variations_data[0];

		// Extract base product name (without size/color)
		$parent_name = $this->extract_base_product_name( array_column( $variations_data, 'title' ) );
		$titles_ru   = array_filter( array_map( 'strval', array_column( $variations_data, 'title_ru' ) ) );
		$parent_ru   = $titles_ru ? $this->extract_base_product_name( array_values( $titles_ru ) ) : '';

		// Create parent variable product
		$parent_id = wp_insert_post(
			array(
				'post_title'   => f2000cs_translated_text( wp_strip_all_tags( (string) $parent_name ), wp_strip_all_tags( $parent_ru ) ),
				'post_name'    => $this->sanitize_slug( $parent_name ),
				'post_content' => f2000cs_translated_text( wp_kses_post( (string) $base_data['desc'] ), wp_kses_post( (string) ( $base_data['desc_ru'] ?? '' ) ) ),
				'post_status'  => $this->product_status,
				'post_type'    => 'product',
			)
		);

		if ( is_wp_error( $parent_id ) || ! $parent_id ) {
			return false;
		}

		wp_set_object_terms( $parent_id, 'variable', 'product_type' );
		update_post_meta( $parent_id, '_sku', $parent_sku );
		f2000cs_update_stock_status( $parent_id, 'instock' );
		update_post_meta( $parent_id, '_manage_stock', 'no' );

		if ( ! empty( $base_data['weight'] ) && (float) $base_data['weight'] > 0 ) {
			update_post_meta( $parent_id, '_weight', (float) $base_data['weight'] );
		}
		if ( ! empty( $base_data['barcode'] ) ) {
			update_post_meta( $parent_id, '_barcode', (string) $base_data['barcode'] );
		}
		if ( ! empty( $base_data['dimensions'] ) ) {
			update_post_meta( $parent_id, '_dimensions', (string) $base_data['dimensions'] );
		}

		if ( $this->new_category ) {
			$this->assign_new_arrivals_category( $parent_id, $base_data['category'] );
		} else {
			$this->set_product_category( $parent_id, $base_data['category'] );
		}

		// Handle parent product images (from first variation)
		if ( ! empty( $base_data['images'] ) ) {
			$this->handle_product_images( $parent_id, $base_data['images'] );
		}

		// Determine variation attributes
		$variation_attributes = $this->determine_variation_attributes( $variations_data, $group_id );

		if ( empty( $variation_attributes ) ) {
			// Delete parent product since we can't create variations
			wp_delete_post( $parent_id, true );
			return false;
		}

		$attributes_info = array();
		foreach ( $variation_attributes as $attr_name => $attr_values ) {
			$attributes_info[] = $attr_name . ' (' . count( $attr_values ) . ' values)';
		}

		f2000cs_log(
			sprintf(
				'Creating variable product: group_id=%s, parent_name="%s", variations_count=%d, attributes=%s',
				$group_id,
				$parent_name,
				count( $variations_data ),
				implode( ', ', $attributes_info )
			)
		);

		// Set product attributes for variations
		$this->set_variation_attributes_for_product( $parent_id, $variation_attributes, $variations_data );

		$created = $this->create_product_variations( $parent_id, $variations_data, $variation_attributes );
		if ( $created < 1 ) {
			wp_delete_post( $parent_id, true );
			return false;
		}

		Page_Cache::mark_changed( (int) $parent_id );

		return true;
	}

	/**
	 * Extract base product name without size/color specifications.
	 *
	 * @param array $variation_names Array of variation names.
	 * @return string Base product name.
	 */
	private function extract_base_product_name( array $variation_names ): string {
		if ( empty( $variation_names ) ) {
			return '';
		}

		$base_name = $variation_names[0];

		// Remove common size patterns
		$patterns = array(
			'/\s+розмір\s+[SMLX0-9]+/ui',
			'/\s+size\s+[SMLX0-9]+/i',
			'/\s+[SMLX]{1,4}$/i',
			'/\s+\d+[X]{0,3}L$/i',
			'/\s+[0-9]+-[0-9]+$/i', // Remove size ranges like 48-50
			'/\s+(Чорний|Білий|Синій|Червоний|Зелений|Жовтий|Сірий|Коричневий|Оливковий|Койот)$/ui',
		);

		foreach ( $patterns as $pattern ) {
			$base_name = preg_replace( $pattern, '', $base_name );
		}

		// "Куртка, Black MultiCam, S" loses the size but keeps its separator.
		return (string) preg_replace( '/^[\s,;\-–—]+|[\s,;\-–—]+$/u', '', (string) $base_name );
	}

	/**
	 * Determine variation attributes from variations data.
	 *
	 * @param array  $variations_data Array of variation data.
	 * @param string $group_id Group ID for manual attribute selection.
	 * @return array Array of variation attributes [name => [values]].
	 */
	private function determine_variation_attributes( array $variations_data, string $group_id = '' ): array {
		$all_attributes = array();

		// Collect all attributes from all variations
		foreach ( $variations_data as $variation ) {
			if ( ! empty( $variation['attributes'] ) ) {
				foreach ( $variation['attributes'] as $attr_name => $attr_value ) {
					if ( ! isset( $all_attributes[ $attr_name ] ) ) {
						$all_attributes[ $attr_name ] = array();
					}
					if ( ! in_array( $attr_value, $all_attributes[ $attr_name ], true ) ) {
						$all_attributes[ $attr_name ][] = $attr_value;
					}
				}
			}
		}

		// Check for manually selected attributes
		$selected_attributes_map = get_transient( 'f2000cs_selected_attributes_temp' );
		if ( ! empty( $selected_attributes_map ) && isset( $selected_attributes_map[ $group_id ] ) ) {
			$selected_attrs = $selected_attributes_map[ $group_id ];

			// Підтримка масиву атрибутів (новий формат) або одного атрибута (старий формат)
			if ( ! is_array( $selected_attrs ) ) {
				$selected_attrs = array( $selected_attrs );
			}

			$variation_attributes = array();
			$skipped_attrs        = array();

			foreach ( $selected_attrs as $selected_attr ) {
				if ( isset( $all_attributes[ $selected_attr ] ) ) {
					if ( count( $all_attributes[ $selected_attr ] ) > 1 ) {
						$variation_attributes[ $selected_attr ] = $all_attributes[ $selected_attr ];
					} else {
						$skipped_attrs[] = $selected_attr . ' (тільки 1 значення)';
					}
				} else {
					$skipped_attrs[] = $selected_attr . ' (не знайдено)';
				}
			}

			if ( ! empty( $variation_attributes ) ) {
				return $variation_attributes;
			}
		}

		// Filter to find attributes that vary between products
		$variation_attributes = array();

		// Priority attributes for variations (в порядку пріоритету)
		$priority_attrs = array(
			// Розмірні атрибути (вищий пріоритет)
			'Міжнародний розмір',
			'Международный размер',
			'Розмір',
			'Розміри',
			'Розмір чоловічого одягу (UA)',
			'Розмір взуття',
			'Розмір одягу',
			// Кольорові атрибути (нижчий пріоритет)
			'Колір',
		);

		// First check priority attributes - беремо ТІЛЬКИ перший знайдений атрибут
		foreach ( $priority_attrs as $priority_attr ) {
			if ( isset( $all_attributes[ $priority_attr ] ) && count( $all_attributes[ $priority_attr ] ) > 1 ) {
				$variation_attributes[ $priority_attr ] = $all_attributes[ $priority_attr ];

				break; // Беремо тільки ОДИН атрибут!
			}
		}

		// If no priority attributes found, use any attribute that varies
		if ( empty( $variation_attributes ) ) {
			foreach ( $all_attributes as $attr_name => $attr_values ) {
				if ( count( $attr_values ) > 1 ) {
					$variation_attributes[ $attr_name ] = $attr_values;
					break; // Беремо тільки ОДИН атрибут!
				}
			}
		}

		return $variation_attributes;
	}

	/**
	 * Set variation attributes for parent product.
	 *
	 * @param int   $parent_id Parent product ID.
	 * @param array $variation_attributes Variation attributes.
	 * @param array $variations_data All variations data.
	 * @return void
	 */
	private function set_variation_attributes_for_product( int $parent_id, array $variation_attributes, array $variations_data ): void {
		$product_attributes = array();
		$position           = 0;

		foreach ( $variation_attributes as $attr_name => $attr_values ) {
			if ( empty( $attr_values ) ) {
				continue;
			}

			$taxonomy = $this->ensure_attribute_taxonomy( (string) $attr_name );

			// Create terms and assign to product
			$term_ids = array();
			foreach ( $attr_values as $value ) {
				if ( empty( $value ) ) {
					continue;
				}

				$term = $this->attribute_term( (string) $value, $taxonomy );
				if ( $term ) {
					$term_ids[] = (int) $term->term_id;
				}
			}

			if ( ! empty( $term_ids ) ) {
				wp_set_object_terms( $parent_id, $term_ids, $taxonomy );

				$product_attributes[ $taxonomy ] = array(
					'name'         => $taxonomy,
					'value'        => '',
					'position'     => $position++,
					'is_visible'   => 1,
					'is_variation' => 1,
					'is_taxonomy'  => 1,
				);
			}
		}

		// Collect all non-variation attributes from ALL variations
		$non_variation_attributes = array();

		foreach ( $variations_data as $variation ) {
			if ( ! empty( $variation['attributes'] ) ) {
				foreach ( $variation['attributes'] as $attr_name => $attr_value ) {
					// Skip empty values
					if ( empty( $attr_value ) ) {
						continue;
					}

					$taxonomy = $this->attribute_taxonomy( (string) $attr_name );

					// Skip if already added as variation attribute
					if ( isset( $product_attributes[ $taxonomy ] ) ) {
						continue;
					}

					if ( ! isset( $non_variation_attributes[ $attr_name ] ) ) {
						$non_variation_attributes[ $attr_name ] = array();
					}

					foreach ( $this->split_attribute_values( (string) $attr_value ) as $single_value ) {
						if ( ! in_array( $single_value, $non_variation_attributes[ $attr_name ], true ) ) {
							$non_variation_attributes[ $attr_name ][] = $single_value;
						}
					}
				}
			}
		}

		// Add collected non-variation attributes to product
		foreach ( $non_variation_attributes as $attr_name => $attr_values ) {
			$taxonomy = $this->ensure_attribute_taxonomy( (string) $attr_name );

			// Two feed names can land on one attribute ("Цвет" and "Колір"): keep the first.
			if ( isset( $product_attributes[ $taxonomy ] ) ) {
				continue;
			}

			// Create all terms
			$term_ids = array();
			foreach ( $attr_values as $attr_value ) {
				if ( empty( $attr_value ) ) {
					continue;
				}

				$term = $this->attribute_term( (string) $attr_value, $taxonomy );
				if ( $term ) {
					$term_ids[] = (int) $term->term_id;
				}
			}

			$term_ids = array_values( array_unique( $term_ids ) );
			if ( ! empty( $term_ids ) ) {
				wp_set_object_terms( $parent_id, $term_ids, $taxonomy );

				$product_attributes[ $taxonomy ] = array(
					'name'         => $taxonomy,
					'value'        => '',
					'position'     => $position++,
					'is_visible'   => 1,
					'is_variation' => 0,
					'is_taxonomy'  => 1,
				);
			}
		}

		// Save attributes to product
		if ( ! empty( $product_attributes ) ) {
			update_post_meta( $parent_id, '_product_attributes', $product_attributes );
			// Clear product transients so attributes are visible in UI immediately
			wc_delete_product_transients( $parent_id );
			// Clear WooCommerce attribute taxonomies cache to ensure new attributes are visible
			delete_transient( 'wc_attribute_taxonomies' );

			$variation_count     = 0;
			$non_variation_count = 0;
			foreach ( $product_attributes as $attr ) {
				if ( $attr['is_variation'] ) {
					++$variation_count;
				} else {
					++$non_variation_count;
				}
			}

			f2000cs_log(
				sprintf(
					'Set %d total attributes for variable product ID %d (variation: %d, non-variation: %d)',
					count( $product_attributes ),
					$parent_id,
					$variation_count,
					$non_variation_count
				)
			);
		} else {
			f2000cs_log( sprintf( 'No attributes to set for variable product ID %d', $parent_id ) );
		}
	}

	/**
	 * Create product variations.
	 *
	 * @param int   $parent_id Parent product ID.
	 * @param array $variations_data Variations data.
	 * @param array $variation_attributes Variation attributes.
	 * @return int Number of variations created.
	 */
	protected function create_product_variations( int $parent_id, array $variations_data, array $variation_attributes ): int {
		$created = 0;

		// Variations of one group usually share the same pictures; reuse the parent's
		// featured image instead of downloading the same file once per variation.
		$parent_thumb_id = (int) get_post_thumbnail_id( $parent_id );
		$parent_image    = isset( $variations_data[0]['images'][0] ) ? (string) $variations_data[0]['images'][0] : '';

		foreach ( $variations_data as $variation_data ) {
			$original_sku = isset( $variation_data['sku'] ) ? (string) $variation_data['sku'] : '';
			$title        = isset( $variation_data['title'] ) ? wp_strip_all_tags( (string) $variation_data['title'] ) : '';
			$price        = isset( $variation_data['price'] ) ? (float) $variation_data['price'] : 0;
			$quantity     = isset( $variation_data['quantity'] ) ? $variation_data['quantity'] : null;

			if ( '' === $original_sku || '' === $title || $price <= 0 ) {
				f2000cs_log( sprintf( 'Skipping variation with invalid sku/title/price (sku=%s)', $original_sku ) );
				continue;
			}

			// Check if variation already exists (передаємо SKU без префіксу)
			$existing_variation = $this->get_product_ids_by_skus( array( $original_sku ) );
			if ( ! empty( $existing_variation ) && isset( $existing_variation[ $original_sku ] ) ) {
				f2000cs_log( sprintf( 'Skipping variation with SKU %s - already exists (ID: %d)', $original_sku, $existing_variation[ $original_sku ] ) );
				continue; // Skip if exists
			}

			// Apply SKU prefix для створення
			$variation_sku = $original_sku;
			if ( ! empty( $this->sku_prefix ) ) {
				$variation_sku = $this->sku_prefix . $variation_sku;
			}

			$variation_id = wp_insert_post(
				array(
					'post_title'  => $title,
					'post_name'   => $this->sanitize_slug( $title ),
					'post_status' => 'publish',
					'post_parent' => $parent_id,
					'post_type'   => 'product_variation',
				)
			);

			if ( is_wp_error( $variation_id ) || ! $variation_id ) {
				continue;
			}

			update_post_meta( $variation_id, '_sku', $variation_sku );

			$price     = $variation_data['price'];
			$old_price = $variation_data['old_price'];

			if ( $old_price > 0 && $old_price > $price ) {
				update_post_meta( $variation_id, '_regular_price', number_format( $old_price, 2, '.', '' ) );
				update_post_meta( $variation_id, '_sale_price', number_format( $price, 2, '.', '' ) );
				update_post_meta( $variation_id, '_price', number_format( $price, 2, '.', '' ) );
			} else {
				update_post_meta( $variation_id, '_regular_price', number_format( $price, 2, '.', '' ) );
				update_post_meta( $variation_id, '_price', number_format( $price, 2, '.', '' ) );
			}

			f2000cs_update_stock_status( $variation_id, $variation_data['available'] );

			// Set manage_stock and quantity based on XML data (opt-in).
			if ( $this->import_stock_qty && null !== $quantity ) {
				update_post_meta( $variation_id, '_manage_stock', 'yes' );
				update_post_meta( $variation_id, '_stock', $quantity );
			} else {
				update_post_meta( $variation_id, '_manage_stock', 'no' );
			}

			if ( ! empty( $variation_data['weight'] ) && (float) $variation_data['weight'] > 0 ) {
				update_post_meta( $variation_id, '_weight', (float) $variation_data['weight'] );
			}
			if ( ! empty( $variation_data['barcode'] ) ) {
				update_post_meta( $variation_id, '_barcode', (string) $variation_data['barcode'] );
			}
			if ( ! empty( $variation_data['dimensions'] ) ) {
				update_post_meta( $variation_id, '_dimensions', (string) $variation_data['dimensions'] );
			}

			foreach ( $variation_attributes as $attr_name => $attr_values ) {
				$taxonomy = $this->attribute_taxonomy( (string) $attr_name );

				if ( isset( $variation_data['attributes'][ $attr_name ] ) ) {
					$attr_value = (string) $variation_data['attributes'][ $attr_name ];

					$term = $this->find_attribute_term( $attr_value, $taxonomy );
					if ( $term ) {
						update_post_meta( $variation_id, 'attribute_' . $taxonomy, $term->slug );
					}
				}
			}

			// Handle variation images if they differ
			if ( ! empty( $variation_data['images'] ) ) {
				if ( $parent_thumb_id && $variation_data['images'][0] === $parent_image ) {
					update_post_meta( $variation_id, '_thumbnail_id', $parent_thumb_id );
				} else {
					$this->set_variation_image( $variation_id, $variation_data['images'][0] );
				}
			}

			++$created;

			// Clear product cache
			wc_delete_product_transients( $parent_id );
			wc_delete_product_transients( $variation_id );
		}

		if ( $created > 0 ) {
			WC_Product_Variable::sync( $parent_id );
		}

		return $created;
	}

	/**
	 * Set variation image.
	 *
	 * @param int    $variation_id Variation ID.
	 * @param string $image_url Image URL.
	 * @return void
	 */
	protected function set_variation_image( int $variation_id, string $image_url ): void {
		if ( empty( $image_url ) || ! filter_var( $image_url, FILTER_VALIDATE_URL ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = f2000cs_download_url( $image_url );
		if ( is_wp_error( $tmp ) ) {
			return;
		}

		$file_array = class_exists( __NAMESPACE__ . '\\Image_Processor' )
			? Image_Processor::prepare_sideload( $tmp, $image_url )
			: array(
				'name'     => basename( $image_url ),
				'tmp_name' => $tmp,
			);

		$attachment_id = media_handle_sideload( $file_array, $variation_id );
		if ( is_wp_error( $attachment_id ) ) {
			if ( ! empty( $file_array['tmp_name'] ) ) {
				wp_delete_file( $file_array['tmp_name'] );
			}
			return;
		}

		update_post_meta( $variation_id, '_thumbnail_id', $attachment_id );
	}

	/**
	 * Preload existing category terms to avoid redundant database queries
	 */
	private function preload_category_terms(): void {
		// Get all existing product categories
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'fields'     => 'all',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return;
		}

		// Create a map of term names to term IDs
		$term_names = array();
		foreach ( $terms as $term ) {
			$term_names[ $term->name ] = $term->term_id;
		}

		// Map XML category IDs to WP term IDs where possible
		foreach ( $this->categories as $category_id => $category_data ) {
			$name = $category_data['name'];
			if ( isset( $term_names[ $name ] ) ) {
				$this->term_cache[ $category_id ] = $term_names[ $name ];
			}
		}
	}

	/**
	 * Loads categories from XML and builds a hierarchy.
	 *
	 * @return array Array of category data [id => ['name' => ..., 'parent' => ...]].
	 */
	private function load_categories_from_xml(): array {
		$categories = array();
		$reader     = new XMLReader();

		if ( ! $reader->open( $this->xml_url, null, LIBXML_NONET ) ) {
			return $categories;
		}

		while ( $reader->read() ) {
			if ( $reader->nodeType === XMLReader::ELEMENT && $reader->name === 'category' ) {
				$category_id = $reader->getAttribute( 'id' );
				$parent_id   = $reader->getAttribute( 'parentId' );
				$reader->read();
				$category_name = trim( $reader->value );

				if ( $category_id && $category_name ) {
					$categories[ $category_id ] = array(
						'name'   => $category_name,
						'parent' => $parent_id ? $parent_id : null,
					);
				}
			}
		}

		$reader->close();
		return $categories;
	}

	/**
	 * Parse <currencies> section from YML XML.
	 *
	 * @return array<string,float> Currency ID => rate mapping.
	 */
	private function load_currencies_from_xml(): array {
		$currencies = array();
		$reader     = new XMLReader();
		$temp_file  = null;

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fallback path catches open failure (same as stock updater).
			if ( ! @$reader->open( $this->xml_url, null, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET ) ) {
				$xml_data = $this->fetch_xml_data();
				if ( ! $xml_data ) {
					return $currencies;
				}

				$temp_file = f2000cs_tempnam( 'f2000cs_curr_' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for XMLReader.
				if ( ! file_put_contents( $temp_file, $xml_data ) ) {
					return $currencies;
				}

				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Local temp open failure returns empty map.
				if ( ! @$reader->open( $temp_file, null, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET ) ) {
					return $currencies;
				}
			}

			while ( $reader->read() ) {
				if ( XMLReader::ELEMENT === $reader->nodeType && 'currency' === $reader->name ) {
					$currency_id = $reader->getAttribute( 'id' );
					$rate        = $reader->getAttribute( 'rate' );
					if ( $currency_id && is_numeric( $rate ) && (float) $rate > 0 ) {
						$currencies[ $currency_id ] = (float) $rate;
					}
				}
			}
		} finally {
			$reader->close();

			if ( $temp_file !== null && file_exists( $temp_file ) ) {
				wp_delete_file( $temp_file );
			}
		}

		return $currencies;
	}

	/**
	 * Assigns a product to the correct category by its XML category ID.
	 *
	 * @param int    $post_id      Product ID.
	 * @param string $category_ids Comma-separated XML category IDs.
	 */
	protected function set_product_category( int $post_id, string $category_ids ): void {
		// Support comma-separated list of category IDs (YML allows multiple <categoryId>).
		$ids = array_filter( array_map( 'trim', explode( ',', $category_ids ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		$term_ids = array();
		foreach ( $ids as $category_id ) {
			if ( ! isset( $this->categories[ $category_id ] ) ) {
				continue;
			}
			$term_id = $this->ensure_category_term( $category_id, $this->categories, $this->term_cache );
			if ( $term_id ) {
				$term_ids[] = (int) $term_id;
			}
		}

		if ( ! empty( $term_ids ) ) {
			wp_set_object_terms( $post_id, $term_ids, 'product_cat' );
		}
	}

	/**
	 * Recursively ensures a product category term exists and returns its term ID.
	 *
	 * @param string $category_id Category ID from XML.
	 * @param array  $categories  Full list of categories from XML.
	 * @param array  $cache       Reference to already created term cache.
	 *
	 * @return int|null The term ID or null on failure.
	 */
	private function ensure_category_term( string $category_id, array $categories, array &$cache ): ?int {
		if ( isset( $cache[ $category_id ] ) ) {
			return $cache[ $category_id ];
		}

		if ( ! isset( $categories[ $category_id ] ) ) {
			return null;
		}

		$name      = $categories[ $category_id ]['name'];
		$parent_id = $categories[ $category_id ]['parent'];

		$parent_term_id = null;
		if ( $parent_id ) {
			$parent_term_id = $this->ensure_category_term( $parent_id, $categories, $cache );
		}

		$term = get_term_by( 'name', $name, 'product_cat' );
		if ( ! $term ) {
			$term = $this->insert_term_with_slug(
				$name,
				'product_cat',
				array(
					'parent' => $parent_term_id ?? 0,
				)
			);

			if ( is_wp_error( $term ) ) {
				return null;
			}

			$term_id = $term['term_id'];
		} else {
			$term_id = $term->term_id;
		}

		$cache[ $category_id ] = $term_id;
		return $term_id;
	}

	/**
	 * Assigns a product to the "Новинки" category and, when enabled, also nests the
	 * feed's own category (and its parents) underneath "Новинки" as subcategories.
	 *
	 * @param int    $post_id      Product ID.
	 * @param string $category_ids Comma-separated XML category IDs.
	 */
	private function assign_new_arrivals_category( int $post_id, string $category_ids ): void {
		$new_arrivals_term_id = $this->get_new_arrivals_term_id();
		if ( ! $new_arrivals_term_id ) {
			return;
		}

		$term_ids = array( $new_arrivals_term_id );

		if ( $this->new_category_subcats ) {
			$term_ids = array_merge( $term_ids, $this->get_new_category_term_ids( $category_ids, $new_arrivals_term_id ) );
		}

		wp_set_object_terms( $post_id, array_unique( $term_ids ), 'product_cat' );
	}

	/**
	 * Ensures the "Новинки" term exists and returns (and caches) its term ID.
	 *
	 * @return int The term ID, or 0 on failure.
	 */
	private function get_new_arrivals_term_id(): int {
		if ( null !== $this->new_arrivals_term_id ) {
			return $this->new_arrivals_term_id;
		}

		$term = get_term_by( 'name', 'Новинки', 'product_cat' );
		if ( ! $term ) {
			$inserted = $this->insert_term_with_slug( 'Новинки', 'product_cat' );
			$term_id  = is_wp_error( $inserted ) ? 0 : (int) $inserted['term_id'];
		} else {
			$term_id = (int) $term->term_id;
		}

		$this->new_arrivals_term_id = $term_id;
		return $term_id;
	}

	/**
	 * Resolves the feed category IDs to term IDs nested under "Новинки" (root parent),
	 * creating any missing category/subcategory terms along the way.
	 *
	 * @param string $category_ids     Comma-separated XML category IDs.
	 * @param int    $new_arrivals_id Term ID of "Новинки", used as the root parent.
	 * @return array<int, int> Resolved term IDs.
	 */
	private function get_new_category_term_ids( string $category_ids, int $new_arrivals_id ): array {
		$ids = array_filter( array_map( 'trim', explode( ',', $category_ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$term_ids = array();
		foreach ( $ids as $category_id ) {
			if ( ! isset( $this->categories[ $category_id ] ) ) {
				continue;
			}
			$term_id = $this->ensure_category_term_nested( $category_id, $this->categories, $this->new_category_term_cache, $new_arrivals_id );
			if ( $term_id ) {
				$term_ids[] = $term_id;
			}
		}

		return $term_ids;
	}

	/**
	 * Recursively ensures a product category term exists *underneath* a given root
	 * parent (used to nest feed categories under "Новинки"), and returns its term ID.
	 *
	 * Unlike ensure_category_term(), lookups are scoped by parent so that a
	 * same-named category that already exists elsewhere in the tree (e.g. as a
	 * regular top-level category) is not reused here — a distinct term is created
	 * under the correct parent instead.
	 *
	 * @param string $category_id    Category ID from XML.
	 * @param array  $categories     Full list of categories from XML.
	 * @param array  $cache          Reference to already created term cache (nested-mode only).
	 * @param int    $root_parent_id Term ID to use as the parent for top-level feed categories.
	 *
	 * @return int|null The term ID or null on failure.
	 */
	private function ensure_category_term_nested( string $category_id, array $categories, array &$cache, int $root_parent_id ): ?int {
		if ( isset( $cache[ $category_id ] ) ) {
			return $cache[ $category_id ];
		}

		if ( ! isset( $categories[ $category_id ] ) ) {
			return null;
		}

		$name          = $categories[ $category_id ]['name'];
		$xml_parent_id = $categories[ $category_id ]['parent'];

		$parent_term_id = $xml_parent_id
			? $this->ensure_category_term_nested( $xml_parent_id, $categories, $cache, $root_parent_id )
			: $root_parent_id;

		if ( ! $parent_term_id ) {
			$parent_term_id = $root_parent_id;
		}

		$existing = term_exists( $name, 'product_cat', $parent_term_id );
		if ( $existing ) {
			$term_id = (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
		} else {
			$term = $this->insert_term_with_slug(
				$name,
				'product_cat',
				array(
					'parent' => $parent_term_id,
				)
			);

			if ( is_wp_error( $term ) ) {
				return null;
			}

			$term_id = (int) $term['term_id'];
		}

		$cache[ $category_id ] = $term_id;
		return $term_id;
	}

	/**
	 * Split multi-value attribute strings (joined with "; " during XML extract).
	 *
	 * @param string $value Raw attribute value.
	 * @return array<int, string>
	 */
	protected function split_attribute_values( string $value ): array {
		// "; " joins repeated params; some feeds (Vik-Tailor) list values as "SoftShell|Полиэстер".
		$parts = array_map( 'trim', preg_split( '/[;|]/u', $value ) );

		return array_values(
			array_filter(
				$parts,
				static function ( $part ) {
					return '' !== $part;
				}
			)
		);
	}

	/**
	 * Sets product attributes.
	 *
	 * @param int   $post_id    Product ID.
	 * @param array $attributes Array of attributes [name => value].
	 */
	protected function set_product_attributes( int $post_id, array $attributes ): void {
		if ( empty( $attributes ) ) {
			return;
		}

		$product_attributes = array();

		$position = 0;
		foreach ( $attributes as $name => $value ) {
			// Skip empty values
			if ( empty( $value ) ) {
				continue;
			}

			$taxonomy = $this->ensure_attribute_taxonomy( (string) $name );

			// Two feed names can land on one attribute ("Цвет" and "Колір"): keep the first.
			if ( isset( $product_attributes[ $taxonomy ] ) ) {
				continue;
			}

			$term_ids = array();
			foreach ( $this->split_attribute_values( (string) $value ) as $single_value ) {
				$term = $this->attribute_term( (string) $single_value, $taxonomy );
				if ( $term ) {
					$term_ids[] = (int) $term->term_id;
				}
			}

			$term_ids = array_values( array_unique( array_filter( $term_ids ) ) );
			if ( ! empty( $term_ids ) ) {
				wp_set_object_terms( $post_id, $term_ids, $taxonomy );
				$product_attributes[ $taxonomy ] = array(
					'name'         => $taxonomy,
					'value'        => '',
					'position'     => $position++,
					'is_visible'   => 1,
					'is_variation' => 0,
					'is_taxonomy'  => 1,
				);
			}
		}

		// Save the product attributes
		if ( ! empty( $product_attributes ) ) {
			update_post_meta( $post_id, '_product_attributes', $product_attributes );
			// Clear product transients to reflect attributes in UI
			wc_delete_product_transients( $post_id );
			f2000cs_log( sprintf( 'Set %d attributes for product ID %d', count( $product_attributes ), $post_id ) );
		}
	}

	/**
	 * Downloads and attaches multiple product images (first as featured, others as gallery).
	 *
	 * @param int   $post_id Product ID.
	 * @param array $urls    Array of image URLs.
	 */
	protected function handle_product_images( int $post_id, array $urls ): void {
		if ( empty( $urls ) ) {
			return;
		}

		add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_ids     = array();
		$featured_image_set = false;

		foreach ( $urls as $index => $url ) {
			$tmp = f2000cs_download_url( $url );

			if ( is_wp_error( $tmp ) ) {
				continue;
			}

			$file_array = class_exists( __NAMESPACE__ . '\\Image_Processor' )
				? Image_Processor::prepare_sideload( $tmp, $url )
				: array(
					'name'     => basename( $url ),
					'tmp_name' => $tmp,
				);

			$attachment_id = media_handle_sideload( $file_array, $post_id );

			if ( is_wp_error( $attachment_id ) ) {
				if ( ! empty( $file_array['tmp_name'] ) ) {
					wp_delete_file( $file_array['tmp_name'] );
				}
				continue;
			}

			$attachment_ids[] = $attachment_id;

			if ( 0 === (int) $index && ! $featured_image_set ) {
				set_post_thumbnail( $post_id, $attachment_id );
				$featured_image_set = true;
			}
		}

		// Save additional images as product gallery
		if ( count( $attachment_ids ) > 1 ) {
			// Remove the featured image from gallery array (it's already set as featured)
			$gallery_attachment_ids = array_slice( $attachment_ids, 1 );

			if ( ! empty( $gallery_attachment_ids ) ) {
				update_post_meta( $post_id, '_product_image_gallery', implode( ',', $gallery_attachment_ids ) );
			}
		}

		remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
	}

	/**
	 * Retrieves product IDs by their SKUs.
	 *
	 * @param array $skus Array of SKUs.
	 *
	 * @return array Array of [sku => product ID].
	 */
	/**
	 * SKU part (without prefix) a group's parent product gets.
	 *
	 * Normally the group_id. When one of the group's offers has the group_id as its own
	 * id (e.g. <offer id="9845" group_id="9845">), that SKU belongs to the variation, so
	 * the parent gets "<group_id>-group" and the stock sync keeps matching the variation.
	 *
	 * @param string $group_id        Group id from the feed.
	 * @param array  $variations_data Offers of the group (each with 'sku' without prefix).
	 * @return string
	 */
	protected function group_parent_sku_part( string $group_id, array $variations_data ): string {
		foreach ( $variations_data as $variation ) {
			if ( (string) ( $variation['sku'] ?? '' ) === $group_id ) {
				return $group_id . '-group';
			}
		}

		return $group_id;
	}

	/**
	 * Full SKU (with prefix) of a group's parent product.
	 *
	 * @param string $group_id        Group id from the feed.
	 * @param array  $variations_data Offers of the group.
	 * @return string
	 */
	protected function group_parent_sku( string $group_id, array $variations_data ): string {
		return (string) $this->sku_prefix . $this->group_parent_sku_part( $group_id, $variations_data );
	}

	/**
	 * Existing parent product of a group, if it was imported before.
	 *
	 * Looks up the current parent SKU and the one older versions used (prefix + group_id).
	 * A variation that holds the group_id SKU is not the parent.
	 *
	 * @param string $group_id        Group id from the feed.
	 * @param array  $variations_data Offers of the group.
	 * @return int Parent product ID, or 0.
	 */
	protected function find_group_parent( string $group_id, array $variations_data ): int {
		$candidates = array_unique( array( $this->group_parent_sku_part( $group_id, $variations_data ), $group_id ) );

		foreach ( $candidates as $sku ) {
			$found = $this->get_product_ids_by_skus( array( $sku ) );
			$id    = isset( $found[ $sku ] ) ? (int) $found[ $sku ] : 0;

			if ( $id > 0 && 'product_variation' !== get_post_type( $id ) ) {
				return $id;
			}
		}

		return 0;
	}

	protected function get_product_ids_by_skus( array $skus ): array {
		if ( empty( $skus ) ) {
			return array();
		}

		// Add prefix to SKUs for database search if prefix is set
		$skus_with_prefix = array();
		foreach ( $skus as $sku ) {
			$skus_with_prefix[] = ! empty( $this->sku_prefix ) ? $this->sku_prefix . $sku : $sku;
		}

		// Check cache first for each SKU with prefix
		$result        = array();
		$uncached_skus = array();

		foreach ( $skus_with_prefix as $sku_with_prefix ) {
			if ( isset( $this->sku_cache[ $sku_with_prefix ] ) ) {
				// Map back to original SKU without prefix
				$original_sku            = ! empty( $this->sku_prefix ) ? substr( $sku_with_prefix, strlen( $this->sku_prefix ) ) : $sku_with_prefix;
				$result[ $original_sku ] = $this->sku_cache[ $sku_with_prefix ];
			} else {
				$uncached_skus[] = $sku_with_prefix;
			}
		}

		// Only query the database for SKUs not in cache
		if ( ! empty( $uncached_skus ) ) {
			$db_results = f2000cs_get_product_ids_by_skus( $uncached_skus );

			// Add to cache and map back to original SKU (without prefix).
			foreach ( $db_results as $sku_with_prefix => $id ) {
				$this->sku_cache[ $sku_with_prefix ] = $id;
				$original_sku                        = ! empty( $this->sku_prefix ) ? substr( $sku_with_prefix, strlen( $this->sku_prefix ) ) : $sku_with_prefix;
				$result[ $original_sku ]             = $id;
			}
		}

		return $result;
	}

	/**
	 * Fetch XML data from the specified URL.
	 *
	 * @return string|false XML data or false on failure.
	 */
	private function fetch_xml_data() {
		$response = wp_remote_get(
			$this->xml_url,
			array(
				'timeout'   => 90,  // below Cloudflare's 100 s proxy timeout
				'sslverify' => f2000cs_ssl_verify_enabled(),
			)
		);

		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$body = wp_remote_retrieve_body( $response );
			if ( ! empty( $body ) ) {
				return $body;
			}
		}

		return false;
	}
}
