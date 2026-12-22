<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An open order became short of stock and was flagged oversold (OversoldCheck): on
 * arrival (D-3), or later when stock dropped or another order took it.
 * Listener logs a warning; the dashboard lists flagged orders. Step 6 adds
 * email/Slack alerting.
 */
class OrderOversold implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $skus */
    public function __construct(public readonly int $orderId, public readonly array $skus) {}
}
