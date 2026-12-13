<?php

namespace App\Services\Orders;

use App\Enums\OrderChannel;

/**
 * Full state of an order as a channel sees it. Every channel update is a
 * full-state upsert (portal contract B4.4; Ordermentum ingestion stub).
 */
final class ChannelOrderData
{
    /**
     * @param  list<array{line_ref: string, product_id: int, product_unit_id: int, qty: int, unit_price?: ?string}>  $lines
     */
    public function __construct(
        public readonly OrderChannel $channel,
        public readonly string $externalRef,
        public readonly int $version,
        public readonly string $status,          // confirmed | cancelled
        public readonly int $siteId,
        public readonly array $lines,
        public readonly ?int $customerId = null,
        public readonly ?string $requestedDeliveryDate = null,
        public readonly ?string $notes = null,
        /** Delivery address for run assignment: street, suburb, postcode, lat, lng, instructions (all optional). */
        public readonly array $delivery = [],
        /** awaiting_payment holds a new order from picking; paid releases it; null says nothing about payment. */
        public readonly ?string $paymentStatus = null,
        public readonly ?string $payBy = null,
        /** The portal's delivery type: standard | next_day | next_day_cbd | next_day_north; null when not sent. */
        public readonly ?string $deliveryType = null,
        /** When orders for that delivery closed (ISO 8601); null when not sent. */
        public readonly ?string $deliveryCutoffAt = null,
    ) {}
}
