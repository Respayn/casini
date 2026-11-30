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
nginx -t && systemctl reload nginx || true
if [[ -d "${APP_DIR}" ]]; then
  rm -rf "${APP_DIR}"
fi
mysql -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`;" || true
mysql -e "DROP USER IF EXISTS '${DB_NAME}'@'localhost';" || true
# сертификат оставляем (может пригодиться); при желании: certbot delete --cert-name HOST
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

echo "==> Локально: checkout ветки PR и build"
git -C "${ROOT_DIR}" fetch origin "${BRANCH}"
(
  cd "${ROOT_DIR}"
  git checkout "origin/${BRANCH}"
  npm ci
  npm run build
)
COMMIT="$(git -C "${ROOT_DIR}" rev-parse "origin/${BRANCH}")"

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

# .env стенда: копия теста с заменой APP_URL/DB
if [[ ! -f .env ]]; then
  cp "${TEST_APP_DIR}/.env" .env
  # новый ключ приложения
  php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;' > /tmp/casini-pr-key.txt
  APP_KEY="$(cat /tmp/casini-pr-key.txt)"
  rm -f /tmp/casini-pr-key.txt
  DB_PASS="$(openssl rand -hex 16)"
  mysql -e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  mysql -e "CREATE USER IF NOT EXISTS '${DB_NAME}'@'localhost' IDENTIFIED BY '${DB_PASS}';"
  mysql -e "GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_NAME}'@'localhost'; FLUSH PRIVILEGES;"

  # правки .env без печати секретов
  python3 - <<PY
from pathlib import Path
p = Path(".env")
text = p.read_text()
repl = {
  "APP_URL": "https://${HOST}",
  "APP_KEY": """${APP_KEY}""",
  "DB_DATABASE": "${DB_NAME}",
  "DB_USERNAME": "${DB_NAME}",
  "DB_PASSWORD": "${DB_PASS}",
  "QUEUE_CONNECTION": "sync",
}
# OAuth redirect остаётся на test.casini.ru (дверь)
for line in list(text.splitlines()):
    pass
out = []
seen = set()
for line in text.splitlines():
    if not line or line.startswith("#") or "=" not in line:
        out.append(line)
        continue
    k, _, v = line.partition("=")
    if k in repl:
        out.append(f"{k}={repl[k]}")
        seen.add(k)
    else:
        out.append(line)
for k, v in repl.items():
    if k not in seen:
        out.append(f"{k}={v}")
p.write_text("\n".join(out) + "\n")
PY
fi

composer install --no-dev --optimize-autoloader --no-interaction

if [[ "${ACTION}" == "up" ]]; then
  php artisan migrate --force
  php artisan db:seed --class=RolesTableSeeder --force || true
  php artisan db:seed --class=PermissionSeeder --force || true
  php artisan db:seed --class=UserSeeder --force || true
  php artisan db:seed --class=IntegrationSeeder --force || true
else
  php artisan migrate --force
fi

mkdir -p storage/app
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;

# nginx site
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
ln -sfn "${NGINX_SITE}" "/etc/nginx/sites-enabled/${HOST}"
nginx -t
systemctl reload nginx

if [[ ! -d "/etc/letsencrypt/live/${HOST}" ]]; then
  certbot --nginx -d "${HOST}" --non-interactive --agree-tos --register-unsafely-without-email || \
    certbot --nginx -d "${HOST}" --non-interactive --agree-tos -m admin@casini.ru || true
fi

# Очередь / cron стенда не подключаем
echo "STAND_OK ${HOST} ${COMMIT}"
REMOTE

echo "==> public/build"
rsync -az --delete "${ROOT_DIR}/public/build/" "${STAGING_HOST}:${APP_DIR}/public/build/"

echo "OK: https://${HOST} (${COMMIT:0:7})"
echo "Вход стенда: admin / admin1234 (если UserSeeder как на smoke)"
echo "Директ/Метрика: через дверь test.casini.ru (нужен OAUTH_BRIDGE_SECRET на тесте и стенде)"
