#!/usr/bin/env bash
# Runs the Newman (Postman) collection and the k6 load test against an ISOLATED
# API instance that uses the separate `fleetrent_test` PostgreSQL database.
# Requires the compose stack (postgres, redis) to be running:  docker compose up -d
set -euo pipefail
cd "$(dirname "$0")/.."

NET="${COMPOSE_NETWORK:-mini-car-rental-api_default}"
IMAGE="${APP_IMAGE:-mini-car-rental-runtime}"
NAME=fleetrent-api-test
PORT=8090
ROOT="$(pwd -W 2>/dev/null || pwd)"
TARGET="${1:-all}"   # newman | k6 | all

export MSYS_NO_PATHCONV=1
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker compose exec -T postgres psql -U postgres -tc "SELECT 1 FROM pg_database WHERE datname='fleetrent_test'" | grep -q 1 \
  || docker compose exec -T postgres psql -U postgres -c "CREATE DATABASE fleetrent_test"

APP_ENV_ARGS=(-e DB_DATABASE=fleetrent_test -e QUEUE_CONNECTION=sync -e MAIL_MAILER=log
  -e BROADCAST_CONNECTION=null -e REDIS_PREFIX=fleetrent_apicheck_ -e PHP_CLI_SERVER_WORKERS=4)

# Fresh, seeded, isolated database (never the development database).
docker run --rm --network "$NET" "${APP_ENV_ARGS[@]}" -v "$ROOT:/var/www/html" -w /var/www/html "$IMAGE" \
  php artisan migrate:fresh --seed --force >/dev/null

cleanup
docker run -d --name "$NAME" --network "$NET" -p "127.0.0.1:$PORT:8000" "${APP_ENV_ARGS[@]}" \
  -v "$ROOT:/var/www/html" -w /var/www/html/public "$IMAGE" \
  php -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/dev/null
for _ in $(seq 1 30); do curl -fs "http://127.0.0.1:$PORT/up" >/dev/null && break; sleep 1; done
# Warm-up so cold bind-mount/opcache start does not skew measurements.
for _ in 1 2 3; do curl -fs "http://127.0.0.1:$PORT/api/cars?per_page=1" >/dev/null || true; done

if [ "$TARGET" = newman ] || [ "$TARGET" = all ]; then
  # Credentials of the seeded SYNTHETIC local users; override via env vars if you changed the seeder.
  docker run --rm --network "$NET" -v "$ROOT/tests/api/postman:/etc/newman" postman/newman:6-alpine \
    run fleetrent.postman_collection.json -e fleetrent.postman_environment.example.json \
    --env-var "baseUrl=http://$NAME:8000/api" \
    --env-var "adminEmail=${ADMIN_EMAIL:-admin@example.com}" --env-var "adminPassword=${ADMIN_PASSWORD:-password}" \
    --env-var "userEmail=${USER_EMAIL:-user@example.com}" --env-var "userPassword=${USER_PASSWORD:-password}"
fi

if [ "$TARGET" = k6 ] || [ "$TARGET" = all ]; then
  docker run --rm --network "$NET" -e "BASE_URL=http://$NAME:8000/api" -v "$ROOT/tests/api/k6:/scripts" \
    grafana/k6:latest run /scripts/vehicles-list.js
fi
