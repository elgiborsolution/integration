#!/usr/bin/env bash
# F3 pilot: a fresh laravel-starter generates the read-only "Summary BK Salesman" report (kind: report, module-kit
# >= 1.1) from module-kit's tests/Fixtures/specs/summary-bk.yaml and runs the generated tests.
#   ./report-pilot.sh setup                 clone the starter (STARTER_REF, default main) into pilot-report/app,
#                                           composer install, module-kit ^1.1 (KIT_CONSTRAINT), the BK source
#                                           tables/models/factories from module-kit's fixture/ (the "existing app"),
#                                           generate + no-op re-run
#   ./report-pilot.sh sqlite|mysql|pgsql    fresh DB "report_pilot", migrate, sync permissions + menu, generated
#                                           tests (tests/Feature/Modules)
# Packages are the starter's composer.lock (released versions) plus the released module-kit; run.sh covers mains.
# Locally php runs in podman on the harness network (esol-int-mysql/pgsql); with CI=true php runs natively and
# the DBs are service containers on 127.0.0.1 (DB_* env from the workflow).
set -euo pipefail
cd "$(dirname "$0")"
ROOT=pilot-report APP=pilot-report/app STARTER_REF=${STARTER_REF:-main} KIT_CONSTRAINT=${KIT_CONSTRAINT:-^1.1}
SPEC=modules/summary-bk.yaml
mkdir -p logs

if [ -n "${CI:-}" ]; then
  x() { (cd $APP && "$@"); }
  composer_() { x composer "$@"; }
  fresh_db() {
    case $1 in
      mysql) mysql -h127.0.0.1 -uroot -psecret -e "DROP DATABASE IF EXISTS report_pilot; CREATE DATABASE report_pilot;" 2>/dev/null ;;
      pgsql) PGPASSWORD=secret psql -h127.0.0.1 -qU postgres -d postgres -c "DROP DATABASE IF EXISTS report_pilot WITH (FORCE);" -c "CREATE DATABASE report_pilot;" ;;
    esac
  }
else
  x() { podman run --rm -i --network esol-int -v "$HOME/work:/work:z" -w "/work${PWD#$HOME/work}/$APP" \
          -e COMPOSER_HOME=/work/tools/.composer -e NO_COLOR=1 ${XENV:-} esol-int-php:8.4 "$@"; }
  composer_() { XENV="-e COMPOSER_AUTH" x php /work/tools/composer.phar "$@"; }
  fresh_db() {
    case $1 in
      mysql) until podman exec esol-int-mysql mysqladmin -h127.0.0.1 -uroot -psecret ping >/dev/null 2>&1; do sleep 1; done
             podman exec esol-int-mysql mysql -h127.0.0.1 -uroot -psecret -e "DROP DATABASE IF EXISTS report_pilot; CREATE DATABASE report_pilot;" 2>/dev/null ;;
      pgsql) until podman exec esol-int-pgsql pg_isready -h127.0.0.1 -U postgres >/dev/null 2>&1; do sleep 1; done
             podman exec esol-int-pgsql psql -qU postgres -d postgres -c "DROP DATABASE IF EXISTS report_pilot WITH (FORCE);" -c "CREATE DATABASE report_pilot;" ;;
    esac
  }
fi
ms() { echo $(( ($(date +%s%N) - $1) / 1000000 )); }

case "${1:-}" in
  setup)
    [ -n "${CI:-}" ] || export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(cat ~/.config/github-token)\"}}"
    rm -rf $ROOT && git clone -q --depth 1 -b "$STARTER_REF" https://github.com/elgiborsolution/laravel-starter $APP
    composer_ install --no-interaction --no-progress
    # kind: report needs module-kit 1.1; the starter may still lock 1.0 (require-dev ^1.0).
    composer_ require --dev --no-interaction --no-progress "elgibor-solution/laravel-module-kit:$KIT_CONSTRAINT"
    kit=$(jq -r '.["packages-dev"][] | select(.name == "elgibor-solution/laravel-module-kit") | .version' $APP/composer.lock)
    # The source tables (sales, sales_metas, ..., users.sales_id), their models, factories and seeder come from
    # module-kit's fixture/ at the installed version (export-ignored: not in the Composer package). They stand
    # for the app's existing tables: kind: report never migrates them.
    git clone -q --depth 1 -b "$kit" https://github.com/elgiborsolution/laravel-module-kit $ROOT/kit
    cp -R $ROOT/kit/fixture/app/. $APP/app/ && cp -R $ROOT/kit/fixture/database/. $APP/database/
    mkdir -p $APP/modules && cp $ROOT/kit/tests/Fixtures/specs/summary-bk.yaml $APP/$SPEC
    cp $APP/.env.example $APP/.env && x php artisan key:generate --no-ansi
    # Columns are checked against the database the command runs against: generate against a migrated SQLite file.
    : > $APP/database/pilot-gen.sqlite
    gen() { x env DB_CONNECTION=sqlite DB_DATABASE=database/pilot-gen.sqlite php artisan "$@"; }
    gen migrate --force --no-ansi >/dev/null
    gen esol:make-module $SPEC --dry-run --no-ansi >/dev/null
    t=$(date +%s%N); gen esol:make-module $SPEC --no-ansi | tee logs/report-pilot-generate.log
    echo "[report-pilot] module-kit $kit, starter $STARTER_REF ($(git -C $APP rev-parse --short HEAD)): generated in $(ms $t) ms"
    gen esol:make-module $SPEC --no-ansi > logs/report-pilot-generate-2.log
    # Any plan row other than "unchanged" means the re-run is not a no-op.
    if grep -E '^\| [a-z]+ ' logs/report-pilot-generate-2.log | grep -vq '^| unchanged '; then echo "[report-pilot] second run is not a no-op"; exit 1; fi
    git -C $APP add -A && git -C $APP diff --cached --stat | tail -1 | sed 's/^/[report-pilot] generated + fixture: /'
    exit 0 ;;
  sqlite) DBENV="-e DB_CONNECTION=sqlite -e DB_DATABASE=database/report-pilot.sqlite"; : > $APP/database/report-pilot.sqlite
          [ -z "${CI:-}" ] || export DB_CONNECTION=sqlite DB_DATABASE=database/report-pilot.sqlite ;;
  mysql)  DBENV="-e DB_CONNECTION=mysql -e DB_HOST=esol-int-mysql -e DB_PORT=3306 -e DB_USERNAME=root -e DB_PASSWORD=secret -e DB_DATABASE=report_pilot" ;;
  pgsql)  DBENV="-e DB_CONNECTION=pgsql -e DB_HOST=esol-int-pgsql -e DB_PORT=5432 -e DB_USERNAME=postgres -e DB_PASSWORD=secret -e DB_DATABASE=report_pilot" ;;
  *) echo "usage: $0 setup|sqlite|mysql|pgsql [phpunit args]"; exit 2 ;;
esac
DB=$1; shift
[ -z "${CI:-}" ] || [ "$DB" = sqlite ] || export DB_DATABASE=report_pilot
export XENV="$DBENV ${EXTRA_XENV:-}"
fresh_db $DB
# The README "Migrate, permissions, menu" step (a report has no workflow seeder), plus the fixture's demo data.
for cmd in "migrate --force" "authentication:sync-permissions" "authentication:sync-menu" "db:seed --class=SummaryBkSeeder --force"; do
  t=$(date +%s%N); x php artisan $cmd --no-ansi > logs/report-pilot-$DB-step.log 2>&1 || { echo "[report-pilot/$DB] $cmd FAILED"; cat logs/report-pilot-$DB-step.log; exit 1; }
  echo "[report-pilot/$DB] $cmd: OK ($(ms $t) ms)"
done
# The starter's RouteSurfaceTest too: every generated report route must sit behind auth (no allow-list entry).
x php vendor/bin/phpunit --colors=never --log-junit ../../logs/junit-report-pilot-$DB.xml tests/Feature/Modules tests/Feature/RouteSurfaceTest.php "$@" 2>&1 | tee logs/phpunit-report-pilot-$DB.log
exit ${PIPESTATUS[0]}
