#!/bin/sh
# Prepares the mounted folders, starts the background workers (docker/scheduler.sh) as www-data, then runs the web server.
set -e
cd /var/www/html

mkdir -p storage/sessions import 2>/dev/null || true   # a folder it cannot write to is reported below
# A bind-mounted folder may belong to the host's user: hand what is not www-data's to it (only those, so big folders stay fast).
find storage import ! -user www-data -exec chown www-data:www-data {} + 2>/dev/null || true

# Some hosts refuse anyway: a Synology NAS applies its own folder permissions (ACLs) on top of the owner. Say so plainly in the log.
for dir in storage storage/sessions import; do
    if ! setpriv --reuid=www-data --regid=www-data --init-groups sh -c "touch '$dir/.earlog-write-test' && rm -f '$dir/.earlog-write-test'" 2>/dev/null; then
        echo "Earlog: the web server (user www-data, id 33) cannot write to the folder mounted as $dir." >&2
        echo "Earlog: give it write access on the host. On a Synology NAS: File Station, the project folder, Properties, Permission," >&2
        echo "Earlog: Create, Everyone, Read and Write, applied to this folder, child folders and files. Then restart the container." >&2
    fi
done

if [ "${EARLOG_WORKERS:-1}" != "0" ]; then
    setpriv --reuid=www-data --regid=www-data --init-groups earlog-scheduler &
fi

exec docker-php-entrypoint "$@"
