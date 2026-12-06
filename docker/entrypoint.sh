#!/bin/sh
set -e
APP=/app

# The report reads a .env file. On Dokploy the values are entered in the
# Environment tab, so write .env from them on every container start.
# Same prefix list as the marketing app's entrypoint, so the two stay
# interchangeable: anything REPORT/MAIL/DB-related that is configured
# for the app can be pointed at this service unchanged.
if [ -n "${DB_HOST:-}" ]; then
  env | grep -E '^(APP|SESSION|DB|PASSWORD_RESET|LOGIN|MAIL|REPORT|OFFICE|GEMINI|DEEPSEEK|CF|AI|FB|ROI|N8N|MAINTENANCE)_[A-Z0-9_]*=' | while IFS= read -r line; do
    key=${line%%=*}
    val=${line#*=}
    val=${val#\"}
    val=${val%\"}
    printf '%s="%s"\n' "$key" "$val"
  done > "$APP/.env"
  chown root:www-data "$APP/.env"
  chmod 640 "$APP/.env"
fi

if [ ! -f "$APP/.env" ]; then
  echo "No .env found and DB_HOST is not set. Add the variables in Dokploy > Environment." >&2
  exit 1
fi

# The report-log.json that guards against sending one week twice.
mkdir -p "$APP/storage" "$APP/logs"
chown -R www-data:www-data "$APP/storage" "$APP/logs"

exec "$@"
