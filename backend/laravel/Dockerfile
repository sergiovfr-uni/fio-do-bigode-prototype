FROM php:8.3-cli-alpine
RUN apk add --no-cache git unzip libzip-dev oniguruma-dev icu-dev mysql-client libpng-dev \
    && docker-php-ext-install pdo_mysql mbstring intl zip gd
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/app/private storage/app/public storage/logs \
    && chmod -R 775 bootstrap/cache storage
RUN composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
RUN chown -R www-data:www-data storage bootstrap/cache
EXPOSE 8080
CMD test "$RAILWAY_ENVIRONMENT_ID" = "c9885b25-b996-4dce-aa99-9f8bb84f2524" && test "$RAILWAY_SERVICE_ID" = "293548b3-a62c-4709-8894-430d97f1fe56" && test "${DIDIT_ENVIRONMENT:-sandbox}" = "sandbox" && php artisan config:cache && php artisan migrate --force && php artisan db:seed --class=PlanSeeder --force && php artisan db:seed --class=AdminUserSeeder --force && php artisan db:seed --class=GooglePlayReviewSeeder --force && php artisan serve --host=0.0.0.0 --port=${PORT:-8080}
