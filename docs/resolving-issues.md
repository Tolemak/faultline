# Resolving issues

[Polska wersja](resolving-issues.pl.md)

An open issue can be closed in two ways:

| Button | What reopens the issue as a regression |
| --- | --- |
| Resolve | Any new event |
| Resolve in the next release | An event from a release the project had not seen before you clicked, or an event without a release |

Use the second one when the fix is ready but the old version still runs somewhere. Events from known releases are still stored and counted, but the issue stays closed and no notification is sent. The issue page and the list show "Resolved in the next release".

- A release is known once any event of the project has reported it, also in another issue. Faultline remembers it after `faultline:purge` deletes the events.
- Releases are ordered by when the project first saw them. Version numbers are not compared, so the first event from an older version that never reported before also reopens the issue.
- If the fixed version has already reported an event, it counts as known. Use "Resolve" then.
- The app has to set `release` in the Sentry SDK options. Without it both buttons work the same.
