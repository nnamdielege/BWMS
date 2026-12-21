<?php

namespace Tests\Feature\Catalogue;

use App\Authorization\Permissions;
use App\Models\ChannelListing;
use App\Models\ChannelUnmappedVariant;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalogue\PackSetupService;
use Database\Factories\ProductFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/**
 * No "Case" ×12 comes back by itself: a new product has one ×1 "Unit" pack, a new
 * channel mapping goes to the product's sellable default sale pack, packs are found
 * by their flags and never by name, and the product guard judges only the save.
 */
class PackDefaultsTest extends TestCase
{
    use RefreshDatabase, StockFixtures;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStockReferenceData();
        $this->manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        Queue::fake();
    }

    /** Unit ×1 and a Carton ×12; the carton is the default sale pack unless said otherwise. */
    private function product(string $sku = 'SODA-1', bool $cartonIsDefault = true): Product
    {
        $p = Product::factory()->withPack('Carton', 12)->create(['sku' => $sku]);
        if ($cartonIsDefault) {
            $p->units()->where('base_qty', 1)->update(['default_sale' => false]);
            $p->units()->where('base_qty', 12)->update(['default_sale' => true]);
        }

        return $p->fresh('units');
    }

    private function variant(string $channel = 'ordermentum', string $id = 'v-1'): ChannelUnmappedVariant
    {
        return ChannelUnmappedVariant::create(['channel' => $channel, 'external_variant_id' => $id, 'external_sku' => 'SODA-1', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    private function payload(Product $p, array $units): array
    {
        return ['sku' => $p->sku, 'name' => $p->name, 'base_unit' => $p->base_unit, 'is_active' => true, 'units' => $units];
    }

    // 1. Defaults that create packs

    public function test_a_new_product_starts_on_one_unit_pack()
    {
        $p = Product::factory()->create();

        $this->assertSame([['Unit', 1, true, true, true, true, true]], $p->units->map(fn ($u) => [$u->name, $u->base_qty, $u->is_base, $u->sellable, $u->purchasable, $u->default_sale, $u->default_purchase])->all());

        $form = File::get(resource_path('js/pages/products/Form.vue'));
        $this->assertStringContainsString("{ name: 'Unit', code: null, base_qty: 1,", $form, 'The create form starts on one Unit ×1');
        $this->assertDoesNotMatchRegularExpression("/name: '(Case|Carton)'/", $form, 'Adding a pack by hand starts blank, not as a Carton ×12');
        $this->assertStringNotContainsString("'Case'", File::get(app_path('Console/Commands/DevReset.php')), 'The local rebuild adds no Case packs');
    }

    // 2. Channel mapping defaults

    public function test_the_sync_screen_maps_to_the_default_sale_pack_when_none_is_chosen()
    {
        $p = $this->product();

        $this->actingAs($this->manager)->post(route('sync.unmapped.map', $this->variant()), ['product_id' => $p->id])->assertSessionHasNoErrors();

        $this->assertSame(12, ChannelListing::sole()->unit->base_qty);
    }

    public function test_the_sync_screen_suggestion_carries_the_default_sale_flag()
    {
        $this->product();
        $this->variant();

        $this->actingAs($this->manager)->get(route('sync.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('unmappedVariants.0.suggestion.units', fn ($units) => collect($units)->firstWhere('default_sale', true)['base_qty'] === 12));
    }

    public function test_the_sync_screen_refuses_an_unsellable_pack_and_never_falls_back_to_another()
    {
        $p = $this->product();
        $p->units->firstWhere('base_qty', 12)->forceFill(['sellable' => false])->save();
        $variant = $this->variant();

        $this->actingAs($this->manager)->post(route('sync.unmapped.map', $variant), ['product_id' => $p->id])
            ->assertSessionHasErrors(['product_unit_id' => "SODA-1's default sale pack isn't sellable. Choose a sellable pack size, or fix the product's packs first."]);
        $this->actingAs($this->manager)->post(route('sync.unmapped.map', $variant), ['product_id' => $p->id, 'product_unit_id' => $p->units->firstWhere('base_qty', 12)->id])
            ->assertSessionHasErrors(['product_unit_id' => 'Choose a sellable pack size of this product.']);
        $this->assertSame(0, ChannelListing::count());

        // A sellable pack chosen by hand is fine.
        $this->actingAs($this->manager)->post(route('sync.unmapped.map', $variant), ['product_id' => $p->id, 'product_unit_id' => $p->units->firstWhere('base_qty', 1)->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, ChannelListing::sole()->unit->base_qty);
    }

    public function test_portal_map_uses_the_default_sale_pack_and_refuses_an_unsellable_one()
    {
        $p = $this->product();
        $q = $this->product('SODA-2');
        $q->units->firstWhere('base_qty', 12)->forceFill(['sellable' => false])->save();
        $file = sys_get_temp_dir().'/portal-map-'.uniqid().'.csv';
        File::put($file, "portal_product_id,sku,pack_qty\n701,SODA-1,\n702,SODA-2,\n");

        $this->artisan('channels:portal-map', ['file' => $file])
            ->expectsOutputToContain("SODA-2: its default sale pack isn't sellable")
            ->expectsTable(['Created', 'Already mapped', 'Errors'], [[1, 0, 1]])
            ->assertFailed();
        File::delete($file);

        $this->assertSame([$p->id, 12], [ChannelListing::sole()->product_id, ChannelListing::sole()->unit->base_qty]);
        $this->assertSame(0, $q->channelListings()->count(), 'Not mapped to the Unit instead');
    }

    // 3. Packs found by flags, never by name

    public function test_the_default_pack_check_reads_flags_not_the_pack_name()
    {
        $p = Product::factory()->create(['base_unit' => 'unit']);
        $p->units()->update(['name' => 'Bottle']);
        $p->load('units');

        $this->assertTrue(PackSetupService::isOnDefaultPack($p));
        $this->assertTrue(PackSetupService::defaultPackProducts()->whereKey($p->id)->exists());

        $p->units()->create(['name' => 'Unit', 'base_qty' => 6]); // a ×6 called "Unit" is still not the base
        $p->load('units');
        $this->assertFalse(PackSetupService::isOnDefaultPack($p));
        $this->assertFalse(PackSetupService::defaultPackProducts()->whereKey($p->id)->exists());
    }

    public function test_no_code_finds_a_pack_by_a_fixed_name()
    {
        $names = '(Case|Carton|Each|Unit|case|carton|each|unit)';
        $patterns = [
            "/where\(\s*'name'\s*,\s*'{$names}'/",
            "/firstWhere\(\s*'name'\s*,\s*'{$names}'/",
            "/->name\s*(===|==|!==|!=)\s*'{$names}'/",
            "/'{$names}'\s*(===|==)\s*\\\$\w+->name/",
            "/\.name\s*(===|==|!==)\s*'{$names}'/",
        ];
        $found = [];
        foreach ([app_path(), resource_path('js'), resource_path('views'), database_path()] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $file->getContents(), $m)) {
                        $found[] = $file->getRelativePathname().': '.$m[0];
                    }
                }
            }
        }

        $this->assertSame([], $found, 'Look packs up by is_base / default_sale / default_purchase instead');
    }

    // 4. Product guard

    public function test_an_already_unsellable_listed_pack_warns_and_doesnt_block_other_edits()
    {
        $p = $this->product();
        $unit = ProductFactory::unitOf($p, 1);
        $carton = ProductFactory::unitOf($p, 12);
        ChannelListing::create(['channel' => 'ordermentum', 'product_id' => $p->id, 'product_unit_id' => $carton->id, 'external_variant_id' => 'v-1']);
        $carton->forceFill(['sellable' => false])->save();

        $this->actingAs($this->manager)->get(route('products.edit', $p))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('flash.warning', fn ($w) => str_contains((string) $w, 'Pack "Carton" is sold on Ordermentum but isn\'t sellable')));

        $this->actingAs($this->manager)->put(route('products.update', $p), [...$this->payload($p, [
            ['id' => $unit->id, 'name' => 'Unit', 'base_qty' => 1],
            ['id' => $carton->id, 'name' => 'Carton', 'base_qty' => 12, 'sellable' => false, 'default_sale' => true],
        ]), 'name' => 'Renamed soda'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn ($w) => str_contains($w, 'Pack "Carton" is sold on Ordermentum but isn\'t sellable'));

        $this->assertSame('Renamed soda', $p->fresh()->name);
    }

    public function test_a_save_that_makes_a_listed_pack_unsellable_or_removes_it_is_refused()
    {
        $p = $this->product();
        $unit = ProductFactory::unitOf($p, 1);
        $carton = ProductFactory::unitOf($p, 12);
        ChannelListing::create(['channel' => 'portal', 'product_id' => $p->id, 'product_unit_id' => $carton->id, 'external_variant_id' => '9', 'external_product_id' => '9']);

        $this->actingAs($this->manager)->put(route('products.update', $p), $this->payload($p, [
            ['id' => $unit->id, 'name' => 'Unit', 'base_qty' => 1],
            ['id' => $carton->id, 'name' => 'Carton', 'base_qty' => 12, 'sellable' => false],
        ]))->assertSessionHasErrors(['units' => 'Pack "Carton" is sold on Portal, so it must stay sellable. Point the listing at another pack first.']);

        $this->actingAs($this->manager)->put(route('products.update', $p), $this->payload($p, [
            ['id' => $unit->id, 'name' => 'Unit', 'base_qty' => 1],
        ]))->assertSessionHasErrors(['units' => 'Pack size "Carton" is sold on Portal and cannot be removed. Point the listing at another pack first.']);

        $this->assertTrue($carton->fresh()->sellable);

        // Unlisted packs can still go unsellable.
        $this->actingAs($this->manager)->put(route('products.update', $p), $this->payload($p, [
            ['id' => $unit->id, 'name' => 'Unit', 'base_qty' => 1, 'sellable' => false],
            ['id' => $carton->id, 'name' => 'Carton', 'base_qty' => 12],
        ]))->assertSessionHasNoErrors()->assertSessionMissing('warning');
    }
}
