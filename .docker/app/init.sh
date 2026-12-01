#!/bin/sh
# Preparação única do ambiente. Roda no serviço "init" do docker-compose e é idempotente:
# pode rodar em todo "docker compose up" sem duplicar dados nem quebrar nada.
set -eu

ROOT=/var/www/html

prepare_env() {
    [ -f .env ] || cp .env.example .env
    composer install --no-interaction --prefer-dist --no-progress
    grep -q '^APP_KEY=.' .env || php artisan key:generate --force
}

echo "==> [api] dependências, .env e APP_KEY"
cd "$ROOT"
prepare_env

echo "==> [api] migrations e seeds"
php artisan migrate --force --seed

if [ -f "$ROOT/provider/composer.json" ]; then
    echo "==> [provider] dependências, .env e APP_KEY"
    cd "$ROOT/provider"
    prepare_env
    touch database/database.sqlite
    php artisan migrate --force
fi

echo "==> init concluído"
