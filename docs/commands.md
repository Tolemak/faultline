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
| `faultline:purge` | Delete old events, empty issues and abandoned monitors; ignored issues stay, so they do not come back as new |
| `faultline:worker:health` | Exit with failure when the Messenger worker has not pinged within 90 seconds |
| `faultline:demo:seed --force` | Wipe the database and load synthetic demo data (only with `FAULTLINE_DEMO=1` and no users other than `demo`) |
