# SMS-FWD backend — Laravel on nginx + php-fpm, tuned for Coolify.
# Uses serversideup/php which includes Laravel "autorun" automations
# (migrate --force, config/route/view cache) at container start.
FROM serversideup/php:8.3-fpm-nginx

# Coolify health check hits /up (Laravel's built-in health route).
ENV HEALTHCHECK_PATH="/up"

# Laravel automations on boot (see DEPLOY.md to toggle via env).
ENV AUTORUN_ENABLED=true
ENV AUTORUN_LARAVEL_MIGRATION_ISOLATION=true
ENV AUTORUN_LARAVEL_STORAGE_LINK=true
ENV PHP_OPCACHE_ENABLE=1

USER www-data
WORKDIR /var/www/html

# Install PHP dependencies first (better layer caching).
COPY --chown=www-data:www-data composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader || true

# App source.
COPY --chown=www-data:www-data . .

RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && composer dump-autoload --optimize

# serversideup image already exposes 8080 and runs nginx + php-fpm via S6.
