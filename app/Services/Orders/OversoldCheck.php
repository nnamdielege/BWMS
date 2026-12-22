<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Events\OrderOversold;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderLine;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the oversold flags right: each line's short quantity (order_lines.oversold_base)
 * and the order's flag. They follow stock both ways: an open order that becomes short
 * (an order with an earlier delivery date, a stocktake, adjustment, write-off, a batch
 * expiring, a bin taken out of selling, a pick list) is flagged with an audit entry, and
 * one that stock covers again is cleared.
 *
 * Who is short is StockQueue's rule: stock on an open pick list belongs to that order,
 * the rest goes by delivery date, then oldest order, so the shortfall falls on the latest
 * delivery date first, then the newest order.
 *
 * "Mark flags handled" (markHandled) stores how short each line was then
 * (oversold_handled_base); the line is flagged again only if the shortage grows beyond
 * it, and the stored figure resets once stock covers the line.
 */
class OversoldCheck
{
    /** @var array<string, array<int, array{need: int, planned: int, got: int, short: int}>> per "{product}-{site}", for one pass */
    private array $queues = [];

    public function __construct(private StockQueue $queue) {}

    /**
     * Rechecks every open order holding stock of these products, flagged or not, and any
     * order still carrying a line flag.
     *
     * @param  list<int>|null  $productIds  null for all
     * @return list<array{order: Order, was: bool, now: bool, result: string, short: list<string>}> orders flagged before or after
     */
    public function recheck(?array $productIds = null, bool $dryRun = false, string $trigger = 'stock_changed'): array
    {
        $this->queues = [];
        $active = OrderStatus::activeValues();
        $orders = Order::query()
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->whereIn('status', $active)->where(fn ($x) => $x->where('oversold', true)
                    ->orWhereHas('lines.reservation', fn ($r) => $r->where('qty_base', '>', 0))))
                ->orWhereHas('lines', fn ($l) => $l->where('oversold_base', '>', 0)->orWhere('oversold_handled_base', '>', 0)))
            ->when($productIds !== null, fn ($q) => $q->whereHas('lines', fn ($l) => $l->whereIn('product_id', $productIds)))
            ->orderBy('id')
            ->get();

        $results = [];
        foreach ($orders as $order) {
            $r = $this->refreshOne($order, $trigger, $dryRun);
            if ($r['was'] || $r['now']) {
                $results[] = $r;
            }
        }
        $this->queues = [];

        return $results;
    }

    /**
     * Brings one order's flags up to date.
     *
     * @return array{order: Order, was: bool, now: bool, result: string, short: list<string>}
     */
    public function refresh(Order $order, string $trigger, bool $dryRun = false): array
    {
        $this->queues = [];
        try {
            return $this->refreshOne($order, $trigger, $dryRun);
        } finally {
            $this->queues = [];
        }
    }

    /** refresh(), and the result put on this instance too (the caller's copy of the order). */
    public function settle(Order $order, string $trigger): void
    {
        $fresh = $this->refresh($order, $trigger)['order'];
        $order->forceFill(['oversold' => $fresh->oversold, 'oversold_at' => $fresh->oversold_at])->syncOriginalAttributes(['oversold', 'oversold_at']);
    }

    /**
     * "Mark flags handled": clears the order's flags and remembers how short each line is
     * now, so it isn't flagged again unless the shortage grows.
     */
    public function markHandled(Order $order): Order
    {
        $this->queues = [];

        return DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $short = $order->status->isActive() ? $this->lineShortfalls($order) : [];
            $handled = [];
            foreach ($order->lines()->with('product:id,sku')->get() as $line) {
                $now = $short[$line->id] ?? 0;
                if ($now > 0) {
                    $handled[] = ['line_id' => $line->id, 'sku' => $line->product->sku, 'short_base' => $now];
                }
                if ($line->oversold_base !== 0 || $line->oversold_handled_base !== $now) {
                    $line->forceFill(['oversold_base' => 0, 'oversold_handled_base' => $now])->save();
                }
            }
            $was = ['oversold' => $order->oversold, 'needs_review' => $order->needs_review];
            $order->forceFill(['oversold' => false, 'needs_review' => false])->save();
            Audit::record('order_flags_handled', $order, old: $was, new: ['oversold' => false, 'needs_review' => false], meta: ['handled_lines' => $handled]);
            $this->queues = [];

            return $order;
        });
    }

    /** SKUs of the order short at its site, handled or not. @return list<string> */
    public function shortSkus(Order $order): array
    {
        return $this->skus(array_keys(array_filter($this->lineShortfalls($order))));
    }

    /** Base units short per line of this order. @return array<int, int> line id => short */
    public function lineShortfalls(Order $order): array
    {
        $order->loadMissing('site');
        $lines = $order->lines()->get(['id', 'product_id']);
        $out = [];
        foreach ($lines->pluck('product_id')->unique() as $productId) {
            $queue = $this->queueFor((int) $productId, $order->site);
            foreach ($lines->where('product_id', $productId) as $line) {
                if (($queue[$line->id]['short'] ?? 0) > 0) {
                    $out[$line->id] = $queue[$line->id]['short'];
                }
            }
        }

        return $out;
    }

    /** @return array{order: Order, was: bool, now: bool, result: string, short: list<string>} */
    private function refreshOne(Order $order, string $trigger, bool $dryRun): array
    {
        $work = function () use ($order, $trigger, $dryRun) {
            $order = $dryRun ? Order::findOrFail($order->id) : Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $active = $order->status->isActive();
            $short = $active ? $this->lineShortfalls($order) : [];

            $flagged = [];
            foreach ($order->lines()->with('product:id,sku')->get() as $line) {
                $now = $short[$line->id] ?? 0;
                $handled = $now === 0 ? 0 : $line->oversold_handled_base;
                $shown = $now > $handled ? $now : 0;
                if ($shown > 0) {
                    $flagged[$line->id] = ['line_id' => $line->id, 'sku' => $line->product->sku, 'short_base' => $shown];
                }
                if ($dryRun || ($shown === $line->oversold_base && $handled === $line->oversold_handled_base)) {
                    continue;
                }
                $was = $line->oversold_base;
                $line->forceFill(['oversold_base' => $shown, 'oversold_handled_base' => $handled])->save();
                if ($was > 0 && $shown === 0) {
                    Audit::record('order_line_oversold_cleared', $order, old: ['oversold_base' => $was], new: ['oversold_base' => 0], meta: [
                        'line_id' => $line->id, 'line_ref' => $line->line_ref, 'sku' => $line->product->sku,
                        'reason' => ! $active ? "Order is {$order->status->label()}" : ($now === 0 ? 'Stock now covers the line' : 'Back within the shortage marked handled'),
                        'trigger' => $trigger,
                    ]);
                }
            }

            $skus = array_values(array_unique(array_column($flagged, 'sku')));
            sort($skus);
            $was = $active && $order->oversold;
            $now = $active && $skus !== [];
            $result = match (true) {
                ! $was && $now => $dryRun ? 'would flag' : 'flagged',
                $was && ! $now => $dryRun ? 'would clear' : 'cleared',
                $now => 'still short',
                default => 'not short',
            };

            if (! $dryRun && ! $was && $now) {
                $order->forceFill(['oversold' => true, 'oversold_at' => now()])->save();
                Audit::record('order_oversold', $order, old: ['oversold' => false], new: ['oversold' => true], meta: [
                    'skus' => $skus, 'lines' => array_values($flagged), 'trigger' => $trigger, 'channel' => $order->channel->value,
                ]);
                OrderOversold::dispatch($order->id, $skus);
            } elseif (! $dryRun && $was && ! $now) {
                $order->forceFill(['oversold' => false])->save();
                Audit::record('order_oversold_cleared', $order, old: ['oversold' => true], new: ['oversold' => false], meta: [
                    'reason' => $short === [] ? 'Stock now covers the order' : 'Back within the shortage marked handled',
                    'trigger' => $trigger,
                    'oversold_at' => $order->oversold_at?->toIso8601String(),
                ]);
            }

            return ['order' => $order, 'was' => $was, 'now' => $now, 'result' => $result, 'short' => $skus];
        };

        return $dryRun ? $work() : DB::transaction($work);
    }

    /** @return array<int, array{need: int, planned: int, got: int, short: int}> */
    private function queueFor(int $productId, Location $site): array
    {
        return $this->queues["{$productId}-{$site->id}"] ??= $this->queue->lines($productId, $site);
    }

    /** @param  list<int>  $lineIds  @return list<string> */
    private function skus(array $lineIds): array
    {
        return OrderLine::whereIn('order_lines.id', $lineIds)->join('products', 'products.id', '=', 'order_lines.product_id')
            ->distinct()->orderBy('products.sku')->pluck('products.sku')->all();
    }
}
