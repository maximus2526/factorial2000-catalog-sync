<?php
/**
 * «Prom.ua» block in the product editor: the Prom category and every characteristic
 * of it, each with where its value comes from (the mapping, or set by hand).
 *
 * Replaces the two side boxes «Prom.ua» (category picker) and «Категорія ProSale»
 * (read-only sync result): both live in this block now.
 *
 * Premium-only file (see the @fs_premium_only header of the main plugin file).
 *
 * @package Factorial2000_Catalog_Sync
 */

namespace F2000CS;

defined( 'ABSPATH' ) || exit;

/**
 * Product block «Prom.ua».
 */
class Prom_Characteristics_Admin {

	/**
	 * Nonce action (form and AJAX).
	 */
	const NONCE = 'f2000cs_prom_chars';

	/**
	 * AJAX action: rows of another category.
	 */
	const AJAX = 'f2000cs_prom_chars_rows';

	/**
	 * Meta box id.
	 */
	const BOX = 'f2000cs-prom';

	/**
	 * Category select value: the category the mapping gives (nothing is stored).
	 */
	const MAPPED_CATEGORY = 'map';

	/**
	 * Characteristic select value: do not send it for this product.
	 */
	const DO_NOT_SEND = '__off';

	/**
	 * Lists longer than this get a search box.
	 */
	const SEARCHABLE_FROM = 20;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'add_meta_box' ), 30 );
		add_action( 'save_post_product', array( __CLASS__, 'save' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 30 );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'ajax_rows' ) );
	}

	/**
	 * The block (the other «Prom.ua» box, in the sidebar, keeps the Prom title and keywords).
	 *
	 * @return void
	 */
	public static function add_meta_box(): void {
		if ( function_exists( 'f2000cs_is_pro' ) && ! f2000cs_is_pro() ) {
			return;
		}

		add_meta_box( self::BOX, __( 'Prom.ua — категорія і характеристики', 'factorial2000-catalog-sync' ), array( __CLASS__, 'render' ), 'product', 'normal', 'high' );
	}

	/**
	 * Everything the block needs about a product.
	 *
	 * @param \WC_Product|null $product Product.
	 * @param int              $post_id Product id.
	 * @return array{id:int,settings:array,row:array,mapped:string,manual:string,on_prom:string,on_prom_name:string,prom_id:int,synced:int,category:string}
	 */
	public static function context( $product, int $post_id ): array {
		$settings = Marketplace_Registry::settings( 'prom' );
		$row      = array();

		if ( is_object( $product ) ) {
			$row = ( new Marketplace_WC_Source( $settings ) )->row( $product );
		}

		$mapped  = Prom_Categories::sanitize_id( Prom_Feed::portal_category_for_paths( Marketplace_Text::parse_category_paths( $row['Categories'] ?? '' ), $settings ) );
		$manual  = Prom_Categories::sanitize_id( get_post_meta( $post_id, Marketplace_WC_Source::PROM_CATEGORY_META, true ) );
		$sync    = class_exists( Prom_Category_Sync::class );
		$on_prom = $sync ? Prom_Categories::sanitize_id( get_post_meta( $post_id, Prom_Category_Sync::META_ID, true ) ) : '';

		return array(
			'id'           => $post_id,
			'settings'     => $settings,
			'row'          => $row,
			'mapped'       => $mapped,
			'manual'       => $manual,
			'on_prom'      => $on_prom,
			'on_prom_name' => $sync ? (string) get_post_meta( $post_id, Prom_Category_Sync::META_NAME, true ) : '',
			'prom_id'      => $sync ? (int) get_post_meta( $post_id, Prom_Category_Sync::META_PROM_ID, true ) : 0,
			'synced'       => $sync ? (int) get_post_meta( $post_id, Prom_Category_Sync::META_SYNCED, true ) : 0,
			'category'     => '' !== $manual ? $manual : $mapped,
		);
	}

	/**
	 * Characteristics of the product in a category.
	 *
	 * @param array  $ctx      context().
	 * @param string $category Prom category id.
	 * @return array{rows: array<int, array>, stale: array<string, array>}
	 */
	public static function rows_data( array $ctx, string $category ): array {
		$row    = (array) $ctx['row'];
		$params = $row ? Prom_Variations::collect_params( $row, false ) : array();
		$params = Prom_Recommendations::apply_params( $params, $category, (array) $ctx['settings'], $row ? $row : null, null );

		return Prom_Characteristics::product_rows(
			$category,
			$params,
			Prom_Characteristics::load( (int) $ctx['id'] ),
			(array) $ctx['settings'],
			(string) ( $row[ Prom_Characteristics::AXES_COLUMN ] ?? '' )
		);
	}

	/**
	 * Block content.
	 *
	 * @param \WP_Post $post Product post.
	 * @return void
	 */
	public static function render( $post ): void {
		$post_id = (int) $post->ID;
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		$ctx     = self::context( $product ? $product : null, $post_id );

		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );

		echo self::category_html( $ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
		echo '<div class="f2000cs-prom-chars" data-f2000cs-prom-chars>';
		echo self::rows_html( self::rows_data( $ctx, $ctx['category'] ), $ctx['category'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
		echo '</div>';
	}

	/**
	 * Name of a category for people: its path, or its number.
	 *
	 * @param string $id Category id.
	 * @return string
	 */
	private static function category_label( string $id ): string {
		if ( '' === $id ) {
			return '';
		}

		$path = Prom_Categories::path( $id );

		return '' !== $path ? $path . ' (#' . $id . ')' : '#' . $id;
	}

	/**
	 * «Категорія Prom»: the mapped category, or one set by hand.
	 *
	 * @param array $ctx context().
	 * @return string HTML.
	 */
	public static function category_html( array $ctx ): string {
		$mapped  = (string) $ctx['mapped'];
		$manual  = (string) $ctx['manual'];
		$on_prom = (string) $ctx['on_prom'];
		$is_hand = '' !== $manual && $manual !== $mapped;

		$groups = array(
			array(
				'text'     => __( 'З мапінгу', 'factorial2000-catalog-sync' ),
				'children' => array(
					array(
						'id'   => self::MAPPED_CATEGORY,
						'text' => '' !== $mapped ? self::category_label( $mapped ) : __( 'Не задано: немає правила для категорій товару', 'factorial2000-catalog-sync' ),
					),
				),
			),
		);

		if ( '' !== $on_prom && $on_prom !== $mapped ) {
			$groups[] = array(
				'text'     => __( 'Зараз стоїть на Prom', 'factorial2000-catalog-sync' ),
				'children' => array(
					array(
						'id'   => $on_prom,
						'text' => self::category_label( $on_prom ),
					),
				),
			);
		}

		if ( $is_hand && $manual !== $on_prom ) {
			$groups[] = array(
				'text'     => __( 'Задано вручну', 'factorial2000-catalog-sync' ),
				'children' => array(
					array(
						'id'   => $manual,
						'text' => self::category_label( $manual ),
					),
				),
			);
		}

		$html  = '<div class="f2000cs-prom-cat-row" data-f2000cs-prom-cat data-post="' . esc_attr( (string) $ctx['id'] ) . '" data-mapped="' . esc_attr( $mapped ) . '">';
		$html .= '<label class="f2000cs-prom-cat-row__label" for="f2000cs-prom-cat-select">' . esc_html__( 'Категорія Prom', 'factorial2000-catalog-sync' ) . '</label>';
		$html .= '<div class="f2000cs-prom-cat-row__field">';
		$html .= '<select id="f2000cs-prom-cat-select" name="f2000cs_prom_cat" class="f2000cs-prom-cat-select" data-groups="' . esc_attr( Marketplace_Text::json( $groups ) ) . '">';
		$html .= '<option value="' . esc_attr( self::MAPPED_CATEGORY ) . '"' . ( $is_hand ? '' : ' selected' ) . '>' . esc_html( (string) $groups[0]['children'][0]['text'] ) . '</option>';

		if ( $is_hand ) {
			$html .= '<option value="' . esc_attr( $manual ) . '" selected>' . esc_html( self::category_label( $manual ) ) . '</option>';
		}

		$html .= '</select>';
		$html .= self::badge( $is_hand ? 'manual' : ( '' !== $mapped ? 'mapped' : 'empty' ) );
		$html .= '<button type="button" class="button-link f2000cs-prom-cat-reset" title="' . esc_attr__( 'Повернути категорію з мапінгу', 'factorial2000-catalog-sync' ) . '"' . ( $is_hand ? '' : ' hidden' ) . '>↺</button>';
		$html .= '</div>';
		$html .= '<input type="hidden" name="f2000cs_prom_cat_mapped" value="' . esc_attr( $mapped ) . '">';
		$html .= '<p class="description f2000cs-prom-cat-row__note">';

		if ( '' !== $on_prom ) {
			$name  = '' !== Prom_Categories::path( $on_prom ) ? Prom_Categories::path( $on_prom ) : (string) $ctx['on_prom_name'];
			$html .= esc_html__( 'Зараз на Prom:', 'factorial2000-catalog-sync' ) . ' ' . esc_html( $name ) . ' <code>#' . esc_html( $on_prom ) . '</code>';

			if ( (int) $ctx['synced'] > 0 && function_exists( 'wp_date' ) ) {
				/* translators: %s: date */
				$html .= ' · ' . esc_html( sprintf( __( 'перевірено %s', 'factorial2000-catalog-sync' ), wp_date( 'd.m.Y', (int) $ctx['synced'] ) ) );
			}

			if ( (int) $ctx['prom_id'] > 0 ) {
				$html .= ' · <a href="' . esc_url( 'https://my.prom.ua/cms/product/edit/' . (int) $ctx['prom_id'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'товар на Prom', 'factorial2000-catalog-sync' ) . ' ↗</a>';
			}

			$html .= '. ' . esc_html__( 'За нею рахується комісія ProSale.', 'factorial2000-catalog-sync' );
		} else {
			$html .= esc_html__( 'На Prom ще не перевірено: категорію з Prom завантажує синхронізація «Категорії ProSale» (Маркетплейси → Prom.ua).', 'factorial2000-catalog-sync' );
		}

		$html .= '</p></div>';

		return $html;
	}

	/**
	 * Status badge.
	 *
	 * @param string $state mapped, manual, off, empty or axis.
	 * @return string HTML.
	 */
	private static function badge( string $state ): string {
		$labels = self::state_labels();

		return '<span class="f2000cs-prom-badge is-' . esc_attr( $state ) . '">' . esc_html( $labels[ $state ] ?? '' ) . '</span>';
	}

	/**
	 * Status names.
	 *
	 * @return array<string,string>
	 */
	public static function state_labels(): array {
		return array(
			'mapped' => __( 'з мапінгу', 'factorial2000-catalog-sync' ),
			'manual' => __( 'задано вручну', 'factorial2000-catalog-sync' ),
			'off'    => __( 'не передається', 'factorial2000-catalog-sync' ),
			'empty'  => __( 'не заповнено', 'factorial2000-catalog-sync' ),
			'axis'   => __( 'у різновидах', 'factorial2000-catalog-sync' ),
		);
	}

	/**
	 * Characteristics table, the unfilled optional ones folded, and values that are not sent.
	 *
	 * @param array  $data     rows_data().
	 * @param string $category Prom category id.
	 * @return string HTML.
	 */
	public static function rows_html( array $data, string $category ): string {
		$rows  = (array) ( $data['rows'] ?? array() );
		$stale = (array) ( $data['stale'] ?? array() );
		$main  = array();
		$rest  = array();
		$keys  = array();

		$filled = 0;
		$manual = 0;

		foreach ( $rows as $row ) {
			if ( in_array( $row['state'], array( 'mapped', 'manual', 'axis' ), true ) ) {
				++$filled;
			}

			if ( in_array( $row['state'], array( 'manual', 'off' ), true ) ) {
				++$manual;
			}

			if ( 'axis' !== $row['state'] ) {
				$keys[] = (string) $row['key'];
			}

			if ( $row['recommended'] || 'empty' !== $row['state'] ) {
				$main[] = $row;
			} else {
				$rest[] = $row;
			}
		}

		$html  = '<input type="hidden" name="f2000cs_prom_chars_cat" value="' . esc_attr( $category ) . '">';
		$html .= '<input type="hidden" name="f2000cs_prom_chars_keys" value="' . esc_attr( Marketplace_Text::json( $keys ) ) . '">';

		if ( '' === $category ) {
			return $html . '<p class="f2000cs-prom-chars__empty">' . esc_html__( 'Спершу задайте категорію Prom: характеристики залежать від неї.', 'factorial2000-catalog-sync' ) . '</p>';
		}

		if ( array() === $rows ) {
			$html .= '<p class="f2000cs-prom-chars__empty">' . esc_html__( 'Для цієї категорії в плагіні ще немає списку характеристик Prom. Він з\'явиться з оновленням довідника характеристик.', 'factorial2000-catalog-sync' ) . '</p>';

			return $html . self::stale_html( $stale );
		}

		$html .= '<p class="f2000cs-prom-chars__summary">';
		$html .= sprintf(
			/* translators: 1: filled count, 2: total, 3: set by hand */
			esc_html__( 'Характеристики: заповнено %1$s з %2$s · задано вручну %3$s', 'factorial2000-catalog-sync' ),
			'<strong data-f2000cs-filled>' . (int) $filled . '</strong>',
			'<span data-f2000cs-total>' . count( $rows ) . '</span>',
			'<span data-f2000cs-manual>' . (int) $manual . '</span>'
		);
		$html .= '</p>';

		$html .= self::table_html( $main, $category );

		if ( $rest ) {
			/* translators: %d: count */
			$html .= '<details class="f2000cs-prom-chars__more"><summary>' . esc_html( sprintf( __( 'Інші характеристики, не заповнені (%d)', 'factorial2000-catalog-sync' ), count( $rest ) ) ) . '</summary>';
			$html .= self::table_html( $rest, $category ) . '</details>';
		}

		$html .= self::stale_html( $stale );
		$html .= '<p class="description">' . esc_html__( 'Порожнє поле бере значення з мапінгу (атрибут товару, зв\'язаний з характеристикою на сторінці «Маркетплейси → Prom.ua»). На вже створених картках Prom оновить характеристики, лише якщо в імпорті ввімкнено «оновлювати характеристики».', 'factorial2000-catalog-sync' ) . '</p>';

		return $html;
	}

	/**
	 * One table of characteristics.
	 *
	 * @param array<int, array> $rows     Rows.
	 * @param string            $category Prom category id.
	 * @return string HTML.
	 */
	private static function table_html( array $rows, string $category ): string {
		$html  = '<table class="widefat striped f2000cs-prom-chars__table"><thead><tr>';
		$html .= '<th>' . esc_html__( 'Характеристика', 'factorial2000-catalog-sync' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Значення', 'factorial2000-catalog-sync' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Звідки', 'factorial2000-catalog-sync' ) . '</th>';
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$html .= self::row_html( $row, $category );
		}

		return $html . '</tbody></table>';
	}

	/**
	 * One characteristic.
	 *
	 * @param array  $row      Row of product_rows().
	 * @param string $category Prom category id.
	 * @return string HTML.
	 */
	public static function row_html( array $row, string $category ): string {
		$key   = (string) $row['key'];
		$state = (string) $row['state'];
		$type  = (string) $row['type'];

		$html  = '<tr data-key="' . esc_attr( $key ) . '" data-type="' . esc_attr( $type ) . '" data-state="' . esc_attr( $state ) . '" data-has-mapped="' . ( '' !== (string) $row['mapped'] ? '1' : '0' ) . '">';
		$html .= '<td class="f2000cs-prom-chars__name">' . esc_html( (string) $row['name'] );

		if ( $row['recommended'] ) {
			$html .= ' <span class="f2000cs-prom-chars__rec" title="' . esc_attr__( 'Prom рекомендує заповнити', 'factorial2000-catalog-sync' ) . '">' . esc_html__( 'реком.', 'factorial2000-catalog-sync' ) . '</span>';
		}

		$html .= '</td><td class="f2000cs-prom-chars__value">' . self::control_html( $row, $category ) . '</td>';
		$html .= '<td class="f2000cs-prom-chars__status">' . self::badge( $state );

		if ( 'axis' !== $state ) {
			$from = (string) $row['mapped_from'];

			if ( '' !== $from ) {
				$link  = 0 === strpos( (string) $row['mapped_key'], 'pa_' ) ? admin_url( 'edit-tags.php?taxonomy=' . rawurlencode( (string) $row['mapped_key'] ) . '&post_type=product' ) : '';
				$label = '«' . $from . '»';
				$html .= ' <small class="f2000cs-prom-chars__from"' . ( 'mapped' === $state ? '' : ' hidden' ) . '>' . esc_html__( 'атрибут', 'factorial2000-catalog-sync' ) . ' ' . ( '' !== $link ? '<a href="' . esc_url( $link ) . '" target="_blank">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . '</small>';
			}

			if ( false === $row['mapped_official'] && 'mapped' === $state ) {
				$html .= ' <small class="f2000cs-prom-chars__warn">' . esc_html__( 'значення немає в довіднику Prom — піде як власна характеристика', 'factorial2000-catalog-sync' ) . '</small>';
			}

			if ( ! in_array( $type, array( 'singleselect', 'bool' ), true ) ) {
				$html .= ' <label class="f2000cs-prom-chars__off"><input type="checkbox" name="f2000cs_prom_chars_off[' . esc_attr( $key ) . ']" value="1"' . ( 'off' === $state ? ' checked' : '' ) . '> ' . esc_html__( 'не передавати', 'factorial2000-catalog-sync' ) . '</label>';
			}

			$html .= ' <button type="button" class="button-link f2000cs-prom-chars__reset" title="' . esc_attr__( 'Повернути значення з мапінгу', 'factorial2000-catalog-sync' ) . '"' . ( in_array( $state, array( 'manual', 'off' ), true ) ? '' : ' hidden' ) . '>↺</button>';
		}

		return $html . '</td></tr>';
	}

	/**
	 * Value control by the characteristic's type.
	 *
	 * @param array  $row      Row of product_rows().
	 * @param string $category Prom category id.
	 * @return string HTML.
	 */
	private static function control_html( array $row, string $category ): string {
		$key    = (string) $row['key'];
		$type   = (string) $row['type'];
		$state  = (string) $row['state'];
		$mapped = (string) $row['mapped'];
		$manual = (string) $row['manual'];
		$name   = 'f2000cs_prom_chars[' . $key . ']';

		if ( 'axis' === $state ) {
			$text = '' !== $mapped ? $mapped : __( 'значення беруться з різновидів товару', 'factorial2000-catalog-sync' );

			return '<span class="f2000cs-prom-chars__axis">' . esc_html( $text ) . '</span>';
		}

		if ( 'singleselect' === $type || 'bool' === $type ) {
			$values = 'bool' === $type ? array( 'Так', 'Ні' ) : array_map(
				static function ( $item ) {
					return '' !== $item['uk'] ? $item['uk'] : $item['ru'];
				},
				Prom_Characteristics::values( $category, $row )
			);

			$html = '<select name="' . esc_attr( $name ) . '" data-f2000cs-prom-value class="' . ( count( $values ) > self::SEARCHABLE_FROM ? 'f2000cs-prom-chars__search' : '' ) . '">';

			if ( '' !== $mapped ) {
				$label = $mapped . ( false === $row['mapped_official'] ? ' — ' . __( 'немає в довіднику Prom', 'factorial2000-catalog-sync' ) : '' );
				$html .= '<optgroup label="' . esc_attr__( 'З мапінгу', 'factorial2000-catalog-sync' ) . '"><option value=""' . ( 'mapped' === $state ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option></optgroup>';
			} else {
				$html .= '<option value=""' . ( 'empty' === $state ? ' selected' : '' ) . '>' . esc_html__( '— не вибрано —', 'factorial2000-catalog-sync' ) . '</option>';
			}

			if ( '' !== $manual && ! in_array( $manual, $values, true ) ) {
				$values[] = $manual;
			}

			$html .= '<optgroup label="' . esc_attr__( 'Значення Prom', 'factorial2000-catalog-sync' ) . '">';

			foreach ( $values as $value ) {
				if ( $value === $mapped && $value !== $manual ) {
					continue;
				}

				$html .= '<option value="' . esc_attr( $value ) . '"' . ( $value === $manual ? ' selected' : '' ) . '>' . esc_html( $value ) . '</option>';
			}

			$html .= '</optgroup><optgroup label="—"><option value="' . esc_attr( self::DO_NOT_SEND ) . '"' . ( 'off' === $state ? ' selected' : '' ) . '>' . esc_html__( 'Не передавати на Prom', 'factorial2000-catalog-sync' ) . '</option></optgroup>';

			return $html . '</select>';
		}

		$placeholder = '' !== $mapped ? __( 'З мапінгу:', 'factorial2000-catalog-sync' ) . ' ' . $mapped : '';

		if ( 'multiselect' === $type ) {
			$chosen = (array) $row['manual_values'];
			$html   = '<select multiple name="' . esc_attr( $name . '[]' ) . '" data-f2000cs-prom-value class="f2000cs-prom-chars__multi" data-placeholder="' . esc_attr( '' !== $placeholder ? $placeholder : __( '— не вибрано —', 'factorial2000-catalog-sync' ) ) . '">';

			foreach ( Prom_Characteristics::values( $category, $row ) as $item ) {
				$value = '' !== $item['uk'] ? $item['uk'] : $item['ru'];
				$html .= '<option value="' . esc_attr( $value ) . '"' . ( in_array( $value, $chosen, true ) ? ' selected' : '' ) . '>' . esc_html( $value ) . '</option>';
			}

			return $html . '</select>';
		}

		$unit = '' !== (string) $row['unit'] ? ' <span class="f2000cs-prom-chars__unit">' . esc_html( (string) $row['unit'] ) . '</span>' : '';
		$mode = in_array( $type, array( 'real', 'integer' ), true ) ? ' inputmode="decimal"' : '';

		return '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $manual ) . '" placeholder="' . esc_attr( $placeholder ) . '" data-f2000cs-prom-value' . $mode . '>' . $unit;
	}

	/**
	 * Values set by hand that the feed does not send: their characteristic is not in
	 * this category, or the value is not on its list.
	 *
	 * @param array<string, array> $stale Stale overrides.
	 * @return string HTML.
	 */
	private static function stale_html( array $stale ): string {
		if ( array() === $stale ) {
			return '';
		}

		/* translators: %d: count */
		$html = '<details class="f2000cs-prom-chars__stale" open><summary>' . esc_html( sprintf( __( 'Задано вручну, але не передається (%d) — перевірте', 'factorial2000-catalog-sync' ), count( $stale ) ) ) . '</summary><ul>';

		foreach ( $stale as $key => $entry ) {
			$name  = isset( $entry['attr']['name'] ) ? (string) $entry['attr']['name'] : ( ctype_digit( (string) $key ) ? '#' . $key : (string) $key );
			$value = $entry['value'];
			$value = false === $value ? __( 'не передавати', 'factorial2000-catalog-sync' ) : ( is_array( $value ) ? implode( ', ', $value ) : (string) $value );
			$why   = 'invalid' === $entry['reason'] ? __( 'значення немає у списку Prom для цієї категорії', 'factorial2000-catalog-sync' ) : __( 'характеристики немає в цій категорії', 'factorial2000-catalog-sync' );

			$html .= '<li><strong>' . esc_html( $name ) . ':</strong> ' . esc_html( $value ) . ' <small>— ' . esc_html( $why ) . '</small> ';
			$html .= '<label><input type="checkbox" name="f2000cs_prom_chars_drop[]" value="' . esc_attr( (string) $key ) . '"> ' . esc_html__( 'видалити', 'factorial2000-catalog-sync' ) . '</label></li>';
		}

		return $html . '</ul></details>';
	}

	/**
	 * Save the block.
	 *
	 * @param int $post_id Product id.
	 * @return void
	 */
	public static function save( $post_id ): void {
		$post_id = (int) $post_id;

		if ( ! isset( $_POST[ self::NONCE . '_nonce' ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$data = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized where it is read.

		self::save_category( $post_id, (array) $data );
		self::save_characteristics( $post_id, (array) $data );
	}

	/**
	 * Category: the mapped one stores nothing; another one is set by hand.
	 *
	 * @param int   $post_id Product id.
	 * @param array $data    Unslashed form data.
	 * @return void
	 */
	public static function save_category( int $post_id, array $data ): void {
		if ( ! isset( $data['f2000cs_prom_cat'] ) ) {
			return;
		}

		$raw    = sanitize_text_field( (string) $data['f2000cs_prom_cat'] );
		$mapped = Prom_Categories::sanitize_id( sanitize_text_field( (string) ( $data['f2000cs_prom_cat_mapped'] ?? '' ) ) );
		$id     = self::MAPPED_CATEGORY === $raw ? '' : Prom_Categories::sanitize_id( $raw );

		if ( '' === $id || $id === $mapped ) {
			delete_post_meta( $post_id, Marketplace_WC_Source::PROM_CATEGORY_META );
		} else {
			update_post_meta( $post_id, Marketplace_WC_Source::PROM_CATEGORY_META, $id );
		}
	}

	/**
	 * Characteristics: an empty field follows the mapping, anything else is set by hand.
	 *
	 * Values of characteristics the form did not show (another category) are kept.
	 *
	 * @param int   $post_id Product id.
	 * @param array $data    Unslashed form data.
	 * @return void
	 */
	public static function save_characteristics( int $post_id, array $data ): void {
		if ( ! isset( $data['f2000cs_prom_chars_keys'] ) ) {
			return;
		}

		$keys = json_decode( (string) $data['f2000cs_prom_chars_keys'], true );

		if ( ! is_array( $keys ) ) {
			return;
		}

		$category   = Prom_Categories::sanitize_id( sanitize_text_field( (string) ( $data['f2000cs_prom_chars_cat'] ?? '' ) ) );
		$posted     = isset( $data['f2000cs_prom_chars'] ) && is_array( $data['f2000cs_prom_chars'] ) ? $data['f2000cs_prom_chars'] : array();
		$off        = isset( $data['f2000cs_prom_chars_off'] ) && is_array( $data['f2000cs_prom_chars_off'] ) ? $data['f2000cs_prom_chars_off'] : array();
		$drop       = isset( $data['f2000cs_prom_chars_drop'] ) && is_array( $data['f2000cs_prom_chars_drop'] ) ? $data['f2000cs_prom_chars_drop'] : array();
		$overrides  = Prom_Characteristics::load( $post_id );
		$attributes = Prom_Characteristics::attributes( $category );
		$shown      = array();

		foreach ( $keys as $key ) {
			$shown[ (string) $key ] = true;
		}

		// The form shows these characteristics: forget their old entries (by id or by name).
		foreach ( array_keys( $overrides ) as $key ) {
			$attr = Prom_Characteristics::attribute_for( (string) $key, $attributes );

			if ( isset( $shown[ (string) $key ] ) || ( null !== $attr && isset( $shown[ $attr['key'] ] ) ) ) {
				unset( $overrides[ $key ] );
			}
		}

		foreach ( array_keys( $shown ) as $key ) {
			if ( ! empty( $off[ $key ] ) ) {
				$overrides[ $key ] = false;
				continue;
			}

			$value = $posted[ $key ] ?? '';

			if ( is_array( $value ) ) {
				$list = array_values(
					array_filter(
						array_map(
							static function ( $item ) {
								return sanitize_text_field( (string) $item );
							},
							$value
						),
						'strlen'
					)
				);

				if ( $list ) {
					$overrides[ $key ] = $list;
				}

				continue;
			}

			$value = sanitize_text_field( (string) $value );

			if ( self::DO_NOT_SEND === $value ) {
				$overrides[ $key ] = false;
			} elseif ( '' !== $value ) {
				$overrides[ $key ] = $value;
			}
		}

		foreach ( $drop as $key ) {
			unset( $overrides[ sanitize_text_field( (string) $key ) ] );
		}

		Prom_Characteristics::save( $post_id, $overrides );
	}

	/**
	 * AJAX: characteristics of the product in another category.
	 *
	 * @return void
	 */
	public static function ajax_rows(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;

		if ( 0 === $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) ) );
		}

		$category = isset( $_POST['category'] ) ? Prom_Categories::sanitize_id( sanitize_text_field( wp_unslash( $_POST['category'] ) ) ) : '';
		$product  = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		$ctx      = self::context( $product ? $product : null, $post_id );

		wp_send_json_success( array( 'html' => self::rows_html( self::rows_data( $ctx, $category ), $category ) ) );
	}

	/**
	 * Script and styles in the product editor.
	 *
	 * @param string $hook Admin page hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! in_array( (string) $hook, array( 'post.php', 'post-new.php' ), true ) || ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		if ( function_exists( 'f2000cs_is_pro' ) && ! f2000cs_is_pro() ) {
			return;
		}

		f2000cs_register_selectwoo();

		if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}

		wp_enqueue_style( 'f2000cs-admin-prom-characteristics', F2000CS_URL . 'assets/css/admin-prom-characteristics.css', array(), f2000cs_asset_version( 'assets/css/admin-prom-characteristics.css' ) );
		wp_enqueue_script( 'f2000cs-admin-prom-characteristics', F2000CS_URL . 'assets/js/admin-prom-characteristics.js', array( 'jquery', 'selectWoo' ), f2000cs_asset_version( 'assets/js/admin-prom-characteristics.js' ), true );

		wp_localize_script(
			'f2000cs-admin-prom-characteristics',
			'f2000csPromChars',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'action'      => self::AJAX,
				'nonce'       => wp_create_nonce( self::NONCE ),
				'searchNonce' => wp_create_nonce( 'f2000cs_prom_category_search' ),
				'states'      => self::state_labels(),
				'values'      => array(
					'mappedCategory' => self::MAPPED_CATEGORY,
					'doNotSend'      => self::DO_NOT_SEND,
				),
				'i18n'        => array(
					'others'    => __( 'Інші категорії', 'factorial2000-catalog-sync' ),
					'searching' => __( 'Шукаю…', 'factorial2000-catalog-sync' ),
					'nothing'   => __( 'Нічого не знайдено', 'factorial2000-catalog-sync' ),
					'failed'    => __( 'Не вдалося завантажити характеристики. Збережіть товар і відкрийте знову.', 'factorial2000-catalog-sync' ),
				),
			)
		);
	}
}

Prom_Characteristics_Admin::init();
