#!/usr/bin/env bash
set -euo pipefail

# Render sets $PORT dynamically (commonly 10000). Default to 8080 locally.
PORT="${PORT:-8080}"

# Idempotent port update so container restarts always bind cleanly to $PORT
sed -i -E "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

exec apache2-foreground
