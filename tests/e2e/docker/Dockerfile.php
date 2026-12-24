# PHP-FPM that runs Joomla and its CLI. The PHP version is a build argument
# so one file covers the whole matrix.
ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-fpm

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions mysqli pdo_mysql gd intl zip opcache \
	&& apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*

COPY php.ini /usr/local/etc/php/conf.d/zz-e2e.ini

WORKDIR /var/www/html
