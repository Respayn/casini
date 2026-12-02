#!/usr/bin/env bash
# Проверка, что БД совместимости является строго выделенной тестовой схемой
# и учётная запись ограничена только ею (без ролей и прав на другие схемы).
# shellcheck shell=bash

verify_isolated_compat_db() {
  if [[ -z "${COMPAT_DB:-}" || -z "${COMPAT_USER:-}" ]]; then
    echo "ERROR: не заданы COMPAT_DB или COMPAT_USER" >&2
    return 1
  fi
  if [[ "${COMPAT_DB}" == "${PROD_DB_NAME:-}" || "${COMPAT_USER}" == "${PROD_DB_USER:-}" ]]; then
    echo "ERROR: БД или пользователь совместимости совпадают с рабочими (${COMPAT_DB} / ${COMPAT_USER})" >&2
    return 1
  fi
  if [[ ! "${COMPAT_DB}" =~ ^casini_compat(_[0-9A-Za-z_]+)?$ ]]; then
    echo "ERROR: схема ${COMPAT_DB} не соответствует выделенной тестовой БД casini_compat*" >&2
    return 1
  fi

  if [[ "${COMPAT_CREATED_EPHEMERAL:-0}" != "1" ]]; then
    local grants
    grants="$(MYSQL_PWD="${COMPAT_PASS:-}" mysql -N -h "${COMPAT_HOST:-127.0.0.1}" -P "${COMPAT_PORT:-3306}" -u "${COMPAT_USER}" -e "SHOW GRANTS FOR CURRENT_USER();" 2>/dev/null || true)"
    if [[ -z "${grants}" ]]; then
      echo "ERROR: не удалось проверить права пользователя ${COMPAT_USER}" >&2
      return 1
    fi

    local current_role
    if ! current_role="$(MYSQL_PWD="${COMPAT_PASS:-}" mysql -N -h "${COMPAT_HOST:-127.0.0.1}" -P "${COMPAT_PORT:-3306}" -u "${COMPAT_USER}" -e "SELECT CURRENT_ROLE();" 2>/dev/null | tr -d '[:space:]')"; then
      echo "ERROR: не удалось проверить активную роль пользователя ${COMPAT_USER}" >&2
      return 1
    fi
    if [[ -n "${current_role}" && "${current_role}" != "NONE" && "${current_role}" != "NULL" ]]; then
      echo "ERROR: у пользователя ${COMPAT_USER} активна роль (${current_role}), что запрещено для изолированной проверки" >&2
      return 1
    fi

    if ! python3 - "${COMPAT_DB}" "${grants}" <<'PY'
import re
import sys

compat_db, grants = sys.argv[1], sys.argv[2]
expected_escaped_db = compat_db.replace("\\", "\\\\").replace("_", "\\_").replace("%", "\\%")
lines = [line.strip() for line in grants.splitlines() if line.strip()]
has_compat_grant = False

for line in lines:
    upper = line.upper()
    if not upper.startswith("GRANT "):
        continue
    # Назначение роли (например: GRANT `role` TO 'user'@'host') не содержит ` ON `
    if " ON " not in upper:
        sys.exit(1)
    if " ON *.*" in upper:
        if upper.startswith("GRANT USAGE ON *.*"):
            continue
        sys.exit(1)
    m = re.search(r"\bON\s+`?([^`.\s]+)`?\.", line, re.IGNORECASE)
    if not m:
        sys.exit(1)
    db = m.group(1)
    # В MariaDB/MySQL неэкранированный _ или % в имени БД в GRANT работает как wildcard.
    if db != expected_escaped_db:
        sys.exit(1)
    has_compat_grant = True

if not has_compat_grant:
    sys.exit(1)
PY
    then
      echo "ERROR: учётная запись ${COMPAT_USER} имеет лишние права (другие схемы/роли/*.*, неэкранированный wildcard) или не ограничена ${COMPAT_DB}" >&2
      return 1
    fi
  fi
}
