<?php

namespace App\Console\Commands;

use App\Services\Orders\OversoldCheck;
use Illuminate\Console\Command;

/**
 * Rechecks every open order against stock: flags the ones short (unflagged ones too),
 * clears the ones covered, and sets how much each line is short. The same check runs
 * on every stock change, pick list and delivery-date change; this daily run (00:05
 * Brisbane) catches batches that expired overnight, which fire no stock change.
 */
class RecheckOversold extends Command
{
    protected $signature = 'orders:recheck-oversold {--dry-run : List what would be flagged or cleared, change nothing}';

    protected $description = 'Flag open orders short of stock, clear the ones stock now covers, and set how much each line is short';

    public function handle(OversoldCheck $check): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $results = $check->recheck(dryRun: $dryRun, trigger: 'orders:recheck-oversold');

        $rows = array_map(fn (array $r) => [
            $r['order']->number,
            $r['order']->delivery_date?->toDateString() ?? '-',
            $r['was'] ? $r['order']->oversold_at?->setTimezone(config('bwms.business_timezone'))->format('Y-m-d H:i') : '-',
            $r['result'],
            implode(', ', $r['short']),
        ], $results);
        $this->table(['Order', 'Delivery', 'Flagged', 'Result', 'Short SKUs'], $rows);

        $flagged = array_filter($results, fn ($r) => $r['was']);
        $covered = count(array_filter($flagged, fn ($r) => ! $r['now']));
        $new = count(array_filter($results, fn ($r) => ! $r['was'] && $r['now']));
        $this->info(sprintf('%d unflagged open order(s) short: %s.', $new, $dryRun ? 'would be flagged' : 'flagged'));
        $this->info(sprintf('%d flagged open order(s): %d %s, %d still short.%s',
            count($flagged), $covered, $dryRun ? 'would be cleared' : 'cleared', count($flagged) - $covered, $dryRun ? ' Dry run: nothing changed.' : ''));

        return self::SUCCESS;
    }
}
