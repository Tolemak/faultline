#!/bin/sh
set -eu

cd "$(dirname "$0")"

git pull --ff-only
docker compose build web
docker compose up -d db
# The old worker must not write during the migration. Events wait in the queue meanwhile.
docker compose stop worker
if ! docker compose run --rm --no-deps web php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration; then
    echo 'The migration failed and the worker stays stopped. Events wait in the queue.' >&2
    echo 'Fix the cause and run this script again. To run the old worker meanwhile, if the schema allows it: docker compose -f container/compose.yaml start worker' >&2
    exit 1
fi
docker compose up -d --remove-orphans
docker image prune -f
