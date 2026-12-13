<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Brisbane CBD next-day delivery: Mon, Tue, Thu, Fri, as the portal offers it
 * (config/delivery.php next_day.cbd). Never Wednesday, the Sunshine Coast run.
 *
 * Only touches the CBD area (code CBDSOUTH, as seeded) while it has no
 * next-day weekdays, so a list someone already set is left alone. Down undoes
 * only the value this set.
 */
return new class extends Migration
{
    private const CODE = 'CBDSOUTH';

    private const CBD = [1, 2, 4, 5];

    public function up(): void
    {
        DB::table('delivery_areas')->where('code', self::CODE)
            ->where(fn ($q) => $q->whereNull('next_day_weekdays')->orWhere('next_day_weekdays', '[]'))
            ->update(['next_day_weekdays' => json_encode(self::CBD)]);
    }

    public function down(): void
    {
        $area = DB::table('delivery_areas')->where('code', self::CODE)->first(['id', 'next_day_weekdays']);
        if ($area && array_map('intval', (array) json_decode((string) $area->next_day_weekdays, true)) === self::CBD) {
            DB::table('delivery_areas')->where('id', $area->id)->update(['next_day_weekdays' => null]);
        }
    }
};
