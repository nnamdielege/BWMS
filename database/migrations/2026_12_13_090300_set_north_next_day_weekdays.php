<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * North of Brisbane next-day delivery: Mon-Fri, as the portal offers it
 * (config/delivery.php next_day.north, whose postcodes came from this area).
 * The portal decides which cafés qualify (open until 2:00 pm); BWMS only
 * accepts the dates.
 *
 * Only touches the area (code NORTH, as seeded) while it has no next-day
 * weekdays, so a list someone already set is left alone. Down undoes only
 * the value this set.
 */
return new class extends Migration
{
    private const CODE = 'NORTH';

    private const NORTH = [1, 2, 3, 4, 5];

    public function up(): void
    {
        DB::table('delivery_areas')->where('code', self::CODE)
            ->where(fn ($q) => $q->whereNull('next_day_weekdays')->orWhere('next_day_weekdays', '[]'))
            ->update(['next_day_weekdays' => json_encode(self::NORTH)]);
    }

    public function down(): void
    {
        $area = DB::table('delivery_areas')->where('code', self::CODE)->first(['id', 'next_day_weekdays']);
        if ($area && array_map('intval', (array) json_decode((string) $area->next_day_weekdays, true)) === self::NORTH) {
            DB::table('delivery_areas')->where('id', $area->id)->update(['next_day_weekdays' => null]);
        }
    }
};
