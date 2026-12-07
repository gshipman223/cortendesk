#!/bin/sh
# Modified by GIA Consulting: undo gia/deploy/apply.sh from one of its backups.
#
#   gia/deploy/rollback.sh gia/deploy/backups/<stamp> [container]
#   DROP_TABLES=1 ...   also roll back the migrations this apply ADDED (mgmt_ and/or gia_tenant_ tables and
#                       their data: jobs, tokens, telemetry, alerts, library metadata, tenants and client
#                       admins). Default keeps the tables, which are unused once the code is gone and make
#                       re-applying lossless. Upstream groups/devices/users are never touched.
#   Layers: roll back in reverse order of applying (tenants bundle first, then remote management).
#
# Never restarts the container. Restores each backed-up upstream file, deletes the files apply.sh
# added, rebuilds the config/route caches with PID 1's environment and gracefully reloads php-fpm. /data/mgmt (signing key, packages) is left alone.
set -eu

BACKUP=${1:?usage: rollback.sh <backup-dir> [container]}
[ -d "$BACKUP" ] || { echo "rollback: no such backup: $BACKUP" >&2; exit 1; }
BACKUP=$(cd "$BACKUP" && pwd)
CONTAINER=${2:-$(cat "$BACKUP/CONTAINER" 2>/dev/null || echo cortendesk)}
say() { printf '%s\n' "rollback: $*"; }
dx() { docker exec "$CONTAINER" "$@"; }
artisan() { docker exec -u www-data -w /app "$CONTAINER" php artisan "$@"; }

[ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null)" = "true" ] || { echo "rollback: container '$CONTAINER' is not running" >&2; exit 1; }
[ -f "$BACKUP/NEW_FILES" ] && [ -f "$BACKUP/MANIFEST.txt" ] || { echo "rollback: $BACKUP is not an apply.sh backup" >&2; exit 1; }
say "container $CONTAINER, backup $BACKUP"

# A backup taken by a repeat apply.sh holds OUR files, not upstream ones: restoring it would undo
# nothing. Only a pre-apply baseline is valid (its upstream files hash to the manifest's upstream sha).
sha() { shasum -a 256 "$1" 2>/dev/null | cut -d' ' -f1 || sha256sum "$1" | cut -d' ' -f1; }
# A backup whose apply added files (NEW_FILES non-empty) is the baseline for exactly that apply,
# even when an upstream file it lists was already ours from an earlier layer (e.g. bootstrap/providers.php
# when the tenants bundle is applied on top of remote management): rolling it back peels off that layer.
[ -s "$BACKUP/NEW_FILES" ] && ALLOW_NON_BASELINE=1
grep -E '^M ' "$BACKUP/MANIFEST.txt" | while read -r _ f up ours; do
  [ -f "$BACKUP/app/$f" ] || continue
  if [ "$(sha "$BACKUP/app/$f")" = "$ours" ] && [ "${ALLOW_NON_BASELINE:-0}" != 1 ]; then
    echo "rollback: $BACKUP was taken AFTER a previous apply ($f is already ours)." >&2
    echo "rollback: use the earliest backup: $(ls -d "$(dirname "$BACKUP")"/*/ | head -1)" >&2
    exit 1
  fi
done

# 1. Optional: drop the tables of the migrations THIS apply added (mgmt_ and/or gia_tenant_), while the
#    migration files still exist in the container. Migrations of an earlier layer are left alone.
if [ "${DROP_TABLES:-0}" = 1 ]; then
  set --
  for m in $(grep -E '^MIGRATION ' "$BACKUP/MANIFEST.txt" | awk '{print $2}'); do
    grep -qx "$m" "$BACKUP/NEW_FILES" || continue
    case "$m" in database/migrations/2026_12_07_*mgmt_*.php|database/migrations/2026_12_07_2*_gia_tenant_*.php) set -- "$@" "--path=$m" ;; esac
  done
  if [ $# -gt 0 ]; then artisan migrate:reset --force "$@"; say "dropped the tables of $# migration(s) this apply added"; fi
fi

# 2. Restore every file that existed before apply.sh (upstream files we changed, if any).
restored=0
if [ -d "$BACKUP/app" ]; then
  for f in $(cd "$BACKUP/app" && find . -type f | sed 's#^\./##'); do
    docker cp "$BACKUP/app/$f" "$CONTAINER:/app/$f"
    dx sh -c "chown root:root '/app/$f' && chmod 0644 '/app/$f'"
    restored=$((restored + 1))
  done
fi
say "restored $restored file(s)"

# 2b. Rebuild caches NOW, while the mgmt classes still exist. The cached config holds app.providers
#     (from bootstrap/providers.php); deleting MgmtServiceProvider first would leave a cache that
#     names a missing class, and every request and artisan call would fail.
HERE=$(cd "$(dirname "$0")" && pwd)
rebuild() {
  docker cp "$HERE/rebuild-caches.php" "$CONTAINER:/tmp/gia-rebuild-caches.php"
  if ! dx php /tmp/gia-rebuild-caches.php; then
    dx rm -f /tmp/gia-rebuild-caches.php
    echo "rollback: ERROR: cache rebuild failed; fix and re-run rollback" >&2
    exit 1
  fi
  dx rm -f /tmp/gia-rebuild-caches.php
  artisan view:clear >/dev/null  # restored blades may carry older mtimes than their compiled copies
  dx sh -c 'kill -USR2 "$(pgrep -o php-fpm)"'
}
rebuild
say "caches rebuilt without the mgmt provider; php-fpm reloaded"

# 3. Remove the files apply.sh added (and now-empty mgmt directories).
removed=0
while read -r f; do
  [ -n "$f" ] || continue
  dx rm -f "/app/$f"
  removed=$((removed + 1))
done < "$BACKUP/NEW_FILES"
for d in app/Services/Tenants resources/views/gia-tenants/partials resources/views/gia-tenants \
         app/Services/Mgmt/Mail app/Services/Mgmt app/Http/Controllers/Mgmt app/Livewire/Mgmt/Concerns app/Livewire/Mgmt \
         resources/views/livewire/mgmt/partials resources/views/livewire/mgmt resources/views/mgmt/partials resources/views/mgmt/mail resources/views/mgmt; do
  dx rmdir "/app/$d" 2>/dev/null || true
done
say "removed $removed added file(s)"

# 4. Rebuild once more without the removed files, graceful reload. No container restart.
#    (Never config:clear/route:clear; caches are rebuilt with PID 1's environment.)
rebuild
sleep 2
left=$(artisan route:list --path=api/mgmt 2>/dev/null | grep -c 'api/mgmt' || true)
t=$(artisan route:list --name=gia. 2>/dev/null | grep -c 'gia\.' || true)
say "api/mgmt routes now: $left; gia.* (tenants) routes now: $t (0 when that layer was rolled back). php-fpm reloaded; container not restarted."
