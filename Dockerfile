FROM php:8.3-apache-bookworm

# Install system dependencies needed for TiDB Cloud TLS and PHP extensions (purge build-only headers afterward)
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        libzip4 \
        libzip-dev \
    && update-ca-certificates \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip opcache \
    && apt-get purge -y --auto-remove libzip-dev \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Use Apache ${PORT} env interpolation instead of runtime sed mutation (supports non-root execution)
RUN printf 'Listen ${PORT}\n' > /etc/apache2/ports.conf

# Copy Apache & PHP production configuration
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-mythos.ini
COPY docker/entrypoint.sh /usr/local/bin/mythos-entrypoint.sh
RUN chmod +x /usr/local/bin/mythos-entrypoint.sh

WORKDIR /var/www/html

# Copy application source (.dockerignore excludes .env, .git, storage/, and tests/)
COPY . /var/www/html

# Read-only application files for www-data; writable runtime directories for non-root Apache
RUN chown -R root:www-data /var/www/html \
    && chmod -R u=rwX,g=rX,o= /var/www/html \
    && chmod +x /var/www/html/bin/*.php \
    && mkdir -p /var/run/apache2 /var/lock/apache2 /var/log/apache2 \
    && chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2

ENV PORT=8080
EXPOSE 8080

USER www-data

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . (getenv("PORT") ?: "8080") . "/health") === false ? 1 : 0);'

ENTRYPOINT ["/usr/local/bin/mythos-entrypoint.sh"]
