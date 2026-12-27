<?php

namespace Tests\Feature;

use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Services\DocumentNumbering;
use ESolution\Inventory\Services\InventoryManager;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InventoryFixtures;
use Tests\TestCase;

/** laravel-inventory 4.5 auto-numbering on the app's published config (laravel-support Sequence, tenant = organization). */
class InventoryNumberingTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        if (! class_exists(DocumentNumbering::class)) {
            $this->markTestSkipped('laravel-inventory < 4.5');
        }
        parent::setUp();
    }

    public function test_receipts_are_numbered_per_organization_and_a_caller_number_is_kept(): void
    {
        config(['inventory.numbering.enabled' => true]);
        $m = $this->inventoryMasterData();
        $post = fn (string $date, ?string $no = null) => app(InventoryManager::class)->post(new DocumentData(
            type: 'purchase_receipt', organizationId: $m['org'], trxDate: $date,
            lines: [new LineData($m['item'], $m['pcs'], $m['org'], 1, unitCost: 10)], documentNo: $no,
        ))->document_no;

        $this->assertSame('GR/2026/12/0001', $post('2026-12-27'));
        $this->assertSame('SUP-1', $post('2026-12-27', 'SUP-1'));
        $this->assertSame('GR/2026/12/0002', $post('2026-12-28'));
        $this->assertSame('GR/2027/01/0001', $post('2027-01-02'));

        DB::beginTransaction();
        $this->assertSame('GR/2026/12/0003', $post('2026-12-29'));
        DB::rollBack();
        $this->assertSame('GR/2026/12/0003', $post('2026-12-29')); // released by the rollback

        $this->assertSame(3, (int) DB::table('elgibor_sequences')->where('tenant', (string) $m['org'])->where('key', 'GR/2026/12/{SEQ}')->value('last_value'));
    }
}
