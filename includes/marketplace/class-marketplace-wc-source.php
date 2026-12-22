<?php
/**
 * WooCommerce → feed units.
 *
 * Products are read page by page (variable products first, then everything
 * else) and turned into "rows" shaped like the WooCommerce product CSV export,
 * which is what the feed builders consume. This keeps the feed logic independent
 * of WooCommerce internals and lets it be tested against real CSV exports.
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce unit source.
 */
class Marketplace_WC_Source implements Marketplace_Unit_Source {

	/**
	 * Product meta holding the Prom portal category chosen in the product editor.
	 */
	const PROM_CATEGORY_META = '_f2000cs_prom_category_id';

	/**
	 * Variation the Prom main offer of a variable product stands for (set by the feed).
	 */
	const PROM_MAIN_VARIATION_META = '_f2000cs_prom_main_variation';

	/**
	 * Row column carrying that meta to the feed.
	 */
	const PROM_CATEGORY_COLUMN = 'Meta: prom_category_id';

	/**
	 * Row column carrying the synced ProSale category id (_f2000cs_prom_current_category_id).
	 */
	const PROM_CURRENT_CATEGORY_COLUMN = 'Meta: prom_current_category_id';

	/**
	 * Values of the mpn_meta_key setting that are not a meta key: use the SKU.
	 */
	const MPN_SKU               = '__sku';
	const MPN_SUPPLIER_THEN_SKU = '__supplier_then_sku';

	/**
	 * Feed settings (include_unpublished, mpn_meta_key).
	 *
	 * @var array<string,mixed>
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $settings Feed settings.
	 */
	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Passes of a build.
	 *
	 * @return array<int,string>
	 */
	public function phases(): array {
		return array( 'variable', 'simple' );
	}

	/**
	 * Post statuses to read.
	 *
	 * @return array<int,string>
	 */
	private function statuses(): array {
		return '1' === (string) ( $this->settings['include_unpublished'] ?? '0' )
			? array( 'publish', 'draft', 'pending' )
			: array( 'publish' );
	}

	/**
	 * Read one page of a pass.
	 *
	 * @param string $phase  "variable" or "simple".
	 * @param int    $offset Cursor: the last product id of the previous page (0 at the start).
	 * @param int    $limit  Page size.
	 * @return array{units:array<int,array>,next:int,done:bool}
	 */
	public function fetch( string $phase, int $offset, int $limit ): array {
		// Paging by id, not by offset: a stock sync that drafts products between two
		// steps would shift an offset and silently skip products.
		$after = static function ( $where ) use ( $offset ) {
			global $wpdb;

			return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $offset );
		};

		add_filter( 'posts_where', $after );

		try {
			$ids = (array) wc_get_products(
				array(
					'type'    => 'variable' === $phase ? array( 'variable' ) : array( 'simple', 'external' ),
					'status'  => $this->statuses(),
					'limit'   => $limit,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
				)
			);
		} finally {
			remove_filter( 'posts_where', $after );
		}

		$next = $ids ? max( array_map( 'intval', $ids ) ) : $offset;

		$units = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( (int) $id );

			if ( ! $product ) {
				continue;
			}

			$unit = 'variable' === $phase ? $this->group_unit( $product ) : array(
				'kind' => 'simple',
				'row'  => $this->row( $product ),
			);

			if ( $unit ) {
				$units[] = $unit;
			}
		}

		return array(
			'units' => $units,
			'next'  => $next,
			'done'  => count( $ids ) < $limit,
		);
	}

	/**
	 * A variable product with its variations.
	 *
	 * @param \WC_Product $parent_product Variable product.
	 * @return array|null
	 */
	private function group_unit( $parent_product ) {
		$parent_row = $this->row( $parent_product );
		$children   = array();

		foreach ( $this->child_ids( $parent_product ) as $child_id ) {
			$variation = wc_get_product( (int) $child_id );

			if ( ! $variation || 'variation' !== $variation->get_type() ) {
				continue;
			}

			$children[] = $this->row( $variation, $parent_product, $parent_row );
		}

		if ( ! $children ) {
			return null;
		}

		return array(
			'kind'     => 'group',
			'parent'   => $parent_row,
			'children' => $children,
		);
	}

	/**
	 * Variation ids; with unpublished products allowed, draft variations too
	 * (get_children() lists only published and private ones).
	 *
	 * @param \WC_Product $parent_product Variable product.
	 * @return array<int,int>
	 */
	private function child_ids( $parent_product ): array {
		if ( '1' !== (string) ( $this->settings['include_unpublished'] ?? '0' ) ) {
			return array_map( 'intval', (array) $parent_product->get_children() );
		}

		return array_map(
			'intval',
			(array) get_posts(
				array(
					'post_type'        => 'product_variation',
					'post_parent'      => $parent_product->get_id(),
					'post_status'      => array( 'publish', 'draft', 'pending' ),
					'orderby'          => array(
						'menu_order' => 'ASC',
						'ID'         => 'ASC',
					),
					'fields'           => 'ids',
					'numberposts'      => -1,
					'suppress_filters' => true,
				)
			)
		);
	}

	// ------------------------------------------------------------------
	// Rows
	// ------------------------------------------------------------------

	/**
	 * Row for a product or variation.
	 *
	 * @param \WC_Product      $product    Product.
	 * @param \WC_Product|null $parent_product     Parent (for variations).
	 * @param array|null       $parent_row Parent row (for variations).
	 * @return array<string,string>
	 */
	public function row( $product, $parent_product = null, $parent_row = null ): array {
		$is_variation = null !== $parent_product;
		$status       = (string) $product->get_status();

		// A variation of an unpublished product is not published either.
		$published = 'publish' === $status && ( ! $is_variation || 'publish' === (string) $parent_product->get_status() );

		$backorders = (string) $product->get_backorders();
		$stock      = $product->managing_stock() ? $product->get_stock_quantity() : null;

		$on_sale = (bool) $product->is_on_sale();

		$attributes = $is_variation ? $this->variation_attributes( $product, $parent_product ) : $this->product_attributes( $product );
		$name       = $is_variation ? $this->variation_name( $product, $parent_product, $attributes ) : self::raw_product_name( $product );

		$row = array(
			'ID'                        => (string) $product->get_id(),
			'Type'                      => (string) $product->get_type(),
			'SKU'                       => (string) $product->get_sku(),
			'GTIN, UPC, EAN, or ISBN'   => $this->gtin( $product ),
			'Name'                      => $name,
			'Published'                 => $published ? '1' : '0',
			'Short description'         => (string) $product->get_short_description( 'edit' ),
			'Description'               => (string) $product->get_description( 'edit' ),
			'In stock?'                 => $product->is_in_stock() ? '1' : '0',
			// is_in_stock() is also true on backorder: the status tells the two apart.
			'Stock status'              => (string) $product->get_stock_status(),
			'Stock'                     => null === $stock ? '' : (string) $stock,
			'Backorders allowed?'       => 'yes' === $backorders ? '1' : ( 'notify' === $backorders ? 'notify' : '0' ),
			'Sale price'                => $on_sale ? (string) $product->get_sale_price( 'edit' ) : '',
			'Regular price'             => (string) $product->get_regular_price( 'edit' ),
			// Scheduled sale (ISO 8601), only while the sale price applies.
			'Sale price dates from'     => $on_sale ? $this->sale_date( $product, 'from' ) : '',
			'Sale price dates to'       => $on_sale ? $this->sale_date( $product, 'to' ) : '',
			'Categories'                => $is_variation ? '' : $this->categories( $product ),
			'Images'                    => $this->images( $product ),
			'Parent'                    => $is_variation ? $this->parent_ref( $parent_product ) : '',
			'Brands'                    => $is_variation ? '' : $this->brands( $product ),
			'Meta: mpn'                 => $this->mpn( $product, $is_variation ? $parent_product : null ),
			// Package data in kg / cm whatever the store units are (a variation inherits its parent's).
			'Weight (kg)'               => $this->measure( $product, 'weight' ),
			'Length (cm)'               => $this->measure( $product, 'length' ),
			'Width (cm)'                => $this->measure( $product, 'width' ),
			'Height (cm)'               => $this->measure( $product, 'height' ),
			'Permalink'                 => (string) $product->get_permalink(),
			'Tags'                      => $is_variation ? '' : $this->tags( $product ),
			// Translator's per-language Prom keywords, still language-tagged; kept on the product only.
			'Meta: prom_keywords'       => $is_variation ? '' : (string) $product->get_meta( '_f2000tr_prom_keywords', true ),
			// Prom title (per language), on the product only: variations use their parent's.
			'Meta: prom_title'          => $is_variation ? '' : (string) $product->get_meta( '_f2000tr_prom_title', true ),
			// Variation the Prom main offer stands for; kept so its size never changes on Prom.
			'Meta: prom_main_variation' => $is_variation ? '' : (string) $product->get_meta( self::PROM_MAIN_VARIATION_META, true ),
		);

		// Set on the product, not on variations: the feed falls back to the parent row.
		$row[ self::PROM_CATEGORY_COLUMN ]         = $is_variation ? '' : (string) $product->get_meta( self::PROM_CATEGORY_META, true );
		$row[ self::PROM_CURRENT_CATEGORY_COLUMN ] = $is_variation ? '' : (string) $product->get_meta( Prom_Category_Sync::META_ID, true );

		// «Характеристики Prom» typed on the product, and the attributes its variations differ by.
		$row[ Prom_Characteristics::COLUMN ]      = $is_variation ? '' : (string) $product->get_meta( Prom_Characteristics::META, true );
		$row[ Prom_Characteristics::AXES_COLUMN ] = $is_variation ? '' : $this->variation_axes( $product );

		$i = 0;

		foreach ( $attributes as $attr ) {
			if ( ++$i > 13 ) {
				break;
			}

			$row[ "Attribute {$i} name" ]     = $attr['name'];
			$row[ "Attribute {$i} value(s)" ] = $attr['value'];
			$row[ "Attribute {$i} visible" ]  = $attr['visible'];
			$row[ "Attribute {$i} term_ids" ] = $attr['term_ids'] ?? '';
		}

		return $row;
	}

	/**
	 * Product name with the translator's WooCommerce getter filters detached.
	 *
	 * A multilingual name must reach a feed exactly as stored: the Factorial2000
	 * Translator filters the WooCommerce getters to the current language for
	 * display, which would leave a single language in the rows. Only that
	 * plugin's callbacks are detached, and they are attached back right after
	 * the read.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	public static function raw_product_name( $product ): string {
		if ( ! class_exists( '\F2000TR\WooCommerce' ) ) {
			return (string) $product->get_name();
		}

		$hooks    = array(
			'woocommerce_product_get_name',
			'woocommerce_product_variation_get_name',
			'woocommerce_product_title',
			'woocommerce_attribute_label',
			'woocommerce_variation_option_name',
		);
		$detached = array();

		foreach ( $hooks as $hook ) {
			if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) || empty( $GLOBALS['wp_filter'][ $hook ]->callbacks ) ) {
				continue;
			}

			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = isset( $callback['function'] ) ? $callback['function'] : null;

					if ( is_array( $fn ) && is_object( $fn[0] ) && $fn[0] instanceof \F2000TR\WooCommerce && 'translate_text' === $fn[1] ) {
						remove_filter( $hook, $fn, (int) $priority );
						$detached[] = array( $hook, $fn, (int) $priority, (int) ( $callback['accepted_args'] ?? 1 ) );
					}
				}
			}
		}

		try {
			return (string) $product->get_name();
		} finally {
			foreach ( $detached as $entry ) {
				add_filter( $entry[0], $entry[1], $entry[2], $entry[3] );
			}
		}
	}

	/**
	 * Variation title without its size attribute values.
	 *
	 * WooCommerce builds the variation title as "Parent - Size" (or
	 * "Parent - Colour, Size"). Prom already receives those values as
	 * <param> elements, so the size suffix is not repeated in <name> and
	 * <name_ua>. Other attributes stay in the title.
	 *
	 * @param \WC_Product                                                $variation Variation.
	 * @param \WC_Product                                                $parent_product Parent product.
	 * @param array<int, array{name:string,value:string,visible:string}> $attributes Variation attributes.
	 * @return string
	 */
	private function variation_name( $variation, $parent_product, array $attributes ): string {
		$name = self::raw_product_name( $variation );

		$size_values = array();
		foreach ( $attributes as $attr ) {
			$display = (string) ( $attr['name'] ?? '' );
			if ( Prom_Variations::is_size_related_axis( Prom_Variations::normalized_attr_key( $display ), $display ) ) {
				$value = trim( (string) ( $attr['value'] ?? '' ) );
				if ( '' !== $value ) {
					$size_values[] = $value;
				}
			}
		}

		if ( array() === $size_values ) {
			return $name;
		}

		$parent_name = self::raw_product_name( $parent_product );
		$prefix      = $parent_name . ' - ';

		// A custom variation title that does not follow WooCommerce's pattern
		// is left alone; there is no safe place to remove the size from.
		if ( 0 !== strpos( $name, $prefix ) ) {
			return $name;
		}

		$suffix = substr( $name, strlen( $prefix ) );
		// Keep decimal commas intact (e.g. shoe size "46,5") while splitting list separators.
		$parts = preg_split( '/\s*(?:(?<!\d),|,(?!\d))\s*/u', $suffix );
		$parts = is_array( $parts ) ? $parts : array( $suffix );

		$kept = array();
		foreach ( $parts as $part ) {
			$part = trim( (string) $part );
			if ( '' !== $part && ! in_array( $part, $size_values, true ) ) {
				$kept[] = $part;
			}
		}

		return array() === $kept ? $parent_name : $prefix . implode( ', ', $kept );
	}

	/**
	 * Weight in kg or a dimension in cm, converted from the store units.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $field   weight, length, width or height.
	 * @return string Empty when not set.
	 */
	private function measure( $product, string $field ): string {
		$getter = 'get_' . $field;

		if ( ! method_exists( $product, $getter ) ) {
			return '';
		}

		// «view» context: a variation without its own value takes the parent's.
		$value = Marketplace_Text::parse_float( (string) $product->$getter( 'view' ) );

		if ( null === $value || $value <= 0 ) {
			return '';
		}

		if ( 'weight' === $field && function_exists( 'wc_get_weight' ) ) {
			$value = (float) wc_get_weight( $value, 'kg' );
		} elseif ( 'weight' !== $field && function_exists( 'wc_get_dimension' ) ) {
			$value = (float) wc_get_dimension( $value, 'cm' );
		}

		return rtrim( rtrim( number_format( $value, 3, '.', '' ), '0' ), '.' );
	}

	/**
	 * Start or end of a scheduled sale.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $end     from or to.
	 * @return string ISO 8601 date, or '' when the sale has no such date.
	 */
	private function sale_date( $product, string $end ): string {
		$getter = 'get_date_on_sale_' . $end;

		if ( ! method_exists( $product, $getter ) ) {
			return '';
		}

		$date = $product->$getter( 'edit' );

		return is_object( $date ) && method_exists( $date, 'format' ) ? (string) $date->format( 'c' ) : '';
	}

	/**
	 * GTIN / EAN (WooCommerce 9.2+ field, else the legacy meta).
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function gtin( $product ): string {
		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			return (string) $product->get_global_unique_id( 'edit' );
		}

		return (string) $product->get_meta( '_global_unique_id', true );
	}

	/**
	 * Parent reference like the WooCommerce CSV ("SKU" or "id:123").
	 *
	 * @param \WC_Product $parent_product Parent product.
	 * @return string
	 */
	private function parent_ref( $parent_product ): string {
		$sku = (string) $parent_product->get_sku();

		return '' !== $sku ? $sku : 'id:' . $parent_product->get_id();
	}

	/**
	 * Escape commas inside a value that will be joined with ", ".
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function esc( string $value ): string {
		return str_replace( ',', '\\,', $value );
	}

	/**
	 * Category paths "Parent > Child", deepest last (a product gets its deepest category).
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function categories( $product ): string {
		$paths = array();

		foreach ( (array) $product->get_category_ids() as $term_id ) {
			$term_id = (int) $term_id;
			$names   = array();

			foreach ( array_reverse( (array) get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ) as $ancestor_id ) {
				$ancestor = get_term( (int) $ancestor_id, 'product_cat' );

				if ( $ancestor && ! is_wp_error( $ancestor ) ) {
					$names[] = $this->esc( (string) $ancestor->name );
				}
			}

			$term = get_term( $term_id, 'product_cat' );

			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = $this->esc( (string) $term->name );
			}

			if ( $names ) {
				$paths[] = $names;
			}
		}

		// Stable sort by depth: shallow first, deepest last.
		$paths = Marketplace_Text::sorted_by(
			$paths,
			static function ( $p ) {
				return array( count( $p ) );
			}
		);

		return implode(
			', ',
			array_map(
				static function ( $p ) {
					return implode( ' > ', $p );
				},
				$paths
			)
		);
	}

	/**
	 * Picture URLs: the main image, then the gallery.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function images( $product ): string {
		$ids = array();

		if ( $product->get_image_id() ) {
			$ids[] = (int) $product->get_image_id();
		}

		foreach ( (array) $product->get_gallery_image_ids() as $gallery_id ) {
			$ids[] = (int) $gallery_id;
		}

		$urls = array();

		foreach ( array_unique( $ids ) as $attachment_id ) {
			$url = wp_get_attachment_url( $attachment_id );

			if ( $url ) {
				$urls[] = $this->esc( Marketplace_Text::encode_url( (string) $url ) );
			}
		}

		return implode( ', ', $urls );
	}

	/**
	 * Product tag names (the WooCommerce CSV "Tags" column).
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function tags( $product ): string {
		$terms = wp_get_object_terms( $product->get_id(), 'product_tag', array( 'fields' => 'names' ) );

		if ( ! is_array( $terms ) || ! $terms ) {
			return '';
		}

		return implode( ', ', array_map( array( $this, 'esc' ), array_map( 'strval', $terms ) ) );
	}

	/**
	 * Brand names from the first brand taxonomy that has terms for the product.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function brands( $product ): string {
		/**
		 * Brand taxonomies to look at, in order.
		 *
		 * @param array<int,string> $taxonomies Taxonomy slugs.
		 */
		$taxonomies = (array) apply_filters( 'f2000cs_marketplace_brand_taxonomies', array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand', 'brand' ) );

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'names' ) );

			if ( is_array( $terms ) && $terms ) {
				return implode( ', ', array_map( array( $this, 'esc' ), array_map( 'strval', $terms ) ) );
			}
		}

		return '';
	}

	/**
	 * Supplier code (MPN) from the configured meta key(s), variation → parent.
	 *
	 * @param \WC_Product      $product Product.
	 * @param \WC_Product|null $parent_product  Parent product.
	 * @return string
	 */
	private function mpn( $product, $parent_product ): string {
		// An empty setting means "do not send an MPN".
		$chosen = (string) ( $this->settings['mpn_meta_key'] ?? 'f2000cs-updater-vendor' );

		if ( '' === $chosen ) {
			return '';
		}

		// The SKU instead of (or after) the supplier code, for feeds that need some identifier.
		$sku_only = self::MPN_SKU === $chosen;
		$keys     = $sku_only ? array() : array( self::MPN_SUPPLIER_THEN_SKU === $chosen ? 'f2000cs-updater-vendor' : $chosen );
		$sources  = array_filter( array( $product, $parent_product ) );

		foreach ( $sources as $source ) {
			foreach ( $keys as $key ) {
				$value = $source->get_meta( $key, true );

				if ( is_scalar( $value ) && '' !== (string) $value ) {
					return (string) $value;
				}
			}
		}

		if ( $sku_only || self::MPN_SUPPLIER_THEN_SKU === $chosen ) {
			foreach ( $sources as $source ) {
				if ( '' !== (string) $source->get_sku() ) {
					return (string) $source->get_sku();
				}
			}
		}

		return '';
	}

	/**
	 * Attributes of a parent product: name, all options, visible flag.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<int, array{name:string,value:string,visible:string}>
	 */
	private function product_attributes( $product ): array {
		$out = array();

		foreach ( (array) $product->get_attributes() as $attribute ) {
			if ( ! is_object( $attribute ) || ! method_exists( $attribute, 'is_taxonomy' ) ) {
				continue;
			}

			$values   = array();
			$term_ids = array();

			if ( $attribute->is_taxonomy() ) {
				$name = (string) wc_attribute_label( $attribute->get_name() );

				foreach ( (array) $attribute->get_terms() as $term ) {
					$values[]   = (string) $term->name;
					$term_ids[] = (string) $term->term_id;
				}
			} else {
				$name = (string) $attribute->get_name();

				foreach ( (array) $attribute->get_options() as $option ) {
					$values[] = (string) $option;
				}
			}

			$out[] = array(
				'name'     => $name,
				'value'    => implode( ', ', $values ),
				'visible'  => $attribute->get_visible() ? '1' : '0',
				'term_ids' => implode( ',', $term_ids ),
			);
		}

		return $out;
	}

	/**
	 * Names of the attributes a variable product's variations differ by, "|"-separated.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function variation_axes( $product ): string {
		$names = array();

		foreach ( (array) $product->get_attributes() as $attribute ) {
			if ( ! is_object( $attribute ) || ! method_exists( $attribute, 'get_variation' ) || ! $attribute->get_variation() ) {
				continue;
			}

			$names[] = $attribute->is_taxonomy() ? (string) wc_attribute_label( $attribute->get_name() ) : (string) $attribute->get_name();
		}

		return implode( '|', $names );
	}

	/**
	 * Chosen attribute values of a variation (empty values, "any", are skipped).
	 *
	 * @param \WC_Product $variation Variation.
	 * @param \WC_Product $parent_product    Parent product.
	 * @return array<int, array{name:string,value:string,visible:string}>
	 */
	private function variation_attributes( $variation, $parent_product ): array {
		// Original names of custom attributes by their sanitized key.
		$custom = array();

		foreach ( (array) $parent_product->get_attributes() as $attribute ) {
			if ( is_object( $attribute ) && method_exists( $attribute, 'is_taxonomy' ) && ! $attribute->is_taxonomy() ) {
				$custom[ sanitize_title( (string) $attribute->get_name() ) ] = (string) $attribute->get_name();
			}
		}

		$out = array();

		foreach ( (array) $variation->get_attributes() as $key => $value ) {
			$value = (string) $value;

			if ( '' === $value ) {
				continue;
			}

			$term_id = '';

			if ( taxonomy_exists( (string) $key ) ) {
				$name = (string) wc_attribute_label( (string) $key );
				$term = get_term_by( 'slug', $value, (string) $key );

				if ( $term && ! is_wp_error( $term ) ) {
					$value   = (string) $term->name;
					$term_id = (string) $term->term_id;
				}
			} else {
				$name = $custom[ (string) $key ] ?? (string) $key;
			}

			$out[] = array(
				'name'     => $name,
				'value'    => $value,
				'visible'  => '1',
				'term_ids' => $term_id,
			);
		}

		return $out;
	}
}
