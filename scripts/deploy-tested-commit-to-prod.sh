#!/usr/bin/env bash
# Выкладывает на casini.ru ровно тот коммит, что записан на test.casini.ru.
# Базу, .env и storage прода не копирует.
# Запускать только после явной команды выложить на прод.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
PROD_HOST="${PROD_HOST:-root@91.226.83.185}"
STAGING_APP_DIR="${STAGING_APP_DIR:-/var/www/casini}"
PROD_APP_DIR="${PROD_APP_DIR:-}"

echo "==> Читаем коммит с test.casini.ru"
COMMIT="$(ssh "${STAGING_HOST}" "tr -d '[:space:]' < ${STAGING_APP_DIR}/storage/app/deploy-commit.txt")"
if [[ ! "${COMMIT}" =~ ^[0-9a-f]{7,40}$ ]]; then
  echo "ERROR: некорректный deploy-commit на тесте: '${COMMIT}'" >&2
  exit 1
fi
SHORT="${COMMIT:0:7}"
echo "tested commit=${COMMIT}"

echo "==> Определяем каталог приложения на проде"
if [[ -z "${PROD_APP_DIR}" ]]; then
  PROD_APP_DIR="$(ssh "${PROD_HOST}" bash -s <<'REMOTE'
set -euo pipefail
if [[ -d /var/www/casini/.git ]]; then
  echo /var/www/casini
elif [[ -f /etc/nginx/sites-enabled/casini ]]; then
  root="$(awk '/root /{print $2}' /etc/nginx/sites-enabled/casini | head -1 | tr -d ';')"
  dirname "$(dirname "${root}")"
else
  echo /var/www/casini
fi
REMOTE
)"
fi
echo "PROD_APP_DIR=${PROD_APP_DIR}"

echo "==> Локально: fetch commit + build"
git -C "${ROOT_DIR}" fetch origin
git -C "${ROOT_DIR}" cat-file -e "${COMMIT}^{commit}"
(
  cd "${ROOT_DIR}"
  git checkout "${COMMIT}"
  npm ci
  npm run build
)

echo "==> На проде: checkout ${SHORT}"
ssh "${PROD_HOST}" bash -s -- "${PROD_APP_DIR}" "${COMMIT}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
COMMIT="$2"
cd "${APP_DIR}"
git fetch origin
git reset --hard "${COMMIT}"
git clean -fd \
  -e .env \
  -e .env.* \
  -e storage \
  -e vendor \
  -e node_modules \
  -e public/build
composer install --no-dev --optimize-autoloader --no-interaction
sudo -u www-data php artisan migrate --force
mkdir -p storage/app
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
REMOTE

echo "==> Выкладка public/build на прод"
rsync -az --delete "${ROOT_DIR}/public/build/" "${PROD_HOST}:${PROD_APP_DIR}/public/build/"

scp -q "${ROOT_DIR}/scripts/staging-fix-permissions.sh" "${PROD_HOST}:${PROD_APP_DIR}/scripts/" || true
ssh "${PROD_HOST}" "cd ${PROD_APP_DIR} && APP_DIR=${PROD_APP_DIR} bash scripts/staging-fix-permissions.sh --clear"

echo "==> Smoke login page"
curl -fsS -o /dev/null -w "login_http=%{http_code}\n" "https://casini.ru/login"

echo "OK: https://casini.ru на ${SHORT}"
echo "Вернитесь на рабочую ветку локально при необходимости (git checkout -)."
