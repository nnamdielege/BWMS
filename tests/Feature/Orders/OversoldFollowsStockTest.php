<?php

namespace Tests\Feature\Orders;

use App\Authorization\Permissions;
use App\Enums\OrderChannel;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\PickList;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\PickListService;
use App\Services\Stock\AdjustmentService;
use App\Services\Stock\StocktakeService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\OrderFixtures;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/**
 * Oversold flags follow stock both ways, for every open order, not only ones already
 * flagged; who is short goes by delivery date, then oldest order (StockQueue).
 */
class OversoldFollowsStockTest extends TestCase
{
    use OrderFixtures, RefreshDatabase, StockFixtures;

    private User $manager;

    private Product $milk;

    private Product $tea;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00', 'Australia/Brisbane'));
        $this->seedStockReferenceData();
        $this->manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        $this->milk = Product::factory()->create(['sku' => 'MILK']);
        $this->tea = Product::factory()->create(['sku' => 'TEA']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An Ordermentum order (always accepted) for a delivery date. @param list<array{0: Product, 1: int}> $lines */
    private function order(string $ref, array $lines, ?string $date = '2026-12-23'): Order
    {
        return $this->channelOrder(OrderChannel::Ordermentum, $ref, 1, $lines, date: $date);
    }

    private function short(Order $order, ?Product $product = null): int
    {
        return OrderLine::where('order_id', $order->id)->where('product_id', ($product ?? $this->milk)->id)->sole()->oversold_base;
    }

    private function flagged(Order $order): bool
    {
        return $order->fresh()->oversold;
    }

    private function pickAndDispatch(array $orders): PickList
    {
        $service = app(PickListService::class);
        $list = $service->create($this->manager, $this->site(), array_map(fn (Order $o) => $o->id, $orders))['pickList'];
        $service->recordPicked($list, $list->lines()->get()->mapWithKeys(fn ($l) => [$l->id => $l->no_stock ? 0 : $l->qty_to_pick_base])->all());

        return $service->dispatch($list, $this->manager);
    }

    private function secondBin(): Location
    {
        return Location::create(['parent_id' => $this->site()->id, 'type' => Location::TYPE_BIN, 'code' => 'B2', 'name' => 'Bin 2', 'is_sellable' => true, 'sort_order' => 3]);
    }

    public function test_a_stocktake_counting_less_flags_an_order_taken_before_on_the_right_line()
    {
        $this->stockIn($this->milk, 5);
        $this->stockIn($this->tea, 5);
        $order = $this->order('om-1', [[$this->milk, 4], [$this->tea, 2]]);
        $this->assertFalse($this->flagged($order));

        $stocktakes = app(StocktakeService::class);
        $count = $stocktakes->create($this->manager, $this->bin());
        $stocktakes->recordCount($count->lines()->where('product_id', $this->milk->id)->sole(), 1, $this->manager);
        $stocktakes->recordCount($count->lines()->where('product_id', $this->tea->id)->sole(), 5, $this->manager);
        $stocktakes->post($count, $this->manager);

        $this->assertTrue($this->flagged($order));
        $this->assertNotNull($order->fresh()->oversold_at);
        $this->assertSame([3, 0], [$this->short($order), $this->short($order, $this->tea)]);
        $entry = AuditLog::where('event', 'order_oversold')->where('auditable_id', $order->id)->sole();
        $this->assertSame(['MILK'], $entry->meta['skus']);
        $this->assertSame('stock_changed', $entry->meta['trigger']);
        $this->assertSame(3, $entry->meta['lines'][0]['short_base']);
    }

    public function test_an_adjustment_down_flags_an_existing_order()
    {
        $this->stockIn($this->milk, 5);
        $order = $this->order('om-1', [[$this->milk, 5]]);

        app(AdjustmentService::class)->adjust($this->manager, $this->milk, $this->bin(), -2, $this->reason('LOST'), 'not on the shelf', (string) Str::uuid());

        $this->assertTrue($this->flagged($order));
        $this->assertSame(2, $this->short($order));
    }

    public function test_a_write_off_flags_an_existing_order()
    {
        $this->stockIn($this->milk, 5);
        $order = $this->order('om-1', [[$this->milk, 5]]);

        app(AdjustmentService::class)->adjust($this->manager, $this->milk, $this->bin(), -1, $this->reason('DAMAGED'), null, (string) Str::uuid());

        $this->assertTrue($this->flagged($order));
        $this->assertSame(1, $this->short($order));
    }

    public function test_a_batch_expiring_overnight_flags_the_order_on_the_0005_recheck()
    {
        $this->milk->forceFill(['is_batch_tracked' => true])->save();
        $this->stockIn($this->milk, 5, batch: $this->batch($this->milk, 'L1', '2026-12-20'));
        $order = $this->order('om-1', [[$this->milk, 5]]);
        $this->assertFalse($this->flagged($order), 'best before today still sells today');

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'orders:recheck-oversold'));
        $this->assertSame(['5 0 * * *', 'Australia/Brisbane'], [$event->expression, $event->timezone]);

        Carbon::setTestNow(Carbon::parse('2026-12-21 00:05', 'Australia/Brisbane'));
        $this->artisan('orders:recheck-oversold')->assertSuccessful();

        $this->assertTrue($this->flagged($order));
        $this->assertSame(5, $this->short($order));
        $this->assertSame('orders:recheck-oversold', AuditLog::where('event', 'order_oversold')->sole()->meta['trigger']);
    }

    public function test_a_bin_taken_out_of_selling_flags_the_order_and_putting_it_back_clears_it()
    {
        $this->stockIn($this->milk, 3);
        $order = $this->order('om-1', [[$this->milk, 3]]);

        $this->bin()->update(['is_sellable' => false]);
        $this->assertTrue($this->flagged($order));
        $this->assertSame('bin_settings_changed', AuditLog::where('event', 'order_oversold')->sole()->meta['trigger']);

        $this->bin()->update(['is_sellable' => true]);
        $this->assertFalse($this->flagged($order));
    }

    public function test_the_order_flag_matches_the_pick_list_shortfall_with_whole_packs_per_bin()
    {
        $case = Product::factory()->withPack('Case', 6)->create(['sku' => 'WATER']);
        $this->stockIn($case, 8);
        $this->stockIn($case, 4, $this->secondBin());
        // 2 Cases = 12, and 12 are in stock: but 8 + 4 loose make one whole Case.
        $order = app(OrderService::class)->createManual($this->manager, [
            'customer_id' => Customer::factory()->create()->id, 'site_id' => $this->site()->id, 'short_ship_policy' => 'backorder',
            'lines' => [['product_id' => $case->id, 'product_unit_id' => $case->units()->where('base_qty', 6)->value('id'), 'qty' => 2]],
        ]);

        $this->assertTrue($this->flagged($order));
        $this->assertSame(6, $this->short($order, $case));
        $shortfalls = app(PickListService::class)->create($this->manager, $this->site(), [$order->id])['shortfalls'];
        $this->assertSame([['order' => $order->number, 'sku' => 'WATER', 'short' => 6]], $shortfalls);
        $this->assertSame(6, $this->short($order, $case), 'unchanged by the pick list');
    }

    public function test_a_pick_list_takes_stock_another_order_was_due_and_cancelling_it_gives_it_back()
    {
        $this->stockIn($this->milk, 2);
        $later = $this->order('om-1', [[$this->milk, 2]], '2026-12-23');
        $earlier = $this->order('om-2', [[$this->milk, 2]], '2026-12-22');
        $this->assertSame([2, 0], [$this->short($later), $this->short($earlier)], 'the earlier delivery date gets the stock, though its order is newer');
        $this->assertTrue($this->flagged($later));

        $list = app(PickListService::class)->create($this->manager, $this->site(), [$later->id])['pickList'];
        $this->assertSame([0, 2], [$this->short($later), $this->short($earlier)], 'stock on a pick list belongs to that order');
        $this->assertFalse($this->flagged($later));
        $this->assertTrue($this->flagged($earlier));
        $this->assertSame('pick_list_created', AuditLog::where('event', 'order_oversold')->where('auditable_id', $earlier->id)->sole()->meta['trigger']);

        app(PickListService::class)->cancel($list);
        $this->assertSame([2, 0], [$this->short($later), $this->short($earlier)]);
        $this->assertTrue($this->flagged($later));
        $this->assertFalse($this->flagged($earlier));
    }

    public function test_the_pick_queue_uses_the_same_rule_as_the_flags()
    {
        $this->stockIn($this->milk, 1);
        $older = $this->order('om-1', [[$this->milk, 1]], '2026-12-23');
        $newer = $this->order('om-2', [[$this->milk, 1]], '2026-12-22');

        $orders = Order::whereIn('id', [$older->id, $newer->id])->with('lines.product', 'lines.unit')->get();
        $r = app(PickListService::class)->readiness($orders, $this->site());

        $this->assertSame([$newer->id], $r['ready']->pluck('id')->all());
        $this->assertSame([$older->id], array_map(fn ($w) => $w['order']->id, $r['waiting']));
        $this->assertSame([false, true], [$this->flagged($newer), $this->flagged($older)]);
    }

    public function test_changing_a_delivery_date_moves_the_flag()
    {
        $this->stockIn($this->milk, 1);
        $a = $this->order('om-1', [[$this->milk, 1]], '2026-12-22');
        $b = $this->order('om-2', [[$this->milk, 1]], '2026-12-23');
        $this->assertSame([false, true], [$this->flagged($a), $this->flagged($b)]);

        app(OrderService::class)->changeDeliveryDate($a->fresh(), '2026-12-24', $this->manager);

        $this->assertSame([true, false], [$this->flagged($a), $this->flagged($b)]);
        $this->assertSame([1, 0], [$this->short($a), $this->short($b)]);
        $this->assertSame('delivery_date_changed', AuditLog::where('event', 'order_oversold')->where('auditable_id', $a->id)->sole()->meta['trigger']);
    }

    public function test_marked_handled_stays_handled_until_the_shortage_grows_and_resets_once_covered()
    {
        $this->stockIn($this->milk, 2);
        $order = $this->order('om-1', [[$this->milk, 5]]);
        $this->assertSame(3, $this->short($order));

        $this->actingAs($this->manager)->post(route('orders.clear-flags', $order))->assertSessionHasNoErrors();
        $line = $order->lines()->sole();
        $this->assertSame([false, 0, 3], [$this->flagged($order), $line->oversold_base, $line->oversold_handled_base]);
        $handled = AuditLog::where('event', 'order_flags_handled')->sole();
        $this->assertSame($this->manager->id, $handled->user_id);
        $this->assertSame([['line_id' => $line->id, 'sku' => 'MILK', 'short_base' => 3]], $handled->meta['handled_lines']);
        $this->actingAs($this->manager)->get(route('orders.show', $order))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('order.oversold', false)->where('order.lines.0.oversold', 0)->where('order.lines.0.handled_label', '3 each'));

        $this->stockIn($this->milk, 1); // 2 short
        app(AdjustmentService::class)->adjust($this->manager, $this->milk, $this->bin(), -1, $this->reason('LOST'), 'gone', (string) Str::uuid()); // 3 short again
        $this->assertFalse($this->flagged($order), 'no worse than when it was handled');
        $this->assertSame(0, AuditLog::where('event', 'order_oversold')->where('auditable_id', $order->id)->where('id', '>', $handled->id)->count());

        app(AdjustmentService::class)->adjust($this->manager, $this->milk, $this->bin(), -1, $this->reason('LOST'), 'gone', (string) Str::uuid()); // 4 short
        $this->assertTrue($this->flagged($order));
        $this->assertSame(4, $this->short($order));

        $this->stockIn($this->milk, 4);
        $line->refresh();
        $this->assertSame([false, 0, 0], [$this->flagged($order), $line->oversold_base, $line->oversold_handled_base]);
    }

    public function test_receiving_clears_the_flag()
    {
        $order = $this->order('om-1', [[$this->milk, 3]]);
        $this->assertTrue($this->flagged($order));

        $this->stockIn($this->milk, 3);

        $this->assertFalse($this->flagged($order));
        $this->assertSame(0, $this->short($order));
        $this->assertSame(1, AuditLog::where('event', 'order_oversold_cleared')->count());
    }

    public function test_the_dry_run_lists_unflagged_short_orders_and_changes_nothing()
    {
        $this->stockIn($this->milk, 5);
        $order = $this->order('om-1', [[$this->milk, 5]]);
        // Stock gone without a stock change event (as before this fix, or a batch expiring).
        StockBalance::where('product_id', $this->milk->id)->update(['on_hand' => 2]);
        $audits = AuditLog::count();

        $this->assertSame(0, Artisan::call('orders:recheck-oversold', ['--dry-run' => true]));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression("/{$order->number}.*2026-12-23.*would flag.*MILK/", $out);
        $this->assertStringContainsString('1 unflagged open order(s) short: would be flagged.', $out);
        $this->assertStringContainsString('Dry run: nothing changed.', $out);
        $this->assertFalse($this->flagged($order));
        $this->assertSame(0, $this->short($order));
        $this->assertSame($audits, AuditLog::count());

        Artisan::call('orders:recheck-oversold');
        $this->assertStringContainsString('1 unflagged open order(s) short: flagged.', Artisan::output());
        $this->assertTrue($this->flagged($order));
        $this->assertSame(3, $this->short($order));
    }

    public function test_a_closed_order_still_marked_oversold_is_not_shown_as_oversold()
    {
        $order = $this->order('om-1', [[$this->milk, 3]]);
        $this->channelOrder(OrderChannel::Ordermentum, 'om-1', 2, [[$this->milk, 3]], 'cancelled', date: '2026-12-23');
        $order->refresh();
        $this->assertTrue($order->oversold, 'kept as history');
        $this->assertNotNull($order->oversold_at);

        $this->actingAs($this->manager)->get(route('orders.index', ['status' => 'all']))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('orders.data.0.id', $order->id)->where('orders.data.0.oversold', false));
        $this->actingAs($this->manager)->get(route('orders.index', ['status' => 'all', 'flag' => 'oversold']))->assertInertia(fn (AssertableInertia $p) => $p
            ->has('orders.data', 0));
        $this->actingAs($this->manager)->get(route('orders.show', $order))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('order.oversold', false)->where('order.oversold_at', fn ($v) => $v !== null));
        $this->actingAs($this->manager)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('widgets.oversold', fn ($rows) => collect($rows)->doesntContain('id', $order->id)));
    }

    /** SKU 3654 on 21 Dec: stock 4; the later order for an earlier date took the stock. */
    public function test_replay_3654_the_older_order_for_a_later_date_is_the_one_flagged()
    {
        $this->stockIn($this->milk, 4);
        $so396 = $this->order('so-396', [[$this->milk, 1]], '2026-12-23');
        $so397 = $this->order('so-397', [[$this->milk, 2]], '2026-12-22');
        $so400 = $this->order('so-400', [[$this->milk, 2]], '2026-12-22');

        $this->assertSame([true, false, false], [$this->flagged($so396), $this->flagged($so397), $this->flagged($so400)]);
        $this->assertSame(1, $this->short($so396));
        $this->assertSame(0, $this->short($so400));
        $this->assertSame(0, AuditLog::where('event', 'order_oversold')->where('auditable_id', $so400->id)->count(), 'never flagged, not even for a moment');

        $this->pickAndDispatch([$so397, $so400]);

        $this->assertTrue($this->flagged($so396));
        $this->assertSame(1, $this->short($so396));
        $this->assertFalse($this->flagged($so400));
    }

    /** SKU 3710: stock 1 for three open orders, all for 23 Dec; then SO-00385 ships. */
    public function test_replay_3710_the_shortfall_falls_on_the_newest_orders_and_follows_a_dispatch()
    {
        $this->stockIn($this->milk, 1);
        $so375 = $this->order('so-375', [[$this->milk, 2]]);
        $so385 = $this->order('so-385', [[$this->milk, 1]]);
        $so396 = $this->order('so-396', [[$this->milk, 1]]);

        $this->assertSame([1, 1, 1], [$this->short($so375), $this->short($so385), $this->short($so396)], '4 wanted, 1 in stock: 3 short');
        $this->assertSame([true, true, true], [$this->flagged($so375), $this->flagged($so385), $this->flagged($so396)]);

        $this->pickAndDispatch([$so385]);

        $this->assertSame([2, 1], [$this->short($so375), $this->short($so396)]);
        $this->assertSame([true, true], [$this->flagged($so375), $this->flagged($so396)]);
        $this->assertFalse($this->flagged($so385), 'dispatched');
    }
}
