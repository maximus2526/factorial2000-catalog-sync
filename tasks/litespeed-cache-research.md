# LiteSpeed Cache: дослідження перед реалізацією

> Дата: 2026-11-28. Гілка: `fix/update-caching` (від `main`, плагін `0.7.10`).
> Мета: перевірити план з Antigravity проти реального коду `litespeed-cache`, WordPress і WooCommerce та з'ясувати, як це працюватиме на проді з 6 000+ товарів.

## 0. Що саме перевірялося

| Джерело | Версія / шлях |
|---|---|
| `litespeed-cache` (вихідний код) | тег **v7.6.2**, shallow clone у `C:\Users\maxim\AppData\Local\Temp\opencode\lscache_wp` |
| `litespeed-cache` master | `src/purge.cls.php` (7.9.x), перевірка зміни `PT.product` |
| Офіційні доки LiteSpeed | `docs.litespeedtech.com/lscache/lscwp/api/`, `.../cache/`, `.../devguide/controls/`, `litespeedtech.com/docs/webserver/config/tuning` |
| WordPress core | тег `5.8.3`, `wp-includes/option.php`; master `wp-includes/cache.php` |
| WooCommerce | trunk, `includes/wc-product-functions.php`, `includes/class-wc-product-variable.php`, `includes/data-stores/class-wc-product-variable-data-store-cpt.php` |
| WP Rocket | `wp-rocket.me/docs/rocketcleanpost`, `docs.wp-rocket.me/article/1801...` |
| Наш плагін | `includes/class-stock-updater.php`, `class-cron-job.php`, `functions.php`, `parsers/*`, `pro-features.php`, `tests/*` |

Ключові перевірки виконані командами `git clone`, `Select-String`, `Invoke-WebRequest`; нижче наведені файли й рядки, а не переказ «на пам'ять».

---

## 1. TL;DR

Діагноз з Antigravity в основному **правильний**, але план містить кілька помилок, які на проді з 6 000 товарів дадуть або зайвий пурж, або навпаки — застарілі сторінки.

**Підтверджено:**
- Дефолтні налаштування LiteSpeed на `publish/update` додають у пурж `F`, `H`, `PGS`, `PGSRP`, `A.<author>`, `D.<month>`, усі `T.<term>`, `PT.product`, а на версіях **< 7.9.3** ще й голий тег `product`, який стоїть на **кожній картці товару**.
- `create_term` / `edit_terms` / `delete_term` за дефолтом викликають `Purge::purge_all`, а він чистить LSCache + CSS/JS/localres + Object Cache + OPcache.
- Прямі записи `update_post_meta` / `$wpdb` не викликають пурж картки товару.
- `rocket_clean_domain()` у `class-stock-updater.php:1250` викликається безумовно, навіть при 0 змін.
- Масові `DELETE FROM wp_options LIKE ...` на кожному кроні — реальні й дорогі.

**Треба виправити в плані:**
1. `wp_cache_flush_group( 'transients' )` **не чистить транзієнти WordPress** — WP використовує групу `'transient'` (однина). А LiteSpeed Object Cache взагалі має `flush_group()` як no-op. Тобто зараз цей виклик майже нічого не робить; «вимивання всіх транзієнтів сайту» з плану — перебільшення. Проблема — масові SQL `DELETE`, а не object cache.
2. На LiteSpeed **< 7.9.3** не можна додавати `PT.product` у точковий пурж: разом із ним LiteSpeed додає голий `product`, який зносить **усі картки товарів**. Для `/shop/` треба використовувати `WC_S`, а не `PT.product`.
3. `touch_catalog_product()` мусить додавати `WC_S` (сторінка магазину). Інакше `/shop/` не оновлюється, бо 카테горійні теги на ньому не висять.
4. Треба чистити не лише `product_cat`, а й `product_tag` (і `product_brand`, якщо є): `T.<term>` / `WC_T.<term>`.
5. Ліміт **300 тегів замалий** для 6k-каталогу. При 400 змінах кожен прогін падатиме в «широкий» пурж. Реалістично 1 000–1 200 тегів (заголовок ~15–18 KB при ліміті 32 KB).
6. Широкий fallback не повинен щоразу містити `tax`: це зносить усі архіви категорій і вони ніколи не встигають закешуватись. `tax` — не частіше кулдауну (30 хв), `product` — за потреби, але без `PGS`.
7. `F` / `H` / `PGS` не можна просто «викинути»: на WoodMart головна часто показує товарні слайдери. Потрібен **throttled** пурж головної (наприклад, раз на 15 хв), а не повна відмова.
8. `immediate_categories = true` на кожен AJAX-запит `Fields_Updater` / `XML_Parser` обходить кулдаун тисячі разів. Для покрокових адмін-операцій кулдаун треба залишати.
9. Фільтр `litespeed_purge_tags` → `_nothing` **не можна** використовувати як єдиний захист: LiteSpeed спершу додає теги в `_pub_purge`, а фільтр застосовується лише при побудові заголовка. Приховані теги залишаються в масиві й потім злилися б із фінальним пуржем. Тому треба знімати самі хуки **і** API-екшени (`litespeed_purge`, `litespeed_purge_post`, `litespeed_purge_all` тощо).
10. `WC_Product_Variable::sync()` викликає `$product->save()`, а `_price` у батька — це **масив цін усіх варіацій**, а не видимий min/max. Порівнювати треба min/max (або lookup `min_price`/`max_price`), інакше категорії пуржаться при зміні будь-якої варіації.

---

## 2. Як LiteSpeed працює насправді (по коду)

### 2.1. Теги сторінок

`src/tag.cls.php`:

| Константа | Значення | Де стоїть |
|---|---|---|
| `TYPE_POST` | `Po.` | картка поста/товару (`is_singular`) |
| `TYPE_ARCHIVE_TERM` | `T.` | архів таксономії (`is_category` / `is_tag` / `is_tax`) |
| `TYPE_ARCHIVE_POSTTYPE` | `PT.` | архів типу поста (`/shop/`) |
| `TYPE_PAGES` | `PGS` | **усі** сторінки `is_page()` |
| `TYPE_FRONTPAGE` | `F` | головна |
| `TYPE_HOME` | `H` | сторінка блог-стрічки |
| `TYPE_AUTHOR` | `A.` | архів автора |
| `TYPE_ARCHIVE_DATE` | `D.` | архів дати |
| `TYPE_REST` | `REST` | кешовані REST-відповіді |

`Tag::_build_type_tags()` (рядки 230–279) додає до кожної сторінки `Utility::page_type()`:

- `product` — для `is_single` товару (`page_type()` повертає `get_post_type()`);
- `tax` — для `is_tax` (product_cat, product_tag, brand);
- `front` / `page` / `home` / `category` / `tag` / `archive` тощо.

**Важливо:** `product` — це не «сторінка магазину», а **тег кожної картки товару**. Тому пурж `product` = пурж усіх 6 000 карток. `tax` — тег **усіх** архівів таксономій.

WooCommerce додає свої теги (`thirdparty/woocommerce.cls.php`):

- `WC_S` — сторінка `/shop/` (`is_shop()`);
- `WC_T.<term_id>` — архів `product_cat` / `product_tag`, **включно з предками** (цикл `while ($term->parent)` у `set_tag()`, рядки 468–474).

`T.<term_id>` і `WC_T.<term_id>` стоять на одному й тому ж архіві категорії. Тому для точності треба додавати **обидва**.

### 2.2. Дефолтні правила пуржу

`data/const.default.json` (рядки 37–52):

```json
"purge-post_f": "1",
"purge-post_h": "1",
"purge-post_p": "1",
"purge-post_pwrp": "1",
"purge-post_a": "1",
"purge-post_m": "1",
"purge-post_t": "1",
"purge-post_pt": "1",
"purge-hook_all": "switch_theme\nwp_create_nav_menu\nwp_update_nav_menu\nwp_delete_nav_menu\ncreate_term\nedit_terms\ndelete_term\nadd_link\nedit_link\ndelete_link"
```

Тобто на **свіжому дефолті** будь-який `wp_update_post()` опублікованого товару додає:

- `Po.<id>`, `URL.<hash>`;
- `T.<усі призначені терми>`;
- `PT.product` **і голий `product`** (на 7.6.2; на master/7.9.3 голий `product` прибрали — див. нижче);
- `F`, `H`, `PGS`, `PGSRP`, `A.<author>`, `D.<YYYYMM>`.

А `create_term` / `edit_terms` / `delete_term` викликають `Purge::purge_all`.

`Purge::_purge_all()` (7.6.2, рядки 219–240) чистить:

1. LSCache (`_add('*')`);
2. CSS/JS;
3. localres;
4. Object Cache (`$this->cls('Object_Cache')->flush()`);
5. OPcache (`opcache_reset()`);
6. Cloudflare, якщо увімкнено.

### 2.3. Версійна різниця 7.9.3

У 7.6.2 `_get_purge_tags_by_post()` (рядки 1331–1335):

```php
if ( $this->conf( self::O_PURGE_POST_POSTTYPE ) && get_post_type_archive_link( $post_type ) ) {
    $purge_tags[] = Tag::TYPE_ARCHIVE_POSTTYPE . $post_type; // PT.product
    $purge_tags[] = $post_type;                              // product — УСІ картки
}
```

У master це вже так:

```php
// Only purge archives here; the bare post type tag also matches every singular page.
if ( $this->conf( self::O_PURGE_POST_POSTTYPE ) && get_post_type_archive_link( $post_type ) ) {
    $purge_tags[] = Tag::TYPE_ARCHIVE_POSTTYPE . $post_type;
}
```

Changelog 7.9.3: «Purge Post Type Archive now purges only the post type archive page (e.g., the Shop page), instead of also purging every post of that type.»

**Висновок:** на LiteSpeed < 7.9.3 дефолтний пурж одного товару зносить усі картки товарів. Це ще гірше, ніж описано в Antigravity. Наш точковий пурж не повинен додавати `PT.product`; для `/shop/` — `WC_S`.

### 2.4. API пуржу

`src/api.cls.php` (рядки 108–122):

```php
add_action( 'litespeed_purge', __NAMESPACE__ . '\Purge::add' );
```

`Purge::add( $tags, $purge2 = false )` приймає **string або array** (рядки 574–622). `_add()`:

- додає префікс блогу;
- об’єднує з уже накопиченими тегами;
- будує `X-LiteSpeed-Purge: public,<tag>,<tag>...`;
- якщо `headers_sent()` — не відправляє;
- у `wp_doing_cron()` або CLI — зберігає рядок в опції `litespeed.purge.queue`;
- на наступному PHP-запиті `core.cls.php` (рядки 132–151) відправляє цей заголовок і ставить `-1`;
- у CLI `core` робить HTTP-запит на `admin-ajax.php`, щоб «розбудити» відправку (рядки 676–695).

Тому `do_action( 'litespeed_purge', array( ... ) )` — правильний спосіб. Один виклик з масивом краще, ніж тисяча окремих: LiteSpeed сам склеїть заголовок.

### 2.5. Скасування пуржу на час батчу

Документація API прямо описує фільтр:

```php
apply_filters( 'litespeed_purge_tags', array $purge_tags, bool $is_private );
```

Повернення `array( '_nothing' )` — стандартний спосіб скасувати пурж. Це спрацьовує для всіх `Purge::add`-пуржів, включно з `litespeed_purge_post`. **Але не скасовує** side effects `purge_all` (CSS/JS/object/OPcache), тому хуки `create_term` тощо все одно треба знімати.

**Пастка:** `Purge::_add()` спершу додає теги в `_pub_purge`, а фільтр `litespeed_purge_tags` застосовується вже в `_append_prefix()` при побудові заголовка. Тому приховані теги залишаються в `_pub_purge` і при наступному `Purge::add()` (нашому фінальному пуржі) злилися б із ним. У реалізації фільтр не використовується: `Page_Cache` знімає LiteSpeed-колбеки з хуків **і** API-екшени (`litespeed_purge`, `litespeed_purge_post`, `litespeed_purge_all`, …), а після батчу повертає їх і відправляє один точний пурж.

### 2.6. Ліміти заголовка

- `lsapidef.h` (PHP LSAPI): `LSAPI_RESP_HTTP_HEADER_MAX 32768` — **32 KB на один response header**.
- LiteSpeed Web Server: `Max Dynamic Response Header Size` — default **32768** (hard limit 65530); OpenLiteSpeed — default 32768, hard limit 131072.
- `LSAPI_MAX_RESP_HEADERS 1000` — це кількість **заголовків**, не тегів.

Тобто 1 200 тегів `Po.123456` (~11–15 байт з комою й префіксом) — це ~15–18 KB, безпечно. 300 — надто консервативно; 3 000 — уже ~40 KB і впаде.

### 2.7. Що насправді з транзієнтами

WP 5.8.3 `wp-includes/option.php`:

```php
$value = wp_cache_get( $transient, 'transient' );   // однина!
```

А наш `f2000cs_flush_transients_cache()` викликає:

```php
wp_cache_flush_group( 'transients' );               // множина
```

LiteSpeed Object Cache (`src/object-cache-wp.cls.php`, рядки 756–758):

```php
public function flush_group() {
    return true;   // no-op
}
```

**Висновок:** зараз цей виклик не чистить ні транзієнти WP, ні транзієнти LiteSpeed Object Cache. Він міг би щось зробити лише з Redis drop-in, але група все одно неправильна. Не можна «виправити» його на `'transient'` — тоді він почне зносити **всі** транзієнти сайту, чого ми якраз уникаємо. Правильно — просто прибрати виклики з синку й залишити функцію як legacy API.

Реальна проблема — SQL:

```sql
DELETE FROM wp_options
WHERE option_name LIKE '%_transient_wc_product_%' ...
```

`LIKE` з провідним `%` — full table scan на кожному кроні. А aggressive-варіант `_transient_wc_%` видаляє транзієнти всього каталогу.

### 2.8. WooCommerce: що саме треба чистити

- `wc_get_product_cat_ids()` (WC trunk) **включає предків**:
  ```php
  $product_cats = wc_get_product_term_ids( $product_id, 'product_cat' );
  foreach ( $product_cats as $product_cat ) {
      $product_cats = array_merge( $product_cats, get_ancestors( $product_cat, 'product_cat' ) );
  }
  ```
- WooCommerce `set_tag()` додає `WC_T.` і для `product_cat`, і для `product_tag` (гілка `$GLOBALS['product_tag']`), з предками.
- Бренди (`product_brand`) LiteSpeed поки не обробляє (відкритий issue #1042), але `T.<term>` на архіві бренду стоїть, бо це `is_tax`.
- `WC_Product_Variable::sync()` (WC trunk) робить `$product->save()` після `sync_price()` / `sync_stock_status()`. Тобто це важка операція, яка теж firing хуки; у батчі це треба враховувати.
- `sync_price()` записує в батька `_price` **кілька разів** — по одному рядку на кожну ціну варіації (для сортування/фільтрів). Це не «одна вітринна ціна». Порівнювати сирий масив `_price` означає пуржити категорію при зміні будь-якої варіації, навіть якщо min/max не змінився.

### 2.9. WP Rocket

- `rocket_clean_post( $id )` — чистить кеш поста **і пов’язаних архівів** (категорії, теги, пагінація) та головну.
- `rocket_clean_domain()` — чистить весь кеш домену.
- Обидві функції — `function_exists()`-guard.

Тобто заміна безумовного `rocket_clean_domain()` на `rocket_clean_post()` — правильна, але на масових прогонах `rocket_clean_post()` для тисяч товарів теж важкий; поріг 300–500 і fallback на domain — розумно.

---

## 3. Як це працюватиме на практиці (6 000 товарів)

### 3.1. Поточний прогін (до фіксу)

1. `Cron_Job::update_stock()` → `f2000cs_cleanup_wc_transients()` (масовий DELETE).
2. Для кожного постачальника `XML_Stock_Updater::update_products_stock_status()`.
3. Кожен `wp_update_post()` (republish/draft/fields) → LiteSpeed `purge_publish` → `_get_purge_tags_by_post()` → `F`, `H`, `PGS`, `PGSRP`, `A`, `D`, `T.*`, `PT.product`, `product` (усі картки).
4. Кожен новий терм → `create_term` → `purge_all` (LSCache + CSS/JS + object + OPcache).
5. Прямі meta-записи цін/статусів не пуржать картку зовсім.
6. Наприкінці — безумовний `rocket_clean_domain()`.
7. Наступний відвідувач відправляє `X-LiteSpeed-Purge` і сайт знову холодний.

### 3.2. Після фіксу

1. `Page_Cache::begin_batch()`:
   - знімає LiteSpeed-колбеки з шумних хуків;
   - знімає API-екшени `litespeed_purge`, `litespeed_purge_post`, `litespeed_purge_all` тощо.
2. Синк пише meta напряму; жоден `wp_update_post` не викликає LiteSpeed.
3. Кожна зміна реєструється:
   - `touch_product( $id )` — тільки картка (`Po.<id>`);
   - `touch_catalog_product( $id, $old_terms )` — картка + категорії/теги + `WC_S` (+ `REST`);
   - `touch_storefront()` — `F`/`H` не частіше ніж раз на 15 хв.
4. `end_batch()`:
   - повертає хуки та API-екшени;
   - збирає терміни з `wc_get_product_cat_ids()` + product_tag/brand, додає предків;
   - застосовує кулдаун категорій (30 хв);
   - якщо тегів > ліміту — широкий, але **обмежений** fallback;
   - один `do_action( 'litespeed_purge', $tags )`;
   - WP Rocket — `rocket_clean_post()` на змінені ID, domain лише при перевищенні порогу.
5. LiteSpeed складає заголовок; у кроні — у `litespeed.purge.queue`, на наступному PHP-запиті — на сервер.
6. Сервер чистить рівно те, що треба: картки `Po.`, архіви `T./WC_T.`, магазин `WC_S`, головну `F` (не частіше 15 хв).

### 3.3. Скільки тегів виходить

| Змін | Теги (приблизно) | Розмір | Що робити |
|---|---|---|---|
| 0 | 0 | 0 | нічого |
| 1 товар | `Po.` + 2–6 `WC_T./T.` + `WC_S` | < 200 B | точково |
| 100 товарів | 100 `Po.` + 100–300 термінів + `WC_S` | 3–6 KB | точково |
| 1 000 товарів | 1 000 `Po.` + 100–300 термінів | 12–18 KB | точково (ліміт 1 200) |
| 5 000 товарів | 5 000 `Po.` | > 50 KB | широкий `product` + `WC_S`, `tax` — не частіше 30 хв |

Саме тому 300 — замало: на 6k-каталозі 400 змін — це вже «шторм», хоча 400 `Po.`-тегів — лише ~5 KB.

### 3.4. Кулдауни

- **Картки товарів** — завжди й одразу, без кулдауну.
- **Категорії/теги** — 30 хв (фільтр `f2000cs_cache_category_purge_ttl`). Картка все одно свіжа; архів категорії максимум 30 хв показує стару ціну/бейдж.
- **Головна/блог** — 15 хв (фільтр `f2000cs_cache_front_purge_ttl`). WoodMart-слайдери на головній не старіють на тиждень.
- **`/shop/`** — кожен прогін (`WC_S`), це одна сторінка.
- **`REST`** — кожен прогін або за фільтром; кеш REST невеликий.
- **`PGS`** (усі статичні сторінки) — за замовчуванням **ніколи**; опційний фільтр, бо це найдорожчий пурж.

### 3.5. Черга пуржу в кроні

`Purge::add()` у `wp_doing_cron()` не відправляє заголовок одразу, а зберігає його в `litespeed.purge.queue`. Відправка — на наступному PHP-запиті (admin, wp-cron, будь-який miss). Якщо WP-Cron вимкнений і сайт повністю на cache hit, CLI-режим LiteSpeed робить внутрішній HTTP-запит. На практиці це означає: після крону пурж може застосуватись із невеликою затримкою до першого PHP-запиту, а не «в ту ж секунду». Це нормально, але треба враховувати в тестах.

---

## 4. Перевірка плану Antigravity: таблиця

| # | Твердження плану | Перевірка | Дія |
|---|---|---|---|
| 1 | `wp_update_post` зносить F/H/PGS/`PT.product`/`product` | Підтверджено; на <7.9.3 ще гірше — голий `product` = усі картки | Точковий пурж + зняття хуків |
| 2 | `create_term` → `purge_all` (CSS/JS/object/OPcache) | Підтверджено дефолтом `purge-hook_all` | Знімати LiteSpeed-колбеки |
| 3 | Прямі meta-записи не пуржать картку | Підтверджено | `touch_*` |
| 4 | `rocket_clean_domain()` безумовно | Підтверджено (`:1250`) | `rocket_clean_post` + поріг |
| 5 | `wp_cache_flush_group('transients')` зносить усі транзієнти | **Ні**: WP група `'transient'`, LiteSpeed `flush_group()` no-op | Прибрати виклики; не «виправляти» групу |
| 6 | `Po.<id>` чистить і `/ru/` | Справедливо для inline-перекладача (F2000TR); для WPML/Polylang — ні | Перевірити мовний плагін; за потреби додати translation IDs |
| 7 | Категорії: `WC_T.` + `T.` з предками | Підтверджено | Додати product_tag/brand |
| 8 | Fallback `product, tax, PT.product, WC_S` | `tax` щохвилини вбиває всі архіви; `PT.product` на <7.9.3 убиває всі картки | Fallback: `product` + `WC_S`; `tax` — раз на 30 хв |
| 9 | Ліміт 300 тегів | Безпечно, але замало для 6k | 1 000–1 200 |
| 10 | `immediate_categories = true` для Fields/XML updater | На кожен AJAX-запит обходить кулдаун | Не bypass-ити в покрокових оновленнях |
| 11 | `WC_Product_Variable::sync()` + порівняння `_price` | `sync()` робить `save()`; `_price` — масив усіх цін варіацій | Порівнювати min/max/lookup |
| 12 | `find_missing` / `mark_all` перезаписують уже outofstock | Підтверджено | Dirty-check |
| 13 | `Missing_Offers` додає варіації → `touch_product` | Не синкає статус батька | Додати `sync_parent_stock_status` + catalog touch за зміни |
| 14 | `Fields_Updater` поля → точні touch | `update_images`/`update_attributes` завжди повертають `true` | Додати dirty-check або прийняти over-purge картки |
| 15 | `Page_Cache::reset()` у тестах | Потрібно; stub `WC_Product` не має `get_status`/`get_parent_id` | Розширити stubs |

---

## 5. Оновлена архітектура

> **Фінальне рішення (2026-11-28):** точковий пурж тільки карток `Po.<id>`; категорії, `/shop/` і головна не пуржаться, а отримують LiteSpeed TTL — 5 хв для каталогу та 15 хв для головної. Per-term `WC_T.`/`T.`, кулдауни й мапа термів відхилені як зайва складність для цього кейсу. Схема нижче — історія дослідження, не поточний код.

### 5.1. `includes/class-page-cache.php` (`F2000CS\Page_Cache`)

Публічний API:

```php
Page_Cache::begin_batch( bool $immediate_categories = false ): void
Page_Cache::end_batch(): void
Page_Cache::touch_product( int $product_id, bool $force = false ): void
Page_Cache::touch_catalog_product( int $product_id, array $extra_term_ids = array(), bool $force = false ): void
Page_Cache::touch_status_change( int $product_id, string $old_status, string $new_status ): void
Page_Cache::touch_storefront(): void
Page_Cache::reset(): void
```

- `touch_status_change()` — окремий семантичний метод, щоб не передавати boolean-и: дозволяє `publish → draft` і `draft → publish`, але ігнорує `private` / `auto-draft`.
- `touch_product()` — тільки `Po.<id>` (+ translation IDs, якщо є).
- `touch_catalog_product()` — `Po.` + терми + `WC_S` + `REST` (+ `F`/`H` через throttle).
- `touch_storefront()` — `F`/`H`, не частіше `f2000cs_cache_front_purge_ttl`.
- Поза батчем кожен `touch_*` робить негайний `flush()` для одного товару (ручні редагування).

### 5.2. Батч

`begin_batch()`:

1. `$depth++`.
2. На першому рівні:
   - зняти LiteSpeed-колбеки з хуків:
     `transition_post_status`, `edit_post`, `delete_post`, `wp_trash_post`, `create_term`, `edit_terms`, `delete_term`, `delete_term_relationships`, `woocommerce_product_set_stock`, `woocommerce_variation_set_stock`, `woocommerce_product_set_stock_status`, `woocommerce_variation_set_stock_status`;
   - зняти API-екшени `litespeed_purge`, `litespeed_purge_post`, `litespeed_purge_posttype`, `litespeed_purge_url`, `litespeed_purge_all`, `litespeed_purge_all_object` тощо.
3. Запам’ятати точні кортежі `[hook, callback, priority, accepted_args]`.

`end_batch()`:

1. Якщо `$depth <= 0` — return.
2. `$depth--`.
3. Коли `$depth === 0`:
   - у `finally` повернути хуки та API-екшени;
   - побудувати теги;
   - один `do_action( 'litespeed_purge', $tags )` (якщо є що);
   - WP Rocket;
   - очистити стан.

Якщо всередині батчу кинуто `Exception` — хуки все одно повертаються.

### 5.3. Правила тегів

```
$product_tags = [];
$catalog_tags = [];
$term_ids     = [];

foreach ( $product_ids as $id ) {
    $product_tags[] = 'Po.' . $id;
}

foreach ( $catalog_product_ids as $id ) {
    $term_ids += product_cat_ids_with_ancestors( $id );
    $term_ids += product_tag_ids( $id );
    $term_ids += product_brand_ids( $id );       // якщо таксономія існує
}
$term_ids += $extra_term_ids;                    // старі категорії/теги

$cooldown = $immediate_categories ? 0 : (int) apply_filters( 'f2000cs_cache_category_purge_ttl', 30 * MINUTE_IN_SECONDS );

foreach ( $term_ids as $term_id ) {
    if ( $cooldown > 0 && ( time() - ( $last[ $term_id ] ?? 0 ) ) < $cooldown ) {
        continue;
    }
    $catalog_tags[] = 'T.' . $term_id;
    $catalog_tags[] = 'WC_T.' . $term_id;
    $last[ $term_id ] = time();
}
```

- `WC_S` — завжди для `catalog` (одна сторінка).
- `REST` — за фільтром `f2000cs_cache_purge_rest` (default true).
- `F`/`H` — через `touch_storefront()` з кулдауном.
- `PGS` — тільки якщо `apply_filters( 'f2000cs_cache_purge_all_pages', false )`.

### 5.4. Ліміт і fallback

```php
$max_tags = max( 1, (int) apply_filters( 'f2000cs_litespeed_max_tags', 1200 ) );
```

- Якщо `count($tags) <= $max_tags` — один точковий пурж.
- Якщо більше:
  - **не** додавати `*`;
  - якщо product-тегів забагато — замінити їх на `product` (усі картки, але без `PGS`);
  - `tax` додавати лише якщо минув окремий кулдаун `f2000cs_cache_tax_purge_ttl` (30 хв);
  - `WC_S`, `REST`, `F`/`H` — залишити (вони дешеві);
  - залогувати факт fallback у `f2000cs_log()` для моніторингу.

Це ключова відмінність від плану Antigravity: `tax` не можна слати щохвилини, інакше архіви категорій ніколи не закешуються.

### 5.5. Куди вставляти

| Файл | Що робити |
|---|---|
| `includes/class-stock-updater.php` | `begin_batch` після `acquire_run_lock`, `end_batch` у `finally`; dirty-check `sync_parent_stock_status`, `find_missing`, `mark_all`; touch у `update_product_stock/quantity/price`, `sync_price_changed_parents`, `skip_variable_parent`, `maybe_republish`, `convert_missing` |
| `includes/class-cron-job.php` | зовнішній батч на весь цикл + `after_stock_update_complete`; прибрати `cleanup_wc_transients` |
| `includes/functions.php` | те саме для `f2000cs_single_update_event`; прибрати cleanup; runtime flush лишити |
| `admin/page-update.php` | зовнішній батч на синхронний режим |
| `includes/pro-features.php` | батч + touch для low-instock |
| `includes/parsers/class-missing-offers-importer.php` | батч на `import_missing` (включно з `ensure_categories_loaded`); touch нових publish-варіацій/батьків; sync parent |
| `includes/parsers/class-fields-updater.php` | батч на `update_fields` (включаючи `ensure_categories_loaded`); granular flags; direct quantity; old term IDs |
| `includes/parsers/class-xml-parser.php` | батч на `import_products`; touch створених publish-товарів; sync parent після `add_variations_to_parent` |
| `includes/uninstall-cleanup.php` | `delete_option('f2000cs_cat_purged_at')`, `delete_option('f2000cs_tax_purged_at')`, `delete_option('f2000cs_front_purged_at')` |

### 5.6. Що не робити

- Не чіпати `f2000cs_cleanup_wc_transients()` / `f2000cs_flush_transients_cache()` як публічні функції — тільки прибрати виклики з гарячого шляху.
- Не викликати `litespeed_purge_all`, `PGS`, `rocket_clean_domain` у штатному кроні.
- Не робити `begin_batch(true)` на кожен AJAX-запит.
- Не порівнювати сирий масив `_price` батька.
- Не додавати `PT.product` у точковий пурж на LiteSpeed < 7.9.3.
- Не плутати `WC_S` (магазин) з `product` (усі картки).

---

## 6. Тести (TDD)

### 6.1. `tests/unit/PageCacheTest.php`

Обов’язкові кейси:

1. 0 змін → 0 викликів `litespeed_purge`, 0 WP Rocket.
2. `touch_product()` → тільки `Po.<id>`, без `WC_T.` / `T.` / `PGS` / `F` / `H`.
3. `touch_catalog_product()` → `Po.<id>` + `WC_T.<term>` + `T.<term>` (включно з предками) + `WC_S`.
4. `touch_catalog_product()` для product_tag/brand → `T.` + `WC_T.`.
5. Кулдаун категорій: повторний прогін у межах 30 хв пуржить новий `Po.<id2>`, але не категорію; після 30 хв — пуржить.
6. `f2000cs_litespeed_max_tags` → fallback `product` + `WC_S`, **без** `*`; `tax` — лише після кулдауну.
7. Приглушення/відновлення хуків: string `LiteSpeed\Purge::purge_all` на `create_term`, array `[$obj,'purge_publish']` на `transition_post_status`; хуки інших класів не знімаються.
8. `Exception` всередині батчу → хуки/API-екшени відновлені.
9. Вкладені `begin_batch`/`end_batch` → один фінальний `litespeed_purge`.
10. `private` → без пуржу; `publish → draft` → `touch_catalog_product`; `draft → publish` → теж.
11. `touch_storefront()` → `F`/`H` не частіше TTL.
12. API-екшени LiteSpeed (`litespeed_purge`, `litespeed_purge_all`) зняті під час батчу й повернуті після.

### 6.2. Оновлення існуючих тестів

- `StockUpdaterTest::test_cleanup_resources_flushes_only_the_transients_group()` — тепер очікувати `cache_flushed_groups === array()`, `cache_runtime_flush_calls === 1`, `cache_flush_calls === 0`.
- `StockUpdaterTest`: прогін без змін → 0 тегів; зміна кількості → тільки `Po.parent`; остання варіація → `Po.parent` + категорії; повторний `find_missing` по `outofstock` → без записів.
- `FieldsUpdaterTest`: `update_stock_quantity()` без `$product->save()`; `update_fields` не робить `begin_batch(true)`; granular touch.
- `FunctionsTest`: `f2000cs_cleanup_wc_transients()` як публічна функція може лишитися без змін; перевірити, що синк її більше не викликає.

### 6.3. Stubs

Додати/розширити:

- `F2000CS_Test_State::$post_statuses`, `$post_parents`, `$post_terms` (або розширити `WC_Product` полями `status`, `parent_id`, `category_ids`, `tag_ids`);
- `get_post_status()`, `get_ancestors()`, `wc_get_product_term_ids()`, `wc_get_product_cat_ids()` (fallback), `wp_get_object_terms()`;
- `WC_Product::get_status()`, `get_parent_id()`;
- `F2000CS_Test_State::$option_autoload` (за бажанням).

Без цього `PageCacheTest` не зможе перевірити нормалізацію ID і терми.

### 6.4. Фінальні команди

```bash
composer test
composer phpcs
php bin/simulate-free-build.php
```

---

## 7. Що перевірити на живому сайті перед деплоєм

1. **Версія LiteSpeed Cache**: `>= 7.9.3`? Якщо ні — `PT.product` не використовувати; врахувати, що дефолтний пурж зносить усі картки.
2. **Cache → Purge → Auto Purge Rules**: які чекбокси увімкнені (`F`, `H`, `PGS`, `PT.product`, `T.`)? Якщо власник уже вимкнув зайві — діагноз інший.
3. **Purge All Hooks**: чи є `create_term` / `edit_terms` / `delete_term`.
4. **WooCommerce → Product Update Interval**: `Product & Categories` / `Product only` / etc.
5. **Object Cache**: увімкнений? LiteSpeed / Redis / Memcached? `Store Transients`?
6. **Serve Stale**: увімкнений? Для 6k-каталогу рекомендується.
7. **WP Rocket**: активний? Якщо так — перевірити, чи не дублює LiteSpeed.
8. **Мовний плагін**: F2000TR inline (той самий post ID) чи WPML/Polylang (окремі post ID)? Для WPML/Polylang додати translation IDs.
9. **WoodMart головна**: які товарні слайдери/сітки на ній? Це визначає, чи треба `F`/`H` throttle і з яким TTL.
10. **Product tags / brands**: чи використовуються? Якщо так — перевірити `T.`/`WC_T.` на архівах.

### 7.1. Як зняти baseline

- Відкрити головну, категорію, картку, `/shop/` без логіну; перевірити `X-LiteSpeed-Cache: hit`.
- Увімкнути тимчасовий логер:

```php
add_filter( 'litespeed_purge_tags', function ( $tags ) {
    error_log( 'LSCWP purge: ' . implode( ',', $tags ) );
    return $tags;
} );
```

- Змінити 1 товар (наявність/ціну); подивитися, які теги пішли.
- Перевірити `litespeed.purge.queue` після крону.
- Порахувати cache hit ratio до/після.

### 7.2. Що має бути після фіксу

| Сценарій | Очікування |
|---|---|
| 0 змін | 0 тегів, 0 `rocket_clean_*`, 0 масових DELETE |
| 1 товар, ціна | `Po.<id>`; категорія/головна — hit (або throttle) |
| 1 варіація з 6 | `Po.<parent>`; категорія — hit |
| Остання варіація | `Po.<parent>` + `WC_T./T.` + `WC_S` |
| Новий терм під час імпорту | без `purge_all`, без `*`; головна — hit |
| `publish → draft` | `Po.<id>` + категорії (force) |
| 1 000 змін | заголовок < 32 KB, без 502 |
| 5 000 змін | `product` + `WC_S`, без `*`; `tax` не частіше 30 хв |
| Битий фід | broad purge (свідомо), але без `PGS`/CSS/OPcache |

---

## 8. Відкриті питання (потрібне рішення)

1. **Головна сторінка**: прийнятно, що ціна в товарному слайдері на головній може бути застарілою до 15 хв? Якщо ні — зменшити TTL до 5 хв (більше purge головної).
2. **Категорії**: 30 хв кулдауну достатньо? Для магазину з швидкими розпродажами можна 10–15 хв.
3. **LiteSpeed версія**: яка стоїть на проді? Від неї залежить, чи можна взагалі згадувати `PT.product`.
4. **WP Rocket**: активний? Якщо ні — код під нього можна лишити, але не тестувати.
5. **Мовні версії**: F2000TR inline чи WPML/Polylang?
6. **`PGS`**: чи є статичні сторінки з товарними шорткодами, які треба оновлювати? Якщо так — окремий throttle.

---

## 9. Джерела

### LiteSpeed
- `src/tag.cls.php` (v7.6.2): константи тегів, `_build_type_tags()`.
- `src/purge.cls.php` (v7.6.2): `purge_publish()` 111–117; `_purge_all()` 219–240; `_add()` 586–622; `_build()` 1140–1186; `_get_purge_tags_by_post()` 1267–1368.
- `src/core.cls.php`: purge-all hooks 101–115; queue 132–151; CLI kick 676–695.
- `thirdparty/woocommerce.cls.php`: `WC_S`/`WC_T.` 25–26; hooks 71–72, 97–98; `set_tag()` 430–475; `get_cats()` 777–792; `purge_product()` 565–633; `backend_purge()` 667–693.
- `src/object-cache-wp.cls.php`: `flush_group()` 756–758.
- `data/const.default.json`: 37–52.
- master `src/purge.cls.php`: коментар про `PT.product` (фікс 7.9.3).
- Доки: <https://docs.litespeedtech.com/lscache/lscwp/api/>, <https://docs.litespeedtech.com/lscache/lscwp/cache/>, <https://docs.litespeedtech.com/lscache/devguide/controls/>, <https://litespeedtech.com/docs/webserver/config/tuning>.
- LSAPI: `php-src/sapi/litespeed/lsapidef.h` (`LSAPI_RESP_HTTP_HEADER_MAX 32768`).

### WordPress
- `wp-includes/option.php` (5.8.3): група `'transient'`.
- `wp-includes/cache.php` (master): `wp_cache_flush_group()` (6.1), `wp_cache_flush_runtime()` (6.0), `wp_cache_supports()`.

### WooCommerce
- `includes/wc-product-functions.php`: `wc_get_product_cat_ids()` (предки), `wc_delete_product_transients()`.
- `includes/class-wc-product-variable.php`: `sync()` викликає `save()`.
- `includes/data-stores/class-wc-product-variable-data-store-cpt.php`: `sync_price()` пише кілька `_price`.
- Issue litespeedtech/lscache_wp#1042 — бренди не обробляються.

### WP Rocket
- <https://wp-rocket.me/docs/rocketcleanpost>
- <https://docs.wp-rocket.me/article/1801-how-to-programmatically-clear-the-cache-and-optimizations>

### Наш репозиторій
- `includes/class-stock-updater.php:297–406, 596–602, 1003–1049, 1180–1253, 1272–1330, 1384–1454, 1463–1537, 1548–1604, 1699–1808`.
- `includes/class-cron-job.php:84–132`.
- `includes/functions.php:1053–1113, 1393–1398, 1520–1549`.
- `includes/pro-features.php:268–399, 442–479`.
- `includes/parsers/class-fields-updater.php:71–151, 183–256, 382–430, 509–558, 565–586`.
- `includes/parsers/class-missing-offers-importer.php:71–79, 117–163, 276–308`.
- `includes/parsers/class-xml-parser.php:179–282, 882–980, 1422–1519, 1931–2070`.
- `tests/includes/wp-stubs.php`: `F2000CS_Test_State` 14–143; hooks 424–529; `WC_Product` 2290–2370.
