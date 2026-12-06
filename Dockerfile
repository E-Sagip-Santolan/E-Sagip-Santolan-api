FROM php:8.3-apache

# System libraries and PHP extensions (PostgreSQL for Neon + OPcache for fast PHP execution)
RUN apt-get update && apt-get install -y libpq-dev libzip-dev unzip git \
    && docker-php-ext-install pdo_pgsql pgsql zip opcache \
    && a2enmod rewrite deflate \
    && rm -rf /var/lib/apt/lists/*

# Serve Laravel from /public
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Production PHP OPcache and Apache gzip compression
COPY docker/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/deflate.conf /etc/apache2/conf-available/esagip-deflate.conf
RUN a2enconf esagip-deflate

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .

RUN composer install --no-dev --optimize-autoloader --no-interaction

# Laravel needs write access here for startup cache and logs
RUN chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Cache Laravel config/routes/events at runtime (never at build time so Render env vars apply); never run migrations on start.
CMD sed -i "s/Listen 80/Listen ${PORT:-80}/" /etc/apache2/ports.conf \
    && sed -i "s/:80>/:${PORT:-80}>/" /etc/apache2/sites-available/000-default.conf \
    && php artisan config:cache \
    && php artisan route:cache \
    && php artisan event:cache \
    && apache2-foreground