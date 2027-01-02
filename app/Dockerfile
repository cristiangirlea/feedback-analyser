# syntax=docker/dockerfile:1@sha256:572cebbc2b15e6f84c077742952674889cb63cd5e9b80abdffcbe587b6f19183
#
# Two targets. `check` is a CLI image with the development dependencies; the
# repository check runs the linters and the tests in it. The default target is
# the production image: php-fpm on port 9000, behind a front proxy that speaks
# FastCGI. Started with `php artisan queue:work` instead, the same image is the
# queue worker. Configuration comes from the environment; see .env.example.

FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer

# The CLI base, shared by the check image and the dependency build.
# intl: the ICU sentence rules that split a long comment for masking.
# pcntl: as in the production image, so a test worker ends a job that overruns the way a real one does.
FROM php:8.4.28-cli-alpine3.24@sha256:d64c04fbee7a93c48226fe40380b5e121856d90739dadb7c74574f9995338700 AS cli
RUN apk add --no-cache libpq icu-libs \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev icu-dev \
    && docker-php-ext-install pdo_pgsql intl pcntl \
    && apk del .build-deps
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
# The retrieval package arrives through the named build context `retrieval`
# (`--build-context retrieval=packages/retrieval`, `additional_contexts` in Compose), where the
# path repository in composer.json finds it. Composer copies it into vendor, so the production
# image needs nothing outside /srv/app. The package's own .dockerignore decides what the context holds.
COPY --from=retrieval composer.json /srv/packages/retrieval/
COPY --from=retrieval src /srv/packages/retrieval/src
COPY --from=retrieval config /srv/packages/retrieval/config
COPY --from=retrieval database /srv/packages/retrieval/database
WORKDIR /srv/app

FROM cli AS check
COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress \
    && composer clear-cache
COPY . .
RUN composer dump-autoload --optimize --no-interaction

# Production dependencies only, resolved with the same extensions as they run with.
FROM cli AS build
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN rm -rf tests phpunit.xml phpstan.neon pint.json \
    && composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction \
    && composer check-platform-reqs --no-dev

FROM php:8.4.28-fpm-alpine3.24@sha256:c0e41e0c856bf97b2e749f40a804031ce938d0d496c4c7d91ad416d993172826
# fcgi: cgi-fcgi, which the health check uses to ping php-fpm directly.
# pcntl: lets the queue worker finish its job when told to stop, and end a job that overruns.
# intl: the ICU sentence rules that split a long comment for masking.
RUN apk add --no-cache libpq fcgi icu-libs \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev icu-dev \
    && docker-php-ext-install pdo_pgsql opcache pcntl intl \
    && apk del .build-deps \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf
WORKDIR /srv/app
COPY --from=build /srv/app /srv/app
# Only what the framework writes at runtime belongs to the worker user.
RUN chown -R www-data:www-data storage bootstrap/cache
# The uploads volume's mount point and PHP's folder for uploads in progress: a new named volume
# takes this owner and mode on its first mount.
RUN mkdir -p /srv/uploads/incoming && chown -R www-data:www-data /srv/uploads && chmod -R 0700 /srv/uploads

USER www-data
EXPOSE 9000

HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD ["sh", "docker/healthcheck.sh"]

ENTRYPOINT ["sh", "docker/entrypoint.sh"]
CMD ["php-fpm"]
