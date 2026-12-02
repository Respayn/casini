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
  shasum -a 256 "$1" | awk '{print $1}'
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
