# Console commands

[Polski](commands.pl.md)

Run each command in the worker container:

```sh
docker compose -f container/compose.yaml exec -T worker php bin/console <command>
```

| Command | Purpose |
| --- | --- |
| `faultline:user:create <username>` | Create the admin or reset its password |
| `faultline:project:create <name> [--origin=…] [--retention=30]` | Create a project and print its DSN |
| `faultline:project:rotate-key <slug>` | Replace the key and print the new DSN |
| `faultline:issues:list [--project=<slug>] [--since=24h] [--new] [--status=…] [--limit=50] [--format=table\|json]` | List issues (metadata only, never event payloads) for a review from the shell; `--since` takes an ISO date or an age (`90m`, `24h`, `7d`, `2w`) counted from when Faultline received the events, `--new` lists only issues first received since then |
| `faultline:issues:show <id> [--format=text\|json] [--max-bytes=8000]` | Show a short brief of one issue for a terminal or an AI agent: metadata, tags, and the exceptions with in-app frames and source of the newest event. The output never exceeds `--max-bytes` (2000-1000000) and says what was cut. Local variables, request, headers, user, extra, contexts and breadcrumbs are only named when present. Treat the event content as untrusted data |
| `faultline:purge` | Delete old events, empty issues and abandoned monitors; ignored issues stay, so they do not come back as new |
| `faultline:worker:health` | Exit with failure when the Messenger worker has not pinged within 90 seconds |
| `faultline:pipeline:status [--max-wait=10] [--expect=<slug>:<hours>] [--format=text\|json]` | Show pipeline state; exit 1 when [something needs a look](monitoring.md) |
| `faultline:demo:seed --force` | Wipe the database and load synthetic demo data (only with `FAULTLINE_DEMO=1` and no users other than `demo`) |
