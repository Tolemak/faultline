[↑ Indeks](../README.pl.md#dokumentacja) · [English version](sentry-protocol.md)

# Zgodność z protokołem Sentry

Aplikacje zostają przy oficjalnych SDK Sentry i zmieniają tylko DSN. Sprawdzone z SDK PHP (`sentry/sentry` 4) w testach i na nagranych envelope'ach z SDK Pythona (Django, 2.18) i JavaScriptu (przeglądarka i Node, 8.40).

| Część protokołu | Obsługa |
| --- | --- |
| `POST /api/<projekt>/envelope/` | Tak. Zapisywane są elementy typu `event`; pozostałe typy (transakcje, sesje, client reports, załączniki, check-iny, logi) są przyjmowane i odrzucane |
| `POST /api/<projekt>/store/` (starszy) | Tak, klucz musi przyjść w `X-Sentry-Auth` albo `?sentry_key=` |
| Uwierzytelnianie | `sentry_key` w `X-Sentry-Auth` lub w query stringu albo `dsn` w nagłówku envelope'a; zły lub brakujący klucz daje 401, nieznany projekt 404 |
| Kompresja | Brak (`identity`, `none` lub brak nagłówka), `gzip` (także `x-gzip`) i `deflate` (zlib lub raw); inny `Content-Encoding` kończy się kodem 415 |
| SDK przeglądarkowe | CORS z dozwolonymi originami per projekt (`--origin`, `*` dopuszcza każdy), preflight `OPTIONS`; inne originy dostają 403 |
| Limity zapytań | Per projekt, przesuwne okno `INGEST_RATE_LIMIT` na minutę (domyślnie 300): każde zapytanie zużywa jeden token, envelope z N zdarzeniami zużywa N; 429 z `Retry-After` i `X-Sentry-Rate-Limits`, więc SDK zwalniają. Envelope z większą liczbą zdarzeń niż cały limit dostaje 400 i trzeba go podzielić. Nieudane uwierzytelnienia są limitowane per IP klienta (`INGEST_FAILURE_RATE_LIMIT`, domyślnie 30 na minutę). Preflight CORS (`OPTIONS`) ma osobne okno na IP klienta (`INGEST_PREFLIGHT_RATE_LIMIT`, domyślnie 120 na minutę) i nie zużywa budżetu projektu |
| Limity rozmiaru | 1 MiB w transmisji i po dekompresji, 100 elementów w envelope'ie, głębokość JSON 64. Gdy klucz przychodzi tylko w `dsn` envelope'a, nagłówek envelope'a może mieć 48 KiB i musi się skończyć w pierwszych 64 KiB skompresowanych danych, inaczej 413 |
| Zapisywane dane | Komunikat, łańcuch wyjątków (ostatnie 10) z ramkami stosu (ostatnie 250), kontekstem źródła i zmiennymi lokalnymi, poziom, platforma, środowisko, release, nazwa transakcji, tagi, konteksty, użytkownik bez adresu IP (usuwany też z nagłówków żądania i `REMOTE_ADDR`), request, extra; `fingerprint` nadpisuje grupowanie (`{{ default }}` zachowuje domyślne części) |
| Czyszczenie danych | Przed zapisem zdarzenia klucze wyglądające na sekrety dostają `[filtered]`, nagłówki auth i cookie są usuwane, a numery kart (Luhn) i IBAN-y w tekstach maskowane. Obejmuje to komunikat, wyjątki, kontekst i zmienne ramek, tagi, konteksty, request, użytkownika i extra, ale nie wartości liczbowe, release, transakcję ani fingerprint, więc uzupełnia czyszczenie w SDK, a nie je zastępuje. Do zapisu surowy payload czeka w kolejce Messengera; po wyczerpaniu ponowień zostaje w kolejce `failed` w PostgreSQL, którą `faultline:purge` czyści po 30 dniach |
| Bez obsługi | Breadcrumbs, dane wydajności, release health, załączniki i minidumpy, profile, monitory cron, logi, source mapy i symbole debugowania |
