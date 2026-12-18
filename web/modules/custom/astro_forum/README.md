# Astro Forum

Форум для сайта «астровитянка.рф»: категории и форумы, темы, ответы, поиск, статистика, правила, антифлуд и модерация тем. Ответы - обычные комментарии `astro_community` (лайки, подписки, жалобы и модерация комментариев остаются на его стороне).

На живом сайте форум наполнен: 30 тем, 181 сообщение, 13 пишущих участников-подростков (7 девушек и 6 парней), 334 лайка. Первая тема от 02.12.2026, последняя от 19.12.2026. Данные хранятся в БД и в Git не входят; скрипт наполнения и бэкап - вне репозитория. Гостю в теме виден статичный счётчик лайков, авторизованному - кнопка «Нравится».

## Маршруты

| Маршрут | Адрес | Доступ |
|---|---|---|
| `astro_forum.index` | `/forum` | всем |
| `astro_forum.forum` | `/forum/forum/{tid}` | всем; `tid` - термин словаря `forum_category` |
| `astro_forum.search` | `/forum/search` | всем; GET `q`, необязательный `forum`, `page` |
| `astro_forum.topic_move` | `/forum/topic/{node}/move` | `moderate forum` |
| `astro_forum.topic_action` | POST `/forum/topic/{node}/{action}` | `moderate forum` + CSRF; `action`: `pin`, `unpin`, `close`, `open`, `delete`, `restore` |
| `astro_forum.settings` | `/admin/config/astro/forum` | `administer site configuration` |

Формы темы и ответа живут на стандартных маршрутах `node.add`/`node.edit` и `/comment/reply/...`, но переоформлены модулем.

## Что делает модуль

- Индекс: категории, форумы, статистика, последние темы, участники, поиск, приглашение гостю.
- Форум: темы с закреплёнными сверху, сортировки `new`/`active`/`popular`, пагинация, участники.
- Поиск: по заголовку и тексту, подсветка `<mark class="ast-forum-mark">`, фильтр по форуму, пагинация, пустые состояния и ошибки.
- Тема: просмотры в таблице `astro_forum_topic_stats`, ответы, изображения темы и ответов, панель модератора, жалоба на тему, закрытая и скрытая тема, гость.
- Форма темы: обязательный форум, заголовок, текст, до 3 изображений (JPG/PNG/WebP, 5 МБ), капча, согласие с правилами, антифлуд, стоп-слова, ссылки, дубли. Настройки - в `astro_forum.settings`.
- Форма ответа: текст, до 3 изображений, согласие с правилами при первом ответе, премодерация из `astro_community`, закрытая тема блокирует ответы (кроме модераторов) и на уровне формы, и в `hook_entity_presave`.
- Модерация: закрепление, закрытие, скрытие/восстановление, перенос; записи в `astro_moderation_log` с `target_type = forum_topic` и действиями `forum_topic_pinned/unpinned/closed/opened/moved/hidden/restored`.
- Уведомление автора темы о новом ответе через `astro_notify`, без дублей с `astro_community` (если автор подписан, ответ на его комментарий или упоминание уже покрыты сообществом).
- Хлебные крошки и заголовки страниц форума переопределяются в `astro_forum_preprocess_page_after` (подключается через `hook_theme_registry_alter`).

## Кэш страниц

Внутренний `page_cache` кэширует анонимные GET-ответы по тегам и не учитывает
`max-age`, поэтому страницы форума нельзя оставлять на его усмотрение. Для них
отключены и чтение, и запись page cache:

- `Drupal\astro_forum\PageCache\ForumPageCacheRequestPolicy` (тег
  `page_cache_request_policy`) срабатывает до маршрутизации и запрещает page
  cache для `/forum`, всех `/forum/...` (индекс, форумы, поиск, темы по ЧПУ,
  `/forum/topics`) и для `/node/{nid}` с материалом типа `forum_topic`;
  учитывает base path `/tf/` и языковой префикс `/en/`;
- в `astro_forum_preprocess_page_after()` дополнительно вызывается
  `page_cache_kill_switch`, чтобы страховочно не сохранять ответы в page cache
  и dynamic page cache.

В итоге гость получает `X-Drupal-Cache: UNCACHEABLE (request policy)` и
`Cache-Control: no-cache, private`, новые темы и ответы видны без `drush cr`,
а счётчик просмотров растёт на каждый анонимный просмотр.

## Права при установке

`astro_forum_install()` и `astro_forum_update_8002()` выдают права форума
(`report forum topics` - authenticated/moderator/administrator, `moderate forum`
- moderator/administrator) через сервис `user.permissions`. На уже включённых
сайтах после обновления кода нужно выполнить `drush updb -y` (или применить
роли из `config/sync`).

## Настройки

`/admin/config/astro/forum`: минимальная длина заголовка и текста, максимум ссылок, стоп-слова, лимит/окно антифлуда, окно дублей, капча, версия правил.

Капча и согласие с правилами:
- капча - простой пример на сложение, токен подписан `private_key`, срок 2 часа;
- согласие хранится в `user.data` (`astro_forum`, `rules_accepted`: `{version, accepted}`); при смене `rules_version` согласие спрашивается заново.

## Изображения

Поля `field_forum_images` (тема) и `field_comment_images` (ответ) создаются конфигом ops. Модуль проверяет расширение, размер (5 МБ), количество (3) и валидность картинки, подставляет русские сообщения. В формах отключён AJAX-сабмит комментариев `astro_community`: иначе не работают изображения и согласие; форма уходит обычным POST.

## Зависимости и конфиг

- Модуль зависит от `astro_community` и `astro_notify`; `astro_moderation` желателен (жалоба, журнал, права `moderate forum`, `report forum topics`), но модуль переживает его отсутствие.
- Нужны поля `field_forum_category` (обязательное), `field_forum_body`, `field_forum_images`, `field_forum_pinned`, `field_forum_closed`, `field_comment_images`, словарь `forum_category` и термины форумов (14 - категория, 15-17 - форумы).
- После включения модуля:
  - добавить `astro_forum.settings` в `config/sync` (из `config/install` или `drush cex`);
  - проверить, что в `user.role.authenticated.yml` есть `report forum topics`, в `user.role.moderator.yml` - `report forum topics` и `moderate forum` (иначе `drush cim` снимет права, выданные install-хуком);
  - для картинок до 5 МБ поднять PHP `upload_max_filesize` и `post_max_size` (минимум 8M/12M), `client_max_body_size` в nginx уже 64m.

## Проверка на стенде

Проверены HTTP-сценарии: индекс, форумы, сортировки, пагинация, поиск, создание/редактирование темы со всеми ошибками валидации, ответы с премодерацией, согласие с правилами, изображения, закрытая тема, модерация (pin/unpin/close/open/delete/restore/move) с журналом, настройки, 404, права и гости.

Отдельно проверен кэш на стенде с включённым `page_cache`: заголовки
`UNCACHEABLE (request policy)`, отсутствие записей форума в `cache_page`, новые
темы и ответы у гостя без `drush cr`, рост просмотров, скрытие/восстановление и
закрытие/открытие темы без устаревших страниц, при этом обычные материалы
(`/node/7`) по-прежнему получают `X-Drupal-Cache: HIT`.
