FROM node:24-bookworm-slim AS assets
WORKDIR /build
COPY package*.json ./
RUN npm ci
COPY . .
RUN mkdir -p storage/framework/views && npm run build

FROM dunglas/frankenphp:1-php8.4-bookworm
RUN install-php-extensions pdo_pgsql pdo_sqlite mbstring intl zip opcache
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY . .
COPY --from=assets /build/public/build /app/public/build
RUN mkdir -p bootstrap/cache storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
COPY Caddyfile /etc/frankenphp/Caddyfile
ENV PORT=8080
EXPOSE 8080

CMD ["sh", "-ec", "php artisan migrate --force && exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile"]
