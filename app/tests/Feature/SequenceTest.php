<?php

namespace Tests\Feature;

use ElgiborSolution\Support\Numbering\Sequence;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** laravel-support 1.2 Sequence next to every package's migrations (provider-loaded elgibor_sequences). */
class SequenceTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(Sequence::class)) {
            $this->markTestSkipped('laravel-support < 1.2');
        }
        parent::setUp();
    }

    public function test_numbers_per_tenant_inside_the_callers_transaction(): void
    {
        $this->assertTrue(Schema::hasTable('elgibor_sequences'));
        $date = Carbon::parse('2026-12-27');
        $next = fn () => DB::transaction(fn () => Sequence::next('INV/{BRANCH}/{YEAR}/{MONTH}/{SEQ:4}', date: $date, tokens: ['BRANCH' => 'JKT']));

        $this->assertSame('INV/JKT/2026/12/0001', $next());
        $this->assertSame('INV/JKT/2026/12/0002', $next());
        $this->assertSame('INV/JKT/2026/12/0001', app(TenantResolver::class)->runAs('tenant-b', $next));

        DB::beginTransaction();
        $this->assertSame('INV/JKT/2026/12/0003', Sequence::next('INV/{BRANCH}/{YEAR}/{MONTH}/{SEQ:4}', date: $date, tokens: ['BRANCH' => 'JKT']));
        DB::rollBack();
        $this->assertSame('INV/JKT/2026/12/0003', $next()); // released by the rollback (savepoint under RefreshDatabase)
    }
}
