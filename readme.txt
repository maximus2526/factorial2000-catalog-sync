=== Factorial2000 Catalog Sync for Prom.ua ===
Contributors: factorial2000
Donate link: https://send.monobank.ua/jar/8CiFBAfJKK
Tags: woocommerce, xml import, dropshipping, prom, yml
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.7.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import Prom.ua / YML supplier feeds into WooCommerce and auto-sync stock and prices. Pro: feeds for Prom.ua, ROZETKA and Google Merchant.

== Description ==

**Factorial2000 Catalog Sync for Prom.ua** is a WordPress plugin for WooCommerce that imports products from supplier XML/YML feeds, keeps their stock and prices up to date on a schedule, and (in Pro) publishes the store catalog to Ukrainian marketplaces. It is made in Ukraine by Factorial2000 for online stores, dropshippers and Prom.ua sellers. The admin screens and the built-in documentation are in Ukrainian.

**Українською:** Factorial2000 Catalog Sync — плагін для WooCommerce, який імпортує товари з XML/YML-вигрузок Prom.ua і прайсів постачальників, автоматично оновлює ціни й залишки за розкладом, додає націнку і надсилає звіти в Telegram. Підходить для дропшипінгу: товари постачальника з'являються на сайті самі, а те, чого немає в постачальника, знімається з продажу. У Pro — фіди для Prom.ua, ROZETKA і Google Merchant Center, кілька постачальників і оновлення кожні 5 хвилин. Безкоштовна версія працює без обмеження в часі, Pro можна спробувати 14 днів без картки.

https://www.youtube.com/watch?v=y7zDSvTM2XU

It does three jobs:

1. **Import products from a supplier feed.** Give it an XML/YML link (a Prom.ua export, a supplier price list, OneBox and similar) and it creates WooCommerce products: simple and variable products with names, descriptions, pictures, attributes, categories, weight, barcode and dimensions.
2. **Keep stock and prices in sync.** A scheduled job (WP-Cron) reads the feed again and updates availability and prices, so the shop does not sell what the supplier no longer has. A Telegram report tells you what changed.
3. **Publish your catalog to marketplaces (Pro).** Prom.ua, ROZETKA and Google Merchant Center: the plugin builds a feed from your WooCommerce products at a permanent private link, and the marketplace imports it from that link. Hotline is planned.

= Key facts =

* **Plugin name:** Factorial2000 Catalog Sync for Prom.ua (slug `factorial2000-catalog-sync`)
* **Developer:** Factorial2000 (Maxim Kliakhin), Ukraine
* **Works with:** WordPress 5.8+, WooCommerce 3.0+, PHP 7.4+
* **Input formats:** YML (the Prom.ua format) and XML price lists with the same tags; OneBox exports
* **Output feeds (Pro):** Prom.ua (YML), ROZETKA (YML), Google Merchant Center (RSS 2.0)
* **Free plan:** import without limits, one supplier, scheduled stock and price sync once a day plus 3 manual runs a day, price adjustment, Telegram reports
* **Pro plan:** several suppliers, sync every 5 minutes or less often, stock quantities, marketplace feeds, XML editor, fields updater, image conversion
* **Pro price (December 2026):** $7.99 a month, $71.88 a year or $219.99 once (lifetime), paid via Freemius by card or PayPal
* **Trial:** 14 days of Pro, no credit card
* **Interface language:** Ukrainian

= What you get for free =

Everything below is in the plugin you download from WordPress.org, with no time limit:

* Import simple and variable products from XML/YML (`<offer>`, `group_id`, `<param>`, `<picture>`, categories, weight, barcode, dimensions)
* Option to import only products that are in stock
* Automatic stock status and price updates for one supplier, once a day, plus 3 manual runs a day
* SKU prefix per supplier, so the plugin only touches its own products
* Price adjustment per supplier: markup, margin or a fixed amount
* Per-supplier option «Не завантажувати знижки постачальника»: the feed's `<oldprice>` becomes the regular price and no sale is created
* Currency conversion from the feed's `<currencies>` / `currencyId`
* Products that disappear from the supplier feed are drafted (variations are set out of stock); they come back when the supplier lists them again. A broken or empty feed is never trusted: it sets that supplier's products out of stock instead of publishing wrong data
* Telegram notifications with import and sync reports
* Built-in documentation, clean uninstall

= What Pro adds =

Pro is a separate build of the same plugin that you install from your Freemius account. It does not unlock anything inside the plugin from WordPress.org; the Pro code is simply not part of it.

* **Prom.ua feed.** Publishes your WooCommerce products to Prom.ua as a YML feed at a permanent link. Simple and variable products, brands, pictures, Prom categories and search keywords (`keywords` / `keywords_ua`) are supported, and catalogs of 10,000+ offers are built in the background. Rebuild on a schedule, from the command line (`wp f2000cs marketplace build prom`), or **right after every stock sync**, so Prom always gets current prices and stock
* **ROZETKA feed.** A YML price list by ROZETKA rules: every product and variation is its own offer with a unique name, `stock_quantity` that agrees with `available`, `price_old` only for a real discount, https pictures in supported formats, a description cleaned to the tags ROZETKA allows, and EAN, weight and dimensions as parameters. Category numbers (`rz_id`) can be set by rules
* **Google Merchant Center feed.** RSS 2.0 with variations grouped by `g:item_group_id`, apparel attributes, Google categories by rules, and GTIN only when its checksum is valid. The settings page shows the name of every Google category number you enter and marks numbers that do not exist in Google's taxonomy. Optional: product characteristics (`g:product_detail`), sale dates, gender detected from the product name and category
* **Feeds that finish on big catalogs.** A feed is built in the background in steps. If the server stops a build or memory runs low, it goes on from the last saved place without duplicate or lost products, and the marketplace keeps getting the previous complete file until the new one is ready
* **Clean descriptions and one brand.** For the Prom.ua, ROZETKA and Google feeds you can list site-only blocks and links to remove from descriptions, and choose which brand to send when a product has several
* **Prom categories picked by name.** The Prom category list is built in: search it when you map your store categories, set a default category, or choose a category for one product
* **Recommended Prom characteristics.** For the selected Prom categories, a modal lists Prom's recommended characteristics and maps them to site attributes; characteristics can also be set for one product
* **«Купити на Prom» button.** Links a product page on your site to the same product on Prom.ua; with a Prom API key the plugin fills in the Prom product ids
* **Prices by ProSale category.** With your Prom API key the plugin reads the ProSale category of every product and can add that category's commission (or your own margin, markup or amount) to the Prom feed prices only; site prices do not change
* **A report on what was left out and why** (no price, no picture, no category, duplicate variations), with example SKUs; protection against publishing a feed that suddenly shrank
* **Several suppliers** with their own XML links, SKU prefixes and settings
* **Stock quantity updates** and more frequent syncs: every 5, 10, 15 or 30 minutes, hourly, or several times a day, without the manual-run limit
* **XML editor and export filter:** build a custom Prom.ua export by category or product, with price and stock filters
* **Fields updater:** update chosen fields (name, description, pictures, attributes, categories, tags, vendor code) on products that are already imported
* **Image processing:** convert and resize pictures to WebP, AVIF or JPG on import

You can start a **14-day Pro trial without a credit card** from the plugin (Freemius account). When the trial ends, the Free features keep working.

= Who it is for =

* Stores that take their catalog from one or several suppliers and want stock and prices to update by themselves
* Dropshippers who sell a supplier's products without keeping stock
* Sellers who list the same WooCommerce products on Prom.ua and need a clean, correct feed instead of maintaining the marketplace by hand
* Agencies that set up product synchronization for several shops

= How it works in short =

1. Add the supplier XML link and a SKU prefix on **Синхронізація каталогу → Оновлення XML**.
2. Run the first import on **Імпорт XML**.
3. Choose how often stock and prices update.
4. (Pro) Open **Маркетплейси**, pick the Prom.ua preset, map your categories, and give the marketplace the feed link.

**Requirements:** WordPress 5.8+, WooCommerce 3.0+, PHP 7.4+ with the XML, SimpleXML and cURL extensions.

**Video setup guide:** [YouTube tutorial](https://www.youtube.com/watch?v=tdrMy7cAWEk)

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/factorial2000-catalog-sync` directory, or install the plugin through the WordPress plugins screen.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Make sure WooCommerce is installed and active.
4. Open **Синхронізація каталогу → Оновлення XML** in the admin menu.
5. Add your supplier XML URL, SKU prefix (e.g. `SUP_`), and choose the update interval.
6. Go to **Імпорт XML** for the initial product import from your XML file.
7. Optionally configure Telegram notifications on the **Оновлення XML** page.
8. Refer to the **Документація** tab for full usage details.

To use Pro features (marketplace feeds, several suppliers, XML editor, image processing), install the Pro build from your Freemius account; the plugin shows the link when you start a trial or buy a license.

== Frequently Asked Questions ==

= Як імпортувати товари з Prom.ua в WooCommerce безкоштовно? =

Встановіть плагін, відкрийте «Синхронізація каталогу → Імпорт XML», вставте посилання на XML/YML-вигрузку Prom.ua або постачальника і вкажіть SKU-префікс. Плагін створить прості та варіативні товари з фото, атрибутами й категоріями. Імпорт безкоштовний.

= Як автоматично оновлювати ціни та залишки з XML постачальника? =

На сторінці «Оновлення XML» додайте посилання на фід і оберіть інтервал. У безкоштовній версії оновлення йде щодня, у Pro — від кожних 5 хвилин. Можна задати націнку, маржу або фіксовану суму та отримувати звіти в Telegram.

= Як вивантажити товари з WooCommerce на Prom.ua? =

У Pro відкрийте «Синхронізація каталогу → Маркетплейси», виберіть пресет Prom.ua, зіставте категорії сайту з категоріями Prom і вставте посилання на фід у кабінеті Prom («Імпорт за посиланням»). Фід перезбирається за розкладом або після кожного оновлення наявності, тож Prom отримує актуальні ціни й залишки.

= Як вивантажити товари з WooCommerce на ROZETKA? =

У Pro відкрийте «Синхронізація каталогу → Маркетплейси» і виберіть ROZETKA. Плагін створить YML-прайс за правилами ROZETKA: кожен товар і кожен різновид окремою пропозицією з унікальною назвою, залишком, ціною, фото та характеристиками. Номери категорій (`rz_id`) можна задати правилами. Готове постійне посилання на прайс передайте ROZETKA; файл оновлюється за розкладом або після кожної синхронізації залишків.

= Як створити фід Google Merchant Center для WooCommerce? =

У Pro виберіть Google Merchant Center на сторінці «Маркетплейси», задайте правила «категорія магазину → категорія Google» і додайте посилання на фід у Merchant Center. Плагін показує назву кожної категорії Google за її номером і позначає номери, яких немає в таксономії. Різновиди одного товару об'єднуються через `g:item_group_id`.

= Як врахувати комісію Prom (ProSale) у ціні товару? =

У Pro додайте API-ключ Prom.ua: плагін прочитає категорію ProSale кожного товару і зможе додати до ціни комісію цієї категорії або вашу націнку. Змінюються лише ціни у фіді Prom, ціни на сайті лишаються як були.

= Чи підходить плагін для дропшипінгу? =

Так. Ви імпортуєте товари з фіду постачальника, задаєте націнку, а плагін за розкладом оновлює ціни й наявність і знімає з продажу те, чого в постачальника вже немає. У Pro ці самі товари можна автоматично вивантажувати на Prom.ua.

= Скільки коштує Pro? =

На грудень 2026 року: $7.99 на місяць, $71.88 на рік або $219.99 одноразово (назавжди). Оплата через Freemius карткою або PayPal. Перед покупкою можна безкоштовно спробувати Pro 14 днів без картки. Безкоштовна версія з WordPress.org працює без обмеження в часі.

= How is it different from WP All Import and other general-purpose importers? =

It is built for one job: YML/Prom.ua feeds in WooCommerce. General-purpose importers such as WP All Import read almost any CSV or XML file through a field mapper that you set up yourself. This plugin has no custom field mapper: it reads the standard YML tags used by Prom.ua and most Ukrainian suppliers, so there is nothing to map. Scheduled stock and price sync and price adjustment are free, and the Pro build adds ready feeds for Prom.ua, ROZETKA and Google Merchant Center.

= How do I sync supplier stock and prices with WooCommerce? =

Add the supplier's XML/YML link and a SKU prefix on the **Оновлення XML** page and choose an update interval. The plugin reads the feed on schedule and updates stock status and prices of the products that carry that prefix. The Free plan updates one supplier once a day; Pro supports several suppliers and intervals from every 5 minutes.

= How do I import products from a Prom.ua or YML feed into WooCommerce? =

Open **Імпорт XML**, paste the feed link (or choose a file), analyze it, and run the import. Simple products and variable products (offers grouped by `group_id`) are supported, with images, attributes and categories.

= Can I export my WooCommerce products to Prom.ua? =

Yes, in Pro. Open **Синхронізація каталогу → Маркетплейси**, set up the Prom.ua feed and give Prom the feed URL shown on the page (Prom → import from a link). The feed contains published products with a price, a picture and a category; out-of-stock products are listed with `available="false"`. It is built in the background and can be refreshed on a schedule and/or after every stock sync. The feed URL contains a secret token; anyone who knows it can read your product data, the same as Prom does.

= How do I create a ROZETKA or Google Merchant Center feed from WooCommerce? =

In Pro, open **Синхронізація каталогу → Маркетплейси**, choose ROZETKA or Google Merchant Center, set the category rules and give the marketplace the permanent feed link. ROZETKA gets a YML price list where every variation is its own offer. Google gets an RSS 2.0 feed with variations grouped by `g:item_group_id`, and the plugin checks your category numbers against Google's taxonomy. Both feeds can be rebuilt on a schedule or after every stock sync.

= Can I add the Prom.ua commission to my prices? =

Yes, in Pro. With a Prom.ua API key the plugin reads the ProSale category of each product and can add that category's commission, or your own margin, markup or amount, to the prices in the Prom feed. Prices on your site do not change.

= Which marketplaces are supported? =

Prom.ua, ROZETKA and Google Merchant Center (Pro). Hotline is planned.

= What is free and what is paid? =

The plugin on WordPress.org is fully working and has no locked features: import, one-supplier scheduled sync, price adjustment, currency conversion, Telegram reports. Pro is a separate build with the marketplace feeds, several suppliers, quantity updates, the XML editor, the fields updater and image processing. See "What you get for free" and "What Pro adds" above.

= Is there a free Pro trial? =

Yes: 14 days, no credit card. The trial needs the site to be connected to Freemius (the «Так, увімкнути» opt-in screen; if you skipped it, use «Opt in» on the Plugins page). Freemius shows the «Почати безкоштовний тріал» notice 24 hours after you connect, so new users are not shown an offer before they have tried the plugin. You do not have to wait: open the plugin menu → «Оновити до Pro» and press «Start my free trial». Install the Pro build from your Freemius account when the trial starts. After it ends, the Free plugin keeps working with its normal limits.

= Does this plugin require WooCommerce? =

Yes. It is built for WooCommerce product import and synchronization.

= Which XML format is supported? =

YML as used by Prom.ua and many Ukrainian suppliers, including simple `<offer>` and variable products with `group_id`. See the built-in documentation for the field reference.

= What happens to products missing from the supplier feed? =

If a SKU prefix is configured, products with that prefix that are no longer in the feed are handled: simple products go to Draft, variations are set out of stock. Products you drafted yourself are not touched. If the feed is broken or empty, the plugin does not trust it and sets that supplier's products out of stock until a valid feed returns. Without a SKU prefix nothing is changed. Make sure your feed always contains the full catalog.

= Does it work on shared hosting and with big catalogs? =

Yes. Feeds are read with a streaming XML parser, so a large file does not have to fit in memory. The stock and price sync works in batches of 100 products and stops before the PHP time limit; the import runs in small portions, so one request never has to process the whole catalog. In Pro, a marketplace feed build that was interrupted goes on from the last saved place. Scheduled runs use WP-Cron. For large catalogs, or if your site has little traffic, add a real server cron that calls `wp-cron.php` (the built-in documentation has a ready line) and use the background mode.

= Why is the first import with pictures slow? =

WordPress has to download every picture from the supplier and create its thumbnail sizes, so the first import of a catalog with many photos takes time on any hosting. It runs in portions and can be repeated: products that already exist are skipped, so you can continue where it stopped. Later stock and price syncs do not download pictures.

= Do I have to map the feed fields myself? =

No, and there is no custom field mapper: the plugin reads the standard YML tags used by Prom.ua and most Ukrainian suppliers (see the field reference in the built-in documentation). If a supplier uses another structure, ask for their Prom.ua/YML export.

= What happens if I rename or move categories in WooCommerce? =

Stock and price sync never changes names, descriptions, pictures or categories of existing products. When you import new products, categories are matched by name and parent, so a category you renamed may be created again under the feed's original name. Rename it in the feed or reassign the products after the import. In Pro, the fields updater can refresh categories of imported products.

= In which language are the plugin screens and documentation? =

Ukrainian.

= Where can I report bugs or request features? =

Please use the support tab on WordPress.org.

== External services ==

This plugin connects to external services. All of them are optional and are used only when you configure them or opt in.

**Supplier XML feeds (e.g. Prom.ua)**

When you enter an XML feed URL in the settings, the plugin downloads that file during the initial import and during scheduled stock/price updates. Only a request to the URL you provide is made and no personal data is sent. The feed is provided by your supplier (for example Prom.ua); please refer to that provider's own terms and privacy policy.

**Prom.ua API (Pro only)**

If you enter a Prom.ua API key in the Pro build, the plugin requests your own product list from the Prom.ua API (https://my.prom.ua/api/v1) to read ProSale categories and Prom product ids. Your API key is sent with each request. Nothing is requested without a key. The plugin from WordPress.org does not contain this code. The service is provided by Prom.ua; see the terms and privacy policy on https://prom.ua.

**Telegram Bot API**

If you enter a Telegram bot token and one or more chat IDs in the settings, the plugin sends notification messages to the Telegram Bot API (https://api.telegram.org) after an import or a stock/price update completes. The data sent includes your bot token, the target chat ID(s) and the text of the sync report (for example counts of updated or missing products). Requests are made only when Telegram notifications are configured and an update runs.

This service is provided by Telegram. Terms of Service: https://telegram.org/tos. Privacy Policy: https://telegram.org/privacy.

**Freemius (licensing, trial and optional usage data)**

The plugin includes the Freemius SDK, which provides the Pro trial, license activation and the account area. Nothing is sent until you opt in or start a trial or purchase from the plugin screens. After you opt in, the SDK sends the data Freemius describes: your site URL, WordPress/PHP and plugin versions, and the admin name and email address, so that your account, trial and license can be managed. You can skip the opt-in and keep using the Free features.

This service is provided by Freemius. Terms of Service: https://freemius.com/terms/. Privacy Policy: https://freemius.com/privacy/.

== Screenshots ==

1. Stock update settings: supplier XML URLs, SKU prefix, price adjustment, cron interval and Telegram notifications.
2. XML import page with simple and variable product modes and image handling options.
3. Marketplaces (Pro): the Prom.ua, ROZETKA and Google Merchant Center feeds at a permanent link, rebuilt on a schedule or after every stock sync.
4. Built-in documentation with sticky sidebar navigation.

== Upgrade Notice ==

= 0.7.12 =
Import matches sizes and feed attributes to the ones your shop already has. Pro: marketplace feeds no longer stop half way on big catalogs, plus Prom.ua API, prices by ProSale category and Google category checks. Pro users: update the Pro build from your Freemius account.

= 0.7.11 =
Page cache purge after a sync (LiteSpeed Cache, WP Rocket) and the manual run result shows again. Pro adds the ROZETKA feed and product filter rules for every marketplace feed. Pro users: update the Pro build from your Freemius account.

= 0.7.10 =
Fixes the scheduled stock sync of 0.7.9: WP-Cron runs stopped with «Call to undefined function wp_tempnam()». Update right away. Pro users: update the Pro build from your Freemius account.

= 0.7.9 =
Prom fake discounts now match the percentage you set and start from the current site price; a fixed price subtraction gets an editable «не більше N % ціни» limit; safer stock sync. Pro users: update the Pro build from your Freemius account.

= 0.7.7 =
Clearer Pro trial and download prompts, plus new Pro stock-sync and Prom feed options. Pro users: update the Pro build from your Freemius account.

= 0.7.6 =
The Prom feed can add a fake discount: the current price stays, and `<oldprice>` is raised by the percentage you set. Works only with «Не передавати знижки — лише основну ціну». Pro users: update the Pro build from your Freemius account.

= 0.7.5 =
The Prom feed can mark in-stock products as «Готово до відправки» (`in_stock="true"`). Pro users: update the Pro build from your Freemius account.

= 0.7.4 =
Fixes a fatal error in 0.7.3 that stopped the stock sync when a variation's price changed. Update right away.

= 0.7.3 =
Sales the supplier ended are now removed on the next stock sync, big feeds no longer stop at the 256 MB memory cap, and an interrupted run continues where it stopped.

= 0.7.2 =
The Prom feed now carries search keywords (`keywords` / `keywords_ua`). Pro users: update the Pro build from your Freemius account.

= 0.7.1 =
Large Prom feeds (over 180 MB) are now split into several links automatically, and admin script caching is fixed. Pro users: update the Pro build from your Freemius account.

= 0.7.0 =
Pro features moved to a separate Pro build. If you use a Pro license, stock quantity updates or the marketplace feed, install the Pro version from your Freemius account before updating. Price adjustment now works in the Free version too.

== Changelog ==

= 0.7.12 =
Free:

* Import: Russian parameter names («Размер», «Цвет») use the shop's existing attributes («Розмір», «Колір») instead of creating a second set.
* Import: values such as `SoftShell|Поліестер` become separate attribute values; a variable product's name no longer ends with a stray comma.
* Fixed: import could take a similar size for the same one (XL+ as XL).
* With Factorial2000 Translator, imported Ukrainian and Russian texts are saved under their own languages.

Pro:

* Fixed: a marketplace feed build that ran out of memory or was stopped by the server stayed unfinished until the next schedule. It now goes on from the last saved place without duplicate or lost products, stops before the memory limit, and builds one feed per WP-Cron request. The page shows when the last build succeeded and warns about a stuck build or an old file.
* New: Prom.ua API — the ProSale category of every product, prices by ProSale category («Динамічні ціни»), Prom product ids for the «Купити на Prom» button.
* New: Prom characteristics per product, over the category mapping.
* New: «Прибрати з описів» and «Пріоритетні бренди» for the Prom, ROZETKA and Google feeds.
* New: the Google feed settings show the name of every Google category you typed; a number that does not exist is marked and not sent.
* Fixed: updating only the quantity («Оновити окремі поля») left the old stock status.
* Fixed: product filter rules — several names through a comma, sizes such as 46,5, categories with a comma in the name.
* Fixed: an offer that left the supplier feed could come back on sale with its old quantity; the managed quantity is now set to 0 (while quantities are synced).
* Changed: the Prom feed never gives a variation a size or colour it does not have. «Any size» variations are left out and listed in the report, and the main offer stays on the variation Prom first got.
* Changed: links are removed from Prom descriptions (the text stays), as Prom requires.
* New: WP-CLI commands to export, fill and restore Prom characteristics (`wp f2000cs prom chars-export`, `chars-import`, `chars-restore`).
* New in the Google Merchant feed: product characteristics (`g:product_detail`), dates of a scheduled sale, more variation pictures from the product gallery when variations differ by size only, and removing site-only text from descriptions. On by default for new feeds only (description clean-up is off until you fill it in); a feed with saved settings stays as it was until you change them.
* New: the Google feed can detect the gender from the product name and category — «Визначати автоматично» in the «Стать» setting. A gender you have chosen stays.
* Changed: the Google feed sends one brand per product instead of a list, drops placeholders such as «Без бренду», and also reads the brand from the attributes «Торгова марка», «Производитель» and «Brand». This applies to existing feeds too.
* Fixed: the Google feed took attributes such as «Вид взуття» or «Матеріал взуття» for the size («Кросівки» instead of 42).

= 0.7.11 =
Free:

* Page cache: after a sync, LiteSpeed Cache and WP Rocket purge only the pages of products that changed (the whole site when too many changed); the shop and front page cache lifetime is shortened only when yours is longer.
* Fixed: after «Запустити оновлення» the page showed no result — neither success, nor errors, nor the daily limit message.
* The «Налаштування вигрузки» menu item opens a page that says what Pro adds, instead of being greyed out.
* The support widget starts collapsed and no longer covers the «Запуск оновлення» panel.
* Admin styles: other admin screens load only a small stylesheet instead of the full plugin CSS.

Pro:

* New: ROZETKA feed on the Marketplaces page — a YML price list by ROZETKA rules: UAH with rate 1 (another currency needs its rate), one offer per product and variation with a unique name (optional «Артикул у назві»), one brand per offer, description cleaned to the tags ROZETKA allows, https pictures in supported formats, EAN, weight and dimensions as parameters.
* New: «Відбір товарів у вигрузку» on every marketplace tab — rules «Не вивантажувати» / «Вивантажувати лише» by brand, category, SKU, name, attribute, tag, price, stock or ID.
* New: per-product «Заголовок для Prom» (UA/RU) replaces the product name in the Prom feed.
* Fixed: the missing-offers import created a second product when one with the same SKU was pending review or scheduled, and it downloaded the feed a second time.
* Fixed: on the free (wp.org) build the `f2000cs_is_pro` filter could lift Free plan limits.

= 0.7.10 =
Free:

* Fixed: in 0.7.9 the scheduled (WP-Cron) stock sync stopped with «Call to undefined function wp_tempnam()», so stock and prices were not updated on schedule. The «Run update» button was not affected.
* A feed download shorter than its Content-Length (a cut transfer) counts as an unreachable feed — stock is kept and you get an alert — instead of a broken feed that sets every product of the supplier out of stock.
* The run lock of a feed is owned by the run that took it: of two runs started at the same moment only one goes on, and a run that outlived the 2 h lock no longer removes a newer run's lock.

Pro:

* Fixed: the missing-offers import hit the same «wp_tempnam()» error when run from WP-Cron.
* Prom feed: identical variations are left out also when the parent itself is not published (they still share one group on Prom, which rejects such groups).

= 0.7.9 =
Free:

* New «Віднімати не більше N % ціни» field in «Коригування ціни» (shown for «Фіксована сума» + «Відняти»; default 5 %, 100 % = always subtract). When the amount is bigger than that share of the price, the supplier price stays as it is, so a flat «−3» no longer turns a 4 UAH item into 1 UAH.
* The limit is decided once, on the selling price, and the same amount comes off the old price too, so a supplier's sale is never ended by the limit.
* Stock sync reads `<quantity_in_stock>` / `<quantityInStock>` and writes quantities straight to the product meta and lookup table, without a full product save on every run.
* An offer that matches a variable parent recounts the parent's stock status from its variations.
* The feed is downloaded in full to a temporary file before parsing; a cut download or an HTTP error counts as an unreachable feed (grace period), not a broken one.
* A feed that suddenly has less than half of the previous offers leaves missing products alone for one run.
* Two syncs of the same feed no longer run at the same time (run lock, 2 h).
* Lookup min/max price follows `_price`, like WooCommerce.

Pro:

* Prom fake discount shows exactly the percentage you set: `<oldprice>` = price / (1 − %), e.g. 1000 at 20 % → 1250 (−20 %). Before, 20 % showed as −16.7 %.
* With a fake discount, `<price>` is the current site price, an active sale included.
* Prom feed: of identical variations only the duplicate is left out (the one in stock is kept), instead of the whole group.
* «Купити на Prom» button (shortcode, Prom product ID meta box, settings) and per-product Prom keywords meta box — shipped in 0.7.8.

= 0.7.8 =
New:

* Per-supplier option «Не завантажувати знижки постачальника (oldprice як звичайна ціна)»: the stock sync writes `<oldprice>` as the regular price and creates no sale, and the price adjustment is calculated from the old price. It also covers products added by the missing-offers import. A sale the shop owner scheduled with an end date ahead is never touched. Off by default.

= 0.7.7 =
Free:

* With an active trial or license on the free build, the trial countdown, the admin notice and the Freemius Account page explain that Pro features need the Pro build and link to the download. The prompt disappears once the Pro build is installed.
* Freemius Account page: readable status badges and aligned plan buttons.
* Trial pricing buttons read «Перейти на Pro» instead of «Залишитись».

Pro:

* New stock sync option per supplier «Додавати нові товари й варіації з вигрузки»: in-stock feed offers missing on the site are created as new variations or products (private, for review), up to 50 groups per run.
* Prom feed: official Prom values per category with an editor on attribute term screens, and a recommended Prom characteristics modal.
* Prom feed: variation names no longer repeat the size, combined brands resolve to one vendor, and variation parameter sets stay aligned so Prom accepts them.
* Fixed: stray carriage returns in Prom values could reach the feed.

= 0.7.6 =
New:

* (Pro) Prom feed option «Фейкова знижка для Prom, %»: when «Не передавати знижки — лише основну ціну» is on, the current price becomes `<price>` and `<oldprice>` is raised by the given percentage, so Prom shows a discount. The option appears only with regular-price-only mode, is off at 0%, and is skipped for out-of-stock items.
* (Pro) Fake discount spread: a comma-separated list such as `30, 40, 50` or `-30%, -40%, -50%` picks a stable percentage per product, so the discounts look varied without changing on every rebuild. A variable product's group uses one percentage for all its variations. A filled spread replaces the fixed percentage.

= 0.7.5 =
New:

* (Pro) Prom feed option «Готово до відправки»: offers that are really in stock get `in_stock="true"`, which Prom shows as «Готово до відправки» and ranks higher in the catalog. Out-of-stock and backorder items are never marked ready. The option is off by default and lives on the Marketplaces page.

= 0.7.4 =
Fixed:

* 0.7.3 stopped the stock sync with «Class F2000CS\WC_Product_Variable not found» as soon as a variation's price changed; the parent price resync now calls the WooCommerce class.

= 0.7.3 =
New:

* (Pro) Google Merchant Center feed on the Marketplaces page (RSS 2.0 with `g:`): one item per product or variation linked by `g:item_group_id`, colour, size, gender and age group for apparel, Google categories by rules, GTIN only when the checksum is valid, otherwise MPN or `identifier_exists=no`.
* (Pro) The Prom feed carries the product `<url>`, can send only the regular price (no `<oldprice>`), and the MPN can be the SKU or «supplier code, then SKU».
* A stock run cut short by the time limit saves its position; the next run continues from there instead of starting over, so the tail of a big feed is updated too.

Fixed:

* A sale ends when the supplier drops `<oldprice>`, in the stock sync and in the fields update: the sale price and its dates are removed, the price becomes the regular one, the «on sale» flag in the product lookup table is cleared and variable parents get their price range and sale badge recalculated. Only a sale the shop owner scheduled with an end date ahead is kept.
* `memory_limit = -1` (WP-CLI) is no longer read as 0 and capped to 256M; the stock sync raises the limit to 1024M (filter `f2000cs_memory_limit_mb`). A ~10k-offer feed needs about 340 MB and used to stop part way through.
* Stock status writes to `wc_product_meta_lookup` are a single upsert: no more thousands of «Duplicate entry» database errors per run.

= 0.7.2 =
New:

* (Pro) The Prom feed now includes search keywords for every offer: `<keywords>` (Russian) and `<keywords_ua>` (Ukrainian). They come from the Prom keywords field of the Factorial2000 Translator plugin, and from the product tags when that field is empty. Duplicates are removed and the list is cut to Prom's 255 characters on a whole keyword; a variation uses its parent product's keywords.

= 0.7.1 =
New:

* (Pro) A Prom feed above 180 MB is split into several files of about equal size. The first keeps the existing link, the next ones get a «-2», «-3» suffix, and the Marketplaces page lists every link, to be added to Prom as separate import sources. The variations of one group always stay in one file, and files a smaller build no longer needs are removed. The limits can be changed with the `f2000cs_marketplace_max_file_bytes` and `f2000cs_marketplace_part_bytes` filters.

Fixed:

* Admin scripts and styles are versioned by the file's modification time, so browser, CDN and page caches no longer serve a stale copy after an update; the Prom category and brand pickers also wait for the Select2 library if a script optimizer loads it late (they stayed plain lists on such sites).

Improved:

* The built-in documentation describes the category and brand pickers and the split feed.
* A clearer plugin description, Free vs Pro overview and FAQ in this readme, and a disclosure of the Freemius service.

= 0.7.0 =
**Important:** Pro features are now shipped only in the Pro version of the plugin. If you have a Pro license or an active trial and update from WordPress.org, you get the Free version and the Pro features stop working until you install the Pro version from your Freemius account. The plugin shows a notice with the link.

New:

* Price adjustment per supplier (markup / margin / fixed amount) is now free.
* (Pro) Prom categories are picked by name: the Prom category list is built in, so the store-to-Prom table, the default category and the new «Prom.ua» box in the product editor search it and fill in the id. A category chosen on the product wins over the category rules (Prom ranks the offer's portal_category_id first); variations use their product's.
* Import option «Імпортувати тільки товари в наявності» (import in-stock products only): out-of-stock offers are skipped, a variable product gets only its in-stock variations, and a group with nothing in stock is skipped.
* (Pro) «Marketplaces» page: publish your WooCommerce products to Prom.ua as a feed at a permanent private link. Simple and variable products, brands and Prom categories are supported, and large catalogs work too. The feed is refreshed on a schedule or from the command line: `wp f2000cs marketplace build prom`.
* (Pro) Option «Після оновлення наявності» (after stock update): after every stock and price sync the Prom feed is rebuilt in the background and published at the same link, so Prom always gets current prices and stock.
* Products that the stock sync set to Draft because they disappeared from the supplier feed are published again when they return to the feed. Products you drafted yourself are never touched, and drafted products are no longer reported on every run.
* A notice with a link to the Freemius account when a Pro license or trial is active but the Free version is installed.

Improved:

* (Pro) Marketplaces settings are mostly one-click presets. Brand names and store-to-Prom category mapping use searchable tables instead of text fields.
* Ukrainian translation of the Freemius screens (about 440 more strings).
* The Import page no longer remembers the last XML URL: the URL field starts empty (the SKU prefix is still remembered).
* (Pro) Prom categories are chosen in a searchable Select2 field (type a name or the start of an id) with a link to Prom's official category list with ids. The brand table lists the shop's brands: fill «Brand in Prom» only where the name differs.
* (Pro) The Prom feed page shows why products were left out (no price, picture, category …) with example SKUs.
* (Pro) The Prom feed follows Prom's import rules: the article (vendorCode) is cut to 25 allowed characters, the product code is sent as <gtin> (Prom reads <barcode> as an article), a name without letters is skipped, and the page warns about an unsupported currency and a file over 180 MB. It also explains that Prom takes prices and stock every 4 hours.
* (Pro) Product descriptions sent to Prom lose shortcodes and block editor comments; line breaks of classic descriptions are kept as paragraphs. Picture URLs with Cyrillic file names are encoded.
* (Pro) «Unpublished products» now also exports draft variations and no longer exports private products.
* A broken supplier feed no longer leaves stale stock on the site: if the XML is torn (fatal parse error) or has no offers, every product and variation with that supplier's SKU prefix is set out of stock until a valid feed returns, and the Telegram message says why the feed failed. Without a SKU prefix nothing is touched, so the whole shop can never be hit.
* Long import and sync runs no longer flush the whole object cache — only the transients cache group is cleared — so the import session cache and other caches survive a run. Plugin temp files older than two hours are removed by a daily cron event and by an hourly admin sweep.
* With the Factorial2000 Translator active and both Russian and Ukrainian enabled, the Prom feed sends the Russian text in <name>/<description> and the Ukrainian one in <name_ua>/<description_ua> (a missing Russian translation falls back to the site language); language tags never leak into the feed.

Fixed:

* After switching from Free to Pro the scheduled stock sync stopped until the next manual run. The schedule is now restored on activation and follows the real interval when a trial starts or ends.
* A marketplace feed is no longer left frozen when Pro is not active: the published file is withdrawn once it is more than 3 days old. Deactivation stops marketplace schedules; uninstall removes marketplace settings, feed files and temporary import data.
* `wp f2000cs marketplace build` now requires an active Pro license or trial.
* Price adjustment (markup / margin / fixed amount) is now available in the Free version, so a saved rule keeps working when Pro is not installed. With a license or trial but without the Pro version installed, stock statuses of products with managed quantity are left alone when quantity updates were saved before; install the Pro version to resume them.
* Switching between Free and Pro no longer starts a full stock sync right away, and saving the settings on the Free version no longer overwrites the saved update interval.
* The «Pro version missing» notice is shown on every admin screen and also when Pro settings are saved without a license.
* (Pro) A Prom feed that suddenly has less than half the products of the last published one is held back (a broken supplier feed can no longer empty the catalog on Prom); a button publishes it when the shrink is expected.
* (Pro) If the built Prom feed cannot replace the published file, the job now reports an error instead of «done», and the previous feed stays at the same link.
* (Pro) A stock sync during a long feed build no longer restarts it; one more build runs when it finishes. Products drafted during a build are no longer skipped, and two builds can no longer run at once.
* (Pro) Prom category rules match the start of the category path: «Одяг» no longer catches «Дитячий одяг».
* (Pro) A variation without a size is no longer given a guessed size unless only one size is left for it.
* Products that 0.6.x set to Draft are not published again automatically: only products drafted by 0.7.0 or later are.
* A trial started on the Free version no longer shows a «full Pro access» countdown; it explains that the Pro version has to be installed.
* Activating Free and Pro versions together no longer mixes up which copy is premium.
* A URL import could leave hundreds of leftover files in the system temp folder: the feed cache lived in a transient that the plugin's own cache cleanup dropped mid-import, so every batch request downloaded the feed into a new temp file. The cached download now uses a deterministic per-session file and is reused while it exists; uninstall removes these files too.

Security:

* Attribute names and server messages from a supplier feed are shown as plain text on the import analysis screen.

For developers:

* A free-vs-Pro build simulation now runs in CI so that Pro code can never leak into the Free build.
* Import session keys are lowercase, consistent with how they are read.

Older versions (0.6.14 and earlier): see `changelog.txt` in the plugin folder.
