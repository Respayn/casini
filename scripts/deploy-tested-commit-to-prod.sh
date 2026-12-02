#!/usr/bin/env bash
# Выкладывает на casini.ru проверенный коммит с test (deploy-verified.json + архив фронта).
# Базу, .env и storage прода не копирует.
# Использование: bash scripts/deploy-tested-commit-to-prod.sh <full-sha>
# Запускать только после явной команды выложить на прод.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
# shellcheck source=lib/compat-db-guard.sh
source "${ROOT_DIR}/scripts/lib/compat-db-guard.sh"
STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
PROD_HOST="${PROD_HOST:-root@91.226.83.185}"
STAGING_DEPLOY_META_DIR="${STAGING_DEPLOY_META_DIR:-/var/lib/casini-deploy}"
PROD_APP_DIR="${PROD_APP_DIR:-/home/c3718/casini.ru/www}"
PROD_RELEASES_DIR="${PROD_RELEASES_DIR:-/home/c3718/casini.ru/releases}"
PROD_SHARED_DIR="${PROD_SHARED_DIR:-/home/c3718/casini.ru/shared}"
PROD_COMPAT_DB_HOST="${PROD_COMPAT_DB_HOST:-}"
PROD_COMPAT_DB_PORT="${PROD_COMPAT_DB_PORT:-}"
PROD_COMPAT_DB_DATABASE="${PROD_COMPAT_DB_DATABASE:-}"
PROD_COMPAT_DB_USERNAME="${PROD_COMPAT_DB_USERNAME:-}"
PROD_COMPAT_DB_PASSWORD="${PROD_COMPAT_DB_PASSWORD:-}"
PROD_WEB_USER="${PROD_WEB_USER:-c3718}"
PROD_PHP="${PROD_PHP:-/usr/bin/php8.3}"
PROD_PHP_INI="${PROD_PHP_INI:-/home/c3718/etc/php/php.ini}"
RUN_ID="${RUN_ID:-$(date +%s)-$$-${RANDOM}}"
PROD_LOCK_DIR="${PROD_LOCK_DIR:-/var/lock/casini-deploy-prod.lock}"
LOCK_HELD=0
BUILD_WT=""
LOCAL_ARTIFACT=""

cleanup() {
  if [[ "${LOCK_HELD}" == "1" ]]; then
    ssh "${PROD_HOST}" "if [[ -f '${PROD_LOCK_DIR}/run_id' ]] && [[ \"\$(cat '${PROD_LOCK_DIR}/run_id' 2>/dev/null)\" == '${RUN_ID}' ]]; then rm -rf '${PROD_LOCK_DIR}'; fi" >/dev/null 2>&1 || true
  fi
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
scp -q "${STAGING_HOST}:${STAGING_DEPLOY_META_DIR}/deploy-verified.json" "${LOCAL_ARTIFACT}/deploy-verified.json"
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
scp -q "${STAGING_HOST}:${STAGING_DEPLOY_META_DIR}/artifacts/${COMMIT}.tar.gz" "${LOCAL_ARTIFACT}/build.tar.gz"
ACTUAL_SUM="$(shasum -a 256 "${LOCAL_ARTIFACT}/build.tar.gz" | awk '{print $1}')"
if [[ "${ACTUAL_SUM}" != "${VERIFIED_SUM}" ]]; then
  echo "ERROR: контрольная сумма архива не совпала" >&2
  echo "expected=${VERIFIED_SUM}" >&2
  echo "actual=${ACTUAL_SUM}" >&2
  exit 1
fi

echo "==> Блокировка выкладки на прод (run_id=${RUN_ID})"
ssh "${PROD_HOST}" bash -s -- "${PROD_LOCK_DIR}" "${RUN_ID}" <<'REMOTE'
set -euo pipefail
PROD_LOCK_DIR="$1"
RUN_ID="$2"
mkdir -p "$(dirname "${PROD_LOCK_DIR}")"
if ! mkdir "${PROD_LOCK_DIR}" 2>/dev/null; then
  HOLDER="$(cat "${PROD_LOCK_DIR}/run_id" 2>/dev/null || echo 'unknown')"
  echo "ERROR: выкладка на прод уже выполняется другим запуском (lock=${PROD_LOCK_DIR}, run_id=${HOLDER})" >&2
  exit 1
fi
printf '%s\n' "${RUN_ID}" > "${PROD_LOCK_DIR}/run_id"
REMOTE
LOCK_HELD=1

echo "==> Проверка: этот SHA ещё не выложен и не подтверждён smoke на проде"
PROD_COMMIT="$(ssh "${PROD_HOST}" "if [[ -f ${PROD_APP_DIR}/storage/app/deploy-commit.txt ]]; then tr -d '[:space:]' < ${PROD_APP_DIR}/storage/app/deploy-commit.txt; fi" || true)"
PROD_VERIFIED="$(ssh "${PROD_HOST}" "if [[ -f ${PROD_APP_DIR}/storage/app/deploy-smoke-verified.txt ]]; then tr -d '[:space:]' < ${PROD_APP_DIR}/storage/app/deploy-smoke-verified.txt; fi" || true)"
if [[ "${PROD_COMMIT}" == "${COMMIT}" && "${PROD_VERIFIED}" == "${COMMIT}" ]]; then
  echo "ERROR: на проде уже ${SHORT} и smoke подтверждён, повторная выкладка того же коммита запрещена" >&2
  exit 1
fi

RESUME_SMOKE_ONLY=0
if [[ "${PROD_COMMIT}" == "${COMMIT}" ]]; then
  ACTIVE_READY="$(ssh "${PROD_HOST}" "if [[ -L ${PROD_APP_DIR} && -f ${PROD_APP_DIR}/vendor/autoload.php && -f ${PROD_APP_DIR}/deploy-commit.txt ]] && [[ \"\$(tr -d '[:space:]' < ${PROD_APP_DIR}/deploy-commit.txt)\" == '${COMMIT}' ]]; then echo yes; fi" || true)"
  if [[ "${ACTIVE_READY}" == "yes" ]]; then
    echo "WARN: на проде уже активен релиз ${SHORT}, но smoke не подтверждён — запускаем только проверку smoke без перезаписи каталога"
    RESUME_SMOKE_ONLY=1
  else
    echo "WARN: на проде уже записан ${SHORT}, но активный каталог не готов — готовим новый каталог релиза"
  fi
fi

if [[ "${RESUME_SMOKE_ONLY}" != "1" ]]; then
echo "==> Проверка PHP CLI на проде (нужен 8.3+)"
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
"${PROD_PHP}" -c "${PROD_PHP_INI}" -r 'echo "php=".PHP_VERSION."\n"; exit(version_compare(PHP_VERSION, "8.3.0", "<") ? 2 : 0);'
REMOTE

echo "==> Worktree кода ${SHORT} (без checkout рабочей копии)"
BUILD_WT="$(mktemp -d "${TMPDIR:-/tmp}/casini-prod-code.XXXXXX")"
git -C "${ROOT_DIR}" worktree add --detach "${BUILD_WT}" "${COMMIT}"

RELEASE_DIR="${PROD_RELEASES_DIR}/${COMMIT}-$(date +%Y%m%d%H%M%S)"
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
{
  echo "set -euo pipefail"
  printf 'RELEASE_DIR=%q\n' "${RELEASE_DIR}"
  printf 'WWW_DIR=%q\n' "${PROD_APP_DIR}"
  printf 'RELEASES_DIR=%q\n' "${PROD_RELEASES_DIR}"
  printf 'SHARED_DIR=%q\n' "${PROD_SHARED_DIR}"
  printf 'COMMIT=%q\n' "${COMMIT}"
  printf 'WEB_USER=%q\n' "${PROD_WEB_USER}"
  printf 'PROD_PHP=%q\n' "${PROD_PHP}"
  printf 'PROD_PHP_INI=%q\n' "${PROD_PHP_INI}"
  printf 'ALLOW_DESTRUCTIVE=%q\n' "${ALLOW_DESTRUCTIVE_MIGRATIONS:-0}"
  printf 'COMPAT_CFG_HOST=%q\n' "${PROD_COMPAT_DB_HOST}"
  printf 'COMPAT_CFG_PORT=%q\n' "${PROD_COMPAT_DB_PORT}"
  printf 'COMPAT_CFG_DB=%q\n' "${PROD_COMPAT_DB_DATABASE}"
  printf 'COMPAT_CFG_USER=%q\n' "${PROD_COMPAT_DB_USERNAME}"
  printf 'COMPAT_CFG_PASS=%q\n' "${PROD_COMPAT_DB_PASSWORD}"
  declare -f verify_isolated_compat_db
  cat <<'REMOTE'
PHP=("${PROD_PHP}" -c "${PROD_PHP_INI}")

mkdir -p "${SHARED_DIR}/storage/app/public" "${SHARED_DIR}/public"

IS_FRESH_INSTALL=0
if [[ ! -e "${WWW_DIR}" && ! -L "${WWW_DIR}" ]]; then
  IS_FRESH_INSTALL=1
fi

# Однократная миграция обычной папки www в symlink-структуру shared/ + releases/
if [[ -d "${WWW_DIR}" && ! -L "${WWW_DIR}" ]]; then
  if [[ -f "${WWW_DIR}/.env" && ! -f "${SHARED_DIR}/.env" ]]; then
    cp -a "${WWW_DIR}/.env" "${SHARED_DIR}/.env"
  fi
  if [[ -d "${WWW_DIR}/storage" ]]; then
    rsync -a "${WWW_DIR}/storage/" "${SHARED_DIR}/storage/"
  fi
  if [[ -d "${WWW_DIR}/public/fonts" && ! -d "${SHARED_DIR}/public/fonts" ]]; then
    cp -a "${WWW_DIR}/public/fonts" "${SHARED_DIR}/public/fonts"
  fi
  BASELINE_DIR="${RELEASES_DIR}/baseline-$(date +%Y%m%d%H%M%S)"
  mv "${WWW_DIR}" "${BASELINE_DIR}"
  ln -sfn "${BASELINE_DIR}" "${WWW_DIR}"
fi

cd "${RELEASE_DIR}"
chown "${WEB_USER}:${WEB_USER}" "${RELEASE_DIR}/public/build" "${RELEASE_DIR}/build.tar.gz"
sudo -u "${WEB_USER}" tar -xzf build.tar.gz -C public/build
rm -f build.tar.gz

ln -sfn "${SHARED_DIR}/.env" "${RELEASE_DIR}/.env"
if [[ -e "${RELEASE_DIR}/storage" && ! -L "${RELEASE_DIR}/storage" ]]; then
  rm -rf "${RELEASE_DIR}/storage"
fi
ln -sfn "${SHARED_DIR}/storage" "${RELEASE_DIR}/storage"
ln -sfn "${SHARED_DIR}/storage/app/public" "${RELEASE_DIR}/public/storage"
if [[ -d "${SHARED_DIR}/public/fonts" ]]; then
  rm -rf "${RELEASE_DIR}/public/fonts"
  ln -sfn "${SHARED_DIR}/public/fonts" "${RELEASE_DIR}/public/fonts"
fi

COMPOSER_ALLOW_SUPERUSER=1 "${PHP[@]}" "$(command -v composer)" install \
  --no-dev \
  --optimize-autoloader \
  --no-interaction

PREV_RELEASE=""
if [[ -L "${WWW_DIR}" ]]; then
  PREV_RELEASE="$(readlink -f "${WWW_DIR}" || true)"
fi
if [[ "${IS_FRESH_INSTALL}" != "1" ]]; then
  if [[ -z "${PREV_RELEASE}" || ! -f "${PREV_RELEASE}/artisan" || ! -f "${PREV_RELEASE}/vendor/autoload.php" ]]; then
    echo "ERROR: не найден рабочий предыдущий релиз (${WWW_DIR} -> ${PREV_RELEASE:-none}), проверка совместимости БД невозможна" >&2
    exit 1
  fi

  COMPAT_ID="$(date +%s)_$$"
  COMPAT_DUMP=""
  COMPAT_CFG=""
  COMPAT_ROUTES=""
  COMPAT_EVENTS=""
  COMPAT_CREATED_EPHEMERAL=0
  COMPAT_DB=""
  COMPAT_USER=""
  COMPAT_PASS=""

  read -r PROD_DB_HOST PROD_DB_PORT PROD_DB_NAME PROD_DB_USER PROD_DB_PASS < <(python3 - "${SHARED_DIR}/.env" <<'PY'
from pathlib import Path
from urllib.parse import urlparse
import sys

env = {}
for line in Path(sys.argv[1]).read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    env[k.strip()] = v.strip().strip('"').strip("'")

host = env.get("DB_HOST", "127.0.0.1")
port = env.get("DB_PORT", "3306")
name = env.get("DB_DATABASE", "")
user = env.get("DB_USERNAME", "")
pwd = env.get("DB_PASSWORD", "")
if env.get("DB_URL"):
    u = urlparse(env["DB_URL"])
    host = u.hostname or host
    port = str(u.port or port)
    name = u.path.lstrip("/") or name
    user = u.username or user
    pwd = u.password or pwd
print(host, port, name, user, pwd)
PY
)

  if [[ -n "${COMPAT_CFG_DB}" && -n "${COMPAT_CFG_USER}" ]]; then
    COMPAT_HOST="${COMPAT_CFG_HOST:-${PROD_DB_HOST}}"
    COMPAT_PORT="${COMPAT_CFG_PORT:-${PROD_DB_PORT}}"
    COMPAT_DB="${COMPAT_CFG_DB}"
    COMPAT_USER="${COMPAT_CFG_USER}"
    COMPAT_PASS="${COMPAT_CFG_PASS}"
  else
    COMPAT_CREATED_EPHEMERAL=1
    COMPAT_HOST="${PROD_DB_HOST}"
    COMPAT_PORT="${PROD_DB_PORT}"
    COMPAT_DB="casini_compat_${COMPAT_ID}"
    COMPAT_USER="compat_${COMPAT_ID:0:16}"
    COMPAT_PASS="$(openssl rand -hex 16)"
  fi

  verify_isolated_compat_db

  drop_compat_tables() {
    local tbl
    local table_list
    table_list="$(MYSQL_PWD="${COMPAT_PASS}" mysql -N -h "${COMPAT_HOST}" -P "${COMPAT_PORT}" -u "${COMPAT_USER}" "${COMPAT_DB}" \
      -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '${COMPAT_DB}';" 2>/dev/null || true)"
    if [[ -n "${table_list}" ]]; then
      {
        echo "SET FOREIGN_KEY_CHECKS=0;"
        while IFS= read -r tbl; do
          [[ -n "${tbl}" ]] || continue
          printf 'DROP TABLE IF EXISTS `%s`;\n' "${tbl//\`/\`\`}"
        done <<< "${table_list}"
        echo "SET FOREIGN_KEY_CHECKS=1;"
      } | MYSQL_PWD="${COMPAT_PASS}" mysql -h "${COMPAT_HOST}" -P "${COMPAT_PORT}" -u "${COMPAT_USER}" "${COMPAT_DB}" >/dev/null 2>&1 || true
    fi
  }

  cleanup_compat_env() {
    rm -f "${COMPAT_DUMP}" "${COMPAT_CFG}" "${COMPAT_ROUTES}" "${COMPAT_EVENTS}"
    if [[ "${COMPAT_CREATED_EPHEMERAL}" == "1" && -n "${COMPAT_DB}" ]]; then
      mysql -h "${COMPAT_HOST}" -P "${COMPAT_PORT}" -e "DROP DATABASE IF EXISTS \`${COMPAT_DB}\`; DROP USER IF EXISTS '${COMPAT_USER}'@'localhost'; DROP USER IF EXISTS '${COMPAT_USER}'@'%';" >/dev/null 2>&1 || true
    elif [[ -n "${COMPAT_DB}" && -n "${COMPAT_USER}" ]]; then
      drop_compat_tables
    fi
  }
  trap cleanup_compat_env EXIT

  COMPAT_DUMP="$(mktemp "${TMPDIR:-/tmp}/casini-compat-schema.XXXXXX.sql")"
  COMPAT_CFG="$(mktemp "${TMPDIR:-/tmp}/casini-compat-config.XXXXXX.php")"
  COMPAT_ROUTES="$(mktemp "${TMPDIR:-/tmp}/casini-compat-routes.XXXXXX.php")"
  COMPAT_EVENTS="$(mktemp "${TMPDIR:-/tmp}/casini-compat-events.XXXXXX.php")"
  rm -f "${COMPAT_CFG}" "${COMPAT_ROUTES}" "${COMPAT_EVENTS}"

  MYSQL_PWD="${PROD_DB_PASS}" mysqldump -h "${PROD_DB_HOST}" -P "${PROD_DB_PORT}" -u "${PROD_DB_USER}" \
    --no-data --single-transaction "${PROD_DB_NAME}" > "${COMPAT_DUMP}"
  MYSQL_PWD="${PROD_DB_PASS}" mysqldump -h "${PROD_DB_HOST}" -P "${PROD_DB_PORT}" -u "${PROD_DB_USER}" \
    --single-transaction "${PROD_DB_NAME}" migrations >> "${COMPAT_DUMP}"

  if [[ "${COMPAT_CREATED_EPHEMERAL}" == "1" ]]; then
    COMPAT_DB_GRANT="${COMPAT_DB//_/\\_}"
    COMPAT_DB_GRANT="${COMPAT_DB_GRANT//%/\\%}"
    # Создание/удаление временной БД идёт через системный mysql-клиент на том же хосте/порту, без админ-прав у PROD_DB_USER.
    mysql -h "${COMPAT_HOST}" -P "${COMPAT_PORT}" -e "CREATE DATABASE \`${COMPAT_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER '${COMPAT_USER}'@'localhost' IDENTIFIED BY '${COMPAT_PASS}'; CREATE USER '${COMPAT_USER}'@'%' IDENTIFIED BY '${COMPAT_PASS}'; GRANT ALL PRIVILEGES ON \`${COMPAT_DB_GRANT}\`.* TO '${COMPAT_USER}'@'localhost'; GRANT ALL PRIVILEGES ON \`${COMPAT_DB_GRANT}\`.* TO '${COMPAT_USER}'@'%'; FLUSH PRIVILEGES;"
  else
    drop_compat_tables
  fi
  MYSQL_PWD="${COMPAT_PASS}" mysql -h "${COMPAT_HOST}" -P "${COMPAT_PORT}" -u "${COMPAT_USER}" "${COMPAT_DB}" < "${COMPAT_DUMP}"

  COMPAT_ENV=(
    env
    DB_URL=""
    DB_CONNECTION=mysql
    DB_HOST="${COMPAT_HOST}"
    DB_PORT="${COMPAT_PORT}"
    DB_DATABASE="${COMPAT_DB}"
    DB_USERNAME="${COMPAT_USER}"
    DB_PASSWORD="${COMPAT_PASS}"
    APP_CONFIG_CACHE="${COMPAT_CFG}"
    APP_ROUTES_CACHE="${COMPAT_ROUTES}"
    APP_EVENTS_CACHE="${COMPAT_EVENTS}"
  )

  # Наполняем копию синтетическими данными до миграции нового релиза, чтобы проверялись data-миграции.
  "${COMPAT_ENV[@]}" "${PHP[@]}" -r '
    require $argv[1]."/vendor/autoload.php";
    $app = require $argv[1]."/bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $user = App\Models\User::query()->firstOrCreate(
      ["login" => "compat_probe"],
      ["email" => "compat_probe@example.invalid", "first_name" => "Compat", "last_name" => "Probe", "password" => "secret", "is_active" => true]
    );
    $client = App\Models\Client::query()->firstOrCreate(["name" => "Compat Probe Client"], ["manager_id" => $user->id]);
    App\Models\Project::query()->firstOrCreate(
      ["name" => "Compat Probe Project", "client_id" => $client->id],
      [
        "domain" => "compat-probe.example.invalid",
        "specialist_id" => $user->id,
        "project_type" => Src\Domain\ValueObjects\ProjectType::CONTEXT_AD->value,
        "service_type" => App\Enums\ServiceType::TOP->value,
      ]
    );
    App\Models\Integration::query()->firstOrCreate(
      ["code" => "compat_probe"],
      [
        "name" => "Compat Probe",
        "category" => App\Enums\IntegrationCategory::ANALYTICS->value,
      ]
    );
    if (Illuminate\Support\Facades\Schema::hasTable("payments") && Illuminate\Support\Facades\Schema::hasTable("payment_operations")) {
      $payment = App\Models\Payment::query()->firstOrCreate(
        ["number" => "COMPAT-1", "received_date" => "2026-01-01"],
        ["source" => App\Enums\PaymentSource::FROM_1C->value, "client_id" => $client->id]
      );
      $opAttrs = [
        "bank_received_amount" => 1000,
        "cabinet_top_up_amount" => 1000,
      ];
      if (Illuminate\Support\Facades\Schema::hasColumn("payment_operations", "advertising_system")) {
        $opAttrs["advertising_system"] = App\Enums\AdvertisingSystem::Yandex->value;
      }
      App\Models\PaymentOperation::query()->firstOrCreate(
        ["payment_id" => $payment->id, "order" => 1],
        $opAttrs
      );
    }
  ' "${PREV_RELEASE}" >/dev/null

  "${COMPAT_ENV[@]}" "${PHP[@]}" "${RELEASE_DIR}/artisan" migrate --force >/dev/null
  if ! "${COMPAT_ENV[@]}" "${PHP[@]}" -r '
    require $argv[1]."/vendor/autoload.php";
    $app = require $argv[1]."/bootstrap/app.php";
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (!App\Models\User::query()->first()) { exit(1); }
    if (!App\Models\Client::query()->first()) { exit(1); }
    if (!App\Models\Project::query()->first()) { exit(1); }
    if (!App\Models\Integration::query()->first()) { exit(1); }
    if (Illuminate\Support\Facades\Schema::hasTable("payments") && !App\Models\Payment::query()->first()) { exit(1); }
    if (Illuminate\Support\Facades\Schema::hasTable("payment_operations") && !App\Models\PaymentOperation::query()->first()) { exit(1); }
    $res = $kernel->handle(Illuminate\Http\Request::create("/login", "GET"));
    if ($res->getStatusCode() >= 500) { exit(1); }
  ' "${PREV_RELEASE}"; then
    echo "ERROR: предыдущий релиз ${PREV_RELEASE} несовместим с мигрированной схемой БД (боевая БД не изменена)" >&2
    exit 1
  fi
  cleanup_compat_env
  trap - EXIT
fi

# Проверка совместимости миграций до их применения на боевой БД (после изолированной compat-проверки)
if ! PRETEND_OUT="$(sudo -u "${WEB_USER}" "${PHP[@]}" artisan migrate --pretend --force 2>&1)"; then
  echo "ERROR: ошибка предварительной проверки миграций (migrate --pretend)" >&2
  printf '%s\n' "${PRETEND_OUT}" >&2
  exit 1
fi
if [[ "${ALLOW_DESTRUCTIVE}" != "1" ]] && printf '%s' "${PRETEND_OUT}" | grep -qiE '\b(drop\s+(table|column|index|foreign|primary)|rename\s+(table|to|column))\b|\balter\s+table\b.*\b(drop|rename|change|modify)\b'; then
  echo "ERROR: обнаружены потенциально несовместимые для отката миграции (задайте ALLOW_DESTRUCTIVE_MIGRATIONS=1 после проверки)" >&2
  printf '%s\n' "${PRETEND_OUT}" >&2
  exit 1
fi

sudo -u "${WEB_USER}" "${PHP[@]}" artisan migrate --force

mkdir -p "${SHARED_DIR}/storage/app/public"
printf 'ok\n' > "${SHARED_DIR}/storage/app/public/deploy-smoke-probe.txt"
PREV_COMMIT=""
if [[ -f "${SHARED_DIR}/storage/app/deploy-commit.txt" ]]; then
  PREV_COMMIT="$(tr -d '[:space:]' < "${SHARED_DIR}/storage/app/deploy-commit.txt")"
fi
if [[ "${PREV_COMMIT}" != "${COMMIT}" ]]; then
  printf '%s\n' "${PREV_COMMIT}" > "${SHARED_DIR}/storage/app/deploy-prev-commit.txt"
  printf '%s\n' "${PREV_RELEASE}" > "${SHARED_DIR}/storage/app/deploy-prev-release.txt"
fi
printf '%s\n' "${COMMIT}" > "${RELEASE_DIR}/deploy-commit.txt"
printf '%s\n' "${COMMIT}" > "${SHARED_DIR}/storage/app/deploy-commit.txt"

chown -R "${WEB_USER}:${WEB_USER}" "${RELEASE_DIR}/bootstrap/cache" "${RELEASE_DIR}/public/build" "${SHARED_DIR}/storage"
find "${SHARED_DIR}/storage" "${RELEASE_DIR}/bootstrap/cache" -type d -exec chmod 775 {} \;
find "${SHARED_DIR}/storage" "${RELEASE_DIR}/bootstrap/cache" -type f -exec chmod 664 {} \;

# Атомарное переключение активного релиза
ln -sfn "${RELEASE_DIR}" "${WWW_DIR}.next"
mv -Tf "${WWW_DIR}.next" "${WWW_DIR}"

sudo -u "${WEB_USER}" "${PHP[@]}" artisan optimize:clear || true
REMOTE
} | ssh "${PROD_HOST}" bash -s
fi

rollback_prod_release() {
  echo "WARN: smoke провален — возвращаем предыдущий релиз на проде" >&2
  ssh "${PROD_HOST}" bash -s -- "${PROD_APP_DIR}" "${PROD_SHARED_DIR}" "${PROD_WEB_USER}" "${PROD_PHP}" "${PROD_PHP_INI}" <<'ROLLBACK'
set -euo pipefail
WWW_DIR="$1"
SHARED_DIR="$2"
WEB_USER="$3"
PROD_PHP="$4"
PROD_PHP_INI="$5"
PREV_RELEASE="$(tr -d '[:space:]' < "${SHARED_DIR}/storage/app/deploy-prev-release.txt" 2>/dev/null || true)"
if [[ -n "${PREV_RELEASE}" && -d "${PREV_RELEASE}" ]]; then
  ln -sfn "${PREV_RELEASE}" "${WWW_DIR}.next"
  mv -Tf "${WWW_DIR}.next" "${WWW_DIR}"
  if [[ -f "${PREV_RELEASE}/deploy-commit.txt" ]]; then
    cp -f "${PREV_RELEASE}/deploy-commit.txt" "${SHARED_DIR}/storage/app/deploy-commit.txt"
  elif [[ -f "${SHARED_DIR}/storage/app/deploy-prev-commit.txt" ]]; then
    cp -f "${SHARED_DIR}/storage/app/deploy-prev-commit.txt" "${SHARED_DIR}/storage/app/deploy-commit.txt"
  fi
  sudo -u "${WEB_USER}" "${PROD_PHP}" -c "${PROD_PHP_INI}" "${WWW_DIR}/artisan" optimize:clear || true
  echo "ROLLBACK_OK ${PREV_RELEASE}" >&2
else
  echo "ERROR: не найден предыдущий релиз для отката" >&2
fi
ROLLBACK
}

echo "==> Smoke login + бейдж SHA + /storage"
if ! curl -fsS -o /dev/null -w "login_http=%{http_code}\n" "https://casini.ru/login"; then
  rollback_prod_release
  exit 1
fi
SHOWN="$(curl -fsS https://casini.ru/login | grep -oE "${SHORT}" | head -1 || true)"
if [[ "${SHOWN}" != "${SHORT}" ]]; then
  echo "ERROR: на сайте не виден ожидаемый SHA ${SHORT}" >&2
  rollback_prod_release
  exit 1
fi
if ! curl -fsS -o /dev/null "https://casini.ru/storage/deploy-smoke-probe.txt"; then
  echo "ERROR: /storage/deploy-smoke-probe.txt недоступен на сайте" >&2
  rollback_prod_release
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
