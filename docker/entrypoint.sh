#!/usr/bin/env bash
set -euo pipefail

# Render sets $PORT dynamically (commonly 10000). Default to 8080 locally.
PORT="${PORT:-8080}"
if [[ ! "${PORT}" =~ ^[0-9]+$ ]] || (( PORT < 1024 || PORT > 65535 )); then
    echo "[mythos] Invalid PORT '${PORT}'; must be an unprivileged numeric port (1024-65535)." >&2
    exit 1
fi
export PORT

# Run idempotent migrations automatically in production (or whenever AUTO_MIGRATE=true)
# Matches Config::autoMigrate() so existing Render deployments always stay up to date.
APP_ENV_LOWER="$(printf '%s' "${APP_ENV:-production}" | tr '[:upper:]' '[:lower:]')"
DEFAULT_AUTO_MIGRATE="false"
if [[ "${APP_ENV_LOWER}" == "production" ]]; then
    DEFAULT_AUTO_MIGRATE="true"
fi
AUTO_MIGRATE_LOWER="$(printf '%s' "${AUTO_MIGRATE:-${DEFAULT_AUTO_MIGRATE}}" | tr '[:upper:]' '[:lower:]')"
if [[ "${AUTO_MIGRATE_LOWER}" == "true" || "${AUTO_MIGRATE_LOWER}" == "1" || "${AUTO_MIGRATE_LOWER}" == "yes" || "${AUTO_MIGRATE_LOWER}" == "on" ]]; then
    if [[ -n "${DB_HOST:-}" ]]; then
        echo "[mythos] Running idempotent database migrations..."
        php /var/www/html/bin/migrate.php
    else
        echo "[mythos] AUTO_MIGRATE enabled, but DB_HOST is empty — skipping migrations."
    fi
fi

exec apache2-foreground
