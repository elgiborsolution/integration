#!/usr/bin/env bash
# Integration harness: all Elgibor packages (PR branches) in one Laravel 12 app.
#   ./run.sh mysql|pgsql [phpunit args...]   fresh DB -> raw migrate (findings) -> migrate w/ overrides -> tests
#   ./run.sh refresh                          re-snapshot package branches + composer update
#   ./run.sh down                             remove DB containers + network
# Locally everything runs in podman; with CI=true (GitHub Actions) php runs natively and the DBs are
# service containers on 127.0.0.1 (DB_* env comes from the workflow).
set -uo pipefail
cd "$(dirname "$0")"
NET=esol-int IMG=esol-int-php:8.4
mkdir -p logs

if [ -n "${CI:-}" ]; then
  x() { (cd app && "$@"); }
  composer_() { x composer "$@"; }
  up() { :; }
  fresh_db() {
    if [ "$1" = mysql ]; then mysql -h127.0.0.1 -uroot -psecret -e "DROP DATABASE IF EXISTS app; CREATE DATABASE app;" 2>/dev/null
    else PGPASSWORD=secret psql -h127.0.0.1 -qU postgres -d postgres -c "DROP DATABASE IF EXISTS app WITH (FORCE);" -c "CREATE DATABASE app;"; fi
  }
else
x() { ./x "$@"; }
composer_() { XENV="-e NO_COLOR=1 -e COMPOSER_AUTH" x php /work/tools/composer.phar "$@"; }
up() {
  podman image exists $IMG || podman build -q -t $IMG docker >/dev/null
  podman network exists $NET || podman network create $NET >/dev/null
  podman container exists esol-int-mysql || podman run -d --name esol-int-mysql --network $NET --tmpfs /var/lib/mysql \
    -e MYSQL_ROOT_PASSWORD=secret -e MYSQL_DATABASE=app docker.io/library/mysql:8.4 >/dev/null
  podman container exists esol-int-pgsql || podman run -d --name esol-int-pgsql --network $NET --tmpfs /var/lib/postgresql/data \
    -e POSTGRES_PASSWORD=secret -e POSTGRES_DB=app docker.io/library/postgres:16-alpine >/dev/null
  podman start esol-int-mysql esol-int-pgsql >/dev/null
  until podman exec esol-int-mysql mysqladmin -h127.0.0.1 -uroot -psecret ping >/dev/null 2>&1; do sleep 1; done
  until podman exec esol-int-pgsql pg_isready -U postgres >/dev/null 2>&1; do sleep 1; done
}

fresh_db() {
  if [ "$1" = mysql ]; then
    podman exec esol-int-mysql mysql -uroot -psecret -e "DROP DATABASE IF EXISTS app; CREATE DATABASE app;" 2>/dev/null
  else
    podman exec esol-int-pgsql psql -qU postgres -d postgres -c "DROP DATABASE IF EXISTS app WITH (FORCE);" -c "CREATE DATABASE app;"
  fi
}
fi

case "${1:-}" in
  mysql) DBENV="-e DB_CONNECTION=mysql -e DB_HOST=esol-int-mysql -e DB_PORT=3306 -e DB_USERNAME=root" ;;
  pgsql) DBENV="-e DB_CONNECTION=pgsql -e DB_HOST=esol-int-pgsql -e DB_PORT=5432 -e DB_USERNAME=postgres" ;;
  # path repos keep the old copy when composer.json is unchanged -> drop installed copies first
  # GitHub token for composer (VCS repos, rate limits); passed via env, never printed
  refresh) [ -n "${CI:-}" ] || export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(cat ~/.config/github-token)\"}}"
    ./snapshot.sh && rm -rf app/vendor/elgibor-solution app/vendor/e-solution \
    && { composer_ update 'elgibor-solution/*' 'e-solution/*' --no-interaction \
         || { echo "composer update failed (network?) -> reinstalling path packages from lock"; composer_ install --no-interaction; }; }
    # publish-only packages: copy new migrations like vendor:publish (never overwrite already-published files)
    for p in pkgs/laravel-payment-bni pkgs/laravel-payment-bri pkgs/laravel-chatwoot pkgs/laravel-botpress; do cp -n $p/database/migrations/*.php app/database/migrations/ 2>/dev/null; done
    for p in pkgs/laravel-*; do n=$(jq -r .name $p/composer.json); diff -rq $p/src app/vendor/$n/src >/dev/null || { echo "STALE $n"; exit 1; }; done; exit 0 ;;
  down) podman rm -f esol-int-mysql esol-int-pgsql; podman network rm $NET; exit 0 ;;
  *) echo "usage: $0 mysql|pgsql|refresh|down [phpunit args]"; exit 2 ;;
esac
DB=$1; shift
up
export XENV="-e NO_COLOR=1 -e DB_DATABASE=app -e DB_PASSWORD=secret $DBENV ${EXTRA_XENV:-}"

# 1) Raw package migrations, no harness overrides -> findings log
ov=app/database/migrations
for f in overrides/migrations/*; do rm -f "$ov/$(basename "$f")"; done
fresh_db $DB
x php artisan migrate --force --no-ansi > logs/migrate-raw-$DB.log 2>&1 \
  && echo "[$DB] raw migrate: OK" || echo "[$DB] raw migrate: FAILED -> $(grep -m1 -oE 'SQLSTATE[^(]*' logs/migrate-raw-$DB.log; grep -m1 -oE '[0-9_]+[a-z_]+ .+ .*FAIL' logs/migrate-raw-$DB.log | sed 's/ .*/ /')"

# 2) Tests run on the raw package migrations when they pass; harness overrides only as a fallback (OVERRIDES=1 forces).
if [ "${OVERRIDES:-0}" = 1 ] || grep -qE 'FAIL|SQLSTATE' logs/migrate-raw-$DB.log; then
  echo "[$DB] using harness migration overrides"; cp overrides/migrations/* $ov/
fi
fresh_db $DB
x php artisan migrate --force --no-ansi > logs/migrate-$DB.log 2>&1 || { echo "[$DB] migrate for tests FAILED"; tail -20 logs/migrate-$DB.log; exit 1; }
echo "[$DB] migrate for tests: OK"
[ -f app/storage/oauth-private.key ] || x php artisan passport:keys --force --no-ansi >/dev/null

# 3) Feature suite (RefreshDatabase re-migrates inside the test DB)
x php vendor/bin/phpunit --colors=never --log-junit ../logs/junit-$DB.xml "$@" 2>&1 | tee logs/phpunit-$DB.log
exit ${PIPESTATUS[0]}
