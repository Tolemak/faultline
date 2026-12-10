# Faultline

[![CI](https://github.com/Tolemak/faultline/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Tolemak/faultline/actions/workflows/ci.yml)

[Polska wersja](README.pl.md)

Self-hosted error tracker for my own apps. It speaks the Sentry protocol, so apps keep the official Sentry SDKs and only point the DSN here. Symfony 8, PostgreSQL, Messenger.

Live demo (read-only, one-click login): [faultline-demo.tolemak.pl](https://faultline-demo.tolemak.pl/demo). It runs on the same small VPS as production, within the memory limits from [Demo instance](#demo-instance).

## Sentry protocol support

Tested with the PHP SDK (`sentry/sentry` 4) in the test suite and with recorded envelopes from the Python (Django, 2.18) and JavaScript (browser and Node, 8.40) SDKs.

| Part of the protocol | Support |
| --- | --- |
| `POST /api/<project>/envelope/` | Yes. Items of type `event` are stored; every other item type (transactions, sessions, client reports, attachments, check-ins, logs) is accepted and dropped |
| `POST /api/<project>/store/` (legacy) | Yes, the key must come in `X-Sentry-Auth` or `?sentry_key=` |
| Authentication | `sentry_key` in `X-Sentry-Auth` or the query string, or the `dsn` in the envelope header |
| Compression | `gzip` (also `x-gzip`) and `deflate` (zlib or raw); any other `Content-Encoding` is refused with 415 |
| Browser SDKs | CORS with per-project allowed origins (`--origin`, `*` allows any), `OPTIONS` preflight; other origins get 403 |
| Rate limits | Per project, a sliding window of `INGEST_RATE_LIMIT` per minute (default 300): each request takes one token, an envelope with N events takes N; 429 with `Retry-After` and `X-Sentry-Rate-Limits`, so SDKs back off. Failed authentication is limited per client IP (`INGEST_FAILURE_RATE_LIMIT`, default 30 per minute) |
| Size limits | 1 MiB on the wire and after decompression, 100 items per envelope, JSON depth 64 |
| Stored event data | Message, exception chain (last 10) with stack frames (last 250), source context and local variables, level, platform, environment, release, transaction name, tags, contexts, user without IP address, request, extra; `fingerprint` overrides grouping (`{{ default }}` keeps the default parts). Secret-looking keys, auth and cookie headers, card numbers and IBANs are scrubbed before the event is saved; until then the raw payload only waits in the Messenger queue |
| Not supported | Breadcrumbs, performance data, release health, attachments and minidumps, profiles, cron monitors, logs, source maps and debug symbols |

## Development

Configuration comes from environment variables. For local work copy the template, set `APP_ENV=dev`, a random `APP_SECRET` and `DATABASE_URL`:

```sh
cp .env.example .env.local
docker compose up -d
docker compose exec app composer install
docker compose exec app bin/console doctrine:migrations:migrate -n
docker compose exec app bin/console faultline:user:create admin
docker compose exec app bin/console messenger:consume async -vv
```

The app listens on `http://127.0.0.1:8000` (`APP_PORT` changes it).

## Production

On the server fill in every value of `container/.env` (it is read by Compose, never baked into the image), then run the deploy script (build, migrations, `web` + `worker` + `db`):

```sh
cp .env.example container/.env
container/deploy.sh
```

`web` binds to `127.0.0.1:$FAULTLINE_PORT`; put a reverse proxy with TLS in front of it. Migrations run in `deploy.sh`, not on container start. After the checks pass on `main`, CI also publishes a ready-to-run image `ghcr.io/tolemak/faultline:<commit sha>` (and `:latest`): the full build plus a non-root Apache on port 8080 (`container/Dockerfile.runtime`), with a signed build provenance attestation. A server can pull it and check it with `gh attestation verify` instead of building; CI never connects to the server.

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
| `faultline:demo:seed --force` | Wipe the database and load synthetic demo data (only with `FAULTLINE_DEMO=1` and no users other than `demo`) |

## Integrations

- Telegram: set `TELEGRAM_BOT_TOKEN` and `TELEGRAM_CHAT_ID` to get new issues and regressions, at most one message per issue per hour.
- Digest: set `DIGEST_TOKEN` (32+ characters) and call `GET /api/digest` with `Authorization: Bearer <token>`. Empty or shorter tokens disable the endpoint (404); requests are limited to 10 per minute per IP (429).

## Status bar

`assets/tolemak-bar/tolemak-bar.js` is the shared status bar for all Tolemak apps: a `<tolemak-bar>` element with `<tolemak-field>` children.

- Plain custom elements with no dependencies, so the same file works in React, Twig and static pages.
- Colors come from the host page through `--tb-*` custom properties.
- Styles are constructed stylesheets instead of `<style>` tags, so the bar also works under a strict `style-src` CSP.
- `langList()` is a method, not a getter: React 19 assigns attributes as properties when the element has one of that name.
- Apps with their own theme state cancel the `tolemak-theme` event and apply the theme themselves; otherwise the bar sets `data-theme` and stores the choice in `localStorage`. With storage disabled the choice lasts until reload.
- Language needs the app's own translations, so the bar only announces the choice.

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
