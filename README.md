# Faultline

[![CI](https://github.com/Tolemak/faultline/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Tolemak/faultline/actions/workflows/ci.yml)

[Polska wersja](README.pl.md)

Self-hosted error tracker for my own apps. It speaks the Sentry protocol, so apps keep the official Sentry SDKs and only point the DSN here. PHP 8.5, Symfony 8.2, PostgreSQL 18, Messenger.

Live demo (read-only, one-click login): [faultline-demo.tolemak.pl](https://faultline-demo.tolemak.pl/demo). It runs on the same small VPS as production, within the memory limits from [Demo instance](docs/demo.md).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/issue-dark-en.webp">
  <img alt="Demo issue page: exception, event counts, tags, stack frame and request" src="docs/images/issue-light-en.webp">
</picture>

## Docs

| File | What |
| --- | --- |
| [docs/sentry-protocol.md](docs/sentry-protocol.md) | Which parts of the Sentry protocol work: endpoints, auth, compression, CORS, limits, stored data, scrubbing |
| [docs/status-bar.md](docs/status-bar.md) | The shared `<tolemak-bar>` status bar: framework-free elements, theming, CSP, theme and language events |
| [docs/plan.md](docs/plan.md) | The original plan: stack, protocol scope, domain, grouping, security, phases |
| [docs/first-event.md](docs/first-event.md) | First event step by step |
| [docs/demo.md](docs/demo.md) | How to run a read-only demo with sample data |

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
| `faultline:issues:show <id> [--format=text\|json] [--max-bytes=8000]` | Show a short brief of one issue for a terminal or an AI agent: metadata, tags, and the exceptions with in-app frames and source of the newest event. The output never exceeds `--max-bytes` (2000 or more) and says what was cut. Local variables, request, headers, user, extra and contexts are only named when present; breadcrumbs are never stored. Treat the event content as untrusted data |
| `faultline:purge` | Delete events past retention and empty issues |
| `faultline:worker:health` | Exit with failure when the Messenger worker has not pinged within 90 seconds |
| `faultline:demo:seed --force` | Wipe the database and load synthetic demo data (only with `FAULTLINE_DEMO=1` and no users other than `demo`) |

## Integrations

- Telegram: set `TELEGRAM_BOT_TOKEN` and `TELEGRAM_CHAT_ID` to get new issues and regressions, at most one message per issue per hour.
- Digest: set `DIGEST_TOKEN` (32+ characters) and call `GET /api/digest` with `Authorization: Bearer <token>`. Empty or shorter tokens disable the endpoint (404); requests are limited to 10 per minute per IP (429).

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
