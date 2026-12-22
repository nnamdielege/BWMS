<?php

namespace App\Models;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Events\OversoldRecheckRequested;
use App\Models\Concerns\Auditable;
use App\Support\BusinessDate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use Auditable;

    protected $fillable = ['customer_id', 'site_id', 'requested_delivery_date', 'notes', 'short_ship_policy'];

    /** Who is short goes by delivery date (StockQueue), so a new date or run rechecks the flags. */
    protected static function booted(): void
    {
        static::updated(function (self $order) {
            if ($order->status->isActive() && $order->wasChanged(['delivery_date', 'delivery_run_id'])) {
                $productIds = Reservation::whereIn('order_line_id', $order->lines()->select('id'))->where('qty_base', '>', 0)->distinct()->pluck('product_id')->map(fn ($id) => (int) $id)->all();
                if ($productIds !== []) {
                    OversoldRecheckRequested::dispatch($productIds, 'delivery_date_changed');
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'channel' => OrderChannel::class,
            'status' => OrderStatus::class,
            'oversold' => 'boolean',
            'needs_review' => 'boolean',
            'oversold_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'requested_delivery_date' => 'date',
            'delivery_date' => 'date',
            'delivery_cutoff_at' => 'datetime',
            'payment_hold' => 'boolean',
            'pay_by' => 'datetime',
            'hold_released_at' => 'datetime',
            'original_delivery_date' => 'date',
            'review_notes' => 'array',
            'external_version' => 'integer',
        ];
    }

    /**
     * Raise a review reason (not saved). The same reason raised again changes nothing,
     * so one already marked handled stays handled; $always is for events that can recur.
     */
    public function flag(string $key, string $message, bool $always = false): void
    {
        $notes = $this->review_notes ?? [];
        if (! $always && ($notes[$key] ?? null) === $message) {
            return;
        }
        $notes[$key] = $message;
        $this->forceFill(['review_notes' => $notes, 'needs_review' => true]);
    }

    /** A reason that no longer holds (not saved). The last one going takes the flag with it. */
    public function unflag(string $key): void
    {
        $notes = $this->review_notes ?? [];
        if (! array_key_exists($key, $notes)) {
            return;
        }
        unset($notes[$key]);
        $this->forceFill($notes === [] ? ['review_notes' => null, 'needs_review' => false] : ['review_notes' => $notes]);
    }

    /** For the HELD badge: null when the order isn't held. */
    public function holdSummary(): ?array
    {
        if (! $this->payment_hold) {
            return null;
        }
        $date = $this->pay_by?->copy()->setTimezone(config('bwms.business_timezone'))->toDateString();

        return ['pay_by' => $date, 'overdue' => $date !== null && $date < BusinessDate::today()];
    }

    /**
     * For the Next-day badge. The portal's delivery_type when it describes the
     * date the order is on; otherwise (no type sent, an Ordermentum order, or a
     * date a manager changed) whether that date is one of the area's next-day
     * weekdays rather than its run day. Pass the run's area to save a query.
     */
    public function isNextDay(?DeliveryArea $area = null): bool
    {
        if ($this->delivery_type && $this->requested_delivery_date && $this->delivery_date?->isSameDay($this->requested_delivery_date)) {
            return str_starts_with($this->delivery_type, 'next_day');
        }
        $area ??= $this->deliveryRun?->area;

        return $area !== null && $this->delivery_date !== null && $area->isNextDayDate($this->delivery_date);
    }

    /** {next_day, type, cutoff_at} for the order pages, list and queue. */
    public function deliverySummary(?DeliveryArea $area = null): array
    {
        return [
            'next_day' => $this->isNextDay($area),
            'type' => $this->delivery_type,
            'cutoff_at' => $this->delivery_cutoff_at?->copy()->setTimezone(config('bwms.business_timezone'))->format('D j M, g:i a'),
        ];
    }

    public function deliveryRun(): BelongsTo
    {
        return $this->belongsTo(DeliveryRun::class);
    }

    public function packs(): HasMany
    {
        return $this->hasMany(OrderPack::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'site_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Short of stock now: flagged and still open. A dispatched or cancelled order keeps
     * oversold (with oversold_at and its audit entries) as history, but isn't shown as short.
     */
    public function isOversoldNow(): bool
    {
        return $this->oversold && $this->status->isActive();
    }

    public function scopeOversoldNow($query)
    {
        return $query->where('oversold', true)->whereIn('status', OrderStatus::activeValues());
    }

    /** Lines short of stock (OversoldCheck keeps oversold_base). */
    public function oversoldLines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->where('oversold_base', '>', 0);
    }

    /** "MLKALM, MLKOAT": the SKUs it's oversold on. Load oversoldLines.product first. @return list<string> */
    public function oversoldSkus(): array
    {
        if (! $this->status->isActive()) {
            return [];
        }

        return $this->oversoldLines->map(fn (OrderLine $l) => $l->product->sku)->unique()->sort()->values()->all();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
