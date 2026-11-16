#!/bin/sh
# Warms the framework caches from the runtime environment (never baked into the image) and runs the command.
set -eu
cd /var/www/backend
if [ "${HV_SKIP_CACHE:-0}" != "1" ]; then
  php artisan config:cache --no-interaction
  php artisan route:cache --no-interaction
  php artisan event:cache --no-interaction
  php artisan view:cache --no-interaction
fi
exec "$@"
