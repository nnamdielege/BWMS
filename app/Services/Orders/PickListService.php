<?php

namespace App\Services\Orders;

use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Events\OrderDispatched;
use App\Events\OversoldRecheckRequested;
use App\Models\CountTask;
use App\Models\DeliveryRun;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderPack;
use App\Models\OrderPackDraft;
use App\Models\PickExcessDecision;
use App\Models\PickList;
use App\Models\PickListLine;
use App\Models\Product;
use App\Models\User;
use App\Services\Stock\CountTaskService;
use App\Services\Stock\Exceptions\InvalidMovement;
use App\Services\Stock\FefoAllocator;
use App\Services\Stock\MovementDraft;
use App\Services\Stock\StockLedger;
use App\Support\Audit;
use App\Support\NumberSequence;
use App\Support\PackQty;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pick lists (FEFO within the site) and dispatch.
 *
 * Stock does not move until dispatch: the pick list only plans where to take
 * it from. Allocation subtracts what other open pick lists already plan to
 * take from the same bin/batch, so two pickers are never sent for the same units.
 */
class PickListService
{
    public function __construct(
        private FefoAllocator $fefo,
        private StockLedger $ledger,
        private ReservationService $reservations,
        private CountTaskService $countTasks,
        private StockQueue $queue,
        private PickExcessService $excess,
    ) {}

    /**
     * @param  list<int>  $orderIds
     * @return array{pickList: PickList, shortfalls: list<array{order: string, sku: string, short: int}>}
     */
    public function create(User $actor, Location $site, array $orderIds): array
    {
        return DB::transaction(function () use ($actor, $site, $orderIds) {
            $orders = StockQueue::sort(Order::whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->with('lines.product')->get());
            $this->assert($orders->isNotEmpty(), 'Choose at least one order.');

            foreach ($orders as $order) {
                $this->assert($order->site_id === $site->id, "{$order->number} is fulfilled from another site.");
                $this->assert(in_array($order->status, [OrderStatus::Open, OrderStatus::PartiallyDispatched], true), "{$order->number} is {$order->status->label()}.");
                $this->assert(! $order->payment_hold, "{$order->number} is waiting for payment. Release it to pick first.");
            }

            $days = $orders->map(fn (Order $o) => $o->delivery_date?->toDateString() ?? 'no date')->unique();
            $this->assert($days->count() === 1, 'A pick list covers one delivery day. These orders are for '.$days->sort()->implode(', ').'.');

            $pickList = PickList::create(['number' => NumberSequence::next('pick_list', 'PK'), 'site_id' => $site->id, 'status' => PickList::STATUS_OPEN, 'created_by' => $actor->id]);
            $allocated = $this->queue->openAllocations($site);
            $shortfalls = [];

            foreach ($orders as $order) {
                foreach ($order->lines as $line) {
                    $short = $this->allocateLine($pickList, $line, $line->outstandingBase(), $allocated);
                    if ($short > 0) {
                        $shortfalls[] = ['order' => $order->number, 'sku' => $line->product->sku, 'short' => $short];
                    }
                }
                $order->forceFill(['status' => OrderStatus::Picking])->save();
            }

            $this->assert($pickList->lines()->where('no_stock', false)->exists(), 'Nothing can be picked: no sellable stock for these orders at this site.');

            $runs = $orders->pluck('delivery_run_id')->unique();
            if ($runs->count() === 1 && $runs->first() !== null) {
                $pickList->forceFill(['delivery_run_id' => $runs->first()])->save();
            }
            // Stock this list plans now belongs to its orders: other orders may be short now.
            OversoldRecheckRequested::dispatch($this->productIds($pickList), 'pick_list_created');

            return ['pickList' => $pickList, 'shortfalls' => $shortfalls];
        });
    }

    /**
     * Put $need of one order line on the list, FEFO, around what open lists already plan
     * to take. What can't be found goes on as a no-stock line for the picker to confirm short.
     *
     * @param  array<int, array<string, int>>  $allocated  updated in place
     * @return int the shortfall
     */
    private function allocateLine(PickList $pickList, OrderLine $line, int $need, array &$allocated): int
    {
        $need = $line->product->is_stock_tracked ? $need : 0; // services are not picked
        if ($need <= 0) {
            return 0;
        }
        $result = $this->fefo->allocate($line->product, $need, $pickList->site, $allocated[$line->product_id] ?? [], $line->base_qty_per_unit);
        foreach ($result['lines'] as $alloc) {
            $b = $alloc['balance'];
            $pickList->lines()->create([
                'order_line_id' => $line->id, 'product_id' => $line->product_id, 'location_id' => $b->location_id,
                'batch_id' => $b->batch_id, 'batch_key' => $b->batch_key, 'qty_to_pick_base' => $alloc['qty'],
            ]);
            $key = "{$b->location_id}-{$b->batch_key}";
            $allocated[$line->product_id][$key] = ($allocated[$line->product_id][$key] ?? 0) + $alloc['qty'];
        }
        if ($result['shortfall'] > 0) {
            // On the list with no bin, so the picker sees it and confirms it short.
            $pickList->lines()->create([
                'order_line_id' => $line->id, 'product_id' => $line->product_id, 'no_stock' => true, 'qty_to_pick_base' => $result['shortfall'],
            ]);
        }

        return $result['shortfall'];
    }

    /**
     * Takes $qty of an order line off the open pick list it's on, when part of it is
     * substituted or cancelled: the short pick being dealt with first, then lines with no
     * stock, then shorts already counted, then lines not picked yet. Goods already picked
     * stay. Returns that list, or null when the line isn't on one.
     */
    public function takeOff(Order $order, OrderLine $line, int $qty, ?PickListLine $shortLine = null): ?PickList
    {
        $lines = PickListLine::where('order_line_id', $line->id)->whereHas('pickList', fn ($q) => $q->where('status', PickList::STATUS_OPEN))
            ->lockForUpdate()->with('pickList')->get();
        if ($shortLine) {
            $this->assert($lines->contains('id', $shortLine->id), 'That pick line is not for this order line, or its list is closed.');
        }
        if ($lines->isEmpty()) {
            return null;
        }
        $pickList = $lines->first()->pickList;
        $this->assert(! OrderPack::where('pick_list_id', $pickList->id)->where('order_id', $order->id)->exists(), "{$order->number} is already packed on {$pickList->number}.");

        // Anything of the line not planned on the list (normally nothing) goes first.
        $left = max(0, $qty - max(0, $line->outstandingBase() - (int) $lines->sum('qty_to_pick_base')));
        $ordered = $lines->sortBy(fn (PickListLine $l) => [
            $l->id === $shortLine?->id ? 0 : 1,
            $l->no_stock ? 0 : 1,
            $l->qty_picked_base !== null ? 0 : 1,
            -$l->id,
        ]);
        $room = $ordered->sum(fn (PickListLine $l) => $l->qty_to_pick_base - ($l->no_stock ? 0 : (int) $l->qty_picked_base));
        $line->loadMissing(['unit', 'product']);
        $this->assert($room >= $left, 'Only '.$this->shortLabel($line, $room)." of this line is still short or unpicked on {$pickList->number}; the rest has been picked.");

        foreach ($ordered as $l) {
            if ($left <= 0) {
                break;
            }
            $picked = $l->no_stock ? 0 : (int) $l->qty_picked_base;
            $take = min($left, $l->qty_to_pick_base - $picked);
            if ($take <= 0) {
                continue;
            }
            $left -= $take;
            $remaining = $l->qty_to_pick_base - $take;
            if ($remaining === 0) {
                $l->delete();
            } else {
                $l->forceFill(['qty_to_pick_base' => $remaining])->save();
            }
        }

        return $pickList;
    }

    /**
     * A line added to an order already on this open list (a substitute): allocated the same
     * way, around every open list's plans. @return int the shortfall
     */
    public function addLine(PickList $pickList, OrderLine $line): int
    {
        $this->assert($pickList->isOpen(), "{$pickList->number} is {$pickList->status}.");
        $pickList->loadMissing('site');
        $allocated = $this->queue->openAllocations($pickList->site);

        return $this->allocateLine($pickList, $line->loadMissing('product'), $line->outstandingBase(), $allocated);
    }

    /**
     * Which orders have something to pick right now, by the same rule as the oversold
     * flags (StockQueue): stock on open lists stays with their orders, the rest goes by
     * delivery date, then oldest order, across every open order at the site, not only
     * these. The rest wait for stock, with the lines they're short of.
     *
     * @return array{ready: Collection<int, Order>, waiting: list<array{order: Order, lines: list<array{sku: string, name: string, short: string}>}>}
     */
    public function readiness(Collection $orders, Location $site): array
    {
        $queues = [];
        $ready = collect();
        $waiting = [];

        foreach (StockQueue::sort($orders) as $order) {
            $found = false;
            $short = [];
            foreach ($order->lines as $line) {
                $need = $line->product->is_stock_tracked ? $line->outstandingBase() : 0;
                if ($need <= 0) {
                    continue;
                }
                $queues[$line->product_id] ??= $this->queue->lines($line->product_id, $site);
                // A line holding no stock (none reserved) gets nothing.
                $row = $queues[$line->product_id][$line->id] ?? ['got' => 0, 'short' => $need];
                $found = $found || $row['got'] > 0;
                if ($row['short'] > 0) {
                    $short[] = ['sku' => $line->product->sku, 'name' => $line->product->name, 'short' => $this->shortLabel($line, $row['short'])];
                }
            }
            if ($found) {
                $ready->push($order);
            } elseif ($short !== []) {
                $waiting[] = ['order' => $order, 'lines' => $short];
            }
        }

        return ['ready' => $ready, 'waiting' => $waiting];
    }

    private function shortLabel(OrderLine $line, int $base): string
    {
        return PackQty::label($base, $line->base_qty_per_unit, $line->unit->name, $line->product->base_unit);
    }

    /** @param  array<int, int>  $picked  pick_list_line_id => qty picked */
    public function recordPicked(PickList $pickList, array $picked): void
    {
        $this->assert($pickList->isOpen(), "{$pickList->number} is {$pickList->status}.");
        foreach ($pickList->lines()->whereIn('id', array_keys($picked))->get() as $line) {
            $qty = (int) $picked[$line->id];
            $this->assert(! $line->no_stock || $qty === 0, 'That line has no stock to pick.');
            $this->assert($qty >= 0 && $qty <= $line->qty_to_pick_base, "Picked quantity must be between 0 and {$line->qty_to_pick_base}.");
            $line->forceFill(['qty_picked_base' => $qty])->save();
        }
    }

    /**
     * Post `sale` movements for everything picked, consume reservations and
     * update orders. Unpicked remainder follows each order's short-ship policy:
     * backorder (stays reserved) or cancel (released).
     *
     * An order with a line reduced or removed after picking is held back until a person
     * decides (PickExcessService). The list's other orders go: the held ones move to an open
     * list of their own, returned as the `heldList` relation.
     */
    public function dispatch(PickList $pickList, User $actor): PickList
    {
        $orderIds = $this->orderIds($pickList); // read before the transaction, so its reads below start after the locks

        return DB::transaction(function () use ($pickList, $actor, $orderIds) {
            $pickList = PickList::lockForUpdate()->findOrFail($pickList->id);
            if ($pickList->status === PickList::STATUS_DISPATCHED) {
                return $pickList; // double submit
            }
            $this->assert($pickList->isOpen(), "{$pickList->number} is {$pickList->status}.");
            // A channel changing one of these orders now waits until this dispatch is done, or was done before the check below.
            Order::whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get(['id']);

            $this->assert($pickList->lines()->whereNull('qty_picked_base')->doesntExist(), 'Confirm the picked quantity on every line first.');
            $heldList = $this->splitHeld($pickList);
            $lines = $pickList->lines()->with(['orderLine.order', 'product', 'location', 'batch'])->get();

            // Lock order: products before stock balances (same as reservations and receiving).
            Product::whereIn('id', $lines->pluck('product_id')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get(['id']);

            $drafts = [];
            foreach ($lines->where('qty_picked_base', '>', 0) as $line) {
                $drafts[] = new MovementDraft(
                    product: $line->product,
                    location: $line->location,
                    qty: -$line->qty_picked_base,
                    type: MovementType::Sale,
                    idempotencyKey: "disp:{$line->id}",
                    batch: $line->batch,
                    sourceType: 'order',
                    sourceId: $line->orderLine->order_id,
                    // Cost of the goods as they left, for margin reports; later receipts move avg_cost.
                    unitCost: (string) $line->product->avg_cost,
                    note: $line->orderLine->order->number,
                    // Goods physically left; a ledger shortfall is a count problem to fix, not a reason to stop the truck.
                    allowNegative: true,
                );
                $line->orderLine->increment('qty_dispatched_base', $line->qty_picked_base);
            }
            if ($drafts !== []) {
                $this->ledger->post($drafts, $actor);
            }

            $orders = Order::whereIn('id', $lines->pluck('orderLine.order_id')->unique())->with('lines.product')->get();
            foreach ($orders as $order) {
                // Non-stock-tracked lines (services) go out with the goods: complete them, no movement.
                foreach ($order->lines->filter(fn ($l) => ! $l->product->is_stock_tracked && $l->outstandingBase() > 0) as $l) {
                    $l->forceFill(['qty_dispatched_base' => $l->qty_dispatched_base + $l->outstandingBase()])->save();
                }
                if ($order->short_ship_policy === 'cancel') {
                    foreach ($order->lines as $l) {
                        $l->forceFill(['qty_cancelled_base' => $l->qty_cancelled_base + $l->outstandingBase()])->save();
                    }
                }
                $outstanding = $order->lines->sum(fn ($l) => $l->fresh()->outstandingBase());
                $order->forceFill(['status' => $outstanding > 0 ? OrderStatus::PartiallyDispatched : OrderStatus::Dispatched])->save();
                $this->reservations->syncOrder($order, true);
            }

            $pickList->forceFill(['status' => PickList::STATUS_DISPATCHED, 'dispatched_by' => $actor->id, 'dispatched_at' => now()])->save();
            $this->closeFinishedRuns($orders);
            $this->flagNegativeBins($pickList, $lines);
            OrderDispatched::dispatch($pickList->id, $orders->pluck('id')->all());

            return $pickList->setRelation('heldList', $heldList);
        });
    }

    /** Moves orders waiting for a decision to an open list of their own. Refuses when that's every order here. */
    private function splitHeld(PickList $pickList): ?PickList
    {
        $held = $this->excess->heldOrders($pickList);
        if ($held->isEmpty()) {
            return null;
        }
        $numbers = $held->values()->implode(', ');
        $this->assert($this->orderIds($pickList)->diff($held->keys())->isNotEmpty(),
            "{$numbers}: changed after picking. On {$pickList->number}, choose to return the extra to its bin or to send it, then dispatch.");

        $new = PickList::create(['number' => NumberSequence::next('pick_list', 'PK'), 'site_id' => $pickList->site_id, 'status' => PickList::STATUS_OPEN, 'created_by' => $pickList->created_by]);
        $new->forceFill(['delivery_run_id' => $pickList->delivery_run_id, 'claimed_by' => $pickList->claimed_by, 'claimed_at' => $pickList->claimed_at])->save();
        $lineIds = OrderLine::whereIn('order_id', $held->keys())->pluck('id');
        PickListLine::where('pick_list_id', $pickList->id)->whereIn('order_line_id', $lineIds)->update(['pick_list_id' => $new->id]);
        PickExcessDecision::where('pick_list_id', $pickList->id)->whereIn('order_line_id', $lineIds)->update(['pick_list_id' => $new->id]);
        OrderPack::where('pick_list_id', $pickList->id)->whereIn('order_id', $held->keys())->update(['pick_list_id' => $new->id]);
        OrderPackDraft::where('pick_list_id', $pickList->id)->whereIn('order_id', $held->keys())->update(['pick_list_id' => $new->id]);
        Audit::record('pick_list_split', $new, meta: ['from' => $pickList->number, 'held_orders' => $held->values()->all()]);

        return $new;
    }

    /** @return Collection<int, int> the orders on a pick list */
    public function orderIds(PickList $pickList): Collection
    {
        return $pickList->lines()->join('order_lines', 'order_lines.id', '=', 'pick_list_lines.order_line_id')->distinct()->pluck('order_lines.order_id');
    }

    /** A run is done when nothing on it is left to go, by whichever screen dispatched it. */
    private function closeFinishedRuns($orders): void
    {
        foreach (DeliveryRun::whereIn('id', $orders->pluck('delivery_run_id')->filter()->unique())->where('status', DeliveryRun::STATUS_OPEN)->get() as $run) {
            if (! $run->orders()->whereIn('status', [OrderStatus::Open, OrderStatus::Picking, OrderStatus::PartiallyDispatched])->exists()) {
                $run->forceFill(['status' => DeliveryRun::STATUS_DISPATCHED, 'dispatched_at' => now()])->save();
            }
        }
    }

    public function cancel(PickList $pickList): PickList
    {
        return DB::transaction(function () use ($pickList) {
            $pickList = PickList::lockForUpdate()->findOrFail($pickList->id);
            $this->assert($pickList->isOpen(), "{$pickList->number} is {$pickList->status}.");

            $orderIds = $pickList->lines()->join('order_lines', 'order_lines.id', '=', 'pick_list_lines.order_line_id')->distinct()->pluck('order_lines.order_id');
            $productIds = $this->productIds($pickList);
            $pickList->forceFill(['status' => PickList::STATUS_CANCELLED])->save();
            OversoldRecheckRequested::dispatch($productIds, 'pick_list_cancelled');
            foreach (Order::whereIn('id', $orderIds)->with('lines')->get() as $order) {
                if ($order->status === OrderStatus::Picking) {
                    $dispatched = $order->lines->sum('qty_dispatched_base') > 0;
                    $order->forceFill(['status' => $dispatched ? OrderStatus::PartiallyDispatched : OrderStatus::Open])->save();
                }
            }

            return $pickList;
        });
    }

    /** @return list<int> the products on a pick list */
    private function productIds(PickList $pickList): array
    {
        return $pickList->lines()->distinct()->pluck('product_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Dispatch is never blocked; a bin it took below zero is logged and gets a count task. */
    private function flagNegativeBins(PickList $pickList, $lines): void
    {
        foreach ($lines->where('no_stock', false) as $line) {
            $onHand = (int) DB::table('stock_balances')->where('product_id', $line->product_id)
                ->where('location_id', $line->location_id)->where('batch_key', $line->batch_key)->value('on_hand');
            if ($onHand < 0) {
                Log::warning('Dispatch took a bin negative; count it', ['sku' => $line->product->sku, 'bin' => $line->location->path(), 'on_hand' => $onHand]);
                Audit::record('dispatch_negative_bin', $line->product, meta: ['bin' => $line->location->path(), 'on_hand' => $onHand, 'pick_list' => $pickList->number]);
                $this->countTasks->raise($line->location, $line->product, CountTask::REASON_NEGATIVE_AFTER_DISPATCH, 'pick_list', $pickList->id, $onHand);
            }
        }
    }

    private function assert(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new InvalidMovement($message);
        }
    }
}
