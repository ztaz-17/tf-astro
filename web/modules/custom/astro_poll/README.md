# astro_poll — опросы сообщества

Модуль механики опросов для `node` типа `poll`: голосование, результаты,
даты, повторный голос, смена голоса, капча для гостей, экспорт CSV/XLSX,
настройки и страница опроса в теме.

## Что входит

- **Сущность `poll_vote`** (`src/Entity/PollVote.php`, таблица `astro_poll_vote`):
  `poll` (node:poll), `uid` (0 для гостя), `option_index`, `voter_key`
  (64), `ip_hash` (64), `created`. В multi-опросе на одного голосующего
  пишется по строке на каждый отмеченный вариант; `voter_key` и `uid` у них
  одинаковые.
- **`PollManager`** (`src/PollManager.php`, сервис `astro_poll.manager`):
  варианты (текст из `field_poll_options`, картинка из
  `field_poll_option_images` по той же дельте), состояние по датам
  `field_poll_start` / `field_poll_end`, результаты, сохранение голоса,
  cookie и IP-хеш, проверочный пример с HMAC, данные для экспорта.
- **Форма `PollVoteForm`** (`src/Form/PollVoteForm.php`): radio для `single`,
  checkbox для `multiple`, кнопка «Проголосовать» / «Изменить голос»,
  капча для гостя, обычный POST с редиректом 303 на страницу опроса.
  Работает и на странице опроса, и внутри `[astro_embed type="poll"]`
  (форма отправляется на канонический адрес опроса).
- **Экспорт** (`src/Controller/PollExportController.php`):
  `GET /admin/content/polls/{node}/export/{format}`, `format=csv|xlsx`,
  право `export astro_poll results`. CSV: UTF-8 BOM, `;`, заголовок
  «Вопрос;Вариант;Голоса;Процент», процент с одним знаком после запятой
  (`12,5%`). XLSX: минимальная книга SpreadsheetML (`ZipArchive`, без
  внешних зависимостей), один лист «Результаты».
- **Настройки** (`src/Form/PollSettingsForm.php`):
  `/admin/config/astro/polls`, право `administer site configuration`:
  `allow_change` (false), `anonymous_voting` (true),
  `anonymous_captcha` (true), `anonymous_by_ip` (true).
- **Тема**: `web/themes/custom/astro/templates/node/node--poll.html.twig`
  использует переменную `astro_poll` из `astro_poll_preprocess_node()`
  (модуль). Две служебные темы формы (`astro_poll_options`,
  `astro_poll_option`) лежат в `templates/` модуля.
- **Библиотека `astro_poll/poll`**: `css/poll.css` (секция POLL + EMBED из
  `STAGE5_DESIGN.md`), `js/poll.js` (защита от двойной отправки и плавное
  появление полос; без JS всё работает).

## Правила голосования

- Даты: пустое поле — без ограничения. Поле `datetime` с датой без времени:
  начало — 00:00:00 Europe/Moscow, окончание — 23:59:59 Europe/Moscow; если в
  значении есть время, оно считается UTC. На странице время выводится по
  Москве. До старта и после окончания форма скрыта; после окончания
  результаты видны всегда.
- Гость: голос узнаётся по cookie `astro_poll_<nid>` (32 hex-символа, путь `/`,
  `HttpOnly`, `Secure`, `SameSite=Lax`, срок годности год). Запасной признак,
  если cookie нет и включён `anonymous_by_ip`, — HMAC-хеш IP с солью сайта
  (сырой IP не хранится). С флагом `anonymous_by_ip` один голос без cookie
  блокируется по IP, поэтому при большом общем NAT его можно выключить.
- Авторизованный: голос узнаётся по `uid`; `voter_key = uid:<id>`. Если гость
  проголосовал с cookie, а потом вошёл, его гостевой голос тоже считается
  отданным (без двойного учёта); при `allow_change` он заменяется голосом
  аккаунта.
- Повтор без `allow_change` блокируется; с `allow_change` старые строки
  голосующего удаляются и пишутся новые.
- `total_voters` — число уникальных голосующих; процент варианта = голоса
  варианта / `total_voters` * 100. В multi-опросе сумма процентов может быть
  больше 100, это подписано в результатах.
- Видимость результатов: `field_poll_show_results` (до голосования), после
  голосования — всегда, при завершённом опросе — всегда. Если голосов ещё
  нет, показывается пустое состояние.
- Капча: простой пример «Проверка: сколько будет 4 + 3?», ответ проверяется по
  HMAC-подписанному токену с привязкой к `nid` и сроком 2 часа. Токен и
  пример сохраняются при перерисовке формы после ошибки, чтобы ответ
  относился к тому же вопросу. Поле доступно с клавиатуры, ошибки — текстом.
- Кэш: страница опроса, материал со встроенным опросом и листинг с teaser
  опроса отключают страничный кэш через `page_cache_kill_switch` (гостевое
  состояние зависит от cookie, а Internal Page Cache игнорирует `max-age`).
  Узел опроса дополнительно имеет `max-age 0`, контексты `user`/`session` и
  теги `poll_vote_list`, `node:<nid>`, `config:astro_poll.settings`.

## Что нужно сделать при включении (ops)

1. Включить модуль `astro_poll` (`drush en astro_poll -y`). Установится
   `astro_poll.settings` из `config/install`; сделать `drush cex -y` и забрать
   `config/sync/astro_poll.settings.yml` в Git.
2. Выдать право `export astro_poll results` ролям moderator, editor,
   administrator (и при необходимости другим) — ссылки на экспорт видны
   только с этим правом.
3. Поле `field_poll_option_images` (image, multiple) и его display уже
   добавлены в конфиг ops; модуль работает и без поля (тогда картинок нет).
4. Views: `/polls` не ломается; display `page_archive` на `/polls/archive`
   добавляет ops. Ссылка «Архив опросов» на странице опроса появляется
   автоматически, когда маршрут `view.polls.page_archive` существует; до
   этого остаётся ссылка на `/polls`.
5. Для локального HTTP-стенда (не HTTPS) можно выключить `Secure` у cookie
   настройкой в `settings.local.php`:
   `$settings['astro_poll_secure_cookie'] = FALSE;`. На VDS (HTTPS) ничего
   задавать не нужно: cookie уходит с `Secure`.
6. После деплоя — `drush cr` (автодеплой делает `cim`/`cr`).

## Проверка

- `php -l` по всем файлам модуля, YAML-парсинг всех `*.yml`,
  `drush twig:compile` (включая `node--poll.html.twig` и шаблоны вариантов).
- Сценарии на локальном стенде: гость с капчей и cookie; неверная капча,
  пустой ответ, подменённый вариант; повторный голос; multi с 0 и 2
  вариантами; `allow_change` с заменой строк; гость → вход; авторизованный
  голос; даты до старта/после окончания; пустой опрос; опрос с картинками;
  встроенный опрос и два опроса на одной странице; экспорт CSV/XLSX (в том
  числе пустой опрос), 403 без права, 404 для неопубликованного/не-опроса;
  форма настроек и права; страничный кэш не отдаёт чужое состояние.
