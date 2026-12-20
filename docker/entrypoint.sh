#!/bin/sh
set -e
cd /var/www/html

# Map DATABASE_URL -> DB_URL if provided by CranL
if [ -z "$DB_URL" ] && [ -n "$DATABASE_URL" ]; then
  export DB_URL="$DATABASE_URL"
fi
export DB_CONNECTION="${DB_CONNECTION:-pgsql}"

# Configure Nginx port (CranL injects PORT automatically)
PORT="${PORT:-10000}"
sed "s/__PORT__/${PORT}/g" /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf
rm -f /etc/nginx/sites-enabled/default

# Run PostgreSQL migrations
php artisan migrate --force

# TEMPORARY (owner request 2026-12-20): run ProductionSeeder on every boot
# so the hard-coded system-admin account is created/updated. Restore the
# first-boot-only seeding when the hard-coded admin is removed.
php artisan db:seed --class=ProductionSeeder --force

php artisan storage:link || true
php artisan config:cache
php artisan route:cache
php artisan view:cache

chown -R www-data:www-data storage bootstrap/cache

php-fpm -D
exec nginx -g "daemon off;"
