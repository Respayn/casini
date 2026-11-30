#!/usr/bin/env bash
# Архив грязной рабочей копии /var/www/casini на staging перед чистой выкладкой master.
# Не трогает .env, storage, vendor.
set -euo pipefail

STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
APP_DIR="${APP_DIR:-/var/www/casini}"
STAMP="$(date +%Y%m%d-%H%M%S)"
ARCHIVE="/var/backups/casini-workdir-${STAMP}.tar.gz"

ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${ARCHIVE}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
ARCHIVE="$2"
mkdir -p /var/backups
cd "$(dirname "${APP_DIR}")"
tar \
  --exclude='casini/vendor' \
  --exclude='casini/node_modules' \
  --exclude='casini/storage' \
  --exclude='casini/.env' \
  --exclude='casini/.env.*' \
  --exclude='casini/public/build' \
  -czf "${ARCHIVE}" "$(basename "${APP_DIR}")"
ls -lh "${ARCHIVE}"
echo "BACKUP_OK ${ARCHIVE}"
REMOTE
