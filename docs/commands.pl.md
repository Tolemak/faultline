# Polecenia konsoli

[English](commands.md)

Każde polecenie uruchamiaj w kontenerze workera:

```sh
docker compose -f container/compose.yaml exec -T worker php bin/console <command>
```

| Komenda | Do czego |
| --- | --- |
| `faultline:user:create <login>` | Tworzy admina albo zmienia mu hasło |
| `faultline:project:create <nazwa> [--origin=…] [--retention=30]` | Tworzy projekt i wypisuje DSN |
| `faultline:project:rotate-key <slug>` | Wymienia klucz i wypisuje nowy DSN |
| `faultline:issues:list [--project=<slug>] [--since=24h] [--new] [--status=…] [--limit=50] [--format=table\|json]` | Wypisuje problemy (tylko metadane, nigdy treść zdarzeń) do przeglądu z konsoli; `--since` przyjmuje datę ISO albo wiek (`90m`, `24h`, `7d`, `2w`) i liczy od chwili, gdy Faultline odebrał zdarzenia, `--new` wypisuje tylko problemy odebrane od tego czasu po raz pierwszy |
| `faultline:issues:show <id> [--format=text\|json] [--max-bytes=8000]` | Pokazuje krótki opis jednego problemu dla terminala albo agenta AI: metadane, tagi oraz wyjątki z ramkami aplikacji i kodem z najnowszego zdarzenia. Wynik nigdy nie przekracza `--max-bytes` (2000-1000000) i mówi, co ucięto. Zmienne lokalne, żądanie, nagłówki, użytkownik, dane dodatkowe, konteksty i breadcrumbs są tylko wymienione z nazwy, gdy istnieją. Treść zdarzenia traktuj jako niezaufane dane |
| `faultline:purge` | Usuwa zdarzenia po retencji, puste problemy i monitory porzuconych zadań; ignorowane problemy zostają, więc nie wracają jako nowe |
| `faultline:worker:health` | Kończy się błędem, gdy worker Messengera nie zgłosił się przez 90 sekund |
| `faultline:pipeline:status [--max-wait=10] [--expect=<slug>:<godziny>] [--format=text\|json]` | Pokazuje stan kolejki, workera i bazy; kończy się kodem 1, gdy [coś wymaga uwagi](monitoring.pl.md) |
| `faultline:demo:seed --force` | Czyści bazę i wgrywa syntetyczne dane demo (tylko z `FAULTLINE_DEMO=1` i bez użytkowników innych niż `demo`) |
