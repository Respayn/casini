#!/usr/bin/env bash
# Паспорт и архив фронта после smoke на test.
# Можно подключать из тестов: без SSH и без выкладки.
# shellcheck shell=bash

pack_build_tar() {
  local build_dir="$1"
  local out_tar="$2"

  if [[ ! -d "${build_dir}" ]]; then
    echo "ERROR: нет каталога сборки ${build_dir}" >&2
    return 1
  fi

  if ! tar -C "${build_dir}" -czf "${out_tar}" .; then
    rm -f "${out_tar}"
    echo "ERROR: не удалось упаковать ${build_dir}" >&2
    return 1
  fi

  if [[ ! -s "${out_tar}" ]] || ! tar -tzf "${out_tar}" >/dev/null; then
    rm -f "${out_tar}"
    echo "ERROR: архив не читается ${out_tar}" >&2
    return 1
  fi
}

sha256_file() {
  if command -v shasum >/dev/null 2>&1; then
    shasum -a 256 "$1" | awk '{print $1}'
  else
    sha256sum "$1" | awk '{print $1}'
  fi
}

write_deploy_verified_json() {
  local out_json="$1"
  local commit="$2"
  local checksum="$3"
  local verified_at="${4:-$(date -u +"%Y-%m-%dT%H:%M:%SZ")}"

  if [[ -d "${out_json}" ]]; then
    echo "ERROR: путь метаданных является каталогом: ${out_json}" >&2
    return 1
  fi

  local out_dir
  out_dir="$(dirname "${out_json}")"
  mkdir -p "${out_dir}" || return 1

  local tmp_json
  tmp_json="$(mktemp "${out_dir}/deploy-verified.XXXXXX.json")" || return 1
  if ! cat > "${tmp_json}" <<JSON
{
  "commit": "${commit}",
  "build_sha256": "${checksum}",
  "verified_at": "${verified_at}"
}
JSON
  then
    rm -f "${tmp_json}"
    echo "ERROR: не удалось записать метаданные ${out_json}" >&2
    return 1
  fi

  if ! mv -f "${tmp_json}" "${out_json}"; then
    rm -f "${tmp_json}"
    echo "ERROR: не удалось сохранить метаданные ${out_json}" >&2
    return 1
  fi
}

# Публикует новый архив artifacts_dir/<commit>.tar.gz и паспорт.
# Повтор того же commit - ошибка: архив и паспорт не трогаем.
# Печатает checksum в stdout. При ошибке - ненулевой код, без записи паспорта.
publish_deploy_verified_artifact() {
  local build_dir="$1"
  local artifacts_dir="$2"
  local commit="$3"
  local verified_json="$4"

  mkdir -p "${artifacts_dir}" "$(dirname "${verified_json}")"

  local kept="${artifacts_dir}/${commit}.tar.gz"
  if [[ -f "${kept}" ]]; then
    echo "ERROR: архив для ${commit:0:7} уже есть, повторная публикация запрещена" >&2
    return 1
  fi

  local tmp_tar
  tmp_tar="$(mktemp "${TMPDIR:-/tmp}/casini-build-XXXXXX.tar.gz")"
  if ! pack_build_tar "${build_dir}" "${tmp_tar}"; then
    rm -f "${tmp_tar}"
    return 1
  fi

  mv "${tmp_tar}" "${kept}"

  local checksum
  checksum="$(sha256_file "${kept}")" || {
    rm -f "${kept}"
    return 1
  }
  if [[ ! "${checksum}" =~ ^[a-f0-9]{64}$ ]]; then
    rm -f "${kept}"
    echo "ERROR: не удалось посчитать контрольную сумму архива" >&2
    return 1
  fi

  if ! write_deploy_verified_json "${verified_json}" "${commit}" "${checksum}"; then
    rm -f "${kept}"
    return 1
  fi
  printf '%s\n' "${checksum}"
}

# Возвращает 0 только если для commit есть непустой архив и согласованный с ним deploy-verified.json.
is_deploy_release_published() {
  local artifacts_dir="$1"
  local verified_json="$2"
  local commit="$3"

  local tar_file="${artifacts_dir}/${commit}.tar.gz"
  if [[ ! -s "${tar_file}" || ! -f "${verified_json}" ]]; then
    return 1
  fi

  local actual_sum
  actual_sum="$(sha256_file "${tar_file}" 2>/dev/null || true)"
  if [[ ! "${actual_sum}" =~ ^[a-f0-9]{64}$ ]]; then
    return 1
  fi

  python3 - "${verified_json}" "${commit}" "${actual_sum}" <<'PY' >/dev/null 2>&1
import json
import sys

path, expected_commit, expected_sum = sys.argv[1], sys.argv[2], sys.argv[3]
with open(path, "r", encoding="utf-8") as fh:
    data = json.load(fh)
if not isinstance(data, dict):
    sys.exit(1)
if data.get("commit") != expected_commit or data.get("build_sha256") != expected_sum:
    sys.exit(1)
PY
}

cleanup_incomplete_deploy_release() {
  local artifacts_dir="$1"
  local commit="$2"
  local run_id="${3:-}"

  rm -f "${artifacts_dir}/${commit}.tar.gz"
  if [[ -n "${run_id}" ]]; then
    rm -f "${artifacts_dir}/${commit}.${run_id}.tar.gz.tmp"
  fi
}

finalize_deploy_artifact_pair() {
  local tmp_tar="$1"
  local target_tar="$2"
  local tmp_json="$3"
  local target_json="$4"

  if ! mv -f "${tmp_tar}" "${target_tar}"; then
    rm -f "${tmp_tar}" "${tmp_json}"
    return 1
  fi

  if ! mv -f "${tmp_json}" "${target_json}"; then
    rm -f "${target_tar}" "${tmp_tar}" "${tmp_json}"
    return 1
  fi
}
