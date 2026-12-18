# Astro Home — главная страница из управляемых блоков

Модуль отдаёт маршрут `/home` (`astro_home.front`) и настройки блоков главной.
Разметка, стили и скрипт живут внутри модуля; тема даёт только дизайн-систему и
классы `.ast-front-*` (библиотека `astro/frontpage`), которые модуль подключает
сам.

## Что делает

- Рендерит четыре блока: `hero`, `features` («Войди во вселенную»), `quiz`
  (квиз-баннер), `community` («Что происходит на станции»).
- Включает/выключает каждый блок, сортирует по `weight` (по возрастанию),
  скрывает блок вне диапазона `date_start`..`date_end` (даты сайта, формат
  `Y-m-d`, пусто — без ограничения).
- Тексты, ссылки, кнопки, мета-пары и обложки hero настраиваются в форме.
- `community` показывает последние опубликованные `forum_topic` (число задаёт
  `topics_count`, по умолчанию 4) и активный конкурс: `contest_nid = 0` —
  автоподбор последнего опубликованного `contest` со статусом `priem`;
  `contest_nid > 0` — только этот конкурс, если он опубликован, в статусе
  `priem` и доступен, иначе показывается пустое состояние конкурса. Пустые
  состояния предусмотрены для всех сочетаний «темы / конкурс».
- Обложки hero: загруженные в настройках (`image_1`, `image_2`), иначе обложки
  двух первых опубликованных книг (`field_cover`), иначе встроенные ассеты
  `assets/books/book1.webp` и `book2.webp`. Для обложек книг и ассетов
  проставляются `alt` и размеры; если картинок нет совсем, блок показывает
  планету и орбиту без блока книг.
- h1: если hero включён и у него есть заголовок, h1 рисует hero. Если hero
  выключен (или заголовок пуст), шаблон добавляет скрытый h1 «Астровитянка»;
  если выключены все блоки — показывает пустое состояние с h1 «Главная
  страница обновляется».

## Настройки

Конфиг `astro_home.settings` (устанавливается из
`config/install/astro_home.settings.yml`, схема —
`config/schema/astro_home.schema.yml`):

```
blocks:
  hero:       enabled, weight, date_start, date_end, eyebrow, title, subtitle, text,
              primary_label, primary_url, secondary_label, secondary_url,
              meta: [{value, label}] x3, image_1, image_2
  features:   enabled, weight, date_start, date_end, eyebrow, title, text,
              items: [{title, text, link_label, link_url}] x4
  quiz:       enabled, weight, date_start, date_end, eyebrow, title, text,
              button_label, url
  community:  enabled, weight, date_start, date_end, eyebrow, title, text,
              forum_url, topics_count, contest_nid, contest_label, contest_button_label
```

Тексты интерфейса, которых нет в схеме 5.1 (заголовок панели тем «Сейчас
обсуждают», ссылка «Все темы →», пустые состояния и подписи сроков конкурса),
захардкожены в `src/HomeBuilder.php` (`UI`) по `STAGE4_CONTENT.md` / `home.ui`
из `stage4_data.json`.

Форма: `/admin/config/astro/home`, право `administer site configuration`.
После сохранения — сообщение и редирект на форму. В форме есть:
- вертикальные вкладки по блокам, чекбокс включения, вес, даты публикации;
- загрузка обложек hero (PNG/GIF/JPG/JPEG/WebP, `public://astro_home/`);
- проверки: формат дат, диапазон дат, вес -100..100, ссылки (внутренний путь
  или `http(s)`/`mailto`/`tel`; якоря `#` и `javascript:` запрещены), парность
  «подпись/ссылка» у кнопок и карточек, обязательные заголовки включённых
  блоков, `topics_count` 1..10, существование/публикация/статус `priem` у
  закреплённого конкурса.

## Ссылки и `/tf/`

Все ссылки из настроек проходят через `Url::fromUserInput()` (внутренние пути),
внешние — через `Url::fromUri()`. Ссылки на узлы — через `Url::fromRoute()` /
`$node->toUrl()`. Готовые URL приходят в шаблон строками с учётом base path,
поэтому под `/tf/` работают без правок. Шаблоны не содержат `href="#"` и
жёстких путей.

Карточка паспорта: `link_url = /user`. Гостю ссылка подменяется на
`/user/login`, авторизованному — на `/user` (редирект в профиль). Это
единственная ссылка, зависящая от входа; она добавляет контекст
`user.roles:authenticated`.

## Кэш

Контроллер отдаёт `#cache`:
- теги: `config:astro_home.settings`, `node_list:forum_topic`,
  `node_list:contest`, `node_list:book` (+ теги, собранные при генерации URL);
- контексты: `url.site`, `languages:language_interface`, `user.permissions`,
  `user.node_grants:view`, `user.roles:authenticated` (по необходимости) и
  контексты сгенерированных ссылок;
- `max-age` 3600.

Относительное время тем («5 минут назад») может отставать в пределах часа;
`js/home.js` пересчитывает подписи на клиенте по `data-astro-home-time`, не
меняя серверный текст для браузеров без JS.

## Проверки

- `php -l` всех PHP-файлов модуля.
- YAML: `python3 -c "import yaml,..."` для всех `.yml`; ключи и типы
  `config/install/astro_home.settings.yml` сверены со схемой.
- Шаблоны: сбалансированные Twig-теги, нет `href="#"` и жёстких путей.
- На VDS после включения: `drush en astro_home -y`, `drush cr`, `curl` с cookie
  заглушки на `/tf/home` и `/tf/admin/config/astro/home`, сохранить форму,
  проверить порядок/выключение блоков и пустые состояния; `drush cex -y` и
  забрать `config/sync` (делает ops/оркестратор).

## Зависимости

`comment` (статистика комментариев тем), `datetime` и `datetime_range`
(`field_deadline` — диапазон), `file`, `image` (валидатор `FileIsImage`),
`node`, `system`, `user`.
