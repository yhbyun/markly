# Frontend assets: built once, copied into the PHP image.
FROM docker.io/library/node:22-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
RUN npm run build

# FrankenPHP: one binary that is both the web server and PHP, so no nginx + php-fpm pair.
FROM docker.io/dunglas/frankenphp:php8.5-trixie

# pcntl: lets queue:work enforce a job's $timeout.
# chromium + Korean fonts: page screenshots. unzip: composer downloads.
RUN install-php-extensions pcntl \
    && apt-get update \
    && apt-get install -y --no-install-recommends chromium fonts-noto-cjk unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
COPY --from=assets /app/public/build ./public/build
# public/ belongs to markly because Octane writes public/frankenphp-worker.php when it starts.
RUN composer dump-autoload --optimize --no-dev \
    && useradd --create-home --uid 1000 markly \
    && chown -R markly:markly storage bootstrap/cache /data/caddy /config/caddy \
    && chown markly:markly public

# Chromium refuses to drop its sandbox for root (see ScreenshotTaker): run as a normal user.
USER markly

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/app/storage/database.sqlite \
    CHROMIUM_PATH=/usr/bin/chromium \
    SERVER_NAME=:8080

EXPOSE 8080
ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["frankenphp", "php-server", "--root", "public/", "--listen", ":8080"]
