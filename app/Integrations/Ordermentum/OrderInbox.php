<?php

namespace App\Integrations\Ordermentum;

use App\Enums\OrderChannel;
use App\Jobs\ProcessOrdermentumOrder;
use App\Models\IntegrationInbox;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stores an inbound order hint (webhook or poll) and queues processing.
 * Ordermentum sends no event ID, so the dedupe key is derived from
 * event + order id + updatedAt (B3.2); a redelivery is stored once.
 */
class OrderInbox
{
    /** manual_replay: a person ran channels:ordermentum-replay for the order. */
    public const ORDER_EVENTS = ['order_created', 'order_updated', 'poll', 'manual_replay'];

    /** @return IntegrationInbox|null null when this exact event was already stored */
    public function record(string $event, ?string $orderId, ?string $updatedAt, string $rawPayload, array $headers = [], ?string $signature = null): ?IntegrationInbox
    {
        $dedupe = hash('sha256', implode('|', [$event, $orderId, $updatedAt ?? hash('sha256', $rawPayload)]));
        $isOrder = in_array($event, self::ORDER_EVENTS, true) && filled($orderId);
        $status = match (true) {
            ! $isOrder => IntegrationInbox::STATUS_IGNORED,
            ! config('bwms.ordermentum.ingest_enabled') => IntegrationInbox::STATUS_HELD,
            default => IntegrationInbox::STATUS_RECEIVED,
        };

        $inserted = DB::table('integration_inbox')->insertOrIgnore([
            'channel' => OrderChannel::Ordermentum->value,
            'event' => mb_substr($event, 0, 64),
            'external_id' => $orderId ? mb_substr($orderId, 0, 64) : null,
            'dedupe_key' => $dedupe,
            'status' => $status,
            'headers' => json_encode($headers),
            'signature_status' => $signature,
            'payload' => $rawPayload,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            return null;
        }

        $inbox = IntegrationInbox::where('dedupe_key', $dedupe)->first();
        if ($status === IntegrationInbox::STATUS_RECEIVED) {
            ProcessOrdermentumOrder::dispatch($orderId, $inbox->id);
        }

        return $inbox;
    }

    /** Run an event again, or park it as held while ingestion is off. */
    public function requeue(IntegrationInbox $inbox): void
    {
        $enabled = (bool) config('bwms.ordermentum.ingest_enabled');
        $inbox->mark($enabled ? IntegrationInbox::STATUS_RECEIVED : IntegrationInbox::STATUS_HELD, $enabled ? null : 'Ingestion is switched off.');
        if ($enabled) {
            ProcessOrdermentumOrder::dispatch($inbox->external_id, $inbox->id);
        }
    }

    /**
     * Orders that waited for a variant run again once it is mapped. An order still
     * missing another variant goes back to needs_mapping by itself.
     *
     * @return int events requeued
     */
    public function replayHeldFor(string $variantId): int
    {
        $held = IntegrationInbox::where('channel', OrderChannel::Ordermentum->value)->where('status', IntegrationInbox::STATUS_NEEDS_MAPPING)
            ->whereNull('dismissed_at') // a dismissed order never comes back through a mapping
            ->where('error', 'like', '%'.$variantId.'%')->get();
        $held->each(fn (IntegrationInbox $inbox) => $this->requeue($inbox));

        return $held->count();
    }

    /**
     * A person decides a parked order is not to be filled in BWMS (e.g. it was filled by hand).
     * Every parked event for the order is dismissed together, so no other one of them can
     * replay it later. Writes only to the inbox: never an order, a reservation or stock.
     * The order comes back only once Ordermentum's updatedAt moves past the dismissed
     * version (OrderIngestor::dismissal()).
     *
     * For an order already in BWMS this only acknowledges its needs_attention events: the
     * dismissal never stops updates to an order BWMS has.
     *
     * @param  ?int  $atVersion  Ordermentum's current updatedAt (ms) when known (the replay command
     *                           fetches it), so only a change made after the dismissal brings it back
     * @return int events dismissed
     *
     * @throws ValidationException when the event is not an order event that can be dismissed
     */
    public function dismiss(IntegrationInbox $inbox, User $user, string $reason, ?int $atVersion = null): int
    {
        if (! self::isOrderEvent($inbox)) {
            throw ValidationException::withMessages(['inbox' => 'Only Ordermentum order events can be dismissed.']);
        }
        $order = Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', $inbox->external_id)->first();
        $statuses = IntegrationInbox::dismissableStatuses($order !== null);
        if (! in_array($inbox->status, $statuses, true)) {
            throw ValidationException::withMessages(['inbox' => $order
                ? "This order is already in BWMS as {$order->number}; only a needs-attention warning can be dismissed. Cancel the order there instead."
                : "Event #{$inbox->id} is {$inbox->status} and can't be dismissed."]);
        }

        return DB::transaction(function () use ($inbox, $user, $reason, $statuses, $atVersion) {
            $rows = IntegrationInbox::where('channel', $inbox->channel)->where('external_id', $inbox->external_id)
                ->whereIn('status', $statuses)->lockForUpdate()->get();
            $versions = $rows->map(fn (IntegrationInbox $r) => self::eventVersion($r))->push($atVersion)->filter(fn ($v) => $v !== null);
            $version = $versions->isEmpty() ? null : $versions->max();

            foreach ($rows as $row) {
                $row->forceFill([
                    'status' => IntegrationInbox::STATUS_DISMISSED,
                    'processed_at' => now(),
                    'dismissed_at' => now(),
                    'dismissed_by' => $user->id,
                    'dismiss_reason' => $reason,
                    'dismissed_version' => $version,
                ])->save();
            }

            return $rows->count();
        });
    }

    public static function isOrderEvent(IntegrationInbox $inbox): bool
    {
        return $inbox->channel === OrderChannel::Ordermentum->value && in_array($inbox->event, self::ORDER_EVENTS, true) && filled($inbox->external_id);
    }

    /**
     * The Ordermentum version (updatedAt, ms) an event was about: the fetched order's, recorded by
     * the ingestor, else the hint's own updatedAt (a poll stores the order, a webhook {data: order}).
     */
    public static function eventVersion(IntegrationInbox $inbox): ?int
    {
        if (is_numeric($inbox->meta['version'] ?? null)) {
            return (int) $inbox->meta['version'];
        }
        $payload = json_decode((string) $inbox->payload, true);
        if (! is_array($payload)) {
            return null;
        }

        return app(OrdermentumOrderMapper::class)->updatedVersion(['updatedAt' => $payload['updatedAt'] ?? data_get($payload, 'data.updatedAt')]);
    }
}
