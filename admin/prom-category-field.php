<?php
/**
 * «Категорія Prom» picker: a Select2 (selectWoo) that searches the Prom category list by name, stores the id.
 *
 * Used on the Marketplaces page (default category, store category → Prom table)
 * and on attribute term screens. A product's own category is picked in the
 * product editor's «Prom.ua» block (Prom_Characteristics_Admin).
 *
 * Premium-only file (see the @fs_premium_only header of the main plugin file).
 *
 * @package Factorial2000_Catalog_Sync
 */

defined( 'ABSPATH' ) || exit;

use F2000CS\Marketplace_WC_Source;
use F2000CS\Prom_Categories;

/**
 * Link to the official Prom category list (ids) for people who want to look a number up.
 *
 * @return string HTML paragraph.
 */
function f2000cs_prom_category_reference_link(): string {
	return '<a href="' . esc_url( 'https://my.prom.ua/cabinet/export_categories/xls' ) . '" target="_blank" rel="noopener noreferrer">'
		. esc_html__( 'Довідник категорій Prom з номерами (ID) — XLS', 'factorial2000-catalog-sync' )
		. '</a>';
}

/**
 * Select2 with the chosen Prom category (the id is the value).
 *
 * Typing words (or the start of an id) searches the bundled Prom list over AJAX;
 * the value stays a plain number, so it is saved like before. An id that is not
 * in the list stays selectable and is flagged, so nothing is lost silently.
 *
 * @param string $name  Field name.
 * @param string $value Stored id.
 * @param array  $args  Optional: id, class, placeholder.
 * @return void
 */
function f2000cs_prom_category_input( string $name, string $value, array $args = array() ): void {
	$value = Prom_Categories::sanitize_id( $value );
	$path  = '' !== $value ? Prom_Categories::path( $value ) : '';
	$id    = (string) ( $args['id'] ?? '' );
	$class = trim( 'f2000cs-prom-cat ' . (string) ( $args['class'] ?? '' ) );
	?>
	<span class="f2000cs-prom-cat-wrap">
		<select name="<?php echo esc_attr( $name ); ?>" class="<?php echo esc_attr( $class ); ?>" <?php echo '' !== $id ? 'id="' . esc_attr( $id ) . '"' : ''; ?> data-placeholder="<?php echo esc_attr( (string) ( $args['placeholder'] ?? __( 'Назва або номер категорії Prom', 'factorial2000-catalog-sync' ) ) ); ?>">
			<option value=""></option>
			<?php if ( '' !== $value ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" selected data-unknown="<?php echo '' === $path ? '1' : '0'; ?>"><?php echo esc_html( '' !== $path ? $path . ' (#' . $value . ')' : '#' . $value . ' — ' . __( 'немає в довіднику Prom', 'factorial2000-catalog-sync' ) ); ?></option>
			<?php endif; ?>
		</select>
	</span>
	<?php
}

/**
 * AJAX: search the Prom category list.
 *
 * @return void
 */
function f2000cs_prom_category_ajax_search() {
	check_ajax_referer( 'f2000cs_prom_category_search', 'nonce' );

	if ( ! current_user_can( 'edit_products' ) && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Недостатньо прав.', 'factorial2000-catalog-sync' ) ) );
	}

	// Select2/selectWoo may send the search term as GET or POST depending on its
	// transport configuration; accept both so typing always searches.
	$raw_query = '';
	foreach ( array( $_REQUEST, $_GET, $_POST ) as $source ) {
		if ( isset( $source['q'] ) ) {
			$raw_query = wp_unslash( $source['q'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is checked above.
			break;
		}
	}
	$query = sanitize_text_field( is_scalar( $raw_query ) ? (string) $raw_query : '' );

	wp_send_json_success( Prom_Categories::search( $query, 30 ) );
}
add_action( 'wp_ajax_f2000cs_prom_category_search', 'f2000cs_prom_category_ajax_search' );

/**
 * Picker script and styles on the Marketplaces page and attribute term screens.
 *
 * @param string $hook Admin page hook suffix.
 * @return void
 */
function f2000cs_prom_category_enqueue( $hook ) {
	$hook    = (string) $hook;
	$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	$on_term = in_array( $hook, array( 'term.php', 'edit-tags.php' ), true ) && $screen && 0 === strpos( (string) $screen->taxonomy, 'pa_' );

	if ( false === strpos( $hook, 'f2000cs-marketplaces' ) && ! $on_term ) {
		return;
	}

	f2000cs_register_selectwoo();

	if ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
		wp_enqueue_style( 'woocommerce_admin_styles' );
	}

	wp_enqueue_script(
		'f2000cs-admin-prom-category',
		F2000CS_URL . 'assets/js/admin-prom-category.js',
		array( 'jquery', 'selectWoo' ),
		f2000cs_asset_version( 'assets/js/admin-prom-category.js' ),
		true
	);

	wp_localize_script(
		'f2000cs-admin-prom-category',
		'f2000csPromCategory',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'f2000cs_prom_category_search' ),
			'i18n'    => array(
				'nothing'   => __( 'Нічого не знайдено', 'factorial2000-catalog-sync' ),
				'tooShort'  => __( 'Введіть хоча б 2 символи назви або початок номера', 'factorial2000-catalog-sync' ),
				'searching' => __( 'Шукаю…', 'factorial2000-catalog-sync' ),
			),
		)
	);

	wp_enqueue_style(
		'f2000cs-admin-prom-category',
		F2000CS_URL . 'assets/css/admin-prom-category.css',
		array(),
		f2000cs_asset_version( 'assets/css/admin-prom-category.css' )
	);
}
add_action( 'admin_enqueue_scripts', 'f2000cs_prom_category_enqueue', 20 );
