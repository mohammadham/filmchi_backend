#!/usr/bin/env bash
# flixy relay watch — runs daily via 1Panel cron "flixy-relay-watch".
# Watches the media-relay/link pipeline health and flags stale failures fast,
# storing its own bounded history.
set -u
LOG=/var/log/flixy-relay-watch.log
ts(){ date '+%F %T'; }

{
echo "$(ts) ---- relay-watch ----"

docker exec flixy php artisan tinker --execute='
  echo "relay_files=".App\RelayFile::count()." links=".App\RelayLink::count()." events=".App\RelayEvent::count().PHP_EOL;
  foreach (App\RelayFile::whereIn("cache_state",["failed","queued"])->get() as $f) {
    echo "state $f->id $f->cache_state $f->name err=".substr((string)$f->cache_error,0,120).PHP_EOL;
  }
  $stale = App\RelayFile::where("cache_state","failed")->where("updated_at","<",now()->subDay())->count();
  echo $stale ? "WARN: $stale failed relay file(s) older than 24h" : "ok: no stale failed relay files";
  echo PHP_EOL;
' 2>&1 | grep -v "^$" | sed 's/^/db: /'

# streaming links sanity probe: 1-byte range request on the most recent link
docker exec flixy php artisan tinker --execute='
  $l = App\RelayLink::orderByDesc("id")->first();
  if ($l) { echo "probe_url=".$l->streamUrl() . PHP_EOL; }
' 2>/dev/null | grep probe_url | sed 's/^/db: /' | while read -r line; do
  URL=$(echo "$line" | sed 's/db: probe_url=//')
  if [ -n "$URL" ]; then
    H=$(curl -sk -r 0-0 --max-time 15 -o /dev/null -D - "$URL" | tr -d '\r' | tr '\n' ' ')
    echo "probe range: $(echo "$H" | grep -oiE 'HTTP/[0-9.]+ [0-9]+' | head -1) $(echo "$H" | grep -oiE 'X-Relay-Tier: [a-z0-9_-]+' | head -1)"
  fi
done

echo "$(ts) ---- relay-watch end ----"
} >> "$LOG" 2>&1

# keep the relay-watch log itself bounded (last 3000 lines)
tail -n 3000 "$LOG" > "$LOG.tmp" 2>/dev/null && mv "$LOG.tmp" "$LOG" 2>/dev/null
exit 0
