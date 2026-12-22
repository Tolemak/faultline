# Faultline

[![CI](https://github.com/Tolemak/faultline/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Tolemak/faultline/actions/workflows/ci.yml)

[English version](README.md)

Własny tracker błędów dla moich aplikacji. Rozumie protokół Sentry, więc aplikacje zostają przy oficjalnych SDK Sentry i zmieniają tylko DSN. Symfony 8, PostgreSQL, Messenger.

Demo na żywo (tylko do odczytu, logowanie jednym kliknięciem): [faultline-demo.tolemak.pl](https://faultline-demo.tolemak.pl/demo). Działa na tym samym małym VPS co produkcja, w limitach pamięci z sekcji [Instancja demo](#instancja-demo).

## Dokumentacja

| Plik | Co |
| --- | --- |
| [docs/sentry-protocol.pl.md](docs/sentry-protocol.pl.md) | Które części protokołu Sentry działają: endpointy, uwierzytelnianie, kompresja, CORS, limity, zapisywane dane, czyszczenie |
| [docs/status-bar.pl.md](docs/status-bar.pl.md) | Wspólny pasek statusu `<tolemak-bar>`: elementy bez frameworka, kolory, CSP, zdarzenia motywu i języka |
| [docs/plan.md](docs/plan.md) | Pierwotny plan (po angielsku): stack, zakres protokołu, domena, grupowanie, bezpieczeństwo, etapy |

## Rozwój

Konfiguracja pochodzi ze zmiennych środowiskowych. Lokalnie skopiuj szablon i ustaw `APP_ENV=dev`, losowy `APP_SECRET` oraz `DEFAULT_URI=http://127.0.0.1:8000`. `compose.yaml` ustawia `DATABASE_URL` dla kontenera `app`, więc wartość z `.env.local` nie działa w tym kontenerze:

```sh
cp .env.example .env.local
docker compose up -d
docker compose exec app composer install
docker compose exec app bin/console doctrine:migrations:migrate -n
docker compose exec app bin/console faultline:user:create admin
docker compose exec app bin/console messenger:consume async -vv
```

Aplikacja działa pod `http://127.0.0.1:8000`. Port zmienisz, ustawiając `APP_PORT` w powłoce albo w `.env` obok `compose.yaml`: Docker Compose nie czyta `.env.local`. Ten sam port wpisz wtedy w `DEFAULT_URI`.

## Pierwsze zdarzenie

1. Utwórz projekt: `docker compose exec app bin/console faultline:project:create my-app`. Komenda wypisuje DSN `<schemat>://<klucz publiczny>@<host>[:port]/<id projektu>`, zbudowany z `DEFAULT_URI`.
2. Wpisz DSN w SDK Sentry swojej aplikacji. Aplikacja na tej samej maszynie wysyła na `127.0.0.1` i port `APP_PORT` (domyślnie 8000), na przykład `http://<klucz publiczny>@127.0.0.1:8000/1`.
3. Nie zatrzymuj `messenger:consume async`: ingest tylko kolejkuje zdarzenie, zapisuje je worker.
4. Wywołaj błąd w aplikacji, zaloguj się pod `http://127.0.0.1:8000/login` i otwórz projekt. Problem pojawi się na jego liście.

## Produkcja

Na serwerze skopiuj jednorazowo `.env.example` do `container/.env`. Ustaw losowy `APP_SECRET`, publiczny adres HTTPS w `DEFAULT_URI`, `FAULTLINE_PORT`, `POSTGRES_DB`, `POSTGRES_USER` i `POSTGRES_PASSWORD`. Compose tworzy `DATABASE_URL` z ustawień bazy. Użyj danych logowania bez znaków wymagających kodowania w URL. Oba kontenery aplikacji pobierają zmienne z tego pliku przy uruchomieniu. `.dockerignore` wyklucza go z obrazu.

Przed `127.0.0.1:$FAULTLINE_PORT` postaw reverse proxy z TLS. W `TRUSTED_PROXIES` wpisz adres IP proxy widziany przez Apache (często adres bramy mostka Dockera) albo listę adresów IP lub zakresów CIDR proxy rozdzielonych przecinkami. Pusta wartość oznacza brak zaufanych proxy. Skonfiguruj proxy tak, by nadpisywało `X-Forwarded-For` i `X-Forwarded-Proto` adresem IP klienta i schematem połączenia oraz zachowywało publiczny nagłówek `Host`. W przeciwnym razie klienci mogą podszywać się pod inny adres IP lub współdzielić jeden limit zapytań.

W katalogu głównym repozytorium uruchom `container/deploy.sh`: pobiera zmiany, buduje `web`, wykonuje migracje w jednorazowym kontenerze, uruchamia usługi i usuwa nieużywane obrazy.

- `web` przekierowuje lokalny port hosta na port 80 Apache. Kontrola stanu wysyła `GET /health`.
- `worker` korzysta z tego samego obrazu i działa jako `www-data`. Uruchamia `messenger:consume async` z limitem czasu 3600 sekund i domyślnym limitem pamięci 48 MiB. Po zakończeniu procesu Docker uruchamia go ponownie. Co 30 sekund `php bin/console faultline:worker:health` sprawdza, czy worker zgłosił się w ciągu ostatnich 90 sekund. Sam status `unhealthy` nie powoduje restartu kontenera.
- `db` uruchamia PostgreSQL 18 z wolumenem `db_data` i kontrolą stanu przez `pg_isready`. Limity zasobów znajdziesz w `container/compose.yaml`.

Po przejściu testów na `main` CI publikuje `ghcr.io/tolemak/faultline:<sha commita>` i `:latest` z podpisanym poświadczeniem pochodzenia obrazu. Ten osobny obraz powstaje z `container/Dockerfile.runtime` i uruchamia Apache bez uprawnień roota na porcie 8080. CI nigdy nie łączy się z serwerem.

Codzienny cron na hoście:

```sh
docker compose -f container/compose.yaml exec -T worker php bin/console faultline:purge
```

## Komendy

| Komenda | Do czego |
| --- | --- |
| `faultline:user:create <login>` | Tworzy admina albo zmienia mu hasło |
| `faultline:project:create <nazwa> [--origin=…] [--retention=30]` | Tworzy projekt i wypisuje DSN |
| `faultline:project:rotate-key <slug>` | Wymienia klucz i wypisuje nowy DSN |
| `faultline:issues:list [--project=<slug>] [--since=24h] [--new] [--status=…] [--limit=50] [--format=table\|json]` | Wypisuje problemy (tylko metadane, nigdy treść zdarzeń) do przeglądu z konsoli; `--since` przyjmuje datę ISO albo wiek (`90m`, `24h`, `7d`, `2w`), `--new` stosuje go do pierwszego wystąpienia |
| `faultline:purge` | Usuwa zdarzenia po retencji i puste problemy |
| `faultline:worker:health` | Kończy się błędem, gdy worker Messengera nie zgłosił się przez 90 sekund |
| `faultline:demo:seed --force` | Czyści bazę i wgrywa syntetyczne dane demo (tylko z `FAULTLINE_DEMO=1` i bez użytkowników innych niż `demo`) |

## Integracje

- Telegram: ustaw `TELEGRAM_BOT_TOKEN` i `TELEGRAM_CHAT_ID`, żeby dostawać nowe problemy i regresje, najwyżej jedną wiadomość na problem na godzinę.
- Digest: ustaw `DIGEST_TOKEN` (min. 32 znaki) i wołaj `GET /api/digest` z nagłówkiem `Authorization: Bearer <token>`. Pusty lub krótszy token wyłącza endpoint (404); limit wynosi 10 żądań na minutę na IP (429).

## Instancja demo

Ustaw `FAULTLINE_DEMO=1` na osobnej instancji z własną bazą. Wtedy `/login` daje wejście do demo jednym kliknięciem, każdy zapis jest odrzucany, `/api/*` zwraca 404, a `faultline:demo:seed --force` (uruchamiany co noc) wgrywa trzy syntetyczne projekty z 14 dniami zdarzeń. Na jednym serwerze klon demo dostaje własny `container/.env` z `COMPOSE_PROJECT_NAME=faultline-demo`, `FAULTLINE_IMAGE=faultline-demo` i wolnym `FAULTLINE_PORT`. Małe demo mieści się w `FAULTLINE_WEB_MEM=128m`, `FAULTLINE_PHP_MEMORY=64M`, `FAULTLINE_WORKER_MEM=64m`, `FAULTLINE_WORKER_PHP_MEMORY=48M` i `FAULTLINE_WORKER_MEMORY_LIMIT=32M` (domyślnie: 160m, 96M, 80m, 64M, 48M). Nigdy nie podpinaj prawdziwych aplikacji pod instancję demo.

## Testy

```sh
vendor/bin/php-cs-fixer check
vendor/bin/phpstan analyse
vendor/bin/phpunit --coverage-clover var/coverage/clover.xml
php bin/check-coverage.php var/coverage/clover.xml 80
```

Testy czytają `.env.test` i potrzebują PostgreSQL przez `DATABASE_URL` (zmienna środowiskowa albo nieśledzony `.env.test.local`) oraz bazy testowej: `bin/console doctrine:database:create --env=test && bin/console doctrine:migrations:migrate -n --env=test`.

## Licencja

MIT
