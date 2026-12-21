FROM dunglas/frankenphp:1-php8.4-bookworm
RUN install-php-extensions pdo_pgsql mbstring intl curl \
    && printf "upload_max_filesize=150M\npost_max_size=160M\nmemory_limit=512M\nmax_execution_time=300\n" > /usr/local/etc/php/conf.d/ingestion.ini
RUN install-php-extensions zip
WORKDIR /app
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist
COPY src ./src
COPY index.php .
COPY Caddyfile /etc/frankenphp/Caddyfile
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
