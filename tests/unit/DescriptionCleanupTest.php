<?php
/**
 * «Прибрати з описів» and «Пріоритетні бренди» on the Prom, ROZETKA and Google feeds.
 *
 * @package Factorial2000_Catalog_Sync
 */

use F2000CS\Google_Merchant_Feed;
use F2000CS\Marketplace_Category_Tree;
use F2000CS\Marketplace_Description_Cleanup;
use F2000CS\Marketplace_Feed;
use F2000CS\Prom_Feed;
use F2000CS\Rozetka_Feed;
use PHPUnit\Framework\Attributes\DataProvider;

require_once dirname( __DIR__ ) . '/includes/f2000tr-stubs.php';

/**
 * Shared content settings of the feeds.
 */
final class F2000CS_Unit_DescriptionCleanupTest extends F2000CS_Unit_TestCase {

	/**
	 * Settings that replace the must-use plugin.
	 */
	const RULES = ".rechovyk-prod-guide\n/poshyreni-pytannia/";

	/**
	 * Hooks are global: leave none behind.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( F2000CS_Test_State::$hooks['f2000cs_prom_description_html'], F2000CS_Test_State::$hooks['f2000cs_prom_preferred_vendors'] );
		parent::tearDown();
	}

	/**
	 * The description filter of the must-use plugin, as it was.
	 *
	 * @param string $raw HTML.
	 * @return string
	 */
	public static function mu_plugin( string $raw ): string {
		$raw = (string) preg_replace( '/<p\b[^>]*class=["\'][^"\']*rechovyk-prod-guide[^"\']*["\'][^>]*>.*?<\/p>/isu', '', $raw );
		$raw = (string) preg_replace( '/<p\b[^>]*>[^<]*<a\b[^>]*href=["\'][^"\']*\/poshyreni-pytannia\/?["\'][^>]*>.*?<\/a>[^<]*<\/p>/isu', '', $raw );

		return $raw;
	}

	/**
	 * Cleanup by the settings text.
	 *
	 * @param string $html  HTML.
	 * @param string $rules Rules.
	 * @return string
	 */
	private static function clean( string $html, string $rules = self::RULES ): string {
		return Marketplace_Description_Cleanup::apply( $html, Marketplace_Description_Cleanup::parse_rules( $rules ) );
	}

	/**
	 * Product row.
	 *
	 * @param array<string,string> $extra Overrides.
	 * @return array<string,string>
	 */
	private static function row( array $extra = array() ): array {
		return array_merge(
			array(
				'ID'            => '10',
				'Type'          => 'simple',
				'SKU'           => 'SKU-10',
				'Name'          => 'Куртка',
				'Published'     => '1',
				'Description'   => '<p>Тепла куртка</p>',
				'In stock?'     => '1',
				'Stock'         => '3',
				'Regular price' => '1000',
				'Brands'        => 'Acme',
				'Categories'    => 'Одяг > Куртки',
				'Images'        => 'https://shop.test/a.jpg',
				'Permalink'     => 'https://shop.test/kurtka/',
			),
			$extra
		);
	}

	/**
	 * XML of one product.
	 *
	 * @param Marketplace_Feed     $feed     Feed.
	 * @param array<string,string> $row      Row.
	 * @param array<string,string> $settings Settings.
	 * @return string
	 */
	private static function xml( Marketplace_Feed $feed, array $row, array $settings ): string {
		$unit = array(
			'kind' => 'simple',
			'row'  => $row,
		);

		return $feed->process_unit( $unit, new Marketplace_Category_Tree(), $feed->with_defaults( $settings + array( 'currency' => 'UAH' ) ) )['xml'];
	}

	/**
	 * Decoded content of an element.
	 *
	 * @param string $xml XML.
	 * @param string $tag Element.
	 * @return string
	 */
	private static function text( string $xml, string $tag ): string {
		self::assertSame( 1, preg_match( '~<' . $tag . '>(.*?)</' . $tag . '>~su', $xml, $m ), $tag );

		return 0 === strpos( $m[1], '<![CDATA[' ) ? substr( $m[1], 9, -3 ) : html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Descriptions the settings and the must-use plugin clean in the same way.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function same_as_mu_plugin(): array {
		$keep = '<p>Міцна тканина.</p>';

		return array(
			'nested tags in the guide'     => array( $keep . '<p class="rechovyk-prod-guide"><strong>Гайд:</strong> <a href="/g/"><em>як</em> обрати</a></p>', $keep ),
			'several on one line'          => array( '<p class="rechovyk-prod-guide">1</p>' . $keep . '<p class="rechovyk-prod-guide">2</p><p><a href="/poshyreni-pytannia/">FAQ</a></p><p>Б</p>', $keep . '<p>Б</p>' ),
			'single quotes'                => array( "<p class='rechovyk-prod-guide'>1</p><p><a href='/poshyreni-pytannia/'>FAQ</a></p>" . $keep, $keep ),
			'one of several classes'       => array( '<p id="x" class="note rechovyk-prod-guide big" data-a="1">1</p>' . $keep, $keep ),
			'absolute URL'                 => array( $keep . '<p>Див. <a target="_blank" href="https://shop.test/poshyreni-pytannia/">FAQ</a>.</p>', $keep ),
			'other language in the URL'    => array( $keep . '<p><a href="https://shop.test/ru/poshyreni-pytannia/">FAQ</a></p>', $keep ),
			'no last slash'                => array( $keep . '<p><a href="/poshyreni-pytannia">FAQ</a></p>', $keep ),
			'link in a longer paragraph'   => array( $keep . '<p>Довгий текст про розміри. Питання? <a href="/poshyreni-pytannia/">FAQ</a> Ще текст.</p>', $keep ),
			'line breaks in the paragraph' => array( "<p class=\"rechovyk-prod-guide\">\nГайд\n</p>\n" . $keep, "\n" . $keep ),
			'unrelated text stays'         => array( $keep . '<p class="guide">А</p><p>Див. <a href="/dostavka/">доставка</a></p><p>poshyreni-pytannia</p>', $keep . '<p class="guide">А</p><p>Див. <a href="/dostavka/">доставка</a></p><p>poshyreni-pytannia</p>' ),
		);
	}

	/**
	 * Same result as the must-use plugin.
	 *
	 * @param string $html     Description.
	 * @param string $expected Result.
	 * @return void
	 */
	#[DataProvider( 'same_as_mu_plugin' )]
	public function test_same_result_as_the_mu_plugin( string $html, string $expected ) {
		$this->assertSame( $expected, self::mu_plugin( $html ), 'Must-use plugin' );
		$this->assertSame( $expected, self::clean( $html ), 'Settings' );

		// The same on the feeds: the setting against the filter.
		$row = self::row( array( 'Description' => $html ) );

		foreach ( array( new Prom_Feed(), new Rozetka_Feed() ) as $feed ) {
			$by_setting = self::xml( $feed, $row, array( 'description_cleanup' => self::RULES ) );

			add_filter( 'f2000cs_prom_description_html', array( self::class, 'mu_plugin' ) );
			$by_filter = self::xml( $feed, $row, array() );
			$both      = self::xml( $feed, $row, array( 'description_cleanup' => self::RULES ) );
			unset( F2000CS_Test_State::$hooks['f2000cs_prom_description_html'] );

			$this->assertSame( $by_filter, $by_setting, $feed->id() );
			$this->assertSame( $by_filter, $both, $feed->id() . ': both at once' );
		}
	}

	/**
	 * Descriptions where the results differ: must-use plugin, settings.
	 *
	 * @return array<string, array{0:string,1:string,2:string}>
	 */
	public static function different_from_mu_plugin(): array {
		$keep = '<p>Міцна тканина.</p>';
		$tags = '<p><strong>Питання?</strong> <a href="/poshyreni-pytannia/">FAQ</a></p>';
		$args = '<p><a href="/poshyreni-pytannia/?a=1#b">FAQ</a></p>';
		$div  = '<div class="rechovyk-prod-guide"><div>Гайд</div>Ще</div>';
		$long = '<p class="rechovyk-prod-guide-old">А</p>';
		$br   = '<p>Опис.<br>Питання? <a href="/poshyreni-pytannia/">FAQ</a></p>';

		return array(
			'other tags near the link'          => array( $keep . $tags, $keep . $tags, $keep ),
			'arguments in the URL'              => array( $keep . $args, $keep . $args, $keep ),
			'class on another element'          => array( $keep . $div, $keep . $div, $keep ),
			'longer class with the same start'  => array( $keep . $long, $keep, $keep . $long ),
			'line break in the paragraph'       => array( $keep . $br, $keep . $br, $keep ),
			'classic text without paragraphs'   => array( "Опис.\n\n<a href=\"/poshyreni-pytannia/\">FAQ</a>\n\nСклад.", "Опис.\n\n<a href=\"/poshyreni-pytannia/\">FAQ</a>\n\nСклад.", "Опис.\n\n\n\nСклад." ),
			'the next paragraph is not swallowed' => array( '<p><a href="/poshyreni-pytannia/">FAQ</a> <b>!</b></p><p>Потрібне</p><p><a href="/x/">X</a></p>' . $keep, $keep, '<p>Потрібне</p><p><a href="/x/">X</a></p>' . $keep ),
			'guide without a closing tag'       => array( '<p class="rechovyk-prod-guide">Гайд<p>Потрібне</p>' . $keep, $keep, '<p>Потрібне</p>' . $keep ),
		);
	}

	/**
	 * Known differences from the must-use plugin.
	 *
	 * @param string $html     Description.
	 * @param string $mu       Must-use plugin result.
	 * @param string $settings Settings result.
	 * @return void
	 */
	#[DataProvider( 'different_from_mu_plugin' )]
	public function test_known_differences_from_the_mu_plugin( string $html, string $mu, string $settings ) {
		$this->assertSame( $mu, self::mu_plugin( $html ), 'Must-use plugin' );
		$this->assertSame( $settings, self::clean( $html ), 'Settings' );
	}

	/**
	 * A class rule takes the whole element, nested ones of the same name included.
	 *
	 * @return void
	 */
	public function test_class_rule_takes_nested_elements() {
		$this->assertSame( 'AB', self::clean( 'A<div class="guide"><div>inner</div>LEAK</div>B', '.guide' ) );
		$this->assertSame( '<ul><li>1</li></ul>', self::clean( '<ul><li class="guide">x<ul><li>y</li></ul></li><li>1</li></ul>', '.guide' ) );
		$this->assertSame( 'AB', self::clean( 'A<img class="guide" src="x.jpg">B', '.guide' ) );
		$this->assertSame( '<div class="guide">A', self::clean( '<div class="guide">A', '.guide' ), 'Never closed: nothing is cut' );
		$this->assertSame( '<!-- <p class="guide"> -->A', self::clean( '<!-- <p class="guide"> -->A', '.guide' ) );
	}

	/**
	 * Text and link rules take the nearest block, never its neighbours.
	 *
	 * @return void
	 */
	public function test_paragraph_is_the_nearest_block() {
		foreach ( array( 'гайд', '/faq/' ) as $rule ) {
			$hit = '<a href="/faq/">Гайд</a>';

			$this->assertSame( '<ul><li>1</li></ul>', self::clean( "<ul><li>1</li><li>Див. $hit</li></ul>", $rule ) );
			$this->assertSame( '<div><p>1</p></div>', self::clean( "<div><p>1</p><div>$hit</div></div>", $rule ) );
			$this->assertSame( '<div><p>1</p><p>2</p></div>', self::clean( "<div><p>1</p>Див. $hit<p>2</p></div>", $rule ), 'Loose text between blocks' );
			$this->assertSame( "Один\nдва\n\n\n\nТри", self::clean( "Один\nдва\n\nДив. $hit\n\nТри", $rule ), 'Blank lines' );
			$this->assertSame( "<ul><li>1</li></ul>\r\n\r\n\r\n\r\nТри", self::clean( "<ul><li>1</li></ul>\r\n\r\n$hit\r\n\r\nТри", $rule ), 'Text after a list' );
			$this->assertSame( '<table><tr><td>1</td><td></td></tr></table>', self::clean( "<table><tr><td>1</td><td>$hit</td></tr></table>", $rule ), 'The table keeps its cells' );
		}

		$this->assertSame( '<p>1</p>', self::clean( '<a href="/faq/"><div>FAQ</div></a><p>1</p>', '/faq/' ), 'A link around a block' );
	}

	/**
	 * Entities, Cyrillic, case, inline tags and non-breaking spaces do not hide a text.
	 *
	 * @return void
	 */
	public function test_text_rule_sees_what_the_reader_sees() {
		$keep = '<p>Склад: бавовна &amp; льон</p>';

		$this->assertSame( $keep, self::clean( $keep . '<p>ДИВІТЬСЯ&nbsp;<b>та</b>кож: інше</p>', 'дивіться також' ) );
		$this->assertSame( $keep, self::clean( $keep . '<p>Питання &amp; відповіді</p>', 'Питання & відповіді' ) );
		$this->assertSame( $keep, self::clean( $keep . '<p>&laquo;Гайд&raquo; для сайту</p>', '«Гайд»' ) );
		$this->assertSame( $keep, self::clean( $keep . '<p>Рядок<br />далі</p>', 'рядок далі' ) );
		$this->assertSame( $keep, self::clean( $keep, 'class' ), 'Markup is not text' );
	}

	/**
	 * Encoded paths survive saving; rules that would match everything are ignored.
	 *
	 * @return void
	 */
	public function test_encoded_and_empty_paths() {
		$encoded = '/%d0%b3%d0%b0%d0%b9%d0%b4/';

		foreach ( array( new Prom_Feed(), new Rozetka_Feed(), new Google_Merchant_Feed() ) as $feed ) {
			$this->assertSame( "/гайд/\nЗнижка 20%", $feed->sanitize( array( 'description_cleanup' => $encoded . "\r\n Знижка 20%" ) )['description_cleanup'], $feed->id() );
		}

		foreach ( array( $encoded, '/гайд/' ) as $rule ) {
			$this->assertSame( '', self::clean( '<p><a href="https://shop.test/%D0%B3%D0%B0%D0%B9%D0%B4/">1</a></p><p><a href="/гайд">2</a></p>', $rule ) );
		}

		$this->assertSame( array(), Marketplace_Description_Cleanup::parse_rules( "/\n//\n.\n-\n/%2F/" ) );
	}

	/**
	 * Very long descriptions: the rule works and no text is lost.
	 *
	 * @return void
	 */
	public function test_very_long_description() {
		$long = str_repeat( 'Опис товару ', 100000 );
		$html = '<p>' . $long . '</p><p class="rechovyk-prod-guide">' . $long . '</p><p>' . $long . '<a href="/poshyreni-pytannia/">FAQ</a></p>';

		$this->assertSame( '<p>' . $long . '</p>', self::clean( $html ) );
		$this->assertSame( '', self::clean( '<p>' . $long . 'гайд</p>', 'гайд' ) );

		// Here preg_replace() gives up («Backtrack limit exhausted»): the text must stay.
		$open = '<p><a href="/x/">' . $long . '</a></p>';
		$this->assertNull( preg_replace( '/<a\b[^>]*>(.*?)<\/a>/isu', '$1', $open ) );
		$this->assertSame( '<p>' . trim( $long ) . ' </p>', Prom_Feed::normalize_description_html( $open ) );
	}

	/**
	 * Without the settings nothing changes, and a rule that matches nothing changes nothing.
	 *
	 * @return void
	 */
	public function test_defaults_change_nothing() {
		$html = "Опис &amp; <B>склад</B>\n\n<ul>\n<li>1</li></ul>\n<a href='/x/'>x</a>";
		$row  = self::row( array( 'Description' => $html, 'Brands' => 'Бренд А, Бренд Б' ) );

		foreach ( array( new Prom_Feed(), new Rozetka_Feed(), new Google_Merchant_Feed() ) as $feed ) {
			$this->assertSame( '', $feed->defaults()['description_cleanup'] );
			$this->assertSame( '', $feed->defaults()['preferred_brands'] );
			$this->assertSame(
				self::xml( $feed, $row, array() ),
				self::xml( $feed, $row, array( 'description_cleanup' => ".none\n/none/\nнемає такого", 'preferred_brands' => 'Інший' ) ),
				$feed->id()
			);
		}

		$this->assertSame( $html, self::clean( $html, ".none\n/none/\nнемає такого" ) );
	}

	/**
	 * Both languages are cleaned; what becomes empty takes the usual fallback.
	 *
	 * @return void
	 */
	public function test_languages_and_fallback() {
		F2000CS_Test_State::$f2000tr_languages        = array(
			'uk' => array( 'name' => 'Українська', 'locale' => 'uk' ),
			'ru' => array( 'name' => 'Русский', 'locale' => 'ru_RU' ),
		);
		F2000CS_Test_State::$f2000tr_default_language = 'uk';

		$guide    = '<p class="rechovyk-prod-guide">Гайд</p>';
		$settings = array( 'description_cleanup' => self::RULES );
		$row      = self::row(
			array(
				'Name'        => '[:uk]Куртка[:ru]Куртка ру[:]',
				'Description' => "[:uk]<p>Опис</p>$guide" . "[:ru]<p>Описание</p>$guide" . '<p><a href="/ru/poshyreni-pytannia/">FAQ</a></p>[:]',
			)
		);

		foreach ( array( new Prom_Feed(), new Rozetka_Feed() ) as $feed ) {
			$xml = self::xml( $feed, $row, $settings );
			$this->assertSame( '<p>Описание</p>', self::text( $xml, 'description' ), $feed->id() );
			$this->assertSame( '<p>Опис</p>', self::text( $xml, 'description_ua' ), $feed->id() );

			// One language has nothing but the guide: it takes the short description.
			$one = array_merge( $row, array( 'Description' => "[:uk]<p>Опис</p>[:ru]{$guide}[:]", 'Short description' => '[:uk]Коротко[:ru]Кратко[:]' ) );
			$xml = self::xml( $feed, $one, $settings );
			$this->assertSame( '<p>Кратко</p>', self::text( $xml, 'description' ), $feed->id() );
			$this->assertSame( '<p>Опис</p>', self::text( $xml, 'description_ua' ), $feed->id() );

			// Nothing at all: the name.
			$none = array_merge( $row, array( 'Description' => "[:uk]{$guide}[:ru]<div>{$guide}</div>[:]" ) );
			$xml  = self::xml( $feed, $none, $settings );
			$this->assertSame( '<p>Куртка ру</p>', self::text( $xml, 'description' ), $feed->id() );
			$this->assertSame( '<p>Куртка</p>', self::text( $xml, 'description_ua' ), $feed->id() );
		}

		$google = self::xml( new Google_Merchant_Feed(), $row, $settings );
		$this->assertStringContainsString( 'Опис', $google );
		$this->assertStringNotContainsString( 'Гайд', $google );
	}

	/**
	 * A filter that empties the description leads to the fallback too.
	 *
	 * @return void
	 */
	public function test_filter_that_empties_the_description() {
		add_filter( 'f2000cs_prom_description_html', array( self::class, 'mu_plugin' ) );

		$xml = self::xml( new Prom_Feed(), self::row( array( 'Description' => '<p class="rechovyk-prod-guide">Гайд</p>' ) ), array( 'description_fallback_snippet' => 'Опис незабаром.' ) );
		$this->assertSame( '<p>Куртка. Опис незабаром.</p>', self::text( $xml, 'description' ) );
	}

	/**
	 * Preferred brands: the setting gives what the filter gave, on every feed.
	 *
	 * @return void
	 */
	public function test_preferred_brands() {
		$cells = array(
			'Kiborg, Militex'             => 'Militex',
			'Acme, KIBORG'                => 'KIBORG',
			'Без бренду, Acme, Kiborg'    => 'Kiborg',
			'Acme, Nova'                  => 'Acme',
			'Acme'                        => 'Acme',
		);

		foreach ( $cells as $cell => $expected ) {
			$this->assertSame( $expected, Prom_Feed::single_vendor( $cell, 'militex, kiborg' ), $cell );
			$this->assertSame( $expected, Google_Merchant_Feed::single_brand( $cell, 'militex, kiborg' ), $cell );

			foreach ( array( 'vendor' => new Prom_Feed(), 'vendor ' => new Rozetka_Feed(), 'g:brand' => new Google_Merchant_Feed() ) as $tag => $feed ) {
				$this->assertSame( $expected, self::text( self::xml( $feed, self::row( array( 'Brands' => $cell ) ), array( 'preferred_brands' => 'militex, kiborg' ) ), trim( $tag ) ), $feed->id() . ': ' . $cell );
			}
		}

		add_filter(
			'f2000cs_prom_preferred_vendors',
			static function (): array {
				return array( 'militex', 'kiborg' );
			}
		);

		foreach ( $cells as $cell => $expected ) {
			$this->assertSame( $expected, Prom_Feed::single_vendor( $cell ), 'Filter: ' . $cell );
		}

		$this->assertSame( 'Militex', Prom_Feed::single_vendor( 'Nova, Militex', 'Nova' ), 'The filter goes first' );
		$this->assertSame( 'Nova', Prom_Feed::single_vendor( 'Acme, Nova', 'Nova' ), 'Then the setting' );
	}

	/**
	 * Commas that belong to a name and brands in two languages.
	 *
	 * @return void
	 */
	public function test_brand_with_a_comma_and_languages() {
		$this->assertSame( array( 'Johnson & Johnson, Inc.' ), Marketplace_Feed::split_brands( 'Johnson & Johnson, Inc.' ) );
		$this->assertSame( array( 'Foo, Ltd', 'Bar\Baz', 'A, B', 'Incase' ), Marketplace_Feed::split_brands( 'Foo, Ltd, Bar\Baz, A\\, B, Incase' ) );
		$this->assertSame( 'Johnson & Johnson, Inc.', Prom_Feed::single_vendor( 'Johnson & Johnson, Inc.' ) );

		F2000CS_Test_State::$f2000tr_languages        = array(
			'uk' => array( 'name' => 'Українська', 'locale' => 'uk' ),
			'ru' => array( 'name' => 'Русский', 'locale' => 'ru_RU' ),
		);
		F2000CS_Test_State::$f2000tr_default_language = 'uk';

		$row = self::row( array( 'Brands' => '[:uk]Мрія, Зоря[:ru]Мечта, Заря[:]' ) );

		foreach ( array( 'vendor' => new Prom_Feed(), 'vendor ' => new Rozetka_Feed(), 'g:brand' => new Google_Merchant_Feed() ) as $tag => $feed ) {
			$this->assertSame( 'Мрія', self::text( self::xml( $feed, $row, array() ), trim( $tag ) ), $feed->id() );
			$this->assertSame( 'Зоря', self::text( self::xml( $feed, $row, array( 'preferred_brands' => 'зоря' ) ), trim( $tag ) ), $feed->id() );
		}
	}

	/**
	 * A long paragraph keeps its own text: only the sentence with the link goes.
	 *
	 * @return void
	 */
	public function test_long_paragraph_loses_only_the_sentence_with_the_link(): void {
		$rules = \F2000CS\Marketplace_Description_Cleanup::parse_rules( '/faq/' );
		$apply = static function ( string $html ) use ( $rules ): string {
			return \F2000CS\Marketplace_Description_Cleanup::apply( $html, $rules );
		};
		$sizes = 'А — ширина виробу, складеного навпіл; В — довжина по зовнішньому боковому шву від краю до краю; С — довжина по внутрішньому шву; допустима похибка ±2 см. ';

		$this->assertSame( '<p><strong>Розміри:</strong> ' . $sizes . '</p><p>Далі.</p>', $apply( '<p><strong>Розміри:</strong> ' . $sizes . '<a href="/faq/">Питання</a>.</p><p>Далі.</p>' ) );
		$this->assertSame( '<p>' . $sizes . 'Кінець.</p>', $apply( '<p>' . $sizes . 'Детальніше в розділі <a href="/faq/">питання</a> на сайті. Кінець.</p>' ) );
		$this->assertSame( '<p>' . $sizes . '<br></p>', $apply( '<p>' . $sizes . '<br>Питання: <a href="/faq/">тут</a></p>' ), 'A tag also ends the sentence' );
		$this->assertSame( '<p>' . $sizes . '</p>', $apply( '<p>' . $sizes . '<a href="/faq/">Раз</a>. <a href="/faq/?a=1">Два</a>.</p>' ), 'Two links' );
		$this->assertSame( '<p>Далі.</p>', $apply( '<p>Більше в розділі <a href="/faq/">питання</a>.</p><p>Далі.</p>' ), 'A short one goes whole' );
	}
}
