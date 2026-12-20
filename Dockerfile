# ydan-biad backend — Production Docker image (PostgreSQL + Nginx + PHP-FPM + OPcache + Redis)
# Ready for CranL (Middle East), Render, Railway, or any Docker host.
FROM php:8.4-fpm

# System libraries + Nginx + PHP extensions (PostgreSQL, zip, intl, gd, bcmath, opcache, redis)
RUN apt-get update && apt-get install -y --no-install-recommends \
        nginx git unzip libpq-dev libzip-dev libicu-dev libpng-dev libonig-dev \
    && docker-php-ext-install pdo_pgsql pgsql zip intl gd bcmath opcache \
    && pecl install redis && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Dependencies first (Docker layer cache)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Production OPcache + JIT + PHP tuning (stores compiled PHP bytecode in RAM)
RUN printf "opcache.enable=1\nopcache.enable_cli=1\nopcache.memory_consumption=128\nopcache.interned_strings_buffer=16\nopcache.max_accelerated_files=10000\nopcache.validate_timestamps=0\nopcache.revalidate_freq=0\nopcache.jit=tracing\nopcache.jit_buffer_size=64M\nrealpath_cache_size=4096K\nrealpath_cache_ttl=600\nmemory_limit=256M\nupload_max_filesize=10M\npost_max_size=12M\nexpose_php=Off\n" > /usr/local/etc/php/conf.d/zz-production.ini

# PHP-FPM pool tuning (safe for 512MB-1GB containers)
RUN printf "[www]\npm = dynamic\npm.max_children = 10\npm.start_servers = 2\npm.min_spare_servers = 2\npm.max_spare_servers = 4\npm.max_requests = 500\n" > /usr/local/etc/php-fpm.d/zz-tuning.conf

COPY docker/nginx.conf /etc/nginx/templates/default.conf.template
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 10000
ENTRYPOINT ["entrypoint.sh"]
