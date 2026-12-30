<?php

namespace Tests\Feature;

use ESolution\LaravelAccounting\Services\AccountRoleService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** laravel-accounting 5: the one-command install leaves a ledger the doctor accepts, on every engine of the harness. */
class AccountingDoctorTest extends TestCase
{
    public function test_accounting_install_is_idempotent_and_the_doctor_passes(): void
    {
        // accounting:install publishes config/accounting.php once; keep the harness app free of it.
        $published = config_path('accounting.php');
        $existed = file_exists($published);
        try {
            foreach ([1, 2] as $run) {
                $this->assertSame(0, Artisan::call('accounting:install', ['--no-interaction' => true]), "install run $run: ".Artisan::output());
            }
        } finally {
            if (! $existed && file_exists($published)) {
                unlink($published);
            }
        }

        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
        $this->assertSame(1, DB::table('acc_services')->where('service_code', 'STOCK_TRANSFER')->count(), 'second install duplicated services');

        $exit = Artisan::call('accounting:doctor', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $this->assertSame(0, $exit, json_encode(array_values(array_filter($report['checks'] ?? [], fn ($c) => $c['severity'] !== 'ok'))));
        $this->assertTrue($report['ok']);
        $this->assertSame(0, $report['errors']);
    }
}
