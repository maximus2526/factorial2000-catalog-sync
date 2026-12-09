<?php
/**
 * «Характеристики Prom» of a product: values set by hand over the category mapping.
 *
 * The feed builds Prom characteristics from site attributes through the category
 * mapping (Prom_Recommendations::apply_params). A product may override any
 * characteristic of its Prom category. One product meta keeps only those
 * overrides; mapped values are never copied into the product, so they keep
 * following the attributes and the mapping.
 *
 * Meta _f2000cs_prom_chars, a JSON object keyed by the Prom attribute id (a
 * characteristic name works too, for values written by other tools):
 *
 *     {"4846":"Чорний","12971":["Поліестер","Бавовна"],"5":"1.2","4917":false}
 *
 * - a list characteristic takes an official Prom value: its Ukrainian or Russian
 *   name, or its value id;
 * - a multi-choice one takes a list (or a "|"- or comma-separated string);
 * - numbers take a number; yes/no takes «Так» or «Ні»; text takes any text;
 * - false: do not send this characteristic for the product.
 *
 * A value that does not fit the current category (the characteristic is not in
 * it, or the value is not on its official list) is kept but not exported, so a
 * category change never sends a value from another category.
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Per-product Prom characteristics.
 */
class Prom_Characteristics {

	/**
	 * Product meta with the overrides (JSON).
	 */
	const META = '_f2000cs_prom_chars';

	/**
	 * Row column with the overrides of a product.
	 */
	const COLUMN = 'Meta: prom_chars';

	/**
	 * Row column with the attributes a variable product's variations differ by ("|"-separated).
	 */
	const AXES_COLUMN = 'Meta: prom_axes';

	/**
	 * Characteristics by category.
	 *
	 * @var array<string, array<int, array>>
	 */
	private static $attributes = array();

	/**
	 * Official values by category and Prom attribute id.
	 *
	 * @var array<string, array<string, array<int, array{id:string,uk:string,ru:string}>>>
	 */
	private static $values_by_id = array();

	/**
	 * Official values by category and normalized characteristic name.
	 *
	 * @var array<string, array<string, array<int, array{id:string,uk:string,ru:string}>>>
	 */
	private static $values_by_name = array();

	/**
	 * Forget request caches.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$attributes     = array();
		self::$values_by_id   = array();
		self::$values_by_name = array();
	}

	// ------------------------------------------------------------------
	// Stored overrides
	// ------------------------------------------------------------------

	/**
	 * Read overrides from the stored JSON (or an array).
	 *
	 * @param mixed $raw Stored value.
	 * @return array<string, string|array<int,string>|false> Key => value, list, or false (do not send).
	 */
	public static function parse( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = '' !== trim( $raw ) ? json_decode( $raw, true ) : array();
		} elseif ( is_object( $raw ) ) {
			$raw = (array) $raw;
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();

		foreach ( $raw as $key => $value ) {
			$key   = Marketplace_Text::clean( (string) $key );
			$value = self::parse_value( $value );

			if ( '' !== $key && null !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * One stored value: text, a list of texts, or false; null when empty.
	 *
	 * @param mixed $value Value.
	 * @return string|array<int,string>|false|null
	 */
	private static function parse_value( $value ) {
		if ( false === $value ) {
			return false;
		}

		if ( true === $value ) {
			return 'Так';
		}

		if ( is_array( $value ) ) {
			$list = array();

			foreach ( $value as $item ) {
				$item = is_scalar( $item ) ? Marketplace_Text::clean( (string) $item ) : '';

				if ( '' !== $item && ! in_array( $item, $list, true ) ) {
					$list[] = $item;
				}
			}

			return $list ? $list : null;
		}

		$value = is_scalar( $value ) ? Marketplace_Text::clean( (string) $value ) : '';

		return '' !== $value ? $value : null;
	}

	/**
	 * Overrides as stored JSON ('' when there are none).
	 *
	 * @param array<string,mixed> $overrides Overrides.
	 * @return string
	 */
	public static function encode( array $overrides ): string {
		$overrides = self::parse( $overrides );

		// An object even when every key is a small number.
		return array() === $overrides ? '' : Marketplace_Text::json( (object) $overrides );
	}

	/**
	 * Overrides of a product.
	 *
	 * @param int $post_id Product id.
	 * @return array<string, string|array<int,string>|false>
	 */
	public static function load( int $post_id ): array {
		return self::parse( get_post_meta( $post_id, self::META, true ) );
	}

	/**
	 * Store the overrides of a product (none deletes the meta).
	 *
	 * @param int                 $post_id   Product id.
	 * @param array<string,mixed> $overrides Overrides.
	 * @return void
	 */
	public static function save( int $post_id, array $overrides ): void {
		$json = self::encode( $overrides );

		if ( '' === $json ) {
			delete_post_meta( $post_id, self::META );
			return;
		}

		// update_post_meta() unslashes: keep the backslashes of the JSON.
		update_post_meta( $post_id, self::META, function_exists( 'wp_slash' ) ? wp_slash( $json ) : $json );
	}

	// ------------------------------------------------------------------
	// Prom reference data
	// ------------------------------------------------------------------

	/**
	 * Characteristics of a Prom category: the recommended ones first, then every other one.
	 *
	 * The key is the Prom attribute id; a recommended name missing from the full
	 * list is keyed by its name.
	 *
	 * @param string|int $category Prom category id.
	 * @return array<int, array{key:string,id:string,name:string,name_ru:string,type:string,unit:string,recommended:bool}>
	 */
	public static function attributes( $category ): array {
		$category = Prom_Categories::sanitize_id( $category );

		if ( '' === $category ) {
			return array();
		}

		if ( isset( self::$attributes[ $category ] ) ) {
			return self::$attributes[ $category ];
		}

		$categories = Prom_Recommendations::categories( array( $category ) );
		$out        = array();

		foreach ( (array) ( $categories[ $category ]['attrs'] ?? array() ) as $attr ) {
			$id   = (string) ( $attr['id'] ?? '' );
			$name = (string) ( $attr['name'] ?? '' );
			$item = array(
				'key'         => '' !== $id ? $id : $name,
				'id'          => $id,
				'name'        => $name,
				'name_ru'     => (string) ( $attr['name_ru'] ?? '' ),
				'type'        => (string) ( $attr['type'] ?? '' ),
				'unit'        => (string) ( $attr['unit'] ?? '' ),
				'recommended' => ! empty( $attr['recommended'] ),
			);

			// A recommended name without a known type is a list when Prom has values for it.
			if ( '' === $item['type'] ) {
				$item['type'] = array() !== self::values( $category, $item ) ? 'singleselect' : 'free';
			}

			$out[] = $item;
		}

		self::$attributes[ $category ] = $out;

		return $out;
	}

	/**
	 * Official values of a characteristic in a category.
	 *
	 * @param string|int $category Prom category id.
	 * @param array      $attr     Characteristic (attributes()).
	 * @return array<int, array{id:string,uk:string,ru:string}>
	 */
	public static function values( $category, array $attr ): array {
		$category = Prom_Categories::sanitize_id( $category );

		if ( '' === $category ) {
			return array();
		}

		if ( ! isset( self::$values_by_id[ $category ] ) ) {
			self::index_values( $category );
		}

		$id = (string) ( $attr['id'] ?? '' );

		if ( '' !== $id && isset( self::$values_by_id[ $category ][ $id ] ) ) {
			return self::$values_by_id[ $category ][ $id ];
		}

		foreach ( array( $attr['name'] ?? '', $attr['name_ru'] ?? '' ) as $name ) {
			$norm = Prom_Recommendations::normalize( $name );

			if ( '' !== $norm && isset( self::$values_by_name[ $category ][ $norm ] ) ) {
				return self::$values_by_name[ $category ][ $norm ];
			}
		}

		return array();
	}

	/**
	 * Index a category's official values by attribute id and by characteristic name.
	 *
	 * @param string $category Prom category id.
	 * @return void
	 */
	private static function index_values( string $category ): void {
		$by_id   = array();
		$by_name = array();

		foreach ( Prom_Values::rows( $category ) as $row ) {
			$item = array(
				'id' => (string) $row['value_id'],
				'uk' => (string) $row['value_uk'],
				'ru' => (string) $row['value_ru'],
			);

			if ( '' !== (string) $row['attribute_id'] ) {
				$by_id[ (string) $row['attribute_id'] ][] = $item;
			}

			$norm = Prom_Recommendations::normalize( $row['attribute_uk'] );

			if ( '' !== $norm ) {
				$by_name[ $norm ][] = $item;
			}
		}

		self::$values_by_id[ $category ]   = $by_id;
		self::$values_by_name[ $category ] = $by_name;
	}

	/**
	 * Official spelling of a value (Ukrainian), or null when it is not on the list.
	 *
	 * A characteristic Prom gave no values for accepts any value.
	 *
	 * @param string|int $category Prom category id.
	 * @param array      $attr     Characteristic.
	 * @param string     $value    Value, its Russian name or its value id.
	 * @return string|null
	 */
	public static function official_value( $category, array $attr, string $value ): ?string {
		$value = Marketplace_Text::clean( $value );

		if ( '' === $value ) {
			return null;
		}

		$values = self::values( $category, $attr );

		if ( array() === $values ) {
			return $value;
		}

		$low = Marketplace_Text::lower( $value );

		foreach ( $values as $item ) {
			if ( $low === Marketplace_Text::lower( $item['uk'] ) || ( '' !== $item['ru'] && $low === Marketplace_Text::lower( $item['ru'] ) ) || $value === $item['id'] ) {
				return '' !== $item['uk'] ? $item['uk'] : $item['ru'];
			}
		}

		return null;
	}

	// ------------------------------------------------------------------
	// Checking a value
	// ------------------------------------------------------------------

	/**
	 * A value as the feed sends it, or null when it does not fit the characteristic.
	 *
	 * @param array      $attr     Characteristic (attributes()).
	 * @param mixed      $value    Value or list.
	 * @param string|int $category Prom category id.
	 * @return string|null
	 */
	public static function clean( array $attr, $value, $category ): ?string {
		$type  = (string) ( $attr['type'] ?? '' );
		$items = is_array( $value ) ? array_values( $value ) : array( (string) $value );
		$first = Marketplace_Text::clean( (string) ( $items[0] ?? '' ) );

		switch ( $type ) {
			case 'real':
			case 'integer':
				return self::clean_number( $first, 'integer' === $type );

			case 'bool':
				return self::clean_yes_no( $first );

			case 'multiselect':
				$choices = self::clean_choices( $attr, $value, $category );

				return $choices ? implode( ', ', $choices ) : null;

			case 'singleselect':
				return '' !== $first ? self::official_value( $category, $attr, $first ) : null;
		}

		$text = Marketplace_Text::clean( implode( ', ', array_map( 'strval', $items ) ) );

		return '' !== $text ? $text : null;
	}

	/**
	 * Official values of a multi-choice characteristic; values not on the list are dropped.
	 *
	 * @param array      $attr     Characteristic.
	 * @param mixed      $value    List, or a "|"- or comma-separated string.
	 * @param string|int $category Prom category id.
	 * @return array<int,string>
	 */
	public static function clean_choices( array $attr, $value, $category ): array {
		if ( ! is_array( $value ) ) {
			$text  = Marketplace_Text::clean( (string) $value );
			$value = preg_split( false !== strpos( $text, '|' ) ? '/\s*\|\s*/u' : '/\s*,\s*/u', $text );
		}

		$out = array();

		foreach ( (array) $value as $item ) {
			$official = self::official_value( $category, $attr, (string) $item );

			if ( null !== $official && ! in_array( $official, $out, true ) ) {
				$out[] = $official;
			}
		}

		return $out;
	}

	/**
	 * A number with a dot; an integer characteristic takes whole numbers only.
	 *
	 * @param string $value   Value ("1,5", "1 200").
	 * @param bool   $integer Whole numbers only.
	 * @return string|null
	 */
	private static function clean_number( string $value, bool $integer ): ?string {
		$number = str_replace( array( ' ', "\u{00A0}", ',' ), array( '', '', '.' ), $value );

		if ( '' === $number || ! is_numeric( $number ) ) {
			return null;
		}

		if ( $integer ) {
			return floor( (float) $number ) === (float) $number ? (string) (int) $number : null;
		}

		return (string) ( 0 + $number );
	}

	/**
	 * «Так» or «Ні» from the usual spellings of yes and no.
	 *
	 * @param string $value Value.
	 * @return string|null
	 */
	private static function clean_yes_no( string $value ): ?string {
		$low = Marketplace_Text::lower( $value );

		if ( in_array( $low, array( 'так', 'да', 'yes', 'true', '1', '+' ), true ) ) {
			return 'Так';
		}

		if ( in_array( $low, array( 'ні', 'нет', 'no', 'false', '0', '-' ), true ) ) {
			return 'Ні';
		}

		return null;
	}

	// ------------------------------------------------------------------
	// Overrides of a category
	// ------------------------------------------------------------------

	/**
	 * The characteristic an override key stands for: its id (key), or its name.
	 *
	 * @param string           $key        Override key.
	 * @param array<int,array> $attributes Characteristics (attributes()).
	 * @return array|null
	 */
	public static function attribute_for( string $key, array $attributes ): ?array {
		foreach ( $attributes as $attr ) {
			if ( $attr['key'] === $key ) {
				return $attr;
			}
		}

		$norm = Prom_Recommendations::normalize( $key );

		if ( '' === $norm ) {
			return null;
		}

		foreach ( $attributes as $attr ) {
			if ( in_array( $norm, self::names( $attr ), true ) ) {
				return $attr;
			}
		}

		return null;
	}

	/**
	 * Normalized Ukrainian and Russian names of a characteristic.
	 *
	 * @param array $attr Characteristic.
	 * @return array<int,string>
	 */
	public static function names( array $attr ): array {
		return array_values(
			array_unique(
				array_filter(
					array(
						Prom_Recommendations::normalize( $attr['name'] ?? '' ),
						Prom_Recommendations::normalize( $attr['name_ru'] ?? '' ),
					)
				)
			)
		);
	}

	/**
	 * Match overrides to the characteristics of a category.
	 *
	 * An id key wins over a name key of the same characteristic.
	 *
	 * @param array<string,mixed> $overrides  Overrides (parse()).
	 * @param array<int,array>    $attributes Characteristics (attributes()).
	 * @param string|int          $category   Prom category id.
	 * @return array{active: array<string, array{attr:array,value:string|false,raw:mixed,key:string}>, stale: array<string, array{value:mixed,reason:string,attr:?array}>}
	 */
	public static function resolve( array $overrides, array $attributes, $category ): array {
		$active = array();
		$stale  = array();

		foreach ( $overrides as $key => $value ) {
			$key  = (string) $key;
			$attr = self::attribute_for( $key, $attributes );

			if ( null === $attr ) {
				$stale[ $key ] = array(
					'value'  => $value,
					'reason' => 'missing',
					'attr'   => null,
				);
				continue;
			}

			if ( isset( $active[ $attr['key'] ] ) && $key !== $attr['key'] ) {
				continue;
			}

			$clean = false === $value ? false : self::clean( $attr, $value, $category );

			if ( null === $clean ) {
				$stale[ $key ] = array(
					'value'  => $value,
					'reason' => 'invalid',
					'attr'   => $attr,
				);
				continue;
			}

			$active[ $attr['key'] ] = array(
				'attr'  => $attr,
				'value' => $clean,
				'raw'   => $value,
				'key'   => $key,
			);
		}

		return array(
			'active' => $active,
			'stale'  => $stale,
		);
	}

	/**
	 * Normalized names a variable product's variations differ by, and the Prom names
	 * the category mapping gives them.
	 *
	 * @param string              $axes     "|"-separated attribute names (AXES_COLUMN).
	 * @param string|int          $category Prom category id.
	 * @param array<string,mixed> $settings Feed settings.
	 * @return array<int,string>
	 */
	public static function axis_names( string $axes, $category, array $settings ): array {
		$out = array();

		foreach ( explode( '|', $axes ) as $name ) {
			$norm = Prom_Recommendations::normalize( $name );

			if ( '' !== $norm ) {
				$out[ $norm ] = true;
			}
		}

		if ( array() === $out ) {
			return array();
		}

		foreach ( self::mapping_sources( $category, $settings ) as $prom_norm => $site_key ) {
			if ( isset( $out[ Prom_Recommendations::normalize( Prom_Recommendations::site_label( $site_key ) ) ] ) ) {
				$out[ $prom_norm ] = true;
			}
		}

		return array_keys( $out );
	}

	/**
	 * Whether a characteristic comes from the variations (sizes, colours of each variation).
	 *
	 * @param array             $attr Characteristic.
	 * @param array<int,string> $axes axis_names().
	 * @return bool
	 */
	public static function is_axis( array $attr, array $axes ): bool {
		return array() !== array_intersect( self::names( $attr ), $axes );
	}

	// ------------------------------------------------------------------
	// Feed
	// ------------------------------------------------------------------

	/**
	 * Apply the product's overrides to an offer's params (after the category mapping).
	 *
	 * A set value replaces what the mapping gave under that characteristic; false
	 * removes it. Characteristics the variations differ by are left to them.
	 *
	 * @param array<int, array{0:string,1:string}> $params     Name/value pairs.
	 * @param string|int                           $category   Prom category of the offer.
	 * @param array<string,mixed>                  $settings   Feed settings.
	 * @param array<string,string>                 $row        Offer row.
	 * @param array<string,string>|null            $parent_row Parent row (a variation's product).
	 * @return array<int, array{0:string,1:string}>
	 */
	public static function apply_overrides( array $params, $category, array $settings, array $row, $parent_row = null ): array {
		$product   = is_array( $parent_row ) ? $parent_row : $row;
		$overrides = self::parse( (string) ( $product[ self::COLUMN ] ?? '' ) );
		$category  = Prom_Categories::sanitize_id( $category );

		if ( array() === $overrides || '' === $category ) {
			return $params;
		}

		$resolved = self::resolve( $overrides, self::attributes( $category ), $category );

		if ( array() === $resolved['active'] ) {
			return $params;
		}

		$axes = self::axis_names( (string) ( $product[ self::AXES_COLUMN ] ?? '' ), $category, $settings );

		foreach ( $resolved['active'] as $entry ) {
			$attr = $entry['attr'];

			if ( self::is_axis( $attr, $axes ) ) {
				continue;
			}

			$names  = self::names( $attr );
			$params = array_values(
				array_filter(
					$params,
					static function ( $pair ) use ( $names ) {
						return ! in_array( Prom_Recommendations::normalize( $pair[0] ?? '' ), $names, true );
					}
				)
			);

			if ( false !== $entry['value'] ) {
				$params[] = array( $attr['name'], (string) $entry['value'] );
			}
		}

		return $params;
	}

	// ------------------------------------------------------------------
	// Product editor
	// ------------------------------------------------------------------

	/**
	 * What the feed sends for each characteristic of a product, and why.
	 *
	 * Each row is the characteristic plus:
	 * - state: mapped, manual, off, empty or axis (the variations set it);
	 * - mapped, mapped_values: what the mapping gives; mapped_from, mapped_key: the
	 *   site attribute it comes from; mapped_official: whether that value is on
	 *   Prom's list (null for characteristics without a list);
	 * - manual, manual_values: the value set by hand, as sent and as a list.
	 *
	 * @param string|int                           $category  Prom category id.
	 * @param array<int, array{0:string,1:string}> $params    The product's params after the mapping.
	 * @param array<string,mixed>                  $overrides Overrides (parse()).
	 * @param array<string,mixed>                  $settings  Feed settings.
	 * @param string                               $axes      AXES_COLUMN of the product.
	 * @return array{rows: array<int, array>, stale: array<string, array>}
	 */
	public static function product_rows( $category, array $params, array $overrides, array $settings, string $axes = '' ): array {
		$category   = Prom_Categories::sanitize_id( $category );
		$attributes = self::attributes( $category );
		$resolved   = self::resolve( $overrides, $attributes, $category );
		$axis_names = self::axis_names( $axes, $category, $settings );
		$sources    = self::mapping_sources( $category, $settings );
		$mapped     = self::mapped_values( $params );
		$rows       = array();

		foreach ( $attributes as $attr ) {
			$rows[] = self::product_row( $attr, $category, $mapped, $sources, $resolved['active'][ $attr['key'] ] ?? null, self::is_axis( $attr, $axis_names ) );
		}

		return array(
			'rows'  => $rows,
			'stale' => $resolved['stale'],
		);
	}

	/**
	 * Site attribute keys of a category's mapping, by normalized Prom name.
	 *
	 * @param string|int          $category Prom category id.
	 * @param array<string,mixed> $settings Feed settings.
	 * @return array<string,string>
	 */
	private static function mapping_sources( $category, array $settings ): array {
		$map = Prom_Recommendations::map_from_settings( $settings );
		$out = array();

		foreach ( (array) ( $map[ Prom_Categories::sanitize_id( $category ) ] ?? array() ) as $prom_name => $site_key ) {
			$norm = Prom_Recommendations::normalize( $prom_name );

			if ( '' !== $norm ) {
				$out[ $norm ] = (string) $site_key;
			}
		}

		return $out;
	}

	/**
	 * Values of the mapped params by normalized name, with the name they went out under.
	 *
	 * @param array<int, array{0:string,1:string}> $params Params after the mapping.
	 * @return array<string, array{name:string,values:array<int,string>}>
	 */
	private static function mapped_values( array $params ): array {
		$out = array();

		foreach ( $params as $pair ) {
			$norm  = Prom_Recommendations::normalize( $pair[0] ?? '' );
			$value = Marketplace_Text::clean( (string) ( $pair[1] ?? '' ) );

			if ( '' === $norm || '' === $value ) {
				continue;
			}

			if ( ! isset( $out[ $norm ] ) ) {
				$out[ $norm ] = array(
					'name'   => (string) $pair[0],
					'values' => array(),
				);
			}

			if ( ! in_array( $value, $out[ $norm ]['values'], true ) ) {
				$out[ $norm ]['values'][] = $value;
			}
		}

		return $out;
	}

	/**
	 * One characteristic of a product (see product_rows()).
	 *
	 * @param array                $attr     Characteristic.
	 * @param string               $category Prom category id.
	 * @param array<string,array>  $mapped   mapped_values().
	 * @param array<string,string> $sources  mapping_sources().
	 * @param array|null           $entry    Its active override.
	 * @param bool                 $axis     Set by the variations.
	 * @return array
	 */
	private static function product_row( array $attr, string $category, array $mapped, array $sources, $entry, bool $axis ): array {
		$found = null;
		$key   = '';

		foreach ( self::names( $attr ) as $norm ) {
			$found = $found ?? ( $mapped[ $norm ] ?? null );
			$key   = '' !== $key ? $key : ( $sources[ $norm ] ?? '' );
		}

		$values = null !== $found ? $found['values'] : array();
		$from   = '' !== $key ? Prom_Recommendations::site_label( $key ) : ( null !== $found ? $found['name'] : '' );

		if ( $axis ) {
			$state = 'axis';
		} elseif ( null !== $entry ) {
			$state = false === $entry['value'] ? 'off' : 'manual';
		} else {
			$state = $values ? 'mapped' : 'empty';
		}

		$manual = 'manual' === $state ? (string) $entry['value'] : '';

		return array_merge(
			$attr,
			array(
				'state'           => $state,
				'mapped'          => implode( ', ', $values ),
				'mapped_values'   => $values,
				'mapped_from'     => $from,
				'mapped_key'      => $key,
				'mapped_official' => self::all_official( $category, $attr, $values ),
				'manual'          => $manual,
				'manual_values'   => 'manual' === $state && 'multiselect' === $attr['type'] ? self::clean_choices( $attr, $entry['raw'], $category ) : ( '' !== $manual ? array( $manual ) : array() ),
			)
		);
	}

	/**
	 * Whether every value is on Prom's list; null for characteristics without a list or no values.
	 *
	 * @param string            $category Prom category id.
	 * @param array             $attr     Characteristic.
	 * @param array<int,string> $values   Values.
	 * @return bool|null
	 */
	private static function all_official( string $category, array $attr, array $values ): ?bool {
		if ( ! $values || ! in_array( $attr['type'], array( 'singleselect', 'multiselect' ), true ) ) {
			return null;
		}

		foreach ( $values as $value ) {
			if ( null === self::official_value( $category, $attr, $value ) ) {
				return false;
			}
		}

		return true;
	}
}
