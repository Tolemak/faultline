# Resolving issues

[Polska wersja](resolving-issues.pl.md)

An open issue can be closed in two ways:

| Button | What reopens the issue as a regression |
| --- | --- |
| Resolve | Any new event, except one [from before you clicked](alerts.md) |
| Resolve in the next release | An event from a release the project had not seen before you clicked, or a new event without a release |

Use the second one when the fix is ready but the old version still runs somewhere. Events from known releases are still stored and counted, but the issue stays closed and no notification is sent. The issue page and the list show "Resolved in the next release".

- A release is known once any event of the project has reported it, also in another issue. Faultline remembers it after `faultline:purge` deletes the events.
- Releases are ordered by when the project first saw them. Version numbers are not compared, so the first event from an older version that never reported before also reopens the issue.
- If the fixed version has already reported an event, it counts as known. Use "Resolve" then.
- The app has to set `release` in the Sentry SDK options. Without it both buttons work the same.
- Faultline remembers at most 5000 releases per project. A new release over this limit is not remembered: its events are stored, but they act like events without a release, and the worker logs a warning. Do not send a different `release` with every event, for example a timestamp.

## Upgrading

A worker from before this feature does not remember releases, so it must not run during the migration:

1. Stop the worker: `docker compose -f container/compose.yaml stop worker`.
2. Migrate: `php bin/console doctrine:migrations:migrate`. The first migration changes the tables, the second one remembers the releases of stored events.
3. Start the new worker.

`container/deploy.sh` does steps 2 and 3, so run step 1 before it. If the first migration cannot lock a table within 10 seconds, it fails without changes and you can run it again. The second one is safe to repeat: it adds only missing releases.
