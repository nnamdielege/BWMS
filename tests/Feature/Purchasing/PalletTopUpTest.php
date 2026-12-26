<?php

namespace Tests\Feature\Purchasing;

use App\Authorization\Permissions;
use App\Enums\PurchaseOrderStatus;
use App\Jobs\SendPurchaseOrderEmail;
use App\Models\PalletLayerType;
use App\Models\PalletProductAssignment;
use App\Models\PalletSpec;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesHistory;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Purchasing\Pallets\PalletCalculator;
use App\Services\Purchasing\ReorderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/**
 * Reorder suggestions topped up to the supplier's pallet minimum. Every suggestion here covers 15 days:
 * 5 lead + 7 review + 3 safety, so a product selling a carton a day with no stock gets 15 cartons.
 */
class PalletTopUpTest extends TestCase
{
    use RefreshDatabase, StockFixtures;

    private User $manager;

    private Supplier $supplier;

    private PalletSpec $spec;

    private PalletLayerType $sodas;

    private PalletLayerType $juices;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-16 09:00', 'Australia/Brisbane')); // Monday
        $this->seedStockReferenceData();
        $this->manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        $this->supplier = Supplier::factory()->create(['name' => 'Drinks Co', 'lead_time_days' => 5, 'review_period_days' => 7]);
        $this->spec = PalletSpec::create(['supplier_id' => $this->supplier->id, 'name' => 'Pallet 1', 'layers' => 6]);
        $this->sodas = $this->spec->layerTypes()->create(['name' => 'Sodas', 'cartons_per_layer' => 26]);
        $this->juices = $this->spec->layerTypes()->create(['name' => 'Juice & Iced Tea', 'cartons_per_layer' => 31]);
        $this->supplier->update(['pallet_spec_id' => $this->spec->id, 'min_order_pallets' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A product bought by the case, selling $cartonsPerDay, on a layer type (null = unassigned). */
    private function product(string $sku, ?PalletLayerType $type, int $cartonsPerDay, int $case = 12, array $attributes = []): Product
    {
        $p = Product::factory()->withPack('Case', $case)->create($attributes + ['sku' => $sku, 'name' => $sku, 'order_multiple_base' => $case, 'supplier_id' => $this->supplier->id, 'avg_cost' => 1]);
        if ($type) {
            PalletProductAssignment::create(['pallet_spec_id' => $this->spec->id, 'product_id' => $p->id, 'pallet_layer_type_id' => $type->id,
                'carton_unit_id' => $p->units()->where('base_qty', $case)->value('id')]);
        }
        for ($i = 1; $cartonsPerDay && $i <= 56; $i++) {
            SalesHistory::create(['source' => SalesHistory::SOURCE_ORDERMENTUM, 'product_id' => $p->id, 'sale_date' => Carbon::parse('2026-11-16')->subDays($i)->toDateString(),
                'qty_base' => $cartonsPerDay * $case, 'external_ref' => "om-{$p->id}-{$i}", 'line_ref' => '1']);
        }

        return $p;
    }

    /** The weekly run's PO for the supplier. */
    private function suggested(): ?PurchaseOrder
    {
        app(ReorderService::class)->draftPurchaseOrders();

        return PurchaseOrder::where('supplier_id', $this->supplier->id)->where('status', PurchaseOrderStatus::Suggested)->first();
    }

    /** @return array<string, int> sku => packs ordered */
    private function cartons(PurchaseOrder $po): array
    {
        return $po->lines()->with('product')->get()->mapWithKeys(fn ($l) => [$l->product->sku => $l->qty_ordered])->all();
    }

    private function palletStatus(PurchaseOrder $po): string
    {
        return app(PalletCalculator::class)->forPurchaseOrder($po)['status'];
    }

    public function test_a_suggestion_below_the_minimum_finishes_part_layers_then_adds_layers_by_lowest_cover()
    {
        $this->product('SODA', $this->sodas, 5, 24); // 75 cartons: 2 layers + 23
        $this->product('JUICE', $this->juices, 1);   // 15 cartons of 31

        $po = $this->suggested();

        // Part layers: +3 soda, +16 juice = 4 layers. Then soda (15.6 days) beats juice (31) twice.
        $this->assertSame(['JUICE' => 31, 'SODA' => 130], collect($this->cartons($po))->sortKeys()->all());
        $this->assertSame('met', $this->palletStatus($po));
        $this->assertSame(['status' => 'filled', 'cartons' => 71, 'reasons' => []], $po->pallet_top_up);
        $soda = $po->lines()->whereHas('product', fn ($q) => $q->where('sku', 'SODA'))->sole();
        $this->assertSame([75, 'Case ×24', 75 * 24, 55, 55 * 24, false], [$soda->suggestion['suggested_packs'], $soda->suggestion['pack'], $soda->suggestion['suggested_base'],
            $soda->suggestion['added_cartons'], $soda->suggestion['added_base'], $soda->suggestion['over_cover']]);
    }

    public function test_a_product_with_less_cover_that_was_not_suggested_can_be_added()
    {
        $this->product('SODA', $this->sodas, 5, 24);
        // Enough stock not to be suggested (16 days, 15 needed), but less cover than soda once its layers are filled.
        $tea = $this->product('TEA', $this->juices, 2);
        $this->stockIn($tea, 16 * 24);

        $po = $this->suggested();

        // Soda 78 (15.6 days) → 104 (20.8); tea 16 → +31 (31.5); soda → 130 (26).
        $this->assertSame(['SODA' => 130, 'TEA' => 31], collect($this->cartons($po))->sortKeys()->all());
        $line = $po->lines()->where('product_id', $tea->id)->sole();
        $this->assertSame([0, 31], [$line->suggestion['suggested_packs'], $line->suggestion['added_cartons']]);
        $this->assertSame('met', $this->palletStatus($po));
    }

    public function test_a_suggestion_that_meets_the_minimum_is_unchanged()
    {
        $this->product('SODA', $this->sodas, 11, 24); // 165 cartons: 6 layers + 9

        $po = $this->suggested();

        $this->assertSame(['SODA' => 165], $this->cartons($po));
        $this->assertNull($po->pallet_top_up);
        $this->assertNull($po->lines()->sole()->suggestion);
    }

    public function test_no_sales_to_go_on_keeps_the_quantities_and_says_why()
    {
        // Ordered from the Reorder page by hand: nothing here has sold.
        $quiet = $this->product('QUIET', $this->sodas, 0, 24);
        $this->actingAs($this->manager)->post(route('reorder.draft'), ['supplier_id' => $this->supplier->id, 'lines' => [['product_id' => $quiet->id, 'qty_base' => 240]]])
            ->assertSessionHasNoErrors();

        $po = PurchaseOrder::sole();
        $this->assertSame(['QUIET' => 10], $this->cartons($po));
        $this->assertSame('not_filled', $po->pallet_top_up['status']);
        $this->assertStringContainsString('No product on this pallet has recent sales', $po->pallet_top_up['reasons'][0]);
        $this->actingAs($this->manager)->get(route('purchase-orders.show', $po))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('po.pallet_top_up.status', 'not_filled'));
    }

    public function test_an_unassigned_product_keeps_the_original_suggestion_and_says_why()
    {
        $this->product('SODA', $this->sodas, 5, 24);
        $this->product('NEW', null, 1);

        $po = $this->suggested();

        $this->assertSame(['NEW' => 15, 'SODA' => 75], collect($this->cartons($po))->sortKeys()->all());
        $this->assertSame(['status' => 'not_filled', 'cartons' => 0, 'reasons' => ['NEW NEW has no layer type or carton pack']], $po->pallet_top_up);

        // Once a person fixes it and the minimum is met, the reason goes from the page.
        PalletProductAssignment::create(['pallet_spec_id' => $this->spec->id, 'product_id' => Product::where('sku', 'NEW')->value('id'), 'pallet_layer_type_id' => $this->juices->id,
            'carton_unit_id' => Product::where('sku', 'NEW')->sole()->units()->where('base_qty', 12)->value('id')]);
        $page = fn () => $this->actingAs($this->manager)->get(route('purchase-orders.show', $po));
        $page()->assertInertia(fn (AssertableInertia $p) => $p->where('po.pallet_top_up.status', 'not_filled'));
        $po->lines()->whereHas('product', fn ($q) => $q->where('sku', 'SODA'))->update(['qty_ordered_base' => 156 * 24]);
        $page()->assertInertia(fn (AssertableInertia $p) => $p->where('po.pallet_top_up', null));
    }

    public function test_nothing_to_reorder_makes_no_po()
    {
        $soda = $this->product('SODA', $this->sodas, 1, 24);
        $this->stockIn($soda, 24 * 40); // 40 days

        $this->assertNull($this->suggested());
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_a_top_up_past_the_weeks_of_cover_setting_is_flagged()
    {
        $this->product('SODA', $this->sodas, 1, 24); // 15 cartons, filled to 156: 22.3 weeks

        $line = $this->suggested()->lines()->sole();
        $this->assertSame([156, 141, 22.3, 8, true], [$line->qty_ordered, $line->suggestion['added_cartons'], $line->suggestion['cover_weeks'], $line->suggestion['limit_weeks'], $line->suggestion['over_cover']]);

        $settings = ['safety_mode' => 'days', 'safety_days' => 3, 'safety_z' => 1.65, 'default_lead_days' => 7, 'default_review_days' => 7];
        $this->actingAs($this->manager)->put(route('reorder.settings'), $settings + ['pallet_cover_weeks' => 0])->assertSessionHasErrors('pallet_cover_weeks');
        $this->actingAs($this->manager)->put(route('reorder.settings'), $settings + ['pallet_cover_weeks' => 26])->assertSessionHasNoErrors();
        $this->assertSame(26, Setting::reorder()['pallet_cover_weeks']);
        $this->assertFalse($this->suggested()->lines()->sole()->suggestion['over_cover']);
    }

    public function test_a_supplier_with_no_minimum_is_unchanged()
    {
        $this->supplier->update(['min_order_pallets' => null]);
        $this->product('SODA', $this->sodas, 1, 24);

        $po = $this->suggested();

        $this->assertSame(['SODA' => 15], $this->cartons($po));
        $this->assertNull($po->pallet_top_up);
        $this->assertNull($po->lines()->sole()->suggestion);
    }

    public function test_products_that_are_inactive_unsold_left_out_of_suggestions_or_bought_elsewhere_are_never_added()
    {
        $this->product('SODA', $this->sodas, 1, 24);
        $other = Supplier::factory()->create(['is_active' => false]);
        // Each would have the least cover if it could be used.
        $this->product('OFF', $this->sodas, 50, 24, ['is_active' => false]);
        $this->product('NOSALES', $this->sodas, 0, 24);
        $this->product('EXCLUDED', $this->sodas, 50, 24, ['auto_reorder' => false]);
        $this->product('ELSEWHERE', $this->sodas, 50, 24, ['supplier_id' => $other->id]);
        $this->product('NOCHANNEL', $this->sodas, 50, 24, ['sell_channels' => 'none']);

        $this->assertSame(['SODA' => 156], $this->cartons($this->suggested()));
    }

    public function test_the_weekly_run_twice_gives_the_same_po_and_never_approves_sends_or_emails()
    {
        Bus::fake([SendPurchaseOrderEmail::class]);
        $this->product('SODA', $this->sodas, 5, 24);
        $this->product('JUICE', $this->juices, 1);
        $first = $this->suggested();
        $before = $this->cartons($first);

        $this->artisan('purchasing:suggest')->expectsOutputToContain('71 carton(s) added to reach the pallet minimum.')->assertSuccessful();

        $po = PurchaseOrder::sole();
        $this->assertSame([$first->id, $before], [$po->id, $this->cartons($po)]);
        $this->assertSame([PurchaseOrderStatus::Suggested, null, null], [$po->status, $po->approved_at, $po->sent_at]);
        $this->assertNull($po->pallet_check);
        Bus::assertNothingDispatched();

        $this->actingAs($this->manager)->post(route('purchase-orders.suggest'))->assertSessionHas('success', fn ($m) => str_contains($m, '1 topped up to the pallet minimum.'));
    }

    public function test_the_reorder_page_tops_up_the_same_way_and_makes_a_draft()
    {
        $soda = $this->product('SODA', $this->sodas, 5, 24);
        $juice = $this->product('JUICE', $this->juices, 1);

        $this->actingAs($this->manager)->get(route('reorder.index'))->assertInertia(fn (AssertableInertia $p) => $p->where('plan.groups.0.min_order_pallets', 1));
        $this->actingAs($this->manager)->post(route('reorder.draft'), ['supplier_id' => $this->supplier->id, 'lines' => [
            ['product_id' => $soda->id, 'qty_base' => 75 * 24], ['product_id' => $juice->id, 'qty_base' => 15 * 12]]])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '71 cartons added to reach the pallet minimum.'));

        $po = PurchaseOrder::sole();
        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);
        $this->assertSame(['JUICE' => 31, 'SODA' => 130], collect($this->cartons($po))->sortKeys()->all());
    }

    public function test_editing_the_po_keeps_what_was_suggested_and_a_new_supplier_clears_it()
    {
        $this->product('SODA', $this->sodas, 1, 24);
        $po = $this->suggested();
        $line = $po->lines()->sole();
        $payload = fn (int $supplier, int $qty) => ['supplier_id' => $supplier, 'site_id' => $po->site_id, 'order_date' => '2026-11-16', 'lines' => [
            ['product_id' => $line->product_id, 'product_unit_id' => $line->product_unit_id, 'qty_ordered' => $qty, 'unit_cost' => '24']]];

        $this->actingAs($this->manager)->put(route('purchase-orders.update', $po), $payload($this->supplier->id, 160))->assertSessionHasNoErrors();
        $this->assertEquals($line->suggestion, $po->lines()->sole()->suggestion);
        $this->actingAs($this->manager)->get(route('purchase-orders.edit', $po))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('po.lines.0.suggestion.added_cartons', 141)->where('po.pallet_top_up.cartons', 141));

        $this->actingAs($this->manager)->put(route('purchase-orders.update', $po), $payload(Supplier::factory()->create()->id, 160))->assertSessionHasNoErrors();
        $this->assertNull($po->lines()->sole()->suggestion);
        $this->assertNull($po->fresh()->pallet_top_up);
    }

    public function test_cartons_go_on_their_own_line_when_the_bought_pack_is_bigger_than_a_carton()
    {
        // Bought in doubles of 2 cartons: 8 doubles suggested, and 140 single cartons complete the pallet.
        $soda = $this->product('SODA', $this->sodas, 1, 24, ['order_multiple_base' => 48]);
        $soda->units()->create(['name' => 'Double', 'base_qty' => 48, 'purchasable' => true]);

        $lines = $this->suggested()->lines()->with('unit')->get();

        $this->assertSame([['Double', 8, 8, 0], ['Case', 140, 0, 140]],
            $lines->map(fn ($l) => [$l->unit->name, $l->qty_ordered, $l->suggestion['suggested_packs'], $l->suggestion['added_cartons']])->all());
    }
}
