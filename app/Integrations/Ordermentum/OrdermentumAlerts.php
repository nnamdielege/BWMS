<?php

namespace App\Integrations\Ordermentum;

use App\Enums\OrderChannel;
use App\Mail\OrdermentumAlertMail;
use App\Models\IntegrationInbox;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tells a person straight away when an Ordermentum order can't be filled as sent: a product
 * seen for the first time that isn't mapped, or an order parked as needs_attention. Sent to
 * the reorder email recipients (Company settings), queued so a mail problem never fails the
 * order. Ingestion writes the inbox first; an alert is only ever on top of that.
 */
class OrdermentumAlerts
{
    /**
     * @param  list<array{variant_id: string, sku: ?string, name: ?string}>  $lines  variants seen for the first time
     */
    public function unmappedProducts(array $lines, string $orderId, ?string $orderNumber): void
    {
        $products = array_map(fn (array $l) => trim(($l['sku'] ?? '').' '.($l['name'] ?? '')) ?: "variant {$l['variant_id']}", $lines);
        // Every order now waiting on one of them (normally just this one: they're new).
        $waiting = IntegrationInbox::where('channel', OrderChannel::Ordermentum->value)->where('status', IntegrationInbox::STATUS_NEEDS_MAPPING)
            ->where(fn ($q) => collect($lines)->each(fn ($l) => $q->orWhere('error', 'like', '%'.$l['variant_id'].'%')))
            ->pluck('external_id')->reject(fn ($id) => $id === $orderId)->unique()
            ->map(fn ($id) => self::orderLabel($id, null))->prepend(self::orderLabel($orderId, $orderNumber))->values()->all();

        $this->send(
            count($products) === 1 ? "New Ordermentum product isn't mapped: {$products[0]}" : count($products).' new Ordermentum products aren\'t mapped',
            'An Ordermentum order has a product BWMS doesn\'t know yet. The order waits, and no stock is reserved for it, until the product is mapped on the Sync screen.',
            ['Products' => $products, 'Waiting orders' => $waiting],
        );
    }

    public function needsAttention(string $orderId, ?string $orderNumber, string $message): void
    {
        $this->send(
            'Ordermentum order needs attention: '.self::orderLabel($orderId, $orderNumber),
            $message,
            ['Order' => [self::orderLabel($orderId, $orderNumber)]],
        );
    }

    public static function orderLabel(?string $orderId, ?string $orderNumber): string
    {
        return $orderNumber ? "{$orderNumber} ({$orderId})" : (string) $orderId;
    }

    /** @param  array<string, list<string>>  $lists */
    private function send(string $subject, string $intro, array $lists): void
    {
        $to = Setting::reorderEmailTo();
        if ($to === []) {
            Log::warning('Ordermentum alert not emailed: no recipients in Company settings → Reorder email.', ['subject' => $subject]);

            return;
        }
        foreach ($to as $email) {
            Mail::to($email)->queue(new OrdermentumAlertMail($subject, $intro, $lists));
        }
    }
}
