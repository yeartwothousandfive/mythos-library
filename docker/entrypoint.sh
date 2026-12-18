#!/usr/bin/env bash
set -euo pipefail

# Render sets $PORT dynamically (commonly 10000). Default to 8080 locally.
PORT="${PORT:-8080}"

# Idempotent port update so container restarts always bind cleanly to $PORT
sed -i -E "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Optional automatic idempotent migrations on startup (ideal for Render Free tier)
AUTO_MIGRATE_LOWER="$(printf '%s' "${AUTO_MIGRATE:-false}" | tr '[:upper:]' '[:lower:]')"
if [[ "${AUTO_MIGRATE_LOWER}" == "true" || "${AUTO_MIGRATE_LOWER}" == "1" || "${AUTO_MIGRATE_LOWER}" == "yes" ]]; then
    if [[ -n "${DB_HOST:-}" ]]; then
        echo "[mythos] Running idempotent database migrations..."
        php /var/www/html/bin/migrate.php
    else
        echo "[mythos] AUTO_MIGRATE enabled, but DB_HOST is empty — skipping migrations."
    fi
fi

exec apache2-foreground
