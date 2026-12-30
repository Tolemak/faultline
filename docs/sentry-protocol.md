[↑ Index](../README.md#docs) · [Polska wersja](sentry-protocol.pl.md)

# Sentry protocol support

Apps keep the official Sentry SDKs and only point the DSN here. Tested with the PHP SDK (`sentry/sentry` 5) in the test suite and with recorded envelopes from the Python (Django, 2.18) and JavaScript (browser and Node, 8.40) SDKs.

| Part of the protocol | Support |
| --- | --- |
| `POST /api/<project>/envelope/` | Yes. Items of type `event` are stored; every other item type (transactions, sessions, client reports, attachments, check-ins, logs) is accepted and dropped |
| `POST /api/<project>/store/` (legacy) | Yes, the key must come in `X-Sentry-Auth` or `?sentry_key=` |
| Authentication | `sentry_key` in `X-Sentry-Auth` or the query string, or the `dsn` in the envelope header; a wrong or missing key gets 401, an unknown project 404 |
| Compression | None (`identity`, `none` or no header), `gzip` (also `x-gzip`) and `deflate` (zlib or raw); any other `Content-Encoding` is refused with 415. A Python app with the `brotli` package needs `_experiments={"transport_compression_algo": "gzip"}` in `sentry_sdk.init`, or all its events are refused (checked in SDK 2.18 and 3.1) |
| Browser SDKs | CORS with per-project allowed origins (`--origin`, `*` allows any), `OPTIONS` preflight; other origins get 403 |
| Rate limits | Per project, a sliding window of `INGEST_RATE_LIMIT` per minute (default 300): each request takes one token, an envelope with N events takes N; 429 with `Retry-After` and `X-Sentry-Rate-Limits`, so SDKs back off. An envelope with more events than the whole limit gets 400 and has to be split. Failed authentication is limited per client IP (`INGEST_FAILURE_RATE_LIMIT`, default 30 per minute). CORS preflight (`OPTIONS`) has its own per-IP window (`INGEST_PREFLIGHT_RATE_LIMIT`, default 120 per minute) and does not spend the project budget |
| Size limits | 1 MiB on the wire and after decompression, 100 items per envelope, JSON depth 64, 30,000 JSON elements (object members and list items at every level) per event (400). When the key comes only from the envelope `dsn`, the envelope header may take 48 KiB and must end within the first 64 KiB of compressed input, otherwise 413 |
| Stored event data | Message, exception chain (last 10) with stack frames (last 250), source context and local variables, level, platform, environment, release, transaction name, tags, contexts, user without IP address (also removed from request headers and `REMOTE_ADDR`), request, extra; `fingerprint` overrides grouping (`{{ default }}` keeps the default parts) |
| Scrubbing | Before the event is saved, secrets, card numbers and IBANs are masked as described in [What is masked](#what-is-masked). This backs up scrubbing in the SDK rather than replacing it. Until then the raw payload waits in the Messenger queue; when retries run out it stays in the `failed` queue in PostgreSQL, which `faultline:purge` empties after 30 days |
| Not supported | Breadcrumbs, performance data, release health, attachments and minidumps, profiles, cron monitors, logs, source maps and debug symbols |

## What is masked

| Data | What happens |
| --- | --- |
| Secrets | The value becomes `[filtered]` when its key contains `password`, `passwd`, `passphrase`, `pwd`, `credential`, `secret`, `token` (but not `tokenizer` or counters such as `max_tokens`), `jwt`, `api_key`, `access_key`, `authorization`, `basic_auth`, `bearer`, `cookie`, `session`, `csrf`, `dsn`, `private`, `database_url` or the separate word `auth` or `pass` (`x-auth-token`, `db_pass` and `dbPass`, but not `author`, `passed` or `bypass`). Snake, kebab and camel case all work. `PWD` and `OLDPWD` hold the working directory in every environment, so a value that starts like a path (`/`, `~`, `C:\` or `C:/`) stays under exactly these names, in any letter case; `db_pwd` is always masked |
| Secrets inside text | In `key=value` the value of such a key becomes `[filtered]`, also after `&`, `&amp;` or `;` and in a URL that was encoded once (`%3Ftoken%3D…`, up to `%26`). The value ends at a space, `&`, `#`, a quote, `<` or `>`, so in `password=abc;dbname=x` the rest is masked too; a value in quotes is masked up to the closing quote or the end of the line, and a quote after a backslash does not close it. In a correct raw JSON body each string is decoded first, and a string without secrets stays as it was sent. In `scheme://user:password@host` only the password is masked. Host, path and other parameters stay |
| Card numbers | 13 to 19 digits with a valid Luhn checksum become `[card]`, also when single spaces or dashes split them. When other numbers stand next to the card, all its groups need at least three digits, except the first and the last one: `12 41 1111 1111 1111 11` becomes `12 [card]`, but a list such as `12 41 11 11 11 11 11 11 11` stays. Integers count too, except 13, 16 and 19-digit ones starting with 1, which are treated as timestamps |
| IBANs | An IBAN in capital letters with a valid checksum becomes `[iban]`, also with single spaces. It stays when a number or a word in capital letters follows after a single space |
| Headers and addresses | `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie` and headers with the client address (`X-Forwarded-For`, `X-Real-IP`, `Forwarded`, `CF-Connecting-IP`, `True-Client-IP`) are removed, and so are `REMOTE_ADDR`, the request cookies and the user's `ip_address` |

Where it applies:

- Secrets by key: tags, contexts, user, extra, local variables, exception mechanism, and the request: headers, environment, URL parameters (also after `#`), query string and body. A raw body is searched for keys when it is a form or JSON, also JSON that is cut off or malformed. In such broken JSON any text in front of a colon counts as a key, even inside a value, so more than the secret may be masked.
- Secrets inside text: every string above, keys included (so also a URL in a header such as `Referer`), and the message, transaction name, exception type and value, source context, and file names in stack frames. The issue title and culprit, and so Telegram and the digest, are built from the masked event.
- Card numbers and IBANs: the same places, except file names.
- Encoded card numbers and IBANs: URL encoding (`%20`, `+`) in the URL, query string and form body, `\u` escapes in a raw JSON body. The digits of an escape are not part of a number: in `%2012345678901` the number is `12345678901`.
- Keys of one map that look the same after masking get a number, so no value is lost: `[card]`, `[card] 2`.

Grouping uses the masked text. Events without anything to mask keep their issue. Events grouped by a text that held a secret (the message, exception type or value, or a file name) get a new issue once, and from then on events that differ only in the secret share it. This also applies to harmless values under such a key, for example `token_count=42`.

Not masked: floating-point numbers, release, environment, platform, exception module, module and function names in stack frames, and card numbers in file names. In plain text only `key=value` is recognised, so these stay: `password: abc`, `password = abc`, `Bearer abc`, `--password abc`, JSON inside a text or inside a JSON string, fields of a multipart body, a secret in a URL path, and a key given as the user name (`https://key@host`). Also not covered: text encoded more than once, an encoded `user:password@`, `=` written as an HTML entity, encoded letters in a key, and, outside a correct raw JSON body, `=` written as `\u003D` and `pass` or `auth` right after a written-out `\n`. A password in a URL stays when it contains a space or `"`, or when it starts with up to five digits followed by `/`, `?`, `#` or another parameter (`&key=`), because that looks like a port. Data stored before this change is not masked again.
