<?php

namespace App\Services\Orders;

use App\Events\StockChanged;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\Reservation;
use App\Services\Orders\Exceptions\InsufficientAvailability;
use Illuminate\Support\Facades\DB;

/**
 * Keeps each order line's reservation equal to its outstanding quantity
 * (ordered - dispatched - cancelled). The single invariant makes every change
 * (new order, edit, channel update, short-ship, cancel, dispatch) the same
 * operation: syncOrder().
 *
 * Increases are checked against site availability with the product rows
 * locked (SELECT ... FOR UPDATE, id order) AND with locking reads for the
 * figures themselves (the REPEATABLE READ snapshot would otherwise be stale),
 * so concurrent orders cannot both take the last unit. Lock order everywhere:
 * products, then stock balances. When $allowOversell is false a shortfall throws and
 * nothing is reserved (all-or-nothing). When true (Ordermentum, D-3) the
 * reservation is made anyway and OversoldCheck flags whichever orders end
 * up short (by delivery date, so not always this one).
 */
class ReservationService
{
    public function __construct(private AvailabilityService $availability, private OversoldCheck $oversold) {}

    /** @return bool whether it reserved beyond what was available */
    public function syncOrder(Order $order, bool $allowOversell): bool
    {
        return DB::transaction(function () use ($order, $allowOversell) {
            $order->loadMissing('site');
            $lines = $order->lines()->with(['reservation', 'product'])->get();

            $productIds = $lines->pluck('product_id')->unique()->sort()->values()->all();
            Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get(['id']);

            $deltas = [];
            foreach ($lines as $line) {
                // Non-stock-tracked lines (services) never reserve stock.
                $target = $order->status->isActive() && $line->product->is_stock_tracked ? $line->outstandingBase() : 0;
                $current = $line->reservation?->qty_base ?? 0;
                $deltas[$line->id] = ['line' => $line, 'target' => $target, 'delta' => $target - $current];
            }

            $increases = [];
            foreach ($deltas as $d) {
                if ($d['delta'] > 0) {
                    $increases[$d['line']->product_id][] = $d;
                }
            }

            $shortfalls = [];
            $oversoldProducts = [];
            foreach ($increases as $productId => $items) {
                /** @var OrderLine $first */
                $first = $items[0]['line'];
                $available = $this->availability->available($first->product, $order->site, current: true);
                $needed = array_sum(array_column($items, 'delta'));
                if ($needed > $available) {
                    $oversoldProducts[] = $first->product->sku;
                    foreach ($items as $item) {
                        $shortfalls[] = ['line_ref' => $item['line']->line_ref, 'sku' => $first->product->sku, 'requested' => $item['line']->outstandingBase(), 'available' => max(0, $available)];
                    }
                }
            }

            if ($shortfalls !== [] && ! $allowOversell) {
                throw new InsufficientAvailability($shortfalls);
            }

            $changed = [];
            foreach ($deltas as $d) {
                if ($d['delta'] === 0) {
                    continue;
                }
                Reservation::updateOrCreate(
                    ['order_line_id' => $d['line']->id],
                    ['product_id' => $d['line']->product_id, 'site_id' => $order->site_id, 'qty_base' => $d['target']],
                );
                $changed[] = $d['line']->product_id;
            }

            // Reserved beyond what's available: who is short goes by delivery date, so it may be an
            // older order with a later date, not this one. This order is settled here once it has its
            // date (a new order gets it next: OrderService settles it then); the rest follow after
            // commit, via StockChanged.
            if ($oversoldProducts !== [] && $order->delivery_date !== null) {
                $this->oversold->settle($order, 'order_reserved');
            }

            if ($changed !== []) {
                StockChanged::dispatch(array_values(array_unique($changed)));
            }

            return $oversoldProducts !== [];
        });
    }
}
