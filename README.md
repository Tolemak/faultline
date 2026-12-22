# Faultline

[![CI](https://github.com/Tolemak/faultline/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Tolemak/faultline/actions/workflows/ci.yml)

[Polska wersja](README.pl.md)

Self-hosted error tracker for my own apps. It speaks the Sentry protocol, so apps keep the official Sentry SDKs and only point the DSN here. Symfony 8, PostgreSQL, Messenger.

Live demo (read-only, one-click login): [faultline-demo.tolemak.pl](https://faultline-demo.tolemak.pl/demo). It runs on the same small VPS as production, within the memory limits from [Demo instance](#demo-instance).

## Docs

| File | What |
| --- | --- |
| [docs/sentry-protocol.md](docs/sentry-protocol.md) | Which parts of the Sentry protocol work: endpoints, auth, compression, CORS, limits, stored data, scrubbing |
| [docs/status-bar.md](docs/status-bar.md) | The shared `<tolemak-bar>` status bar: framework-free elements, theming, CSP, theme and language events |
| [docs/plan.md](docs/plan.md) | The original plan: stack, protocol scope, domain, grouping, security, phases |

## Development

Configuration comes from environment variables. For local work copy the template and set `APP_ENV=dev`, a random `APP_SECRET` and `DEFAULT_URI=http://127.0.0.1:8000`. `compose.yaml` sets `DATABASE_URL` for the `app` container, so the value in `.env.local` does not apply there:

```sh
cp .env.example .env.local
docker compose up -d
docker compose exec app composer install
docker compose exec app bin/console doctrine:migrations:migrate -n
docker compose exec app bin/console faultline:user:create admin
docker compose exec app bin/console messenger:consume async -vv
```

The app listens on `http://127.0.0.1:8000`. To change the port, set `APP_PORT` in the shell or in `.env` next to `compose.yaml`: Docker Compose does not read `.env.local`. Then use the same port in `DEFAULT_URI`.

## First event

1. Create a project: `docker compose exec app bin/console faultline:project:create my-app`. The command prints the DSN `<scheme>://<public key>@<host>[:port]/<project id>`, built from `DEFAULT_URI`.
2. Put the DSN in the Sentry SDK of your app. An app on the same machine sends to `127.0.0.1` on `APP_PORT` (8000 by default), for example `http://<public key>@127.0.0.1:8000/1`.
3. Keep `messenger:consume async` running: ingest only queues the event, the worker stores it.
4. Trigger an error in the app, log in at `http://127.0.0.1:8000/login` and open the project. The issue appears in its list.

## Production

On the server, copy `.env.example` to `container/.env` once. Set a random `APP_SECRET`, the public HTTPS URL in `DEFAULT_URI`, `FAULTLINE_PORT`, `POSTGRES_DB`, `POSTGRES_USER` and `POSTGRES_PASSWORD`. Compose builds `DATABASE_URL` from the database settings. Use URL-safe credentials. Both application containers read this file at runtime. `.dockerignore` excludes it from the image.

Put a TLS reverse proxy in front of `127.0.0.1:$FAULTLINE_PORT`. Set `TRUSTED_PROXIES` to the proxy IP as seen by Apache (often the Docker bridge gateway), or a comma-separated list of proxy IPs or CIDRs. Leave it empty to trust no proxy. Configure the proxy to overwrite `X-Forwarded-For` and `X-Forwarded-Proto` with the client IP and scheme and preserve the public `Host`. Otherwise clients may spoof their IP or share a single rate limit.

Run `container/deploy.sh` from the repository root: it pulls, builds `web`, migrates in a one-off container, starts the stack and prunes dangling images.

- `web` maps the loopback port to Apache on port 80. Its health check requests `GET /health`.
- `worker` uses the same image as `www-data`. It runs `messenger:consume async` with a 3600-second time limit and a memory limit of 48 MiB by default. Docker restarts it on exit. Every 30 seconds, `php bin/console faultline:worker:health` checks for a heartbeat no more than 90 seconds old. An unhealthy status alone does not restart the container.
- `db` runs PostgreSQL 18 with the `db_data` volume and a `pg_isready` health check. See `container/compose.yaml` for resource limits.

After checks pass on `main`, CI publishes `ghcr.io/tolemak/faultline:<commit sha>` and `:latest` with signed build provenance. This separate image uses `container/Dockerfile.runtime` and runs Apache as a non-root user on port 8080. CI never connects to the server.

Daily cron on the host:

```sh
docker compose -f container/compose.yaml exec -T worker php bin/console faultline:purge
```

## Commands

| Command | Purpose |
| --- | --- |
| `faultline:user:create <username>` | Create the admin or reset its password |
| `faultline:project:create <name> [--origin=…] [--retention=30]` | Create a project and print its DSN |
| `faultline:project:rotate-key <slug>` | Replace the key and print the new DSN |
| `faultline:issues:list [--project=<slug>] [--since=24h] [--new] [--status=…] [--limit=50] [--format=table\|json]` | List issues (metadata only, never event payloads) for a review from the shell; `--since` takes an ISO date or an age (`90m`, `24h`, `7d`, `2w`), `--new` applies it to first seen |
| `faultline:purge` | Delete events past retention and empty issues |
| `faultline:worker:health` | Exit with failure when the Messenger worker has not pinged within 90 seconds |
| `faultline:demo:seed --force` | Wipe the database and load synthetic demo data (only with `FAULTLINE_DEMO=1` and no users other than `demo`) |

## Integrations

- Telegram: set `TELEGRAM_BOT_TOKEN` and `TELEGRAM_CHAT_ID` to get new issues and regressions, at most one message per issue per hour.
- Digest: set `DIGEST_TOKEN` (32+ characters) and call `GET /api/digest` with `Authorization: Bearer <token>`. Empty or shorter tokens disable the endpoint (404); requests are limited to 10 per minute per IP (429).

## Demo instance

Set `FAULTLINE_DEMO=1` on a separate instance with its own database. Then `/login` offers a one-click demo login, every write is refused, `/api/*` returns 404 and `faultline:demo:seed --force` (run it nightly) loads three synthetic projects with 14 days of events. On one host, give the demo clone its own `container/.env` with `COMPOSE_PROJECT_NAME=faultline-demo`, `FAULTLINE_IMAGE=faultline-demo` and a free `FAULTLINE_PORT`. A small demo fits in `FAULTLINE_WEB_MEM=128m`, `FAULTLINE_PHP_MEMORY=64M`, `FAULTLINE_WORKER_MEM=64m`, `FAULTLINE_WORKER_PHP_MEMORY=48M` and `FAULTLINE_WORKER_MEMORY_LIMIT=32M` (defaults: 160m, 96M, 80m, 64M, 48M). Never point real apps at a demo instance.

## Tests

```sh
vendor/bin/php-cs-fixer check
vendor/bin/phpstan analyse
vendor/bin/phpunit --coverage-clover var/coverage/clover.xml
php bin/check-coverage.php var/coverage/clover.xml 80
```

Tests read `.env.test` and need PostgreSQL through `DATABASE_URL` (environment variable or an untracked `.env.test.local`), plus the test database: `bin/console doctrine:database:create --env=test && bin/console doctrine:migrations:migrate -n --env=test`.

## License

MIT
