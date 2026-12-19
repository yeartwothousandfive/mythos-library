#!/usr/bin/env bash
set -euo pipefail

# Render sets $PORT dynamically (commonly 10000). Default to 8080 locally.
PORT="${PORT:-8080}"
if [[ ! "${PORT}" =~ ^[0-9]+$ ]] || (( PORT < 1024 || PORT > 65535 )); then
    echo "[mythos] Invalid PORT '${PORT}'; must be an unprivileged numeric port (1024-65535)." >&2
    exit 1
fi
export PORT

# Run idempotent migrations automatically only when explicitly enabled (matches Config::autoMigrate() and render.yaml)
AUTO_MIGRATE_LOWER="$(printf '%s' "${AUTO_MIGRATE:-false}" | tr '[:upper:]' '[:lower:]')"
if [[ "${AUTO_MIGRATE_LOWER}" == "true" || "${AUTO_MIGRATE_LOWER}" == "1" || "${AUTO_MIGRATE_LOWER}" == "yes" || "${AUTO_MIGRATE_LOWER}" == "on" ]]; then
    if [[ -n "${DB_HOST:-}" ]]; then
        echo "[mythos] Running idempotent database migrations..."
        php /var/www/html/bin/migrate.php
    else
        echo "[mythos] AUTO_MIGRATE enabled, but DB_HOST is empty — skipping migrations."
    fi
fi

exec apache2-foreground
