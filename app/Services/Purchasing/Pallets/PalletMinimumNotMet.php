<?php

namespace App\Services\Purchasing\Pallets;

use App\Services\Stock\Exceptions\InvalidMovement;

/** The PO is below the supplier's pallet minimum, or it can't be confirmed, and no valid override was given. */
class PalletMinimumNotMet extends InvalidMovement
{
    /** @param  array<string, mixed>  $check  PalletCalculator's result */
    public function __construct(public readonly array $check, bool $mayOverride)
    {
        $problems = array_map(fn ($p) => $p['sku'] ? "{$p['sku']} {$p['message']}" : $p['message'], $check['problems']);
        $why = $check['status'] === PalletCalculator::UNCONFIRMED
            ? "The supplier's pallet minimum can't be confirmed: ".implode('; ', $problems).'.'
            : "Below the supplier's minimum of {$check['min_pallets']} ".($check['min_pallets'] === 1 ? 'pallet' : 'pallets')
                ." ({$check['full_layers']} of {$check['required_layers']} full layers). ".implode(' ', $check['missing']);
        parent::__construct($why.' '.($mayOverride
            ? 'Fix it, or tick the override and give a reason.'
            : 'Fix it, or ask a manager to override it.'));
    }
}
