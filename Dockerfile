FROM php:8.3-apache

# Install system dependencies needed for MySQL TLS, ZIP/EPUB/CBZ handling, and Composer/PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Copy Apache & PHP configuration
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-mythos.ini
COPY docker/entrypoint.sh /usr/local/bin/mythos-entrypoint.sh
RUN chmod +x /usr/local/bin/mythos-entrypoint.sh

WORKDIR /var/www/html

# Copy application source
COPY . /var/www/html

# Ensure Apache only serves public/ and cannot write arbitrary files to app source
RUN chown -R www-data:www-data /var/www/html

ENV PORT=8080
EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/mythos-entrypoint.sh"]
