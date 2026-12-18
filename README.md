# астровитянка.рф

Репозиторий проекта сайта книжного проекта «Астровитянка».

Сайт работает под `https://астровитянка.рф/tf/`. Корень `/` отдаёт статическую заглушку с обратным счётчиком до запуска, `/tf/` открыт всем без пароля и без `auth_request`. Drupal-модуль `astro_gate` в коде оставлен, но отключён.

Карта реализации ТЗ по этапам, всем требованиям F-01…F-79 и T-01…T-19: [ROADMAP.md](ROADMAP.md).

## Структура

- `composer.json` / `composer.lock` - манифест Composer (Drupal 11 и зависимости).
- `config/sync/` - экспортированная конфигурация Drupal (источник истины): типы, поля, представления, форматы текста, настройки модулей, блоки меню и крошек.
- `web/` - Drupal root: `web/themes/custom/astro/` (тема), `web/modules/custom/` (кастомные модули). Ядро, contrib, vendor и файлы сайта в Git не входят.
- `web/themes/custom/astro/` - тема: дизайн-токены и компоненты, layout, шапка и мобильное меню (`nav.css`, `nav.js`), поиск, колокольчик, хлебные крошки, шаблоны node/page, брендированные 403/404/500, блок «Поделиться».
- `web/modules/custom/` - кастомные модули:
  - `astro_home` - главная `/home` из управляемых блоков и форма `/admin/config/astro/home`;
  - `astro_universe` - «Вселенная» `/universe`: карта точек, фильтры, списочный вид;
  - `astro_public` - «Читать» `/read`, «Магазин» `/shop`, блоки книги/автора/page, `[astro_embed]`, форма `/admin/config/astro/public`;
  - `astro_events` - ICS `/event/{nid}/ics` и общие ассеты блока «Поделиться»;
  - `astro_poll` - опросы: голосование, результаты, архив, экспорт CSV/XLSX;
  - `astro_community` - комментарии и реакции: ответы, лайки, упоминания, подписки, уведомления, антиспам;
  - `astro_moderation` - жалобы на комментарии, темы и работы, очереди, скрытие/восстановление, блокировка, журнал;
  - `astro_forum` - форум `/forum`: категории и форумы, темы, ответы, поиск, статистика, модерация тем;
  - `astro_contest` - конкурсы: заявки, голосование, жюри, итоги, «Мои заявки»;
  - `astro_points` - баллы, уровни, рейтинг и космический паспорт;
  - `astro_quiz` - квизы и подсчёт по архетипам;
  - `astro_notify` - уведомления и счётчик непрочитанных;
  - `astro_gate` - прежняя Drupal-заглушка, отключена (`astro_gate.settings enabled: 0`).
- `gate/` - статическая заглушка без пароля: `index.html` (счётчик до запуска), `settings.php` (дата запуска `launch_at`), `launch.php` (JSON с датой), `lib.php`, `500.html`, `assets/`; `enter.php` и `check.php` оставлены заглушками совместимости. На VDS синхронизируется в `/var/www/astro-gate/`.
- `deploy/` - `nginx-astrovityanka.conf` (заглушка на корне, открытый `/tf/`, ленивые CSS/JS-агрегаты, брендированная 500) и `astro-deploy.sh` (автодеплой).
- `mockups/` - прототипы страниц и интерфейсов.
- `assets/` - обложки, изображения и шрифты.

Рабочая документация (WORKPLAN, TECHNICAL_DECISIONS, STAGE4_*, CONTENT и т.п.) ведётся вне репозитория.

## Стек

- Drupal 11.5, PHP 8.5
- Nginx
- MariaDB
- Redis

Магазин внешний: book2024.tf.ru на Tilda. Витрина книг ведётся в Drupal, цены, SKU и статусы редактируются в админке, кнопки покупки и предзаказа ведут на Tilda с UTM-метками. Сайт оплату не принимает и заказы не хранит.

## Развёртывание и заглушка

- Рабочая инсталляция: `/var/www/astro` (Drupal root `/var/www/astro/web`); чистый клон репозитория: `/var/www/astro-REPO`.
- В Git хранится переносимая часть: composer-манифест, `config/sync`, тема, кастомные модули, `gate/`, `deploy/`. `vendor/`, `web/core/`, `web/modules/contrib/`, файлы сайта и локальные настройки (`settings.php`, `settings.local.php`) в Git не попадают.
- Автодеплой: push в `main` → GitHub webhook → `deploy/astro-deploy.sh` на VDS: `git fetch` и `git reset --hard origin/main` (чтобы переписанная история `main` тоже доезжала), rsync `config/sync`/темы/модулей/`gate/`, симлинк `tf`, `composer install`, `drush updb/cim/cr`. Конфигурация применяется через `drush cim`. Лог деплоя: `/var/log/astro-deploy.log`.
- Заглушка: `/` и всё вне `/tf/` отдаётся из `/var/www/astro-gate/` (в Git - `gate/`). Пароля и cookie больше нет, `/tf/` открыт всем. Дата запуска для счётчика задаётся в `gate/settings.php` (`launch_at`, ISO 8601 с часовым поясом), по умолчанию `2027-01-09T12:00:00+03:00`; для проверок можно переопределить переменной окружения `ASTRO_GATE_LAUNCH_AT`. Когда время вышло, плашка со счётчиком скрывается. Старый SHA256-хеш пароля остался в локальных настройках VDS (`settings.local.php`, ключ `astro_gate_hash`), но больше не читается.
- `/tf/` - симлинк `web/tf -> /var/www/astro/web`; Drupal определяет base path `/tf` по `SCRIPT_NAME` и генерирует ссылки и ассеты с `/tf/`. Внутренние ссылки в шаблонах и модулях строятся через `path()`, `Url::*`, `base_path`, без жёстких путей.
- Nginx: `/gate/launch` отдаёт JSON с датой запуска, `/gate/enter` уводит на `/tf/`, `/gate/assets/` - статика заглушки; `auth_request` для `/tf/` не используется; для статики под `/tf/` - `try_files $uri /tf/index.php?$query_string` (ленивые CSS/JS-агрегаты Drupal 11.5); `/tf` → 301 `/tf/`; `error_page 500 502 503 504 /500.html` отдаёт брендированную страницу с сохранением кода.
- При изменении конфигурации на VDS: `drush cex -y` и забрать `config/sync` в Git. Иначе следующий `drush cim` откатит изменение.
- Заглушку не снимать без решения владельца.

## Как проверить

Пароль для входа на сайт не нужен: заглушка открытая, `/tf/` доступен всем.

```bash
# 1. Корень отдаёт заглушку с обратным счётчиком (noindex)
curl -s https://астровитянка.рф/ | grep -oE '<title>[^<]*</title>|id="gate-countdown"[^>]*>[^<]*|Вход ограничен'

# 2. JSON с датой запуска для счётчика
curl -s https://астровитянка.рф/gate/launch

# 3. /tf/ открыт без пароля и cookie
curl -sI https://астровитянка.рф/tf/ | head -n 1
curl -sI https://астровитянка.рф/tf/home | head -n 1

# 4. Старая ссылка /gate/enter уводит на сайт
curl -sI https://астровитянка.рф/gate/enter | head -n 3

# 5. Страницы под /tf/
for path in home universe read shop help quiz/kto-ty-iz-astrovityanki; do
  curl -s -o /dev/null -w "$path: %{http_code}\n" "https://астровитянка.рф/tf/$path"
done

# 6. ICS события (опубликованное событие с датой)
curl -s -D - -o /dev/null https://астровитянка.рф/tf/event/27/ics | head -n 8
```

Ожидаемо: `/` - заглушка с `noindex`, счётчиком и кнопкой «Войти» на `/tf/`, без поля пароля; `/tf/...` - 200 без cookie; `/gate/launch` отдаёт JSON `launch_at`/`timestamp`; `/gate/enter` - 302 на `/tf/`; ссылки и ассеты на страницах начинаются с `/tf/`; `/deploy-webhook` доступен без заглушки. Административные формы: `/tf/admin/config/astro/home` и `/tf/admin/config/astro/public` (нужен вход с правом `administer site configuration`).

## Правила репозитория

- В репозитории только техническая реализация сайта «астровитянка.рф».
- Секреты, пароли, токены, ключи, файлы `.env` и дампы не коммитятся.
- В коде и сообщениях коммитов не должно быть сторонних служебных подписей и упоминаний.
- Каталоги `keys/`, `astro-site-local/` и `ВИЗУАЛ/` в Git не добавляются.
- Push в `main` запускает автодеплой на VDS; перед push изменения должны быть проверены локально/на стенде.
- `gate/settings.php` - единственное место, где задаётся дата запуска для счётчика на заглушке.

## Автодеплой

Сайт обновляется автоматически: push в `main` → GitHub webhook → VDS (git pull, rsync, composer install, drush updb/cim/cr). Скрипт - `deploy/astro-deploy.sh`, конфиг nginx - `deploy/nginx-astrovityanka.conf`.
