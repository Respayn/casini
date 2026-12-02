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
BUILD_WT=""
SRC_TAR=""
BUILD_TAR=""

cleanup() {
  if [[ -n "${SRC_TAR}" && -f "${SRC_TAR}" ]]; then
    rm -f "${SRC_TAR}"
  fi
  if [[ -n "${BUILD_TAR}" && -f "${BUILD_TAR}" ]]; then
    rm -f "${BUILD_TAR}"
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

resolve_branch() {
  (cd "${ROOT_DIR}" && gh pr view "${PR_NUMBER}" --json headRefName,url --jq '"\(.headRefName) \(.url)"')
}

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
rm -f "/etc/nginx/sites-enabled/${HOST}"
rm -f "${NGINX_SITE}" "${AUTH_HTPASSWD}" "${AUTH_CRED_FILE}" "${FPM_POOL}"
systemctl reload php8.3-fpm || true
nginx -t && systemctl reload nginx
if [[ -d "${APP_DIR}" ]]; then
  rm -rf "${APP_DIR}"
fi
mysql -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`;" || true
mysql -e "DROP USER IF EXISTS '${DB_NAME}'@'localhost';" || true
if id -u "${STAND_USER}" >/dev/null 2>&1; then
  userdel "${STAND_USER}" || true
fi
echo "DOWN_OK ${HOST}"
REMOTE
    echo "OK: стенд ${HOST} удалён"
    exit 0
    ;;
esac

require_disk

BRANCH_INFO="$(resolve_branch)"
BRANCH="$(echo "${BRANCH_INFO}" | awk '{print $1}')"
PR_URL="$(echo "${BRANCH_INFO}" | awk '{print $2}')"
echo "PR #${PR_NUMBER} branch=${BRANCH} ${PR_URL}"

echo "==> Локально: worktree ветки PR и build"
git -C "${ROOT_DIR}" fetch origin "${BRANCH}"
COMMIT="$(git -C "${ROOT_DIR}" rev-parse "origin/${BRANCH}")"
BUILD_WT="$(mktemp -d "${TMPDIR:-/tmp}/casini-pr-build.XXXXXX")"
git -C "${ROOT_DIR}" worktree add --detach "${BUILD_WT}" "${COMMIT}"
(
  cd "${BUILD_WT}"
  # Livewire подключается из vendor/…/livewire.esm; без composer сборка Vite падает.
  COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-progress
  npm ci
  npm run build
)

echo "==> Подготовка системного пользователя и каталога стенда (${STAND_USER})"
ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${STAND_USER}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
STAND_USER="$2"
if ! id -u "${STAND_USER}" >/dev/null 2>&1; then
  useradd --system --no-create-home --shell /usr/sbin/nologin "${STAND_USER}"
fi
mkdir -p "${APP_DIR}"
chown "${STAND_USER}:www-data" "${APP_DIR}"
chmod 750 "${APP_DIR}"
REMOTE

echo "==> Доставка кода ${COMMIT:0:7} на стенд от имени ${STAND_USER}"
SRC_TAR="$(mktemp "${TMPDIR:-/tmp}/casini-pr-src.XXXXXX.tar")"
git -C "${BUILD_WT}" archive --format=tar "${COMMIT}" -o "${SRC_TAR}"
REMOTE_SRC_TAR="$(ssh "${STAGING_HOST}" "mktemp /tmp/casini-pr-${PR_NUMBER}-src.XXXXXX.tar")"
if ! scp -q "${SRC_TAR}" "${STAGING_HOST}:${REMOTE_SRC_TAR}"; then
  ssh "${STAGING_HOST}" "rm -f '${REMOTE_SRC_TAR}'" >/dev/null 2>&1 || true
  echo "ERROR: не удалось загрузить архив кода на сервер" >&2
  exit 1
fi

ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${STAND_USER}" "${REMOTE_SRC_TAR}" <<'SYNC_CODE'
set -euo pipefail
APP_DIR="$1"
STAND_USER="$2"
REMOTE_SRC_TAR="$3"
trap 'rm -f "${REMOTE_SRC_TAR}"' EXIT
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
rsync -a --delete \
  --exclude='.env' \
  --exclude='storage' \
  --exclude='vendor' \
  --exclude='public/build' \
  --exclude=".sync-tmp.$$" \
  "${TMP_SYNC}/" "${APP_DIR}/"
if [[ ! -f "${APP_DIR}/artisan" || ! -f "${APP_DIR}/composer.json" ]]; then
  echo "ERROR: после распаковки кода отсутствуют artisan или composer.json в ${APP_DIR}" >&2
  exit 1
fi
USER_SYNC
SYNC_CODE

echo "==> Поднимаем/обновляем стенд на сервере (изоляция под ${STAND_USER})"
ssh "${STAGING_HOST}" bash -s -- \
  "${APP_DIR}" "${HOST}" "${DB_NAME}" "${TEST_APP_DIR}" "${BRANCH}" "${COMMIT}" "${ACTION}" "${NGINX_SITE}" "${STAND_USER}" "${FPM_POOL}" "${FPM_SOCK}" "${AUTH_HTPASSWD}" "${PR_NUMBER}" "${PR_STAND_ENV_TEMPLATE}" "${AUTH_CRED_FILE}" \
  <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
HOST="$2"
DB_NAME="$3"
TEST_APP_DIR="$4"
BRANCH="$5"
COMMIT="$6"
ACTION="$7"
NGINX_SITE="$8"
STAND_USER="$9"
FPM_POOL="${10}"
FPM_SOCK="${11}"
AUTH_HTPASSWD="${12}"
PR_NUMBER="${13}"
PR_STAND_ENV_TEMPLATE="${14}"
AUTH_CRED_FILE="${15}"

if [[ ! -f "${TEST_APP_DIR}/.env" ]]; then
  echo "ERROR: нет ${TEST_APP_DIR}/.env для шаблона стенда" >&2
  exit 1
fi

# Готовим разрешённые настройки окружения от root и передаём в STAND_USER через stdin (root не пишет в APP_DIR).
ENV_PAYLOAD_JSON="$(python3 - "${TEST_APP_DIR}/.env" "${PR_STAND_ENV_TEMPLATE}" <<'PY'
import json
from pathlib import Path
import sys

test_env_path, tpl_path = Path(sys.argv[1]), Path(sys.argv[2])
src_map = {}
for line in test_env_path.read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    src_map[k] = v

take = [
    "APP_NAME", "APP_ENV", "APP_DEBUG", "LOG_CHANNEL",
    "DB_CONNECTION", "DB_HOST", "DB_PORT",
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

base_env = {k: src_map[k] for k in take if k in src_map and k not in forbidden}
tpl_env = {}
if tpl_path.is_file():
    for line in tpl_path.read_text().splitlines():
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, _, v = line.partition("=")
        if k in allowed_integration_keys:
            tpl_env[k] = v

print(json.dumps({"base": base_env, "tpl": tpl_env}))
PY
)"

DB_PASS=""
if ! sudo -H -u "${STAND_USER}" test -f "${APP_DIR}/.env"; then
  DB_PASS="$(openssl rand -hex 16)"
  DB_NAME_GRANT="${DB_NAME//_/\\_}"
  DB_NAME_GRANT="${DB_NAME_GRANT//%/\\%}"
  mysql -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  mysql -e "CREATE USER IF NOT EXISTS '${DB_NAME}'@'localhost' IDENTIFIED BY '${DB_PASS}';"
  mysql -e "ALTER USER '${DB_NAME}'@'localhost' IDENTIFIED BY '${DB_PASS}';"
  mysql -e "GRANT ALL PRIVILEGES ON \`${DB_NAME_GRANT}\`.* TO '${DB_NAME}'@'localhost'; FLUSH PRIVILEGES;"
fi

# Свой короткий .env стенда собирает сам STAND_USER (без DB_URL / почты / SESSION_DOMAIN / чужого APP_KEY).
# Передаём JSON через отдельный файл (не смешивая pipe и heredoc на stdin).
ENV_JSON_FILE="$(mktemp "/tmp/casini-pr-${PR_NUMBER}-env.XXXXXX.json")"
trap 'rm -f "${ENV_JSON_FILE:-}"' EXIT
printf '%s\n' "${ENV_PAYLOAD_JSON}" > "${ENV_JSON_FILE}"
chown "${STAND_USER}:${STAND_USER}" "${ENV_JSON_FILE}"
chmod 600 "${ENV_JSON_FILE}"

sudo -H -u "${STAND_USER}" /bin/bash -s -- "${APP_DIR}" "${HOST}" "${DB_NAME}" "${DB_PASS}" "${ENV_JSON_FILE}" <<'USER_ENV'
set -euo pipefail
APP_DIR="$1"
HOST="$2"
DB_NAME="$3"
DB_PASS="$4"
ENV_JSON_FILE="$5"
cd "${APP_DIR}"

if [[ ! -f .env ]]; then
  APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;')"
  python3 - "${HOST}" "${DB_NAME}" "${DB_PASS}" "${APP_KEY}" "${ENV_JSON_FILE}" <<'PY'
import json
from pathlib import Path
import sys

host, db_name, db_pass, app_key, payload = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4], json.loads(Path(sys.argv[5]).read_text())
out = dict(payload.get("base", {}))
out.update(payload.get("tpl", {}))
out.update({
    "APP_URL": f"https://{host}",
    "APP_KEY": app_key,
    "DB_DATABASE": db_name,
    "DB_USERNAME": db_name,
    "DB_PASSWORD": db_pass,
    "QUEUE_CONNECTION": "sync",
})
text = "\n".join(f"{k}={v}" for k, v in out.items()) + "\n"
if "DB_URL=" in text:
    raise SystemExit("DB_URL must not leak into stand .env")
if "SESSION_DOMAIN=" in text:
    raise SystemExit("SESSION_DOMAIN must not leak into stand .env")
if f"DB_DATABASE={db_name}" not in text:
    raise SystemExit("DB_DATABASE for stand is wrong")
Path(".env").write_text(text)
PY
else
  python3 - "${HOST}" "${DB_NAME}" "${ENV_JSON_FILE}" <<'PY'
import json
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
cur_map["DB_DATABASE"] = db_name
cur_map["QUEUE_CONNECTION"] = "sync"
env_path.write_text("\n".join(f"{k}={v}" for k, v in cur_map.items()) + "\n")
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
chmod 600 .env
USER_ENV
rm -f "${ENV_JSON_FILE}"
trap - EXIT

if ! sudo -H -u "${STAND_USER}" test -s "${APP_DIR}/.env" || \
   ! sudo -H -u "${STAND_USER}" grep -q '^APP_KEY=base64:' "${APP_DIR}/.env" || \
   ! sudo -H -u "${STAND_USER}" grep -q "^DB_DATABASE=${DB_NAME}$" "${APP_DIR}/.env"; then
  echo "ERROR: .env стенда не создан или не прошёл проверку (${APP_DIR}/.env)" >&2
  exit 1
fi

STAND_ADMIN_PASS=""
if [[ "${ACTION}" == "up" ]]; then
  STAND_ADMIN_PASS="$(openssl rand -base64 15 | tr -d '/+=' | head -c 16)"
fi

sudo -H -u "${STAND_USER}" /bin/bash -s -- "${APP_DIR}" "${ACTION}" "${COMMIT}" "${STAND_ADMIN_PASS}" <<'USER_APP'
set -euo pipefail
APP_DIR="$1"
ACTION="$2"
COMMIT="$3"
STAND_ADMIN_PASS="$4"
cd "${APP_DIR}"

composer install --no-dev --optimize-autoloader --no-interaction

if [[ "${ACTION}" == "up" ]]; then
  php artisan migrate --force
  php artisan db:seed --class=RolesTableSeeder --force || true
  php artisan db:seed --class=PermissionSeeder --force || true
  php artisan db:seed --class=IntegrationSeeder --force || true
  admin_out="$(php artisan tinker --execute="
\$role = Spatie\\Permission\\Models\\Role::findOrCreate('admin', 'web');
\$user = App\\Models\\User::query()->firstOrNew(['login' => 'admin']);
\$user->email = \$user->email ?: 'admin@example.com';
\$user->first_name = \$user->first_name ?: 'Admin';
\$user->last_name = \$user->last_name ?: 'Stand';
\$user->password = '${STAND_ADMIN_PASS}';
\$user->is_active = true;
\$user->email_verified_at = \$user->email_verified_at ?: now();
\$user->save();
\$user->syncRoles(['admin']);
echo Illuminate\\Support\\Facades\\Hash::check('${STAND_ADMIN_PASS}', \$user->fresh()->password) ? 'admin_ok' : 'admin_fail';
")"
  if ! printf '%s' "${admin_out}" | grep -q 'admin_ok'; then
    echo "ERROR: не удалось создать admin на стенде" >&2
    printf '%s\n' "${admin_out}" >&2
    exit 1
  fi
else
  php artisan migrate --force
fi

mkdir -p storage/app storage/framework/views/livewire/classes storage/framework/views/livewire/views bootstrap/cache
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;
USER_APP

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
if [[ ! -f "${AUTH_HTPASSWD}" ]]; then
  BASIC_AUTH_PASS="$(openssl rand -base64 15 | tr -d '/+=' | head -c 16)"
  python3 - "${AUTH_HTPASSWD}" "team" "${BASIC_AUTH_PASS}" <<'PY'
import crypt, sys
path, user, password = sys.argv[1], sys.argv[2], sys.argv[3]
hashed = crypt.crypt(password, crypt.mksalt(crypt.METHOD_SHA512))
with open(path, "w", encoding="utf-8") as fh:
    fh.write(f"{user}:{hashed}\n")
PY
  chmod 640 "${AUTH_HTPASSWD}"
  chown root:www-data "${AUTH_HTPASSWD}"
  printf 'team:%s\n' "${BASIC_AUTH_PASS}" > "${AUTH_CRED_FILE}"
  chmod 600 "${AUTH_CRED_FILE}"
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

echo "==> public/build"
BUILD_TAR="$(mktemp "${TMPDIR:-/tmp}/casini-pr-build.XXXXXX.tar")"
tar -C "${BUILD_WT}/public/build" -cf "${BUILD_TAR}" .
REMOTE_BUILD_TAR="$(ssh "${STAGING_HOST}" "mktemp /tmp/casini-pr-${PR_NUMBER}-build.XXXXXX.tar")"
if ! scp -q "${BUILD_TAR}" "${STAGING_HOST}:${REMOTE_BUILD_TAR}"; then
  ssh "${STAGING_HOST}" "rm -f '${REMOTE_BUILD_TAR}'" >/dev/null 2>&1 || true
  echo "ERROR: не удалось загрузить public/build на сервер" >&2
  exit 1
fi

ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${STAND_USER}" "${REMOTE_BUILD_TAR}" <<'SYNC_BUILD'
set -euo pipefail
APP_DIR="$1"
STAND_USER="$2"
REMOTE_BUILD_TAR="$3"
trap 'rm -f "${REMOTE_BUILD_TAR}"' EXIT
chown "${STAND_USER}:${STAND_USER}" "${REMOTE_BUILD_TAR}"
chmod 600 "${REMOTE_BUILD_TAR}"

sudo -H -u "${STAND_USER}" /bin/bash -s -- "${APP_DIR}" "${REMOTE_BUILD_TAR}" <<'USER_BUILD'
set -euo pipefail
APP_DIR="$1"
REMOTE_BUILD_TAR="$2"
TMP_BUILD="${APP_DIR}/.build-tmp.$$"
trap 'rm -rf "${TMP_BUILD}"' EXIT
rm -rf "${TMP_BUILD}"
mkdir -p "${TMP_BUILD}" "${APP_DIR}/public/build"
tar -xf "${REMOTE_BUILD_TAR}" -C "${TMP_BUILD}"
rsync -a --delete "${TMP_BUILD}/" "${APP_DIR}/public/build/"
chmod -R a+rX "${APP_DIR}/public/build"
if [[ ! -f "${APP_DIR}/public/build/manifest.json" ]]; then
  echo "ERROR: после распаковки public/build отсутствует manifest.json" >&2
  exit 1
fi
USER_BUILD
SYNC_BUILD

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
