<?php

namespace Tests\Feature\Stock;

use App\Authorization\Permissions;
use App\Console\Commands\VerifyStockBalances;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrderFixtures;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/** stock:verify: each order line's dispatched count against its sale movements. */
class VerifyDispatchedCountsTest extends TestCase
{
    use OrderFixtures, RefreshDatabase, StockFixtures;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStockReferenceData();
        $this->manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
    }

    private function sale(int $qty, string $sku = 'TEA'): Order
    {
        $p = Product::factory()->create(['sku' => $sku]);
        $this->stockIn($p, 50, $this->bin('STOCK'));

        return $this->dispatchedSale($this->manager, $p, $qty);
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function verify(): array
    {
        return [Artisan::call('stock:verify'), Artisan::output()];
    }

    public function test_it_passes_when_counts_match_and_names_a_line_that_does_not()
    {
        $order = $this->sale(6);
        $this->sale(3, 'JAM');
        $this->assertSame(0, $this->verify()[0]);

        $line = $order->lines()->first();
        DB::table('order_lines')->where('id', $line->id)->update(['qty_dispatched_base' => 1]);
        [$code, $out] = $this->verify();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('1 order line(s)', $out);
        $this->assertStringContainsString($order->number, $out);
        $this->assertMatchesRegularExpression("/\\|\\s*{$line->id}\\s*\\|\\s*TEA\\s*\\|\\s*6\\s*\\|\\s*1\\s*\\|/", $out);
    }

    public function test_a_count_with_no_sale_movement_fails()
    {
        $p = Product::factory()->create();
        $this->stockIn($p, 5, $this->bin('STOCK'));
        $order = $this->manualOrder($this->manager, $p, 2);
        DB::table('order_lines')->where('order_id', $order->id)->update(['qty_dispatched_base' => 2]);

        $this->assertSame(1, $this->verify()[0]);
    }

    public static function exceptions(): array
    {
        return array_map(fn ($id) => [$id], array_combine($ids = array_keys(VerifyStockBalances::KNOWN_LINE_EXCEPTIONS), $ids));
    }

    #[DataProvider('exceptions')]
    public function test_a_known_exception_is_listed_but_passes_only_with_its_own_figures(int $id)
    {
        $known = VerifyStockBalances::KNOWN_LINE_EXCEPTIONS[$id];
        $order = $this->sale($known['ledger']);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('pick_list_lines')->where('order_line_id', $order->lines()->value('id'))->update(['order_line_id' => $id]);
        DB::table('order_lines')->where('order_id', $order->id)->update(['id' => $id, 'qty_dispatched_base' => $known['dispatched']]);
        DB::table('orders')->where('id', $order->id)->update(['number' => $known['order']]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        [$code, $out] = $this->verify();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 known exception(s)', $out);
        $this->assertStringContainsString('Pack size changed after dispatch', $out);

        DB::table('order_lines')->where('id', $id)->update(['qty_dispatched_base' => $known['dispatched'] + 1]);
        $this->assertSame(1, $this->verify()[0], 'Other figures on the same line fail.');

        DB::table('order_lines')->where('id', $id)->update(['qty_dispatched_base' => $known['dispatched']]);
        DB::table('orders')->where('id', $order->id)->update(['number' => 'SO-OTHER']);
        $this->assertSame(1, $this->verify()[0], 'The same id on another order fails.');
    }

    public function test_the_known_exceptions_are_the_four_reviewed_lines()
    {
        $this->assertSame([107, 108, 109, 1520], array_keys(VerifyStockBalances::KNOWN_LINE_EXCEPTIONS));
    }
}
