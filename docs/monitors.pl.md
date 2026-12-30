[↑ Indeks](../README.pl.md#dokumentacja) · [English version](monitors.md)

# Monitory cron

Monitor pilnuje zadania cyklicznego na podstawie check-inów z oficjalnego SDK Sentry. Gdy zadanie się nie uruchomi, trwa za długo albo zgłosi błąd, Faultline otwiera problem i wysyła zwykłe powiadomienie.

## Konfiguracja

W Faultline nie trzeba niczego ustawiać. Pierwszy check-in tworzy monitor, a każdy następny może zmienić jego konfigurację. Przykład dla PHP:

```php
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;

\Sentry\withMonitor(
    slug: 'nightly-backup',
    callback: fn () => $backup->run(),
    monitorConfig: new MonitorConfig(
        MonitorSchedule::crontab('0 3 * * *'),
        checkinMargin: 5,
        maxRuntime: 60,
        timezone: 'Europe/Warsaw',
    ),
);
```

Proces `messenger:consume async` musi działać: worker zapisuje check-iny i szuka brakujących. Do listy prowadzi odnośnik **Monitory** na stronie projektu.

## Pola monitora

| Pole | Wartość |
| --- | --- |
| Slug | Od 1 do 100 liter, cyfr, `-` lub `_`; osobny dla każdego projektu i środowiska (`production`, gdy SDK go nie poda) |
| Harmonogram | `crontab` z pięcioma polami lub skrótem takim jak `@daily` albo `interval` w minutach, godzinach, dniach, tygodniach, miesiącach lub latach, najwyżej rok |
| Strefa czasowa | Dotyczy harmonogramów crontab, domyślnie UTC. Interwał liczy rzeczywisty czas od ostatniego check-inu |
| Margines | `checkin_margin`, od 1 do 40 320 minut, domyślnie 1 |
| Maksymalny czas działania | `max_runtime`, od 1 do 40 320 minut, domyślnie 30 |

Projekt mieści najwyżej 500 monitorów, przy czym każde środowisko liczy się osobno. Powyżej limitu check-iny nowych monitorów są odrzucane, o czym mówi ostrzeżenie w logu workera i uwaga na liście, a znane monitory działają jak dotąd. Lista pokazuje 25 monitorów na stronie, najpierw te z awarią.

Check-in bez `monitor_config` zostawia znany harmonogram. Obowiązuje konfiguracja wysłana jako ostatnia, nawet gdy kilka workerów obsłuży check-iny w innej kolejności. Monitor, który nigdy nie dostał harmonogramu, zgłasza tylko błędy i przekroczenia czasu. `failure_issue_threshold` i `recovery_threshold` są pomijane: pierwsza awaria otwiera problem, a pierwsze udane uruchomienie go rozwiązuje.

## Kiedy powstaje problem

| Awaria | Warunek |
| --- | --- |
| Brak check-inu | Nic nie przyszło do oczekiwanej godziny powiększonej o margines |
| Za długo | Uruchomienie nie skończyło się w maksymalnym czasie albo skończyło się po nim |
| Błąd | Zadanie wysłało status `error` |

Monitor ma jeden problem. Kolejne awarie dodają do niego zdarzenia bez nowego powiadomienia. Następny check-in ze statusem `ok` go rozwiązuje, chyba że problem jest ignorowany; spóźniony koniec zbyt długiego uruchomienia tego nie robi. Późniejsza awaria otwiera problem ponownie jako regresję, w ramach zwykłego limitu jednej wiadomości na problem na godzinę.

Worker sprawdza monitory co minutę i czeka jeszcze 30 sekund, więc problem powstaje do około 2 minut po upływie marginesu. Check-in, który przyjdzie po marginesie, ale przed tym sprawdzeniem, też otwiera problem braku check-inu; ze statusem `ok` od razu go rozwiązuje.

Uruchomienie ponad limit czasu nie otwiera problemu, jeśli po upływie tego limitu inne uruchomienie skończyło się dobrze.

## Zmiana czasu

Harmonogramy crontab trzymają się czasu lokalnego tak jak demony cron:

- stała godzina, którą zmiana przeskakuje (`30 2 * * *` wiosną), nie jest tego dnia oczekiwana,
- stała godzina, która się powtarza (`30 2 * * *` jesienią), jest oczekiwana raz, za pierwszym razem,
- harmonogram z `*` w polu minut lub godzin trzyma się rzeczywistego czasu, więc zadanie cogodzinne jest oczekiwane w obu powtórzonych godzinach.

Check-in do 10 sekund przed planowaną godziną liczy się jako to uruchomienie, bo zegary serwerów się różnią.

## Restarty i kilka workerów

- Gdy worker nie działa, check-iny czekają w kolejce. Każde sprawdzenie monitorów idzie przez tę samą kolejkę, więc zawsze trafia za check-iny odebrane przed nim.
- Po przerwie dłuższej niż 2 minuty obserwacja zaczyna się od nowa: check-iny oczekiwane w czasie przerwy nie są zgłaszane, podobnie jak uruchomienia rozpoczęte przed jej końcem. Serwer też mógł wtedy nie działać, więc nie wiadomo, czy przyszły. Ceną jest to, że zadanie naprawdę pominięte w czasie takiej przerwy zostanie zgłoszone dopiero przy następnym planowanym terminie.
- Kilka workerów może działać naraz. Każde sprawdzenie przejmuje jeden z nich, a blokada wiersza monitora pozwala tylko jednemu otworzyć problem.

## Retencja

`faultline:purge` usuwa uruchomienia starsze niż retencja projektu, oprócz niezakończonych, które worker może jeszcze zgłosić jako zbyt długie. Usuwa też monitor, który przez ten czas nie dostał check-inu, jeśli przez cały okres miał stan braku check-inu albo nie ma harmonogramu, gdy nie ma już niezakończonego uruchomienia. Monitory rzadkich zadań, na przykład corocznych, zostają.
