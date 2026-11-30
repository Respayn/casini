#!/usr/bin/env bash
# Чистая выкладка origin/master на test.casini.ru (/var/www/casini).
# Базу и .env не трогает. Точечный накат веток сюда запрещён.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
APP_DIR="${APP_DIR:-/var/www/casini}"
BRANCH="${BRANCH:-master}"
MIN_FREE_MB="${MIN_FREE_MB:-800}"

echo "==> Проверка свободного места на staging"
ssh "${STAGING_HOST}" bash -s -- "${MIN_FREE_MB}" <<'REMOTE'
set -euo pipefail
MIN_FREE_MB="$1"
AVAIL_KB="$(df -Pk / | awk 'NR==2{print $4}')"
AVAIL_MB=$((AVAIL_KB / 1024))
echo "free=${AVAIL_MB}MB"
if (( AVAIL_MB < MIN_FREE_MB )); then
  echo "ERROR: мало места на диске (нужно >= ${MIN_FREE_MB}MB)" >&2
  exit 1
fi
REMOTE

echo "==> Локально: fetch + короткий SHA origin/${BRANCH}"
git -C "${ROOT_DIR}" fetch origin "${BRANCH}"
COMMIT="$(git -C "${ROOT_DIR}" rev-parse "origin/${BRANCH}")"
SHORT="$(git -C "${ROOT_DIR}" rev-parse --short "${COMMIT}")"
echo "commit=${COMMIT} short=${SHORT}"

echo "==> Сборка фронта локально"
(
  cd "${ROOT_DIR}"
  npm ci
  npm run build
)

echo "==> На сервере: clean checkout origin/${BRANCH}"
ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${BRANCH}" "${COMMIT}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
BRANCH="$2"
COMMIT="$3"
cd "${APP_DIR}"
# На staging часто fetch только master (+shallow) — тянем нужную ветку явно
git fetch origin "+refs/heads/${BRANCH}:refs/remotes/origin/${BRANCH}" "${COMMIT}"
# Сохраняем .env и storage; чистим tracked + untracked код
git reset --hard "${COMMIT}"
git clean -fd \
  -e .env \
  -e .env.bak-mail-20260716132103 \
  -e storage \
  -e vendor \
  -e node_modules \
  -e public/build \
  -e .config
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
sudo -u www-data php artisan migrate --force
REMOTE

echo "==> Выкладка public/build"
rsync -az --delete "${ROOT_DIR}/public/build/" "${STAGING_HOST}:${APP_DIR}/public/build/"

echo "==> Запись версии и права"
ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${COMMIT}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
COMMIT="$2"
cd "${APP_DIR}"
mkdir -p storage/app
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
bash scripts/staging-fix-permissions.sh --clear || {
  # скрипт может отсутствовать до sync; делаем минимум
  chown -R www-data:www-data storage bootstrap/cache
  sudo -u www-data php artisan optimize:clear || true
}
REMOTE

# Локальный fix-permissions тоже есть в репо - на сервере после reset он уже из master
scp -q "${ROOT_DIR}/scripts/staging-fix-permissions.sh" "${STAGING_HOST}:${APP_DIR}/scripts/" || true
ssh "${STAGING_HOST}" "cd ${APP_DIR} && bash scripts/staging-fix-permissions.sh --clear"

echo "==> Smoke"
ssh "${STAGING_HOST}" "cd ${APP_DIR} && bash scripts/staging-smoke.sh"

echo "OK: https://test.casini.ru на ${SHORT}"
