# First event

[Polska wersja](first-event.pl.md)

1. Create a project: `docker compose exec app bin/console faultline:project:create my-app`. The command prints the DSN `<scheme>://<public key>@<host>[:port]/<project id>`, built from `DEFAULT_URI`.
2. Put the DSN in the Sentry SDK of your app. An app on the same machine sends to `127.0.0.1` on `APP_PORT` (8000 by default), for example `http://<public key>@127.0.0.1:8000/1`.
3. Keep `messenger:consume async` running: ingest only queues the event, the worker stores it.
4. Trigger an error in the app, log in at `http://127.0.0.1:8000/login` and open the project. The issue appears in its list.
5. When the error is fixed, close the issue: [Resolving issues](resolving-issues.md).
