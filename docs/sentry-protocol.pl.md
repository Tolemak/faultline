[↑ Indeks](../README.pl.md#dokumentacja) · [English version](sentry-protocol.md)

# Zgodność z protokołem Sentry

Aplikacje zostają przy oficjalnych SDK Sentry i zmieniają tylko DSN. Sprawdzone z SDK PHP (`sentry/sentry` 5) w testach i na nagranych envelope'ach z SDK Pythona (Django, 2.18) i JavaScriptu (przeglądarka i Node, 8.40).

| Część protokołu | Obsługa |
| --- | --- |
| `POST /api/<projekt>/envelope/` | Tak. Zapisywane są elementy typu `event`; pozostałe typy (transakcje, sesje, client reports, załączniki, check-iny, logi) są przyjmowane i odrzucane |
| `POST /api/<projekt>/store/` (starszy) | Tak, klucz musi przyjść w `X-Sentry-Auth` albo `?sentry_key=` |
| Uwierzytelnianie | `sentry_key` w `X-Sentry-Auth` lub w query stringu albo `dsn` w nagłówku envelope'a; zły lub brakujący klucz daje 401, nieznany projekt 404 |
| Kompresja | Brak (`identity`, `none` lub brak nagłówka), `gzip` (także `x-gzip`) i `deflate` (zlib lub raw); inny `Content-Encoding` kończy się kodem 415 |
| SDK przeglądarkowe | CORS z dozwolonymi originami per projekt (`--origin`, `*` dopuszcza każdy), preflight `OPTIONS`; inne originy dostają 403 |
| Limity zapytań | Per projekt, przesuwne okno `INGEST_RATE_LIMIT` na minutę (domyślnie 300): każde zapytanie zużywa jeden token, envelope z N zdarzeniami zużywa N; 429 z `Retry-After` i `X-Sentry-Rate-Limits`, więc SDK zwalniają. Envelope z większą liczbą zdarzeń niż cały limit dostaje 400 i trzeba go podzielić. Nieudane uwierzytelnienia są limitowane per IP klienta (`INGEST_FAILURE_RATE_LIMIT`, domyślnie 30 na minutę). Preflight CORS (`OPTIONS`) ma osobne okno na IP klienta (`INGEST_PREFLIGHT_RATE_LIMIT`, domyślnie 120 na minutę) i nie zużywa budżetu projektu |
| Limity rozmiaru | 1 MiB w transmisji i po dekompresji, 100 elementów w envelope'ie, głębokość JSON 64, 30 000 elementów JSON (pola obiektów i pozycje list na każdym poziomie) w zdarzeniu (400). Gdy klucz przychodzi tylko w `dsn` envelope'a, nagłówek envelope'a może mieć 48 KiB i musi się skończyć w pierwszych 64 KiB skompresowanych danych, inaczej 413 |
| Zapisywane dane | Komunikat, łańcuch wyjątków (ostatnie 10) z ramkami stosu (ostatnie 250), kontekstem źródła i zmiennymi lokalnymi, poziom, platforma, środowisko, release, nazwa transakcji, tagi, konteksty, użytkownik bez adresu IP (usuwany też z nagłówków żądania i `REMOTE_ADDR`), request, extra; `fingerprint` nadpisuje grupowanie (`{{ default }}` zachowuje domyślne części). Tagi i nagłówki żądania o nazwie dłuższej niż 200 znaków są pomijane |
| Czas | Znacznik czasu Unix albo data ISO 8601 / RFC 3339 z godziną, np. `2026-09-27T10:00:00.5Z`; bez strefy jest czytana jako UTC. Gdy czasu zdarzenia brakuje, jest nieczytelny, sprzed 2000 roku albo wyprzedza zegar o ponad godzinę, używany jest czas odbioru |
| Okruszki (breadcrumbs) | Ostatnie 50, w kolejności wysłanej przez SDK (od najstarszego): czas, poziom, typ i kategoria (po 64 znaki), komunikat (1024 znaki) i `data` (50 elementów liczonych razem na wszystkich poziomach, 3 poziomy zagnieżdżenia, 1024 znaki na tekst; elementy z kluczem dłuższym niż 200 znaków są pomijane). Okruszek z nieczytelnym czasem zostaje bez czasu |
| Czyszczenie danych | Przed zapisem zdarzenia sekrety, numery kart i IBAN-y są maskowane zgodnie z opisem w sekcji [Co jest maskowane](#co-jest-maskowane). Uzupełnia to czyszczenie w SDK, a nie je zastępuje. Do zapisu surowy payload czeka w kolejce Messengera; po wyczerpaniu ponowień zostaje w kolejce `failed` w PostgreSQL, którą `faultline:purge` czyści po 30 dniach |
| Bez obsługi | Dane wydajności, release health, załączniki i minidumpy, profile, monitory cron, logi, source mapy i symbole debugowania |

## Co jest maskowane

| Dane | Co się dzieje |
| --- | --- |
| Sekrety | Wartość zmienia się w `[filtered]`, gdy jej klucz zawiera `password`, `passwd`, `secret`, `token`, `api_key`, `authorization`, `basic_auth`, `bearer`, `cookie`, `session`, `csrf`, `dsn`, `private` albo osobne słowo `auth` (`x-auth-token`, ale nie `author`). Wielkość liter nie ma znaczenia |
| Numery kart | Od 13 do 19 cyfr z poprawną sumą Luhna zmienia się w `[card]`, także gdy dzielą je pojedyncze spacje lub myślniki. Gdy obok karty stoją inne liczby, wszystkie jej grupy muszą mieć co najmniej trzy cyfry, poza pierwszą i ostatnią: `12 41 1111 1111 1111 11` zmienia się w `12 [card]`, ale lista taka jak `12 41 11 11 11 11 11 11 11` zostaje. Dotyczy to też liczb całkowitych, poza mającymi 13, 16 i 19 cyfr i zaczynającymi się od 1, które są traktowane jak znaczniki czasu |
| IBAN-y | IBAN zapisany wielkimi literami, z poprawną sumą kontrolną, zmienia się w `[iban]`, także z pojedynczymi spacjami. Zostaje, gdy po pojedynczej spacji stoi za nim liczba lub słowo wielkimi literami |
| Nagłówki i adresy | `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie` i nagłówki z adresem klienta (`X-Forwarded-For`, `X-Real-IP`, `Forwarded`, `CF-Connecting-IP`, `True-Client-IP`) są usuwane, podobnie jak `REMOTE_ADDR`, ciasteczka żądania i `ip_address` użytkownika. W adresie URL żądania i adresach okruszków użytkownik i hasło przed hostem zmieniają się w `[filtered]` |

Gdzie to działa:

- Sekrety według klucza: tagi, konteksty, użytkownik, extra, zmienne lokalne, mechanizm wyjątku oraz żądanie: nagłówki, środowisko, parametry adresu URL (także po `#`), query string i treść. W surowej treści klucze są wyszukiwane, gdy jest to formularz lub JSON, także JSON ucięty lub uszkodzony. W takim niepoprawnym JSON-ie każdy tekst przed dwukropkiem jest traktowany jak klucz, nawet wewnątrz wartości, więc maskowanie może objąć więcej niż sam sekret.
- `data` okruszków: sekrety według klucza na każdym poziomie. `url`, `from` i `to` są czytane jak adresy, a `query`, `query_string`, `http.query` i `http.fragment` jak query stringi, także na każdym poziomie, więc maskowane są też sekrety w ich parametrach. Te same zasady działają wewnątrz query stringu żądania wysłanego jako mapa lub lista.
- Numery kart i IBAN-y: wszystko powyżej, razem z kluczami, a także komunikat, nazwa transakcji, typ i wartość wyjątku, kontekst źródła oraz typ, kategoria i komunikat okruszka.
- Zakodowane numery kart i IBAN-y: kodowanie URL (`%20`, `+`) w adresie URL, query stringu i treści formularza, także w adresach i query stringach okruszków, sekwencje `\u` w surowej treści JSON. Cyfry takiej sekwencji nie należą do numeru: w `%2012345678901` numerem jest `12345678901`.
- Klucze jednej mapy, które po maskowaniu wyglądają tak samo, dostają numer, więc żadna wartość nie ginie: `[card]`, `[card] 2`.

Bez maskowania: liczby zmiennoprzecinkowe, release, środowisko, platforma, fingerprint, moduł wyjątku oraz nazwy plików, modułów i funkcji w ramkach stosu. Klucze nie są wyszukiwane wewnątrz innego tekstu, np. w komunikacie zdarzenia lub okruszka, w treści tekstowej lub multipart ani w adresie URL w nagłówku.
