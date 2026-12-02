#!/usr/bin/env bash
# Чистая выкладка origin/master на test.casini.ru (/var/www/casini).
# Базу и .env не трогает. Точечный накат веток сюда запрещён.
# Сборка фронта - из временного git worktree точного SHA, текущую ветку не переключает.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
# shellcheck source=lib/deploy-verified-artifact.sh
source "${ROOT_DIR}/scripts/lib/deploy-verified-artifact.sh"

STAGING_HOST="${STAGING_HOST:-root@193.107.239.233}"
APP_DIR="${APP_DIR:-/var/www/casini}"
DEPLOY_META_DIR="${DEPLOY_META_DIR:-/var/lib/casini-deploy}"
TEST_LOGIN_URL="${TEST_LOGIN_URL:-https://test.casini.ru/login}"
BRANCH="${BRANCH:-master}"
MIN_FREE_MB="${MIN_FREE_MB:-800}"
RUN_ID="${RUN_ID:-$(date +%s)-$$-${RANDOM}}"
LOCK_DIR="${LOCK_DIR:-/var/lock/casini-deploy-test.lock}"
LOCK_HELD=0
BUILD_WT=""

cleanup() {
  if [[ "${LOCK_HELD}" == "1" ]]; then
    ssh "${STAGING_HOST}" "if [[ -f '${LOCK_DIR}/run_id' ]] && [[ \"\$(cat '${LOCK_DIR}/run_id' 2>/dev/null)\" == '${RUN_ID}' ]]; then rm -rf '${LOCK_DIR}'; fi" >/dev/null 2>&1 || true
  fi
  if [[ -n "${BUILD_WT}" && -d "${BUILD_WT}" ]]; then
    git -C "${ROOT_DIR}" worktree remove --force "${BUILD_WT}" >/dev/null 2>&1 || rm -rf "${BUILD_WT}"
  fi
}
trap cleanup EXIT

echo "==> Проверка свободного места и захват блокировки на staging (run_id=${RUN_ID})"
ssh "${STAGING_HOST}" bash -s -- "${MIN_FREE_MB}" "${LOCK_DIR}" "${RUN_ID}" <<'REMOTE'
set -euo pipefail
MIN_FREE_MB="$1"
LOCK_DIR="$2"
RUN_ID="$3"
AVAIL_KB="$(df -Pk / | awk 'NR==2{print $4}')"
AVAIL_MB=$((AVAIL_KB / 1024))
echo "free=${AVAIL_MB}MB"
if (( AVAIL_MB < MIN_FREE_MB )); then
  echo "ERROR: мало места на диске (нужно >= ${MIN_FREE_MB}MB)" >&2
  exit 1
fi
if ! mkdir "${LOCK_DIR}" 2>/dev/null; then
  HOLDER="$(cat "${LOCK_DIR}/run_id" 2>/dev/null || echo 'unknown')"
  echo "ERROR: выкладка на test уже выполняется другим запуском (lock=${LOCK_DIR}, run_id=${HOLDER})" >&2
  exit 1
fi
printf '%s\n' "${RUN_ID}" > "${LOCK_DIR}/run_id"
REMOTE
LOCK_HELD=1

echo "==> Локально: fetch + короткий SHA origin/${BRANCH}"
git -C "${ROOT_DIR}" fetch origin "${BRANCH}"
COMMIT="$(git -C "${ROOT_DIR}" rev-parse "origin/${BRANCH}")"
SHORT="$(git -C "${ROOT_DIR}" rev-parse --short "${COMMIT}")"
echo "commit=${COMMIT} short=${SHORT}"

echo "==> Проверка: этот SHA ещё не выкладывали на test"
HELPERS_CHECK="$(declare -f sha256_file is_deploy_release_published cleanup_incomplete_deploy_release)"
ssh "${STAGING_HOST}" bash -s -- "${DEPLOY_META_DIR}" "${COMMIT}" "${SHORT}" "${RUN_ID}" <<REMOTE
set -euo pipefail
DEPLOY_META_DIR="\$1"
COMMIT="\$2"
SHORT="\$3"
RUN_ID="\$4"
${HELPERS_CHECK}
ARTIFACTS_DIR="\${DEPLOY_META_DIR}/artifacts"
VERIFIED_JSON="\${DEPLOY_META_DIR}/deploy-verified.json"
if is_deploy_release_published "\${ARTIFACTS_DIR}" "\${VERIFIED_JSON}" "\${COMMIT}"; then
  echo "ERROR: релиз \${SHORT} уже опубликован и подтверждён на test, повторная выкладка того же коммита запрещена" >&2
  exit 1
fi
if [[ -e "\${ARTIFACTS_DIR}/\${COMMIT}.tar.gz" ]]; then
  echo "WARN: найдена неполная публикация \${SHORT} на test — очищаем остатки и повторяем выкладку" >&2
  cleanup_incomplete_deploy_release "\${ARTIFACTS_DIR}" "\${COMMIT}" "\${RUN_ID}"
fi
REMOTE

BUILD_WT="$(mktemp -d "${TMPDIR:-/tmp}/casini-test-build.XXXXXX")"
echo "==> Worktree сборки: ${BUILD_WT} @ ${SHORT}"
git -C "${ROOT_DIR}" worktree add --detach "${BUILD_WT}" "${COMMIT}"

echo "==> Сборка фронта из worktree SHA"
(
  cd "${BUILD_WT}"
  # Livewire подключается из vendor/…/livewire.esm; без composer сборка Vite падает.
  COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-progress
  npm ci
  npm run build
)

echo "==> На сервере: clean checkout origin/${BRANCH}"
ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${BRANCH}" "${COMMIT}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
BRANCH="$2"
COMMIT="$3"
cd "${APP_DIR}"
git fetch origin "+refs/heads/${BRANCH}:refs/remotes/origin/${BRANCH}" "${COMMIT}"
git reset --hard "${COMMIT}"
git clean -fd \
  -e .env \
  -e .env.bak-mail-20260716132103 \
  -e storage \
  -e vendor \
  -e node_modules \
  -e public/build \
  -e .config
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
sudo -u www-data php artisan migrate --force
REMOTE

echo "==> Выкладка public/build"
rsync -az --delete "${BUILD_WT}/public/build/" "${STAGING_HOST}:${APP_DIR}/public/build/"

echo "==> Запись версии и права"
ssh "${STAGING_HOST}" bash -s -- "${APP_DIR}" "${COMMIT}" <<'REMOTE'
set -euo pipefail
APP_DIR="$1"
COMMIT="$2"
cd "${APP_DIR}"
mkdir -p storage/app
printf '%s\n' "${COMMIT}" > storage/app/deploy-commit.txt
bash scripts/staging-fix-permissions.sh --clear
REMOTE

echo "==> Smoke"
ssh "${STAGING_HOST}" "cd ${APP_DIR} && bash scripts/staging-smoke.sh"

echo "==> Проверка отображения ${SHORT} на ${TEST_LOGIN_URL}"
SHOWN_TEST_SHA="$(curl -fsS --max-time 20 "${TEST_LOGIN_URL}" | grep -oE "${SHORT}" | head -1 || true)"
if [[ "${SHOWN_TEST_SHA}" != "${SHORT}" ]]; then
  echo "ERROR: на ${TEST_LOGIN_URL} не виден ожидаемый SHA ${SHORT}" >&2
  exit 1
fi

echo "==> Проверенный артефакт фронта (после smoke)"
ARTIFACT_DIR="${BUILD_WT}/.deploy-artifact"
LOCAL_ARTIFACTS="${ARTIFACT_DIR}/artifacts"
mkdir -p "${LOCAL_ARTIFACTS}"
ssh "${STAGING_HOST}" "mkdir -p ${DEPLOY_META_DIR}/artifacts && chmod 755 ${DEPLOY_META_DIR} ${DEPLOY_META_DIR}/artifacts"

set +e
CHECKSUM="$(publish_deploy_verified_artifact \
  "${BUILD_WT}/public/build" \
  "${LOCAL_ARTIFACTS}" \
  "${COMMIT}" \
  "${ARTIFACT_DIR}/deploy-verified.json")"
PUBLISH_RC=$?
set -e
if (( PUBLISH_RC != 0 )) || [[ ! "${CHECKSUM}" =~ ^[a-f0-9]{64}$ ]]; then
  echo "ERROR: не удалось опубликовать архив фронта для ${SHORT}" >&2
  exit 1
fi

REMOTE_TAR_TMP="${DEPLOY_META_DIR}/artifacts/${COMMIT}.${RUN_ID}.tar.gz.tmp"
REMOTE_JSON_TMP="${DEPLOY_META_DIR}/deploy-verified.${COMMIT}.${RUN_ID}.json.tmp"
if ! scp -q "${LOCAL_ARTIFACTS}/${COMMIT}.tar.gz" "${STAGING_HOST}:${REMOTE_TAR_TMP}" || \
   ! scp -q "${ARTIFACT_DIR}/deploy-verified.json" "${STAGING_HOST}:${REMOTE_JSON_TMP}"; then
  ssh "${STAGING_HOST}" "rm -f '${REMOTE_TAR_TMP}' '${REMOTE_JSON_TMP}'" || true
  echo "ERROR: не удалось загрузить артефакты фронта на test для ${SHORT}" >&2
  exit 1
fi
HELPERS_FINALIZE="$(declare -f finalize_deploy_artifact_pair)"
ssh "${STAGING_HOST}" bash -s -- "${DEPLOY_META_DIR}" "${COMMIT}" "${REMOTE_TAR_TMP}" "${REMOTE_JSON_TMP}" <<REMOTE
set -euo pipefail
DEPLOY_META_DIR="\$1"
COMMIT="\$2"
REMOTE_TAR_TMP="\$3"
REMOTE_JSON_TMP="\$4"
${HELPERS_FINALIZE}
finalize_deploy_artifact_pair \
  "\${REMOTE_TAR_TMP}" \
  "\${DEPLOY_META_DIR}/artifacts/\${COMMIT}.tar.gz" \
  "\${REMOTE_JSON_TMP}" \
  "\${DEPLOY_META_DIR}/deploy-verified.json"
chown root:root "\${DEPLOY_META_DIR}" "\${DEPLOY_META_DIR}/artifacts" "\${DEPLOY_META_DIR}/deploy-verified.json" "\${DEPLOY_META_DIR}/artifacts/\${COMMIT}.tar.gz"
chmod 755 "\${DEPLOY_META_DIR}" "\${DEPLOY_META_DIR}/artifacts"
chmod 644 "\${DEPLOY_META_DIR}/deploy-verified.json" "\${DEPLOY_META_DIR}/artifacts/\${COMMIT}.tar.gz"
REMOTE

echo "OK: https://test.casini.ru на ${SHORT} (verified ${CHECKSUM:0:12}…)"
