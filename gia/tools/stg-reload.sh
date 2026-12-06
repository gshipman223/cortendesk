#!/bin/sh
# Modified by GIA Consulting: reload staging after code edits (opcache does not revalidate in this image).
docker exec gia-mgmt-stg sh -c 'cd /app && php artisan view:clear -q && php artisan config:clear -q && php artisan route:clear -q && kill -USR2 $(pgrep -o php-fpm)'
