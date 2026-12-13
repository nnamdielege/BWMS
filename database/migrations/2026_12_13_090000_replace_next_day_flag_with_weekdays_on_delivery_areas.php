<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * next_day_eligible (any weekday) becomes next_day_weekdays: the ISO weekdays
 * an area takes next-day deliveries on, to match the portal's next-day rules
 * (CBD has no Wednesday). true -> [1,2,3,4,5], false -> null.
 *
 * Down: an area with all five weekdays is true again, anything else false, so
 * the data this converted goes back exactly. A partial list (CBD's [1,2,4,5])
 * can't be said with a boolean and becomes false, as it was before.
 */
return new class extends Migration
{
    private const ALL = [1, 2, 3, 4, 5];

    public function up(): void
    {
        Schema::table('delivery_areas', function (Blueprint $table) {
            $table->json('next_day_weekdays')->nullable()->after('weekdays');
        });

        DB::table('delivery_areas')->where('next_day_eligible', true)->update(['next_day_weekdays' => json_encode(self::ALL)]);

        Schema::table('delivery_areas', function (Blueprint $table) {
            $table->dropColumn('next_day_eligible');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_areas', function (Blueprint $table) {
            $table->boolean('next_day_eligible')->default(false)->after('weekdays');
        });

        foreach (DB::table('delivery_areas')->whereNotNull('next_day_weekdays')->get(['id', 'next_day_weekdays']) as $area) {
            $days = array_map('intval', (array) json_decode((string) $area->next_day_weekdays, true));
            if (array_diff(self::ALL, $days) === []) {
                DB::table('delivery_areas')->where('id', $area->id)->update(['next_day_eligible' => true]);
            }
        }

        Schema::table('delivery_areas', function (Blueprint $table) {
            $table->dropColumn('next_day_weekdays');
        });
    }
};
