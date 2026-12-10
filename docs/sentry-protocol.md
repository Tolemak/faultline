[↑ Index](../README.md#docs) · [Polska wersja](sentry-protocol.pl.md)

# Sentry protocol support

Apps keep the official Sentry SDKs and only point the DSN here. Tested with the PHP SDK (`sentry/sentry` 4) in the test suite and with recorded envelopes from the Python (Django, 2.18) and JavaScript (browser and Node, 8.40) SDKs.

| Part of the protocol | Support |
| --- | --- |
| `POST /api/<project>/envelope/` | Yes. Items of type `event` are stored; every other item type (transactions, sessions, client reports, attachments, check-ins, logs) is accepted and dropped |
| `POST /api/<project>/store/` (legacy) | Yes, the key must come in `X-Sentry-Auth` or `?sentry_key=` |
| Authentication | `sentry_key` in `X-Sentry-Auth` or the query string, or the `dsn` in the envelope header; a wrong or missing key gets 401, an unknown project 404 |
| Compression | `gzip` (also `x-gzip`) and `deflate` (zlib or raw); any other `Content-Encoding` is refused with 415 |
| Browser SDKs | CORS with per-project allowed origins (`--origin`, `*` allows any), `OPTIONS` preflight; other origins get 403 |
| Rate limits | Per project, a sliding window of `INGEST_RATE_LIMIT` per minute (default 300): each request takes one token, an envelope with N events takes N; 429 with `Retry-After` and `X-Sentry-Rate-Limits`, so SDKs back off. Failed authentication is limited per client IP (`INGEST_FAILURE_RATE_LIMIT`, default 30 per minute) |
| Size limits | 1 MiB on the wire and after decompression, 100 items per envelope, JSON depth 64 |
| Stored event data | Message, exception chain (last 10) with stack frames (last 250), source context and local variables, level, platform, environment, release, transaction name, tags, contexts, user without IP address, request, extra; `fingerprint` overrides grouping (`{{ default }}` keeps the default parts) |
| Scrubbing | Secret-looking keys, auth and cookie headers, card numbers and IBANs are scrubbed before the event is saved; until then the raw payload only waits in the Messenger queue |
| Not supported | Breadcrumbs, performance data, release health, attachments and minidumps, profiles, cron monitors, logs, source maps and debug symbols |
