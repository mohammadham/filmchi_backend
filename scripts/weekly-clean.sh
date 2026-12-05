#!/usr/bin/env bash
# flixy weekly deep clean — runs weekly via 1Panel cron "flixy-weekly-deep-clean".
# Reclaims build-cache and dangling images without removing idle-stopped containers.
set -u
LOG=/var/log/flixy-maintenance.log
ts(){ date '+%F %T'; }

{
echo "$(ts) ==== weekly deep clean start ===="

docker builder prune -af --filter "until=168h" 2>/dev/null | tail -1 | awk '{print "builder prune: "$0}'
docker image prune -f 2>/dev/null | tail -1 | awk '{print "image prune: "$0}'

# journald cap again (weekly baseline)
journalctl --vacuum-size=150M 2>/dev/null | tail -1 | awk '{print "journal vacuum: "$0}'

# force syslog-family rotation if the current files ballooned between weekly turns
for f in /var/log/syslog /var/log/auth.log /var/log/kern.log; do
  if [ -f "$f" ] && [ "$(stat -c%s "$f")" -gt 104857600 ]; then
    logrotate -f /etc/logrotate.d/rsyslog 2>/dev/null \
      && echo "$f rotated (forced logrotate, was >100MB)"
  fi
done

df -P / | awk 'NR==2{print "disk: used="$3" avail="$4" use="$5" on /"}'
echo "$(ts) ==== weekly deep clean end ===="
} >> "$LOG" 2>&1
exit 0
