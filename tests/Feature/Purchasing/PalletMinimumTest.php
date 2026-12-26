<?php

namespace Tests\Feature\Purchasing;

use App\Authorization\Permissions;
use App\Enums\PurchaseOrderStatus;
use App\Jobs\SendPurchaseOrderEmail;
use App\Models\AuditLog;
use App\Models\PalletLayerType;
use App\Models\PalletProductAssignment;
use App\Models\PalletSpec;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesHistory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Purchasing\Pallets\PalletCalculator;
use App\Services\Purchasing\Pallets\PalletMinimumNotMet;
use App\Services\Purchasing\PurchaseOrderPdf;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\ReorderService;
use Database\Seeders\CompanySettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/** Supplier pallet minimums: the calculation, the block on approving and sending, overrides, the PO screens, PDF and set-up. */
class PalletMinimumTest extends TestCase
{
    use RefreshDatabase, StockFixtures;

    private User $manager;

    private User $buyer;

    private Supplier $supplier;

    private PalletSpec $spec;

    /** @var array<string, Product> */
    private array $products;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-16 09:00', 'Australia/Brisbane')); // Monday
        $this->seedStockReferenceData();
        $this->seed(CompanySettingsSeeder::class);
        $this->manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        $this->buyer = $this->userWithRole(Permissions::ROLE_PURCHASING);

        $this->supplier = Supplier::factory()->create(['name' => 'Drinks Co', 'lead_time_days' => 5, 'review_period_days' => 7]);
        $this->spec = PalletSpec::create(['supplier_id' => $this->supplier->id, 'name' => 'Pallet 1', 'layers' => 6, 'max_weight_kg' => 1350]);
        $sodas = $this->spec->layerTypes()->create(['name' => 'Sodas', 'cartons_per_layer' => 26]);
        $juice = $this->spec->layerTypes()->create(['name' => 'Juice & Iced Tea', 'cartons_per_layer' => 31]);
        $this->supplier->update(['pallet_spec_id' => $this->spec->id, 'min_order_pallets' => 1]);
        $this->supplier->refresh();

        $this->products = [
            // Stock counted in cartons: its x1 pack is the carton.
            'soda' => $this->product('SODA', $sodas, null),
            'cola' => $this->product('COLA', $sodas, 24),
            'juice' => $this->product('JUICE', $juice, 12),
            'tea' => $this->product('TEA', $juice, 12),
        ];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A product on a layer type. $case = its Case size, or null when its only pack (x1) is the carton. */
    private function product(string $sku, ?PalletLayerType $type, ?int $case): Product
    {
        $p = Product::factory()->when($case, fn ($f) => $f->withPack('Case', $case))
            ->create(['sku' => $sku, 'supplier_id' => $this->supplier->id, 'base_unit' => $case ? 'each' : 'carton', 'avg_cost' => 1]);
        if ($type) {
            PalletProductAssignment::create(['pallet_spec_id' => $this->spec->id, 'product_id' => $p->id, 'pallet_layer_type_id' => $type->id,
                'carton_unit_id' => $p->units()->where('base_qty', $case ?? 1)->value('id')]);
        }

        return $p->fresh('units');
    }

    /** @param  array<string, int>  $cartons  product key => cartons, bought in the carton pack */
    private function lines(array $cartons): array
    {
        return array_map(fn ($key, $n) => ['product_id' => $this->products[$key]->id, 'product_unit_id' => $this->products[$key]->units->last()->id,
            'qty_ordered' => $n, 'unit_cost' => '10'], array_keys($cartons), $cartons);
    }

    private function payload(array $lines, array $over = []): array
    {
        return $over + ['supplier_id' => $this->supplier->id, 'site_id' => $this->site()->id, 'order_date' => '2026-11-16', 'lines' => $lines];
    }

    private function draft(array $cartons): PurchaseOrder
    {
        return app(PurchaseOrderService::class)->saveDraft(null, $this->payload($this->lines($cartons)), $this->manager);
    }

    private function check(array $cartons): array
    {
        return app(PalletCalculator::class)->forPurchaseOrder($this->draft($cartons));
    }

    /** Over budget is always overridden here, so only the pallet minimum can refuse. */
    private function approveAs(User $user, PurchaseOrder $po, array $data = [])
    {
        return $this->actingAs($user)->post(route('purchase-orders.approve', $po), $data + ['override' => true, 'override_reason' => 'No budget set']);
    }

    // --- The calculation -----------------------------------------------------------------------------------------

    public static function orders(): array
    {
        return [
            // cartons, status, full layers, pallets, cartons short, what's missing
            '156 soda' => [['soda' => 156], 'met', 6, 1, 0, []],
            '155 soda' => [['soda' => 155], 'not_met', 5, 1, 1, ['Add 1 Sodas carton to finish this layer.']],
            '186 juice' => [['juice' => 186], 'met', 6, 1, 0, []],
            '186 iced tea' => [['tea' => 186], 'met', 6, 1, 0, []],
            '78 soda + 93 juice' => [['soda' => 78, 'juice' => 93], 'met', 6, 1, 0, []],
            '130 soda + 20 juice' => [['soda' => 130, 'juice' => 20], 'not_met', 5, 1, 11, ['Add 11 Juice & Iced Tea cartons to finish this layer.']],
            '78 soda + 62 juice + 31 iced tea' => [['soda' => 78, 'juice' => 62, 'tea' => 31], 'met', 6, 1, 0, []],
            '130 soda + 15 juice + 16 iced tea share a layer' => [['soda' => 130, 'juice' => 15, 'tea' => 16], 'met', 6, 1, 0, []],
            '130 soda + 15 juice + 15 iced tea' => [['soda' => 130, 'juice' => 15, 'tea' => 15], 'not_met', 5, 1, 1, ['Add 1 Juice & Iced Tea carton to finish this layer.']],
            'flavours of one type share a layer' => [['soda' => 100, 'cola' => 56], 'met', 6, 1, 0, []],
            '104 soda: whole layers missing' => [['soda' => 104], 'not_met', 4, 1, 0, ['2 more full layers needed.']],
            '80 soda: a part layer and whole layers' => [['soda' => 80], 'not_met', 3, 1, 24, ['Add 24 Sodas cartons to finish this layer.', '2 more full layers needed.']],
            'two part layers, one needed: the smaller top-up' => [['soda' => 130 + 25, 'juice' => 1], 'not_met', 5, 2, 1, ['Add 1 Sodas carton to finish this layer.']],
        ];
    }

    #[DataProvider('orders')]
    public function test_layers_pallets_and_what_is_missing(array $cartons, string $status, int $full, int $pallets, int $short, array $missing)
    {
        $check = $this->check($cartons);

        $this->assertSame([$status, $full, $pallets, $short, $missing], [$check['status'], $check['full_layers'], $check['pallets'], $check['cartons_short'], $check['missing']]);
        $this->assertSame(array_sum($cartons), $check['total_cartons']);
        $this->assertSame([], $check['problems']);
    }

    public function test_over_the_minimum_with_a_part_layer_only_warns()
    {
        $check = $this->check(['soda' => 160]);

        $this->assertSame('met', $check['status']);
        $this->assertSame(22, $check['types'][0]['to_finish']);
        $this->assertSame(2, $check['pallets']);
        $this->assertSame('Sodas: 4 cartons in a part layer. 22 more would complete it.', $check['warnings'][0]);
        $this->assertSame('The last pallet is part full: room for 5 more layers.', $check['warnings'][1]);

        $this->assertSame(0, $this->check(['soda' => 182])['part_layers']);
        $this->approveAs($this->buyer, $this->draft(['soda' => 160]))->assertSessionHasNoErrors();
    }

    public function test_a_two_pallet_minimum_needs_twice_the_layers()
    {
        $this->supplier->update(['min_order_pallets' => 2]);

        $this->assertSame('not_met', $this->check(['soda' => 156])['status']);
        $this->assertSame('met', $this->check(['soda' => 156, 'juice' => 186])['status']);
    }

    public function test_cartons_are_counted_through_the_carton_pack_whatever_pack_is_ordered()
    {
        $cola = $this->products['cola'];
        // 26 by the case of 24, 26 more as 624 loose cans; and the x1 carton product.
        $lines = [
            ['product_id' => $cola->id, 'product_unit_id' => $cola->units->last()->id, 'qty_ordered' => 26, 'unit_cost' => '24'],
            ['product_id' => $cola->id, 'product_unit_id' => $cola->units->first()->id, 'qty_ordered' => 624, 'unit_cost' => '1'],
            ...$this->lines(['soda' => 104]),
        ];
        $check = app(PalletCalculator::class)->forPurchaseOrder(app(PurchaseOrderService::class)->saveDraft(null, $this->payload($lines), $this->buyer));

        $this->assertSame(['met', 156, 6], [$check['status'], $check['total_cartons'], $check['full_layers']]);
    }

    public function test_loose_units_that_do_not_make_whole_cartons_cannot_be_confirmed()
    {
        $cola = $this->products['cola'];
        $lines = [...$this->lines(['soda' => 156]), ['product_id' => $cola->id, 'product_unit_id' => $cola->units->first()->id, 'qty_ordered' => 30, 'unit_cost' => '1']];
        $check = app(PalletCalculator::class)->forPurchaseOrder(app(PurchaseOrderService::class)->saveDraft(null, $this->payload($lines), $this->buyer));

        $this->assertSame('unconfirmed', $check['status']);
        $this->assertStringContainsString("isn't in whole cartons (30 each, 24 to a Case)", $check['problems'][0]['message']);
    }

    public function test_weight_is_never_mentioned_and_never_blocks()
    {
        $this->spec->update(['max_weight_kg' => 1]);
        $po = $this->draft(['soda' => 156]);

        $this->assertStringNotContainsStringIgnoringCase('weight', json_encode(app(PalletCalculator::class)->forPurchaseOrder($po)));
        $this->approveAs($this->buyer, $po)->assertSessionHasNoErrors();
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Sent, $po->fresh()->status);
    }

    // --- Blocking and overriding ---------------------------------------------------------------------------------

    public function test_a_draft_below_the_minimum_saves_but_cannot_be_approved_sent_or_emailed()
    {
        Bus::fake([SendPurchaseOrderEmail::class]);
        $this->actingAs($this->buyer)->post(route('purchase-orders.store'), $this->payload($this->lines(['soda' => 155])))->assertSessionHasNoErrors();
        $po = PurchaseOrder::sole();
        $this->actingAs($this->buyer)->put(route('purchase-orders.update', $po), $this->payload($this->lines(['soda' => 154])))->assertSessionHasNoErrors();

        $this->approveAs($this->buyer, $po)->assertSessionHasErrors('pallet');
        $this->assertStringContainsString('Add 2 Sodas cartons', session('errors')->first('pallet'));
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasErrors('po');
        $this->actingAs($this->buyer)->post(route('purchase-orders.email', $po), ['to' => 'a@b.test', 'subject' => 'PO'])->assertSessionHasErrors('po');

        $this->assertSame(PurchaseOrderStatus::Draft, $po->fresh()->status);
        $this->assertNull($po->fresh()->pallet_check);
        Bus::assertNothingDispatched();
    }

    public function test_an_unassigned_product_saves_in_a_draft_but_blocks_approval()
    {
        $this->products['new'] = $this->product('NEW', null, 12);
        $po = $this->draft(['soda' => 156, 'new' => 1]);

        $this->approveAs($this->buyer, $po)->assertSessionHasErrors('pallet');
        $this->assertStringContainsString('NEW has no layer type or carton pack', session('errors')->first('pallet'));
    }

    public function test_an_assignment_missing_only_its_carton_pack_blocks_too()
    {
        $a = PalletProductAssignment::where('product_id', $this->products['cola']->id)->sole();
        $a->update(['carton_unit_id' => null]);

        $check = $this->check(['soda' => 156, 'cola' => 26]);
        $this->assertSame('unconfirmed', $check['status']);
        $this->assertSame('has no carton pack', $check['problems'][0]['message']);
    }

    public function test_override_is_refused_without_permission_or_reason_and_recorded_when_valid()
    {
        $po = $this->draft(['soda' => 155]);
        $override = ['pallet_override' => true, 'pallet_override_reason' => 'Agreed with the supplier by phone'];

        $this->approveAs($this->buyer, $po, $override)->assertSessionHasErrors('pallet'); // purchasing may not
        $this->approveAs($this->manager, $po, ['pallet_override' => true])->assertSessionHasErrors('pallet_override_reason');
        $this->approveAs($this->manager, $po, ['pallet_override' => true, 'pallet_override_reason' => '   '])->assertSessionHasErrors();
        $this->approveAs($this->manager, $po, ['pallet_override' => false, 'pallet_override_reason' => 'not ticked'])->assertSessionHasErrors('pallet');
        $this->assertSame(PurchaseOrderStatus::Draft, $po->fresh()->status);

        $this->approveAs($this->manager, $po, $override)->assertSessionHasNoErrors();

        $po->refresh();
        $this->assertSame(PurchaseOrderStatus::Approved, $po->status);
        $this->assertSame(['Agreed with the supplier by phone', $this->manager->id], [$po->pallet_override_reason, $po->pallet_override_by]);
        $this->assertTrue(now()->equalTo($po->pallet_override_at));
        $this->assertSame('not_met', $po->pallet_check['status']);
        $this->assertSame('No budget set', $po->override_reason, 'the budget override is kept apart');
        $this->assertSame($this->manager->id, AuditLog::where('event', 'purchase_order_pallet_override')->sole()->user_id);

        // Approved with an override: whoever buys can send it.
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Sent, $po->fresh()->status);
    }

    public function test_an_override_reason_is_not_kept_when_the_minimum_is_met()
    {
        $po = $this->draft(['soda' => 156]);
        $this->approveAs($this->manager, $po, ['pallet_override' => true, 'pallet_override_reason' => 'Not needed'])->assertSessionHasNoErrors();

        $this->assertNull($po->fresh()->pallet_override_reason);
        $this->assertSame('met', $po->fresh()->pallet_check['status']);
    }

    public function test_only_admins_and_managers_may_override()
    {
        $may = fn (string $role) => in_array('purchase_orders.override_minimum', Permissions::roleMatrix()[$role], true);

        $this->assertSame([Permissions::ROLE_ADMIN, Permissions::ROLE_WAREHOUSE_MANAGER], array_values(array_filter(Permissions::roles(), $may)));
    }

    public function test_a_po_approved_before_the_minimum_is_checked_once_when_it_is_sent_or_emailed()
    {
        Bus::fake([SendPurchaseOrderEmail::class]);
        $this->supplier->update(['min_order_pallets' => null]);
        [$short, $full, $mailed] = [$this->draft(['soda' => 10]), $this->draft(['soda' => 156]), $this->draft(['soda' => 10])];
        foreach ([$short, $full, $mailed] as $po) {
            $this->approveAs($this->buyer, $po)->assertSessionHasNoErrors();
        }
        $this->supplier->update(['min_order_pallets' => 1]);

        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $full))->assertSessionHasNoErrors();
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $short))->assertSessionHasErrors('pallet');
        $email = ['to' => 'a@b.test', 'subject' => 'PO'];
        $this->actingAs($this->buyer)->post(route('purchase-orders.email', $mailed), $email)->assertSessionHasErrors('pallet');
        $this->assertSame(0, $mailed->emails()->count());
        Bus::assertNothingDispatched();

        $override = ['pallet_override' => true, 'pallet_override_reason' => 'Ordered last week'];
        $this->actingAs($this->manager)->post(route('purchase-orders.sent', $short), $override)->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('purchase-orders.email', $mailed), $email + $override)->assertSessionHasNoErrors();
        $this->assertSame(['sent', 'sent', 'sent'], [$short->fresh()->status->value, $full->fresh()->status->value, $mailed->fresh()->status->value]);
        $this->assertSame('Ordered last week', $mailed->fresh()->pallet_override_reason);
        $this->assertSame(['to' => 'a@b.test', 'subject' => 'PO'], $mailed->emails()->sole()->only(['to', 'subject']));
    }

    public function test_changing_the_settings_after_approval_does_not_block_sending()
    {
        $po = $this->draft(['soda' => 156]);
        $this->approveAs($this->buyer, $po)->assertSessionHasNoErrors();
        $this->supplier->update(['min_order_pallets' => 3]);

        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();
        $this->assertSame(1, $po->fresh()->pallet_check['min_pallets']);
    }

    public function test_sent_pos_are_not_checked_again_and_short_deliveries_are_received()
    {
        Bus::fake([SendPurchaseOrderEmail::class]);
        $this->supplier->update(['min_order_pallets' => null]);
        $po = $this->draft(['soda' => 10]);
        $this->approveAs($this->buyer, $po);
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();
        $this->supplier->update(['min_order_pallets' => 1]);

        // Emailing it again, and receiving part of it, go ahead.
        $this->actingAs($this->buyer)->post(route('purchase-orders.email', $po), ['to' => 'a@b.test', 'subject' => 'PO'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get(route('purchase-orders.show', $po))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('po.pallet', null)->where('po.pallet_blocked', false));
        $this->actingAs($this->manager)->get(route('purchase-orders.receive', $po))->assertOk();
        $this->receive($po, 4);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->fresh()->status);
        $this->assertNull($po->fresh()->pallet_check);
    }

    public function test_a_short_delivery_on_a_pallet_po_is_received_and_closed_as_usual()
    {
        $po = $this->draft(['soda' => 156]);
        $this->approveAs($this->buyer, $po);
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();

        $this->receive($po, 100);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->fresh()->status);
        $this->actingAs($this->buyer)->post(route('purchase-orders.close', $po), ['reason' => 'Out of stock'])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Closed, $po->fresh()->status);
        $this->assertSame(100, $this->balance($this->products['soda']));
    }

    private function receive(PurchaseOrder $po, int $qty): void
    {
        $line = $po->lines()->first();
        $this->actingAs($this->manager)->post(route('purchase-orders.receipts.store', $po), $this->receiptPayload($line->id, $qty))->assertSessionHasNoErrors();
    }

    private function receiptPayload(int $lineId, int $qty): array
    {
        return ['client_token' => (string) str()->uuid(), 'lines' => [[
            'purchase_order_line_id' => $lineId, 'accepted' => ['packs' => 0, 'each' => $qty],
        ]]];
    }

    public function test_a_po_put_back_to_draft_loses_its_pallet_result_and_override()
    {
        $po = $this->draft(['soda' => 155]);
        $this->approveAs($this->manager, $po, ['pallet_override' => true, 'pallet_override_reason' => 'Once only'])->assertSessionHasNoErrors();
        $this->assertNotNull($po->fresh()->pallet_check);

        // No screen puts an approved PO back to draft today; anything that does saves it through saveDraft().
        $po->refresh()->forceFill(['status' => PurchaseOrderStatus::Draft])->save();
        $po = app(PurchaseOrderService::class)->saveDraft($po, $this->payload($this->lines(['soda' => 155])), $this->buyer, PurchaseOrderStatus::Draft);

        $this->assertSame([null, null, null, null], [$po->pallet_check, $po->pallet_override_reason, $po->pallet_override_by, $po->pallet_override_at]);
        $this->approveAs($this->buyer, $po)->assertSessionHasErrors('pallet');
    }

    public function test_a_supplier_with_no_minimum_is_unchanged()
    {
        $this->supplier->update(['min_order_pallets' => null]);
        $this->products['loose'] = $this->product('LOOSE', null, 12);
        $po = $this->draft(['soda' => 1, 'loose' => 1]);

        $this->approveAs($this->buyer, $po)->assertSessionHasNoErrors();
        $this->actingAs($this->buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Sent, $po->fresh()->status);
        $this->assertNull($po->fresh()->pallet_check);
        $this->actingAs($this->buyer)->postJson(route('purchase-orders.pallet-preview'), ['supplier_id' => $this->supplier->id, 'lines' => []])->assertExactJson(['pallet' => null]);
        $this->assertStringNotContainsString('Pallets:', $this->pdfHtml($po));
    }

    public function test_an_active_minimum_with_no_active_spec_cannot_be_confirmed()
    {
        $this->spec->update(['is_active' => false]);

        $this->assertSame('unconfirmed', $this->check(['soda' => 156])['status']);
    }

    public function test_a_suggested_po_that_cannot_reach_the_minimum_is_still_made_but_not_approved()
    {
        $this->products['new'] = $this->product('NEW', null, 12); // no layer type, so it can't be topped up
        $this->history($this->products['new'], 12);
        $po = app(ReorderService::class)->draftPurchaseOrders()->sole()['po'];

        $this->assertSame(PurchaseOrderStatus::Suggested, $po->status);
        $this->approveAs($this->buyer, $po)->assertSessionHasErrors('pallet');
    }

    public function test_the_service_refuses_too_not_only_the_routes()
    {
        $this->expectException(PalletMinimumNotMet::class);
        app(PurchaseOrderService::class)->approve($this->draft(['soda' => 1]), $this->manager, true, 'No budget');
    }

    // --- Screens and PDF -----------------------------------------------------------------------------------------

    public function test_the_live_panel_counts_the_lines_as_typed_and_saves_nothing()
    {
        $cola = $this->products['cola'];
        $res = $this->actingAs($this->buyer)->postJson(route('purchase-orders.pallet-preview'), ['supplier_id' => $this->supplier->id, 'lines' => [
            ['product_unit_id' => $cola->units->last()->id, 'qty_ordered' => 104],
            ['product_unit_id' => $this->products['juice']->units->last()->id, 'qty_ordered' => null], // being typed
        ]])->assertOk();

        $this->assertSame([4, 6, 'not_met'], [$res['pallet']['full_layers'], $res['pallet']['required_layers'], $res['pallet']['status']]);
        $this->assertSame(0, PurchaseOrder::count());
        $this->actingAs($this->userWithRole(Permissions::ROLE_READ_ONLY))->postJson(route('purchase-orders.pallet-preview'), ['supplier_id' => $this->supplier->id, 'lines' => []])->assertForbidden();
    }

    public function test_fill_pallet_suggests_whole_layers_for_the_lowest_cover_first()
    {
        // Per day: juice 12 (1 carton), cola 24 (1 carton), soda 1 (1 carton). Tea doesn't sell.
        $this->history($this->products['juice'], 12);
        $this->history($this->products['cola'], 24);
        $this->history($this->products['soda'], 1);
        $this->stockIn($this->products['soda'], 200);  // 200 days
        $this->stockIn($this->products['juice'], 120); // 10 days; cola has none
        $form = ['supplier_id' => $this->supplier->id, 'lines' => [['product_unit_id' => $this->products['soda']->units->last()->id, 'qty_ordered' => 78]]];

        $res = $this->actingAs($this->buyer)->postJson(route('purchase-orders.pallet-fill'), $form)->assertOk()->json();

        $this->assertSame([3, false], [$res['free_layers'], $res['manual']]);
        $got = collect($res['products'])->pluck('suggested_cartons', 'product.sku')->all();
        // cola (0 days) → 26; juice (10) → 41; cola (26) → 52.
        $this->assertSame(['COLA' => 52, 'JUICE' => 31, 'SODA' => 0, 'TEA' => 0], collect($got)->sortKeys()->all());
        $this->assertSame('COLA', $res['products'][0]['product']['sku'], 'lowest cover is listed first');
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_fill_pallet_counts_open_pos_but_not_the_one_being_edited()
    {
        $this->history($this->products['cola'], 24);
        $po = $this->draft(['cola' => 26]);
        $form = ['supplier_id' => $this->supplier->id, 'lines' => [['product_unit_id' => $this->products['cola']->units->last()->id, 'qty_ordered' => 26]]];
        $onOrder = fn (array $extra) => collect($this->actingAs($this->buyer)->postJson(route('purchase-orders.pallet-fill'), $form + $extra)->json('products'))
            ->firstWhere('product.sku', 'COLA')['on_order'];

        $this->assertSame(26 * 24, $onOrder([]));
        $this->assertSame(0, $onOrder(['purchase_order_id' => $po->id]));
    }

    public function test_fill_pallet_is_manual_without_sales()
    {
        $res = $this->actingAs($this->buyer)->postJson(route('purchase-orders.pallet-fill'), ['supplier_id' => $this->supplier->id, 'lines' => []])->assertOk()->json();

        $this->assertTrue($res['manual']);
        $this->assertCount(4, $res['products']);
        $this->assertSame(0, collect($res['products'])->sum('suggested_cartons'));
    }

    public function test_the_po_page_shows_the_panel_and_who_may_override()
    {
        $po = $this->draft(['soda' => 155]);

        $this->actingAs($this->buyer)->get(route('purchase-orders.show', $po))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('po.pallet.full_layers', 5)->where('po.pallet_blocked', true)->where('can.override_minimum', false));
        $this->actingAs($this->manager)->get(route('purchase-orders.show', $po))->assertInertia(fn (AssertableInertia $p) => $p->where('can.override_minimum', true));
        $this->actingAs($this->buyer)->get(route('purchase-orders.create'))->assertInertia(fn (AssertableInertia $p) => $p->where('suppliers.0.min_order_pallets', 1));
    }

    public function test_the_pdf_prints_cartons_layers_and_pallets_but_never_the_override()
    {
        $po = $this->draft(['soda' => 130, 'juice' => 20]);
        $this->approveAs($this->manager, $po, ['pallet_override' => true, 'pallet_override_reason' => 'SECRET-REASON'])->assertSessionHasNoErrors();

        $html = $this->pdfHtml($po->fresh());
        $this->assertStringContainsString('Pallets: 1', $html);
        $this->assertStringContainsString('Total cartons: 150', $html);
        $this->assertStringContainsString('Sodas: 130 cartons, 5 full layers', $html);
        $this->assertStringContainsString('Juice &amp; Iced Tea: 20 cartons, 0 full layers', $html);
        $this->assertStringNotContainsString('SECRET-REASON', $html);
        $this->assertStringNotContainsStringIgnoringCase('overrid', $html);

        // Settings changed since: it still prints what was approved.
        $this->spec->layerTypes()->update(['cartons_per_layer' => 10]);
        $this->assertStringContainsString('Sodas: 130 cartons, 5 full layers', $this->pdfHtml($po->fresh()));
        $this->assertStringStartsWith('%PDF', app(PurchaseOrderPdf::class)->render($po->fresh()));
    }

    /** The PDF template's HTML, as PurchaseOrderPdf fills it in. */
    private function pdfHtml(PurchaseOrder $po): string
    {
        $html = '';
        view()->composer('pdf.purchase-order', function ($view) use (&$html) {
            $html = $view->getFactory()->file($view->getPath(), $view->getData())->render();
        });
        app(PurchaseOrderPdf::class)->render($po);

        return $html;
    }

    private function history(Product $p, int $perDay): void
    {
        for ($i = 1; $i <= 56; $i++) {
            SalesHistory::create(['source' => SalesHistory::SOURCE_ORDERMENTUM, 'product_id' => $p->id, 'sale_date' => Carbon::parse('2026-11-16')->subDays($i)->toDateString(),
                'qty_base' => $perDay, 'external_ref' => "om-{$p->id}-{$i}", 'line_ref' => '1']);
        }
    }

    // --- Supplier page -------------------------------------------------------------------------------------------

    public function test_the_supplier_page_saves_specs_minimum_and_bulk_assignments()
    {
        $other = Supplier::factory()->create();
        $this->actingAs($this->buyer)->post(route('suppliers.pallet-specs.store', $other), ['name' => 'Euro', 'layers' => 5, 'max_weight_kg' => null, 'is_active' => true,
            'layer_types' => [['name' => 'Cans', 'cartons_per_layer' => 10]]])->assertSessionHasNoErrors();
        $spec = $other->palletSpecs()->sole();
        $type = $spec->layerTypes()->sole();
        $a = Product::factory()->withPack('Case', 24)->create(['supplier_id' => $other->id]);
        $b = Product::factory()->withPack('Case', 24)->create(['supplier_id' => $other->id]);

        // Setting the minimum with products missing: saved, with the warning.
        $this->actingAs($this->buyer)->put(route('suppliers.pallet-minimum', $other), ['min_order_pallets' => 1, 'pallet_spec_id' => $spec->id])
            ->assertSessionHasNoErrors()->assertSessionHas('warning', fn ($w) => str_contains($w, '2 product(s) are missing') && str_contains($w, $a->sku));

        $rows = collect([$a, $b])->map(fn ($p) => ['product_id' => $p->id, 'layer_type_id' => $type->id, 'carton_unit_id' => $p->units()->where('base_qty', 24)->value('id')])->all();
        $this->actingAs($this->buyer)->put(route('suppliers.pallet-assignments', $other), ['pallet_spec_id' => $spec->id, 'products' => $rows])->assertSessionHasNoErrors();
        $this->assertSame(2, $spec->assignments()->count());
        $this->actingAs($this->buyer)->put(route('suppliers.pallet-minimum', $other), ['min_order_pallets' => 1, 'pallet_spec_id' => $spec->id])->assertSessionMissing('warning');

        $this->actingAs($this->buyer)->get(route('suppliers.edit', $other))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('pallets.min_order_pallets', 1)->has('pallets.products', 2)->where('pallets.specs.0.layer_types.0.cartons_per_layer', 10));
        $this->actingAs($this->userWithRole(Permissions::ROLE_READ_ONLY))->put(route('suppliers.pallet-minimum', $other), [])->assertForbidden();
    }

    public function test_the_supplier_page_refuses_bad_settings()
    {
        $sodas = $this->spec->layerTypes()->where('name', 'Sodas')->sole();
        $juice = $this->spec->layerTypes()->where('name', '!=', 'Sodas')->sole();
        $spec = fn (array $over) => $over + ['name' => 'Pallet 1', 'layers' => 6, 'max_weight_kg' => 1350, 'is_active' => true, 'layer_types' => [
            ['id' => $sodas->id, 'name' => 'Sodas', 'cartons_per_layer' => 26], ['id' => $juice->id, 'name' => $juice->name, 'cartons_per_layer' => 31]]];
        $url = route('suppliers.pallet-specs.update', [$this->supplier, $this->spec]);
        $as = $this->actingAs($this->buyer);

        $as->put($url, $spec([]))->assertSessionHasNoErrors();
        $as->put($url, $spec(['is_active' => false]))->assertSessionHasErrors('is_active');       // the minimum uses it
        $as->put($url, $spec(['layer_types' => [['id' => $sodas->id, 'name' => 'Sodas', 'cartons_per_layer' => 26]]]))->assertSessionHasErrors('layer_types'); // has products
        $as->put($url, $spec(['layers' => 0]))->assertSessionHasErrors('layers');
        $as->put(route('suppliers.pallet-specs.update', [Supplier::factory()->create(), $this->spec]), $spec([]))->assertNotFound();
        $as->put(route('suppliers.pallet-minimum', $this->supplier), ['min_order_pallets' => 1, 'pallet_spec_id' => null])->assertSessionHasErrors('pallet_spec_id');
        // Another product's pack.
        $as->put(route('suppliers.pallet-assignments', $this->supplier), ['pallet_spec_id' => $this->spec->id, 'products' => [
            ['product_id' => $this->products['juice']->id, 'layer_type_id' => $juice->id, 'carton_unit_id' => $this->products['tea']->units->last()->id]]])->assertSessionHasErrors();
        $this->assertSame(2, $this->spec->layerTypes()->count());
    }
}
