<?php

namespace Tests\Feature;

use ElgiborSolution\AdvancedReports\AdvancedReportsServiceProvider;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Upgrade path: an app that published config/advanced-reports.php before schedules existed must still boot. */
class ReportBuilderOldConfigTest extends TestCase
{
    /** report-builder 3.x flattened `routes.api` into `routes` (design B2/B5). */
    private function isV3(): bool
    {
        $package = require base_path('vendor/elgibor-solution/laravel-report-builder/config/advanced-reports.php');

        return array_key_exists('prefix', $package['routes']);
    }

    public function test_routes_load_with_old_published_config_missing_schedule_permissions(): void
    {
        $old = require base_path('tests/fixtures/advanced-reports.v-old.php');
        $this->assertArrayNotHasKey('schedules.view', $old['permissions']);
        // mergeConfigFrom is shallow: the app's published 'permissions' array replaces the package one wholesale.
        // 3.x: only the old `permissions` (its old `routes` block is covered by the LegacyConfig test below).
        config(['advanced-reports' => array_merge(config('advanced-reports'), $this->isV3() ? ['permissions' => $old['permissions']] : $old)]);

        require base_path('vendor/elgibor-solution/laravel-report-builder/routes/api.php'); // what boot() runs
        Route::getRoutes()->refreshNameLookups();
        $this->assertGreaterThan(0, count(Route::getRoutes()));

        $schedule = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/advanced-reports/schedules' && in_array('POST', $r->methods()));
        $this->assertNotNull($schedule);
        $can = collect($schedule->gatherMiddleware())->first(fn ($m) => str_starts_with($m, 'can:'));
        $this->assertSame('can:Reports.Schedules.Create', $can, 'missing key must fall back to the default permission, not drop the guard');
    }

    public function test_customized_old_routes_config_fails_loudly_on_v3(): void
    {
        if (! $this->isV3()) {
            $this->markTestSkipped('report-builder 2.x reads routes.api');
        }
        $old = require base_path('tests/fixtures/advanced-reports.v-old.php');
        $old['routes']['api']['middleware'] = ['api', 'auth:sanctum']; // customized 2.x key
        config(['advanced-reports' => array_merge(config('advanced-reports'), $old)]);

        $argv = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['artisan', 'route:cache']; // a non-maintenance command must not cache a table without the routes
        try {
            (new AdvancedReportsServiceProvider($this->app))->boot();
            $this->fail('expected LegacyConfigException');
        } catch (\ElgiborSolution\Support\Exceptions\LegacyConfigException $e) {
            $this->assertStringContainsString('advanced-reports.routes.api', $e->getMessage());
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }
}
