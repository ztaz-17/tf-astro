# Astro Notify

Кастомный модуль центра уведомлений «астровитянка.рф», этап 1: сущность уведомления, сервис, список пользователя, отметки о прочтении и счётчик непрочитанных.

## Что внутри

- Контент-сущность `notification` (таблица `astro_notify_notification`): `uid`, `category`, `title`, `body` (`text_long`), `link`, `status` (1 — непрочитано, 0 — прочитано), `created`. Без ревизий и без bundle.
- Сервис `astro_notify.manager` (`Drupal\astro_notify\NotificationManager`).
- Контроллер и маршруты центра уведомлений:
  - `GET /user/{user}/notifications` — список: непрочитанные сначала, затем свежие сверху;
  - `POST /user/{user}/notifications/read/{notification}` — отметить одно прочитанным;
  - `POST /user/{user}/notifications/read-all` — отметить все прочитанными.
- Административный список `GET /admin/content/notifications` по праву `administer astro_notify`.
- Счётчик непрочитанных для шаблонов: переменная `unread_notifications_count` в `hook_preprocess_page()` и `hook_preprocess_user()`, а также блок `astro_notify_unread` (плагин `UnreadNotificationsBlock`), который можно разместить в любой области.
- Право `administer astro_notify` при установке выдаётся роли `administrator`.

## Сервис

```php
$manager = \Drupal::service('astro_notify.manager');

// Создать непрочитанное уведомление. Возвращает NotificationInterface.
$notification = $manager->create(
  42,
  'comment',
  'Новый комментарий к вашей теме',
  'Текст уведомления (необязательно)',
  '/node/12',
);

// Сколько непрочитанных уведомлений у пользователя.
$count = $manager->getUnreadCount(42);

// Отметить одно уведомление прочитанным (чужое не тронет).
$manager->markRead($notification, 42);

// Отметить все уведомления пользователя прочитанными.
$manager->markAllRead(42);
```

Категории: `system` (по умолчанию), `comment`, `forum`, `contest`, `achievement`, `game`. Неизвестная категория хранится и показывается как есть, подпись берётся из `NotificationInterface::CATEGORY_LABELS`, если известна.

## Доступ и безопасность

- Список и отметки доступны только владельцу (`user` маршрута совпадает с текущим пользователем) или пользователю с правом `administer astro_notify`.
- POST-маршруты защищены CSRF-токеном (`_csrf_token`), формы на странице содержат его в `action`.
- Отметить чужое уведомление нельзя: `markRead()` проверяет владельца, контроллер отдаёт 404 при несовпадении получателя.
- Заголовок и текст уведомления экранируются при выводе, ссылка строится через `Url::fromUserInput()`.

## Счётчик в шапке

Модуль отдаёт данные и блок, но не встраивает их в тему:

- в шаблонах страницы и профиля доступна переменная `unread_notifications_count` (для анонимов и чужого профиля — 0);
- блок `Счётчик непрочитанных уведомлений` (id плагина `astro_notify_unread`) показывает ссылку «Уведомления (N)» и виден только авторизованным; его можно поставить в область шапки через управление блоками.

## Установка и экспорт конфигурации

```bash
drush en astro_notify -y
drush cex -y
```

После включения в `config/sync` попадают `core.extension.yml` (модуль включён) и `user.role.administrator.yml` (право `administer astro_notify`). Собственной конфигурации у модуля нет.

## Этап 2+

Вызовы `create()` из событий (комментарии, форум, конкурсы, достижения) и email-рассылки в этот этап не входят. Для интеграции достаточно вызывать `astro_notify.manager::create()` из хуков или сервисов событий.
