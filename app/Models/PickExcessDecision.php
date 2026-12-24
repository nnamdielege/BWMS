<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a person chose for a line picked for more than its order now needs. See PickExcessService. */
class PickExcessDecision extends Model
{
    public const RETURNED = 'returned';

    public const SENT = 'sent';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['picked_base' => 'integer', 'needed_base' => 'integer', 'bins' => 'array'];
    }

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
