FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libicu-dev unzip git \
    && docker-php-ext-install pdo_pgsql intl \
    && rm -rf /var/lib/apt/lists/*

# Only needed to install the test runner.
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
