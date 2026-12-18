FROM php:8.3-apache

# Install system dependencies needed for TiDB Cloud TLS, ZIP/EPUB/CBZ handling, and PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        libzip-dev \
        unzip \
    && update-ca-certificates \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Copy Apache & PHP production configuration
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-mythos.ini
COPY docker/entrypoint.sh /usr/local/bin/mythos-entrypoint.sh
RUN chmod +x /usr/local/bin/mythos-entrypoint.sh

WORKDIR /var/www/html

# Copy application source (.dockerignore excludes .env, .git, storage/, and tests/)
COPY . /var/www/html

# Read-only application files for www-data: web worker cannot overwrite PHP source
RUN chown -R root:www-data /var/www/html \
    && chmod -R u=rwX,g=rX,o= /var/www/html \
    && chmod +x /var/www/html/bin/*.php

ENV PORT=8080
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . (getenv("PORT") ?: "8080") . "/health") === false ? 1 : 0);'

ENTRYPOINT ["/usr/local/bin/mythos-entrypoint.sh"]
