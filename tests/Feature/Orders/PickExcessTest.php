<?php

namespace Tests\Feature\Orders;

use App\Authorization\Permissions;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\AuditLog;
use App\Models\DeliveryArea;
use App\Models\DeliveryRun;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderPack;
use App\Models\OrderPackDraft;
use App\Models\PickExcessDecision;
use App\Models\PickList;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Orders\PickListService;
use App\Services\Orders\PickPackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\OrderFixtures;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/** An order line reduced or removed after picking holds its order until a person decides about the extra. */
class PickExcessTest extends TestCase
{
    use OrderFixtures, RefreshDatabase, StockFixtures;

    private User $picker;

    private Product $tea;

    private Product $jam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStockReferenceData();
        $this->picker = $this->userWithRole(Permissions::ROLE_WAREHOUSE_STAFF);
        $this->tea = Product::factory()->create(['sku' => 'TEA']);
        $this->jam = Product::factory()->create(['sku' => 'JAM']);
        $this->stockIn($this->tea, 50, $this->bin('STOCK'));
        $this->stockIn($this->jam, 50, $this->bin('STOCK'));
    }

    private function order(string $ref, int $version, array $lines): Order
    {
        return $this->channelOrder(OrderChannel::Ordermentum, $ref, $version, $lines);
    }

    /** One list for these orders, everything on it picked. */
    private function picked(Order ...$orders): PickList
    {
        $picks = app(PickListService::class);
        $list = $picks->create($this->picker, $this->site(), array_map(fn ($o) => $o->id, $orders))['pickList'];
        $picks->recordPicked($list, $list->lines()->pluck('qty_to_pick_base', 'id')->all());

        return $list;
    }

    private function dispatchList(PickList $list)
    {
        return $this->actingAs($this->picker)->from(route('pick-lists.show', $list))->post(route('pick-lists.dispatch', $list));
    }

    private function decide(PickList $list, int $lineId, string $choice, int $picked, int $needed)
    {
        return $this->actingAs($this->picker)->from(route('pick-lists.show', $list))
            ->post(route('pick-lists.excess', [$list, $lineId]), ['choice' => $choice, 'picked_base' => $picked, 'needed_base' => $needed]);
    }

    private function sold(): int
    {
        return -(int) StockMovement::where('type', 'sale')->sum('qty');
    }

    public function test_a_line_reduced_after_picking_blocks_dispatch_and_the_screen_says_why()
    {
        $order = $this->order('A', 1, [[$this->tea, 12]]);
        $list = $this->picked($order);
        $this->order('A', 2, [[$this->tea, 5]]);

        $this->dispatchList($list)->assertSessionHasErrors('pick');

        $this->assertSame(0, $this->sold());
        $this->assertSame(PickList::STATUS_OPEN, $list->fresh()->status);
        $this->assertSame(1, PickList::count(), 'Nothing to split off.');
        $this->actingAs($this->picker)->get(route('pick-lists.show', $list))->assertInertia(fn (AssertableInertia $p) => $p
            ->has('excess', 1)->where('excess.0.picked_base', 12)->where('excess.0.needed_base', 5)
            ->where('excess.0.order.number', $order->number)->where('excess.0.return_to.0.bin', 'STOCK'));
    }

    public function test_returning_the_excess_sends_only_what_the_order_needs_and_records_who_and_when()
    {
        $order = $this->order('A', 1, [[$this->tea, 12]]);
        $list = $this->picked($order);
        $this->order('A', 2, [[$this->tea, 5]]);
        $lineId = $order->lines()->value('id');
        $this->freezeSecond();

        $this->decide($list, $lineId, 'returned', 12, 5)->assertSessionHasNoErrors();
        $this->dispatchList($list)->assertSessionHasNoErrors();

        $this->assertSame(5, $this->sold());
        $this->assertSame(45, $this->balance($this->tea, $this->bin('STOCK')), 'The returned 7 never left the ledger.');
        $this->assertSame(5, $order->lines()->value('qty_dispatched_base'));
        $this->assertSame(OrderStatus::Dispatched, $order->fresh()->status);

        $d = PickExcessDecision::sole();
        $this->assertSame(['returned', 12, 5, $this->picker->id], [$d->choice, $d->picked_base, $d->needed_base, $d->decided_by]);
        $this->assertEquals([['bin' => 'STOCK', 'lot' => null, 'qty_base' => 7]], $d->bins);
        $this->assertTrue($d->created_at->equalTo(now()));
        $this->assertSame($this->picker->id, AuditLog::where('event', 'pick_excess_returned')->where('auditable_id', $order->id)->sole()->user_id);
        $this->artisan('stock:verify')->assertSuccessful();
    }

    public function test_confirming_sends_the_picked_quantity_and_records_the_choice()
    {
        $order = $this->order('A', 1, [[$this->tea, 12]]);
        $list = $this->picked($order);
        $this->order('A', 2, [[$this->tea, 5]]);

        $this->decide($list, $order->lines()->value('id'), 'sent', 12, 5)->assertSessionHasNoErrors();
        $this->dispatchList($list)->assertSessionHasNoErrors();

        $this->assertSame(12, $this->sold());
        $this->assertSame(['sent', $this->picker->id], [PickExcessDecision::sole()->choice, PickExcessDecision::sole()->decided_by]);
        $this->assertTrue(AuditLog::where('event', 'pick_excess_sent')->where('user_id', $this->picker->id)->exists());
        $this->artisan('stock:verify')->assertSuccessful();
        $this->actingAs($this->picker)->get(route('pick-lists.show', $list))->assertInertia(fn (AssertableInertia $p) => $p
            ->has('excess', 0)->has('decisions', 1)->where('decisions.0.by', $this->picker->name));
    }

    public function test_a_line_removed_after_picking_blocks_until_it_is_returned()
    {
        $order = $this->order('A', 1, [[$this->tea, 3, 'tea'], [$this->jam, 4, 'jam']]);
        $list = $this->picked($order);
        $this->order('A', 2, [[$this->tea, 3, 'tea']]);
        $jam = $order->lines()->where('line_ref', 'jam')->value('id');

        $this->dispatchList($list)->assertSessionHasErrors('pick');
        $this->decide($list, $jam, 'returned', 4, 0)->assertSessionHasNoErrors();
        $this->dispatchList($list)->assertSessionHasNoErrors();

        $this->assertSame(3, $this->sold());
        $this->assertSame(50, $this->balance($this->jam, $this->bin('STOCK')));
        $this->assertSame(OrderStatus::Dispatched, $order->fresh()->status);
    }

    public function test_an_order_whose_only_picked_line_is_returned_still_completes()
    {
        $order = $this->order('A', 1, [[$this->tea, 3, 'tea']]);
        $list = $this->picked($order);
        $this->order('A', 2, []);

        $this->decide($list, $order->lines()->value('id'), 'returned', 3, 0)->assertSessionHasNoErrors();
        $this->dispatchList($list)->assertSessionHasNoErrors();

        $this->assertSame(0, $this->sold());
        $this->assertFalse($order->fresh()->status->isActive());
    }

    public function test_other_orders_on_the_list_go_and_the_changed_one_waits_on_its_own_list()
    {
        $changed = $this->order('A', 1, [[$this->tea, 12]]);
        $fine = $this->order('B', 1, [[$this->jam, 4]]);
        $list = $this->picked($changed, $fine);
        OrderPack::create(['order_id' => $changed->id, 'pick_list_id' => $list->id, 'cartons' => 2, 'packed_by' => $this->picker->id, 'packed_at' => now()]);
        $this->order('A', 2, [[$this->tea, 5]]);

        $response = $this->dispatchList($list)->assertSessionHasNoErrors();

        $held = PickList::where('status', PickList::STATUS_OPEN)->sole();
        $response->assertRedirect(route('pick-lists.show', $held));
        $this->assertStringContainsString($changed->number, session('error'));
        $this->assertSame(PickList::STATUS_DISPATCHED, $list->fresh()->status);
        $this->assertSame(4, $this->sold());
        $this->assertSame(OrderStatus::Dispatched, $fine->fresh()->status);
        $this->assertSame(OrderStatus::Picking, $changed->fresh()->status);
        $this->assertSame(0, $changed->lines()->value('qty_dispatched_base'));
        $this->assertSame($held->id, OrderPack::where('order_id', $changed->id)->value('pick_list_id'), 'Still packed.');

        $this->decide($held, $changed->lines()->value('id'), 'sent', 12, 5)->assertSessionHasNoErrors();
        $this->dispatchList($held)->assertSessionHasNoErrors();
        $this->assertSame(16, $this->sold());
        $this->artisan('stock:verify')->assertSuccessful();
    }

    public function test_a_decision_covers_only_the_figures_it_was_made_on()
    {
        $order = $this->order('A', 1, [[$this->tea, 12]]);
        $list = $this->picked($order);
        $this->order('A', 2, [[$this->tea, 5]]);
        $lineId = $order->lines()->value('id');
        $this->decide($list, $lineId, 'sent', 12, 5)->assertSessionHasNoErrors();

        $this->order('A', 3, [[$this->tea, 2]]);
        $this->dispatchList($list)->assertSessionHasErrors('pick');
        $this->decide($list, $lineId, 'sent', 12, 5)->assertSessionHasErrors('pick'); // an old screen
        $this->assertSame(1, PickExcessDecision::count());

        $this->decide($list, $lineId, 'returned', 12, 2)->assertSessionHasNoErrors();
        $this->dispatchList($list)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->sold());
    }

    public function test_the_excess_goes_back_to_the_last_bin_first_and_unpicked_lines_are_dropped()
    {
        $shelf = Location::factory()->create(['parent_id' => $this->site()->id, 'code' => 'SHELF-9', 'sort_order' => 99]);
        $p = Product::factory()->create();
        $this->stockIn($p, 6, $this->bin('STOCK'));
        $this->stockIn($p, 6, $shelf);
        $order = $this->order('A', 1, [[$p, 10]]);
        $list = $this->picked($order);
        $this->assertSame(2, $list->lines()->count());
        [$first, $last] = $list->lines()->orderBy('id')->get()->all();
        $this->order('A', 2, [[$p, 1]]);

        $this->decide($list, $order->lines()->value('id'), 'returned', 10, 1)->assertSessionHasNoErrors();

        $this->assertNull($last->fresh());
        $this->assertSame([1, 1], [$first->fresh()->qty_to_pick_base, $first->fresh()->qty_picked_base]);
        $this->assertCount(2, PickExcessDecision::sole()->bins);

        // Reduced with one bin still to visit: once decided, nobody is sent there.
        $second = $this->order('B', 1, [[$this->tea, 5]]);
        $list2 = app(PickListService::class)->create($this->picker, $this->site(), [$second->id])['pickList'];
        $line = $list2->lines()->sole();
        $line->forceFill(['qty_to_pick_base' => 3, 'qty_picked_base' => 3])->save();
        $rest = $line->replicate(['qty_picked_base'])->fill(['qty_to_pick_base' => 2]);
        $rest->save();
        $this->order('B', 2, [[$this->tea, 1]]);
        $this->decide($list2, $second->lines()->value('id'), 'returned', 3, 1)->assertSessionHasNoErrors();
        $this->assertNull($rest->fresh());
        $this->dispatchList($list2)->assertSessionHasNoErrors();
    }

    public function test_an_unchanged_or_increased_order_dispatches_as_before()
    {
        $same = $this->order('A', 1, [[$this->tea, 3]]);
        $more = $this->order('B', 1, [[$this->jam, 3]]);
        $list = $this->picked($same, $more);
        $this->order('B', 2, [[$this->jam, 6]]);

        $this->dispatchList($list)->assertSessionHasNoErrors();

        $this->assertSame(6, $this->sold());
        $this->assertSame(1, PickList::count());
        $this->assertSame(0, PickExcessDecision::count());
    }

    public function test_only_people_who_pick_can_decide()
    {
        $order = $this->order('A', 1, [[$this->tea, 12]]);
        $list = $this->picked($order);
        $this->order('A', 2, [[$this->tea, 5]]);

        $this->actingAs($this->userWithRole(Permissions::ROLE_READ_ONLY))
            ->post(route('pick-lists.excess', [$list, $order->lines()->value('id')]), ['choice' => 'sent', 'picked_base' => 12, 'needed_base' => 5])->assertForbidden();
        $this->decide($list, $order->lines()->value('id'), 'nonsense', 12, 5)->assertSessionHasErrors('choice');
        $this->assertSame(0, PickExcessDecision::count());
    }

    public function test_run_dispatch_leaves_the_changed_order_behind_and_returning_means_packing_again()
    {
        $changed = $this->order('A', 1, [[$this->tea, 12]]);
        $fine = $this->order('B', 1, [[$this->jam, 4]]);
        $area = DeliveryArea::create(['code' => 'T1', 'name' => 'Test area', 'weekdays' => [1, 2, 3, 4, 5]]);
        $run = DeliveryRun::create(['site_id' => $this->site()->id, 'delivery_area_id' => $area->id, 'run_date' => now()->addDay()->toDateString(), 'status' => DeliveryRun::STATUS_OPEN]);
        Order::whereIn('id', [$changed->id, $fine->id])->update(['delivery_run_id' => $run->id]);
        $list = $this->picked($changed, $fine);
        $list->lines()->update(['ticked_by' => $this->picker->id, 'ticked_at' => now()]);
        foreach ([$changed, $fine] as $o) {
            app(PickPackService::class)->pack($list, $o, $this->picker, 2);
        }
        $this->order('A', 2, [[$this->tea, 5]]);
        Order::whereKey($changed->id)->update(['delivery_run_id' => $run->id]);

        $this->actingAs($this->picker)->get(route('pick.manifest', $run))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('openLists.0.held', [$changed->number])->where('openLists.0.orders', 2));
        $this->actingAs($this->picker)->post(route('pick.dispatch', $run))->assertSessionHasNoErrors();
        $this->assertStringContainsString($changed->number, session('error'));
        $this->assertSame(OrderStatus::Dispatched, $fine->fresh()->status);
        $this->assertSame(4, $this->sold());
        $this->assertSame(DeliveryRun::STATUS_OPEN, $run->fresh()->status);

        $held = $run->openPickLists()->sole();
        $this->actingAs($this->picker)->post(route('pick.dispatch', $run))->assertSessionHasErrors('pick'); // only the held one is left
        $this->actingAs($this->picker)->get(route('pick.pack', $held))->assertInertia(fn (AssertableInertia $p) => $p->has('orders.0.excess', 1));

        $this->decide($held, $changed->lines()->value('id'), 'returned', 12, 5)->assertSessionHasNoErrors();
        $this->assertFalse(OrderPack::where('order_id', $changed->id)->exists());
        $this->assertSame(2, OrderPackDraft::where('order_id', $changed->id)->value('cartons'));
        $this->actingAs($this->picker)->post(route('pick.dispatch', $run))->assertSessionHasErrors('pick'); // not packed again yet

        $held->lines()->update(['ticked_by' => $this->picker->id, 'ticked_at' => now()]);
        app(PickPackService::class)->pack($held, $changed, $this->picker, 1);
        $this->actingAs($this->picker)->post(route('pick.dispatch', $run))->assertSessionHasNoErrors();
        $this->assertSame(9, $this->sold());
        $this->assertSame(DeliveryRun::STATUS_DISPATCHED, $run->fresh()->status);
    }
}
