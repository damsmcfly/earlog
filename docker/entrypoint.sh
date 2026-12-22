#!/bin/sh
# Prepares the mounted folders, starts the background workers (docker/scheduler.sh) as www-data, then runs the web server.
set -e
cd /var/www/html

mkdir -p storage/sessions import
# A bind-mounted folder may belong to the host's user: hand what is not www-data's to it (only those, so big folders stay fast).
find storage import ! -user www-data -exec chown www-data:www-data {} + 2>/dev/null || true

if [ "${EARLOG_WORKERS:-1}" != "0" ]; then
    setpriv --reuid=www-data --regid=www-data --init-groups earlog-scheduler &
fi

exec docker-php-entrypoint "$@"
