#!/bin/sh
# Modified by GIA Consulting: apply GIA RD remote management to a RUNNING CortenDesk container.
#
#   gia/deploy/apply.sh [container]            (default container: cortendesk, or $CONTAINER)
#   DRY_RUN=1 gia/deploy/apply.sh ...          show what would happen, change nothing
#   FORCE_OVERLAY=1 ...                        overwrite an upstream file even if it is not the
#                                              v1.23.2 original (i.e. production overlaid it). Avoid.
#
# Idempotent. Never restarts the container. Steps:
#   1. preflight: container running, image is the expected CortenDesk, every manifest file exists here,
#      every upstream file we change is still the upstream original (or already ours) in the container
#   2. back up every target path from the container to gia/deploy/backups/<UTC timestamp>/
#      (paths that did not exist are recorded in NEW_FILES so rollback.sh can remove them)
#   3. docker cp each file into /app (root:root 0644, like the image)
#   4. php artisan migrate --force with --path for the mgmt_ and gia_tenant_ migrations ONLY (create-table only;
#      tenants phases 2-3 add gia_tenant_roles + gia_tenant_role_users, applied on top of phase 1 the same way)
#   5. view:clear, then rebuild config:cache + route:cache with PID 1's environment (rebuild-caches.php;
#      APP_KEY etc. exist only there), chown bootstrap/cache to www-data, then kill -USR2 the php-fpm
#      master (graceful reload, needed because the image runs opcache with validate_timestamps=0)
#   6. post-checks: mgmt routes registered, migrations ran, signing-key status (public info only)
set -eu

CONTAINER=${1:-${CONTAINER:-cortendesk}}
HERE=$(cd "$(dirname "$0")" && pwd)
SRC=$(cd "$HERE/../.." && pwd)
MANIFEST="$HERE/MANIFEST.txt"
DRY=${DRY_RUN:-0}
STAMP=$(date -u +%Y%m%dT%H%M%SZ)
BACKUP="$HERE/backups/$STAMP"

say() { printf '%s\n' "apply: $*"; }
die() { printf '%s\n' "apply: ERROR: $*" >&2; exit 1; }
run() { if [ "$DRY" = 1 ]; then say "[dry-run] $*"; else "$@"; fi; }
dx() { docker exec "$CONTAINER" "$@"; }
artisan() { docker exec -u www-data -w /app "$CONTAINER" php artisan "$@"; }
sha_local() { shasum -a 256 "$1" 2>/dev/null | cut -d' ' -f1 || sha256sum "$1" | cut -d' ' -f1; }
sha_remote() { dx sh -c "sha256sum '/app/$1' 2>/dev/null | cut -d' ' -f1" || true; }

# ---------------------------------------------------------------- 1. preflight
[ -f "$MANIFEST" ] || die "missing $MANIFEST"
command -v docker >/dev/null || die "docker not found"
[ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null)" = "true" ] || die "container '$CONTAINER' is not running"
dx test -f /app/artisan || die "/app/artisan not found in '$CONTAINER' - not a CortenDesk container?"
dx sh -c 'grep -q "class SyncController" /app/app/Http/Controllers/Api/SyncController.php' || die "unexpected image layout"
say "container: $CONTAINER ($(docker inspect -f '{{.Config.Image}}' "$CONTAINER"))"

FILES=$(grep -E '^[AM] ' "$MANIFEST" | awk '{print $2}')
MIGRATIONS=$(grep -E '^MIGRATION ' "$MANIFEST" | awk '{print $2}')
[ -n "$FILES" ] || die "manifest lists no files"

for f in $FILES; do
  [ -f "$SRC/$f" ] || die "manifest file missing locally: $f"
done
for m in $MIGRATIONS; do
  case "$m" in database/migrations/2026_12_07_*mgmt_*.php|database/migrations/2026_12_07_2*_gia_tenant_*.php) ;; *) die "refusing non-GIA migration: $m" ;; esac
done

# Upstream files we change: the container must still have the upstream original (then we replace
# it) or already our version (no-op). Anything else means production overlays that file.
# The "upstream" column may list several accepted baselines, comma-separated (e.g. v1.23.2 and the
# installer workstream's gia-enrol version of bootstrap/providers.php).
grep -E '^M ' "$MANIFEST" | while read -r _ f up ours; do
  have=$(sha_remote "$f")
  local_sha=$(sha_local "$SRC/$f")
  [ "$local_sha" = "$ours" ] || die "$f here does not match MANIFEST (rebuild it with build-manifest.sh)"
  if [ -n "$have" ] && case ",$up," in *",$have,"*) true ;; *) false ;; esac; then say "known baseline present: $f"
  elif [ "$have" = "$ours" ]; then say "already applied: $f"
  elif [ "${FORCE_OVERLAY:-0}" = 1 ]; then say "WARNING: $f differs from upstream and ours; FORCE_OVERLAY=1 so overwriting"
  else die "$f in the container is neither upstream v1.23.2 nor ours (sha $have). Production overlays it: merge by hand, or FORCE_OVERLAY=1"
  fi
done

# ---------------------------------------------------------------- 2. backup
say "backup -> $BACKUP"
if [ "$DRY" != 1 ]; then
  mkdir -p "$BACKUP/app"
  : > "$BACKUP/NEW_FILES"
  cp "$MANIFEST" "$BACKUP/MANIFEST.txt"
  echo "$CONTAINER" > "$BACKUP/CONTAINER"
  for f in $FILES; do
    if dx test -e "/app/$f"; then
      mkdir -p "$BACKUP/app/$(dirname "$f")"
      docker cp "$CONTAINER:/app/$f" "$BACKUP/app/$f"
    else
      echo "$f" >> "$BACKUP/NEW_FILES"
    fi
  done
  say "backed up $(find "$BACKUP/app" -type f | wc -l | tr -d ' ') existing file(s); $(wc -l < "$BACKUP/NEW_FILES" | tr -d ' ') new"
  if [ ! -s "$BACKUP/NEW_FILES" ]; then
    say "NOTE: everything was already deployed, so this backup is NOT a rollback baseline;"
    say "      roll back with the earliest backup in $HERE/backups/"
  fi
fi

# ---------------------------------------------------------------- 3. copy
n=0
for f in $FILES; do
  if [ "$(sha_remote "$f")" = "$(sha_local "$SRC/$f")" ]; then continue; fi
  run dx mkdir -p "/app/$(dirname "$f")"
  run docker cp "$SRC/$f" "$CONTAINER:/app/$f"
  run dx sh -c "chown root:root '/app/$f' && chmod 0644 '/app/$f'"
  n=$((n + 1))
done
say "copied $n changed file(s)"

# Storage for keys/packages/files (www-data, private).
run dx sh -c 'mkdir -p /data/mgmt && chown www-data:www-data /data/mgmt && chmod 0700 /data/mgmt'

# ---------------------------------------------------------------- 4. migrate (mgmt_ + gia_tenant_ only)
if [ -n "$MIGRATIONS" ]; then
  set --
  for m in $MIGRATIONS; do set -- "$@" "--path=$m"; done
  if [ "$DRY" = 1 ]; then say "[dry-run] php artisan migrate --force $*"
  else artisan migrate --force "$@"; fi
fi

# ---------------------------------------------------------------- 5. caches + graceful fpm reload
# view:clear, then REBUILD config + route caches with PID 1's environment (APP_KEY etc. exist only
# there; see rebuild-caches.php). Never config:clear/route:clear: production runs on those caches.
run artisan view:clear
if [ "$DRY" = 1 ]; then say "[dry-run] rebuild config:cache + route:cache with PID 1's environment"
else
  docker cp "$HERE/rebuild-caches.php" "$CONTAINER:/tmp/gia-rebuild-caches.php"
  dx php /tmp/gia-rebuild-caches.php || { dx rm -f /tmp/gia-rebuild-caches.php; die "cache rebuild failed (old caches may be partial: re-run apply.sh)"; }
  dx rm -f /tmp/gia-rebuild-caches.php
fi
run dx sh -c 'kill -USR2 "$(pgrep -o php-fpm)"'
say "php-fpm reloaded (USR2); container not restarted"

# ---------------------------------------------------------------- 6. post-checks
if [ "$DRY" != 1 ]; then
  sleep 2
  # The cached config must carry APP_KEY (checked without printing it).
  dx php -r '$c = @include "/app/bootstrap/cache/config.php"; exit(is_array($c) && ($c["app"]["key"] ?? "") !== "" ? 0 : 1);' \
    || die "cached config has an empty app.key"
  say "cached config: app.key set"
  routes=$(artisan route:list --path=api/mgmt 2>/dev/null | grep -c 'api/mgmt' || true)
  [ "$routes" -ge 5 ] || die "expected 5 api/mgmt routes, found $routes"
  say "routes: $routes api/mgmt routes registered"
  artisan migrate:status 2>/dev/null | grep -E 'mgmt_|gia_tenant_' | sed 's/^/apply: /' || true
  if grep -q '^MIGRATION .*gia_tenant_' "$MANIFEST"; then
    want=2
    # Phases 2-3 (sub-groups, tenant roles) add gia.tenant-groups and gia.tenant-roles.
    grep -q '^MIGRATION .*gia_tenant_roles' "$MANIFEST" && want=4
    t=$(artisan route:list --name=gia. 2>/dev/null | grep -c 'gia\.' || true)
    [ "$t" -ge "$want" ] || die "expected $want gia.* routes (tenants, my-tenant[, tenant-groups, tenant-roles]), found $t"
    say "tenants: $t gia.* routes registered (Tenants page: /tenants, super-admins only)"
  fi
  if artisan mgmt:pubkey >/dev/null 2>&1; then
    say "signing key present; public key + kid:"
    artisan mgmt:pubkey | sed 's/^/apply:   /'
  else
    say "NO SIGNING KEY YET. Create it once (prints only the public key):"
    say "  docker exec -u www-data $CONTAINER php /app/artisan mgmt:keygen"
    say "Back up /data/mgmt/signing.key offline; agents need the public key."
  fi
  say "done. Backup: $BACKUP  (rollback: gia/deploy/rollback.sh $BACKUP)"
fi
