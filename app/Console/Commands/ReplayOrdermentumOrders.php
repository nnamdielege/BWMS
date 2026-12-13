<?php

namespace App\Console\Commands;

use App\Enums\OrderChannel;
use App\Integrations\Ordermentum\OrderInbox;
use App\Integrations\Ordermentum\OrderIngestor;
use App\Integrations\Ordermentum\OrdermentumOrderMapper;
use App\Models\IntegrationInbox;
use App\Models\Order;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One-off: process (or dismiss) named Ordermentum orders, e.g. ones dropped before they were
 * parked properly. Only the orders given with --only; nothing else is touched.
 *
 * Replay fetches each order from Ordermentum (GET) and runs it through the normal ingestion,
 * so it is as safe as a webhook: the upsert is keyed on the order and versioned, so running it
 * twice never makes a second order, and a dismissed order stays dismissed. --dry-run fetches
 * and says what would happen, writing nothing (no inbox row, no sync log, no order).
 *
 * --dismiss "reason" --user=email dismisses instead: the order is never created (inbox only),
 * at Ordermentum's current version, so only a later change in Ordermentum brings it back.
 */
class ReplayOrdermentumOrders extends Command
{
    protected $signature = 'channels:ordermentum-replay
        {--only=* : Ordermentum order id(s) (UUID), comma-separated or repeated. Required.}
        {--dry-run : Fetch and report what would happen; write nothing}
        {--dismiss= : Dismiss the orders instead, with this reason}
        {--user= : Your BWMS login email (required with --dismiss, for the record)}';

    protected $description = 'Replay or dismiss named Ordermentum orders (one-off; --dry-run first)';

    public function handle(OrderIngestor $ingestor, OrderInbox $inbox, OrdermentumOrderMapper $mapper): int
    {
        $ids = collect($this->option('only'))->flatMap(fn ($v) => explode(',', (string) $v))->map(fn ($v) => trim($v))->filter()->unique()->values();
        if ($ids->isEmpty()) {
            $this->error('Name the orders with --only=<uuid>[,<uuid>...]. Nothing else is ever replayed.');

            return self::FAILURE;
        }
        if ($bad = $ids->first(fn ($id) => ! Str::isUuid($id))) {
            $this->error("\"{$bad}\" isn't an Ordermentum order id (a UUID, e.g. c354347a-687c-4f6b-afd7-89c059562bfe).");

            return self::FAILURE;
        }

        $dismiss = $this->option('dismiss');
        $user = null;
        if ($dismiss !== null) {
            if (trim($dismiss) === '') {
                $this->error('--dismiss needs a reason.');

                return self::FAILURE;
            }
            $user = User::where('email', (string) $this->option('user'))->first();
            if (! $user) {
                $this->error('--dismiss needs --user=<your BWMS login email>.');

                return self::FAILURE;
            }
        }

        $dry = (bool) $this->option('dry-run');
        if ($dry) {
            $this->warn('Dry run: nothing is written.');
        }
        $ok = true;
        foreach ($ids as $id) {
            $this->newLine();
            $ok = ($dismiss !== null
                ? $this->dismissOne($id, trim($dismiss), $user, $dry, $ingestor, $inbox, $mapper)
                : $this->replayOne($id, $dry, $ingestor, $mapper)) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function replayOne(string $id, bool $dry, OrderIngestor $ingestor, OrdermentumOrderMapper $mapper): bool
    {
        $order = $ingestor->fetchOrder($id, record: ! $dry);
        if ($order === null) {
            $this->error("{$id}: not found in Ordermentum (404).");

            return false;
        }
        $this->line(sprintf('<info>%s</info> %s  status %s, delivery %s, updated %s',
            $id, $mapper->numbers($order)['order_number'] ?? '', $order['status'] ?? '?', $mapper->deliveryDate($order) ?? '?', $order['updatedAt'] ?? '?'));

        if ($dry) {
            $this->report($ingestor->assess($order));

            return true;
        }

        // Its own inbox row, so the run shows on the Sync screen and in the audit log.
        $row = IntegrationInbox::create([
            'channel' => OrderChannel::Ordermentum->value, 'event' => 'manual_replay', 'external_id' => $id,
            'dedupe_key' => hash('sha256', 'manual_replay|'.$id.'|'.Str::uuid()), 'status' => IntegrationInbox::STATUS_RECEIVED,
            'payload' => json_encode(['id' => $id, 'updatedAt' => $order['updatedAt'] ?? null, 'via' => 'channels:ordermentum-replay']),
        ]);
        $status = $ingestor->ingest($id, $row);
        Audit::record('sync_inbox_replayed', meta: ['inbox_id' => $row->id, 'order' => $id, 'via' => 'channels:ordermentum-replay', 'result' => $status]);

        $row->refresh();
        $created = Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', $id)->value('number');
        $this->line("  → {$status}".($created ? " ({$created})" : '').($row->error ? ": {$row->error}" : ''));

        return $status === IntegrationInbox::STATUS_PROCESSED;
    }

    private function report(array $plan): void
    {
        $existing = $plan['existing'];
        $what = match ($plan['outcome']) {
            OrderIngestor::APPLY => $existing ? "would update {$existing->number}" : 'would create the order',
            default => "would end as {$plan['outcome']}",
        };
        $this->line("  → {$what}".($plan['message'] ? ": {$plan['message']}" : ''));
        if ($plan['outcome'] === OrderIngestor::APPLY && $plan['mapped']) {
            $this->table(['Ordermentum SKU', 'Qty', 'BWMS product', 'Pack', 'Base units'], array_map(function ($l) use ($plan) {
                $listing = $plan['listings'][$l['variant_id']] ?? null;

                return [$l['sku'] ?? $l['variant_id'], $l['quantity'], $listing?->product?->sku ?? '—', $listing?->unit ? "{$listing->unit->name} ×{$listing->unit->base_qty}" : '—',
                    $listing?->unit ? $l['quantity'] * $listing->unit->base_qty : '—'];
            }, $plan['mapped']['lines']));
        }
    }

    private function dismissOne(string $id, string $reason, User $user, bool $dry, OrderIngestor $ingestor, OrderInbox $inbox, OrdermentumOrderMapper $mapper): bool
    {
        $inBwms = Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', $id)->value('number');
        $statuses = IntegrationInbox::dismissableStatuses($inBwms !== null);
        $rows = IntegrationInbox::where('channel', OrderChannel::Ordermentum->value)->where('external_id', $id)->whereIn('status', $statuses)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->error("{$id}: nothing to dismiss".($inBwms ? " (it's in BWMS as {$inBwms}; only needs-attention warnings can be dismissed)" : ' (no event for it in a state that can be dismissed)').'.');

            return false;
        }
        // Dismiss at Ordermentum's current version, so a change made before today doesn't bring it back.
        $order = $ingestor->fetchOrder($id, record: false);
        $version = $order ? $mapper->updatedVersion($order) : null;
        $this->line(sprintf('<info>%s</info> %s: %d event(s) [%s], Ordermentum updated %s',
            $id, $order ? ($mapper->numbers($order)['order_number'] ?? '') : '(not found in Ordermentum)', $rows->count(), $rows->pluck('status')->unique()->implode(', '), $order['updatedAt'] ?? '?'));

        if ($dry) {
            $this->line("  → would dismiss: \"{$reason}\"");

            return true;
        }
        try {
            $count = $inbox->dismiss($rows->last(), $user, $reason, $version);
        } catch (ValidationException $e) {
            $this->error('  '.collect($e->errors())->flatten()->implode(' '));

            return false;
        }
        Audit::record('sync_inbox_dismissed', meta: ['inbox_id' => $rows->last()->id, 'order' => $id, 'events' => $count, 'reason' => $reason, 'via' => 'channels:ordermentum-replay'], userId: $user->id);
        $this->line("  → dismissed {$count} event(s)");

        return true;
    }
}
