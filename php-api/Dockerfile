# Public REST API: PHP 8.4 + Apache.
# Build context: php-api/

# ---- Stage 1: install the locked dependencies ----
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
COPY src/ src/
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# ---- Stage 2: runtime ----
FROM php:8.4-apache

# The base image already allows .htaccess files below /var/www.
RUN a2enmod rewrite \
    && sed -i 's#/var/www/html#/var/www/html/public#' /etc/apache2/sites-available/000-default.conf \
    && echo 'ServerName localhost' > /etc/apache2/conf-enabled/server-name.conf \
    && sed -i 's/^ServerTokens .*/ServerTokens Prod/' /etc/apache2/conf-available/security.conf \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && install -d -o www-data -g www-data /data

COPY docker/php.ini $PHP_INI_DIR/conf.d/app.ini
COPY --from=vendor /app/vendor vendor/
COPY src/ src/
COPY public/ public/

EXPOSE 80
# /api/health answers 503 when the ML service is down, and file_get_contents then returns false.
HEALTHCHECK --interval=30s --timeout=10s --start-period=30s --start-interval=2s --retries=3 \
    CMD ["php", "-r", "exit(@file_get_contents('http://127.0.0.1/api/health') === false ? 1 : 0);"]
