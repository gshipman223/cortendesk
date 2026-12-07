#!/bin/sh
# Modified by GIA Consulting: build the deploy tarball (manifest files + deploy scripts incl. rebuild-caches.php).
set -eu
cd "$(dirname "$0")/../.."
H=$(git rev-parse --short HEAD)
P=${BUNDLE_PREFIX:-gia-mgmt-deploy}  # e.g. BUNDLE_PREFIX=gia-tenants-deploy
{ grep -E '^[AM] ' gia/deploy/MANIFEST.txt | awk '{print $2}'
  printf 'gia/deploy/apply.sh\ngia/deploy/rollback.sh\ngia/deploy/MANIFEST.txt\ngia/deploy/build-manifest.sh\ngia/deploy/rebuild-caches.php\ngia/deploy/make-bundle.sh\n'
  # Post-deploy smoke scripts (not deployed into /app; copied into the container by hand, see their headers).
  for f in gia/deploy/tenant-smoke.php gia/deploy/tenant-smoke-p23.php; do if [ -f "$f" ]; then echo "$f"; fi; done; } > /tmp/gia-files.txt
mkdir -p ../deploy-bundles
COPYFILE_DISABLE=1 tar czf "../deploy-bundles/$P-$H.tgz" -T /tmp/gia-files.txt
echo "../deploy-bundles/$P-$H.tgz"
