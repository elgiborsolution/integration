<?php

namespace Tests\Feature;

use ESolution\DataSources\Models\DataSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Design B-1 (report-builder 3.0): a schedule keeps its tenant scope. A schedule for tenant X owned by a
 * Reports.Tenants.ViewAll user (no tenant of their own) exports only tenant X rows while tenant Y rows exist.
 * The rows come from a form-builder custom SQL data source scoped by the server parameter `:tenant_id`.
 */
class ReportScheduleTenantTest extends TestCase
{
    /** Envelope-aware body: `data` when ELGIBOR_RESPONSE_ENVELOPE wrapped it, else the legacy body. */
    private function body($res): array
    {
        $j = (array) $res->json();

        return array_key_exists('errors', $j) && array_key_exists('data', $j) && ($j['status'] ?? null) === $res->status() ? (array) $j['data'] : $j;
    }

    public function test_view_all_owners_schedule_for_tenant_x_exports_only_x_rows(): void
    {
        DB::table('rb_employees')->insert([
            ['name' => 'Xena', 'dept' => 'Ops', 'secret_salary' => 'S', 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Xavier', 'dept' => 'Fin', 'secret_salary' => 'S', 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Yuri', 'dept' => 'Ops', 'secret_salary' => 'S', 'tenant_id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
        Storage::fake(config('advanced-reports.export.disk') ?: config('filesystems.default'));
        config(['advanced-reports.export.queue.connection' => 'sync']);

        $owner = $this->userWith(['Reports.Tenants.ViewAll', 'Reports.Sources.Connect', 'Reports.Sources.View', 'Reports.Reports.Create',
            'Reports.Reports.Export', 'Reports.Schedules.Create', 'Reports.Schedules.View'], ['tenant_id' => null]);

        $ds = DataSource::create(['name' => 'rb-employees-by-tenant', 'table_name' => 'rb_employees', 'use_custom_query' => true,
            'custom_query' => 'select id, name from rb_employees where tenant_id = :tenant_id order by name', 'columns' => ['id', 'name']]);
        $key = $this->body($this->as($owner, 'POST', 'api/advanced-reports/sources/connect', ['data_source_id' => $ds->id])->assertCreated())['source_key'];

        $uuid = $this->as($owner, 'POST', 'api/advanced-reports/reports', [
            'name' => 'Employees', 'code' => 'emp_tenant', 'data_source' => $key,
            'definition' => ['name' => 'Employees', 'data_source' => $key, 'columns' => [['field' => 'name', 'label' => 'Name']]],
        ])->assertCreated()->json('data.uuid');
        // The report belongs to tenant X (e.g. created by a tenant-X user); the schedule copies the report's tenant.
        DB::table('advanced_reports')->where('uuid', $uuid)->update(['tenant_id' => 1]);

        $this->as($owner, 'POST', 'api/advanced-reports/schedules', [
            'report' => $uuid, 'name' => 'Daily', 'cron_expression' => '* * * * *', 'format' => 'csv', 'recipients' => ['boss@harness.test'],
        ])->assertCreated();
        $this->assertSame(1, (int) DB::table('advanced_report_schedules')->value('tenant_id'));

        $this->travel(2)->minutes();
        $this->artisan('advanced-reports:run-schedules')->assertSuccessful(); // queue=sync -> job runs inline

        $schedule = DB::table('advanced_report_schedules')->first();
        $this->assertSame('completed', $schedule->last_status, 'schedule failed, error id '.$schedule->last_error_id);
        $msgs = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $msgs, 'scheduled report not mailed');
        $csv = $msgs[0]->getOriginalMessage()->getAttachments()[0]->getBody();
        $this->assertStringContainsString('Xena', $csv);
        $this->assertStringContainsString('Xavier', $csv);
        $this->assertStringNotContainsString('Yuri', $csv, 'tenant Y row leaked into tenant X schedule');
    }
}
