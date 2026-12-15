#!/bin/sh
# Prepara o container: chave do app, banco SQLite e migrações.
set -e
cd /app
DATA=/app/database/data
mkdir -p "$DATA"

if [ "$NOC_ROLE" = "app" ]; then
  # chave de criptografia: usa a do .env ou cria uma e guarda no volume
  if [ -z "$APP_KEY" ] && [ ! -s "$DATA/.app_key" ]; then
    php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$DATA/.app_key"
  fi
  [ -f "$DATA/noc.sqlite" ] || touch "$DATA/noc.sqlite"
  [ -z "$APP_KEY" ] && export APP_KEY="$(cat "$DATA/.app_key")"
  php artisan migrate --force
  php artisan view:cache >/dev/null
  touch "$DATA/.pronto"
else
  # o coletor espera o app preparar o banco
  i=0
  while [ ! -f "$DATA/.pronto" ] && [ $i -lt 60 ]; do sleep 1; i=$((i+1)); done
  [ -z "$APP_KEY" ] && [ -s "$DATA/.app_key" ] && export APP_KEY="$(cat "$DATA/.app_key")"
fi

exec "$@"
