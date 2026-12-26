<?php

namespace Tests\Feature\Purchasing;

use App\Authorization\Permissions;
use App\Models\Category;
use App\Models\PalletProductAssignment;
use App\Models\PalletSpec;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Purchasing\Pallets\CartonPack;
use App\Services\Purchasing\Pallets\GreenstonePallet;
use App\Services\Purchasing\PurchaseOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/** pallets:setup-greenstone (set-up never turns the minimum on) and pallets:list-products. */
class PalletSetupCommandsTest extends TestCase
{
    use RefreshDatabase, StockFixtures;

    private Supplier $greenstone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStockReferenceData();
        $this->greenstone = Supplier::factory()->create(['name' => 'Greenstone Drinks Pty Ltd']);
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function pallets(string $command, array $options = []): array
    {
        $code = Artisan::call($command, $options + ['--supplier' => $this->greenstone->id]);

        return [$code, Artisan::output()];
    }

    private function product(string $name, int $case = 12): Product
    {
        return Product::factory()->withPack('Case', $case)->create(['name' => $name])->fresh('units');
    }

    private function assign(Product $p, string $type): void
    {
        $spec = $this->greenstone->refresh()->palletSpec;
        PalletProductAssignment::updateOrCreate(['pallet_spec_id' => $spec->id, 'product_id' => $p->id],
            ['pallet_layer_type_id' => $spec->layerTypes()->where('name', $type)->sole()->id, 'carton_unit_id' => $p->units->last()->id]);
    }

    public function test_both_commands_stop_when_the_supplier_is_not_greenstone()
    {
        $other = Supplier::factory()->create(['name' => 'Someone Else']);

        foreach ([$other->id, 999999] as $id) {
            $this->artisan('pallets:setup-greenstone', ['--supplier' => $id])->expectsOutputToContain('Stopped')->assertFailed();
            $this->artisan('pallets:setup-greenstone', ['--supplier' => $id, '--activate' => true])->expectsOutputToContain('Stopped')->assertFailed();
            $this->artisan('pallets:list-products', ['--supplier' => $id])->expectsOutputToContain('Stopped')->assertFailed();
        }
        $this->assertSame(0, PalletSpec::count());
    }

    public function test_setup_dry_run_writes_nothing()
    {
        [$code, $out] = $this->pallets('pallets:setup-greenstone', ['--dry-run' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Would add layer type "Juice & Iced Tea": 31 cartons per layer.', $out);
        $this->assertSame(0, PalletSpec::count());
        $this->assertNull($this->greenstone->fresh()->pallet_spec_id);
    }

    public function test_setup_loads_the_spec_and_leaves_the_minimum_off_so_pos_are_not_blocked()
    {
        [$code, $out] = $this->pallets('pallets:setup-greenstone');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('The minimum is off', $out);
        $spec = PalletSpec::sole();
        $this->assertSame(['Pallet 1', 6, '1350.00'], [$spec->name, $spec->layers, $spec->max_weight_kg]);
        $this->assertSame(['Sodas' => 26, 'Juice & Iced Tea' => 31], $spec->layerTypes->pluck('cartons_per_layer', 'name')->all());
        $this->assertNull($this->greenstone->fresh()->min_order_pallets);

        // Between set-up and activation, a one-carton PO of an unassigned product goes all the way.
        $buyer = $this->userWithRole(Permissions::ROLE_PURCHASING);
        $p = $this->product('Simple Organic Lemonade 12x330mL');
        $service = app(PurchaseOrderService::class);
        $po = $service->saveDraft(null, ['supplier_id' => $this->greenstone->id, 'site_id' => $this->site()->id, 'order_date' => '2026-11-16',
            'lines' => [['product_id' => $p->id, 'product_unit_id' => $p->units->last()->id, 'qty_ordered' => 1, 'unit_cost' => '10']]], $buyer);
        $this->actingAs($buyer)->post(route('purchase-orders.approve', $po), ['override' => true, 'override_reason' => 'No budget'])->assertSessionHasNoErrors();
        $this->actingAs($buyer)->post(route('purchase-orders.sent', $po))->assertSessionHasNoErrors();
        $this->assertSame('sent', $po->fresh()->status->value);
    }

    public function test_running_setup_again_changes_no_assignment_minimum_or_edited_figure()
    {
        $this->pallets('pallets:setup-greenstone');
        $p = $this->product('Simple Apple Juice 12x325mL');
        $this->assign($p, 'Juice & Iced Tea');
        $this->greenstone->update(['min_order_pallets' => 2]);
        PalletSpec::sole()->layerTypes()->where('name', 'Sodas')->update(['cartons_per_layer' => 28]);
        $before = [PalletProductAssignment::all()->toArray(), PalletSpec::with('layerTypes')->get()->toArray(), $this->greenstone->fresh()->toArray()];

        [$code, $out] = $this->pallets('pallets:setup-greenstone');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('28 cartons, not 26. Left as it is.', $out);
        $this->assertSame($before, [PalletProductAssignment::all()->toArray(), PalletSpec::with('layerTypes')->get()->toArray(), $this->greenstone->fresh()->toArray()]);
    }

    public function test_activate_stops_while_products_are_missing_unless_allowed()
    {
        $this->assertSame(1, $this->pallets('pallets:setup-greenstone', ['--activate' => true])[0], 'set-up has to come first');
        $this->pallets('pallets:setup-greenstone');
        $done = $this->product('Simple Apple Juice 12x325mL');
        $this->product('Eternity Iced Tea Peach & Rosehip 12x325mL')->update(['sku' => 'ETN-1']);
        $this->assign($done, 'Juice & Iced Tea');

        [$code, $out] = $this->pallets('pallets:setup-greenstone', ['--activate' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ETN-1', $out);
        $this->assertStringNotContainsString($done->sku, $out);
        $this->assertNull($this->greenstone->fresh()->min_order_pallets);

        $this->assertSame(0, $this->pallets('pallets:setup-greenstone', ['--activate' => true, '--allow-unassigned' => true, '--dry-run' => true])[0]);
        $this->assertNull($this->greenstone->fresh()->min_order_pallets, 'dry run');

        $this->assertSame(0, $this->pallets('pallets:setup-greenstone', ['--activate' => true, '--allow-unassigned' => true])[0]);
        $this->assertSame(1, $this->greenstone->fresh()->min_order_pallets);
    }

    public function test_activate_sets_one_pallet_once_everything_is_assigned_and_leaves_a_minimum_already_set()
    {
        $this->pallets('pallets:setup-greenstone');
        $this->assign($this->product('Simple Organic Lemonade 12x330mL'), 'Sodas');

        [$code, $out] = $this->pallets('pallets:setup-greenstone', ['--activate' => true, '--dry-run' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Would set the minimum order to 1 pallet', $out);
        $this->assertNull($this->greenstone->fresh()->min_order_pallets);

        $this->assertSame(0, $this->pallets('pallets:setup-greenstone', ['--activate' => true])[0]);
        $this->assertSame(1, $this->greenstone->fresh()->min_order_pallets);

        $this->greenstone->update(['min_order_pallets' => 2]);
        $this->assertSame(0, $this->pallets('pallets:setup-greenstone', ['--activate' => true])[0]);
        $this->assertSame(2, $this->greenstone->fresh()->min_order_pallets);
    }

    public static function layerTypes(): array
    {
        $soda = GreenstonePallet::SODAS;
        $juice = GreenstonePallet::JUICE;

        return [
            ['Simple Organic Lemonade 12x330mL', 'SIMPLE Drinks', $soda],
            ['Simple Organic Lem Lime Bitters 12x330ml', null, $soda],
            ['Simple Apple Juice 12x325mL', null, $juice],
            ['Simple Mango Smoothie 12x325mL', null, $juice],
            ['Simple Superfood Renew 12x325mL', null, $juice],
            ['Simple Dark Heart 12x325mL', 'Premium Juices', $juice],
            ['Eternity Iced Tea Mango & Hibiscus 12x325mL', null, $juice],
            // Fits neither: flagged for a person.
            ['Simple Dark Heart 12x325mL', 'Something else', null],
            ['Simple Organic Lemonade 6x750mL', null, null],
            ['Simple Apple Juice 6x1L', null, null],
            ['Eternity Kombucha 12x325mL', null, null],
            ['Pinnacle Mango Sparkling Iced Tea 250ml x 24', null, null],
        ];
    }

    #[DataProvider('layerTypes')]
    public function test_proposed_layer_types(string $name, ?string $category, ?string $type)
    {
        $p = new Product(['name' => $name]);
        $p->setRelation('category', $category ? new Category(['name' => $category]) : null);

        $this->assertSame($type, GreenstonePallet::layerType($p));
    }

    public function test_carton_packs_are_proposed_only_when_clear()
    {
        $propose = fn (Product $p) => CartonPack::propose($p->fresh('units'));

        $this->assertSame(12, $propose($this->product('Simple Apple Juice 12x325mL'))['unit']->base_qty);
        // Only the default x1 "Unit": it may or may not be a carton.
        $this->assertNull($propose(Product::factory()->create(['name' => 'Simple Apple Juice 12x325mL', 'base_unit' => 'unit']))['unit']);
        // Two sizes, and a size that disagrees with the name.
        $two = $this->product('Tea');
        $two->units()->create(['name' => 'Carton', 'base_qty' => 24]);
        $this->assertStringContainsString('more than one carton size', $propose($two)['problem']);
        $this->assertStringContainsString('the name says 24', $propose($this->product('Pinnacle Iced Tea 250ml x 24', 12))['problem']);
        // A x1 pack named Carton is one only when stock is counted in cartons.
        $x1 = Product::factory()->create(['base_unit' => 'carton']);
        $x1->units()->update(['name' => 'Carton']);
        $this->assertSame(1, $propose($x1)['unit']->base_qty);
        $x1->update(['base_unit' => 'each']);
        $this->assertNull($propose($x1)['unit']);
    }

    public function test_list_products_shows_proposals_flags_and_changes_nothing()
    {
        $this->pallets('pallets:setup-greenstone');
        $this->product('Simple Organic Lemonade 12x330mL')->update(['sku' => 'SODA-1']);
        $this->product('Eternity Kombucha 12x325mL')->update(['sku' => 'ODD-1']);
        $this->product('Oat Milk 6x1L')->update(['sku' => 'OAT-1']);
        $this->product('Oat Milk 12x1L')->update(['sku' => 'GS-OAT', 'supplier_id' => $this->greenstone->id]);

        [$code, $out] = $this->pallets('pallets:list-products');

        $this->assertSame(0, $code);
        $row = fn (string $sku) => collect(explode("\n", $out))->first(fn ($l) => str_contains($l, $sku));
        $this->assertStringContainsString('Sodas', $row('SODA-1'));
        $this->assertStringContainsString('Case x12', $row('SODA-1'));
        $this->assertStringContainsString('(none)', $row('SODA-1'));
        $this->assertStringContainsString('fits neither layer type', $row('ODD-1'));
        $this->assertStringContainsString('fits neither layer type', $row('GS-OAT'), 'bought from Greenstone but not one of the two brands');
        $this->assertNull($row('OAT-1'));
        $this->assertStringContainsString('3 product(s), 2 to check.', $out);
        $this->assertSame(0, PalletProductAssignment::count());
        $this->assertSame(0, Product::where('name', 'like', 'Simple%')->whereNotNull('supplier_id')->count());
    }
}
