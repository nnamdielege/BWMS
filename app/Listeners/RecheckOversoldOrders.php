<?php

namespace App\Listeners;

use App\Events\OversoldRecheckRequested;
use App\Events\StockChanged;
use App\Services\Orders\OversoldCheck;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * StockChanged (after commit: receipts, adjustments, write-offs, stocktakes, orders
 * reserving or releasing stock) and OversoldRecheckRequested (pick lists, delivery dates,
 * bin settings) -> recheck the open orders holding those products: flag the ones now
 * short, clear the ones covered. The change has already committed, so a failure here
 * is logged, not thrown; the 00:05 orders:recheck-oversold run catches up.
 */
class RecheckOversoldOrders
{
    public function __construct(private OversoldCheck $check) {}

    public function handle(StockChanged $event): void
    {
        $this->run($event->productIds, 'stock_changed');
    }

    public function handleRecheckRequest(OversoldRecheckRequested $event): void
    {
        $this->run($event->productIds, $event->trigger);
    }

    /** @param  list<int>  $productIds */
    private function run(array $productIds, string $trigger): void
    {
        if ($productIds === []) {
            return;
        }
        try {
            $this->check->recheck($productIds, trigger: $trigger);
        } catch (Throwable $e) {
            Log::error('Oversold re-check failed', ['products' => $productIds, 'trigger' => $trigger, 'error' => $e->getMessage()]);
        }
    }
}
