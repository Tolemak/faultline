# Rozwiązywanie problemów

[English version](resolving-issues.md)

Otwarty problem można zamknąć na dwa sposoby:

| Przycisk | Co otwiera problem ponownie jako regresję |
| --- | --- |
| Rozwiąż | Każde nowe zdarzenie |
| Rozwiąż w następnym wydaniu | Zdarzenie z wydania, którego projekt nie widział przed kliknięciem, albo zdarzenie bez wydania |

Drugi sposób jest na sytuację, gdy poprawka jest gotowa, ale stara wersja jeszcze gdzieś działa. Zdarzenia ze znanych wydań nadal są zapisywane i liczone, ale problem zostaje zamknięty i nie ma powiadomienia. Strona problemu i lista pokazują „Rozwiązane w następnym wydaniu”.

- Wydanie jest znane, gdy zgłosiło je dowolne zdarzenie projektu, także w innym problemie. Faultline pamięta je również po usunięciu zdarzeń przez `faultline:purge`.
- O kolejności wydań decyduje to, kiedy projekt zobaczył je pierwszy raz. Numery wersji nie są porównywane, więc pierwsze zdarzenie ze starszej wersji, która nic wcześniej nie zgłosiła, też otwiera problem.
- Jeśli poprawiona wersja zgłosiła już jakieś zdarzenie, liczy się jako znana. Użyj wtedy „Rozwiąż”.
- Aplikacja musi ustawiać `release` w opcjach SDK Sentry. Bez tego oba przyciski działają tak samo.
