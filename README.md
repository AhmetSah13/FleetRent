# FleetRent

**Car Rental Management Platform**

![CI](https://github.com/AhmetSah13/FleetRent/actions/workflows/ci.yml/badge.svg)

FleetRent is a car rental management application: a Laravel REST API with a React frontend. It is a
portfolio project that demonstrates a broad set of backend engineering practices at a small, working scale:
authentication and roles, business rules with row-level locking, asynchronous jobs, scheduled tasks,
S3-compatible object storage, real-time events, containerisation, CI and several layers of automated testing.

> Legacy identifiers kept on purpose for data compatibility: the PostgreSQL database name `mini_car_rental`
> and the Compose project names (`mini-car-rental-api`, `-prod`, `-deploy`). Compose derives volume and network
> names from the project name, so renaming it would orphan existing data volumes.

## Implemented features

- **Fleet and rentals** – brands, vehicles, customers and rentals. A rental computes its price, and a vehicle
  can only be rented while it is available (enforced with `SELECT … FOR UPDATE`).
- **Authentication and authorisation** – Laravel Sanctum bearer tokens, `admin` / `user` roles, per-route rate limits. Rental endpoints (and the rental screens) are **admin only**.
- **Queued e-mail** – a successful rental dispatches a Redis-backed job (after the DB transaction commits) that
  sends a confirmation e-mail. Retries, timeout and failed-job handling are configured; a queue outage can never
  fail or roll back a rental. Processed by **Laravel Horizon**; mail is captured locally by **Mailpit**.
- **Scheduler** – `rentals:check-overdue` logs a structured summary of active rentals past their end date.
  Read-only and idempotent; frequency is configurable (`OVERDUE_CHECK_CRON`, default hourly).
- **Vehicle images** – one optional image per vehicle, uploaded by admins to S3-compatible object storage
  (RustFS locally). Content-based type validation, size and dimension limits, generated object keys, the key is
  stored in PostgreSQL, the bucket is private and images are streamed through the API. Replacing or deleting an
  image removes the old object; a failed upload or DB update never loses the existing image.
- **Real-time** – Laravel Reverb broadcasts new vehicles and rentals to the admin UI.
- **API documentation** – Scribe (`/docs`).

## Technology stack

| Area | Technology |
|------|------------|
| Backend | PHP 8.4, Laravel 12.76, Sanctum 4.3, Reverb 1.10, Horizon 5.52 |
| Data | PostgreSQL 16, Redis 7 (cache, queue) |
| Object storage | Laravel Storage + Flysystem S3 adapter 3.35, RustFS 1.0.7 (S3-compatible, local) |
| Mail | Mailpit v1.34.1 (local SMTP sink) |
| Frontend | React 19, TypeScript, Vite, TanStack Query, Tailwind CSS |
| Testing | PHPUnit (SQLite suite + PostgreSQL integration suite), Postman/Newman, k6 |
| Delivery | Docker Compose, GitHub Actions, GHCR image publishing |

## Architecture

```mermaid
flowchart LR
    Browser[React SPA] -->|REST + Sanctum token| API[Laravel API]
    Browser -->|WebSocket| Reverb[Reverb]
    API --> PG[(PostgreSQL)]
    API -->|dispatch job| Redis[(Redis)]
    Redis --> Horizon[Horizon worker]
    Horizon -->|SMTP| Mailpit[Mailpit]
    Scheduler[Scheduler] -->|rentals:check-overdue| PG
    API -->|S3 API| RustFS[(RustFS bucket)]
    API -.->|streams image| Browser
```

The backend is feature-based: `app/Features/{Auth,Brands,Cars,Customers,Rentals}` (controllers, requests,
resources, services) plus `app/Shared`.

## Running with Docker (local development)

Prerequisites: Docker with Compose.

```bash
cp .env.docker.example .env
docker compose up -d --build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose exec app php artisan migrate:fresh --seed
```

Queue, mail and object-storage settings for the containers are defined in `docker-compose.yml`
(`x-fleetrent-env`) and take precedence over `.env`. The API container runs PHP's built-in server directly
(not `artisan serve`) so these container variables are honoured.

| Service | URL / port | Notes |
|---------|-----------|-------|
| API | http://127.0.0.1:8080 | Docs at `/docs` after `php artisan scribe:generate` |
| Frontend | http://127.0.0.1:5173 | needs `frontend/.env` (copy from `frontend/.env.example`) |
| Mailpit UI | http://127.0.0.1:8025 | bound to loopback only; SMTP is internal |
| Horizon | http://127.0.0.1:8080/horizon | admin only, see below |
| RustFS | not published | reachable only on the compose network; console not exposed |

Other services: `horizon` (queue worker), `scheduler` (`schedule:work`), `reverb`, `rustfs`, one-shot
`rustfs-init` (creates the private bucket), `postgres`, `redis`.

Seeded development users (synthetic, local only): `admin@example.com` and `user@example.com`, password `password`.

**Horizon dashboard access.** The dashboard is a browser UI, so it cannot use bearer tokens (they would have to
travel in URLs). It uses HTTP Basic authentication against the users table and a gate that allows only the
`admin` role, enforced in **every** environment (Horizon's default of "open when `APP_ENV=local`" is disabled
because the local stack is exposed through Docker). Basic auth is only safe over HTTPS outside local use.

Production-style stacks (`docker-compose.prod.yml`, `docker-compose.deploy.yml`) also gained `horizon` and
`scheduler` services. Set `QUEUE_CONNECTION=redis`, real SMTP settings and the `AWS_*` bucket variables in your
`.env.production` / `.env.deploy` before using them. Operations guide: [docs/DOCKER_OPS.md](docs/DOCKER_OPS.md).

### Object storage configuration

| Variable | Purpose |
|----------|---------|
| `VEHICLE_IMAGE_DISK` | Filesystem disk used for vehicle images (default `vehicle_images`) |
| `AWS_ENDPOINT`, `AWS_BUCKET`, `AWS_DEFAULT_REGION` | S3 endpoint, bucket and region |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | Credentials (local defaults come from `RUSTFS_ACCESS_KEY` / `RUSTFS_SECRET_KEY`) |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `true` for RustFS/MinIO-style endpoints |

The integration is tested against **S3-compatible local storage (RustFS)** only. It has not been tested against
a deployed AWS S3 bucket.

## Testing

```bash
# Default suite (SQLite in-memory): API feature tests, queue/mail, Horizon access, scheduler, image upload
php artisan test

# PostgreSQL integration suite: real concurrency, rollback, status consistency
# (needs a reachable PostgreSQL with a database ending in _test; refuses to run otherwise)
docker compose exec postgres psql -U postgres -c "CREATE DATABASE fleetrent_test"
vendor/bin/phpunit -c phpunit.pgsql.xml

# Postman collection (Newman) and k6 load test against an isolated API + fleetrent_test database
./scripts/run-api-checks.sh          # all; or: newman | k6
```

> Do not run `php artisan test` inside the compose `app` container: that container carries the development
> database settings. Run it on the host or in a one-off container without the project `.env` variables.

- The PostgreSQL concurrency tests start independent PHP processes with their own DB connections; sequential
  requests would not prove locking.
- `scripts/run-api-checks.sh` starts a throw-away API container, rebuilds and seeds `fleetrent_test`, and runs
  `tests/api/postman/fleetrent.postman_collection.json` (11 requests, tokens obtained at runtime; the example
  environment contains no credentials) and `tests/api/k6/vehicles-list.js`.
- CI (`.github/workflows/ci.yml`) runs the SQLite suite, the PostgreSQL integration suite, frontend lint/build and
  a production Docker build check. `publish-images.yml` (push to `main`) runs the same SQLite, PostgreSQL and frontend checks before publishing images to GHCR.

## Verified results

Measured on 2026-12-08 on a single developer machine (Windows 11, Docker Desktop, 16 CPUs, 16 GB RAM; stack
running as the development compose setup with bind mounts):

| Check | Result |
|-------|--------|
| SQLite suite (`php artisan test`) | 76 passed, 265 assertions |
| PostgreSQL suite (`phpunit.pgsql.xml`) | 10 passed, 33 assertions |
| Frontend lint / build | 0 warnings, 0 errors / build succeeded |
| Queued e-mail | Rental request → Redis → Horizon worker → message with synthetic recipient visible in Mailpit; with Mailpit stopped the job retried and landed in `failed_jobs` while the rental still returned `201` |
| Horizon access | anonymous `401`, normal user `403`, admin `200` (also with `APP_ENV=local`) |
| Scheduler | `schedule:list` shows the task; the scheduler container executed it every minute when `OVERDUE_CHECK_CRON="* * * * *"`; logs show the structured summary |
| Image upload | Admin upload to RustFS, retrieval byte-identical, old object removed on replace, user `403`, disguised file `422`, anonymous bucket access `403`; image rendered in the React vehicle list |
| Newman | 12 requests, 19 assertions, 0 failed |
| k6 (`GET /api/cars`, 45 req/min for 60 s, below the 60/min limit) | 45 requests, 0 % errors, 100 % checks, avg 785 ms, median 427 ms, p95 2.0 s, max 2.9 s |
| Dependency advisories | `composer audit`: none (framework 12.62 → 12.76, `symfony/yaml` 8.1.1 → 8.1.13); `npm audit --omit=dev`: 0 |

The k6 numbers come from a local development setup (PHP built-in server, no opcache, bind-mounted source) and
say nothing about production scalability. The default p95 threshold (3 s, `P95_MS`) is deliberately lenient for
this setup.

## Fixes made while adding PostgreSQL tests

Confirmed in `RentalService` and covered by regression tests:

- A rental created with status `completed`/`cancelled` left the vehicle marked `rented`.
- Re-activating a closed rental did not check availability (double rental of one vehicle).
- Moving a rental between `cancelled` and `completed`, or deleting an old rental, marked a vehicle `available`
  even when another active rental held it.
- `delete()` now re-reads the rental under a row lock instead of trusting a possibly stale model.

## Rental authorization and update rules

- All `/api/rentals` endpoints require the `admin` role (`403` otherwise). Customers are not linked to user
  accounts, so ownership cannot be established securely; non-admin self-service rentals are therefore not offered.
- `car_id`, `start_date` and `end_date` cannot be changed after creation (`422`). Changing them would require
  releasing the old vehicle and recomputing the price; cancel the rental and create a new one instead.
  Status and `customer_id` can still be updated.

## Environment variables for non-compose setups

The `.env*.example` files could not be edited in this environment, so the variables below must be added manually
(compose already sets them for local Docker; values are placeholders):

```
QUEUE_CONNECTION=redis
REDIS_HOST=redis
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
MAIL_FROM_ADDRESS=noreply@fleetrent.test
MAIL_FROM_NAME=FleetRent
OVERDUE_CHECK_CRON="0 * * * *"
VEHICLE_IMAGE_DISK=vehicle_images
AWS_ACCESS_KEY_ID=<your-access-key>
AWS_SECRET_ACCESS_KEY=<your-secret-key>
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=<private-bucket-name>
AWS_ENDPOINT=<s3-compatible-endpoint>
AWS_USE_PATH_STYLE_ENDPOINT=true
```

## Known limitations

- Only the local S3-compatible service was tested; no AWS S3 verification.
- Newman and k6 are run through `scripts/run-api-checks.sh`, not in CI.
- `.env*.example` files were not updated (see above); the compose files carry local defaults.
- Horizon uses HTTP Basic authentication; use HTTPS in front of it outside local development.
- A `RentalCreated` broadcast job fails in `failed_jobs` if Reverb is not running (REST is unaffected).
- There is no customer self-service; a user↔customer link would be needed to offer it.

## License

MIT
