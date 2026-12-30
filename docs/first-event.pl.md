# Pierwsze zdarzenie

[English version](first-event.md)

1. Utwórz projekt: `docker compose exec app bin/console faultline:project:create my-app`. Komenda wypisuje DSN `<schemat>://<klucz publiczny>@<host>[:port]/<id projektu>`, zbudowany z `DEFAULT_URI`.
2. Wpisz DSN w SDK Sentry swojej aplikacji. Aplikacja na tej samej maszynie wysyła na `127.0.0.1` i port `APP_PORT` (domyślnie 8000), na przykład `http://<klucz publiczny>@127.0.0.1:8000/1`.
3. Nie zatrzymuj `messenger:consume async`: ingest tylko kolejkuje zdarzenie, zapisuje je worker.
4. Wywołaj błąd w aplikacji, zaloguj się pod `http://127.0.0.1:8000/login` i otwórz projekt. Problem pojawi się na jego liście.
5. Po naprawieniu błędu zamknij problem: [Rozwiązywanie problemów](resolving-issues.pl.md).
