FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_pgsql zip

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app

COPY . .

RUN composer install --no-interaction --prefer-dist --no-dev

EXPOSE 8080

CMD ["php", "-d", "memory_limit=128M", "-d", "upload_max_filesize=64M", "-d", "post_max_size=64M", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]
