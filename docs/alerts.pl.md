# Alerty Telegram

[English](alerts.md)

Nowy problem albo regresja czeka w bazie, aż Telegram potwierdzi alert. Worker wysyła go zaraz po zdarzeniu i szuka czekających alertów ponownie między wiadomościami (bezczynny worker budzi się co najmniej raz na minutę).

- Najwyżej jedna wiadomość na problem na godzinę. Zmiana w ciągu tej godziny czeka do jej końca.
- Telegram nie pozwala dostarczyć dokładnie raz, więc przed wysłaniem worker rezerwuje alert na 60 sekund: gdy rezerwacja kończy się bez zapisanego wyniku (worker został zabity), alert idzie jeszcze raz z dopiskiem „Possible repeat”, a jeśli i ta próba nie zostawi wyniku, jest porzucany, bo jedna oznaczona powtórka jest lepsza niż zgubiony alert, a porzucenie po niej lepsze niż powtórki bez końca.
- Żądanie bez odpowiedzi po wysłaniu (timeout) zostawia alert w kolejce, bo wygląda tak samo jak awaria. Następna wysyłka ma dopisek „Possible repeat” i powtórek może być więcej niż jedna, dopóki Telegram przyjmuje wiadomości bez odpowiadania.
- Po nieudanej wysyłce wszystkie alerty czekają 1, 2, 4, 8, a potem 15 minut, albo tyle, ile Telegram każe w `retry_after` (429). Nic innego w workerze nie czeka na koniec przerwy.
- Wysyłka jest synchroniczna: w jej trakcie worker nie robi nic innego, najwyżej przez 10 sekund, a przez 20, gdy po niej idzie krótka informacja opisana niżej.
- Gdy Telegram odrzuci wiadomość (400), zamiast niej idzie krótka informacja bez żadnej treści problemów: ile było alertów i link do Faultline, a alerty liczą się jako wysłane. Gdy i ona zostanie odrzucona (na przykład zły identyfikator czatu), alerty czekają jak po każdym innym błędzie.
- Kilka czekających alertów idzie jako jedno podsumowanie, które wymienia do 15 najdłużej czekających, mniej, gdy nie zmieściłyby się w wiadomości Telegrama, a resztę liczy.
- Alert przepada, z ostrzeżeniem w logu, po 3 dniach od otwarcia lub ponownego otwarcia problemu albo gdy czeka 100 nowszych. Alert w trakcie wysyłania albo wstrzymany limitem godzinowym wtedy nie przepada.
- Zdarzenie sprzed kliknięcia „Rozwiąż” nie jest regresją, nawet gdy dotrze później. Zegary klientów bywają niedokładne, więc zdarzenie, które dotrze później i ma datę najwyżej 5 minut sprzed „Rozwiąż”, nadal otwiera problem ponownie.
- Rozwiązanie albo zignorowanie problemu ucisza jego czekający alert.
