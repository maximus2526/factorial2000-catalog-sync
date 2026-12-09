<?php
/**
 * «Характеристики Prom» in and out of the site in bulk, for filling them outside
 * WordPress (a language model, a spreadsheet) and bringing the result back.
 *
 * Export: one JSON line per product with the characteristics still empty in its
 * Prom category, what is already known about it, and its text; the lists of
 * official values go to a separate dictionary, once per category.
 *
 * Import: only empty characteristics are filled; every value is checked with
 * Prom_Characteristics::clean(), as the product editor and the feed do. The
 * meta before the change is kept for a restore.
 *
 * Premium-only file (lives in /includes/marketplace/).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Bulk export / import of product characteristics for Prom.
 */
class Prom_Chars_Exchange {

	/**
	 * Characters of product text in an export line.
	 */
	const TEXT_LIMIT = 3000;

	/**
	 * Context of a product as the editor builds it (category, row, settings).
	 *
	 * @param int $post_id Product id.
	 * @return array|null Null when it is not a product.
	 */
	public static function context( int $post_id ): ?array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;

		if ( ! is_object( $product ) || ! class_exists( Prom_Characteristics_Admin::class ) ) {
			return null;
		}

		return Prom_Characteristics_Admin::context( $product, $post_id );
	}

	/**
	 * Characteristics of a product keyed by their key (product_rows()).
	 *
	 * @param array $ctx Context.
	 * @return array<string, array>
	 */
	private static function rows( array $ctx ): array {
		if ( '' === (string) $ctx['category'] ) {
			return array();
		}

		$data = Prom_Characteristics_Admin::rows_data( $ctx, (string) $ctx['category'] );

		return array_column( $data['rows'], null, 'key' );
	}

	/**
	 * Export line of a product, or null when it has no Prom category.
	 *
	 * @param array $ctx Context.
	 * @return array|null
	 */
	public static function export_item( array $ctx ): ?array {
		$category = (string) $ctx['category'];

		if ( '' === $category ) {
			return null;
		}

		$row   = (array) $ctx['row'];
		$fill  = array();
		$known = array();

		foreach ( self::rows( $ctx ) as $item ) {
			switch ( $item['state'] ) {
				case 'empty':
					$fill[] = array(
						'key'         => (string) $item['key'],
						'name'        => $item['name'],
						'type'        => $item['type'],
						'unit'        => $item['unit'],
						'recommended' => (bool) $item['recommended'],
					);
					break;

				case 'mapped':
					$known[ $item['name'] ] = $item['mapped'];
					break;

				case 'manual':
					$known[ $item['name'] ] = $item['manual'];
					break;

				case 'axis':
					$known[ $item['name'] ] = '(у різновидах)';
					break;
			}
		}

		return array(
			'id'              => (int) $ctx['id'],
			'sku'             => (string) ( $row['SKU'] ?? '' ),
			'type'            => (string) ( $row['Type'] ?? '' ),
			'name'            => self::ukrainian( (string) ( $row['Name'] ?? '' ) ),
			'url'             => (string) ( $row['Permalink'] ?? '' ),
			'category'        => array(
				'id'     => $category,
				'path'   => Prom_Categories::path( $category ),
				'source' => '' !== (string) $ctx['manual'] && (string) $ctx['manual'] !== (string) $ctx['mapped'] ? 'manual' : 'mapped',
			),
			'brand'           => self::ukrainian( (string) ( $row['Brands'] ?? '' ) ),
			'text'            => self::text( $row ),
			'site_attributes' => self::site_attributes( $row ),
			'known'           => $known,
			'fill'            => $fill,
		);
	}

	/**
	 * Dictionary of a category: every characteristic with its official values.
	 *
	 * @param string $category Prom category id.
	 * @return array<string, array{name:string,type:string,unit:string,values:array<int,string>}>
	 */
	public static function dictionary( string $category ): array {
		$out = array();

		foreach ( Prom_Characteristics::attributes( $category ) as $attr ) {
			$values = array();

			foreach ( Prom_Characteristics::values( $category, $attr ) as $value ) {
				$label = '' !== $value['uk'] ? $value['uk'] : $value['ru'];

				if ( '' !== $label && ! in_array( $label, $values, true ) ) {
					$values[] = $label;
				}
			}

			$out[ (string) $attr['key'] ] = array(
				'name'   => $attr['name'],
				'type'   => $attr['type'],
				'unit'   => $attr['unit'],
				'values' => $values,
			);
		}

		return $out;
	}

	/**
	 * Fill a product's empty characteristics.
	 *
	 * A value is written only where the characteristic is empty (neither mapped
	 * nor set by hand) unless overwrite is on; a characteristic the variations
	 * differ by is never written. Values that do not fit are reported, not saved.
	 *
	 * @param array               $ctx       Context.
	 * @param array<string,mixed> $values    Values by characteristic key (id or name).
	 * @param bool                $dry_run   Check only.
	 * @param bool                $overwrite Also replace mapped and hand-set values.
	 * @return array{status:string, before:string, changes:array<int,array>, rejected:array<int,array>, skipped:array<int,array>}
	 */
	public static function import_item( array $ctx, array $values, bool $dry_run = false, bool $overwrite = false ): array {
		$post_id  = (int) $ctx['id'];
		$category = (string) $ctx['category'];
		$before   = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $post_id, Prom_Characteristics::META, true ) : '';
		$report   = array(
			'status'   => 'unchanged',
			'before'   => $before,
			'changes'  => array(),
			'rejected' => array(),
			'skipped'  => array(),
		);

		if ( '' === $category ) {
			$report['status'] = 'no_category';

			return $report;
		}

		$attributes = Prom_Characteristics::attributes( $category );
		$rows       = self::rows( $ctx );
		$overrides  = Prom_Characteristics::load( $post_id );

		foreach ( $values as $key => $value ) {
			$key  = (string) $key;
			$attr = Prom_Characteristics::attribute_for( $key, $attributes );

			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}

			if ( null === $attr ) {
				$report['rejected'][] = array( $key, self::show( $value ), 'not in the category' );
				continue;
			}

			$state = (string) ( $rows[ $attr['key'] ]['state'] ?? 'empty' );

			if ( 'axis' === $state || ( 'empty' !== $state && ! $overwrite ) ) {
				$report['skipped'][] = array( $attr['key'], $attr['name'], $state );
				continue;
			}

			$clean = Prom_Characteristics::clean( $attr, $value, $category );

			if ( null === $clean ) {
				$report['rejected'][] = array( $attr['key'], self::show( $value ), 'does not fit «' . $attr['name'] . '»' );
				continue;
			}

			$stored = 'multiselect' === $attr['type'] ? Prom_Characteristics::clean_choices( $attr, $value, $category ) : $clean;
			$was    = 'manual' === $state ? (string) $rows[ $attr['key'] ]['manual'] : (string) ( $rows[ $attr['key'] ]['mapped'] ?? '' );

			$overrides[ (string) $attr['key'] ] = $stored;
			$report['changes'][]                = array( $attr['key'], $attr['name'], $was, $clean );
		}

		if ( array() === $report['changes'] ) {
			return $report;
		}

		$report['status'] = $dry_run ? 'would_change' : 'changed';

		if ( ! $dry_run ) {
			Prom_Characteristics::save( $post_id, $overrides );
		}

		return $report;
	}

	/**
	 * Put a product's meta back as a backup line has it ('' deletes it).
	 *
	 * @param int    $post_id Product id.
	 * @param string $raw     Stored JSON.
	 * @return void
	 */
	public static function restore( int $post_id, string $raw ): void {
		if ( '' === $raw ) {
			delete_post_meta( $post_id, Prom_Characteristics::META );
			return;
		}

		update_post_meta( $post_id, Prom_Characteristics::META, function_exists( 'wp_slash' ) ? wp_slash( $raw ) : $raw );
	}

	/**
	 * Ukrainian variant of a possibly multilingual field.
	 *
	 * @param string $text Field value.
	 * @return string
	 */
	private static function ukrainian( string $text ): string {
		$parts = Prom_Feed::split_languages( $text );

		return Marketplace_Text::clean( (string) $parts[1] );
	}

	/**
	 * Product text without markup: description, else the short one.
	 *
	 * @param array $row Product row.
	 * @return string
	 */
	private static function text( array $row ): string {
		$raw = (string) ( $row['Description'] ?? '' );

		if ( '' === Marketplace_Text::clean( wp_strip_all_tags( $raw ) ) ) {
			$raw = (string) ( $row['Short description'] ?? '' );
		}

		$text = self::ukrainian( $raw );
		$text = function_exists( 'strip_shortcodes' ) ? strip_shortcodes( $text ) : $text;
		$text = html_entity_decode( Marketplace_Text::strip_tags_to_space( $text ), ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		$text = Marketplace_Text::clean( (string) preg_replace( '/ ([,.;:!?])/u', '$1', $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::TEXT_LIMIT ) : substr( $text, 0, self::TEXT_LIMIT );
	}

	/**
	 * Attributes of the product on the site, by name.
	 *
	 * @param array $row Product row.
	 * @return array<string,string>
	 */
	private static function site_attributes( array $row ): array {
		$out = array();

		for ( $i = 1; $i <= 13; $i++ ) {
			$name  = self::ukrainian( (string) ( $row[ "Attribute {$i} name" ] ?? '' ) );
			$value = self::ukrainian( (string) ( $row[ "Attribute {$i} value(s)" ] ?? '' ) );

			if ( '' !== $name && '' !== $value ) {
				$out[ $name ] = $value;
			}
		}

		return $out;
	}

	/**
	 * A value for a report line.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function show( $value ): string {
		return is_array( $value ) ? implode( ' | ', array_map( 'strval', $value ) ) : (string) $value;
	}
}
