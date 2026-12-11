FROM php:8.5-cli-alpine AS worker
RUN apk add --no-cache libpng libwebp freetype libjpeg-turbo \
    && apk add --no-cache --virtual .gd-build libpng-dev libwebp-dev freetype-dev libjpeg-turbo-dev \
    && docker-php-ext-configure gd --with-webp \
    && docker-php-ext-install pcntl gd \
    && apk del .gd-build
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader
COPY src/ src/
COPY bin/start.php bin/auth.php bin/
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
    && composer check-platform-reqs --no-dev \
    && mkdir -p /data && chown www-data:www-data bin /data
RUN php -r 'new PDO("sqlite::memory:");'
USER www-data
EXPOSE 8080
CMD ["php", "bin/start.php", "start"]

FROM nginx:1.30-alpine AS web
COPY deploy/default.conf /etc/nginx/conf.d/default.conf
COPY web/ /srv/paint/
