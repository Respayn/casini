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
BUILD_WT=""

cleanup() {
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
NGINX_SITE="/etc/nginx/sites-available/${HOST}"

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
  gh pr view "${PR_NUMBER}" --json headRefName,url --jq '"\(.headRefName) \(.url)"'
}

case "${ACTION}" in
  down)
    echo "==> Удаляем стенд ${HOST}"
    ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${HOST}" "${DB_NAME}" "${NGINX_SITE}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
HOST="$2"
DB_NAME="$3"
NGINX_SITE="$4"
rm -f "/etc/nginx/sites-enabled/${HOST}"
rm -f "${NGINX_SITE}"
nginx -t && systemctl reload nginx
if [[ -d "${APP_DIR}" ]]; then
  rm -rf "${APP_DIR}"
fi
mysql -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`;" || true
mysql -e "DROP USER IF EXISTS '${DB_NAME}'@'localhost';" || true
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

echo "==> Поднимаем/обновляем стенд на сервере"
ssh "${STAGING_HOST}" bash -s -- \
  "${APP_DIR}" "${HOST}" "${DB_NAME}" "${TEST_APP_DIR}" "${BRANCH}" "${COMMIT}" "${ACTION}" "${NGINX_SITE}" \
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
REPO_URL="$(git -C "${TEST_APP_DIR}" remote get-url origin)"

if [[ ! -f "${TEST_APP_DIR}/.env" ]]; then
  echo "ERROR: нет ${TEST_APP_DIR}/.env для шаблона стенда" >&2
  exit 1
fi

if [[ ! -d "${APP_DIR}/.git" ]]; then
  git clone "${REPO_URL}" "${APP_DIR}"
fi
cd "${APP_DIR}"
git fetch origin "${BRANCH}"
git checkout -B "${BRANCH}" "origin/${BRANCH}"
git reset --hard "${COMMIT}"

# Свой короткий .env стенда (без DB_URL / почты / SESSION_DOMAIN / чужого APP_KEY)
if [[ ! -f .env ]]; then
  php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;' > /tmp/casini-pr-key.txt
  APP_KEY="$(cat /tmp/casini-pr-key.txt)"
  rm -f /tmp/casini-pr-key.txt
  DB_PASS="$(openssl rand -hex 16)"
  mysql -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  mysql -e "CREATE USER IF NOT EXISTS '${DB_NAME}'@'localhost' IDENTIFIED BY '${DB_PASS}';"
  mysql -e "GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_NAME}'@'localhost'; FLUSH PRIVILEGES;"

  python3 - <<PY
from pathlib import Path

src_map = {}
for line in Path("${TEST_APP_DIR}/.env").read_text().splitlines():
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
    "YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI",
    "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI",
    "OAUTH_BRIDGE_SECRET",
    "YANDEX_SMARTCAPTCHA_ENABLED", "YANDEX_SMARTCAPTCHA_CLIENT_KEY", "YANDEX_SMARTCAPTCHA_SERVER_KEY",
    "GOOGLE_SHEETS_CLIENT_ID", "GOOGLE_SHEETS_CLIENT_SECRET", "GOOGLE_SHEETS_REDIRECT_URI",
    "GOOGLE_SHEETS_SERVICE_ACCOUNT_JSON",
    "CALLIBRI_API_URL",
]
# SESSION_DOMAIN / DB_URL / MAIL_* намеренно не берём
forbidden = {"DB_URL", "SESSION_DOMAIN", "MAIL_MAILER", "MAIL_HOST", "MAIL_PORT", "MAIL_USERNAME", "MAIL_PASSWORD", "MAIL_FROM_ADDRESS", "MAIL_FROM_NAME", "MAIL_SCHEME"}
out = {k: src_map[k] for k in take if k in src_map and k not in forbidden}
out.update({
    "APP_URL": "https://${HOST}",
    "APP_KEY": """${APP_KEY}""",
    "DB_DATABASE": "${DB_NAME}",
    "DB_USERNAME": "${DB_NAME}",
    "DB_PASSWORD": "${DB_PASS}",
    "QUEUE_CONNECTION": "sync",
})
text = "\n".join(f"{k}={v}" for k, v in out.items()) + "\n"
if "DB_URL=" in text:
    raise SystemExit("DB_URL must not leak into stand .env")
if "SESSION_DOMAIN=" in text:
    raise SystemExit("SESSION_DOMAIN must not leak into stand .env")
if "DB_DATABASE=${DB_NAME}" not in text:
    raise SystemExit("DB_DATABASE for stand is wrong")
Path(".env").write_text(text)
PY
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
fi

composer install --no-dev --optimize-autoloader --no-interaction

if [[ "${ACTION}" == "up" ]]; then
  php artisan migrate --force
  php artisan db:seed --class=RolesTableSeeder --force || true
  php artisan db:seed --class=PermissionSeeder --force || true
  php artisan db:seed --class=IntegrationSeeder --force || true
  # Админ admin / admin1234 без UserSeeder (там пароль 123123)
  admin_out="$(php artisan tinker --execute="
\$role = Spatie\\Permission\\Models\\Role::findOrCreate('admin', 'web');
\$user = App\\Models\\User::query()->firstOrNew(['login' => 'admin']);
\$user->email = \$user->email ?: 'admin@example.com';
\$user->first_name = \$user->first_name ?: 'Admin';
\$user->last_name = \$user->last_name ?: 'Stand';
\$user->password = 'admin1234';
\$user->is_active = true;
\$user->email_verified_at = \$user->email_verified_at ?: now();
\$user->save();
\$user->syncRoles(['admin']);
echo 'admin_ok';
")"
  if ! printf '%s' "${admin_out}" | grep -q 'admin_ok'; then
    echo "ERROR: не удалось создать admin / admin1234 на стенде" >&2
    printf '%s\n' "${admin_out}" >&2
    exit 1
  fi
else
  php artisan migrate --force
fi

mkdir -p storage/app
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;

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

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php\$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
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

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php\$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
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
REMOTE

echo "==> public/build"
rsync -az --delete "${BUILD_WT}/public/build/" "${STAGING_HOST}:${APP_DIR}/public/build/"

echo "==> проверка страницы входа после сборки"
ssh "${STAGING_HOST}" bash -s -- "${HOST}" <<'REMOTE'
set -euo pipefail
HOST="$1"
curl -fsS -o /dev/null "https://${HOST}/login"
echo "LOGIN_OK ${HOST}"
REMOTE

echo "OK: https://${HOST} (${COMMIT:0:7})"
echo "Вход стенда: admin / admin1234"
echo "Директ/Метрика: через дверь test.casini.ru (нужен OAUTH_BRIDGE_SECRET на тесте и стенде)"
