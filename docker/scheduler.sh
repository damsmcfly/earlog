#!/bin/sh
# The background jobs of a Docker install, the cron lines of TECHNICAL.md:
#   every minute:    the ListenBrainz relay (does nothing when the relay is not used)
#   every N minutes: the three MusicBrainz lookup workers (EARLOG_WORKER_MINUTES, default 15; 0 = never)
#   once a day:      a copy of the database in storage/backups, keeping the newest EARLOG_BACKUPS (default 7; 0 = none),
#                    first one hour after the container starts
# The lookup workers run in the background, so a long run never holds up the relay. A new round starts only once the previous
# one is over. Each worker that did something logs one line ("release-metadata-worker: Done: 412 ok, …").
cd /var/www/html
every="${EARLOG_WORKER_MINUTES:-15}"
backups="${EARLOG_BACKUPS:-7}"
minute=0
lookups=""   # process id of the round of lookups in progress

log() { echo "[scheduler $(date '+%Y-%m-%d %H:%M:%S')] $*"; }
log "started: relay every minute, lookups every ${every} minutes, ${backups} daily backups kept"
sleep 30   # let the web server create or upgrade the database first

while true; do
    php scripts/relay-worker.php > /dev/null 2>&1 || log "relay-worker exited with code $?"
    if [ "$every" -gt 0 ] && [ $((minute % every)) -eq 0 ] && ! { [ -n "$lookups" ] && kill -0 "$lookups" 2>/dev/null; }; then
        (
            for w in metadata-worker release-metadata-worker artist-metadata-worker; do
                out=$(php "scripts/$w.php" 2>&1)
                code=$?
                # The last line says what the run did; a run with nothing to do (all zeros) stays quiet.
                summary=$(printf '%s\n' "$out" | grep -E '^(Done:|An import|Another job)' | tail -n 1)
                case "$summary" in
                    Done:*) printf '%s' "$summary" | grep -q '[1-9]' && log "$w: $summary" ;;
                    ?*) log "$w: $summary" ;;
                esac
                [ "$code" -eq 2 ] && { log "$w: MusicBrainz is rate limiting, next try in ${every} minutes"; break; }
                [ "$code" -ne 0 ] && log "$w exited with code $code"
            done
        ) &
        lookups=$!
    fi
    if [ "$backups" -gt 0 ] && [ $((minute % 1440)) -eq 60 ]; then
        ( php scripts/backup.php --keep="$backups" | while read -r line; do log "$line"; done ) &
    fi
    minute=$((minute + 1))
    sleep 60
done
