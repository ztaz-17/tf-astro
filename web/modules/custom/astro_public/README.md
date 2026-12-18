# Astro Public

Публичные страницы «Читать» и «Магазин», витрина изданий и комплекта, настройки UTM, встраивание опросов/конкурсов/квизов коротким кодом, а также блоки страниц книги, автора и page-нод (помощь, правовые страницы, контакты).

## Маршруты

| Маршрут | Путь | Контроллер | Доступ |
|---|---|---|---|
| `astro_public.read` | `/read` | `ReadController` | `access content` |
| `astro_public.shop` | `/shop` | `ShopController` | `access content` |
| `astro_public.settings` | `/admin/config/astro/public` | `PublicSettingsForm` | `administer site configuration` |

`/read` и `/shop` - публичные страницы без входа. Заголовок `<title>` берётся из маршрута («Читать», «Магазин»), h1 рисует шаблон модуля. Системный блок `astro_page_title` на этих маршрутах снимается в `astro_public_preprocess_page()`, чтобы не было двух h1.

## Настройки `astro_public.settings`

Дефолты лежат в `config/install/astro_public.settings.yml`, схема - в `config/schema/astro_public.schema.yml`.

- Магазин: `shop_base_url` (`https://www.book2024.tf.ru/`), `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `offer_url` (`/offer`), `privacy_url` (`/privacy`).
- Комплект `package`: `enabled`, `title`, `description`, `price`, `sku`, `status` (`predzakaz` / `v_prodazhe` / `net_dannyh`), `url`. Пустой `url` = fallback на `shop_base_url`.
- «Читать»: `read_intro`, `read_quotes` (список `{text, source}`), `read_cta_label`.
- Тексты страниц: `read_page`, `read_empty`, `shop_page`, `shop_empty` (заголовки, подписи, шаги, FAQ, пустые состояния). Форма редактирует основные поля (магазин, UTM, комплект, «Читать»); тексты страниц можно переопределять через конфиг/JSON.
- `read_page.excerpts_pending_title`/`excerpts_pending_note`/`excerpt_eyebrow` и `read_page.card_labels.read` (подпись ссылки «Читать на сайте») используются и в пустом состоянии блока «Отрывок» на странице книги, чтобы формулировки не расходились с `/read`. Если ключа `card_labels.read` в конфиге нет, подставляется «Читать на сайте».

### UTM и ссылки

- Внутренние ссылки строятся через `Url::fromRoute()`, `Url::fromUserInput()`, `path()`, `base_path` - учитывают base path `/tf/`.
- UTM добавляется только к внешним `http(s)`-ссылкам. `utm_source`, `utm_medium`, `utm_campaign` берутся из настроек; `utm_content` = `book1` / `book2` для карточек книг, `package` для комплекта; настройка `utm_content` (`shop`) используется для общих и запасных ссылок («Открыть магазин»).
- Существующие query-параметры ссылки сохраняются; UTM-параметры перезаписываются без дублей. Внутренние пути и `mailto:` не меняются.
- Внешние ссылки получают `target="_blank" rel="noopener noreferrer"`.
- Если у книги не заполнен `field_shop_link`: показывается «Ссылка уточняется» (текст из `shop_empty.no_link`), а кнопкой - «Открыть магазин» на `shop_base_url` (если он задан) или ссылка на `/contacts` (если страница опубликована). Если нет ничего - кнопки нет, только честный текст.
- Если цена пуста - «Цена уточняется», статус пуст - «Статус уточняется», SKU пуст - строка артикула не выводится.
- Оферта и политика выводятся, только если ссылки заданы в настройках; пустые значения не превращаются в ссылки-заглушки.

## Встраивание `[astro_embed]`

Фильтр `astro_embed` (`Drupal\astro_public\Plugin\Filter\AstroEmbed`, тип `TYPE_TRANSFORM_IRREVERSIBLE`, вес по умолчанию 100) вставляет опубликованный узел `poll`, `contest` или `quiz`:

```
[astro_embed type="poll" id="31"]
```

- Допускаются одинарные/двойные кавычки, произвольный порядок атрибутов, лишние пробелы, регистр не важен.
- Узел должен существовать, быть опубликованным и иметь нужный тип; дополнительно проверяется доступ `view`.
- Рендерится в полном виде (`view mode = full`) внутри `.ast-embed.ast-embed--{type}`.
- Внутри `<code>`, `<pre>`, `<script>`, `<style>` короткий код не обрабатывается.
- Если код занимает весь абзац, абзац заменяется целиком (блочная разметка не попадает внутрь `<p>`).
- При ошибке/недоступности выводится заглушка `.ast-embed--unavailable`; страница не падает, причина пишется в лог `astro_public`.
- Кэш: в результат фильтра переносятся кэш-теги узла (`node:{id}`, `node_list:{bundle}`) и метаданные рендера; для ненайденного узла - `node_list:{bundle}` и `node:{id}`, чтобы страница пересобралась после публикации. Библиотека `astro_public/embed` подключается только при наличии встраиваний.
- В формате `filtered_html` фильтр должен идти после `filter_html` (вес 100) и после `filter_htmlcorrector`: иначе ограничитель HTML вырежет разметку встроенного узла.
- Пример кода и правила есть в описании фильтра и в `tips()` (длинная и короткая версии).

## Данные и поля

- Книги (`book`): `field_cover`, `field_annotation`, `field_age_rating`, `field_characteristics`, `field_price`, `field_sku`, `field_status`, `field_shop_link`, `field_excerpt`, `field_gallery`, `field_author`, `field_comments`.
- Автор (`author`): `field_events` (entity reference на `event`, multiple) - секция «Встречи и события»; если поля нет или оно пусто, секция скрыта.
- Page (`page`): `field_body`; eyebrow и навигация определяются по алиасу (`/help`, `/rules`, `/terms`, `/privacy`, `/offer`, `/contacts`). Абзац вида `<p><strong>Черновик.</strong>` включает плашку `.ast-doc--draft`.
- Комментарии: если `field_comments` скрыто в display, модуль собирает его форматером `comment_default` (шаблон берёт `content.field_comments`, иначе `astro_comments`). Видимый заголовок секции: «Отзывы» на книге и «Комментарии» на авторе; он показывается, только когда для текущего пользователя есть что показать (есть доступные комментарии или форма), через `PublicContentBuilder::commentsVisible()` и контекст кэша `user.permissions`. Штатный английский заголовок формы «Add new comment» внутри секции скрыт, чтобы не дублировать «Отзывы»/«Комментарии».
- Отрывок на странице книги (`field_excerpt`): если поле пустое, вместо скрытия выводится честная карточка `.ast-node__excerpt--pending` с eyebrow «Отрывок», текстом «Отрывок готовится» (из `read_page.excerpts_pending_*`) и ссылкой на `/read`; текст отрывка не выдумывается.
- Блок «Вселенная» на странице книги: 3 опубликованные точки `universe_point` (сортировка по дате создания и nid).
- Связанные материалы на странице книги: статьи, у которых `field_related` ссылается на книгу; новости автора книги (`field_news`); материалы точек вселенной из блока «Вселенная». Только опубликованные, без дублей, максимум 3.

Данные готовит `PublicContentBuilder` (`astro_public.content`); ссылки и UTM - `LinkBuilder` (`astro_public.links`).

## Шаблоны и стили

- `templates/astro-public-read.html.twig` + `css/read.css`
- `templates/astro-public-shop.html.twig` + `css/shop.css`
- `css/book.css`, `css/author.css`, `css/page.css`, `css/embed.css` - для `node--book`, `node--author`, `node--page` и встраиваний.
- Тема: `templates/node/node--book.html.twig`, `node--author.html.twig`, `node--page.html.twig`. Шаринг подключается через `{% include ['share.html.twig', '@astro/templates/share.html.twig'] %}`: первый вариант работает после регистрации хука `share` в `astro_events_theme()`, второй - страховка через namespace темы, если хук ещё не зарегистрирован (проверено на живом Drupal: без него bare-include падает с `LoaderError`).
- `node--poll.html.twig`: варианты ответа берутся из `node.field_poll_options` (строка поля), а не из `content.field_poll_options`; перебор render-массива в Twig печатал `#object` (Node) и ронял полный вид опроса, а с ним и `[astro_embed type="poll"]`.

## Проверка

- `php -l` всех PHP-файлов модуля; YAML-конфиги и схема - парсером YAML, ключи config/install сверены со схемой.
- Twig-шаблоны - парсер Twig и рендер с мок-данными (включая пустые состояния).
- Логика фильтра `astro_embed` и ссылок/UTM - отдельными стендами на заглушках Drupal API (23/23 проверок фильтра; ссылки/UTM - 27/30, два расхождения только из-за заглушек `mailto:`/парсера URL, третье - заведомо битый вход, который отсекает валидация формы).
- Живой стенд Drupal 11.5 + SQLite (копия сайта, `config/sync`, без VDS): `/read`, `/shop`, книги (с `field_shop_link` и без), автор с `field_events`, page-ноды `/help`, `/contacts`, `/privacy`, `/offer`, `/rules`, `/terms`, форма `/admin/config/astro/public` (сохранение, валидация UTM и неполной цитаты), встраивание poll/quiz/contest, заглушка для неопубликованного и `<code>`, инвалидация кэша при сохранении книги/опроса. Все страницы отдают 200, по одному h1 (кроме страницы с несколькими встройками: полный вид встроенных узлов содержит их собственные h1).
- Скриншоты 1200 и 390 px: нет горизонтального переполнения и ошибок консоли; поправлены шапка `/shop`, карточки без обложки на всю ширину, ссылки-заголовки, плашка «Черновик» при обёртке поля.
- F-03: на книге с пустым `field_excerpt` выводится `.ast-node__excerpt--pending` с «Отрывок готовится» и ссылкой `/read` (проверено анонимом на 1200 и 390 px); на книге с заполненным отрывком блок остаётся прежним. Заголовки «Отзывы»/«Комментарии» видны под админом и скрыты у анонима (у него нет ни комментариев, ни формы); «Add new comment» не дублируется.
- На VDS: `drush en astro_public -y`, фильтр в `filtered_html` (вес 100, после `filter_html`/`filter_htmlcorrector`), проверка `/tf/read`, `/tf/shop`, книги, автора, page-нод, формы настроек и встраивания.
