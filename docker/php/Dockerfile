FROM php:8.4-cli

# libpq-dev is the PostgreSQL client library; pdo_pgsql is the PHP driver that uses it.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip git \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Composer: PHP's package manager (like npm for PHP).
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# The brief requires 200,000 rows to work with a 128M limit, so we test under that limit.
RUN echo "memory_limit=128M" > /usr/local/etc/php/conf.d/memory.ini
