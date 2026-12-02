#!/usr/bin/env bash
# Выкладывает на casini.ru проверенный коммит с test (deploy-verified.json + архив фронта).
# Базу, .env и storage прода не копирует.
# Использование: bash scripts/deploy-tested-commit-to-prod.sh <full-sha>
# Запускать только после явной команды выложить на прод.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
PROD_HOST="${PROD_HOST:-root@91.226.83.185}"
STAGING_APP_DIR="${STAGING_APP_DIR:-/var/www/casini}"
PROD_APP_DIR="${PROD_APP_DIR:-/home/c3718/casini.ru/www}"
PROD_RELEASES_DIR="${PROD_RELEASES_DIR:-/home/c3718/casini.ru/releases}"
PROD_WEB_USER="${PROD_WEB_USER:-c3718}"
PROD_PHP="${PROD_PHP:-/usr/bin/php8.3}"
PROD_PHP_INI="${PROD_PHP_INI:-/home/c3718/etc/php/php.ini}"
BUILD_WT=""
LOCAL_ARTIFACT=""

cleanup() {
  if [[ -n "${BUILD_WT}" && -d "${BUILD_WT}" ]]; then
    git -C "${ROOT_DIR}" worktree remove --force "${BUILD_WT}" >/dev/null 2>&1 || rm -rf "${BUILD_WT}"
  fi
  if [[ -n "${LOCAL_ARTIFACT}" && -d "${LOCAL_ARTIFACT}" ]]; then
    rm -rf "${LOCAL_ARTIFACT}"
  fi
}
trap cleanup EXIT

COMMIT="${1:-}"
if [[ ! "${COMMIT}" =~ ^[0-9a-f]{40}$ ]]; then
  echo "Usage: $0 <full-40-char-sha-from-test-verified>" >&2
  exit 1
fi
SHORT="${COMMIT:0:7}"

echo "==> Проверка: ${COMMIT} есть в истории origin/master"
git -C "${ROOT_DIR}" fetch origin master
if ! git -C "${ROOT_DIR}" merge-base --is-ancestor "${COMMIT}" origin/master; then
  echo "ERROR: ${COMMIT} не является предком origin/master" >&2
  exit 1
fi

echo "==> Читаем deploy-verified.json с test"
LOCAL_ARTIFACT="$(mktemp -d "${TMPDIR:-/tmp}/casini-prod-artifact.XXXXXX")"
scp -q "${STAGING_HOST}:${STAGING_APP_DIR}/storage/app/deploy-verified.json" "${LOCAL_ARTIFACT}/deploy-verified.json"
VERIFIED_COMMIT="$(python3 - <<PY
import json
print(json.load(open("${LOCAL_ARTIFACT}/deploy-verified.json"))["commit"])
PY
)"
VERIFIED_SUM="$(python3 - <<PY
import json
print(json.load(open("${LOCAL_ARTIFACT}/deploy-verified.json"))["build_sha256"])
PY
)"
if [[ "${VERIFIED_COMMIT}" != "${COMMIT}" ]]; then
  echo "ERROR: на test verified=${VERIFIED_COMMIT}, запрошен ${COMMIT}" >&2
  exit 1
fi

echo "==> Скачиваем архив фронта ${SHORT}"
scp -q "${STAGING_HOST}:${STAGING_APP_DIR}/storage/app/deploy-artifacts/${COMMIT}.tar.gz" "${LOCAL_ARTIFACT}/build.tar.gz"
ACTUAL_SUM="$(shasum -a 256 "${LOCAL_ARTIFACT}/build.tar.gz" | awk '{print $1}')"
if [[ "${ACTUAL_SUM}" != "${VERIFIED_SUM}" ]]; then
  echo "ERROR: контрольная сумма архива не совпала" >&2
  echo "expected=${VERIFIED_SUM}" >&2
  echo "actual=${ACTUAL_SUM}" >&2
  exit 1
fi

echo "==> Проверка: этот SHA ещё не выложен и не подтверждён smoke на проде"
PROD_COMMIT="$(ssh "${PROD_HOST}" "if [[ -f ${PROD_APP_DIR}/storage/app/deploy-commit.txt ]]; then tr -d '[:space:]' < ${PROD_APP_DIR}/storage/app/deploy-commit.txt; fi" || true)"
PROD_VERIFIED="$(ssh "${PROD_HOST}" "if [[ -f ${PROD_APP_DIR}/storage/app/deploy-smoke-verified.txt ]]; then tr -d '[:space:]' < ${PROD_APP_DIR}/storage/app/deploy-smoke-verified.txt; fi" || true)"
if [[ "${PROD_COMMIT}" == "${COMMIT}" && "${PROD_VERIFIED}" == "${COMMIT}" ]]; then
  echo "ERROR: на проде уже ${SHORT} и smoke подтверждён, повторная выкладка того же коммита запрещена" >&2
  exit 1
fi
if [[ "${PROD_COMMIT}" == "${COMMIT}" ]]; then
  echo "WARN: на проде уже записан ${SHORT}, но smoke не подтверждён — повторяем выкладку и проверку"
fi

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

echo "==> Worktree кода ${SHORT} (без checkout рабочей копии)"
BUILD_WT="$(mktemp -d "${TMPDIR:-/tmp}/casini-prod-code.XXXXXX")"
git -C "${ROOT_DIR}" worktree add --detach "${BUILD_WT}" "${COMMIT}"

RELEASE_DIR="${PROD_RELEASES_DIR}/${COMMIT}"
echo "==> Готовим релиз на проде: ${RELEASE_DIR}"
ssh "${PROD_HOST}" "mkdir -p ${PROD_RELEASES_DIR}"
rsync -az --delete \
  --exclude '.env' \
  --exclude 'storage' \
  --exclude 'node_modules' \
  --exclude '.git' \
  --exclude 'public/build' \
  "${BUILD_WT}/" "${PROD_HOST}:${RELEASE_DIR}/"

ssh "${PROD_HOST}" "mkdir -p ${RELEASE_DIR}/public/build"
rsync -az "${LOCAL_ARTIFACT}/build.tar.gz" "${PROD_HOST}:${RELEASE_DIR}/build.tar.gz"
ssh "${PROD_HOST}" bash -s -- "${RELEASE_DIR}" "${PROD_APP_DIR}" "${COMMIT}" "${PROD_WEB_USER}" "${PROD_PHP}" "${PROD_PHP_INI}" <<'REMOTE'
set -euo pipefail
RELEASE_DIR="$1"
WWW_DIR="$2"
COMMIT="$3"
WEB_USER="$4"
PROD_PHP="$5"
PROD_PHP_INI="$6"
PHP=("${PROD_PHP}" -c "${PROD_PHP_INI}")

cd "${RELEASE_DIR}"
tar -xzf build.tar.gz -C public/build
rm -f build.tar.gz

# .env и storage прода подключаем ссылками для миграций в боевую базу
ln -sfn "${WWW_DIR}/.env" "${RELEASE_DIR}/.env"
if [[ -e "${RELEASE_DIR}/storage" && ! -L "${RELEASE_DIR}/storage" ]]; then
  rm -rf "${RELEASE_DIR}/storage"
fi
ln -sfn "${WWW_DIR}/storage" "${RELEASE_DIR}/storage"

COMPOSER_ALLOW_SUPERUSER=1 "${PHP[@]}" "$(command -v composer)" install \
  --no-dev \
  --optimize-autoloader \
  --no-interaction

sudo -u "${WEB_USER}" "${PHP[@]}" artisan migrate --force

# Копируем релиз в www без .env и storage.
# public/fonts и .env.bak* не удаляем: их может не быть в релизе.
rsync -a --delete \
  --exclude '.env' \
  --exclude '.env.bak*' \
  --exclude 'storage' \
  --exclude 'node_modules' \
  --exclude '.git' \
  --exclude 'public/fonts' \
  "${RELEASE_DIR}/" "${WWW_DIR}/"

mkdir -p "${WWW_DIR}/storage/app"
printf '%s\n' "${COMMIT}" > "${WWW_DIR}/storage/app/deploy-commit.txt"

sudo -u "${WEB_USER}" "${PHP[@]}" artisan optimize:clear || true

chown -R "${WEB_USER}:${WEB_USER}" "${WWW_DIR}/storage" "${WWW_DIR}/bootstrap/cache" "${WWW_DIR}/public/build"
find "${WWW_DIR}/storage" "${WWW_DIR}/bootstrap/cache" -type d -exec chmod 775 {} \;
find "${WWW_DIR}/storage" "${WWW_DIR}/bootstrap/cache" -type f -exec chmod 664 {} \;
REMOTE

echo "==> Smoke login + бейдж SHA"
curl -fsS -o /dev/null -w "login_http=%{http_code}\n" "https://casini.ru/login"
SHOWN="$(curl -fsS https://casini.ru/login | grep -oE "${SHORT}" | head -1 || true)"
if [[ "${SHOWN}" != "${SHORT}" ]]; then
  echo "ERROR: на сайте не виден ожидаемый SHA ${SHORT}" >&2
  exit 1
fi

REMOTE_COMMIT="$(ssh "${PROD_HOST}" "tr -d '[:space:]' < ${PROD_APP_DIR}/storage/app/deploy-commit.txt")"
if [[ "${REMOTE_COMMIT}" != "${COMMIT}" ]]; then
  echo "ERROR: deploy-commit.txt на проде = ${REMOTE_COMMIT}, ожидался ${COMMIT}" >&2
  exit 1
fi

ssh "${PROD_HOST}" "printf '%s\n' '${COMMIT}' > ${PROD_APP_DIR}/storage/app/deploy-smoke-verified.txt"

echo "OK: https://casini.ru на ${SHORT}"
echo "NOTE: откат каталога релиза не возвращает схему базы"
