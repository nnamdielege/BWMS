<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderPack;
use App\Models\OrderPackDraft;
use App\Models\PickExcessDecision;
use App\Models\PickList;
use App\Models\PickListLine;
use App\Models\User;
use App\Services\Stock\Exceptions\InvalidMovement;
use App\Support\Audit;
use App\Support\PackQty;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A channel can reduce or remove an order line after it was picked. The pick list still
 * holds what was picked, so dispatch would send too much. Such an order is held back until
 * a person either:
 *  - returns the excess to its bin: the picked quantity drops to what the order needs. No
 *    stock movement, because picked stock hasn't left its bin in the ledger yet; or
 *  - confirms sending what was picked.
 *
 * Confirming holds only for the figures it was made on: if the order or the picked
 * quantity changes again, a person is asked again.
 */
class PickExcessService
{
    /**
     * Lines on this list picked for more than their order still needs, undecided.
     *
     * @return Collection<int, array{line: OrderLine, picks: Collection<int, PickListLine>, picked: int, needed: int}> by order line id
     */
    public function held(PickList $pickList): Collection
    {
        $sent = PickExcessDecision::where('pick_list_id', $pickList->id)->where('choice', PickExcessDecision::SENT)->get()->groupBy('order_line_id');

        return PickListLine::where('pick_list_id', $pickList->id)->where('qty_picked_base', '>', 0)
            ->with(['orderLine.order.customer:id,name', 'orderLine.unit:id,name', 'orderLine.product:id,sku,name,base_unit', 'location', 'batch'])
            ->orderBy('id')->get()->groupBy('order_line_id')
            ->map(fn (Collection $picks) => [
                'line' => $picks->first()->orderLine,
                'picks' => $picks,
                'picked' => (int) $picks->sum('qty_picked_base'),
                'needed' => $picks->first()->orderLine->outstandingBase(),
            ])
            ->filter(fn (array $r, $lineId) => $r['picked'] > $r['needed']
                && ! ($sent[$lineId] ?? collect())->contains(fn (PickExcessDecision $d) => $d->picked_base === $r['picked'] && $d->needed_base === $r['needed']));
    }

    /** @return Collection<int, string> order id => number, of the orders held back on this list */
    public function heldOrders(PickList $pickList): Collection
    {
        return $this->held($pickList)->mapWithKeys(fn (array $r) => [$r['line']->order_id => $r['line']->order->number]);
    }

    /** What the screens show for each held line. @return list<array<string, mixed>> */
    public function rows(PickList $pickList): array
    {
        if (! $pickList->isOpen()) {
            return [];
        }

        return $this->held($pickList)->map(function (array $r) {
            $label = fn (int $base) => $this->label($r['line'], $base);

            return [
                'order_line_id' => $r['line']->id,
                'order' => ['id' => $r['line']->order_id, 'number' => $r['line']->order->number, 'customer' => $r['line']->order->customer?->name],
                'sku' => $r['line']->product->sku,
                'name' => $r['line']->product->name,
                'picked_base' => $r['picked'],
                'needed_base' => $r['needed'],
                'picked' => $label($r['picked']),
                'needed' => $label($r['needed']),
                'excess' => $label($r['picked'] - $r['needed']),
                'return_to' => array_map(fn (array $b) => ['bin' => $b['bin'], 'lot' => $b['lot'], 'qty' => $label($b['qty_base'])],
                    array_column($this->returnPlan($r['picks'], $r['picked'] - $r['needed']), 'bin')),
            ];
        })->values()->all();
    }

    /** Decisions already made on this list, for its page. @return list<array<string, mixed>> */
    public function decisions(PickList $pickList): array
    {
        return PickExcessDecision::where('pick_list_id', $pickList->id)->with(['decider:id,name', 'orderLine.order:id,number', 'orderLine.unit:id,name', 'orderLine.product:id,sku,name,base_unit'])
            ->orderBy('id')->get()->map(fn (PickExcessDecision $d) => [
                'id' => $d->id,
                'order' => $d->orderLine->order->number,
                'sku' => $d->orderLine->product->sku,
                'choice' => $d->choice,
                'picked' => $this->label($d->orderLine, $d->picked_base),
                'needed' => $this->label($d->orderLine, $d->needed_base),
                'excess' => $this->label($d->orderLine, $d->picked_base - $d->needed_base),
                'bins' => collect($d->bins ?? [])->pluck('bin')->implode(', '),
                'by' => $d->decider?->name,
                'at' => $d->created_at->toIso8601String(),
            ])->all();
    }

    /** $seenPicked and $seenNeeded: the figures on the person's screen, so nobody decides on old ones. */
    public function decide(PickList $pickList, OrderLine $line, string $choice, int $seenPicked, int $seenNeeded, User $actor): void
    {
        DB::transaction(function () use ($pickList, $line, $choice, $seenPicked, $seenNeeded, $actor) {
            // Same order as dispatch: pick list, then order. A channel's change waits for the order.
            $pickList = PickList::lockForUpdate()->findOrFail($pickList->id);
            $order = Order::lockForUpdate()->findOrFail($line->order_id);
            $this->assert($pickList->isOpen(), "{$pickList->number} is {$pickList->status}.");
            $held = $this->held($pickList)->get($line->id);
            $this->assert($held !== null, 'Nothing to decide for that line any more.');
            $this->assert($held['picked'] === $seenPicked && $held['needed'] === $seenNeeded, "{$order->number} has changed again. Check the new quantities.");

            // Enough is picked already: nobody needs to fetch the rest of this line.
            PickListLine::where('pick_list_id', $pickList->id)->where('order_line_id', $line->id)->whereNull('qty_picked_base')->delete();
            $bins = $choice === PickExcessDecision::RETURNED ? $this->takeBack($pickList, $order, $held, $actor) : null;

            PickExcessDecision::create([
                'pick_list_id' => $pickList->id, 'order_line_id' => $line->id, 'choice' => $choice,
                'picked_base' => $held['picked'], 'needed_base' => $held['needed'], 'bins' => $bins, 'decided_by' => $actor->id,
            ]);
            Audit::record("pick_excess_{$choice}", $order, meta: [
                'pick_list' => $pickList->number, 'line_ref' => $held['line']->line_ref, 'sku' => $held['line']->product->sku,
                'picked' => $this->label($held['line'], $held['picked']), 'needed' => $this->label($held['line'], $held['needed']),
                'excess' => $this->label($held['line'], $held['picked'] - $held['needed']), 'bins' => $bins,
            ], userId: $actor->id);
        });
    }

    /** @return list<array{bin: string, lot: ?string, qty_base: int}> */
    private function takeBack(PickList $pickList, Order $order, array $held, User $actor): array
    {
        $plan = $this->returnPlan($held['picks'], $held['picked'] - $held['needed']);
        foreach ($plan as ['pick' => $pick, 'bin' => $bin]) {
            $left = $pick->qty_picked_base - $bin['qty_base'];
            $othersOfOrder = PickListLine::where('pick_list_id', $pickList->id)->whereKeyNot($pick->id)
                ->whereIn('order_line_id', $order->lines()->select('id'))->exists();
            if ($left === 0 && $othersOfOrder) {
                $pick->delete();
            } else {
                // The order's last line stays, at 0, so dispatch still completes the order.
                $pick->forceFill(['qty_to_pick_base' => $left, 'qty_picked_base' => $left])->save();
            }
        }

        // Goods came out of the cartons, so the order is packed again. The carton count is kept as a start.
        if ($pack = OrderPack::where('pick_list_id', $pickList->id)->where('order_id', $order->id)->first()) {
            OrderPackDraft::updateOrCreate(['order_id' => $order->id, 'pick_list_id' => $pickList->id], ['cartons' => $pack->cartons, 'updated_by' => $actor->id]);
            $pack->delete();
        }

        return array_column($plan, 'bin');
    }

    /**
     * Which bins the excess goes back to: the last allocated (latest best-before) first.
     *
     * @param  Collection<int, PickListLine>  $picks
     * @return list<array{pick: PickListLine, bin: array{bin: string, lot: ?string, qty_base: int}}>
     */
    private function returnPlan(Collection $picks, int $excess): array
    {
        $plan = [];
        foreach ($picks->sortByDesc('id') as $pick) {
            $take = min($excess, $pick->qty_picked_base);
            if ($take > 0) {
                $plan[] = ['pick' => $pick, 'bin' => ['bin' => $pick->location->code, 'lot' => $pick->batch?->lot_code, 'qty_base' => $take]];
                $excess -= $take;
            }
        }

        return $plan;
    }

    private function label(OrderLine $line, int $base): string
    {
        return PackQty::label($base, $line->base_qty_per_unit, $line->unit->name, $line->product->base_unit);
    }

    private function assert(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new InvalidMovement($message);
        }
    }
}
