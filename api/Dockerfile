FROM composer:2 AS composer

FROM php:8.4-apache-bookworm AS base
WORKDIR /app/api
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev unzip \
    && docker-php-ext-install pdo_mysql pdo_pgsql pcntl zip \
    && a2enmod rewrite \
    && sed -ri 's!/var/www/html!/app/api/public!g' /etc/apache2/sites-available/*.conf \
    && printf '%s\n' '<Directory /app/api/public>' '  AllowOverride All' '  Require all granted' '</Directory>' > /etc/apache2/conf-available/my-connect.conf \
    && a2enconf my-connect \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY api/composer.json api/composer.lock ./

FROM base AS production-dependencies
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

FROM base AS ci
RUN composer install --no-interaction --prefer-dist --no-scripts --no-autoloader
COPY api/ ./
COPY fixtures/ /app/fixtures/
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer dump-autoload --optimize --no-interaction

FROM base AS runtime
COPY --from=production-dependencies /app/api/vendor ./vendor
COPY api/ ./
COPY fixtures/ /app/fixtures/
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x /app/api/docker-entrypoint.sh
ENTRYPOINT ["/app/api/docker-entrypoint.sh"]
CMD ["apache2-foreground"]
