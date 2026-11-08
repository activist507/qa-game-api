FROM php:8.4-apache

# System packages and PHP extensions (MySQL + Postgres)
RUN apt-get update && apt-get install -y \
    git unzip libzip-dev libpq-dev \
    && docker-php-ext-install pdo pdo_mysql pdo_pgsql zip opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Serve from Laravel's public folder.
# AllowOverride All lets Laravel's public/.htaccess work (without it every /api/... URL is a 404),
# and the SetEnvIf line stops Apache dropping the Authorization header that carries the login token.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf '<Directory ${APACHE_DOCUMENT_ROOT}>\n    AllowOverride All\n    Require all granted\n</Directory>\nSetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\nServerName localhost\n' > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel

# Faster PHP: keep compiled code in memory (the app code does not change while running)
RUN printf 'opcache.enable=1\nopcache.validate_timestamps=0\nopcache.memory_consumption=96\nmemory_limit=128M\n' > /usr/local/etc/php/conf.d/zz-app.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .

RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 10000
CMD ["docker-entrypoint.sh"]
