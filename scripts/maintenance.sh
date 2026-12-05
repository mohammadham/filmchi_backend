#!/usr/bin/env bash
# flixy disk hygiene — runs daily via 1Panel cron "flixy-disk-hygiene".
# Keeps every fast-growing log/dir bounded and records disk usage.
set -u
LOG=/var/log/flixy-maintenance.log
ts(){ date '+%F %T'; }

{
echo "$(ts) ==== maintenance start ===="

df -P / | awk 'NR==2{print "disk: used="$3" avail="$4" use="$5" on /"}'

# what actually grows under the app volume: tmp-uploads and ingest are parts,
# chunks are abandoned resumable uploads, logs are rotated by Laravel now
for d in /opt/flixy/storage/app/tmp-uploads /opt/flixy/storage/app/ingest /opt/flixy/storage/app/chunks /opt/flixy/storage/logs; do
  [ -d "$d" ] && du -xsh "$d" 2>/dev/null | awk '{print "size: "$0}'
done

# 1) journal: hard cap 150MB
journalctl --vacuum-size=150M 2>/dev/null | tail -1 | awk '{print "journal vacuum: "$0}'

# 2) docker container json logs (logrotate normally caps them; safety net)
BIG=$(find /var/lib/docker/containers -name '*-json.log' -size +100M 2>/dev/null | wc -l)
[ "$BIG" != "0" ] && echo "WARN: $BIG docker container log(s) >100MB after logrotate"
find /var/lib/docker/containers -name '*-json.log' -size +200M -exec truncate -s 0 {} \; 2>/dev/null

# 3) btmp = failed-ssh-log; grows with internet brute force
if [ -f /var/log/btmp ] && [ "$(stat -c%s /var/log/btmp)" -gt 52428800 ]; then
  truncate -s 0 /var/log/btmp
  echo "btmp truncated (>50MB failed-ssh log)"
fi

# 4) apt cache
if command -v apt-get >/dev/null 2>&1; then
  B=$(du -xsk /var/cache/apt/archives 2>/dev/null | awk '{print $1}')
  apt-get clean -y 2>/dev/null
  echo "apt cache: ${B}K -> $(du -xsk /var/cache/apt/archives 2>/dev/null | awk '{print $1}')K"
fi

# 5) /tmp + /var/tmp leftovers
find /tmp /var/tmp -mindepth 1 -maxdepth 1 -type f -mtime +3 -delete 2>/dev/null

# 6) tdrive scratch dir (upload staging only)
if [ -d /opt/tdrive/data/tmp ]; then
  find /opt/tdrive/data/tmp -type f -mtime +2 -delete 2>/dev/null
fi

# 7) flixy app logs kept inside volume (daily channel keeps these small)
docker exec flixy sh -c 'find /app/storage/logs -type f -mtime +14 -delete 2>/dev/null' 2>/dev/null

# 7b) abandoned resumable-upload parts and stale ingest parts
find /opt/flixy/storage/app/tmp-uploads -type f -name '*.part' -mtime +2 -delete 2>/dev/null
docker exec flixy php /app/artisan relay:ingest-sweep 2>/dev/null | sed "s/^/ingest-sweep: /"

# 8) docker dangling artifacts (safe: never touches in-use or idle-stopped images)
docker builder prune -af --filter "until=1h" 2>/dev/null | tail -1 | awk '{print "builder prune: "$0}'
docker image prune -f 2>/dev/null | tail -1 | awk '{print "image prune: "$0}'

# 9) relay health snapshot
if command -v docker >/dev/null 2>&1; then
  docker exec flixy php artisan relay:status 2>/dev/null | tail -6 | sed "s/^/relay: /"
  docker exec flixy php artisan tinker --execute='
    $ids = App\RelayFile::where("cache_state","failed")->where("updated_at","<",now()->subDay())->pluck("id");
    echo $ids->isEmpty() ? "relay-failed-stale: none" : "relay-failed-stale: ".$ids->implode(",");
    echo PHP_EOL; ' 2>/dev/null | tail -1 | sed "s/^/relay: /"
fi

echo "$(ts) ==== maintenance end ===="
} >> "$LOG" 2>&1

# keep flixy cron logs bounded (last 3000 lines each)
for lf in "$LOG" /var/log/flixy-relay-promote.log /var/log/flixy-relay-evict.log /var/log/flixy-sources-check.log /var/log/flixy-backup.log; do
  if [ -f "$lf" ]; then
    tail -n 3000 "$lf" > "$lf.tmp" 2>/dev/null && mv "$lf.tmp" "$lf" 2>/dev/null
  fi
done

# disk alarm threshold
USE=$(df -P / | awk 'NR==2{gsub("%",""); print $5}')
if [ "$USE" -ge 85 ]; then
  echo "$(ts) ALERT: disk usage ${USE}% on /" >> "$LOG"
  exit 2
fi
exit 0
