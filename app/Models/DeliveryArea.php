<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A delivery area: delivered on fixed weekdays (its run days), and on its
 * next-day weekdays for next-day orders. Weekdays are ISO, 1 = Monday.
 *
 * Matches the portal's config/delivery.php: Brisbane CBD next-day is
 * [1,2,4,5] (never Wednesday, the Sunshine Coast run), north to Caboolture is
 * [1..5]. The portal decides who gets next-day (e.g. cafés open until 2 pm);
 * BWMS only accepts the dates.
 */
class DeliveryArea extends Model
{
    use Auditable;

    protected $fillable = ['code', 'name', 'weekdays', 'next_day_weekdays', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'next_day_weekdays' => 'array', 'is_active' => 'boolean'];
    }

    public function places(): HasMany
    {
        return $this->hasMany(DeliveryAreaPlace::class)->orderBy('postcode')->orderBy('suburb');
    }

    /** ISO weekday (1 = Monday) on which this area has a scheduled run. */
    public function deliversOn(int $isoWeekday): bool
    {
        return in_array($isoWeekday, array_map('intval', $this->weekdays ?? []), true);
    }

    /** ISO weekday on which this area takes next-day deliveries. */
    public function nextDayOn(int $isoWeekday): bool
    {
        return in_array($isoWeekday, $this->nextDayWeekdays(), true);
    }

    /** @return list<int> sorted; empty = no next-day delivery */
    public function nextDayWeekdays(): array
    {
        $days = array_values(array_unique(array_map('intval', $this->next_day_weekdays ?? [])));
        sort($days);

        return $days;
    }

    public function hasNextDay(): bool
    {
        return $this->nextDayWeekdays() !== [];
    }

    /**
     * The one rule for whether an order may be delivered in this area on
     * $date: a weekday that is its run day or one of its next-day weekdays.
     * Weekends never are. Public holidays aren't modelled.
     */
    public function acceptsDeliveryOn(CarbonInterface $date): bool
    {
        $day = $date->dayOfWeekIso;

        return $day <= 5 && ($this->deliversOn($day) || $this->nextDayOn($day));
    }

    /** True when $date is accepted only because it's a next-day weekday, not the run day. */
    public function isNextDayDate(CarbonInterface $date): bool
    {
        return $this->acceptsDeliveryOn($date) && ! $this->deliversOn($date->dayOfWeekIso);
    }
}
