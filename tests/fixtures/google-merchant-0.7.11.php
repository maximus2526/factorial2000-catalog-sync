<?php
/**
 * Units and saved 0.7.11 settings behind google-merchant-0.7.11.xml.
 *
 * The XML was written by Google_Merchant_Feed of commit 32cb7c9. Brands are single on purpose:
 * one brand per item is the only change a saved feed gets.
 *
 * @package Factorial2000_Catalog_Sync
 */

$f2000cs_row = static function ( array $fields, array $attributes ): array {
	$row = $fields + array(
		'Published'         => '1',
		'In stock?'         => '1',
		'Regular price'     => '1000',
		'Sale price'        => '',
		'Description'       => '<p>Опис &amp; деталі</p><p>Другий абзац</p>',
		'Short description' => 'Коротко',
	);
	$i   = 0;

	foreach ( $attributes as $name => $value ) {
		++$i;
		$row[ "Attribute {$i} name" ]     = $name;
		$row[ "Attribute {$i} value(s)" ] = $value;
		$row[ "Attribute {$i} visible" ]  = '1';
	}

	return $row;
};

$f2000cs_child = static function ( string $id, array $attributes, array $fields = array() ) use ( $f2000cs_row ): array {
	return $f2000cs_row(
		$fields + array(
			'ID'          => $id,
			'Type'        => 'variation',
			'Name'        => 'Футболка жіноча',
			'Images'      => "https://shop.test/v{$id}.jpg",
			'Permalink'   => "https://shop.test/product/f/?attribute_pa_x={$id}",
			'Description' => '',
		),
		$attributes
	);
};

return array(
	'settings' => array(
		'shop_name'             => 'Магазин',
		'shop_description'      => '',
		'site_url'              => 'https://shop.test',
		'language'              => 'uk',
		'currency'              => 'UAH',
		'id_prefix'             => 'gla_',
		'include_unpublished'   => '0',
		'regular_price_only'    => '0',
		'exclude_out_of_stock'  => '0',
		'default_brand'         => 'Типовий',
		'gender'                => 'unisex',
		'age_group'             => 'adult',
		'google_category'       => '1604',
		'google_category_rules' => '',
		'mpn_meta_key'          => 'f2000cs-updater-vendor',
		'exclude_rules'         => '[{"action":"exclude","field":"attribute","attr":"Колір","op":"is","value":"Червоний"}]',
		'schedule'              => 'daily',
		'after_sync'            => false,
	),
	'units'    => array(
		// Scheduled sale, lists of materials and seasons, a gender in the category.
		array(
			'kind' => 'simple',
			'row'  => $f2000cs_row(
				array(
					'ID'                    => '10',
					'SKU'                   => 'S-10',
					'Name'                  => 'Куртка',
					'Sale price'            => '899,50',
					'Sale price dates from' => '2026-12-01T00:00:00+02:00',
					'Sale price dates to'   => '2099-12-31T23:59:59+02:00',
					'Categories'            => 'Чоловічий одяг > Куртки',
					'Images'                => 'https://shop.test/a.jpg, https://shop.test/b.jpg',
					'Permalink'             => 'https://shop.test/product/k/',
				),
				array(
					'Бренд'    => 'Acme',
					'Матеріал' => 'Бавовна, Поліестер',
					'Сезон'    => 'Осінь, Зима',
					'Стать'    => 'Чоловіча, Жіноча',
				)
			),
		),
		// Sizes only.
		array(
			'kind'     => 'group',
			'parent'   => $f2000cs_row(
				array(
					'ID'         => '20',
					'Type'       => 'variable',
					'Name'       => 'Футболка жіноча',
					'Categories' => 'Одяг > Футболки',
					'Images'     => 'https://shop.test/m.jpg, https://shop.test/g.jpg',
					'Permalink'  => 'https://shop.test/product/f/',
				),
				array(
					'Колір'    => 'Чорний',
					'Розмір'   => 'M, 46,5',
					'Матеріал' => 'Бавовна',
				)
			),
			'children' => array(
				$f2000cs_child( '21', array( 'Розмір' => 'M' ) ),
				$f2000cs_child( '22', array( 'Розмір' => '46,5' ), array( 'In stock?' => '0' ) ),
				// No picture of its own.
				$f2000cs_child( '23', array(), array( 'Images' => '' ) ),
			),
		),
		// Colours, one excluded by a rule.
		array(
			'kind'     => 'group',
			'parent'   => $f2000cs_row(
				array(
					'ID'         => '30',
					'Type'       => 'variable',
					'Name'       => 'Кепка',
					'Categories' => 'Кепки',
					'Images'     => 'https://shop.test/v31.jpg, https://shop.test/v32.jpg',
					'Permalink'  => 'https://shop.test/product/c/',
				),
				array( 'Колір' => 'Чорний, Червоний, Олива' )
			),
			'children' => array(
				$f2000cs_child( '31', array( 'Колір' => 'Чорний' ) ),
				$f2000cs_child( '32', array( 'Колір' => 'Червоний' ) ),
				$f2000cs_child( '33', array( 'Колір' => 'Олива' ) ),
			),
		),
	),
);
