# Rozwiązywanie problemów

[English version](resolving-issues.md)

Otwarty problem można zamknąć na dwa sposoby:

| Przycisk | Co otwiera problem ponownie jako regresję |
| --- | --- |
| Rozwiąż | Każde nowe zdarzenie, poza tym [sprzed kliknięcia](alerts.pl.md) |
| Rozwiąż w następnym wydaniu | Zdarzenie z wydania, którego projekt nie widział przed kliknięciem, albo nowe zdarzenie bez wydania |

Drugi sposób jest na sytuację, gdy poprawka jest gotowa, ale stara wersja jeszcze gdzieś działa. Zdarzenia ze znanych wydań nadal są zapisywane i liczone, ale problem zostaje zamknięty i nie ma powiadomienia. Strona problemu i lista pokazują „Rozwiązane w następnym wydaniu”.

- Wydanie jest znane, gdy zgłosiło je dowolne zdarzenie projektu, także w innym problemie. Faultline pamięta je również po usunięciu zdarzeń przez `faultline:purge`.
- O kolejności wydań decyduje to, kiedy projekt zobaczył je pierwszy raz. Numery wersji nie są porównywane, więc pierwsze zdarzenie ze starszej wersji, która nic wcześniej nie zgłosiła, też otwiera problem.
- Jeśli poprawiona wersja zgłosiła już jakieś zdarzenie, liczy się jako znana. Użyj wtedy „Rozwiąż”.
- Aplikacja musi ustawiać `release` w opcjach SDK Sentry. Bez tego oba przyciski działają tak samo.
- Faultline pamięta najwyżej 5000 wydań na projekt. Nowe wydanie ponad ten limit nie jest zapamiętywane: jego zdarzenia są zapisywane, ale działają jak zdarzenia bez wydania, a worker zapisuje ostrzeżenie w logu. Nie wysyłaj z każdym zdarzeniem innego `release`, na przykład znacznika czasu.

## Aktualizacja

Worker w wersji sprzed tej funkcji nie zapamiętuje wydań, dlatego nie może działać podczas migracji:

1. Zatrzymaj workera: `docker compose -f container/compose.yaml stop worker`.
2. Wykonaj migracje: `php bin/console doctrine:migrations:migrate`. Pierwsza zmienia tabele, druga zapamiętuje wydania z zapisanych zdarzeń.
3. Uruchom nowego workera.

`container/deploy.sh` wykonuje kroki 2 i 3, więc krok 1 zrób przed nim. Jeśli pierwsza migracja nie zdoła zablokować tabeli w 10 sekund, kończy się błędem bez żadnych zmian i można ją uruchomić ponownie. Drugą można bezpiecznie powtarzać: dodaje tylko brakujące wydania.
