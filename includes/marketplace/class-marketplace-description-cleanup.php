<?php
/**
 * Store-specific blocks removed from product descriptions before they reach a marketplace.
 *
 * Shops put text into descriptions that only makes sense on their own site: guide callouts,
 * links to the FAQ page, notes for buyers. A marketplace shows it out of context, so the feed
 * settings list what to cut, one rule per line:
 *
 *   any text      every paragraph that contains this text
 *   .css-class    every element with this class, with its content
 *   /url/path/    every paragraph that links to a URL containing this path; one with
 *                 other sentences loses only the sentence with the link
 *
 * A paragraph is the nearest block around the text: a <p>, list item, heading, <div> … that holds
 * nothing but text, or loose text up to a blank line or the next block (descriptions of the
 * classic editor have blank lines instead of <p>).
 *
 * The rules need the original markup: run them before links are unwrapped or attributes dropped,
 * and on one language at a time. The HTML is scanned tag by tag, not parsed and written again,
 * so everything a rule does not remove stays byte for byte the same.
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
	 * A paragraph with at least this much text (characters) besides the sentence with the
	 * link keeps it: only that sentence goes.
	 */
	const KEEP_TEXT_FROM = 40;

	/**
	 * Elements without content or a closing tag.
	 */
	const VOID_TAGS = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	/**
	 * Elements that go whole when their only content is the text a rule names.
	 */
	const TEXT_BLOCKS = array( 'address', 'article', 'aside', 'blockquote', 'center', 'dd', 'details', 'div', 'dt', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'li', 'main', 'nav', 'p', 'pre', 'section', 'summary' );

	/**
	 * Other elements that separate blocks of text.
	 */
	const STRUCTURE_TAGS = array( 'caption', 'dl', 'fieldset', 'form', 'hr', 'ol', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul' );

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
			$link = '' !== $line && '/' === $line[0];
			$line = $link ? rawurldecode( $line ) : $line;

			// A line without a letter or a digit («/», «.») would match nearly every paragraph.
			if ( ! preg_match( '/[\p{L}\p{N}]/u', $line ) ) {
				continue;
			}

			if ( preg_match( '/^\.([A-Za-z_][A-Za-z0-9_-]*)$/', $line, $m ) ) {
				$rules[] = array(
					'type'  => 'class',
					'value' => $m[1],
				);
			} else {
				$rules[] = array(
					'type'  => $link ? 'link' : 'text',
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
		foreach ( $rules as $rule ) {
			$value = (string) ( $rule['value'] ?? '' );

			if ( '' === $html || '' === $value ) {
				continue;
			}

			switch ( $rule['type'] ?? '' ) {
				case 'class':
					$html = self::remove_by_class( $html, $value );
					break;

				case 'link':
					$html = self::remove_links( $html, $value );
					break;

				default:
					$html = self::remove_text( $html, self::plain_text( $value ) );
			}
		}

		return $html;
	}

	/**
	 * Remove every element with a class.
	 *
	 * @param string $html       HTML.
	 * @param string $class_name Class.
	 * @return string
	 */
	private static function remove_by_class( string $html, string $class_name ): string {
		if ( false === stripos( $html, $class_name ) ) {
			return $html;
		}

		$tags   = self::tags( $html );
		$ranges = array();

		foreach ( $tags as $i => $tag ) {
			if ( $tag['close'] || false === stripos( $tag['attrs'], $class_name ) ) {
				continue;
			}

			$classes = preg_split( '/\s+/', strtolower( self::attribute( $tag['attrs'], 'class' ) ) );

			if ( in_array( strtolower( $class_name ), (array) $classes, true ) ) {
				$end = self::element_end( $tags, $i, strlen( $html ) );

				if ( null !== $end ) {
					$ranges[] = array( $tag['start'], $end );
				}
			}
		}

		return self::cut( $html, $ranges );
	}

	/**
	 * Remove every paragraph that links to a path.
	 *
	 * The last slash of the path is optional in the link: «/faq/» also finds «/faq» and «/faq?a=1».
	 *
	 * @param string $html HTML.
	 * @param string $path Decoded path.
	 * @return string
	 */
	private static function remove_links( string $html, string $path ): string {
		if ( false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$pattern = '/' === substr( $path, -1 )
			? '~' . preg_quote( rtrim( $path, '/' ), '~' ) . '(?:[/?#]|$)~iu'
			: '~' . preg_quote( $path, '~' ) . '~iu';
		$tags    = self::tags( $html );
		$links   = array();
		$ranges  = array();

		foreach ( $tags as $i => $tag ) {
			if ( 'a' !== $tag['name'] || $tag['close'] || ! preg_match( $pattern, rawurldecode( self::attribute( $tag['attrs'], 'href' ) ) ) ) {
				continue;
			}

			$next = $tags[ $i + 1 ] ?? null;
			$end  = self::element_end( $tags, $i, strlen( $html ) );

			// A link around whole blocks (<a><div>…</div></a>) is the block to remove.
			if ( $next && null !== $end && ! $next['close'] && in_array( $next['name'], self::TEXT_BLOCKS, true ) && '' === trim( substr( $html, $tag['end'], $next['start'] - $tag['end'] ) ) ) {
				$ranges[] = array( $tag['start'], $end );
			} else {
				$links[] = array( $tag['start'], $end ?? $tag['end'] );
			}
		}

		if ( ! $links && ! $ranges ) {
			return $html;
		}

		foreach ( self::paragraphs( $html, $tags ) as $paragraph ) {
			$inside = array();

			foreach ( $links as $link ) {
				if ( $link[0] >= $paragraph[0] && $link[0] < $paragraph[1] ) {
					$inside[] = self::link_sentence( $html, $paragraph, $link );
				}
			}

			if ( ! $inside ) {
				continue;
			}

			$block = substr( $html, $paragraph[0], $paragraph[1] - $paragraph[0] );
			$moved = array();

			foreach ( $inside as $range ) {
				$moved[] = array( $range[0] - $paragraph[0], $range[1] - $paragraph[0] );
			}

			if ( mb_strlen( self::plain_text( self::cut( $block, $moved ) ) ) >= self::KEEP_TEXT_FROM ) {
				$ranges = array_merge( $ranges, $inside );
			} else {
				$ranges[] = $paragraph;
			}
		}

		sort( $ranges );

		return self::cut( $html, $ranges );
	}

	/**
	 * The sentence around a link: text next to it up to a full stop or another tag.
	 *
	 * @param string             $html      HTML.
	 * @param array{0:int,1:int} $paragraph Paragraph of the link.
	 * @param array{0:int,1:int} $link      Link element.
	 * @return array{0:int,1:int}
	 */
	private static function link_sentence( string $html, array $paragraph, array $link ): array {
		$before = substr( $html, $paragraph[0], $link[0] - $paragraph[0] );
		$after  = substr( $html, $link[1], max( 0, $paragraph[1] - $link[1] ) );

		// The text right before the link, after the last «. », «! », «? » or tag.
		$start = preg_match( '/(?:^|>|[.!?…]\s)([^<>]*)$/uD', $before, $m, PREG_OFFSET_CAPTURE ) ? $m[1][1] : strlen( $before );

		while ( preg_match( '/[.!?…]\s++/u', $before, $m, PREG_OFFSET_CAPTURE, $start ) ) {
			$start = $m[0][1] + strlen( $m[0][0] );
		}

		$end = preg_match( '/^[^<>.!?…]*+[.!?…]?\s*/u', $after, $m ) ? strlen( $m[0] ) : 0;

		return array( $paragraph[0] + $start, $link[1] + $end );
	}

	/**
	 * Remove every paragraph that contains a text.
	 *
	 * @param string $html HTML.
	 * @param string $text Plain text.
	 * @return string
	 */
	private static function remove_text( string $html, string $text ): string {
		if ( '' === $text || false === mb_stripos( self::plain_text( $html ), $text ) ) {
			return $html;
		}

		$ranges = array();

		foreach ( self::paragraphs( $html, self::tags( $html ) ) as $paragraph ) {
			if ( false !== mb_stripos( self::plain_text( substr( $html, $paragraph[0], $paragraph[1] - $paragraph[0] ) ), $text ) ) {
				$ranges[] = $paragraph;
			}
		}

		return self::cut( $html, $ranges );
	}

	/**
	 * Paragraphs of the HTML as start and end offsets (see the file header).
	 *
	 * @param string                                                                   $html HTML.
	 * @param array<int, array{start:int,end:int,close:bool,name:string,attrs:string}> $tags Tags.
	 * @return array<int, array{0:int,1:int}>
	 */
	private static function paragraphs( string $html, array $tags ): array {
		$out   = array();
		$total = strlen( $html );
		$at    = 0;
		$open  = null;

		foreach ( $tags as $i => $tag ) {
			$is_text_block = in_array( $tag['name'], self::TEXT_BLOCKS, true );

			// Tags inside a <p> that is already taken are behind the cursor.
			if ( $tag['start'] < $at || ( ! $is_text_block && ! in_array( $tag['name'], self::STRUCTURE_TAGS, true ) ) ) {
				continue;
			}

			$loose = self::loose_paragraphs( $html, $at, $tag['start'] );

			if ( null !== $open && $tag['close'] && $tag['name'] === $open['name'] && 1 === count( $loose ) ) {
				$out[] = array( $open['start'], $tag['end'] );
			} else {
				$out = array_merge( $out, $loose );
			}

			$open = $is_text_block && ! $tag['close'] ? $tag : null;
			$at   = $tag['end'];

			if ( null !== $open && 'p' === $tag['name'] ) {
				$at    = (int) self::element_end( $tags, $i, $total );
				$out[] = array( $tag['start'], $at );
				$open  = null;
			}
		}

		return array_merge( $out, self::loose_paragraphs( $html, $at, $total ) );
	}

	/**
	 * Paragraphs of text without block tags: blank lines separate them.
	 *
	 * @param string $html  HTML.
	 * @param int    $start Start offset.
	 * @param int    $end   End offset.
	 * @return array<int, array{0:int,1:int}>
	 */
	private static function loose_paragraphs( string $html, int $start, int $end ): array {
		$out   = array();
		$parts = preg_split( '/(?:\r\n|\r|\n)[ \t]*+(?:\r\n|\r|\n)\s*+/', substr( $html, $start, $end - $start ), -1, PREG_SPLIT_OFFSET_CAPTURE );

		foreach ( (array) $parts as $part ) {
			if ( '' !== trim( $part[0] ) ) {
				$out[] = array( $start + $part[1], $start + $part[1] + strlen( $part[0] ) );
			}
		}

		return $out;
	}

	/**
	 * Tags of the HTML, in order. Comments are skipped.
	 *
	 * @param string $html HTML.
	 * @return array<int, array{start:int,end:int,close:bool,name:string,attrs:string}>
	 */
	private static function tags( string $html ): array {
		$out = array();

		if ( ! preg_match_all( '~<!--(?:[^-]++|-(?!->))*+-->|<(/?)([a-z][a-z0-9:-]*+)([^>]*+)>~i', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}

		foreach ( $matches as $m ) {
			if ( ! isset( $m[2] ) ) {
				continue;
			}

			$out[] = array(
				'start' => $m[0][1],
				'end'   => $m[0][1] + strlen( $m[0][0] ),
				'close' => '/' === $m[1][0],
				'name'  => strtolower( $m[2][0] ),
				'attrs' => $m[3][0],
			);
		}

		return $out;
	}

	/**
	 * Offset where the element opened by a tag ends; null when it is never closed.
	 *
	 * @param array<int, array{start:int,end:int,close:bool,name:string,attrs:string}> $tags   Tags.
	 * @param int                                                                      $index  Opening tag.
	 * @param int                                                                      $length Length of the HTML.
	 * @return int|null
	 */
	private static function element_end( array $tags, int $index, int $length ) {
		$name  = $tags[ $index ]['name'];
		$total = count( $tags );

		if ( in_array( $name, self::VOID_TAGS, true ) ) {
			return $tags[ $index ]['end'];
		}

		$depth = 1;
		$block = null;

		for ( $i = $index + 1; $i < $total; $i++ ) {
			$tag = $tags[ $i ];

			if ( 'p' === $name ) {
				if ( 'p' === $tag['name'] ) {
					// Paragraphs do not nest: another one means this one was left open.
					return $tag['close'] ? $tag['end'] : ( $block ?? $tag['start'] );
				}

				if ( null === $block && ( in_array( $tag['name'], self::TEXT_BLOCKS, true ) || in_array( $tag['name'], self::STRUCTURE_TAGS, true ) ) ) {
					$block = $tag['start'];
				}
			} elseif ( $name === $tag['name'] ) {
				$depth += $tag['close'] ? -1 : 1;

				if ( 0 === $depth ) {
					return $tag['end'];
				}
			}
		}

		return 'p' === $name ? ( $block ?? $length ) : null;
	}

	/**
	 * Decoded value of an attribute.
	 *
	 * @param string $attrs Attributes part of a tag.
	 * @param string $name  Attribute.
	 * @return string
	 */
	private static function attribute( string $attrs, string $name ): string {
		if ( ! preg_match( '/(?<![\w-])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/i', $attrs, $m ) ) {
			return '';
		}

		return html_entity_decode( (string) end( $m ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Text as the reader sees it: no tags, entities decoded, white space collapsed.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function plain_text( string $html ): string {
		$text = Marketplace_Text::replace( '~<br\b[^>]*+>~i', ' ', $html );
		$text = Marketplace_Text::replace( '~<!--(?:[^-]++|-(?!->))*+-->|</?[a-z][^>]*+>~i', '', $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( Marketplace_Text::replace( '/[\s\x{A0}]++/u', ' ', $text ) );
	}

	/**
	 * HTML without some ranges.
	 *
	 * @param string                         $html   HTML.
	 * @param array<int, array{0:int,1:int}> $ranges Start and end offsets, by start.
	 * @return string
	 */
	private static function cut( string $html, array $ranges ): string {
		$out = '';
		$at  = 0;

		foreach ( $ranges as $range ) {
			// A range inside the previous one is already gone.
			if ( $range[0] >= $at ) {
				$out .= substr( $html, $at, $range[0] - $at );
				$at   = $range[1];
			}
		}

		return $out . substr( $html, $at );
	}
}
