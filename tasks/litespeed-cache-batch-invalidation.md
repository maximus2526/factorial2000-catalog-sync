# LiteSpeed Cache: точкова інвалідація під час синку каталогу

> Джерело: сесія Antigravity **«LiteSpeed Cache Cleaning Guide»** (`aee92adf-bb4c-4928-be2d-d1d7d49c277c`, 2026-11-27/28).
> Гілка: `fix/update-caching` від `main` (версія `0.7.10`).
> Посилання на рядки перевірені по `main` станом на 2026-11-28.
> **Дослідження реального коду LiteSpeed/WP/WooCommerce і коригування плану: `tasks/litespeed-cache-research.md`**.
> **Фактично реалізовано простіший варіант:** точковий `Po.<id>` + LiteSpeed TTL 5 хв для категорій/магазину і 15 хв для головної; per-term `WC_T.`/`T.` не використовуються.

Ти працюєш у репозиторії WordPress/WooCommerce-плагіна **Factorial2000 Catalog Sync for Prom.ua**:
`E:\Projects\wordpress-plugins\prom-xml-importer` (версія `0.7.10`, 672 PHPUnit-тести / 16 241 асерт).

Код піде **одразу на живий прод із 6 000+ товарами (багато варіативних товарів), темою WoodMart та LiteSpeed Web Server + LiteSpeed Cache (`lscache_wp`)**, де за розкладом постійно оновлюються залишки та ціни постачальників. Пиши максимально чистий, зрозумілий людині, продуктовий код без милиць і з повним тестовим покриттям (TDD).

---

## 0. Обов'язковий старт і конвенції проекту

1. **Спочатку повністю прочитай `SKILL.md` у корені репозиторію** — там усі правила архітектури, Free/Pro поділу та конвенцій.
2. **Ключові правила, порушення яких зламає CI / реліз:**
   - Сумісність: **PHP 7.4+** (перевіряється `PHPCompatibilityWP` у `composer phpcs`) та **WP 5.8+**.
   - Кожен новий PHP-файл починається з `defined( 'ABSPATH' ) || exit;`.
   - Усі класи — у `namespace F2000CS;`, усі глобальні функції / хуки / опції — з префіксом `f2000cs_`.
   - **Дві збірки (Free для wp.org та Pro для Freemius):** список Pro-файлів лежить у `@fs_premium_only` у шапці `factorial2000-catalog-sync.php` і перевіряється скриптом `php bin/simulate-free-build.php` та `PluginMetaTest`. Базовий модуль кешування **МАЄ жити у Free-шарі (`includes/`)**, бо `XML_Stock_Updater` і `Cron_Job` працюють в обох збірках; звернення з Free-шару до Pro — ніколи напряму.
   - Кожен новий файл у `includes/` підключається у **двох** місцях: `factorial2000-catalog-sync.php` ТА `tests/bootstrap.php`.
   - Опції плагіна без потреби автозавантаження створювати з `$autoload = false` і обов'язково прибирати при видаленні плагіна в `includes/uninstall-cleanup.php`.

---

## 1. Корінь проблеми (точний діагноз по поточному коду `0.7.10` + `lscache_wp`)

На живому магазині з 6 000 товарів сайт практично не тримає кеш LiteSpeed і постійно втрачає кеш варіацій/транзієнтів через 6 конкретних причин у коді:

### Проблема 1. `wp_update_post()` під час синку зносить HTML-кеш УСЬОГО сайту через `LiteSpeed\Purge::purge_publish`
- У `includes/class-stock-updater.php`:
  - `maybe_republish_product()` (рядки 1723–1729)
  - `convert_missing_products_to_draft()` (рядки 1773–1779)
  викликають `wp_update_post()`.
- У плагіні `litespeed-cache` (`src/purge.cls.php`) на `transition_post_status` висить `[ $purge_instance, 'purge_publish' ]` (пріоритет 10): якщо старий або новий статус `'publish'`, він викликає `_purge_post( $id )` → `_get_purge_tags_by_post( $id )`.
- За дефолтними налаштуваннями LiteSpeed (`Auto Purge Rules For Publish/Update`), зміна **навіть 1 товару** додає в опцію `litespeed.purge.queue` (бо синк іде у `wp_doing_cron()`) публічні теги:
  - `F` (головна сторінка), `H` (блог),
  - **`PGS` (`Tag::TYPE_PAGES` — УСІ статичні сторінки `is_page()` на сайті!)**, 
  - `PT.product` (сторінка `/shop/`),
  - `REST`, `A.<author>`, `D.<YYYYMM>`, а також усі `T.<term_id>` та `WC_T.<cat_id>`.
  Перший же відвідувач сайту після крону відправляє цей `X-LiteSpeed-Purge` серверу і обнуляє кеш головної, усіх сторінок та магазину.

### Проблема 2. `Missing_Offers_Importer`, `Fields_Updater` та `XML_Parser` тригерять повний `LiteSpeed\Purge::purge_all()`
- У кінці `XML_Stock_Updater::update_products_stock_status()` (`includes/class-stock-updater.php:388`) працює `import_missing_offers()` → `includes/pro-features.php:52` → `includes/parsers/class-missing-offers-importer.php`.
- Коли імпортер (або `Fields_Updater` / `XML_Parser`) створює новий терм атрибута чи категорії через `wp_insert_term()`, спрацьовує хук `create_term`.
- У LiteSpeed (`src/core.cls.php:123`, дефолтний `purge-hook_all`) на хуках `create_term`, `edit_terms`, `delete_term` висить `'LiteSpeed\Purge::purge_all'`. Він відправляє `X-LiteSpeed-Purge: public,*` + видаляє скомпільовані CSS/JS/UCSS + скидає Redis/Memcached Object Cache + OPcache! Причому в `Missing_Offers_Importer` нові прості/варіативні товари взагалі створюються зі статусом `'private'` (рядок 79) і навіть не видимі на вітрині!
- Коли `Missing_Offers_Importer::add_variations_to_parent()` створює нову варіацію (`'publish'`) для існуючого товару, `transition_post_status` → `litespeed_api_purge_post` → `LiteSpeed\Thirdparty\WooCommerce::backend_purge()` викликає `litespeed_purge_post` на `$parent_id`, знову зносячи `F`, `H`, `PGS`, `PT.product`, `REST`.
- У `Fields_Updater::update_stock_quantity()` (`includes/parsers/class-fields-updater.php:581-584`) досі стоїть важкий `$product->save()`, який викликає `wp_update_post()` і всі хуки збереження продукту (хоча в `XML_Stock_Updater::update_product_quantity()` на рядку 1326 це вже замінено на прямий `f2000cs_update_stock_quantity()`).

### Проблема 3. Прямі SQL/postmeta-записи цін і статусів не інвалідують змінені картки в LiteSpeed, зате WP Rocket зноситься цілком навіть при 0 змін
- `update_product_stock()`, `update_product_quantity()`, `update_product_price()`, `sync_price_changed_parents()`, `skip_variable_parent()`, `mark_all_out_of_stock()` у `includes/class-stock-updater.php` та `f2000cs_apply_variable_low_instock_rule()` у `includes/pro-features.php:268` пишуть напряму через `update_post_meta` + `$wpdb` + `wc_delete_product_transients( $id )`.
- LiteSpeed не підписаний на `wc_delete_product_transients`, тому точкового пуржу зміненого товару (`Po.<id>`) не відбувається.
- Натомість у `includes/class-stock-updater.php:1250-1252` після кожного постачальника безумовно викликається `\rocket_clean_domain()` — навіть коли змінилось **0 товарів**.

### Проблема 4. Вимивання всіх транзієнтів магазину та групи `'transients'` у Redis/Memcached на кожному кроні (навіть при 0 змін!)
- `Cron_Job::update_stock()` (`includes/class-cron-job.php:107, 128`), `f2000cs_single_update_event` (`includes/functions.php:1524, 1544`) та `XML_Stock_Updater::cleanup_resources()` (`includes/class-stock-updater.php:597, 601`) викликають `f2000cs_cleanup_wc_transients()` / `f2000cs_cleanup_wc_transients( true )`, а цикл батчів (`includes/class-stock-updater.php:1193`) кожні 10 батчів викликає `f2000cs_flush_transients_cache()` (`wp_cache_flush_group( 'transients' )`).
- На каталозі з 6 000 товарів:
  1. Масовий `DELETE FROM wp_options WHERE option_name LIKE '_transient_wc_%'` на кожному кроні знищує закешовані ціни варіацій (`_transient_wc_var_prices_<id>`), `wc_term_counts`, `wc_products_onsale` для всіх 6 000 товарів навіть коли 0 позицій змінилося.
  2. Коли увімкнено зовнішній persistent Object Cache (Redis / Memcached / LiteSpeed Object Cache), WordPress зберігає **всі транзієнти сайту в кеш-групі `'transients'`** — тому `wp_cache_flush_group( 'transients' )` кожні 10 батчів зносить транзієнти всього сайту (теми WoodMart, меню, Rank Math, і навіть власні транзієнти плагіна типу `f2000cs_bg_batch_remaining` та сесій імпорту `f2000cs_import_xml_*`!).
  3. Для звільнення RAM поточного PHP-процесу потрібен **лише `f2000cs_flush_runtime_cache()` (`wp_cache_flush_runtime()`)**, а для реально змінених товарів плагін уже точково викликає `wc_delete_product_transients( $product_id )`!

### Проблема 5. Вічний перезапис уже відсутніх варіацій у `find_missing_products_in_xml()` (та `mark_all_out_of_stock()`)
- У `includes/class-stock-updater.php:1503-1525` вибираються всі відсутні у XML варіації зі статусами `('publish','draft','private')`, і для кожної **безумовно** виконується `f2000cs_update_stock_status( $vid, 'outofstock' )` + `wc_delete_product_transients( $vid )` + `sync_parent_stock_status( $parent_id )` — навіть якщо ця варіація була переведена в `'outofstock'` ще місяць тому! Через це сотні старих відсутніх розмірів на кожному кроні скидають транзієнти своїх живих батьківських товарів.
- Аналогічно в `mark_all_out_of_stock()` (рядки 1572–1585) перезаписуються товари/варіації, які вже мають `_stock_status === 'outofstock'`.

### Проблема 6. Зайвий перезапис батька в `sync_parent_stock_status()` та зайвий пурж категорій на 6 000 товарах
- У `includes/class-stock-updater.php:1046-1049` (та в `Fields_Updater::sync_parent_stock_status()` на рядку 556) статус батьківського товару перезаписується навіть тоді, коли він не змінився (наприклад, у куртки випав 1 розмір XL із 6, але S, M, L є в наявності — отже батьківський товар у каталозі як був `'instock'`, так і лишився `'instock'`).
- На 6 000 товарах це критично для кешу категорій: якщо у варіативному товарі випав 1 розмір при живих інших, або змінилась лише кількість (`20 → 19` шт.), вигляд товару в сітці категорії **не змінився**, тому треба чистити **лише картку товару `Po.<parent_id>`**, НЕ чіпаючи архіви категорій!

---

## 2. Як саме має бути реалізоване рішення

### 2.1. Створити модуль `includes/class-page-cache.php` (`namespace F2000CS; final class Page_Cache`)

Простий, чистий, самодокументований менеджер пакетної інвалідації сторінкового кешу:

1. **Пакетний режим із підтримкою вкладеності (`$depth`):**
   - `Page_Cache::begin_batch( bool $immediate_categories = false ): void`
     - Збільшує `$depth`. На першому рівні (`0 -> 1`) тимчасово знімає шумні хуки LiteSpeed (`suspend_litespeed_hooks()`).
     - Якщо вкладений виклик передав `$immediate_categories = true`, підіймає прапорець `$immediate_categories = true` для поточного зовнішнього батчу.
   - `Page_Cache::end_batch(): void`
     - Якщо `$depth <= 0` — безпечний `return`.
     - Зменшує `$depth`. Коли `$depth === 0`: у `try ... finally` завжди відновлює зняті хуки LiteSpeed (`restore_litespeed_hooks()`), формує та відправляє один зведений пурж для зібраних ID і очищає внутрішні буфери.
   - `Page_Cache::reset(): void`
     - Скидає статичний стан класу (викликати у `F2000CS_Test_State::reset()` в `tests/includes/wp-stubs.php`, щоб тести ніколи не протікали станом один в одного).

2. **Приглушення та відновлення шумних хуків LiteSpeed під час батчу:**
   - Цільові хуки:
     - `'transition_post_status'`, `'edit_post'`, `'delete_post'`, `'wp_trash_post'`
     - `'create_term'`, `'edit_terms'`, `'delete_term'`, `'delete_term_relationships'`
     - `'woocommerce_product_set_stock'`, `'woocommerce_variation_set_stock'`
     - `'woocommerce_product_set_stock_status'`, `'woocommerce_variation_set_stock_status'`
   - Знаходити на цих хуках **лише** колбеки класів LiteSpeed:
     - масив `[ $target, $method ]`, де клас `$target` (об'єкта чи рядка) починається з `'LiteSpeed\\'` або `'LiteSpeed_Cache'`;
     - рядок типу `'LiteSpeed\\Purge::purge_all'` або `'\\LiteSpeed\\Purge::purge_all'`.
   - Працювати коректно і в реальному WordPress (читаючи `$GLOBALS['wp_filter'][ $hook ]->callbacks`), і в офлайн-стабах тестів (`F2000CS_Test_State::$hooks[ $hook ]`).
   - Знімати через `remove_filter( $hook, $callback, $priority )` і зберігати точний кортеж `[ $hook, $callback, $priority, $accepted_args ]`, щоб у `restore_litespeed_hooks()` повернути кожен через `add_filter( $hook, $callback, $priority, $accepted_args )` один в один. Сторонні плагіни (WooCommerce, Rank Math, перекладач тощо) не чіпати!

3. **Два семантичні методи реєстрації змін товарів:**
   - `Page_Cache::touch_product( int $product_id ): void`
     - Використовується, коли змінилась **лише внутрішня сторінка самого товару** (кількість у шт.; зміна статусу/ціни окремої варіації, яка НЕ змінила вітринний статус/діапазон цін батьківського товару; додавання варіації до вже `instock` опублікованого батька; опис/короткий опис/атрибути у `Fields_Updater`).
   - `Page_Cache::touch_catalog_product( int $product_id, array $extra_term_ids = array() ): void`
     - Використовується, коли змінився **вітринний стан товару у списках/категоріях**: зміна `_stock_status` простого або батьківського варіативного товару (`instock ↔ outofstock`), зміна вітринної ціни простого або батьківського товару, перехід `publish → draft` або `draft → publish`, створення нового `publish`-товару, зміна назви/зображень/категорій/тегів у `Fields_Updater`. (`$extra_term_ids` дозволяє передати старі ID категорій до їх заміни в `Fields_Updater::update_categories()`).
     - Автоматично включає в себе і `touch_product( $product_id )`.
   - **Нормалізація і фільтрація ID у `touch_*`:**
     - Якщо `$product_id <= 0` — ігнорувати.
     - Якщо `get_post_type( $product_id ) === 'product_variation'` — автоматично резолвити до батьківського ID (`wp_get_post_parent_id( $product_id )` або `get_post_field( 'post_parent', $product_id )`).
     - Не додавати приватні товари (`'private'`), які не були і не стали публічними: якщо є `get_post_status( $id )`, пропускати `'private'` та `'Auto Draft'` (але **дозволяти** `'draft'` тоді, коли товар щойно перевели з `'publish'` у `'draft'` — для цього або викликати `touch_catalog_product` для переходів з `'publish'`, або передавати прапорець / не відсікати, якщо явно передано публічну зміну; продумати це акуратно й однозначно, щоб `'publish' → 'draft'` гарантовано пуржився, а `'private'` — ні!).
     - Якщо `touch_*` викликано поза `begin_batch()` (`$depth === 0`) — виконувати точковий `flush()` одразу для цього одного товару.

4. **Точні правила генерації тегів у `flush()` (перевірено за кодом `lscache_wp` `src/tag.cls.php`, `src/utility.cls.php`, `thirdparty/woocommerce.cls.php`):**
   - Якщо немає жодного зміненого товару (`empty( $product_ids )`) → **нічого не робити взагалі** (0 хуків LiteSpeed, 0 викликів WP Rocket, 0 записів в опції).
   - Для кожного `$id` у `$product_ids`: тег сторінки товару `'Po.' . $id` (`Tag::TYPE_POST . $id` — у LiteSpeed це одразу чистить і основну, і мовні `/ru/` версії цієї картки товару).
   - Для кожного `$id` у `$catalog_product_ids` (плюс передані `$extra_term_ids`):
     - Зібрати ID категорій товару разом із предками: якщо існує `wc_get_product_cat_ids( $id )` — використати її (вона вже повертає предків із кешу), інакше fallback через `wp_get_object_terms( $id, 'product_cat', array( 'fields' => 'ids' ) )` + `get_ancestors( $term_id, 'product_cat', 'taxonomy' )` (з `function_exists` гардами для офлайн-тестів!).
     - **Кулдаун пуржу категорій для магазинів на 6 000+ товарів:**
       ```php
       $cooldown = $immediate_categories ? 0 : (int) apply_filters( 'f2000cs_cache_category_purge_ttl', 30 * MINUTE_IN_SECONDS );
       ```
       Зберігати таймстампи останніх пуржів категорій в одній опції `f2000cs_cat_purged_at` (`autoload = false`, масив `[ (int) $term_id => (int) $timestamp ]`).
       Якщо `$cooldown > 0` і категорія вже пуржилась менше ніж `$cooldown` секунд тому — пропустити її теги (картки товарів `Po.<id>` все одно очистяться миттєво!). Для категорій, що пройшли кулдаун, додати **обидва** теги LiteSpeed: `'WC_T.' . $term_id` та `'T.' . $term_id`, оновити їхній час у `f2000cs_cat_purged_at` (заодно видаляючи з масиву старі записи старше `DAY_IN_SECONDS`, щоб опція ніколи не розросталась).
   - **Захист від переповнення HTTP-заголовка `X-LiteSpeed-Purge` (502 Header Too Large):**
     ```php
     $max_tags = max( 1, (int) apply_filters( 'f2000cs_litespeed_max_tags', 300 ) );
     ```
     - Якщо `count( $tags ) <= $max_tags`: викликати **один раз** `do_action( 'litespeed_purge', array_values( $tags ) );` (`Purge::add` у LiteSpeed приймає масив і записує `DB_QUEUE` за один раз!).
     - Якщо `count( $tags ) > $max_tags` (наприклад, масовий перерахунок курсу валюти для 2 000 товарів за раз): **НЕ викликати `litespeed_purge_all`!** Замість цього відправити компактні групові теги каталогу LiteSpeed:
       `do_action( 'litespeed_purge', array( 'product', 'tax', 'PT.product', 'WC_S' ) );`
       Це інвалідує всі картки товарів (`Utility::page_type() === 'product'`), таксономії (`'tax'`) та `/shop/` (`'PT.product'`, `'WC_S'`), залишаючи головну (`'front'`), статичні сторінки (`'page'`), блог, скомпільовані CSS/JS/UCSS, Redis Object Cache та OPcache на 100% живими!
   - **WP Rocket (замість безумовного `rocket_clean_domain()` у `class-stock-updater.php:1250`):**
     - Викликати всередині `Page_Cache::flush()` тільки коли `! empty( $product_ids )`:
     - Якщо `count( $product_ids ) <= $max_tags && function_exists( 'rocket_clean_post' )` → викликати `\rocket_clean_post( $id )` для кожного `$id` у `$product_ids`.
     - Інакше якщо `function_exists( 'rocket_clean_domain' )` → `\rocket_clean_domain()`.
   - **Власний хук розширення в кінці `flush()`:**
     `do_action( 'f2000cs_purged_changed_products', $product_ids, $catalog_product_ids );`

---

### 2.2. Точкові правки в існуючих файлах

1. **Прибрати вимивання транзієнтів і кеш-групи `'transients'` зі штатного синку:**
   - В `includes/class-cron-job.php` (`Cron_Job::update_stock()`): прибрати виклики `f2000cs_cleanup_wc_transients()` на старті й фініші; обгорнути весь цикл постачальників + `f2000cs_after_stock_update_complete()` у `Page_Cache::begin_batch()` ... `try / finally { Page_Cache::end_batch(); }`.
   - В `includes/functions.php` (`f2000cs_single_update_event`, рядки 1524 та 1544): прибрати `f2000cs_cleanup_wc_transients()` та `f2000cs_cleanup_wc_transients( true )`; обгорнути виконання `$updater->update_products_stock_status()` + `f2000cs_after_stock_update_complete()` у `Page_Cache::begin_batch()` ... `try / finally { Page_Cache::end_batch(); }`.
   - В `admin/page-update.php` (синхронний режим «Одразу», рядки 269–294): обгорнути цикл постачальників + `f2000cs_after_stock_update_complete()` у `Page_Cache::begin_batch()` ... `try / finally { Page_Cache::end_batch(); }`.
   - В `includes/class-stock-updater.php`:
     - У `cleanup_resources()` (рядки 596–602) залишити **тільки** `f2000cs_flush_runtime_cache(); gc_collect_cycles();` (прибрати `f2000cs_flush_transients_cache()` та `f2000cs_cleanup_wc_transients()`).
     - У `process_updates_in_batches()` (рядки 1192–1196) залишити **тільки** `f2000cs_flush_runtime_cache(); gc_collect_cycles();` (прибрати `f2000cs_flush_transients_cache()`).
     - Прибрати безумовний `rocket_clean_domain()` у рядках 1250–1252 (тепер це робить `Page_Cache`).
     - **Важливо:** самі функції `f2000cs_cleanup_wc_transients()` та `f2000cs_flush_transients_cache()` у `includes/functions.php` **НЕ видаляти** (вони є частиною публічного API й покриті прямими тестами в `FunctionsTest`).

2. **Проставити точні виклики `Page_Cache` і прибрати зайві перезаписи в `XML_Stock_Updater` (`includes/class-stock-updater.php`):**
   - Обгорнути тіло `update_products_stock_status()` (після отримання `acquire_run_lock()`) у `Page_Cache::begin_batch()` ... `finally { Page_Cache::end_batch(); }` (завдяки вкладеності `$depth` він працюватиме і самостійно, і всередині `Cron_Job`).
   - `skip_variable_parent( $product )`: якщо статус батька реально виправився (`$current !== $expected`) — додати `Page_Cache::touch_catalog_product( $parent_id )` (лише коли батько не `'private'`).
   - `sync_parent_stock_status( $parent_id )`: спочатку порівнювати поточний `(string) get_post_meta( $parent_id, '_stock_status', true )` із `$this->parent_stock_status_from_children( $parent_id )`. Якщо статус **не змінився** — нічого не писати в БД і повернути `false`. Якщо змінився — оновити статус, почистити транзієнти батька, викликати `Page_Cache::touch_catalog_product( $parent_id )` і повернути `true`.
   - `update_product_stock( $product, $stock_status )`:
     - Якщо це варіація з `$parent_id`: завжди викликати `Page_Cache::touch_product( $parent_id )` (бо набір доступних варіацій на картці змінився), а `sync_parent_stock_status( $parent_id )` сам підніме до `touch_catalog_product( $parent_id )`, якщо змінився загальний статус усього батьківського товару!
     - Якщо це простий товар: `Page_Cache::touch_catalog_product( $product_id )` (коли `'publish' === $product->get_status()`).
   - `update_product_quantity( $product, $quantity )`:
     - Коли кількість змінилась: викликати **тільки** `Page_Cache::touch_product( $target_id )` (де `$target_id` — батько для варіації або сам простий товар, якщо публічний). Категорії не чіпати!
   - `update_product_price( $product, $price, $old_price )` та `sync_price_changed_parents()`:
     - Для простого публічного товару зі зміненою ціною: `Page_Cache::touch_catalog_product( $product_id )`.
     - Для варіації зі зміненою ціною: `Page_Cache::touch_product( $parent_id )` + черга `$this->price_changed_parents[ $parent_id ] = true`.
     - У `sync_price_changed_parents()`: перед `\WC_Product_Variable::sync( $parent_id )` зчитати попередні вітринні ціни батька (`get_post_meta( $parent_id, '_price', false )` та `_sale_price`), після `sync()` порівняти з новими — якщо вітринна ціна батька реально змінилась, викликати `Page_Cache::touch_catalog_product( $parent_id )` (якщо клас `WC_Product_Variable` відсутній в офлайн-тестах — орієнтуватися безпечно).
   - `find_missing_products_in_xml()`:
     - У циклі по `$missing_variation_ids` (рядки 1517–1525): перевіряти `if ( 'outofstock' === (string) get_post_meta( (int) $vid, '_stock_status', true ) ) { continue; }`! (Зверни увагу: якщо в тестах мета `_stock_status` не була задана і повертає `''`, то `'' !== 'outofstock'`, отже вона коректно оновиться на першому прогоні й пропуститься на повторних!).
     - Збирати унікальні `$parent_id` реально змінених варіацій, щоб для кожного унікального батька один раз викликати `Page_Cache::touch_product( $parent_id )` і `$this->sync_parent_stock_status( $parent_id )`. Лічильник переведених варіацій у дебаг-повідомленні має рахувати саме реально переведені варіації.
   - `mark_all_out_of_stock()`:
     - Пропускати рядки, у яких `(string) get_post_meta( (int) $row->id, '_stock_status', true ) === 'outofstock'`, щоб не смикати кеш і БД повторно; для реально змінених публічних товарів/батьків викликати `Page_Cache::touch_catalog_product()` / `touch_product()`. *(Перевір існуючі тести в `StockUpdaterTest` на `mark_all_out_of_stock`, де початковий `_stock_status` може бути `'instock'` або `''` — обидва мають спрацьовувати!).*
   - `maybe_republish_product()` та `convert_missing_products_to_draft()`:
     - Якщо товар переходить `'publish' → 'draft'` (`'publish' === $previous_status`) або `'draft' → 'publish'` (`'publish' === $status`) — викликати `Page_Cache::touch_catalog_product( $product_id )`. Якщо статус був/став `'private'` — публічний кеш не чіпати.

3. **Інтеграція з іншими модулями оновлення/імпорту:**
   - `includes/pro-features.php` (`f2000cs_apply_variable_low_instock_rule()`): обгорнути у `Page_Cache::begin_batch()` ... `finally { Page_Cache::end_batch(); }`; для кожного зміненого `$parent_id` із `$transient_ids` викликати `Page_Cache::touch_catalog_product( $parent_id )`.
   - `includes/parsers/class-missing-offers-importer.php` (`import_missing()`): обгорнути у `Page_Cache::begin_batch()` ... `finally { Page_Cache::end_batch(); }`. Нові `'private'` товари кеш не чіпають; коли у `import_unit()` виконано `'variations' === $plan['mode']` (`add_variations_to_parent( $plan['parent'], ... )`) і створено нові варіації для опублікованого батька — викликати `Page_Cache::touch_product( (int) $plan['parent'] )`.
   - `includes/parsers/class-fields-updater.php`:
     - У `update_fields()` обгорнути цикл у `Page_Cache::begin_batch( true )` ... `finally { Page_Cache::end_batch(); }` (`immediate_categories = true`, бо адмін запускає це вручну).
     - У `update_stock_quantity()` (рядки 581–585) замінити `$product->save()` на `f2000cs_update_stock_quantity( $product_id, $quantity ); wc_delete_product_transients( $product_id );`.
     - У `sync_parent_stock_status()` не робити запис, якщо статус батька не змінився; якщо змінився — `Page_Cache::touch_catalog_product( $parent_id )`.
     - У `update_single_offer()`: якщо змінювались вітринні поля (`name`, `price`, `oldprice`, `status`, `images`, `categories`, `tags`) — `Page_Cache::touch_catalog_product( $target_id, $old_cat_ids )`; якщо `description`, `short_description`, `stock_quantity`, `attributes` — `Page_Cache::touch_product( $target_id )`; якщо тільки службове `vendorCode` — публічний кеш не чіпати.
   - `includes/parsers/class-xml-parser.php` (`import_products()`): обгорнути у `Page_Cache::begin_batch( true )` ... `finally { Page_Cache::end_batch(); }`, щоб створення термів атрибутів/категорій під час ручного імпорту не викликало `LiteSpeed\Purge::purge_all()`, а створені `'publish'`-товари відмічати через `Page_Cache::touch_catalog_product( $post_id )`.
   - `includes/uninstall-cleanup.php`: додати `delete_option( 'f2000cs_cat_purged_at' );`.

---

## 3. Тестування (TDD — спочатку тести!) та верифікація

1. **Написати окремий юніт-тест `tests/unit/PageCacheTest.php`**, який покриває:
   - 0 змін у батчі → жодного виклику `litespeed_purge` та `rocket_clean_*`.
   - `touch_product()` відправляє лише `Po.<id>` (без `WC_T.*` / `T.*`, без `PGS` / `F` / `H`).
   - `touch_catalog_product()` відправляє `Po.<id>` + `WC_T.<term_id>` + `T.<term_id>` (включно з батьківськими категоріями).
   - Кулдаун категорій (`f2000cs_cache_category_purge_ttl`): повторний прогін в межах 30 хв пуржить новий `Po.<id2>`, але пропускає вже очищену категорію; після закінчення кулдауну або з `$immediate_categories = true` — знову пуржить категорію.
   - Перевищення ліміту `f2000cs_litespeed_max_tags` відправляє рівно `array( 'product', 'tax', 'PT.product', 'WC_S' )` (ніколи не `*` і не 30-кілобайтний список).
   - Приглушення та гарантоване відновлення хуків `LiteSpeed\*` (і строкових `'LiteSpeed\\Purge::purge_all'` на `create_term`, і об'єктних `[ $litespeed_obj, 'purge_publish' ]` на `transition_post_status`), навіть коли всередині батчу кинуто `Exception`, при тому що хуки інших класів не знімаються.
   - Вкладені `begin_batch()` / `end_batch()` (наприклад `Cron_Job` → 2 постачальники → `low_instock_rule`) роблять рівно **один** фінальний виклик `litespeed_purge` на зовнішньому `end_batch()`.
   - Приватні (`'private'`) товари не викликають публічного пуржу, а перехід `'publish' → 'draft'` — викликає `touch_catalog_product`.

2. **Додати та оновити тести в `StockUpdaterTest.php` і `FieldsUpdaterTest.php`:**
   - Оновити `StockUpdaterTest::test_cleanup_resources_flushes_only_the_transients_group()` (`tests/unit/StockUpdaterTest.php:1318`): тепер `cleanup_resources()` та батч-цикл чистять тільки `runtime` кеш процесу (`$cache_runtime_flush_calls === 1`), і НЕ чіпають ні глобальний кеш (`$cache_flush_calls === 0`), ні persistent групу `'transients'` (`$cache_flushed_groups === array()`), ні таблицю `wp_options` масовим `DELETE FROM ... _transient_wc_`.
   - Додати тест: прогін `XML_Stock_Updater`, де всі офери без змін (`skipped_unchanged`), генерує **0** тегів у `litespeed_purge`.
   - Додати тест: зміна тільки кількості або зміна статусу 1 варіації при живій іншій варіації пуржить тільки `Po.<parent_id>` без категорій; випадіння останньої варіації пуржить і `Po.<parent_id>`, і категорії батька.
   - Додати тест: повторний прогін `find_missing_products_in_xml()` по варіації, яка вже `'outofstock'`, не робить повторних записів і не пуржить кеш.
   - Додати тест у `FieldsUpdaterTest`: `update_stock_quantity()` пише кількість через `f2000cs_update_stock_quantity` без виклику `$product->save()`.

3. **Обов'язково виконати всі перевірки перед завершенням (усі мають бути 100% зеленими з кодом виходу 0):**
   ```bash
   composer test
   composer phpcs
   php bin/simulate-free-build.php
   ```
