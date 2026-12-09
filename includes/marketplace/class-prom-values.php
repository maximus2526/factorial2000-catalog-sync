<?php
/**
 * Prom.ua category characteristic values (bundled data).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Search official values for a Prom category.
 */
class Prom_Values {

	/**
	 * File with the value list.
	 *
	 * @return string
	 */
	public static function file(): string {
		/**
		 * Filters the file with Prom characteristic values.
		 *
		 * @param string $file Absolute path.
		 */
		return (string) apply_filters( 'f2000cs_prom_values_file', __DIR__ . '/data/prom-values.tsv' );
	}

	/**
	 * All rows: category_id => list of values.
	 *
	 * The full list takes tens of megabytes; code that needs one category reads it
	 * with rows().
	 *
	 * @return array<string, array<int, array{value_id:string,attribute_id:string,attribute_uk:string,attribute_ru:string,value_uk:string,value_ru:string}>>
	 */
	public static function all(): array {
		$data = array();

		foreach ( self::lines() as $line ) {
			$row = self::parse_line( $line );

			if ( null !== $row ) {
				$data[ $row['category_id'] ][] = $row['value'];
			}
		}

		return $data;
	}

	/**
	 * Values of one category.
	 *
	 * The file is grouped by category, so only that block is parsed.
	 *
	 * @param string|int $category_id Prom category id.
	 * @return array<int, array{value_id:string,attribute_id:string,attribute_uk:string,attribute_ru:string,value_uk:string,value_ru:string}>
	 */
	public static function rows( $category_id ): array {
		static $cache = array();

		$category_id = Prom_Categories::sanitize_id( $category_id );
		$file        = self::file();

		if ( '' === $category_id ) {
			return array();
		}

		if ( isset( $cache[ $file ][ $category_id ] ) ) {
			return $cache[ $file ][ $category_id ];
		}

		$prefix = $category_id . "\t";
		$rows   = array();

		foreach ( self::lines() as $line ) {
			if ( 0 !== strncmp( $line, $prefix, strlen( $prefix ) ) ) {
				if ( $rows ) {
					break;
				}

				continue;
			}

			$row = self::parse_line( $line );

			if ( null !== $row ) {
				$rows[] = $row['value'];
			}
		}

		$cache[ $file ][ $category_id ] = $rows;

		return $rows;
	}

	/**
	 * Lines of the value file, read one at a time.
	 *
	 * @return \Generator<int,string>
	 */
	private static function lines(): \Generator {
		$file = self::file();

		if ( ! is_readable( $file ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Bundled read-only data file.
		$handle = fopen( $file, 'rb' );

		if ( false === $handle ) {
			return;
		}

		try {
			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Streaming read.
				$line = rtrim( $line, "\r\n" );

				if ( '' !== $line && '#' !== $line[0] ) {
					yield $line;
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Bundled read-only data file.
			fclose( $handle );
		}
	}

	/**
	 * One value row of the file.
	 *
	 * @param string $line Tab-separated line.
	 * @return array{category_id:string,value:array{value_id:string,attribute_id:string,attribute_uk:string,attribute_ru:string,value_uk:string,value_ru:string}}|null
	 */
	private static function parse_line( string $line ): ?array {
		$parts = explode( "\t", $line );

		if ( count( $parts ) < 7 ) {
			return null;
		}

		// Values come from a scraped list; a stray carriage return would reach
		// the Prom feed and break the official value match. Normalise it here.
		$parts = array_map(
			static function ( $part ) {
				return trim( str_replace( "\r", ' ', (string) $part ) );
			},
			$parts
		);

		list( $category_id, $attribute_id, $attribute_uk, $attribute_ru, $value_id, $value_uk, $value_ru ) = $parts;

		if ( '' === $category_id || '' === $value_id || ( '' === $value_uk && '' === $value_ru ) ) {
			return null;
		}

		return array(
			'category_id' => $category_id,
			'value'       => array(
				'value_id'     => $value_id,
				'attribute_id' => $attribute_id,
				'attribute_uk' => $attribute_uk,
				'attribute_ru' => $attribute_ru,
				'value_uk'     => $value_uk,
				'value_ru'     => $value_ru,
			),
		);
	}

	/**
	 * Whether a value is an official value of a category attribute.
	 *
	 * Unknown categories and attributes return null: the bundled list may be
	 * older than Prom, so absence there must not veto a mapped value.
	 *
	 * @param string $category_id Prom category id.
	 * @param string $attribute   Official attribute name.
	 * @param string $value       Value to check.
	 * @return bool|null
	 */
	public static function is_official( string $category_id, string $attribute, string $value ): ?bool {
		$category_id = Prom_Categories::sanitize_id( $category_id );
		$attribute   = trim( $attribute );
		$value       = trim( $value );

		if ( '' === $category_id || '' === $attribute || '' === $value ) {
			return null;
		}

		$rows = self::rows( $category_id );

		if ( array() === $rows ) {
			return null;
		}

		$known = false;

		foreach ( $rows as $row ) {
			if ( self::same( $row['attribute_uk'], $attribute ) || self::same( $row['attribute_ru'], $attribute ) ) {
				$known = true;

				if ( self::same( $row['value_uk'], $value ) || self::same( $row['value_ru'], $value ) ) {
					return true;
				}
			}
		}

		return $known ? false : null;
	}

	/**
	 * Case-insensitive comparison of official names.
	 *
	 * @param string $a First string.
	 * @param string $b Second string.
	 * @return bool
	 */
	private static function same( string $a, string $b ): bool {
		return '' !== trim( $a ) && Marketplace_Text::lower( trim( $a ) ) === Marketplace_Text::lower( trim( $b ) );
	}

	/**
	 * Search values in one Prom category.
	 *
	 * @param string $category_id Prom category id.
	 * @param string $query       Search text.
	 * @param int    $limit       Maximum results.
	 * @return array<int, array{id:string,text:string,value:string,value_uk:string,value_ru:string}>
	 */
	public static function search( string $category_id, string $query = '', int $limit = 30 ): array {
		$category_id = Prom_Categories::sanitize_id( $category_id );
		$query       = Marketplace_Text::lower( Marketplace_Text::clean( $query ) );

		if ( '' === $category_id ) {
			return array();
		}

		$rows = self::rows( $category_id );
		$out  = array();

		foreach ( $rows as $row ) {
			$value_uk = (string) $row['value_uk'];
			$value_ru = (string) $row['value_ru'];
			$label    = '' !== $value_uk ? $value_uk : $value_ru;
			$haystack = Marketplace_Text::lower( $value_uk . ' ' . $value_ru . ' ' . $row['attribute_uk'] . ' ' . $row['attribute_ru'] . ' ' . $row['value_id'] );

			if ( '' !== $query && false === strpos( $haystack, $query ) ) {
				continue;
			}

			$out[] = array(
				'id'       => (string) $row['value_id'],
				'text'     => (string) $row['attribute_uk'] . ': ' . $label,
				'value'    => $label,
				'value_uk' => $value_uk,
				'value_ru' => $value_ru,
			);

			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}
}
