<p align="center">
  <a href="https://wordpress.org/plugins/factorial2000-catalog-sync/"><img src="Promo/wp-org/banner-1544x500.png" alt="Factorial2000 Catalog Sync: XML постачальника → WooCommerce → Prom.ua" width="100%"></a>
</p>

# Factorial2000 Catalog Sync for Prom.ua

[![Версія на WordPress.org](https://img.shields.io/wordpress/plugin/v/factorial2000-catalog-sync?label=WordPress.org)](https://wordpress.org/plugins/factorial2000-catalog-sync/)
[![Тести](https://github.com/maximus2526/factorial2000-catalog-sync/actions/workflows/test.yml/badge.svg)](https://github.com/maximus2526/factorial2000-catalog-sync/actions/workflows/test.yml)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![WooCommerce 3.0+](https://img.shields.io/badge/WooCommerce-3.0%2B-96588a)
[![Ліцензія GPLv2+](https://img.shields.io/badge/license-GPLv2%2B-blue)](https://www.gnu.org/licenses/gpl-2.0.html)

**Плагін для WooCommerce, який імпортує товари з XML/YML постачальника, сам оновлює ціни й наявність за розкладом, а в Pro ще й передає ваш каталог на Prom.ua, ROZETKA і в Google Merchant Center.**

Для магазинів, які працюють з українськими постачальниками, для дропшипінгу та продавців на Prom.ua. Адмінка й документація українською.

**[Встановити з WordPress.org](https://wordpress.org/plugins/factorial2000-catalog-sync/)** · **[Відеоінструкція](https://www.youtube.com/watch?v=tdrMy7cAWEk)** · **[Повідомити про помилку](https://github.com/maximus2526/factorial2000-catalog-sync/issues)** · **[In English](#in-english)**

## Що робить плагін

1. **Імпортує товари.** Дайте посилання на XML/YML або файл: плагін створить прості й варіативні товари з описами, фото, атрибутами й категоріями.
2. **Оновлює ціни й наявність.** За розкладом перечитує вигрузку постачальника. Те, чого в постачальника вже немає, знімається з продажу, а коли з'явиться знову, повертається.
3. **Публікує каталог на маркетплейсах (Pro).** Створює фіди з ваших товарів за постійним посиланням і оновлює їх за розкладом або після кожної синхронізації.

![Сторінка «Оновлення XML»: постачальник, SKU-префікс, коригування ціни, розклад](Promo/wp-org/screenshot-1.png)

## Free і Pro

| | Free | Pro |
|---|:---:|:---:|
| Імпорт простих і варіативних товарів | без обмежень | без обмежень |
| Націнка, маржа або фіксована сума | ✅ | ✅ |
| Конвертація валют із вигрузки | ✅ | ✅ |
| Звіти в Telegram | ✅ | ✅ |
| Постачальники | 1 | кілька |
| Оновлення цін і наявності | раз на добу | від кожних 5 хвилин |
| Ручні запуски | 3 на добу | без ліміту |
| Кількість на складі | – | ✅ |
| Фіди Prom.ua, ROZETKA, Google Merchant Center | – | ✅ |
| Ціни у фіді Prom з комісією категорії ProSale | – | ✅ |
| Редактор і фільтр XML-вигрузки | – | ✅ |
| Оновлення окремих полів уже імпортованих товарів | – | ✅ |
| Конвертація фото у WebP, AVIF або JPG | – | ✅ |

Free працює без обмеження в часі. **Pro можна спробувати 14 днів без картки**: меню плагіна → «Оновити до Pro». Pro — окрема збірка, яку встановлюють з акаунта Freemius. Ціна на грудень 2026 року: $7.99 на місяць, $71.88 на рік або $219.99 одноразово.

## Швидкий старт

1. В адмінці WordPress відкрийте **Плагіни → Додати новий**, знайдіть «Factorial2000 Catalog Sync», встановіть і активуйте. WooCommerce має бути активним.
2. Відкрийте **Синхронізація каталогу → Імпорт XML**, вкажіть посилання або файл і **SKU-префікс** (наприклад, `SUP_`), запустіть імпорт.
3. На сторінці **Оновлення XML** додайте те саме посилання з тим самим префіксом і виберіть інтервал.
4. (Pro) На сторінці **Маркетплейси** налаштуйте фід і передайте посилання на нього маркетплейсу.

> [!IMPORTANT]
> SKU-префікс показує плагіну, які товари належать постачальнику. Він має бути унікальним для кожного постачальника й однаковим під час імпорту та оновлення.

## Фіди для маркетплейсів (Pro)

| Маркетплейс | Формат | Особливості |
|---|---|---|
| **Prom.ua** | YML | Категорії Prom за назвою, рекомендовані характеристики, пошукові запити, комісія ProSale у ціні |
| **ROZETKA** | YML | Кожен різновид окремою пропозицією з унікальною назвою, `rz_id` за правилами, опис лише з дозволеними тегами |
| **Google Merchant Center** | RSS 2.0 | Групи різновидів, перевірка номерів категорій за таксономією Google, GTIN лише з правильною контрольною сумою |

- **Великі каталоги.** Фід будується у фоні частинами. Якщо сервер обірвав роботу, вона продовжується зі збереженого місця, а маркетплейс до кінця генерації бачить попередній файл.
- **Звіт про пропущені товари** з причиною (немає ціни, фото, категорії) і прикладами SKU.
- **Захист від порожнього фіда:** файл, який раптово зменшився, не публікується.

Hotline у планах.

## Де працює плагін

- **[Rechovyk](https://rechovyk.com.ua/)** — магазин тактичного одягу, взуття та спорядження. Плагін синхронізує ціни й залишки кількох постачальників і збирає фіди для Prom.ua, ROZETKA і Google Merchant Center.
- **[X-Sport](https://x-sport.com.ua/)** — інтернет-магазин спорттоварів для боксу та фітнесу. Каталог постачальника оновлюється автоматично двічі на добу.

Користуєтеся плагіном у своєму магазині? [Напишіть нам](https://github.com/maximus2526/factorial2000-catalog-sync/issues), додамо й вас.

## Який XML підходить

YML у форматі Prom.ua: власна вигрузка з Prom або прайс постачальника «для Prom» / «YML». Підтримуються також вигрузки OneBox. Зіставляти поля вручну не треба.

<details>
<summary><b>Поля, які читає плагін</b></summary>

Структура: `yml_catalog → shop → categories + offers → offer`

| Поле | Призначення |
|---|---|
| `id` | Артикул → SKU у WooCommerce (разом із вашим префіксом) |
| `available` | Наявність: `true` / `false`; порожній атрибут означає «немає в наявності» |
| `quantity`, `stock_quantity`, `qty_stock` | Кількість на складі (Pro) |
| `group_id` | Група різновидів; без нього товар простий |
| `name`, `name_ua` | Назва (пріоритет має `name_ua`) |
| `description`, `description_ua` | Опис |
| `price`, `oldprice` | Ціна і стара ціна |
| `categoryId` | Категорія з блоку `categories` |
| `picture` | Посилання на фото |
| `param name="…"` | Характеристики → атрибути |
| `vendor`, `vendorCode` | Виробник і код постачальника |

</details>

<details>
<summary><b>Як рахується ціна</b></summary>

Блок «Коригування ціни» є в картці постачальника на сторінці **Оновлення XML**. Розрахунок іде від ціни з поточної вигрузки, а не від старої ціни на сайті.

| Тип | Формула |
|---|---|
| Націнка (%) | `ціна постачальника × (1 ± %)` |
| Маржа (%) | `ціна постачальника / (1 − маржа / 100)` |
| Фіксована сума | `ціна постачальника ± сума` |

</details>

<details>
<summary><b>Звіти в Telegram</b></summary>

1. У [@BotFather](https://t.me/BotFather) надішліть `/newbot` і скопіюйте токен бота.
2. У [@userinfobot](https://t.me/userinfobot) дізнайтеся свій числовий ID.
3. На сторінці **Оновлення XML** заповніть «Токен бота» та «ID користувачів» (кілька ID — через кому).
4. **Напишіть своєму боту `/start`**, інакше Telegram не доставить повідомлення. Для групи додайте бота в групу й вкажіть її ID (від'ємне число).

</details>

<details>
<summary><b>Команди WP-CLI (Pro)</b></summary>

```bash
wp f2000cs marketplace build prom      # зібрати фід: prom, rozetka або google
wp f2000cs prom status                 # налаштування, розклад і останній запуск
wp f2000cs prom sync-categories        # оновити категорії ProSale товарів
wp f2000cs prom chars-export --out=chars.jsonl
wp f2000cs prom chars-import chars.jsonl --dry-run
```

</details>

## Часті питання

**Що буде з товарами, яких немає у вигрузці?**
Прості товари з префіксом цього постачальника переходять у чернетки, різновиди стають «немає в наявності». Коли товар повернеться у вигрузку, він знову з'явиться в продажу.

**Чи впорається звичайний хостинг?**
XML читається потоково, а товари обробляються частинами. Для великих каталогів або сайтів з малим трафіком додайте системний cron для `wp-cron.php`; готовий рядок є в документації плагіна.

**Чому перший імпорт повільний?**
WordPress завантажує кожне фото й створює мініатюри. Імпорт можна запустити повторно: наявні товари пропускаються. Подальші оновлення цін фото не завантажують.

Більше відповідей — [на сторінці плагіна](https://wordpress.org/plugins/factorial2000-catalog-sync/#faq) і у вкладці «Документація» в адмінці.

## Для розробників

```bash
git clone https://github.com/maximus2526/factorial2000-catalog-sync.git
cd factorial2000-catalog-sync
composer install && npm install

composer test                      # PHPUnit, без WordPress і мережі
composer phpcs                     # WordPress Coding Standards
php bin/simulate-free-build.php    # перевірка збірок Free і Pro
npx gulp release                   # пакети для релізу
```

Для тестів потрібен PHP 8.3+, сам плагін підтримує PHP 7.4+. Докладніше: [tests/README.md](tests/README.md). Історія змін: [readme.txt](readme.txt) і [Releases](https://github.com/maximus2526/factorial2000-catalog-sync/releases).

## In English

**Factorial2000 Catalog Sync** is a WooCommerce plugin that imports products from Prom.ua / YML supplier feeds and keeps prices and stock in sync on a schedule. The free version covers import, one supplier, daily sync, price adjustment and Telegram reports. Pro adds several suppliers, sync from every 5 minutes, stock quantities and ready feeds for Prom.ua, ROZETKA and Google Merchant Center. The admin screens are in Ukrainian. Full English description: [WordPress.org](https://wordpress.org/plugins/factorial2000-catalog-sync/).

## Підтримка

- **Помилка або ідея:** [створіть Issue](https://github.com/maximus2526/factorial2000-catalog-sync/issues) або напишіть на [форум підтримки](https://wordpress.org/support/plugin/factorial2000-catalog-sync/). Додайте версію плагіна й фрагмент XML.
- **Плагін допоміг?** Залиште [відгук на WordPress.org](https://wordpress.org/support/plugin/factorial2000-catalog-sync/reviews/#new-post): він допомагає іншим магазинам знайти плагін.
- **Підтримати розробку:** [Банка Monobank](https://send.monobank.ua/jar/8CiFBAfJKK) або картка `4874 1000 3871 2884` (Максим Кляхін).

Ліцензія: [GPLv2 або новіша](https://www.gnu.org/licenses/gpl-2.0.html). Розробник: Factorial2000 ([maximus2526](https://github.com/maximus2526)).
