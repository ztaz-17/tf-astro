# Astro Universe

Модуль раздела «Вселенная»: интерактивная карта точек `universe_point`, фильтры по типу и списочный вид.

## Маршрут

`GET /universe` - `astro_universe.page`, контроллер `UniverseController::page()`, право `access content`, заголовок страницы «Вселенная Астровитянки».

## Данные для шаблона

Контроллер выбирает опубликованные `universe_point` (по `nid`), не хардкодит список и отдаёт в `astro-universe-page.html.twig`:

- `points` - массив точек:
  - `id`, `title`, `description` (анонс чистым текстом до 180 символов), `map_label` (короткое имя для карты и подсказки);
  - `type_name` (название термина, например «Локация»), `type_key` (`location`, `hero`, `technology`, `science` или `term-{tid}`);
  - `x`, `y` - проценты от левого верхнего угла, клампятся в 6..94; `null`, если координата не заполнена;
  - `url` - постоянная ссылка узла (`$node->toUrl()->toString()`, учитывает алиас и base path);
  - `image_url`, `image_alt`, `has_coords`.
- `types` - фильтры «Все точки» + типы: `key`, `label`, `count`, `mapped_count`, `url` (`?type=...`).
  Подписи канонических чипов фиксированные, как в макете: «Локации», «Герои», «Технологии», «Наука»;
  тег у точки при этом берётся из названия термина. Для нестандартных терминов добавляется чип `term-{tid}`.
- `active_type`, `visible_count`, `mapped_visible_count`, `has_mapped_points`.
- `read_url`, `news_url` - ссылки пустого состояния (через `Url::fromUserInput()`, base-path aware).

Стартовое соответствие tid -> ключ: 1 - `location`, 2 - `hero`, 3 - `technology`, 4 - `science`; если tid другие, термин сопоставляется по названию.

`map_label` вычисляется из заголовка без отдельного поля: часть до двоеточия («Земля 2252: мир...» -> «Земля 2252»), а для заголовков-вопросов («Как физика помогает...: теория катастроф») - часть после двоеточия с заглавной буквы.

## Поведение

- Карта: точки позиционируются в процентах через CSS-переменные `--x`/`--y`; пин - ссылка на статью. Точки без координат на карту не попадают, но остаются в списке с пометкой «координаты уточняются».
- Фильтры - обычные ссылки `?type=...`. Сервер отдаёт все точки, а неподходящие прячет атрибутом `hidden`, поэтому фильтры и список работают без JavaScript.
- С JS (`js/universe.js`): клики по фильтрам переключают `hidden` на месте, обновляют `aria-current`, счётчик на карте, пустые состояния и адрес через `history.replaceState`; переключатель «Карта / Список» скрывает только карту.
- Пустые состояния: нет точек вообще - одно сообщение с действиями «Перейти в «Читать»», «Новости», «На главную»; нет точек под фильтром - сообщение и кнопка «Показать все точки»; нет координат - компактное сообщение вместо карты.
- Ссылки: карточки и пины ведут на страницу точки (`/universe/{alias}`); «Назад к карте» на странице точки - `Url::fromRoute('astro_universe.page')` (с запасным путём `base_path() . 'universe'`), итог `/tf/universe`.

## Кэш

Render-массив несёт теги `node_list`, `node_list:universe_point`, `taxonomy_term_list`, `taxonomy_term_list:universe_type`; контексты `languages:language_interface`, `url.query_args:type`, `user`; `max-age` - постоянный. Страница точки добавляет тег термина `taxonomy_term:{tid}`.

## Файлы

- `astro_universe.info.yml`, `astro_universe.routing.yml`, `astro_universe.libraries.yml`, `astro_universe.module`
- `src/Controller/UniverseController.php`, `src/UniverseTypes.php`
- `templates/astro-universe-page.html.twig`
- `css/universe.css`, `js/universe.js`
