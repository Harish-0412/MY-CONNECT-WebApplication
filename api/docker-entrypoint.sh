#!/usr/bin/env sh
set -e

if [ "${1:-apache2-foreground}" = "apache2-foreground" ]; then
  if [ -n "${PORT:-}" ]; then
    sed -ri "s/Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
    sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/*.conf
  fi

  if [ "${RUN_MIGRATIONS_ON_BOOT:-false}" = "true" ]; then
    su -s /bin/sh www-data -c "php artisan migrate --force"
  fi

  if [ "${QUEUE_CONNECTION:-database}" = "database" ] && [ "${RUN_EMBEDDED_QUEUE_WORKER:-true}" = "true" ]; then
    (
      while true; do
        su -s /bin/sh www-data -c "php artisan queue:work --sleep=3 --tries=3 --max-time=3600" || true
        sleep 2
      done
    ) &
  fi
fi

if [ "$#" -eq 0 ]; then
  exec apache2-foreground
fi

exec "$@"
