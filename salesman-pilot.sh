#!/usr/bin/env bash
# E6 pilot: a fresh laravel-starter generates the "Pendaftaran Salesman" module from modules/salesman.yaml with
# laravel-module-kit (`esol:make-module`) and runs the generated tests, following the starter README steps.
#   ./salesman-pilot.sh setup                 clone the starter (STARTER_REF, default main) into pilot/app, composer
#                                             install, lookup models from module-kit's fixture, generate + no-op re-run
#   ./salesman-pilot.sh sqlite|mysql|pgsql    fresh DB "pilot", migrate, sync permissions + menu, workflow seeder,
#                                             generated tests (tests/Feature/Modules)
# Packages are the starter's composer.lock (released versions); run.sh covers the package main branches.
# Locally php runs in podman on the harness network (DB containers esol-int-mysql/pgsql, database "pilot");
# with CI=true php runs natively and the DBs are service containers on 127.0.0.1 (DB_* env from the workflow).
set -euo pipefail
cd "$(dirname "$0")"
APP=pilot/app STARTER_REF=${STARTER_REF:-main}
mkdir -p logs

if [ -n "${CI:-}" ]; then
  x() { (cd $APP && "$@"); }
  composer_() { x composer "$@"; }
  fresh_db() {
    case $1 in
      mysql) mysql -h127.0.0.1 -uroot -psecret -e "DROP DATABASE IF EXISTS pilot; CREATE DATABASE pilot;" 2>/dev/null ;;
      pgsql) PGPASSWORD=secret psql -h127.0.0.1 -qU postgres -d postgres -c "DROP DATABASE IF EXISTS pilot WITH (FORCE);" -c "CREATE DATABASE pilot;" ;;
    esac
  }
else
  x() { podman run --rm -i --network esol-int -v "$HOME/work:/work:z" -w "/work${PWD#$HOME/work}/$APP" \
          -e COMPOSER_HOME=/work/tools/.composer -e NO_COLOR=1 ${XENV:-} esol-int-php:8.4 "$@"; }
  composer_() { XENV="-e COMPOSER_AUTH" x php /work/tools/composer.phar "$@"; }
  fresh_db() {
    case $1 in
      mysql) until podman exec esol-int-mysql mysqladmin -h127.0.0.1 -uroot -psecret ping >/dev/null 2>&1; do sleep 1; done
             podman exec esol-int-mysql mysql -h127.0.0.1 -uroot -psecret -e "DROP DATABASE IF EXISTS pilot; CREATE DATABASE pilot;" 2>/dev/null ;;
      pgsql) until podman exec esol-int-pgsql pg_isready -h127.0.0.1 -U postgres >/dev/null 2>&1; do sleep 1; done
             podman exec esol-int-pgsql psql -qU postgres -d postgres -c "DROP DATABASE IF EXISTS pilot WITH (FORCE);" -c "CREATE DATABASE pilot;" ;;
    esac
  }
fi
ms() { echo $(( ($(date +%s%N) - $1) / 1000000 )); }

case "${1:-}" in
  setup)
    [ -n "${CI:-}" ] || export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(cat ~/.config/github-token)\"}}"
    rm -rf pilot && git clone -q --depth 1 -b "$STARTER_REF" https://github.com/elgiborsolution/laravel-starter $APP
    composer_ install --no-interaction --no-progress
    # The example's lookup models (App\Models\Company/Branch) come from laravel-module-kit's fixture/ at the
    # installed version (export-ignored: not in the Composer package).
    kit=$(jq -r '.["packages-dev"][] | select(.name == "elgibor-solution/laravel-module-kit") | .version' $APP/composer.lock)
    git clone -q --depth 1 -b "$kit" https://github.com/elgiborsolution/laravel-module-kit pilot/kit
    cp -R pilot/kit/fixture/app/. $APP/app/ && cp -R pilot/kit/fixture/database/. $APP/database/
    cp $APP/.env.example $APP/.env && x php artisan key:generate --no-ansi
    # provision_user is checked against the users table: generate against a migrated SQLite file.
    : > $APP/database/pilot-gen.sqlite
    gen() { x env DB_CONNECTION=sqlite DB_DATABASE=database/pilot-gen.sqlite php artisan "$@"; }
    gen migrate --force --no-ansi >/dev/null
    gen esol:make-module modules/salesman.yaml --dry-run --no-ansi >/dev/null
    t=$(date +%s%N); gen esol:make-module modules/salesman.yaml --no-ansi | tee logs/pilot-generate.log
    echo "[pilot] module-kit $kit, starter $STARTER_REF ($(git -C $APP rev-parse --short HEAD)): generated in $(ms $t) ms"
    gen esol:make-module modules/salesman.yaml --no-ansi > logs/pilot-generate-2.log
    # Any plan row other than "unchanged" (create/overwrite/register/...) means the re-run is not a no-op.
    if grep -E '^\| [a-z]+ ' logs/pilot-generate-2.log | grep -vq '^| unchanged '; then echo "[pilot] second run is not a no-op"; exit 1; fi
    git -C $APP add -A && git -C $APP diff --cached --stat | tail -1 | sed 's/^/[pilot] generated + fixture: /'
    exit 0 ;;
  sqlite) DBENV="-e DB_CONNECTION=sqlite -e DB_DATABASE=database/pilot.sqlite"; : > $APP/database/pilot.sqlite
          [ -z "${CI:-}" ] || export DB_CONNECTION=sqlite DB_DATABASE=database/pilot.sqlite ;;
  mysql)  DBENV="-e DB_CONNECTION=mysql -e DB_HOST=esol-int-mysql -e DB_PORT=3306 -e DB_USERNAME=root -e DB_PASSWORD=secret -e DB_DATABASE=pilot" ;;
  pgsql)  DBENV="-e DB_CONNECTION=pgsql -e DB_HOST=esol-int-pgsql -e DB_PORT=5432 -e DB_USERNAME=postgres -e DB_PASSWORD=secret -e DB_DATABASE=pilot" ;;
  *) echo "usage: $0 setup|sqlite|mysql|pgsql [phpunit args]"; exit 2 ;;
esac
DB=$1; shift
[ -z "${CI:-}" ] || [ "$DB" = sqlite ] || export DB_DATABASE=pilot
export XENV="$DBENV ${EXTRA_XENV:-}"
fresh_db $DB
# The README "Migrate, permissions, menu, workflow" step against the real engine.
for cmd in "migrate --force" "authentication:sync-permissions" "authentication:sync-menu" "db:seed --class=SalesmanWorkflowSeeder --force"; do
  t=$(date +%s%N); x php artisan $cmd --no-ansi > logs/pilot-$DB-step.log 2>&1 || { echo "[pilot/$DB] $cmd FAILED"; cat logs/pilot-$DB-step.log; exit 1; }
  echo "[pilot/$DB] $cmd: OK ($(ms $t) ms)"
done
x php vendor/bin/phpunit --colors=never --log-junit ../../logs/junit-pilot-$DB.xml tests/Feature/Modules "$@" 2>&1 | tee logs/phpunit-pilot-$DB.log
exit ${PIPESTATUS[0]}
