FROM node:24-bookworm-slim AS assets
WORKDIR /build
ARG SERVICE_ROOT=.
COPY ${SERVICE_ROOT}/package*.json ./
RUN npm ci
COPY ${SERVICE_ROOT}/ .
RUN mkdir -p storage/framework/views && npm run build

FROM dunglas/frankenphp:1-php8.4-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends poppler-utils && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql pdo_sqlite mbstring intl zip opcache redis gd pcntl \
    && printf "upload_max_filesize=150M\npost_max_size=160M\nmemory_limit=512M\nmax_execution_time=300\n" > /usr/local/etc/php/conf.d/uploads.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
ARG SERVICE_ROOT=.
COPY ${SERVICE_ROOT}/ .
COPY --from=assets /build/public/build /app/public/build
RUN mkdir -p bootstrap/cache storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
COPY ${SERVICE_ROOT}/Caddyfile /etc/frankenphp/Caddyfile
ENV PORT=8080
EXPOSE 8080

CMD ["sh", "-ec", "php artisan migrate --force; php artisan schedule:work & php artisan queue:work --sleep=3 --tries=3 --timeout=360 & if [ \"${BROADCAST_CONNECTION:-log}\" = \"reverb\" ]; then php artisan reverb:start --host=127.0.0.1 --port=${REVERB_SERVER_PORT:-8081} & fi; exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile"]
