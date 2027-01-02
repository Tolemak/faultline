# Move the database to PostgreSQL 19

[Polska wersja](postgresql-19.pl.md)

The repository still runs PostgreSQL 18. Changing only the image tag does not work: the PostgreSQL 19 image finds the data of version 18 in the volume and refuses to start. The steps below copy the data to a new volume and leave the old one untouched, so there is a way back.

Plan a break: from step 1 to step 5 Faultline receives nothing, and events sent in that time are lost. Run the commands from the repository root.

## 1. Stop the app and make a copy

```sh
docker compose -f container/compose.yaml stop web worker
umask 077
docker compose -f container/compose.yaml exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > ~/faultline-18.dump
docker compose -f container/compose.yaml exec -T db pg_restore -l < ~/faultline-18.dump | grep "TABLE DATA"
```

The last command must list the tables. The dump holds error data, so keep it outside the repository and delete it when it is no longer needed.

## 2. Write down the row counts

```sh
docker compose -f container/compose.yaml exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select (select count(*) from project) as projects, (select count(*) from issue) as issues, (select count(*) from event) as events, (select count(*) from messenger_messages) as queued"'
```

## 3. Change the version

In `container/compose.yaml`:

- image `postgres:18-alpine` to `postgres:19-alpine`
- volume `db_data` to `db_data_19`, in the `db` service and in the `volumes` section
- `serverVersion=18` to `serverVersion=19` in `DATABASE_URL`

Also set `server_version: '19'` in `config/packages/doctrine.yaml` and `serverVersion=19` in `config/services.yaml`.

Do not run `container/deploy.sh` before step 4 is done: it would create empty tables in the new database and the restore would fail.

## 4. Restore into the new volume

```sh
docker compose -f container/compose.yaml up -d --wait db
docker compose -f container/compose.yaml exec -T db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --single-transaction --exit-on-error' < ~/faultline-18.dump
docker compose -f container/compose.yaml exec -T db sh -c 'vacuumdb -U "$POSTGRES_USER" --analyze-only "$POSTGRES_DB"'
```

The restore runs in one transaction: it loads everything or nothing. Run the query from step 2 again. The numbers must be the same.

## 5. Start the app

```sh
docker compose -f container/compose.yaml up -d --build
docker compose -f container/compose.yaml exec -T web php bin/console doctrine:migrations:up-to-date
```

Log in, open an issue and send a [test event](first-event.md).

## Way back

Undo the edits from step 3, then:

```sh
docker compose -f container/compose.yaml stop
docker compose -f container/compose.yaml up -d --build
```

Version 18 starts on the old volume with the data from step 1. Events received on version 19 are not there.

After a few quiet days remove the old volume: `docker volume rm faultline_db_data` (the prefix is the Compose project name). This ends the way back.

## Local development

`compose.yaml` needs the same edits. If the local data does not matter, skip the copy and run the migrations on the new, empty volume.
