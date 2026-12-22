<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\Location;
use App\Models\Order;
use App\Models\PickList;
use App\Models\PickListLine;
use App\Models\Product;
use App\Models\Reservation;
use App\Services\Stock\FefoAllocator;
use Illuminate\Support\Collection;

/**
 * Which open orders a product's stock at a site goes to: the one rule behind the
 * oversold flags (OversoldCheck) and the pick queue (PickListService::readiness).
 *
 * Stock already planned on an open pick list belongs to that order. The rest goes by
 * delivery date, earliest first, then the oldest order; orders with no date come last.
 * So a shortfall falls on the latest delivery date first, then the newest order. Each
 * line takes stock the way PickListService::create would (FefoAllocator: sellable bins,
 * no expired batches, whole packs per bin), so a line in Cases can be short while the
 * total looks enough, and the flag says so before the pick list does.
 */
class StockQueue
{
    public function __construct(private FefoAllocator $fefo) {}

    /**
     * Every active line holding stock of the product at the site, in queue order.
     *
     * @return array<int, array{need: int, planned: int, got: int, short: int}> line id => base units
     */
    public function lines(int $productId, Location $site): array
    {
        $product = Product::findOrFail($productId);
        $holds = Reservation::query()
            ->join('order_lines', 'order_lines.id', '=', 'reservations.order_line_id')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('reservations.product_id', $productId)->where('reservations.site_id', $site->id)
            ->where('reservations.qty_base', '>', 0)
            ->whereIn('orders.status', OrderStatus::activeValues())
            ->orderByRaw('orders.delivery_date IS NULL')->orderBy('orders.delivery_date')->orderBy('orders.id')->orderBy('order_lines.id')
            ->toBase()->get(['order_lines.id as line_id', 'reservations.qty_base as qty', 'order_lines.base_qty_per_unit as pack']);

        $planned = PickListLine::query()->where('product_id', $productId)->where('no_stock', false)
            ->whereIn('order_line_id', $holds->pluck('line_id'))
            ->whereHas('pickList', fn ($q) => $q->where('status', PickList::STATUS_OPEN)->where('site_id', $site->id))
            ->groupBy('order_line_id')->selectRaw('order_line_id, SUM(qty_to_pick_base) as qty')->pluck('qty', 'order_line_id');

        $allocated = $this->openAllocations($site, [$productId])[$productId] ?? [];
        $out = [];
        foreach ($holds as $hold) {
            $qty = (int) $hold->qty;
            $mine = min($qty, (int) ($planned[$hold->line_id] ?? 0));
            $need = $qty - $mine;
            $got = $mine;
            $short = 0;
            if ($need > 0) {
                $result = $this->fefo->allocate($product, $need, $site, $allocated, (int) $hold->pack);
                foreach ($result['lines'] as $alloc) {
                    $key = "{$alloc['balance']->location_id}-{$alloc['balance']->batch_key}";
                    $allocated[$key] = ($allocated[$key] ?? 0) + $alloc['qty'];
                    $got += $alloc['qty'];
                }
                $short = $result['shortfall'];
            }
            $out[(int) $hold->line_id] = ['need' => $qty, 'planned' => $mine, 'got' => $got, 'short' => $short];
        }

        return $out;
    }

    /**
     * What open pick lists at the site already plan to take, per bin and batch.
     *
     * @param  list<int>|null  $productIds
     * @return array<int, array<string, int>> product_id => ["{location}-{batch_key}" => qty]
     */
    public function openAllocations(Location $site, ?array $productIds = null): array
    {
        $out = [];
        PickListLine::query()->where('no_stock', false)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->whereHas('pickList', fn ($q) => $q->where('status', PickList::STATUS_OPEN)->where('site_id', $site->id))
            ->get(['product_id', 'location_id', 'batch_key', 'qty_to_pick_base'])
            ->each(function ($l) use (&$out) {
                $key = "{$l->location_id}-{$l->batch_key}";
                $out[$l->product_id][$key] = ($out[$l->product_id][$key] ?? 0) + $l->qty_to_pick_base;
            });

        return $out;
    }

    /**
     * Orders in queue order: delivery date, earliest first (no date last), then oldest.
     *
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, Order>
     */
    public static function sort(Collection $orders): Collection
    {
        return $orders->sortBy(fn (Order $o) => sprintf('%d|%s|%012d', $o->delivery_date ? 0 : 1, $o->delivery_date?->toDateString() ?? '', $o->id))->values();
    }
}
