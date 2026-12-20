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

# Run ProductionSeeder ONLY on first boot (empty cities table) or when forced
if [ "${RUN_SEEDER_ON_BOOT:-false}" = "true" ]; then
  php artisan db:seed --class=ProductionSeeder --force
else
  CITY_COUNT=$(php artisan tinker --execute="echo \App\Features\Customers\Infrastructure\Persistence\Models\City::count();" 2>/dev/null | tr -dc '0-9' || echo "0")
  if [ "${CITY_COUNT:-0}" -eq 0 ]; then
    php artisan db:seed --class=ProductionSeeder --force
  fi
fi

php artisan storage:link || true
php artisan config:cache
php artisan route:cache
php artisan view:cache

chown -R www-data:www-data storage bootstrap/cache

# INFRA-003: Keep Laravel scheduler active in background for daily table pruning
php artisan schedule:work >> /var/www/html/storage/logs/scheduler.log 2>&1 &

php-fpm -D
exec nginx -g "daemon off;"
