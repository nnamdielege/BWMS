<?php

namespace App\Console\Commands;

use App\Enums\OrderChannel;
use App\Integrations\Ordermentum\OrderIngestor;
use App\Integrations\Ordermentum\OrdermentumException;
use App\Integrations\Ordermentum\OrdermentumOrderMapper;
use App\Integrations\Ordermentum\UnmappableOrder;
use App\Models\ChannelListing;
use App\Models\IntegrationInbox;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Read-only. For every Ordermentum update BWMS ignored because the order was already finished
 * ("SO-… is Dispatched and cannot be changed"), compares the order's lines as Ordermentum has
 * them now with the lines BWMS stored, and lists the ones that differ. Writes nothing: no inbox,
 * order, listing or sync_attempts row. The stored payloads can't answer this on their own: a
 * poll payload carries no line items.
 */
class CheckOrdermentumChanges extends Command
{
    protected $signature = 'channels:ordermentum-check-changes
        {--only=* : Limit to these Ordermentum order ids}
        {--csv= : Also write the results to this CSV file}';

    protected $description = 'Read-only: list finished orders whose lines changed in Ordermentum after BWMS stopped taking updates';

    public function handle(OrderIngestor $ingestor, OrdermentumOrderMapper $mapper): int
    {
        $only = collect($this->option('only'))->flatMap(fn ($v) => explode(',', (string) $v))->map(fn ($v) => trim($v))->filter();
        $ids = IntegrationInbox::where('channel', OrderChannel::Ordermentum->value)->where('status', IntegrationInbox::STATUS_IGNORED)
            ->where('error', 'like', '%cannot be changed.%')
            ->when($only->isNotEmpty(), fn ($q) => $q->whereIn('external_id', $only))
            ->distinct()->orderBy('external_id')->pluck('external_id');
        $this->info("{$ids->count()} order(s) with ignored updates to check.");

        $rows = [];
        foreach ($ids as $i => $id) {
            $order = Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', $id)->first();
            $remote = $this->fetch($ingestor, $id);
            $verdict = match (true) {
                ! $order => ['?', 'not in BWMS'],
                $remote === null => ['?', 'not found in Ordermentum'],
                default => $this->compare($ingestor, $mapper, $order, $remote),
            };
            $rows[] = [$order?->number ?? '—', $remote ? ($mapper->numbers($remote)['order_number'] ?? '') : '', $id, $order?->status->label() ?? '—', $remote['status'] ?? '—', $verdict[0], $verdict[1]];
            $this->output->write($verdict[0] === 'CHANGED' ? 'C' : '.');
            if (($i + 1) % 60 === 0) {
                $this->newLine();
            }
        }
        $this->newLine(2);

        $changed = array_values(array_filter($rows, fn ($r) => $r[5] !== 'same'));
        $headers = ['BWMS', 'Ordermentum', 'Ordermentum id', 'BWMS status', 'OM status', 'Result', 'Differences'];
        $changed === [] ? $this->info('No line differences: every ignored update changed only status or payment.') : $this->table($headers, $changed);
        $this->line(count($rows).' checked, '.count(array_filter($rows, fn ($r) => $r[5] === 'CHANGED')).' with line changes, '
            .count(array_filter($rows, fn ($r) => $r[5] === '?')).' unknown.');

        if ($path = $this->option('csv')) {
            $f = fopen($path, 'w');
            fputcsv($f, $headers);
            foreach ($rows as $r) {
                fputcsv($f, $r);
            }
            fclose($f);
            $this->line("Written to {$path}.");
        }

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string} */
    private function compare(OrderIngestor $ingestor, OrdermentumOrderMapper $mapper, Order $order, array $remote): array
    {
        try {
            $mapped = $mapper->map($remote);
        } catch (UnmappableOrder $e) {
            return ['?', $e->getMessage()];
        }
        if ($mapped['cancelled']) {
            return ['CHANGED', 'cancelled in Ordermentum'];
        }
        $listings = ChannelListing::where('channel', OrderChannel::Ordermentum->value)->whereIn('external_variant_id', array_column($mapped['lines'], 'variant_id'))
            ->with('unit:id,product_id,name,base_qty,sellable', 'product:id,sku,name')->get()->keyBy('external_variant_id');
        $changes = $ingestor->lineChanges($order, $mapped['lines'], $listings);

        return $changes === [] ? ['same', ''] : ['CHANGED', implode('; ', $changes)];
    }

    /** GET without a sync log; waits out the client's rate budget (24/min) rather than giving up. */
    private function fetch(OrderIngestor $ingestor, string $id): ?array
    {
        for ($try = 1; ; $try++) {
            try {
                return $ingestor->fetchOrder($id, record: false);
            } catch (OrdermentumException $e) {
                if ($e->retryAfter === null || $try >= 10) {
                    throw $e;
                }
                Sleep::for(max(1, $e->retryAfter))->seconds();
            }
        }
    }
}
