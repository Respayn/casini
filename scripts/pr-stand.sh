#!/usr/bin/env bash
# Стенд одного PR: https://prN.test.casini.ru
# Использование:
#   bash scripts/pr-stand.sh up 22
#   bash scripts/pr-stand.sh update 22
#   bash scripts/pr-stand.sh down 22
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
ACTION="${1:-}"
PR_NUMBER="${2:-}"
MIN_FREE_MB="${MIN_FREE_MB:-800}"
BASE_DOMAIN="${BASE_DOMAIN:-test.casini.ru}"
TEST_APP_DIR="${TEST_APP_DIR:-/var/www/casini}"
PR_STAND_ENV_TEMPLATE="${PR_STAND_ENV_TEMPLATE:-/etc/casini/pr-stand.env}"
RUN_ID="${RUN_ID:-$(date +%s)-$$-${RANDOM}}"
LOCK_DIR="/var/lock/casini-pr-${PR_NUMBER}.lock"
LOCK_HELD=0
BUILD_WT=""
LOCAL_TMP_DIR=""
REMOTE_TMP_DIR=""

cleanup() {
  if [[ -n "${REMOTE_TMP_DIR}" ]]; then
    ssh "${STAGING_HOST}" "rm -rf '${REMOTE_TMP_DIR}'" >/dev/null 2>&1 || true
  fi
  if [[ "${LOCK_HELD}" == "1" ]]; then
    ssh "${STAGING_HOST}" "if [[ -f '${LOCK_DIR}/run_id' ]] && [[ \"\$(cat '${LOCK_DIR}/run_id' 2>/dev/null)\" == '${RUN_ID}' ]]; then rm -rf '${LOCK_DIR}'; fi" >/dev/null 2>&1 || true
  fi
  if [[ -n "${LOCAL_TMP_DIR}" && -d "${LOCAL_TMP_DIR}" ]]; then
    rm -rf "${LOCAL_TMP_DIR}"
  fi
  if [[ -n "${BUILD_WT}" && -d "${BUILD_WT}" ]]; then
    git -C "${ROOT_DIR}" worktree remove --force "${BUILD_WT}" >/dev/null 2>&1 || rm -rf "${BUILD_WT}"
  fi
}
trap cleanup EXIT

usage() {
  echo "Usage: $0 up|update|down <pr-number>" >&2
  exit 1
}

[[ "${ACTION}" =~ ^(up|update|down)$ ]] || usage
[[ "${PR_NUMBER}" =~ ^[0-9]+$ ]] || usage

HOST="pr${PR_NUMBER}.${BASE_DOMAIN}"
APP_DIR="/var/www/casini-pr-${PR_NUMBER}"
DB_NAME="casini_pr_${PR_NUMBER}"
STAND_USER="casini-pr-${PR_NUMBER}"
FPM_POOL="/etc/php/8.3/fpm/pool.d/casini-pr-${PR_NUMBER}.conf"
FPM_SOCK="/run/php/php8.3-fpm-pr-${PR_NUMBER}.sock"
NGINX_SITE="/etc/nginx/sites-available/${HOST}"
AUTH_HTPASSWD="/etc/nginx/casini-pr-auth-${PR_NUMBER}.htpasswd"
AUTH_CRED_FILE="/etc/nginx/casini-pr-auth-${PR_NUMBER}.cred"

acquire_stand_lock() {
  ssh "${STAGING_HOST}" bash -s -- "${LOCK_DIR}" "${RUN_ID}" <<'REMOTE'
set -euo pipefail
LOCK_DIR="$1"
RUN_ID="$2"
mkdir -p "$(dirname "${LOCK_DIR}")"
if ! mkdir "${LOCK_DIR}" 2>/dev/null; then
  HOLDER="$(cat "${LOCK_DIR}/run_id" 2>/dev/null || echo 'unknown')"
  echo "ERROR: операция над стендом уже выполняется (lock=${LOCK_DIR}, run_id=${HOLDER})" >&2
  exit 1
fi
printf '%s\n' "${RUN_ID}" > "${LOCK_DIR}/run_id"
REMOTE
  LOCK_HELD=1
}

require_disk() {
  ssh "${STAGING_HOST}" bash -s -- "${MIN_FREE_MB}" <<'REMOTE'
set -euo pipefail
MIN_FREE_MB="$1"
AVAIL_MB=$(( $(df -Pk / | awk 'NR==2{print $4}') / 1024 ))
echo "free=${AVAIL_MB}MB"
if (( AVAIL_MB < MIN_FREE_MB )); then
  echo "ERROR: мало места (нужно >= ${MIN_FREE_MB}MB)" >&2
  exit 1
fi
REMOTE
}

resolve_pr() {
  (cd "${ROOT_DIR}" && gh pr view "${PR_NUMBER}" --json headRefName,headRefOid,url --jq '"\(.headRefName) \(.headRefOid) \(.url)"')
}

acquire_stand_lock

case "${ACTION}" in
  down)
    echo "==> Удаляем стенд ${HOST}"
    ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${HOST}" "${DB_NAME}" "${NGINX_SITE}" "${STAND_USER}" "${FPM_POOL}" "${AUTH_HTPASSWD}" "${AUTH_CRED_FILE}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
HOST="$2"
DB_NAME="$3"
NGINX_SITE="$4"
STAND_USER="$5"
FPM_POOL="$6"
AUTH_HTPASSWD="$7"
AUTH_CRED_FILE="$8"
DOWN_ERR=0

rm -f "/etc/nginx/sites-enabled/${HOST}"
rm -f "${NGINX_SITE}" "${AUTH_HTPASSWD}" "${AUTH_CRED_FILE}" "${FPM_POOL}"
systemctl reload php8.3-fpm || DOWN_ERR=1
nginx -t && systemctl reload nginx || DOWN_ERR=1
if [[ -d "${APP_DIR}" ]]; then
  rm -rf "${APP_DIR}" || DOWN_ERR=1
fi
mysql -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`;" || DOWN_ERR=1
mysql -e "DROP USER IF EXISTS '${DB_NAME}'@'127.0.0.1';" || DOWN_ERR=1
mysql -e "DROP USER IF EXISTS '${DB_NAME}'@'localhost';" || DOWN_ERR=1
if id -u "${STAND_USER}" >/dev/null 2>&1; then
  userdel "${STAND_USER}" || DOWN_ERR=1
fi

if (( DOWN_ERR != 0 )); then
  echo "ERROR: удаление стенда ${HOST} завершилось частично" >&2
  exit 1
fi
echo "DOWN_OK ${HOST}"
REMOTE
    echo "OK: стенд ${HOST} удалён"
    exit 0
    ;;
esac

require_disk

echo "==> Preflight: проверка ${TEST_APP_DIR}/.env и OAuth-шаблона ${PR_STAND_ENV_TEMPLATE}"
ENV_PAYLOAD_JSON="$(ssh "${STAGING_HOST}" bash -s -- "${TEST_APP_DIR}" "${PR_STAND_ENV_TEMPLATE}" "${BASE_DOMAIN}" <<'REMOTE'
set -euo pipefail
TEST_APP_DIR="$1"
PR_STAND_ENV_TEMPLATE="$2"
BASE_DOMAIN="$3"

if [[ ! -f "${TEST_APP_DIR}/.env" ]]; then
  echo "ERROR: нет ${TEST_APP_DIR}/.env для шаблона стенда" >&2
  exit 1
fi
if [[ ! -f "${PR_STAND_ENV_TEMPLATE}" ]]; then
  echo "ERROR: нет OAuth-шаблона ${PR_STAND_ENV_TEMPLATE} (прерываем без изменения стенда)" >&2
  exit 1
fi

python3 - "${TEST_APP_DIR}/.env" "${PR_STAND_ENV_TEMPLATE}" "${BASE_DOMAIN}" <<'PY'
import json
from pathlib import Path
import sys
from urllib.parse import urlparse

test_env_path, tpl_path, base_domain = Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3]
src_map = {}
for line in test_env_path.read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    src_map[k] = v

take = [
    "APP_NAME", "APP_ENV", "APP_DEBUG", "LOG_CHANNEL",
    "DB_CONNECTION", "DB_PORT",
    "SESSION_DRIVER", "SESSION_LIFETIME", "SESSION_ENCRYPT", "SESSION_PATH",
    "CACHE_STORE", "CACHE_PREFIX", "FILESYSTEM_DISK",
    "APP_LOCALE", "APP_FALLBACK_LOCALE", "APP_FAKER_LOCALE",
]
forbidden = {"DB_URL", "SESSION_DOMAIN", "MAIL_MAILER", "MAIL_HOST", "MAIL_PORT", "MAIL_USERNAME", "MAIL_PASSWORD", "MAIL_FROM_ADDRESS", "MAIL_FROM_NAME", "MAIL_SCHEME"}
allowed_integration_keys = {
    "YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI",
    "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI",
    "OAUTH_BRIDGE_SECRET",
    "YANDEX_SMARTCAPTCHA_ENABLED", "YANDEX_SMARTCAPTCHA_CLIENT_KEY", "YANDEX_SMARTCAPTCHA_SERVER_KEY",
    "GOOGLE_SHEETS_CLIENT_ID", "GOOGLE_SHEETS_CLIENT_SECRET", "GOOGLE_SHEETS_REDIRECT_URI",
    "CALLIBRI_API_URL",
}
required_oauth_keys = [
    "OAUTH_BRIDGE_SECRET",
    "YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI",
    "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI",
]

base_env = {k: src_map[k] for k in take if k in src_map and k not in forbidden}
tpl_env = {}
for line in tpl_path.read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    if k in allowed_integration_keys:
        tpl_env[k] = v.strip().strip('"').strip("'")

missing = [k for k in required_oauth_keys if not tpl_env.get(k)]
if missing:
    raise SystemExit(f"ERROR: в {tpl_path} отсутствуют обязательные параметры OAuth: {', '.join(missing)}")

expected_redirects = {
    "YANDEX_DIRECT_REDIRECT_URI": f"https://{base_domain}/yandex-direct/callback",
    "YANDEX_METRIKA_REDIRECT_URI": f"https://{base_domain}/yandex-metrika/callback",
}
for key, expected_url in expected_redirects.items():
    u = urlparse(tpl_env[key])
    actual = f"{u.scheme}://{u.netloc}{u.path.rstrip('/')}"
    if actual != expected_url:
        raise SystemExit(f"ERROR: {key} в {tpl_path} должен вести на {expected_url}, получено: {tpl_env[key]}")

print(json.dumps({"base": base_env, "tpl": tpl_env}))
PY
REMOTE
)"

PR_INFO="$(resolve_pr)"
BRANCH="$(echo "${PR_INFO}" | awk '{print $1}')"
PR_HEAD_OID="$(echo "${PR_INFO}" | awk '{print $2}')"
PR_URL="$(echo "${PR_INFO}" | awk '{print $3}')"
echo "PR #${PR_NUMBER} branch=${BRANCH} sha=${PR_HEAD_OID:0:7} ${PR_URL}"

echo "==> Локально: fetch refs/pull/${PR_NUMBER}/head, worktree и build"
git -C "${ROOT_DIR}" fetch origin "refs/pull/${PR_NUMBER}/head"
COMMIT="$(git -C "${ROOT_DIR}" rev-parse FETCH_HEAD)"
if [[ "${COMMIT}" != "${PR_HEAD_OID}" ]]; then
  echo "ERROR: FETCH_HEAD (${COMMIT}) не совпал с headRefOid PR #${PR_NUMBER} (${PR_HEAD_OID})" >&2
  exit 1
fi

LOCAL_TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/casini-pr-${PR_NUMBER}.XXXXXX")"
BUILD_WT="${LOCAL_TMP_DIR}/worktree"
SRC_TAR="${LOCAL_TMP_DIR}/src.tar"
BUILD_TAR="${LOCAL_TMP_DIR}/build.tar"

git -C "${ROOT_DIR}" worktree add --detach "${BUILD_WT}" "${COMMIT}"
(
  cd "${BUILD_WT}"
  # Livewire подключается из vendor/…/livewire.esm; без composer сборка Vite падает.
  COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-progress
  npm ci
  npm run build
)

git -C "${BUILD_WT}" archive --format=tar "${COMMIT}" -o "${SRC_TAR}"
tar -C "${BUILD_WT}/public/build" -cf "${BUILD_TAR}" .

echo "==> Подготовка системного пользователя, временного каталога и каталога стенда (${STAND_USER})"
REMOTE_TMP_DIR="$(ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${STAND_USER}" "${PR_NUMBER}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
STAND_USER="$2"
PR_NUMBER="$3"
if ! id -u "${STAND_USER}" >/dev/null 2>&1; then
  useradd --system --no-create-home --shell /usr/sbin/nologin "${STAND_USER}"
fi
mkdir -p "${APP_DIR}"
chown "${STAND_USER}:www-data" "${APP_DIR}"
chmod 750 "${APP_DIR}"
R_TMP="$(mktemp -d "/tmp/casini-pr-${PR_NUMBER}.XXXXXX")"
chown "${STAND_USER}:${STAND_USER}" "${R_TMP}"
chmod 700 "${R_TMP}"
printf '%s\n' "${R_TMP}"
REMOTE
)"

echo "==> Доставка кода ${COMMIT:0:7} и public/build на стенд от имени ${STAND_USER}"
REMOTE_SRC_TAR="${REMOTE_TMP_DIR}/src.tar"
REMOTE_BUILD_TAR="${REMOTE_TMP_DIR}/build.tar"
scp -q "${SRC_TAR}" "${STAGING_HOST}:${REMOTE_SRC_TAR}"
scp -q "${BUILD_TAR}" "${STAGING_HOST}:${REMOTE_BUILD_TAR}"

ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${STAND_USER}" "${REMOTE_SRC_TAR}" <<'SYNC_CODE'
set -euo pipefail
APP_DIR="$1"
STAND_USER="$2"
REMOTE_SRC_TAR="$3"
chown "${STAND_USER}:${STAND_USER}" "${REMOTE_SRC_TAR}"
chmod 600 "${REMOTE_SRC_TAR}"

sudo -H -u "${STAND_USER}" /bin/bash -s -- "${APP_DIR}" "${REMOTE_SRC_TAR}" <<'USER_SYNC'
set -euo pipefail
APP_DIR="$1"
REMOTE_SRC_TAR="$2"
TMP_SYNC="${APP_DIR}/.sync-tmp.$$"
trap 'rm -rf "${TMP_SYNC}"' EXIT
rm -rf "${TMP_SYNC}"
mkdir -p "${TMP_SYNC}"
tar -xf "${REMOTE_SRC_TAR}" -C "${TMP_SYNC}"
rsync -rlDt --delete \
  --exclude='.env' \
  --exclude='storage' \
  --exclude='vendor' \
  --exclude='public/build' \
  --exclude=".sync-tmp.$$" \
  "${TMP_SYNC}/" "${APP_DIR}/"
chmod 750 "${APP_DIR}"
if [[ ! -f "${APP_DIR}/artisan" || ! -f "${APP_DIR}/composer.json" ]]; then
  echo "ERROR: после распаковки кода отсутствуют artisan или composer.json в ${APP_DIR}" >&2
  exit 1
fi
USER_SYNC
rm -f "${REMOTE_SRC_TAR}"
SYNC_CODE

echo "==> Настройка .env, БД, миграций, Nginx и SSL (изоляция под ${STAND_USER})"
REMOTE_ENV_JSON="${REMOTE_TMP_DIR}/env.json"
REMOTE_ADMIN_PASS_FILE="${REMOTE_TMP_DIR}/admin.pass"
LOCAL_ENV_JSON="${LOCAL_TMP_DIR}/env.json"
printf '%s\n' "${ENV_PAYLOAD_JSON}" > "${LOCAL_ENV_JSON}"
scp -q "${LOCAL_ENV_JSON}" "${STAGING_HOST}:${REMOTE_ENV_JSON}"

ssh "${STAGING_HOST}" bash -s -- \
  "${APP_DIR}" "${HOST}" "${DB_NAME}" "${COMMIT}" "${ACTION}" "${NGINX_SITE}" "${STAND_USER}" "${FPM_POOL}" "${FPM_SOCK}" "${AUTH_HTPASSWD}" "${PR_NUMBER}" "${AUTH_CRED_FILE}" "${REMOTE_ENV_JSON}" "${REMOTE_ADMIN_PASS_FILE}" "${REMOTE_BUILD_TAR}" \
  <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
HOST="$2"
DB_NAME="$3"
COMMIT="$4"
ACTION="$5"
NGINX_SITE="$6"
STAND_USER="$7"
FPM_POOL="$8"
FPM_SOCK="$9"
AUTH_HTPASSWD="${10}"
PR_NUMBER="${11}"
AUTH_CRED_FILE="${12}"
REMOTE_ENV_JSON="${13}"
REMOTE_ADMIN_PASS_FILE="${14}"
REMOTE_BUILD_TAR="${15}"

chown "${STAND_USER}:${STAND_USER}" "${REMOTE_ENV_JSON}" "${REMOTE_BUILD_TAR}"
chmod 600 "${REMOTE_ENV_JSON}" "${REMOTE_BUILD_TAR}"

DB_PASS=""
if ! sudo -H -u "${STAND_USER}" test -f "${APP_DIR}/.env"; then
  DB_PASS="$(openssl rand -hex 16)"
  DB_NAME_GRANT="${DB_NAME//_/\\_}"
  DB_NAME_GRANT="${DB_NAME_GRANT//%/\\%}"
  mysql -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  mysql -e "CREATE USER IF NOT EXISTS '${DB_NAME}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';"
  mysql -e "ALTER USER '${DB_NAME}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';"
  mysql -e "GRANT ALL PRIVILEGES ON \`${DB_NAME_GRANT}\`.* TO '${DB_NAME}'@'127.0.0.1'; FLUSH PRIVILEGES;"
fi

# Добавляем db_pass внутрь защищённого env.json (без передачи пароля в аргументах CLI).
python3 - "${REMOTE_ENV_JSON}" "${DB_PASS}" <<'PY'
import json
import os
from pathlib import Path
import sys

p = Path(sys.argv[1])
data = json.loads(p.read_text())
data["db_pass"] = sys.argv[2]
fd = os.open(str(p), os.O_WRONLY | os.O_TRUNC, 0o600)
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    fh.write(json.dumps(data))
PY
chown "${STAND_USER}:${STAND_USER}" "${REMOTE_ENV_JSON}"
chmod 600 "${REMOTE_ENV_JSON}"

# Свой короткий .env стенда собирает сам STAND_USER атомарно с правами 0600.
sudo -H -u "${STAND_USER}" /bin/bash -s -- "${APP_DIR}" "${HOST}" "${DB_NAME}" "${REMOTE_ENV_JSON}" <<'USER_ENV'
set -euo pipefail
APP_DIR="$1"
HOST="$2"
DB_NAME="$3"
ENV_JSON_FILE="$4"
cd "${APP_DIR}"

if [[ ! -f .env ]]; then
  APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;')"
  python3 - "${HOST}" "${DB_NAME}" "${APP_KEY}" "${ENV_JSON_FILE}" <<'PY'
import json
import os
from pathlib import Path
import sys

host, db_name, app_key, payload = sys.argv[1], sys.argv[2], sys.argv[3], json.loads(Path(sys.argv[4]).read_text())
out = dict(payload.get("base", {}))
out.update(payload.get("tpl", {}))
out.update({
    "APP_URL": f"https://{host}",
    "APP_KEY": app_key,
    "DB_HOST": "127.0.0.1",
    "DB_PORT": out.get("DB_PORT", "3306"),
    "DB_DATABASE": db_name,
    "DB_USERNAME": db_name,
    "DB_PASSWORD": payload.get("db_pass", ""),
    "QUEUE_CONNECTION": "sync",
})
text = "\n".join(f"{k}={v}" for k, v in out.items()) + "\n"
if "DB_URL=" in text:
    raise SystemExit("DB_URL must not leak into stand .env")
if "SESSION_DOMAIN=" in text:
    raise SystemExit("SESSION_DOMAIN must not leak into stand .env")
if f"DB_DATABASE={db_name}" not in text:
    raise SystemExit("DB_DATABASE for stand is wrong")

tmp_env = ".env.tmp." + str(os.getpid())
fd = os.open(tmp_env, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    fh.write(text)
os.replace(tmp_env, ".env")
PY
else
  python3 - "${HOST}" "${DB_NAME}" "${ENV_JSON_FILE}" <<'PY'
import json
import os
from pathlib import Path
import sys

host, db_name, payload = sys.argv[1], sys.argv[2], json.loads(Path(sys.argv[3]).read_text())
env_path = Path(".env")
cur_map = {}
for line in env_path.read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    cur_map[k] = v

legacy_shared_keys = {
    "YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI",
    "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI",
    "OAUTH_BRIDGE_SECRET",
    "YANDEX_SMARTCAPTCHA_ENABLED", "YANDEX_SMARTCAPTCHA_CLIENT_KEY", "YANDEX_SMARTCAPTCHA_SERVER_KEY",
    "GOOGLE_SHEETS_CLIENT_ID", "GOOGLE_SHEETS_CLIENT_SECRET", "GOOGLE_SHEETS_REDIRECT_URI",
    "GOOGLE_SHEETS_SERVICE_ACCOUNT_JSON",
    "CALLIBRI_API_URL",
}
forbidden = {"DB_URL", "SESSION_DOMAIN", "MAIL_MAILER", "MAIL_HOST", "MAIL_PORT", "MAIL_USERNAME", "MAIL_PASSWORD", "MAIL_FROM_ADDRESS", "MAIL_FROM_NAME", "MAIL_SCHEME"}
for k in list(cur_map.keys()):
    if k in legacy_shared_keys or k in forbidden:
        cur_map.pop(k, None)

cur_map.update(payload.get("tpl", {}))
cur_map["APP_URL"] = f"https://{host}"
cur_map["DB_HOST"] = "127.0.0.1"
cur_map["DB_DATABASE"] = db_name
cur_map["QUEUE_CONNECTION"] = "sync"
text = "\n".join(f"{k}={v}" for k, v in cur_map.items()) + "\n"

tmp_env = ".env.tmp." + str(os.getpid())
fd = os.open(tmp_env, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    fh.write(text)
os.replace(tmp_env, ".env")
PY
fi

if grep -q '^DB_URL=' .env; then
  echo "ERROR: DB_URL попал в .env стенда" >&2
  exit 1
fi
if grep -q '^SESSION_DOMAIN=' .env; then
  echo "ERROR: SESSION_DOMAIN попал в .env стенда" >&2
  exit 1
fi
if ! grep -q "^DB_DATABASE=${DB_NAME}$" .env; then
  echo "ERROR: DB_DATABASE стенда должен быть ${DB_NAME}" >&2
  exit 1
fi
USER_ENV
rm -f "${REMOTE_ENV_JSON}"

if ! sudo -H -u "${STAND_USER}" test -s "${APP_DIR}/.env" || \
   ! sudo -H -u "${STAND_USER}" grep -q '^APP_KEY=base64:' "${APP_DIR}/.env" || \
   ! sudo -H -u "${STAND_USER}" grep -q "^DB_DATABASE=${DB_NAME}$" "${APP_DIR}/.env"; then
  echo "ERROR: .env стенда не создан или не прошёл проверку (${APP_DIR}/.env)" >&2
  exit 1
fi

STAND_ADMIN_PASS=""
if [[ "${ACTION}" == "up" ]]; then
  STAND_ADMIN_PASS="$(openssl rand -base64 15 | tr -d '/+=' | head -c 16)"
  umask 077
  printf '%s' "${STAND_ADMIN_PASS}" > "${REMOTE_ADMIN_PASS_FILE}"
  chown "${STAND_USER}:${STAND_USER}" "${REMOTE_ADMIN_PASS_FILE}"
  chmod 600 "${REMOTE_ADMIN_PASS_FILE}"
fi

sudo -H -u "${STAND_USER}" /bin/bash -s -- "${APP_DIR}" "${ACTION}" "${COMMIT}" "${REMOTE_ADMIN_PASS_FILE}" "${REMOTE_BUILD_TAR}" <<'USER_APP'
set -euo pipefail
APP_DIR="$1"
ACTION="$2"
COMMIT="$3"
ADMIN_PASS_FILE="$4"
REMOTE_BUILD_TAR="$5"
cd "${APP_DIR}"

# Проверка реального подключения стенда к MariaDB по параметрам .env до миграций.
read -r ENV_DB_HOST ENV_DB_PORT ENV_DB_NAME ENV_DB_USER ENV_DB_PASS < <(python3 - <<'PY'
from pathlib import Path
env = {}
for line in Path(".env").read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    env[k.strip()] = v.strip().strip('"').strip("'")
print(env.get("DB_HOST", "127.0.0.1"), env.get("DB_PORT", "3306"), env.get("DB_DATABASE", ""), env.get("DB_USERNAME", ""), env.get("DB_PASSWORD", ""))
PY
)
if ! MYSQL_PWD="${ENV_DB_PASS}" mysql -h "${ENV_DB_HOST}" -P "${ENV_DB_PORT}" -u "${ENV_DB_USER}" "${ENV_DB_NAME}" -e "SELECT 1" >/dev/null; then
  echo "ERROR: нет подключения к MariaDB стенда (${ENV_DB_USER}@${ENV_DB_HOST}:${ENV_DB_PORT}/${ENV_DB_NAME})" >&2
  exit 1
fi

mkdir -p storage/app storage/framework/cache storage/framework/sessions storage/framework/views/livewire/classes storage/framework/views/livewire/views storage/logs bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;

composer install --no-dev --optimize-autoloader --no-interaction

if [[ "${ACTION}" == "up" ]]; then
  php artisan migrate --force
  php artisan db:seed --class=RolesTableSeeder --force || true
  php artisan db:seed --class=PermissionSeeder --force || true
  php artisan db:seed --class=IntegrationSeeder --force || true
  php artisan db:seed --class=AgencySettingsTableSeeder --force || true
  php artisan db:seed --class=ProductSeeder --force || true
  php artisan db:seed --class=ProductNotificationSeeder --force || true
  php artisan db:seed --class=RatesTableSeeder --force || true
  php artisan db:seed --class=SearchEnginesSeeder --force || true
  php artisan db:seed --class=TooltipSeeder --force || true
  admin_out="$(STAND_ADMIN_PASS_FILE="${ADMIN_PASS_FILE}" php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$pass = trim((string) file_get_contents((string) getenv("STAND_ADMIN_PASS_FILE")));
$role = Spatie\Permission\Models\Role::findOrCreate("admin", "web");
$user = App\Models\User::query()->firstOrNew(["login" => "admin"]);
$user->email = $user->email ?: "admin@example.com";
$user->first_name = $user->first_name ?: "Admin";
$user->last_name = $user->last_name ?: "Stand";
$user->password = $pass;
$user->is_active = true;
$user->email_verified_at = $user->email_verified_at ?: now();
$user->save();
$user->syncRoles(["admin"]);
$agency = App\Models\Agency::query()->first();
if ($agency !== null) {
    $user->agencies()->syncWithoutDetaching([$agency->id]);
}
$managerRole = Spatie\Permission\Models\Role::findOrCreate("manager", "web");
$manager = App\Models\User::query()->firstOrNew(["login" => "manager"]);
$manager->email = $manager->email ?: "manager@example.com";
$manager->first_name = $manager->first_name ?: "Менеджер";
$manager->last_name = $manager->last_name ?: "Стенда";
$manager->password = $manager->password ?: Illuminate\Support\Str::random(24);
$manager->is_active = true;
$manager->email_verified_at = $manager->email_verified_at ?: now();
$manager->save();
$manager->syncRoles([$managerRole->name]);
if ($agency !== null) {
    $manager->agencies()->syncWithoutDetaching([$agency->id]);
}
if (App\Models\Client::query()->count() === 0) {
    App\Models\Client::query()->create([
        "name" => "Тестовый клиент",
        "inn" => "7700000001",
        "initial_balance" => 0,
        "manager_id" => $manager->id,
        "ad_fee_type" => "three_percent",
    ]);
}
echo Illuminate\Support\Facades\Hash::check($pass, $user->fresh()->password) ? "admin_ok\n" : "admin_fail\n";
')"
  if ! printf '%s' "${admin_out}" | grep -q 'admin_ok'; then
    echo "ERROR: не удалось создать admin на стенде" >&2
    printf '%s\n' "${admin_out}" >&2
    exit 1
  fi
else
  php artisan migrate --force
fi

# Распаковываем public/build до записи deploy-commit.txt.
TMP_BUILD="${APP_DIR}/.build-tmp.$$"
trap 'rm -rf "${TMP_BUILD}"' EXIT
rm -rf "${TMP_BUILD}"
mkdir -p "${TMP_BUILD}" "${APP_DIR}/public/build"
tar -xf "${REMOTE_BUILD_TAR}" -C "${TMP_BUILD}"
rsync -rlDt --delete "${TMP_BUILD}/" "${APP_DIR}/public/build/"
chmod -R a+rX "${APP_DIR}/public/build"
if [[ ! -f "${APP_DIR}/public/build/manifest.json" ]]; then
  echo "ERROR: после распаковки public/build отсутствует manifest.json" >&2
  exit 1
fi

mkdir -p storage/app storage/framework/views/livewire/classes storage/framework/views/livewire/views bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;
php artisan optimize:clear
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
USER_APP
rm -f "${REMOTE_ADMIN_PASS_FILE}" "${REMOTE_BUILD_TAR}"

cat > "${FPM_POOL}" <<FPM
[casini-pr-${PR_NUMBER}]
user = ${STAND_USER}
group = ${STAND_USER}
listen = ${FPM_SOCK}
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 5
pm.process_idle_timeout = 30s
php_admin_value[open_basedir] = ${APP_DIR}:/tmp
FPM
systemctl reload php8.3-fpm

BASIC_AUTH_PASS=""
if [[ ! -s "${AUTH_HTPASSWD}" || ! -s "${AUTH_CRED_FILE}" ]]; then
  BASIC_AUTH_PASS="$(openssl rand -base64 15 | tr -d '/+=' | head -c 16)"
  BASIC_AUTH_HASH="$(printf '%s\n' "${BASIC_AUTH_PASS}" | openssl passwd -6 -stdin)"
  umask 077
  printf 'team:%s\n' "${BASIC_AUTH_HASH}" > "${AUTH_HTPASSWD}.tmp.$$"
  chown root:www-data "${AUTH_HTPASSWD}.tmp.$$"
  chmod 640 "${AUTH_HTPASSWD}.tmp.$$"
  mv -f "${AUTH_HTPASSWD}.tmp.$$" "${AUTH_HTPASSWD}"

  printf 'team:%s\n' "${BASIC_AUTH_PASS}" > "${AUTH_CRED_FILE}.tmp.$$"
  chmod 600 "${AUTH_CRED_FILE}.tmp.$$"
  mv -f "${AUTH_CRED_FILE}.tmp.$$" "${AUTH_CRED_FILE}"
fi

CERT_LIVE="/etc/letsencrypt/live/${HOST}"
if [[ -d "${CERT_LIVE}" ]]; then
  cat > "${NGINX_SITE}" <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name ${HOST};
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name ${HOST};
    root ${APP_DIR}/public;

    ssl_certificate ${CERT_LIVE}/fullchain.pem;
    ssl_certificate_key ${CERT_LIVE}/privkey.pem;
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;
    charset utf-8;

    auth_basic "PR Stand";
    auth_basic_user_file ${AUTH_HTPASSWD};

    location ^~ /.well-known/acme-challenge/ {
        auth_basic off;
        allow all;
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php\$ {
        fastcgi_pass unix:${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX
else
  cat > "${NGINX_SITE}" <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name ${HOST};
    root ${APP_DIR}/public;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;
    charset utf-8;

    auth_basic "PR Stand";
    auth_basic_user_file ${AUTH_HTPASSWD};

    location ^~ /.well-known/acme-challenge/ {
        auth_basic off;
        allow all;
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php\$ {
        fastcgi_pass unix:${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX
fi

ln -sfn "${NGINX_SITE}" "/etc/nginx/sites-enabled/${HOST}"
nginx -t
systemctl reload nginx

if [[ ! -d "/etc/letsencrypt/live/${HOST}" ]]; then
  certbot --nginx -d "${HOST}" --non-interactive --agree-tos --register-unsafely-without-email \
    || certbot --nginx -d "${HOST}" --non-interactive --agree-tos -m admin@casini.ru
  nginx -t
  systemctl reload nginx
fi

echo "STAND_OK ${HOST} ${COMMIT}"
if [[ -n "${STAND_ADMIN_PASS}" ]]; then
  echo "STAND_ADMIN_CREDENTIALS admin / ${STAND_ADMIN_PASS}"
fi
if [[ -n "${BASIC_AUTH_PASS}" ]]; then
  echo "STAND_BASIC_AUTH team / ${BASIC_AUTH_PASS}"
fi
REMOTE

echo "==> проверка страницы входа после сборки (HTTP 200 + форма + SHA ${COMMIT:0:7})"
ssh "${STAGING_HOST}" bash -s -- "${HOST}" "${AUTH_CRED_FILE}" "${COMMIT:0:7}" <<'REMOTE'
set -euo pipefail
HOST="$1"
AUTH_CRED_FILE="$2"
SHORT_SHA="$3"
CRED="$(tr -d '\r\n' < "${AUTH_CRED_FILE}")"
LOGIN_HTML="$(mktemp)"
trap 'rm -f "${LOGIN_HTML}"' EXIT
HTTP_CODE="$(curl -fsS -u "${CRED}" -o "${LOGIN_HTML}" -w '%{http_code}' "https://${HOST}/login")"
if [[ "${HTTP_CODE}" != "200" ]]; then
  echo "ERROR: ожидался HTTP 200 для https://${HOST}/login, получен ${HTTP_CODE}" >&2
  exit 1
fi
if ! grep -qE 'wire:submit\.prevent="login"|\$wire\.login\(\)' "${LOGIN_HTML}"; then
  echo "ERROR: на странице входа https://${HOST}/login не найдена форма Livewire" >&2
  exit 1
fi
if ! grep -qF "${SHORT_SHA}" "${LOGIN_HTML}"; then
  echo "ERROR: на странице входа https://${HOST}/login не виден SHA ${SHORT_SHA}" >&2
  exit 1
fi
echo "LOGIN_OK ${HOST} (http=${HTTP_CODE}, sha=${SHORT_SHA})"
REMOTE

echo "OK: https://${HOST} (${COMMIT:0:7})"
echo "Директ/Метрика: через дверь test.casini.ru (нужен OAUTH_BRIDGE_SECRET на тесте и стенде)"
