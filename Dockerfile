# Earlog: Apache + PHP 8.3, with the background workers in the same container (docker/scheduler.sh).
FROM php:8.3-apache

# gd (covers and artist pictures: JPEG, PNG, GIF, WebP), exif (rotated JPEGs), intl (accent-insensitive name matching), opcache.
# pdo_sqlite, curl, mbstring and sodium are part of the base image.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev libicu-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd exif intl opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite remoteip headers

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-earlog.ini"
COPY docker/entrypoint.sh /usr/local/bin/earlog-entrypoint
COPY docker/scheduler.sh /usr/local/bin/earlog-scheduler
RUN sed -i 's/\r$//' /usr/local/bin/earlog-entrypoint /usr/local/bin/earlog-scheduler \
    && chmod +x /usr/local/bin/earlog-entrypoint /usr/local/bin/earlog-scheduler

WORKDIR /var/www/html
COPY . .
RUN rm -rf docker && mkdir -p storage import && chown -R www-data:www-data storage import

# Time zone of the listening history (days, "today", local times of imported logs). Override with TZ in docker-compose.yml.
ENV TZ=UTC

EXPOSE 80
HEALTHCHECK --interval=1m --timeout=5s --start-period=20s CMD curl -fsS http://localhost/health > /dev/null || exit 1
ENTRYPOINT ["earlog-entrypoint"]
CMD ["apache2-foreground"]
