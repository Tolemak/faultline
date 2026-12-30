[↑ Indeks](../README.pl.md#dokumentacja) · [English version](monitoring.md)

# Monitoring

Przyjęcie zdarzenia tylko dodaje je do kolejki, a zapisuje je worker. Gdy worker stoi, w aplikacji nie przybywa problemów i wygląda to tak samo jak brak błędów. Te dwa stany można odróżnić w dwóch miejscach. Oba zwracają tylko liczby, czasy i slugi projektów, nigdy dane zdarzeń.

## `faultline:pipeline:status`

```sh
docker compose -f container/compose.yaml exec -T worker php bin/console faultline:pipeline:status --expect=shop:24
```

Uruchamiaj ją w kontenerze `worker`: sygnał życia workera to plik w tym kontenerze, więc w `web` worker zawsze wygląda na zatrzymany.

| Opcja | Znaczenie |
| --- | --- |
| `--format=text\|json` | Format wyniku, domyślnie `text` |
| `--max-wait=10` | Ile minut może czekać najstarsza wiadomość |
| `--expect=<slug>:<godziny>` | Błąd, gdy projekt nie dostał zdarzenia ani check-inu przez dłuższy czas. Można powtarzać. Bez tej opcji cisza jest tylko pokazywana |

| Kod wyjścia | Znaczenie |
| --- | --- |
| 0 | Wszystko w porządku |
| 1 | Coś wymaga uwagi, każdy powód w osobnej linii (w JSON pole `reasons`). Błąd bazy też kończy się kodem różnym od zera, ale zamiast raportu wypisuje błąd |
| 2 | Błędna opcja albo nieznany projekt w `--expect` |

Powody kodu 1: najstarsza wiadomość czeka dłużej niż limit, są nieudane wiadomości, worker nie zgłosił się przez 90 sekund albo milczy projekt z `--expect`.

Pola JSON:

| Pole | Znaczenie |
| --- | --- |
| `ok`, `reasons`, `checkedAt` | Wynik, lista powodów, czas sprawdzenia |
| `queue.waiting` | Wiadomości do obsłużenia teraz, razem z właśnie obsługiwaną |
| `queue.oldestWaitingSeconds` | Od ilu sekund najstarsza z nich czeka na obsługę, `null` gdy żadna nie czeka |
| `queue.delayed` | Ponowienia zaplanowane na później. Nie są spóźnione |
| `failed.count`, `failed.newestSeconds` | Liczba wiadomości w kolejce nieudanych i wiek najnowszej |
| `worker.pinged`, `worker.lastPing` | Czy sygnał życia jest świeży i kiedy przyszedł |
| `telegram` | Czy token i id czatu są ustawione i mają poprawny format. Nic nie jest wysyłane |
| `lastPurge` | Zawsze `null`: czyszczenie nie zapisuje swojego czasu |
| `databaseBytes` | Rozmiar bazy |
| `projects[]` | `slug`, `lastEvent` i `silentSeconds` ostatniego zdarzenia lub check-inu według czasu odebrania, razem ze zdarzeniami ponad dzienny limit, bez incydentów monitorów; `null`, gdy nie ma żadnego |

Komenda czyta kolejki transportu Doctrine: wiadomości z `failed` liczy jako nieudane, a z każdej innej kolejki jako czekające lub zaplanowane na później, więc nazwa kolejki w `MESSENGER_TRANSPORT_DSN` nie ma znaczenia. Przy innym transporcie nie zobaczy czekających wiadomości.

## Digest

`GET /api/digest` ([konfiguracja](../README.pl.md#integracje)) ma dodatkowy obiekt `pipeline`. Pozostałe pola się nie zmieniły, więc dotychczasowi odbiorcy mogą go pominąć:

```json
{"pipeline": {"waiting": 2, "oldest_waiting_seconds": 900, "failed": 0}}
```

`oldest_waiting_seconds` ma wartość `null`, gdy nic nie czeka. Zaplanowane ponowienia nie są liczone. Digest nie podaje sygnału życia workera, bo `web` nie może go odczytać.
