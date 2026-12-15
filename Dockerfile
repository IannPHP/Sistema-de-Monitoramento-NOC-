# ---------- dependências PHP (composer)
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --classmap-authoritative

# ---------- imagem final: FrankenPHP (PHP 8.4 + servidor web Caddy)
FROM dunglas/frankenphp:1-php8.4-bookworm

# ping (latência da OLT) e sqlite3 (consultas manuais no banco)
RUN apt-get update \
 && apt-get install -y --no-install-recommends iputils-ping sqlite3 \
 && rm -rf /var/lib/apt/lists/*

ENV SERVER_NAME=:80 \
    APP_ENV=production

WORKDIR /app
COPY --from=vendor /app /app
COPY docker/entrypoint.sh /usr/local/bin/noc-entrypoint
RUN chmod +x /usr/local/bin/noc-entrypoint \
 && rm -f .env database/data/*.sqlite \
 && mkdir -p database/data storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache

ENTRYPOINT ["noc-entrypoint"]
CMD ["frankenphp", "php-server", "--root", "/app/public", "--listen", ":80"]
