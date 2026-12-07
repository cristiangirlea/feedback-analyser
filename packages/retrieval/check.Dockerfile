# The check image: this package and its dependencies, nothing else of the repository.
FROM composer:2.11.3 AS composer

FROM php:8.4.28-cli-alpine3.24

RUN apk add --no-cache libpq \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev \
    && docker-php-ext-install pdo_pgsql \
    && apk del .build-deps

COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1

WORKDIR /package
COPY composer.json composer.lock ./
RUN composer install --no-progress --prefer-dist --no-scripts

# Only what the checks read, named one by one; .dockerignore keeps the rest from the builder too.
COPY phpstan.neon.dist phpunit.xml.dist pint.json ./
COPY config ./config
COPY database ./database
COPY src ./src
COPY tests ./tests
