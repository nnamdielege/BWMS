<?php

namespace Tests\Feature\Purchasing;

use App\Models\Supplier;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The pallet migration down and up again: existing rows survive. Truncation, because MySQL commits schema changes. */
class PalletMigrationTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        DB::table('suppliers')->delete();
        parent::tearDown();
    }

    public function test_it_reverses_and_reapplies_without_touching_existing_suppliers()
    {
        $migration = require database_path('migrations/2026_12_26_090000_add_supplier_pallet_minimums.php');
        $supplier = Supplier::factory()->create(['name' => 'Kept Co', 'moq_packs' => 3]);

        try {
            $migration->down();
            $this->assertFalse(Schema::hasTable('pallet_specs'));
            $this->assertFalse(Schema::hasColumn('suppliers', 'min_order_pallets'));
            $this->assertFalse(Schema::hasColumn('purchase_orders', 'pallet_check'));
            $this->assertSame(3, (int) DB::table('suppliers')->where('id', $supplier->id)->value('moq_packs'));
        } finally {
            $migration->up();
        }
        $row = DB::table('suppliers')->where('id', $supplier->id)->first();
        $this->assertSame(['Kept Co', null, null], [$row->name, $row->min_order_pallets, $row->pallet_spec_id]);
    }

    public function test_the_top_up_columns_reverse_and_reapply()
    {
        $migration = require database_path('migrations/2026_12_27_090000_add_pallet_top_up_to_purchase_orders.php');
        try {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('purchase_orders', 'pallet_top_up'));
            $this->assertFalse(Schema::hasColumn('purchase_order_lines', 'suggestion'));
        } finally {
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumn('purchase_orders', 'pallet_top_up') && Schema::hasColumn('purchase_order_lines', 'suggestion'));
    }
}
