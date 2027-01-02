# Move the database to PostgreSQL 19

[Polska wersja](postgresql-19.pl.md)

The repository still runs PostgreSQL 18. Changing only the image tag does not work: the PostgreSQL 19 image finds the data of version 18 in the volume and refuses to start. The steps below copy the data to a new volume and leave the old one untouched, so there is a way back.

Plan a break: from step 1 to step 5 Faultline receives nothing, and events sent in that time are lost. Run the commands from the repository root, in one shell, and stop at the first one that fails. You need free disk space for the dump and a second copy of the database.

## 1. Stop the app and make a copy

```sh
docker compose -f container/compose.yaml stop web worker
dump=$(mktemp ~/faultline-18-XXXXXX)
docker compose -f container/compose.yaml exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > "$dump" && echo saved
docker compose -f container/compose.yaml exec -T db pg_restore -f /dev/null < "$dump" && echo readable
docker inspect -f '{{range .Mounts}}{{.Name}}{{end}}' "$(docker compose -f container/compose.yaml ps -q db)"
echo "$dump"
```

You must see `saved` and `readable`. Write down the two names at the end: the old volume and the dump. The dump holds error data, so keep it outside the repository and delete it when it is no longer needed.

## 2. Write down the row counts

```sh
docker compose -f container/compose.yaml exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select (select count(*) from project) as projects, (select count(*) from issue) as issues, (select count(*) from event) as events, (select count(*) from messenger_messages) as queued, pg_size_pretty(pg_database_size(current_database())) as size"'
```

## 3. Change the version

In `container/compose.yaml`:

- image `postgres:18-alpine` to `postgres:19-alpine`
- volume `db_data` to `db_data_19`, in the `db` service and in the `volumes` section
- `serverVersion=18` to `serverVersion=19` in `DATABASE_URL`

Also set `server_version: '19'` in `config/packages/doctrine.yaml` and `serverVersion=19` in `config/services.yaml`.

Do not run `container/deploy.sh` before step 4 is done: it would create empty tables in the new database and the restore would fail.

## 4. Restore into the new volume

The new volume must not exist yet:

```sh
docker volume ls -q -f name=db_data_19
```

If this project already has one from an earlier attempt, use another name in step 3, such as `db_data_19b`. Then:

```sh
docker compose -f container/compose.yaml up -d --wait db
docker compose -f container/compose.yaml exec -T db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --single-transaction --exit-on-error' < "$dump" && echo restored
docker compose -f container/compose.yaml exec -T db sh -c 'vacuumdb -U "$POSTGRES_USER" --analyze-only "$POSTGRES_DB"'
```

The restore runs in one transaction: it loads everything or nothing. If it runs out of memory, raise `mem_limit` of `db` for a while and repeat it. After `restored` run the query from step 2 again. The counts must be the same; the size may differ.

## 5. Start the app

```sh
docker compose -f container/compose.yaml up -d --build
docker compose -f container/compose.yaml exec -T web php bin/console doctrine:migrations:up-to-date
```

Log in, open an issue and send a [test event](first-event.md). If the daily `faultline:purge` fell into the break, run it by hand.

## Way back

Undo the edits from step 3, then:

```sh
docker compose -f container/compose.yaml stop
docker compose -f container/compose.yaml up -d --build
```

Version 18 starts on the old volume with the data from step 1. Events received on version 19 are not there.

After a few quiet days remove the old volume with `docker volume rm` and the name from step 1. Another Faultline on the same host has its own volume, so do not guess the name. This ends the way back.

## Local development

`compose.yaml` needs the same edits; its only application service is `app`, so stop that one in step 1. If the local data does not matter, skip the copy and run the migrations on the new, empty volume.
