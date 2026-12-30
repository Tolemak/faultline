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
| Zapisywane dane | Komunikat, łańcuch wyjątków (ostatnie 10) z ramkami stosu (ostatnie 250), kontekstem źródła i zmiennymi lokalnymi, poziom, platforma, środowisko, release, nazwa transakcji, tagi, konteksty, użytkownik bez adresu IP (usuwany też z nagłówków żądania i `REMOTE_ADDR`), request, extra; `fingerprint` nadpisuje grupowanie (`{{ default }}` zachowuje domyślne części) |
| Czyszczenie danych | Przed zapisem zdarzenia sekrety, numery kart i IBAN-y są maskowane zgodnie z opisem w sekcji [Co jest maskowane](#co-jest-maskowane). Uzupełnia to czyszczenie w SDK, a nie je zastępuje. Do zapisu surowy payload czeka w kolejce Messengera; po wyczerpaniu ponowień zostaje w kolejce `failed` w PostgreSQL, którą `faultline:purge` czyści po 30 dniach |
| Bez obsługi | Breadcrumbs, dane wydajności, release health, załączniki i minidumpy, profile, monitory cron, logi, source mapy i symbole debugowania |

## Co jest maskowane

| Dane | Co się dzieje |
| --- | --- |
| Sekrety | Wartość zmienia się w `[filtered]`, gdy jej klucz zawiera `password`, `passwd`, `passphrase`, `pwd`, `credential`, `secret`, `token` (ale nie `tokenizer` ani liczniki takie jak `max_tokens`), `jwt`, `api_key`, `access_key`, `authorization`, `basic_auth`, `bearer`, `cookie`, `session`, `csrf`, `dsn`, `private`, `database_url` albo osobne słowo `auth` lub `pass` (`x-auth-token`, `db_pass` i `dbPass`, ale nie `author`, `passed` ani `bypass`). Działa zapis snake, kebab i camel case |
| Sekrety w tekście | W zapisie `klucz=wartość` wartość takiego klucza zmienia się w `[filtered]`, także po `&`, `&amp;` lub `;` i w adresie URL zakodowanym jeden raz (`%3Ftoken%3D…`, do `%26`). Wartość kończy się na spacji, `&`, `#`, cudzysłowie, apostrofie, `<` lub `>`, więc w `password=abc;dbname=x` maskowana jest też reszta; wartość w cudzysłowie jest maskowana do zamykającego cudzysłowu albo do końca wiersza. W `schemat://użytkownik:hasło@host` maskowane jest tylko hasło. Host, ścieżka i pozostałe parametry zostają |
| Numery kart | Od 13 do 19 cyfr z poprawną sumą Luhna zmienia się w `[card]`, także gdy dzielą je pojedyncze spacje lub myślniki. Gdy obok karty stoją inne liczby, wszystkie jej grupy muszą mieć co najmniej trzy cyfry, poza pierwszą i ostatnią: `12 41 1111 1111 1111 11` zmienia się w `12 [card]`, ale lista taka jak `12 41 11 11 11 11 11 11 11` zostaje. Dotyczy to też liczb całkowitych, poza mającymi 13, 16 i 19 cyfr i zaczynającymi się od 1, które są traktowane jak znaczniki czasu |
| IBAN-y | IBAN zapisany wielkimi literami, z poprawną sumą kontrolną, zmienia się w `[iban]`, także z pojedynczymi spacjami. Zostaje, gdy po pojedynczej spacji stoi za nim liczba lub słowo wielkimi literami |
| Nagłówki i adresy | `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie` i nagłówki z adresem klienta (`X-Forwarded-For`, `X-Real-IP`, `Forwarded`, `CF-Connecting-IP`, `True-Client-IP`) są usuwane, podobnie jak `REMOTE_ADDR`, ciasteczka żądania i `ip_address` użytkownika |

Gdzie to działa:

- Sekrety według klucza: tagi, konteksty, użytkownik, extra, zmienne lokalne, mechanizm wyjątku oraz żądanie: nagłówki, środowisko, parametry adresu URL (także po `#`), query string i treść. W surowej treści klucze są wyszukiwane, gdy jest to formularz lub JSON, także JSON ucięty lub uszkodzony. W takim niepoprawnym JSON-ie każdy tekst przed dwukropkiem jest traktowany jak klucz, nawet wewnątrz wartości, więc maskowanie może objąć więcej niż sam sekret.
- Sekrety w tekście: każdy tekst z powyższych miejsc, razem z kluczami (czyli także adres URL w nagłówku, np. `Referer`), a także komunikat, nazwa transakcji, typ i wartość wyjątku, kontekst źródła i nazwy plików w ramkach stosu. Tytuł i miejsce błędu, a więc też Telegram i digest, powstają z zamaskowanego zdarzenia.
- Numery kart i IBAN-y: te same miejsca poza nazwami plików.
- Zakodowane numery kart i IBAN-y: kodowanie URL (`%20`, `+`) w adresie URL, query stringu i treści formularza, sekwencje `\u` w surowej treści JSON. Cyfry takiej sekwencji nie należą do numeru: w `%2012345678901` numerem jest `12345678901`.
- Klucze jednej mapy, które po maskowaniu wyglądają tak samo, dostają numer, więc żadna wartość nie ginie: `[card]`, `[card] 2`.

Grupowanie korzysta z zamaskowanego tekstu. Zdarzenia, w których nie ma czego maskować, zostają w swoim zgłoszeniu. Zdarzenia grupowane po tekście z sekretem (komunikat, typ lub wartość wyjątku albo nazwa pliku) raz dostaną nowe zgłoszenie, a potem te, które różnią się tylko sekretem, trafią do wspólnego. Dotyczy to też niegroźnych wartości pod takim kluczem, np. `token_count=42`.

Bez maskowania: liczby zmiennoprzecinkowe, release, środowisko, platforma, moduł wyjątku, nazwy modułów i funkcji w ramkach stosu oraz numery kart w nazwach plików. W zwykłym tekście rozpoznawany jest tylko zapis `klucz=wartość`, więc zostają: `password: abc`, `password = abc`, `Bearer abc`, `--password abc`, JSON wewnątrz tekstu lub tekstu w JSON-ie, pola treści multipart, sekret w ścieżce adresu URL i klucz podany jako nazwa użytkownika (`https://klucz@host`). Nieobsługiwane są też: tekst zakodowany więcej niż raz, zakodowane `użytkownik:hasło@`, znak `=` zapisany jako `\u003D` lub encja HTML, zakodowane litery w kluczu oraz `pass` lub `auth` tuż po `\n` zapisanym jako dwa znaki. Hasło w adresie URL zostaje, gdy zawiera spację lub `"` albo zaczyna się od najwyżej pięciu cyfr, po których stoi `/`, `?` lub `#`, bo wygląda to jak port. Dane zapisane przed tą zmianą nie są maskowane ponownie.
