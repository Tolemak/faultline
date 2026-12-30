[↑ Index](../README.md#docs) · [Polska wersja](sentry-protocol.pl.md)

# Sentry protocol support

Apps keep the official Sentry SDKs and only point the DSN here. Tested with the PHP SDK (`sentry/sentry` 5) in the test suite and with recorded envelopes from the Python (Django, 2.18) and JavaScript (browser and Node, 8.40) SDKs.

| Part of the protocol | Support |
| --- | --- |
| `POST /api/<project>/envelope/` | Yes. Items of type `event` are stored; every other item type (transactions, sessions, client reports, attachments, check-ins, logs) is accepted and dropped |
| `POST /api/<project>/store/` (legacy) | Yes, the key must come in `X-Sentry-Auth` or `?sentry_key=` |
| Authentication | `sentry_key` in `X-Sentry-Auth` or the query string, or the `dsn` in the envelope header; a wrong or missing key gets 401, an unknown project 404 |
| Compression | None (`identity`, `none` or no header), `gzip` (also `x-gzip`) and `deflate` (zlib or raw); any other `Content-Encoding` is refused with 415 |
| Browser SDKs | CORS with per-project allowed origins (`--origin`, `*` allows any), `OPTIONS` preflight; other origins get 403 |
| Rate limits | Per project, a sliding window of `INGEST_RATE_LIMIT` per minute (default 300): each request takes one token, an envelope with N events takes N; 429 with `Retry-After` and `X-Sentry-Rate-Limits`, so SDKs back off. An envelope with more events than the whole limit gets 400 and has to be split. Failed authentication is limited per client IP (`INGEST_FAILURE_RATE_LIMIT`, default 30 per minute). CORS preflight (`OPTIONS`) has its own per-IP window (`INGEST_PREFLIGHT_RATE_LIMIT`, default 120 per minute) and does not spend the project budget |
| Size limits | 1 MiB on the wire and after decompression, 100 items per envelope, JSON depth 64, 30,000 JSON elements (object members and list items at every level) per event (400). When the key comes only from the envelope `dsn`, the envelope header may take 48 KiB and must end within the first 64 KiB of compressed input, otherwise 413 |
| Stored event data | Message, exception chain (last 10) with stack frames (last 250), source context and local variables, level, platform, environment, release, transaction name, tags, contexts, user without IP address (also removed from request headers and `REMOTE_ADDR`), request, extra; `fingerprint` overrides grouping (`{{ default }}` keeps the default parts) |
| Scrubbing | Before the event is saved, secrets, card numbers and IBANs are masked as described in [What is masked](#what-is-masked). This backs up scrubbing in the SDK rather than replacing it. Until then the raw payload waits in the Messenger queue; when retries run out it stays in the `failed` queue in PostgreSQL, which `faultline:purge` empties after 30 days |
| Not supported | Breadcrumbs, performance data, release health, attachments and minidumps, profiles, cron monitors, logs, source maps and debug symbols |

## Grouping of frontend builds

An error stays one issue after a new frontend build. Only the grouping changes; the stored event keeps the original names.

- The host and the query string of a script address do not count.
- A build hash at the end of a `.js`, `.mjs` or `.cjs` name does not count: 7 or 8 mixed characters (`index-BkD2x9Qe.js`) or 4 to 64 hex ones with both digits and letters (`chunk.8f3e.min.js`), all lower-case or all upper-case (`app-AB12CD34.js`). Names such as `app-settings.js` and `jquery-3.7.1.js` stay different. A hash that looks like a word or a plain number is not recognised.
- In files with such a hash, function names of one or two characters do not count, but the file name without its hash does. When the failing function has no readable name, the normalised error message is used too.
- A `fingerprint` sent by the client is not changed; only `{{ default }}` in it follows these rules.

Issues from before this rule:

- An old issue is found only by an event that the old rule would have put in it: the same script addresses, including the host, the query string and the build hash, and the same function names. An event from another address or a newer build does not find it and may open a new issue, with an alert.
- An event that finds an old issue is always added to it. If the issue was resolved, it reopens as a regression, with an alert; otherwise there is no alert.
- With that event the old issue moves to the new grouping, unless another issue is already there. Old issues that now match are not joined: the first one to get an event moves and also takes the events of new builds; the others get only events that match their old grouping.

## What is masked

| Data | What happens |
| --- | --- |
| Secrets | The value becomes `[filtered]` when its key contains `password`, `passwd`, `secret`, `token`, `api_key`, `authorization`, `basic_auth`, `bearer`, `cookie`, `session`, `csrf`, `dsn`, `private` or the separate word `auth` (`x-auth-token`, but not `author`). Letter case does not matter |
| Card numbers | 13 to 19 digits with a valid Luhn checksum become `[card]`, also when single spaces or dashes split them. When other numbers stand next to the card, all its groups need at least three digits, except the first and the last one: `12 41 1111 1111 1111 11` becomes `12 [card]`, but a list such as `12 41 11 11 11 11 11 11 11` stays. Integers count too, except 13, 16 and 19-digit ones starting with 1, which are treated as timestamps |
| IBANs | An IBAN in capital letters with a valid checksum becomes `[iban]`, also with single spaces. It stays when a number or a word in capital letters follows after a single space |
| Headers and addresses | `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie` and headers with the client address (`X-Forwarded-For`, `X-Real-IP`, `Forwarded`, `CF-Connecting-IP`, `True-Client-IP`) are removed, and so are `REMOTE_ADDR`, the request cookies and the user's `ip_address` |

Where it applies:

- Secrets by key: tags, contexts, user, extra, local variables, exception mechanism, and the request: headers, environment, URL parameters (also after `#`), query string and body. A raw body is searched for keys when it is a form or JSON, also JSON that is cut off or malformed. In such broken JSON any text in front of a colon counts as a key, even inside a value, so more than the secret may be masked.
- Card numbers and IBANs: all of the above, keys included, and the message, transaction name, exception type and value, and source context.
- Encoded card numbers and IBANs: URL encoding (`%20`, `+`) in the URL, query string and form body, `\u` escapes in a raw JSON body. The digits of an escape are not part of a number: in `%2012345678901` the number is `12345678901`.
- Keys of one map that look the same after masking get a number, so no value is lost: `[card]`, `[card] 2`.

Not masked: floating-point numbers, release, environment, platform, fingerprint, exception module, and file, module and function names in stack frames. Keys are not looked for inside other text, such as the message, a plain text or multipart body, or a URL in a header.
