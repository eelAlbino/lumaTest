FROM php:8.4-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip && docker-php-ext-install pdo_pgsql pcntl
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /srv
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist
RUN mkdir -p bootstrap/cache storage/logs storage/framework/views
COPY . .
RUN cp vendor/swagger-api/swagger-ui/dist/swagger-ui.css vendor/swagger-api/swagger-ui/dist/swagger-ui-bundle.js public/docs/
