<?php
/**
 * Store-specific blocks removed from product descriptions before they reach a marketplace.
 *
 * Shops put text into descriptions that only makes sense on their own site: guide callouts,
 * links to the FAQ page, notes for buyers. A marketplace shows it out of context, so the feed
 * settings list what to cut, one rule per line:
 *
 *   .css-class    every element with this class, with its content
 *   /url/path/    every paragraph that links to a URL containing this path
 *   any text      every paragraph that contains this text
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Description cleanup rules.
 */
class Marketplace_Description_Cleanup {

	/**
	 * Elements a class rule removes.
	 */
	const CLASS_TAGS = 'p|div|section|aside|blockquote|span|li|ul|ol|h[1-6]|figure|table';

	/**
	 * Rules from the settings text.
	 *
	 * @param string $text One rule per line; empty lines are ignored.
	 * @return array<int, array{type:string,value:string}>
	 */
	public static function parse_rules( string $text ): array {
		$rules = array();

		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$line = trim( (string) $line );

			if ( '' === $line ) {
				continue;
			}

			if ( preg_match( '/^\.([A-Za-z_][A-Za-z0-9_-]*)$/', $line, $m ) ) {
				$rules[] = array(
					'type'  => 'class',
					'value' => $m[1],
				);
			} elseif ( '/' === $line[0] ) {
				$rules[] = array(
					'type'  => 'link',
					'value' => $line,
				);
			} else {
				$rules[] = array(
					'type'  => 'text',
					'value' => $line,
				);
			}
		}

		return $rules;
	}

	/**
	 * Description HTML without the blocks the rules name.
	 *
	 * @param string                                      $html  Description HTML.
	 * @param array<int, array{type:string,value:string}> $rules Rules from parse_rules().
	 * @return string
	 */
	public static function apply( string $html, array $rules ): string {
		if ( '' === $html || ! $rules ) {
			return $html;
		}

		foreach ( $rules as $rule ) {
			$value = (string) ( $rule['value'] ?? '' );

			if ( '' === $value ) {
				continue;
			}

			switch ( $rule['type'] ?? '' ) {
				case 'class':
					$pattern = '/<(' . self::CLASS_TAGS . ')\b[^>]*\bclass\s*=\s*["\'][^"\']*(?<![\w-])' . preg_quote( $value, '/' ) . '(?![\w-])[^"\']*["\'][^>]*>.*?<\/\1\s*>/isu';
					break;

				case 'link':
					$pattern = '/<p\b[^>]*>(?:(?!<\/p\s*>).)*?<a\b[^>]*\bhref\s*=\s*["\'][^"\']*' . preg_quote( $value, '/' ) . '[^"\']*["\'][^>]*>.*?<\/p\s*>/isu';
					break;

				default:
					$pattern = '/<p\b[^>]*>(?:(?!<\/p\s*>).)*?' . preg_quote( $value, '/' ) . '.*?<\/p\s*>/isu';
			}

			$cleaned = preg_replace( $pattern, '', $html );

			// A broken pattern (malformed UTF-8) leaves the text as it was.
			if ( is_string( $cleaned ) ) {
				$html = $cleaned;
			}
		}

		return $html;
	}
}
