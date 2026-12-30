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

## Grupowanie buildów frontendu

Błąd pozostaje jednym zgłoszeniem po nowym buildzie frontendu. Zmienia się tylko grupowanie; zapisane zdarzenie zachowuje oryginalne nazwy.

- Host i query string w adresie skryptu się nie liczą.
- Hash builda na końcu nazwy `.js`, `.mjs` lub `.cjs` się nie liczy: 7 lub 8 wymieszanych znaków (`index-BkD2x9Qe.js`) albo od 4 do 64 znaków szesnastkowych, w tym cyfry i litery (`chunk.8f3e.min.js`), zapisanych samymi małymi albo samymi wielkimi literami (`app-AB12CD34.js`). Nazwy takie jak `app-settings.js` i `jquery-3.7.1.js` pozostają różne. Hash, który wygląda jak słowo lub zwykła liczba, nie jest rozpoznawany.
- W plikach z takim hashem nie liczą się nazwy funkcji mające jeden lub dwa znaki, ale liczy się nazwa pliku bez hasha. Gdy funkcja, w której wystąpił błąd, nie ma czytelnej nazwy, używany jest też znormalizowany komunikat błędu.
- `fingerprint` wysłany przez klienta się nie zmienia; te zasady dotyczą w nim tylko `{{ default }}`.

Zgłoszenia sprzed tej zmiany:

- Stare zgłoszenie znajduje tylko zdarzenie, które trafiłoby do niego według starej zasady: z tymi samymi adresami skryptów, razem z hostem, query stringiem i hashem builda, oraz tymi samymi nazwami funkcji. Zdarzenie z innego adresu lub nowszego builda go nie znajduje i może otworzyć nowe zgłoszenie, z alertem.
- Zdarzenie, które znajdzie stare zgłoszenie, zawsze jest do niego dodawane. Jeśli zgłoszenie było rozwiązane, otwiera się ponownie jako regresja, z alertem; w innym przypadku alertu nie ma.
- Przy tym zdarzeniu stare zgłoszenie przechodzi do nowego grupowania, chyba że jest tam już inne. Stare zgłoszenia, które teraz do siebie pasują, nie są łączone: przechodzi to, które pierwsze dostanie zdarzenie, i ono przyjmuje też zdarzenia z nowych buildów; pozostałe dostają tylko zdarzenia pasujące do ich starego grupowania.

## Co jest maskowane

| Dane | Co się dzieje |
| --- | --- |
| Sekrety | Wartość zmienia się w `[filtered]`, gdy jej klucz zawiera `password`, `passwd`, `secret`, `token`, `api_key`, `authorization`, `basic_auth`, `bearer`, `cookie`, `session`, `csrf`, `dsn`, `private` albo osobne słowo `auth` (`x-auth-token`, ale nie `author`). Wielkość liter nie ma znaczenia |
| Numery kart | Od 13 do 19 cyfr z poprawną sumą Luhna zmienia się w `[card]`, także gdy dzielą je pojedyncze spacje lub myślniki. Gdy obok karty stoją inne liczby, wszystkie jej grupy muszą mieć co najmniej trzy cyfry, poza pierwszą i ostatnią: `12 41 1111 1111 1111 11` zmienia się w `12 [card]`, ale lista taka jak `12 41 11 11 11 11 11 11 11` zostaje. Dotyczy to też liczb całkowitych, poza mającymi 13, 16 i 19 cyfr i zaczynającymi się od 1, które są traktowane jak znaczniki czasu |
| IBAN-y | IBAN zapisany wielkimi literami, z poprawną sumą kontrolną, zmienia się w `[iban]`, także z pojedynczymi spacjami. Zostaje, gdy po pojedynczej spacji stoi za nim liczba lub słowo wielkimi literami |
| Nagłówki i adresy | `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie` i nagłówki z adresem klienta (`X-Forwarded-For`, `X-Real-IP`, `Forwarded`, `CF-Connecting-IP`, `True-Client-IP`) są usuwane, podobnie jak `REMOTE_ADDR`, ciasteczka żądania i `ip_address` użytkownika |

Gdzie to działa:

- Sekrety według klucza: tagi, konteksty, użytkownik, extra, zmienne lokalne, mechanizm wyjątku oraz żądanie: nagłówki, środowisko, parametry adresu URL (także po `#`), query string i treść. W surowej treści klucze są wyszukiwane, gdy jest to formularz lub JSON, także JSON ucięty lub uszkodzony. W takim niepoprawnym JSON-ie każdy tekst przed dwukropkiem jest traktowany jak klucz, nawet wewnątrz wartości, więc maskowanie może objąć więcej niż sam sekret.
- Numery kart i IBAN-y: wszystko powyżej, razem z kluczami, a także komunikat, nazwa transakcji, typ i wartość wyjątku oraz kontekst źródła.
- Zakodowane numery kart i IBAN-y: kodowanie URL (`%20`, `+`) w adresie URL, query stringu i treści formularza, sekwencje `\u` w surowej treści JSON. Cyfry takiej sekwencji nie należą do numeru: w `%2012345678901` numerem jest `12345678901`.
- Klucze jednej mapy, które po maskowaniu wyglądają tak samo, dostają numer, więc żadna wartość nie ginie: `[card]`, `[card] 2`.

Bez maskowania: liczby zmiennoprzecinkowe, release, środowisko, platforma, fingerprint, moduł wyjątku oraz nazwy plików, modułów i funkcji w ramkach stosu. Klucze nie są wyszukiwane wewnątrz innego tekstu, np. w komunikacie, w treści tekstowej lub multipart ani w adresie URL w nagłówku.
