<?php

namespace App\Integrations\Ordermentum;

use App\Enums\OrderChannel;
use App\Jobs\PushOrdermentumStock;
use App\Models\ChannelListing;
use App\Models\ChannelUnmappedVariant;
use App\Models\Customer;
use App\Models\IntegrationInbox;
use App\Models\Order;
use App\Models\SyncAttempt;
use App\Services\Orders\ChannelOrderData;
use App\Services\Orders\OrderService;
use App\Services\Stock\Exceptions\InvalidMovement;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ordermentum order -> BWMS order (spec B3.2 inbound). The webhook is only a
 * hint: the order is fetched from the API, which is authoritative and defeats
 * spoofed webhooks. The upsert is full-state and versioned by updatedAt, so
 * replays and out-of-order deliveries are harmless.
 *
 * Ordermentum decrements its own tracked stock at placement and blocks orders
 * beyond it (confirmed 2026-10-27), so an order here is only a BWMS reservation
 * and is never deducted in Ordermentum again. Orders are still always accepted
 * (D-3) as a safety net for sync lag; a shortfall flags the order oversold.
 */
class OrderIngestor
{
    public const NEEDS_MAPPING = IntegrationInbox::STATUS_NEEDS_MAPPING;

    public const NEEDS_ATTENTION = IntegrationInbox::STATUS_NEEDS_ATTENTION;

    /** assess(): create or update the order. */
    public const APPLY = 'apply';

    public function __construct(
        private OrdermentumClient $client,
        private OrdermentumOrderMapper $mapper,
        private OrderService $orders,
        private LocalOrderFixtures $fixtures,
        private OrdermentumAlerts $alerts,
    ) {}

    /**
     * @return string the inbox status it ended in
     *
     * @throws OrdermentumException on 429 / connection failure (the job retries)
     * @throws ChannelRetryableError on 5xx
     */
    public function ingest(string $orderId, ?IntegrationInbox $inbox = null): string
    {
        $inbox?->increment('attempts');
        $previous = $inbox?->status;
        $order = $this->fetchOrder($orderId);
        if ($order === null) {
            return $this->finish($inbox, IntegrationInbox::STATUS_FAILED, "Order {$orderId} not found in Ordermentum (404).");
        }

        // The version this event saw, so a later dismissal knows what it dismissed.
        $version = $this->mapper->updatedVersion($order);
        if ($inbox && $version !== null) {
            $inbox->forceFill(['meta' => ['version' => $version] + ($inbox->meta ?? [])])->save();
        }

        $plan = $this->assess($order);
        $mapped = $plan['mapped'];
        $number = $mapped['order_number'] ?? $this->mapper->numbers($order)['order_number'];

        switch ($plan['outcome']) {
            case self::NEEDS_MAPPING:
                $firstSeen = array_values(array_filter($plan['unmapped'], fn (array $line) => $this->rememberUnmapped($line)));
                // meta.variants: the order's mapped SKUs are not pushed while it waits (a push would hide its decrement).
                $inbox?->forceFill(['meta' => ['variants' => $plan['variants']] + ($inbox->meta ?? [])])->save();
                $status = $this->finish($inbox, IntegrationInbox::STATUS_NEEDS_MAPPING, $plan['message']);
                if ($firstSeen !== []) {
                    $this->alerts->unmappedProducts($firstSeen, $orderId, $number);
                }

                return $status;

            case self::NEEDS_ATTENTION:
                if ($plan['variants'] !== []) {
                    // A pack problem: the order isn't in BWMS, so its SKUs are held from pushes like an unmapped one.
                    $inbox?->forceFill(['meta' => ['variants' => $plan['variants']] + ($inbox->meta ?? [])])->save();
                }

                return $this->attention($inbox, $previous, $orderId, $number, $plan['message']);

            case self::APPLY:
                break;

            default: // dismissed, ignored_historical, failed (unmappable), ignored (status-only change to a finished order)
                return $this->finish($inbox, $plan['outcome'], $plan['message']);
        }

        $listings = $plan['listings'];
        $data = new ChannelOrderData(
            channel: OrderChannel::Ordermentum,
            externalRef: $mapped['external_ref'],
            version: $mapped['version'],
            status: $mapped['cancelled'] ? 'cancelled' : 'confirmed',
            siteId: StockPushService::site()->id,
            lines: array_map(fn ($l) => [
                'line_ref' => $l['line_ref'],
                'product_id' => $listings[$l['variant_id']]->product_id,
                'product_unit_id' => $listings[$l['variant_id']]->product_unit_id,
                'qty' => $l['quantity'],
                'unit_price' => $l['unit_price'],
            ], array_values(array_filter($mapped['lines'], fn ($l) => isset($listings[$l['variant_id']])))),
            customerId: $this->customer($mapped['retailer_id'], $mapped['retailer_name'])?->id,
            requestedDeliveryDate: $mapped['delivery_date'],
            delivery: $mapped['delivery'],
        );

        $existing = $plan['existing'];
        try {
            $order = $this->orders->upsertFromChannel($data);
        } catch (InvalidMovement $e) {
            // A cancellation BWMS can't apply (an order it never saw, or one already finished) changes
            // nothing to fill. Anything else is a change BWMS refused: never dropped silently.
            return $mapped['cancelled']
                ? $this->finish($inbox, IntegrationInbox::STATUS_IGNORED, $e->getMessage())
                : $this->attention($inbox, $previous, $orderId, $number, 'Not applied: '.$e->getMessage());
        }

        // Confirmed by Ordermentum (2026-10-27): an edit adjusts Ordermentum's own stock, a
        // cancel does NOT restore it. Either way BWMS has applied the reservation delta
        // above; re-sending the absolute figure for every SKU involved puts Ordermentum right
        // (for a cancel, this is what gives the stock back).
        if ($existing) {
            $productIds = $order->lines()->pluck('product_id')->merge($existing->lines()->pluck('product_id'));
            PushOrdermentumStock::request($productIds, force: true);
        }

        if (! $mapped['cancelled']) {
            $this->rememberPrices($mapped['lines'], $listings);
        }
        self::rememberNumbers($order, $mapped);

        return $this->finish($inbox, IntegrationInbox::STATUS_PROCESSED, null);
    }

    /**
     * What ingest() would do with a fetched order, deciding everything up front. Reads only:
     * no order, inbox, listing, unmapped-variant or stock write, so the replay command's
     * --dry-run and channels:ordermentum-check-changes can use it as is.
     *
     * Outcomes: dismissed | ignored_historical | failed (unmappable) | needs_mapping |
     * needs_attention (a pack that isn't sellable, or lines changed on a finished order) |
     * ignored (a finished order whose lines didn't change) | apply (create or update).
     *
     * @param  array<string, mixed>  $order  the order as Ordermentum returns it
     * @return array{outcome: string, message: ?string, mapped: ?array, listings: Collection, existing: ?Order,
     *               unmapped: list<array>, variants: list<string>, changes: list<string>}
     */
    public function assess(array $order): array
    {
        $orderId = (string) ($order['id'] ?? '');
        $plan = ['outcome' => self::APPLY, 'message' => null, 'mapped' => null, 'listings' => collect(), 'existing' => null, 'unmapped' => [], 'variants' => [], 'changes' => []];
        $result = fn (string $outcome, ?string $message, array $more = []) => array_merge($plan, $more, ['outcome' => $outcome, 'message' => $message]);

        // Before anything else: a dismissed order is never created, from any path (webhook,
        // poll, replay, a mapping being saved), until Ordermentum changes it.
        if (($dismissed = $this->dismissal($orderId, $this->mapper->updatedVersion($order))) !== null) {
            return $result(IntegrationInbox::STATUS_DISMISSED, $dismissed);
        }
        // Before mapping, so an old order never waits as needs_mapping and comes back on a replay.
        if (($historical = $this->historical($order)) !== null) {
            return $result(IntegrationInbox::STATUS_IGNORED_HISTORICAL, $historical);
        }

        try {
            $mapped = $this->mapper->map($order);
        } catch (UnmappableOrder $e) {
            return $result(IntegrationInbox::STATUS_FAILED, $e->getMessage());
        }
        $variants = array_values(array_unique(array_column($mapped['lines'], 'variant_id')));
        $listings = ChannelListing::where('channel', OrderChannel::Ordermentum->value)->whereIn('external_variant_id', $variants)
            ->with('unit:id,product_id,name,base_qty,sellable', 'product:id,sku,name')->get()->keyBy('external_variant_id');
        $existing = Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', $mapped['external_ref'])->first();
        $plan = array_merge($plan, ['mapped' => $mapped, 'listings' => $listings, 'existing' => $existing]);

        $unmapped = array_values(array_filter($mapped['lines'], fn ($l) => ! isset($listings[$l['variant_id']])));
        if ($unmapped !== [] && ! $mapped['cancelled']) {
            return $result(self::NEEDS_MAPPING,
                'Unmapped variant(s): '.implode(', ', array_unique(array_column($unmapped, 'variant_id'))).'. Map them on the sync screen, then replay.',
                ['unmapped' => $unmapped, 'variants' => $variants]);
        }

        // A mapped pack that isn't sellable would make the whole order fail to save: park it, loudly.
        $unsellable = $mapped['cancelled'] ? collect() : $listings->filter(fn (ChannelListing $l) => ! $l->unit?->sellable);
        if ($unsellable->isNotEmpty()) {
            return $result(self::NEEDS_ATTENTION,
                'Pack not sellable: '.$unsellable->map(fn (ChannelListing $l) => "{$l->product?->sku} \"{$l->unit?->name}\" (variant {$l->external_variant_id})")->implode(', ')
                .'. Make the pack sellable, or point the listing at a sellable pack, then replay.',
                ['variants' => $variants]);
        }

        // A newer version of an order BWMS has finished (dispatched or cancelled) can't be applied.
        // If only its status or payment moved, that's expected; changed lines need a person.
        if ($existing && ! $existing->status->isActive() && ! $mapped['cancelled'] && $mapped['version'] > (int) $existing->external_version) {
            $changes = $this->lineChanges($existing, $mapped['lines'], $listings);
            if ($changes === []) {
                return $result(IntegrationInbox::STATUS_IGNORED, "{$existing->number} is {$existing->status->label()}; Ordermentum changed only its status or payment (no line changes).");
            }

            return $result(self::NEEDS_ATTENTION,
                "{$existing->number} is {$existing->status->label()}, but Ordermentum changed its lines: ".implode('; ', $changes).'. Check with the customer; BWMS has not changed the order.',
                ['changes' => $changes]);
        }

        return $plan;
    }

    /**
     * Line differences between what Ordermentum now has and what BWMS stored, in the customer's
     * terms. Quantities compare in base units, so re-pointing a listing at another pack of the
     * same size isn't a change. Prices aren't compared. BWMS's own substitute lines are left out.
     *
     * @param  list<array{line_ref: string, variant_id: string, quantity: int}>  $lines
     * @return list<string>
     */
    public function lineChanges(Order $order, array $lines, Collection $listings): array
    {
        $stored = $order->lines()->whereNull('substitute_for_line_id')->with('product:id,sku', 'unit:id,name')->get()->keyBy(fn ($l) => (string) $l->line_ref);
        $changes = [];
        $seen = [];
        foreach ($lines as $line) {
            $listing = $listings[$line['variant_id']] ?? null;
            $ref = (string) $line['line_ref'];
            $seen[] = $ref;
            $sku = $listing?->product?->sku ?? "variant {$line['variant_id']}";
            $now = $line['quantity'].' '.($listing?->unit?->name ?? '?');
            $old = $stored[$ref] ?? null;
            if (! $old) {
                if ($line['quantity'] > 0) {
                    $changes[] = "{$sku}: added {$now}";
                }

                continue;
            }
            if (! $listing) {
                $changes[] = "{$sku}: no longer mapped, can't compare";

                continue;
            }
            $was = "{$old->qty} {$old->unit?->name}";
            if ($old->product_id !== $listing->product_id) {
                $changes[] = "{$old->product?->sku} {$was} replaced by {$sku} {$now}";
            } elseif ($old->qty * $old->base_qty_per_unit !== $line['quantity'] * (int) $listing->unit?->base_qty) {
                $changes[] = "{$sku}: {$was} → {$now}";
            }
        }
        foreach ($stored as $ref => $old) {
            if (! in_array((string) $ref, $seen, true) && $old->qty > 0) {
                $changes[] = "{$old->product?->sku}: removed (was {$old->qty} {$old->unit?->name})";
            }
        }

        return $changes;
    }

    /** Park for a person, and tell them, once per event (a replay that parks again doesn't repeat the email). */
    private function attention(?IntegrationInbox $inbox, ?string $previous, string $orderId, ?string $number, string $message): string
    {
        $status = $this->finish($inbox, IntegrationInbox::STATUS_NEEDS_ATTENTION, $message);
        if ($previous !== IntegrationInbox::STATUS_NEEDS_ATTENTION) {
            $this->alerts->needsAttention($orderId, $number, $message);
        }

        return $status;
    }

    /**
     * Ordermentum's invoice and order numbers on the order, so Income allocation can match a bank
     * receipt that quotes one. A number the payload no longer carries is kept. Not audited: it's
     * reference data copied from the channel, not a change anyone made.
     *
     * @param  array{invoice_number?: ?string, order_number?: ?string}  $numbers
     */
    public static function rememberNumbers(Order $order, array $numbers): bool
    {
        $values = array_filter([
            'channel_invoice_number' => $numbers['invoice_number'] ?? null,
            'channel_order_number' => $numbers['order_number'] ?? null,
        ], fn ($v) => $v !== null);
        $order->forceFill($values);
        if (! $order->isDirty()) {
            return false;
        }
        Audit::withoutModelEvents(fn () => $order->save());

        return true;
    }

    /**
     * Each line's unit price is Ordermentum's current price for that variant: kept on the
     * listing as the margin report's fallback sell price (the last order seen wins).
     */
    private function rememberPrices(array $lines, $listings): void
    {
        foreach ($lines as $line) {
            $listing = $listings[$line['variant_id']] ?? null;
            if ($listing && is_numeric($line['unit_price']) && (float) $line['unit_price'] > 0
                && ($listing->price === null || (float) $listing->price !== (float) $line['unit_price'])) {
                $listing->forceFill(['price' => $line['unit_price'], 'price_seen_at' => now()])->save();
            }
        }
    }

    /**
     * Why an order is history and must not become a BWMS order, or null. Ordermentum
     * re-sends any order whose updatedAt changes, however old (poll and webhooks alike),
     * so a new order delivered before go-live is not one to fill. An order already in
     * BWMS keeps taking updates. An unreadable delivery date is not judged here.
     */
    private function historical(array $order): ?string
    {
        $since = config('bwms.ordermentum.ingest_since');
        $delivery = $this->mapper->deliveryDate($order);
        if (! $since || $delivery === null || $delivery >= Carbon::parse($since)->toDateString()) {
            return null;
        }
        if (Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', (string) ($order['id'] ?? ''))->exists()) {
            return null;
        }

        return "Delivered {$delivery}, before ORDERMENTUM_INGEST_SINCE ({$since}); not created.";
    }

    /**
     * Why this order stays dismissed, or null. Only an order not in BWMS can be dismissed; it
     * comes back only when Ordermentum's updatedAt is newer than the version it was dismissed
     * at. If either version is unknown, no change can be shown, so the dismissal stands.
     */
    private function dismissal(string $orderId, ?int $version): ?string
    {
        if (Order::where('channel', OrderChannel::Ordermentum)->where('external_ref', $orderId)->exists()) {
            return null;
        }
        $dismissed = IntegrationInbox::where('channel', OrderChannel::Ordermentum->value)->where('external_id', $orderId)
            ->whereNotNull('dismissed_at')->orderByDesc('dismissed_at')->orderByDesc('id')->with('dismisser:id,name')->first();
        if (! $dismissed || ($version !== null && $dismissed->dismissed_version !== null && $version > $dismissed->dismissed_version)) {
            return null;
        }

        return sprintf('Dismissed by %s on %s: %s. Processed again only if the order changes in Ordermentum.',
            $dismissed->dismisser?->name ?? 'a former user', $dismissed->dismissed_at->timezone(config('bwms.business_timezone'))->format('j M Y'), $dismissed->dismiss_reason);
    }

    /**
     * The order as Ordermentum has it now, or null on 404. GET only.
     *
     * @param  bool  $record  false for read-only tools (--dry-run, check-changes): no sync_attempts row
     */
    public function fetchOrder(string $orderId, bool $record = true): ?array
    {
        if (($fixture = $this->fixtures->get($orderId)) !== null) {
            return $fixture; // local testing only (om:simulate-webhook)
        }

        $started = hrtime(true);
        $log = fn (?int $status, ?string $error) => $record ? SyncAttempt::create([
            'channel' => OrderChannel::Ordermentum->value, 'operation' => 'fetch_order', 'external_id' => $orderId,
            'response_code' => $status, 'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'success' => $error === null, 'error' => $error,
        ]) : null;

        try {
            $response = $this->client->get('/v1/orders/'.rawurlencode($orderId), ['includeLines' => 'true']);
        } catch (OrdermentumException $e) {
            $log($e->status, $e->getMessage());
            throw $e;
        }

        if ($response->status() === 404) {
            $log(404, 'Not found');

            return null;
        }
        if (! $response->successful()) {
            $error = "HTTP {$response->status()}: ".mb_strimwidth($response->body(), 0, 300, '...');
            $log($response->status(), $error);
            throw $response->serverError() ? new ChannelRetryableError($error) : new OrdermentumException($error, $response->status());
        }
        $log($response->status(), null);

        return (array) $response->json();
    }

    /**
     * @param  array{variant_id: string, sku: ?string, name: ?string}  $line
     * @return bool whether this is its first sight (never seen, or seen again after it was mapped)
     */
    private function rememberUnmapped(array $line): bool
    {
        $row = ChannelUnmappedVariant::firstOrNew(['channel' => OrderChannel::Ordermentum->value, 'external_variant_id' => $line['variant_id']]);
        $firstSight = ! $row->exists || $row->resolved_at !== null;
        $row->forceFill([
            'external_sku' => $line['sku'] ?? $row->external_sku,
            'name' => $line['name'] ?? $row->name,
            'occurrences' => $row->exists ? $row->occurrences + 1 : 1,
            'first_seen_at' => $row->first_seen_at ?? now(),
            'last_seen_at' => now(),
            'resolved_at' => null,
        ])->save();

        return $firstSight;
    }

    /** Retailer -> customer, created on first sight so the order has someone to deliver to. */
    private function customer(?string $retailerId, ?string $name): ?Customer
    {
        if (! $retailerId) {
            return null;
        }

        return Customer::firstOrCreate(['ordermentum_retailer_id' => $retailerId], [
            'code' => 'OM-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $retailerId), 0, 12)),
            'name' => $name ?: 'Ordermentum retailer '.substr($retailerId, 0, 8),
            'is_active' => true,
        ]);
    }

    private function finish(?IntegrationInbox $inbox, string $status, ?string $error): string
    {
        $inbox?->mark($status, $error);

        return $status;
    }
}
