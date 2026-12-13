<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One raw inbound event (webhook or poll hit), stored before processing (NFR-5). */
class IntegrationInbox extends Model
{
    protected $table = 'integration_inbox';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_HELD = 'held';             // ingestion switched off; replay later

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_NEEDS_MAPPING = 'needs_mapping';

    public const STATUS_FAILED = 'failed';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_IGNORED_HISTORICAL = 'ignored_historical'; // delivered before ORDERMENTUM_INGEST_SINCE, not in BWMS

    public const STATUS_NEEDS_ATTENTION = 'needs_attention'; // a person must look: e.g. a pack that isn't sellable, or lines changed after dispatch

    public const STATUS_DISMISSED = 'dismissed';   // a person decided this order is not to be filled here; never an order

    /** Waiting on a person: counted on the dashboard and in the 7am email. */
    public const PARKED = [self::STATUS_NEEDS_MAPPING, self::STATUS_NEEDS_ATTENTION, self::STATUS_FAILED];

    /**
     * Statuses a person may dismiss. Never received: a job may be processing it right now.
     * For an order already in BWMS only needs_attention: dismissing it acknowledges the warning.
     * Otherwise also ignored, e.g. an order dropped before its pack problem was parked properly.
     *
     * @return list<string>
     */
    public static function dismissableStatuses(bool $orderInBwms): array
    {
        return $orderInBwms
            ? [self::STATUS_NEEDS_ATTENTION]
            : [self::STATUS_NEEDS_MAPPING, self::STATUS_NEEDS_ATTENTION, self::STATUS_FAILED, self::STATUS_HELD, self::STATUS_IGNORED];
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['headers' => 'array', 'meta' => 'array', 'processed_at' => 'datetime', 'dismissed_at' => 'datetime'];
    }

    /**
     * Ordermentum orders waiting on a person, counted once per order, by status.
     *
     * @return array{needs_mapping: int, needs_attention: int, failed: int}
     */
    public static function parkedOrderCounts(): array
    {
        $counts = self::where('channel', 'ordermentum')->whereIn('status', self::PARKED)->groupBy('status')
            ->selectRaw('status, COUNT(DISTINCT external_id) AS n')->pluck('n', 'status');

        return array_map(fn ($s) => (int) ($counts[$s] ?? 0), array_combine(self::PARKED, self::PARKED));
    }

    public function dismisser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }

    public function mark(string $status, ?string $error = null): void
    {
        $this->forceFill([
            'status' => $status,
            'error' => $error,
            'processed_at' => in_array($status, [self::STATUS_PROCESSED, self::STATUS_IGNORED, self::STATUS_IGNORED_HISTORICAL, self::STATUS_DISMISSED], true) ? now() : $this->processed_at,
        ])->save();
    }
}
