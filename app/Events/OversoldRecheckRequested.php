<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something changed who a product's stock goes to without changing the stock itself:
 * a pick list created or cancelled, an order's delivery date or run changed, a bin's
 * sellable, quarantine or active setting changed. Fired after commit; only the
 * oversold re-check listens (unlike StockChanged, no channel stock push).
 */
class OversoldRecheckRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<int>  $productIds */
    public function __construct(public readonly array $productIds, public readonly string $trigger) {}
}
