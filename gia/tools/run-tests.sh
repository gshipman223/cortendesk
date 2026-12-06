#!/bin/sh
# Modified by GIA Consulting: run the PHPUnit/Pest suite in the production image's PHP against the
# staging MySQL test database (cortendesk1x_test). The image's own env (APP_ENV=production, sqlite, ...)
# is cleared with env -i so phpunit.xml governs, exactly as in upstream CI; only DB_HOST points at the stg db. Syncs the working tree into gia/staging/testenv first.
set -e
cd "$(dirname "$0")/../.."
rsync -a --exclude .git --exclude /vendor --exclude /node_modules --exclude /gia --exclude /webclient --exclude 'storage/logs/*' ./ gia/staging/testenv/
# .env from .env.example as upstream CI does (APP_NAME etc.); phpunit.xml's <env> values win.
sed 's#^APP_KEY=.*#APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=#' .env.example > gia/staging/testenv/.env
docker run --rm --network gia-mgmt-stg_default -v "$PWD/gia/staging/testenv":/app -w /app \
  --entrypoint env ghcr.io/marcpope/cortendesk:1.23.2 -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/tmp MGMT_MAIL_ENV_FALLBACK=true DB_HOST=db APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
  php -d memory_limit=1G vendor/bin/pest "$@"
