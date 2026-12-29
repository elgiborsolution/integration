# elgiborsolution integration

Nightly integration tests for elgiborsolution Laravel packages: one Laravel 12 app (`app/`) that installs
all packages together and runs a feature suite against MySQL 8.4 and PostgreSQL 16, with
`ELGIBOR_RESPONSE_ENVELOPE` off and on.

- `packages.txt` - package repos and the branch under test (installed from `pkgs/` via a composer path repo);
  support, attachments and documents get version 1.x-dev via the path repo `versions` option.
- Temporary: `laravel-accounting` is tested from its unreleased `next/5.0` branch (5.0 release candidate). Re-pin it to
  `origin/main` once laravel-accounting 5.0.0 is tagged and merged to main.
- `run.sh refresh` - snapshot the branches into `pkgs/`, `composer update`, copy new migrations of publish-only packages.
- `run.sh mysql|pgsql [phpunit args]` - fresh DB, raw package migrate (findings in `logs/migrate-raw-*.log`),
  migrate (with `overrides/migrations` only if the raw migrate fails, or `OVERRIDES=1`), then phpunit.

CI (`.github/workflows/integration.yml`) runs nightly, on demand (workflow_dispatch) and on PRs, cloning each
package's `main` (`master` for loki-logging) from GitHub. Locally the harness runs in podman
(`docker/Containerfile`); `EXTRA_XENV="-e ELGIBOR_RESPONSE_ENVELOPE=true" ./run.sh pgsql` for envelope on.

`salesman-pilot.sh` (E6 pilot, CI job `salesman-pilot`): a fresh laravel-starter (main, its `composer.lock`) generates
`modules/salesman.yaml` with `esol:make-module` (lookup models from laravel-module-kit's `fixture/` at the installed
version), checks that a second run writes nothing, then runs the README migrate / sync-permissions / sync-menu /
workflow-seeder steps and the generated tests (`tests/Feature/Modules`) on SQLite, MySQL 8.4 and PostgreSQL 16, envelope
off and on. Locally: `./salesman-pilot.sh setup`, then `./salesman-pilot.sh sqlite|mysql|pgsql` (database `pilot`
in the harness containers; lock with `flock -o .harness.lock`).

`report-pilot.sh` (F3 pilot, CI job `report-pilot`): the same for a read-only report. A fresh laravel-starter (main, its
`composer.lock`, plus `laravel-module-kit:^1.1` because `kind: report` needs 1.1) gets the BK source tables, models,
factories and seeder from laravel-module-kit's `fixture/` (they stand for the app's existing tables), generates
`summary-bk.yaml` (`tests/Fixtures/specs/` of the installed kit), checks that a second run writes nothing, then runs
migrate / sync-permissions / sync-menu / `SummaryBkSeeder` and the generated tests on SQLite, MySQL 8.4 and
PostgreSQL 16, envelope off and on. Locally: `./report-pilot.sh setup`, then `./report-pilot.sh sqlite|mysql|pgsql`
(database `report_pilot`, app in `pilot-report/`). It runs outside `app/` (the harness `RouteSurfaceTest` allow-list is unchanged) and also runs the starter's own `RouteSurfaceTest`: the generated report routes all sit behind `auth:api`, so they need no allow-list entry.
