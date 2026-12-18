# Astro Moderation

Кастомный модуль модерации «астровитянка.рф»: жалобы на комментарии, темы форума и работы конкурсов, очереди модераторов, скрытие/восстановление/дисквалификация, блокировка авторов и журнал действий. Этапы 5A, 5B, 5C.

## Что внутри

- Контент-сущность `comment_report` (таблица `astro_moderation_report`): `comment` (entity_reference comment), `uid` (заявитель), `reason` (код причины), `details` (пояснение заявителя, необязательно), `status` (`new` / `resolved` / `rejected`), `created`, `moderator` (user, необязательно), `resolution_note` (решение модератора). Без ревизий и без bundle.
- Контент-сущность `forum_report` (таблица `astro_moderation_forum_report`): `node` (entity_reference node:forum_topic), `uid` (заявитель), `reason`, `note` (пояснение, для «Другое» обязательно), `status` (`new`/`resolved`/`rejected`), `created`, `moderator`, `resolution_note`.
- Контент-сущность `contest_report` (таблица `astro_moderation_contest_report`): `entry` (entity_reference node:contest_entry), `uid`, `reason`, `note`, `status`, `created`, `moderator`, `resolution_note`.
- Контент-сущность `moderation_log` (таблица `astro_moderation_log`): `uid` (модератор), `action` (`comment_hidden`, `comment_restored`, `report_rejected`, `forum_topic_hidden`, `forum_topic_restored`, `forum_report_rejected`, `user_blocked`, а также `forum_topic_pinned`/`unpinned`/`closed`/`opened`/`moved` от `astro_forum`; `contest_entry_published`/`rejected`/`disqualified`/`contest_report_rejected`/`contest_results_published`/`contest_vote_changed`/`contest_vote_annulled`), `target_type` (`comment`, `comment_report`, `forum_topic`, `forum_report`, `contest_entry`, `contest_report`, `contest`, `user`), `target_id`, `reason`, `created`.
- Сервис `astro_moderation.manager` (`Drupal\astro_moderation\ModerationManager`): создание жалоб, проверка дублей, скрытие/восстановление/отклонение, запись журнала, уведомления автору комментария через `astro_notify` (если модуль включён).
- Форма жалобы `/comment/{comment}/report` (`ReportCommentForm`), `/forum/topic/{node}/report` (`ReportForumTopicForm`) и `/contests/work/{node}/report` (`ReportContestEntryForm`).
- Блокировка автора из очередей: `/admin/community/users/{user}/block` (`BlockUserForm`).
- Очереди жалоб: `/admin/community/reports` (`reports`), `/admin/community/forum-reports` (`forumReports`), `/admin/community/contest-reports` (`contestReports`).
- Журнал `/admin/community/moderation-log` (`ModerationController::log`).
- Формы решений по комментариям: скрыть (`.../{comment_report}/hide`), отклонить (`.../reject`), восстановить (`.../restore`); по темам: `/admin/community/forum-reports/{forum_report}/hide|reject|restore`; по работам: `/admin/community/contest-reports/{contest_report}/hide|disqualify|reject|restore`.
- Свои Twig-шаблоны (`templates/astro-moderation-reports.html.twig`, `templates/astro-moderation-forum-reports.html.twig`, `templates/astro-moderation-contest-reports.html.twig`, `templates/astro-moderation-log.html.twig`) и стили `css/astro-moderation.css` (библиотека `astro_moderation/moderation`).

## Маршруты

| Метод | Путь | Назначение | Доступ |
|---|---|---|---|
| GET/POST | `/comment/{comment}/report` | Форма жалобы на комментарий | право `report comments`, материал доступен; для скрытого/своего/удалённого комментария форма показывает сообщение |
| GET/POST | `/forum/topic/{node}/report` | Форма жалобы на тему форума | право `report forum topics`; для скрытой/своей/удалённой темы форма показывает сообщение |
| GET/POST | `/contests/work/{node}/report` | Форма жалобы на работу конкурса | право `report contest entries`; для своей/скрытой/дисквалифицированной работы форма показывает сообщение |
| GET | `/admin/community/reports` | Очередь жалоб на комментарии, фильтр `?status=all\|new\|resolved\|rejected`, действия | право `moderate comments` |
| GET | `/admin/community/forum-reports` | Очередь жалоб на темы, фильтр `?status=all\|new\|resolved\|rejected`, действия | право `moderate forum` |
| GET | `/admin/community/contest-reports` | Очередь жалоб на работы конкурсов, фильтр `?status=all\|new\|resolved\|rejected`, действия | право `moderate contests` (объявляет `astro_contest`) |
| GET/POST | `/admin/community/users/{user}/block` | Блокировка автора (подтверждение, `?source=comments\|forum\|contest`) | `moderate comments`, `moderate forum` или `moderate contests`; нельзя блокировать администраторов и себя |
| GET | `/admin/community/moderation-log` | Журнал модерации | право `moderate comments` |
| GET/POST | `/admin/community/reports/{comment_report}/hide` | Скрыть комментарий с обязательной причиной | право `moderate comments` |
| GET/POST | `/admin/community/reports/{comment_report}/reject` | Отклонить жалобу (комментарий не трогаем) | право `moderate comments` |
| GET/POST | `/admin/community/reports/{comment_report}/restore` | Восстановить скрытый комментарий | право `moderate comments` |
| GET/POST | `/admin/community/forum-reports/{forum_report}/hide` | Скрыть тему (unpublish, status 0) с обязательной причиной | право `moderate forum` |
| GET/POST | `/admin/community/forum-reports/{forum_report}/reject` | Отклонить жалобу на тему | право `moderate forum` |
| GET/POST | `/admin/community/forum-reports/{forum_report}/restore` | Восстановить тему (publish, status 1) | право `moderate forum` |
| GET/POST | `/admin/community/contest-reports/{contest_report}/hide` | Скрыть работу (`field_entry_status = rejected`) с обязательной причиной | право `moderate contests` |
| GET/POST | `/admin/community/contest-reports/{contest_report}/disqualify` | Дисквалифицировать работу (`field_entry_status = disqualified`) с обязательной причиной | право `moderate contests` |
| GET/POST | `/admin/community/contest-reports/{contest_report}/reject` | Отклонить жалобу на работу | право `moderate contests` |
| GET/POST | `/admin/community/contest-reports/{contest_report}/restore` | Восстановить работу (`field_entry_status = published`) | право `moderate contests` |

Все административные маршруты помечены `_admin_route: TRUE` (идут в admin-теме и получают админ-контекст), используют формы Drupal (CSRF-токен, POST) и `Url`/`path()`, поэтому работают под base path `/tf/`.

## Права

- `report comments` — отправлять жалобы. При установке выдаётся роли `authenticated` (значит, всем авторизованным, включая editor/moderator/administrator).
- `moderate comments` — очередь, действия, журнал по комментариям и блокировка авторов. Выдаётся `moderator` и `administrator`.
- `report forum topics` — отправлять жалобы на темы форума. Выдаётся `authenticated`.
- `moderate forum` — очередь жалоб на темы, скрытие/восстановление тем, блокировка авторов. Выдаётся `moderator` и `administrator`.
- `report contest entries` — отправлять жалобы на работы конкурсов. Выдаётся `authenticated`.
- `moderate contests` — объявляет `astro_contest` (не `astro_moderation`); используется очередью жалоб на работы, действиями и маршрутом блокировки.

Права выдаёт `astro_moderation_install()` (и `astro_moderation_update_8001()` для 5B, `astro_moderation_update_8002()` для 5C). После включения/обновления на стенде нужно `drush updb` и `drush cex`, чтобы права попали в `config/sync` (зона ops). `moderate contests` выдаёт `astro_contest`.

## Логика модерации

- **Жалоба.** Если `astro_community` установлен и комментарий мягко удалён, жалоба не создаётся. Причины и подписи синхронизированы с `stage5_data.json` (`moderation.reasons`): `spam` (Спам, реклама или подозрительные ссылки), `abuse` (Оскорбления, травля или угрозы), `hate` (Вражда по признаку), `personal_data` (Чужие персональные данные), `illegal` (Запрещённый контент), `off_topic` (Не по теме обсуждения), `other` (Другое). Для `other` пояснение обязательно; в остальных случаях необязательно, до 1000 символов. Одна новая жалоба от пользователя на комментарий: повторная отправка блокируется до решения модератора. На свой комментарий жаловаться нельзя; на скрытый комментарий жалоба не создаётся - форма показывает понятное сообщение. Маршрут при этом остаётся доступным (нужны только право `report comments` и доступ к материалу), чтобы вместо голой 403 показать текст.
- **Скрыть.** Комментарий получает `status = 0` (`setUnpublished()`). Жалоба и все остальные новые жалобы на этот комментарий становятся `resolved`, в них пишутся модератор и причина. В `moderation_log` добавляется `comment_hidden` с `target_type=comment`, `target_id=cid` и причиной. Автору комментария уходит уведомление в `astro_notify` (категория `comment`, ссылка `/node/{nid}#comment-{cid}`): заголовок «Комментарий скрыт модератором», текст «Ваш комментарий к материалу «{node_title}» скрыт. Причина: {reason}.». Сообщение после действия: «Комментарий скрыт. Автору отправлено уведомление.».
- **Восстановить.** Комментарий получает `status = 1`. Жалоба со статусом `new`/`resolved` становится `resolved`; уже отклонённая жалоба остаётся `rejected` (её решение не переписываем). В журнал пишется `comment_restored` с причиной (по умолчанию «Восстановление комментария»). Автор получает уведомление: заголовок «Комментарий восстановлен», текст «Ваш комментарий к материалу «{node_title}» снова виден в обсуждении.». Сообщение после действия: «Комментарий восстановлен. Автору отправлено уведомление.». В очереди «Восстановить» показывается для скрытого комментария по любой жалобе на него (включая отклонённую, если комментарий скрыт другой жалобой).
- **Отклонить.** Жалоба получает `status = rejected`, модератор и заметка; комментарий не меняется, уведомление не отправляется. В журнал пишется `report_rejected` с `target_type=comment_report`, `target_id=id жалобы` и заметкой. Отклонить можно только новую жалобу. Сообщение после действия: «Жалоба отклонена.». Повторное действие по закрытой жалобе недоступно: форма показывает «Эта жалоба уже закрыта. Обновите список.». Скрыть комментарий можно только по новой жалобе; после восстановления жалоба остаётся закрытой, кнопка «Скрыть» по ней не показывается.
- **Уведомления.** Если `astro_notify` не включён, `astro_moderation.manager` получает `NULL` в необязательном аргументе и просто не отправляет уведомления; ошибка уведомления не отменяет решение (пишется предупреждение в канал `astro_moderation`). Обязательные уведомления автору при скрытии и восстановлении реализованы. Опциональные уведомления заявителю (`reporter_resolved`/`reporter_rejected`) не отправляются. Настройки профиля получателя для этих уведомлений не проверяются (в профиле есть только переключатели ответов, упоминаний и подписок; уведомления о модерации считаются обязательными).
- **Журнал.** Страница `/admin/community/moderation-log` с фильтрами по действию (`?action=all|comment_hidden|comment_restored|report_rejected|forum_topic_hidden|forum_topic_restored|forum_report_rejected|user_blocked|forum_moderation`), счётчиками, постраничной навигацией (50 записей). Пустая причина выводится как «Без причины», удалённый модератор - «Пользователь удалён». Ссылки ведут на комментарий (`/node/{nid}#comment-{cid}`), жалобу (`#report-{id}`), тему (`/node/{nid}`) или профиль пользователя.
- **Конкурсы (5C).** Жалоба на работу: причины 7 ключей, `other` требует пояснения; своя/скрытая/дисквалифицированная/дубликат - понятные сообщения. Очередь `/admin/community/contest-reports`: «Скрыть работу» (`field_entry_status = rejected`, причина обязательна, только новая жалоба), «Дисквалифицировать» (`disqualified`, причина обязательна), «Отклонить жалобу» (только новая), «Восстановить работу» (`published`, если работа `rejected`/`disqualified`), «Заблокировать автора». Скрытие/дисквалификация закрывают остальные новые жалобы на работу; причина пишется в `resolution_note` и (если поле есть) в `field_reject_reason`; node.status не меняется (по ТЗ 5C видимость определяет `field_entry_status`). Журнал: `contest_entry_rejected`, `contest_entry_published`, `contest_entry_disqualified` (`target_type=contest_entry`), `contest_report_rejected` (`target_type=contest_report`); уведомления автору в `astro_notify` категории `contest` (ссылка `/node/{nid}`). Фильтры журнала: `contest_entries`, `contest_report_rejected`, `contest_results_published`, `contest_votes`; любой action-ключ также можно запросить напрямую (`?action=contest_entry_rejected`).
- **Форум (5B).** Жалоба на тему: причины те же 7 ключей, `other` требует пояснения; своя/скрытая/уже отмеченная тема - понятное сообщение. Очередь `/admin/community/forum-reports` с вкладками «Жалобы» / «Жалобы на темы» / «Журнал модерации»; действия «Скрыть тему» (unpublish, только по новой жалобе), «Отклонить жалобу» (только новая), «Восстановить тему» (если скрыта), «Заблокировать автора». Скрытие/восстановление пишут `forum_topic_hidden`/`forum_topic_restored` с `target_type=forum_topic`, `target_id=nid`; отклонение - `forum_report_rejected` с `target_type=forum_report`; уведомления автору темы идут в `astro_notify` (категория `forum`, ссылка `/node/{nid}`).
- **Блокировка автора.** Форма `/admin/community/users/{user}/block?source=comments|forum`: подтверждение, необязательная причина (пусто = «Блокировка модератором»), `user.status = 0` (`block()`), запись `user_blocked` с `target_type=user`, `target_id=uid`, уведомление автору (категория `system`). Нельзя блокировать администраторов (роль `administrator`, uid 1) и самого себя; уже заблокированный - сообщение. Кнопка «Заблокировать автора» есть в обеих очередях, если автор активен и блокируем.
- **Удалённые комментарии.** Если комментарий физически удалён, а жалоба осталась (например, отклонённая), очередь показывает «Комментарий удалён» без действий и не падает. Удалённый автор комментария показывается как «Пользователь удалён».

## Интеграция с astro_community

- Ссылку «Пожаловаться» в шаблоне комментария добавляет `astro_community`; модуль её не дублирует. Маршрут: `astro_moderation.report_comment` (path `/comment/{cid}/report`, параметр `comment`).
- Для проверки жалоб при мягком удалении: entity type `comment_report`, поле `comment` (cid), статусы `new`/`resolved`/`rejected`. `astro_community` считает активными только `new`/`resolved`; отклонённые жалобы не мешают удалению.
- Скрытие модератором — только `status = 0`; мягкое удаление автором делается отдельным механизмом `astro_community` (`astro_community_deleted_comment`) и не затрагивается восстановлением. При установленном `astro_community` модуль через необязательный сервис `@?astro_community.manager` проверяет `isDeleted()` и не принимает жалобу на мягко удалённый комментарий (сообщение «Комментарий уже удалён, жалоба не нужна.»).
- Стандартный список комментариев остаётся на `/admin/content/comment` (`comment.admin`); ссылка на него есть в очереди.

## Сервис

```php
$manager = \Drupal::service('astro_moderation.manager');

$manager->getReasonOptions();           // [код => подпись]
$manager->getReasonDescriptions();      // [код => описание]
$manager->isNoteRequired('other');      // true
$manager->getReasonLabel('spam');       // «Спам, реклама или подозрительные ссылки»
$manager->hasPendingReport($cid, $uid); // есть ли новая жалоба пользователя
$report = $manager->createReport($comment, $uid, 'spam', 'Текст пояснения'); // для 'other' пояснение обязательно
$manager->hideComment($report, 'Причина скрытия');
$manager->restoreComment($report, 'Причина восстановления');
$manager->rejectReport($report, 'Нарушения нет');
$manager->getCommentData($comment, 200); // данные для шаблонов/форм
```

## Установка

```bash
drush en astro_moderation -y
drush cex -y
```

Собственного конфига у модуля нет; при установке создаются таблицы сущностей и выдаются права ролям.

## Проверки

- `php -l` всех PHP-файлов модуля.
- YAML: `info.yml`, `routing.yml`, `services.yml`, `permissions.yml`, `links.*.yml`, `libraries.yml`.
- Twig: шаблоны проверены рендером на локальном стенде (очередь, журнал, формы).
- Сценарий: жалоба от пользователя → жалоба в очереди → скрытие (status 0) с причиной → восстановление (status 1) → отклонение жалобы; журнал и уведомления.
