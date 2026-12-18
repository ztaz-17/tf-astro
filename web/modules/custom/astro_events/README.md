# Astro Events

Модуль событий: выгрузка события в календарь (ICS) и общие ассеты блока «Поделиться».

## Маршрут ICS

`GET /event/{node}/ics` (`astro_events.ics`) — файл `event-{nid}.ics`.

- Отдаётся только для опубликованного материала типа `event` с заполненным `field_datetime`. Неопубликованный узел, другой тип или отсутствие/поломка даты дают 404.
- Ответ: `Content-Type: text/calendar; charset=utf-8`, `Content-Disposition: attachment; filename="event-{nid}.ics"`.
- `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, у маршрута `no_cache: TRUE`; страничный кэш и браузер ответ не сохраняют.
- `DTSTART` берётся из `field_datetime`. Drupal хранит datetime-поля в UTC (`DateTimeItemInterface::STORAGE_TIMEZONE`), поэтому значение разбирается как UTC и выводится в формате `Ymd\THis\Z`. Время сайта — `Europe/Moscow`: при вводе через админку Drupal сам переводит 19:00 МСК в 16:00 UTC в хранилище.
- `SUMMARY` — заголовок узла, `DESCRIPTION` — очищенный от HTML текст `field_description`, `LOCATION` — `field_place`, `URL` — абсолютная ссылка на событие (с учётом base path `/tf/`).
- `UID` — `event-{nid}@{host}`, `DTSTAMP` — время генерации; строки разделены CRLF, длинные строки перенесены по 75 октетов (RFC 5545).
- Логика форматирования вынесена в `Drupal\astro_events\IcsFormatter` и не зависит от Drupal API; контроллер — `Drupal\astro_events\Controller\EventIcsController`.

## Шаринг

- Шаблон блока — `web/themes/custom/astro/templates/share.html.twig`. Хук `share` регистрируется в `astro_events_theme()`, поэтому короткий `{% include 'share.html.twig' %}` находит шаблон через theme registry. В `node--event` и `node--article` дополнительно стоит страховка `{% include ['share.html.twig', '@astro/templates/share.html.twig'] %}`: на случай, пока theme registry ещё не пересобран или модуль не включён.
- Переменные опциональные: `share_url` (абсолютный URL; по умолчанию `url('<current>', [], {'absolute': true})`), `share_title` (по умолчанию `node.label`, затем `label`), `share_text` (по умолчанию `share_title`), `share_label` (по умолчанию «Поделиться»).
- Блок компактный: подпись «Поделиться» и круглые кнопки-иконки 38px без видимых текстовых подписей. Доступность и подсказки — через `aria-label` и `title`; внешние ссылки VK, Telegram, WhatsApp и Одноклассники — обычные `<a target="_blank" rel="noopener noreferrer">`, работают без JS.
- Кнопка копирования скрыта в разметке и включается скриптом. Иконка копирования и галочка лежат в разметке рядом; JS не заменяет содержимое кнопки, а переключает класс `is-copied` (CSS показывает галочку) и меняет `aria-label`/`title` на «Скопировано» на 2 секунды.
- Библиотека `astro_events/share` (css/share.css, js/share.js) подключается хуком `hook_preprocess_page()` модуля, поэтому шаблон не вызывает `attach_library`, а книга/автор/точка карты/«Читать» получают её без правок своих шаблонов.
- `share.js` обрабатывает каждый `[data-ast-share]` независимо: копирует `share_text + ' ' + share_url` через Clipboard API, при отказе — через временную `textarea` и `execCommand('copy')`. Успех: статус «Ссылка скопирована» для скринридера и галочка на 2 секунды; ошибка: видимый статус с подсказкой скопировать URL из адресной строки.

## Подключение

Модуль включается через `drush en astro_events -y`. Зависимости: `datetime`, `node`, `text`. Конфигурации у модуля нет.
