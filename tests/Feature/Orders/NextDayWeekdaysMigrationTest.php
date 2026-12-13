<?php

namespace Tests\Feature\Orders;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * next_day_eligible -> next_day_weekdays, and the CBD and North weekdays, both ways.
 * Truncation, not a transaction: the migrations change the schema, which
 * MySQL commits on the spot. The schema always ends back on the latest.
 */
class NextDayWeekdaysMigrationTest extends TestCase
{
    use DatabaseTruncation;

    // Truncation runs before a test, not after: the rows inserted here are
    // committed, and later RefreshDatabase tests would trip over their codes.
    protected function tearDown(): void
    {
        DB::table('delivery_areas')->delete();
        parent::tearDown();
    }

    private function migration(string $file): object
    {
        return require database_path("migrations/{$file}.php");
    }

    private function convert(): object
    {
        return $this->migration('2026_12_13_090000_replace_next_day_flag_with_weekdays_on_delivery_areas');
    }

    private function cbd(): object
    {
        return $this->migration('2026_12_13_090100_set_cbd_next_day_weekdays');
    }

    private function north(): object
    {
        return $this->migration('2026_12_13_090300_set_north_next_day_weekdays');
    }

    private function row(string $code): object
    {
        return DB::table('delivery_areas')->where('code', $code)->first();
    }

    private function weekdays(string $code): ?array
    {
        $raw = $this->row($code)->next_day_weekdays;

        return $raw === null ? null : json_decode($raw, true);
    }

    public function test_true_becomes_all_weekdays_false_becomes_null_then_cbd_and_north_get_their_days_and_back()
    {
        $this->north()->down();
        $this->cbd()->down();
        $this->convert()->down();

        try {
            $this->assertTrue(Schema::hasColumn('delivery_areas', 'next_day_eligible'));
            $now = now();
            foreach ([['ZONE1', true], ['NORTH', false], ['CBDSOUTH', false], ['GOLDCOAST', false]] as $i => [$code, $nextDay]) {
                DB::table('delivery_areas')->insert(['code' => $code, 'name' => $code, 'weekdays' => '[1]', 'next_day_eligible' => $nextDay, 'is_active' => true, 'sort_order' => $i, 'created_at' => $now, 'updated_at' => $now]);
            }

            $this->convert()->up();

            $this->assertFalse(Schema::hasColumn('delivery_areas', 'next_day_eligible'));
            $this->assertSame([1, 2, 3, 4, 5], $this->weekdays('ZONE1'));
            $this->assertNull($this->weekdays('NORTH'));
            $this->assertNull($this->weekdays('CBDSOUTH'));
            $this->assertNull($this->weekdays('GOLDCOAST'));

            $this->cbd()->up();
            $this->north()->up();

            $this->assertSame([1, 2, 4, 5], $this->weekdays('CBDSOUTH'));
            $this->assertSame([1, 2, 3, 4, 5], $this->weekdays('NORTH'));
            $this->assertSame([1, 2, 3, 4, 5], $this->weekdays('ZONE1'));
            $this->assertNull($this->weekdays('GOLDCOAST'), 'Other areas untouched');

            // And back: exactly the booleans it started from.
            $this->north()->down();
            $this->assertNull($this->weekdays('NORTH'));
            $this->assertSame([1, 2, 3, 4, 5], $this->weekdays('ZONE1'), 'NORTH down leaves other Mon-Fri areas alone');
            $this->cbd()->down();
            $this->assertNull($this->weekdays('CBDSOUTH'));
            $this->convert()->down();
            $this->assertSame(
                ['CBDSOUTH' => 0, 'GOLDCOAST' => 0, 'NORTH' => 0, 'ZONE1' => 1],
                DB::table('delivery_areas')->orderBy('code')->pluck('next_day_eligible', 'code')->map(fn ($v) => (int) $v)->all()
            );
        } finally {
            if (Schema::hasColumn('delivery_areas', 'next_day_eligible')) {
                $this->convert()->up();
                $this->cbd()->up();
                $this->north()->up();
            }
        }
    }

    /** @return array<string, array{string, string, list<int>}> */
    public static function alreadySet(): array
    {
        return [
            'CBD' => ['CBDSOUTH', '2026_12_13_090100_set_cbd_next_day_weekdays', [1, 2]],
            'North' => ['NORTH', '2026_12_13_090300_set_north_next_day_weekdays', [1, 3, 5]],
        ];
    }

    #[DataProvider('alreadySet')]
    public function test_weekdays_someone_already_set_are_left_alone(string $code, string $file, array $set)
    {
        $now = now();
        DB::table('delivery_areas')->insert(['code' => $code, 'name' => $code, 'weekdays' => '[1]', 'next_day_weekdays' => json_encode($set), 'is_active' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);

        $this->migration($file)->up();
        $this->assertSame($set, $this->weekdays($code));

        $this->migration($file)->down();
        $this->assertSame($set, $this->weekdays($code), 'down only undoes the value up sets');
    }

    public function test_north_with_an_empty_list_gets_mon_to_fri()
    {
        $now = now();
        DB::table('delivery_areas')->insert(['code' => 'NORTH', 'name' => 'North of Brisbane', 'weekdays' => '[1]', 'next_day_weekdays' => '[]', 'is_active' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);

        $this->north()->up();
        $this->assertSame([1, 2, 3, 4, 5], $this->weekdays('NORTH'));
    }
}
