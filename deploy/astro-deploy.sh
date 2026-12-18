#!/usr/bin/env bash
# Автодеплой сайта астровитянка.рф из GitHub через webhook.
set -uo pipefail

export HOME=/root
export COMPOSER_HOME=/root/.composer

REPO=/var/www/astro-REPO
SITE=/var/www/astro
GATE=/var/www/astro-gate
LOCK=/tmp/astro-deploy.lock

if [ -f "$LOCK" ]; then
  exit 0
fi
trap "rm -f $LOCK" EXIT
touch "$LOCK"

cd "$REPO" || exit 1

BEFORE=$(git rev-parse HEAD)
git fetch -q origin main || exit 1
AFTER=$(git rev-parse origin/main)

if [ "$BEFORE" = "$AFTER" ]; then
  exit 0
fi

echo "[deploy] новые коммиты: $BEFORE -> $AFTER"
# Reset, а не ff-only: история main может быть переписана (squash/amend),
# тогда новый коммит не является потомком прежнего HEAD.
git reset --hard -q origin/main || exit 1

cp "$REPO/composer.json" "$SITE/composer.json"
cp "$REPO/composer.lock" "$SITE/composer.lock"
rsync -a --delete "$REPO/config/sync/" "$SITE/config/sync/"
rsync -a --delete "$REPO/web/themes/custom/" "$SITE/web/themes/custom/"
rsync -a --delete "$REPO/web/modules/custom/" "$SITE/web/modules/custom/"

# Статическая заглушка на корне без пароля (вне Drupal).
mkdir -p "$GATE"
rsync -a --delete "$REPO/gate/" "$GATE/"
chown -R www-data:www-data "$GATE"

# Сайт отдаётся из подпапки /tf/: симлинк на web, чтобы Drupal сам
# определил base path /tf по SCRIPT_NAME.
ln -sfn "$SITE/web" "$SITE/web/tf"

chown -R www-data:www-data "$SITE/config/sync" "$SITE/web/themes/custom" "$SITE/web/modules/custom"

cd "$SITE" || exit 1
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-dev --quiet || exit 1
vendor/bin/drush updb -y --quiet
vendor/bin/drush cim -y --quiet
vendor/bin/drush cr --quiet

echo "[deploy] готово: $(git -C "$REPO" rev-parse --short HEAD)"
