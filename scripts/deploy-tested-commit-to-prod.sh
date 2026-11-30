#!/usr/bin/env bash
# Выкладывает на casini.ru ровно тот коммит, что записан на test.casini.ru.
# Базу, .env и storage прода не копирует.
# Запускать только после явной команды выложить на прод.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
PROD_HOST="${PROD_HOST:-root@91.226.83.185}"
STAGING_APP_DIR="${STAGING_APP_DIR:-/var/www/casini}"
# NetAngels VDS: сайт в /home/c3718/casini.ru/www (не /var/www/casini)
PROD_APP_DIR="${PROD_APP_DIR:-/home/c3718/casini.ru/www}"
PROD_WEB_USER="${PROD_WEB_USER:-c3718}"
# CLI по умолчанию на VDS = 8.0; для artisan/composer нужен 8.2+
PROD_PHP="${PROD_PHP:-/usr/bin/php8.3}"
PROD_PHP_INI="${PROD_PHP_INI:-/home/c3718/etc/php/php.ini}"

echo "==> Читаем коммит с test.casini.ru"
COMMIT="$(ssh "${STAGING_HOST}" "tr -d '[:space:]' < ${STAGING_APP_DIR}/storage/app/deploy-commit.txt")"
if [[ ! "${COMMIT}" =~ ^[0-9a-f]{7,40}$ ]]; then
  echo "ERROR: некорректный deploy-commit на тесте: '${COMMIT}'" >&2
  exit 1
fi
SHORT="${COMMIT:0:7}"
echo "tested commit=${COMMIT}"
echo "PROD_APP_DIR=${PROD_APP_DIR}"

echo "==> Проверка PHP CLI на проде (нужен 8.2+)"
ssh "${PROD_HOST}" bash -s -- "${PROD_PHP}" "${PROD_PHP_INI}" <<'REMOTE'
set -euo pipefail
PROD_PHP="$1"
PROD_PHP_INI="$2"
if [[ ! -x "${PROD_PHP}" ]]; then
  echo "ERROR: нет ${PROD_PHP}" >&2
  exit 2
fi
if [[ ! -f "${PROD_PHP_INI}" ]]; then
  echo "ERROR: нет ${PROD_PHP_INI}" >&2
  exit 2
fi
"${PROD_PHP}" -c "${PROD_PHP_INI}" -r 'echo "php=".PHP_VERSION."\n"; exit(version_compare(PHP_VERSION, "8.2.0", "<") ? 2 : 0);'
REMOTE

echo "==> Локально: fetch commit + build"
git -C "${ROOT_DIR}" fetch origin
git -C "${ROOT_DIR}" cat-file -e "${COMMIT}^{commit}"
CURRENT_BRANCH="$(git -C "${ROOT_DIR}" rev-parse --abbrev-ref HEAD)"
(
  cd "${ROOT_DIR}"
  git checkout "${COMMIT}"
  npm ci
  npm run build
)

echo "==> На проде: checkout ${SHORT}"
ssh "${PROD_HOST}" bash -s -- "${PROD_APP_DIR}" "${COMMIT}" "${PROD_WEB_USER}" "${PROD_PHP}" "${PROD_PHP_INI}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
COMMIT="$2"
WEB_USER="$3"
PROD_PHP="$4"
PROD_PHP_INI="$5"
PHP=("${PROD_PHP}" -c "${PROD_PHP_INI}")

git config --global --add safe.directory "${APP_DIR}" || true
cd "${APP_DIR}"

# Тянем конкретный коммит (на VDS fetch может быть узким)
git fetch origin "${COMMIT}"
git reset --hard "${COMMIT}"
git clean -fd \
  -e .env \
  -e .env.bak-mail-20260716132103 \
  -e storage \
  -e vendor \
  -e node_modules \
  -e public/build \
  -e public/fonts

COMPOSER_ALLOW_SUPERUSER=1 "${PHP[@]}" "$(command -v composer)" install \
  --no-dev \
  --optimize-autoloader \
  --no-interaction

mkdir -p storage/app
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt

sudo -u "${WEB_USER}" "${PHP[@]}" artisan migrate --force
sudo -u "${WEB_USER}" "${PHP[@]}" artisan optimize:clear || true

chown -R "${WEB_USER}:${WEB_USER}" storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;
REMOTE

echo "==> Выкладка public/build на прод"
rsync -az --delete "${ROOT_DIR}/public/build/" "${PROD_HOST}:${PROD_APP_DIR}/public/build/"
ssh "${PROD_HOST}" "chown -R ${PROD_WEB_USER}:${PROD_WEB_USER} ${PROD_APP_DIR}/public/build"

echo "==> Smoke login page"
curl -fsS -o /dev/null -w "login_http=%{http_code}\n" "https://casini.ru/login"
COMMIT_SHOWN="$(curl -fsS https://casini.ru/login | grep -oE '[0-9a-f]{7}' | tail -1 || true)"
echo "badge_guess=${COMMIT_SHOWN}"

git -C "${ROOT_DIR}" checkout "${CURRENT_BRANCH}" >/dev/null 2>&1 || true

echo "OK: https://casini.ru на ${SHORT}"
