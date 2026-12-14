FROM php:8.2-fpm

RUN apt-get update && apt-get install -y \
        libzip-dev unzip git \
    && docker-php-ext-install pdo pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php/php.ini /usr/local/etc/php/conf.d/aulasender.ini

RUN mkdir -p storage/logs storage/sessions storage/uploads \
    && chown -R www-data:www-data storage

USER www-data

CMD ["php-fpm"]
