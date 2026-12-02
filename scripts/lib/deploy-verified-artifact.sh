#!/usr/bin/env bash
# Паспорт и архив фронта после smoke на test.
# Можно подключать из тестов: без SSH и без выкладки.
# shellcheck shell=bash

pack_build_tar() {
  local build_dir="$1"
  local out_tar="$2"
  tar -C "${build_dir}" -czf "${out_tar}" .
}

sha256_file() {
  shasum -a 256 "$1" | awk '{print $1}'
}

write_deploy_verified_json() {
  local out_json="$1"
  local commit="$2"
  local checksum="$3"
  local verified_at="${4:-$(date -u +"%Y-%m-%dT%H:%M:%SZ")}"
  cat > "${out_json}" <<JSON
{
  "commit": "${commit}",
  "build_sha256": "${checksum}",
  "verified_at": "${verified_at}"
}
JSON
}

# Паспорт описывает архив, который останется в artifacts_dir/<commit>.tar.gz.
# Если архив уже есть - новый не затирает, сумма берётся со старого файла.
# Печатает checksum в stdout.
publish_deploy_verified_artifact() {
  local build_dir="$1"
  local artifacts_dir="$2"
  local commit="$3"
  local verified_json="$4"

  mkdir -p "${artifacts_dir}" "$(dirname "${verified_json}")"

  local kept="${artifacts_dir}/${commit}.tar.gz"
  local tmp_tar
  tmp_tar="$(mktemp "${TMPDIR:-/tmp}/casini-build-XXXXXX.tar.gz")"
  pack_build_tar "${build_dir}" "${tmp_tar}"

  local checksum
  if [[ -f "${kept}" ]]; then
    checksum="$(sha256_file "${kept}")"
    rm -f "${tmp_tar}"
  else
    mv "${tmp_tar}" "${kept}"
    checksum="$(sha256_file "${kept}")"
  fi

  write_deploy_verified_json "${verified_json}" "${commit}" "${checksum}"
  printf '%s\n' "${checksum}"
}
