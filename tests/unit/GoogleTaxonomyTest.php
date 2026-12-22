<?php
/**
 * Google taxonomy: the bundled list, what the feed sends and what the settings show.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Google_Merchant_Feed;
use F2000CS\Google_Taxonomy;
use F2000CS\Marketplace_Category_Tree;

if ( ! function_exists( 'esc_textarea' ) ) {
	/**
	 * Stub of esc_textarea().
	 *
	 * @param string $text Text.
	 * @return string
	 */
	function esc_textarea( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

/**
 * Tests.
 */
final class F2000CS_Unit_GoogleTaxonomyTest extends F2000CS_Unit_TestCase {

	/**
	 * Load the admin glue once.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once dirname( __DIR__, 2 ) . '/admin/page-marketplaces.php';
		Google_Taxonomy::reset();
	}

	/**
	 * Back to the bundled list.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Google_Taxonomy::reset();
		parent::tearDown();
	}

	/**
	 * Category the feed sends for a product, null when the element is absent.
	 *
	 * @param string $path     Shop category path.
	 * @param string $rules    Rules.
	 * @param string $fallback Default category.
	 * @return string|null
	 */
	private function sent( string $path, string $rules, string $fallback = '' ): ?string {
		$unit = array(
			'kind' => 'simple',
			'row'  => array(
				'ID'            => '10',
				'SKU'           => 'S-10',
				'Name'          => 'Товар',
				'Published'     => '1',
				'In stock?'     => '1',
				'Regular price' => '100',
				'Categories'    => $path,
				'Images'        => 'https://shop.test/a.jpg',
				'Permalink'     => 'https://shop.test/product/a/',
			),
		);
		$xml  = ( new Google_Merchant_Feed() )->process_unit(
			$unit,
			new Marketplace_Category_Tree(),
			array(
				'google_category_rules' => $rules,
				'google_category'       => $fallback,
			)
		)['xml'];

		$this->assertStringContainsString( '<g:id>', $xml, 'The product itself is always exported' );

		return preg_match( '~<g:google_product_category>(.*?)</g:google_product_category>~', $xml, $m ) ? html_entity_decode( $m[1] ) : null;
	}

	/**
	 * HTML of a settings field.
	 *
	 * @param string $key   Field key.
	 * @param string $value Stored value.
	 * @return string
	 */
	private function field_html( string $key, string $value ): string {
		$field = ( new Google_Merchant_Feed() )->fields()[ $key ];

		return $this->capture(
			static function () use ( $key, $field, $value ) {
				f2000cs_marketplace_render_field( $key, $field, $value );
			}
		);
	}

	public function test_data_file_loads_without_duplicates(): void {
		$lines = array_values(
			array_filter(
				(array) file( Google_Taxonomy::file(), FILE_IGNORE_NEW_LINES ),
				static function ( $line ) {
					return '' !== $line && '#' !== $line[0];
				}
			)
		);
		$ids   = array();
		$paths = array();

		foreach ( $lines as $line ) {
			$this->assertSame( 1, preg_match( '/^([1-9][0-9]*)\t(\S.*\S)$/u', $line, $m ), 'Bad line: ' . $line );
			$ids[]   = $m[1];
			$paths[] = $m[2];
		}

		$this->assertGreaterThan( 5000, count( $lines ) );
		$this->assertCount( count( $ids ), array_unique( $ids ), 'Duplicate ids' );
		$this->assertCount( count( $paths ), array_unique( $paths ), 'Duplicate paths' );
		$this->assertCount( count( $ids ), Google_Taxonomy::all(), 'Every line is loaded' );
	}

	public function test_lookup(): void {
		$this->assertSame( 'Apparel & Accessories > Shoes', Google_Taxonomy::path( '187' ) );
		$this->assertSame( 'Apparel & Accessories > Shoes', Google_Taxonomy::path( 187 ) );
		$this->assertTrue( Google_Taxonomy::exists( '166' ) );
		$this->assertFalse( Google_Taxonomy::exists( '2950' ) );
		$this->assertFalse( Google_Taxonomy::exists( '' ) );
	}

	public function test_presets_of_the_default_category_exist(): void {
		$options = ( new Google_Merchant_Feed() )->fields()['google_category']['options'];

		foreach ( array_keys( $options ) as $id ) {
			if ( '' !== (string) $id ) {
				$this->assertTrue( Google_Taxonomy::exists( $id ), 'Preset ' . $id );
			}
		}
	}

	public function test_known_id_is_exported(): void {
		$this->assertSame( '187', $this->sent( 'Взуття > Черевики', 'взуття=187' ) );
		$this->assertSame( '166', $this->sent( 'Інше', 'взуття=187', '166' ) );
	}

	public function test_unknown_id_falls_to_the_next_matching_rule(): void {
		$rules = "спорядження>ліхтарі=2950\nвзуття=187\nспорядження=1011";

		$this->assertSame( '1011', $this->sent( 'Спорядження > Ліхтарі', $rules, '166' ) );
	}

	public function test_unknown_id_falls_to_the_default(): void {
		$this->assertSame( '166', $this->sent( 'Спорядження > Ліхтарі', 'ліхтарі=2950', '166' ) );
	}

	public function test_unknown_id_is_never_exported(): void {
		$this->assertNull( $this->sent( 'Спорядження > Ліхтарі', 'ліхтарі=2950' ) );
		$this->assertNull( $this->sent( 'Спорядження > Ліхтарі', 'ліхтарі=2950', '2950' ) );
	}

	public function test_text_paths_are_exported_as_before(): void {
		$this->assertSame( 'Apparel & Accessories > Shoes', $this->sent( 'Взуття', 'взуття=Apparel & Accessories > Shoes' ) );
		$this->assertSame( 'Предметы одежды', $this->sent( 'Взуття', '', 'Предметы одежды' ), 'Google takes other languages too' );
	}

	public function test_missing_data_file_does_not_drop_ids(): void {
		$missing = static function () {
			return __DIR__ . '/no-such-file.tsv';
		};

		add_filter( 'f2000cs_google_taxonomy_file', $missing );
		Google_Taxonomy::reset();

		try {
			$this->assertSame( '187', $this->sent( 'Взуття', 'взуття=187' ) );
			$this->assertSame( Google_Taxonomy::UNVERIFIED, Google_Taxonomy::check( '187' )['status'] );
		} finally {
			remove_filter( 'f2000cs_google_taxonomy_file', $missing );
		}
	}

	public function test_check_recognizes_a_text_path(): void {
		$check = Google_Taxonomy::check( ' apparel & accessories>Shoes ' );

		$this->assertSame( Google_Taxonomy::KNOWN, $check['status'] );
		$this->assertSame( '187', $check['id'] );
		$this->assertSame( Google_Taxonomy::UNVERIFIED, Google_Taxonomy::check( 'Взуття' )['status'] );
		$this->assertSame( Google_Taxonomy::EMPTY_VALUE, Google_Taxonomy::check( '' )['status'] );
	}

	public function test_rules_show_category_names_and_warnings(): void {
		$html = $this->field_html( 'google_category_rules', "взуття=187\nквитки=499969\nліхтарі=2950\n<b>x</b>=<i>y</i>" );

		$this->assertStringContainsString( '<code>взуття</code>', $html );
		$this->assertStringContainsString( '187 — Apparel &amp; Accessories &gt; Shoes', $html );
		$this->assertStringContainsString( '499969 — Arts &amp; Entertainment &gt; Event Tickets', $html );
		$this->assertStringContainsString( 'Номера 2950 немає в таксономії Google.', $html );
		$this->assertStringContainsString( 'яких немає в таксономії Google: 2950.', $html, 'Summary above the scrolling list' );
		$this->assertSame( 2, substr_count( $html, 'f2000cs-mp-error' ), 'Only the unknown id is an error: summary and its row' );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
		$this->assertStringNotContainsString( '<i>y</i>', $html );
	}

	public function test_no_list_without_rules(): void {
		$this->assertStringNotContainsString( 'f2000cs-mp-google-names', $this->field_html( 'google_category_rules', '' ) );
	}

	public function test_default_category_shows_its_name_or_a_warning(): void {
		$this->assertStringContainsString( '1604 — Apparel &amp; Accessories &gt; Clothing</p>', $this->field_html( 'google_category', '1604' ) );
		$this->assertStringContainsString( 'f2000cs-mp-error', $this->field_html( 'google_category', '2950' ) );
		$this->assertStringNotContainsString( 'f2000cs-mp-google-name', $this->field_html( 'google_category', '' ) );
	}

	public function test_data_file_is_premium_only(): void {
		$main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/factorial2000-catalog-sync.php' );

		$this->assertSame( 1, preg_match( '/@fs_premium_only\s+([^\r\n]+)/', $main, $m ) );
		$this->assertContains( '/includes/marketplace/', array_map( 'trim', explode( ',', $m[1] ) ) );
	}
}
