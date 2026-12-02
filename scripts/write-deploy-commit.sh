#!/usr/bin/env bash
# Пишет короткий/полный SHA выкладки в storage/app/deploy-commit.txt
set -euo pipefail

APP_DIR="${APP_DIR:-$(pwd)}"
COMMIT="${1:-}"

if [[ -z "${COMMIT}" ]]; then
  if [[ -d "${APP_DIR}/.git" ]]; then
    COMMIT="$(git -C "${APP_DIR}" rev-parse HEAD)"
  else
    echo "ERROR: укажите commit SHA или запускайте из git-копии" >&2
    exit 1
  fi
fi

mkdir -p "${APP_DIR}/storage/app"
printf '%s\n' "${COMMIT}" > "${APP_DIR}/storage/app/deploy-commit.txt"
echo "deploy-commit.txt <- ${COMMIT}"
