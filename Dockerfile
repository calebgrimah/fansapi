FROM php:8.4-cli
COPY --from=ghcr.io/mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libpq-dev \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions pcntl posix redis pdo_pgsql pgsql zip bcmath
WORKDIR /app
