# Przejście bazy na PostgreSQL 19

[English version](postgresql-19.md)

Repozytorium nadal działa na PostgreSQL 18. Sama zmiana tagu obrazu nie wystarczy: obraz PostgreSQL 19 znajduje w wolumenie dane wersji 18 i odmawia startu. Poniższe kroki kopiują dane do nowego wolumenu i nie ruszają starego, więc da się wrócić.

Zaplanuj przerwę: od kroku 1 do 5 Faultline niczego nie przyjmuje, a zdarzenia wysłane w tym czasie przepadają. Polecenia uruchamiaj z głównego katalogu repozytorium, w jednej powłoce, i przerwij przy pierwszym, które się nie uda. Potrzebujesz wolnego miejsca na kopię i na drugą bazę.

## 1. Zatrzymaj aplikację i zrób kopię

```sh
docker compose -f container/compose.yaml stop web worker
dump=$(mktemp ~/faultline-18-XXXXXX)
docker compose -f container/compose.yaml exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > "$dump" && echo saved
docker compose -f container/compose.yaml exec -T db pg_restore -f /dev/null < "$dump" && echo readable
docker inspect -f '{{range .Mounts}}{{.Name}}{{end}}' "$(docker compose -f container/compose.yaml ps -q db)"
echo "$dump"
```

Muszą się pojawić słowa `saved` i `readable`. Zapisz dwie nazwy z końca: stary wolumen i plik kopii. Kopia zawiera dane o błędach, więc trzymaj ją poza repozytorium i usuń, gdy nie będzie potrzebna.

## 2. Zapisz liczbę wierszy

```sh
docker compose -f container/compose.yaml exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select (select count(*) from project) as projects, (select count(*) from issue) as issues, (select count(*) from event) as events, (select count(*) from messenger_messages) as queued, pg_size_pretty(pg_database_size(current_database())) as size"'
```

## 3. Zmień wersję

W `container/compose.yaml`:

- obraz `postgres:18-alpine` na `postgres:19-alpine`
- wolumen `db_data` na `db_data_19`, w usłudze `db` i w sekcji `volumes`
- `serverVersion=18` na `serverVersion=19` w `DATABASE_URL`

Ustaw też `server_version: '19'` w `config/packages/doctrine.yaml` i `serverVersion=19` w `config/services.yaml`.

Nie uruchamiaj `container/deploy.sh` przed końcem kroku 4: utworzyłby puste tabele w nowej bazie i odtworzenie by się nie udało.

## 4. Odtwórz dane w nowym wolumenie

Nowego wolumenu nie może jeszcze być:

```sh
docker volume ls -q -f name=db_data_19
```

Jeśli ten projekt ma już taki z wcześniejszej próby, użyj w kroku 3 innej nazwy, na przykład `db_data_19b`. Potem:

```sh
docker compose -f container/compose.yaml up -d --wait db
docker compose -f container/compose.yaml exec -T db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --single-transaction --exit-on-error' < "$dump" && echo restored
docker compose -f container/compose.yaml exec -T db sh -c 'vacuumdb -U "$POSTGRES_USER" --analyze-only "$POSTGRES_DB"'
```

Odtworzenie to jedna transakcja: wczyta wszystko albo nic. Jeśli zabraknie pamięci, podnieś na chwilę `mem_limit` usługi `db` i powtórz. Po słowie `restored` powtórz zapytanie z kroku 2. Liczby muszą być takie same, rozmiar może się różnić.

## 5. Uruchom aplikację

```sh
docker compose -f container/compose.yaml up -d --build
docker compose -f container/compose.yaml exec -T web php bin/console doctrine:migrations:up-to-date
```

Zaloguj się, otwórz zgłoszenie i wyślij [zdarzenie testowe](first-event.pl.md). Jeśli w przerwie wypadło codzienne `faultline:purge`, uruchom je ręcznie.

## Powrót

Cofnij zmiany z kroku 3, a potem:

```sh
docker compose -f container/compose.yaml stop
docker compose -f container/compose.yaml up -d --build
```

Wersja 18 wstanie na starym wolumenie z danymi z kroku 1. Zdarzeń przyjętych na wersji 19 tam nie będzie.

Po kilku spokojnych dniach usuń stary wolumen: `docker volume rm` z nazwą z kroku 1. Inny Faultline na tym samym hoście ma własny wolumen, więc nie zgaduj nazwy. Po tym powrotu już nie ma.

## Środowisko lokalne

`compose.yaml` wymaga tych samych zmian; ma jedną usługę aplikacji, `app`, i to ją zatrzymaj w kroku 1. Jeśli lokalne dane nie są ważne, pomiń kopię i uruchom migracje na nowym, pustym wolumenie.
