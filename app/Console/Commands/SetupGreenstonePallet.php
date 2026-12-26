<?php

namespace App\Console\Commands;

use App\Models\PalletSpec;
use App\Models\Supplier;
use App\Services\Purchasing\Pallets\GreenstonePallet;
use App\Services\Purchasing\Pallets\PalletProducts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads Greenstone's pallet spec and layer types. It never turns the minimum on: that's a second
 * run with --activate, once the products have their layer types. Safe to re-run: what's there is
 * left as it is, including assignments, the minimum and any figure changed by hand.
 */
class SetupGreenstonePallet extends Command
{
    protected $signature = 'pallets:setup-greenstone
        {--supplier=16 : Supplier id; refused unless it is Greenstone Drinks Pty Ltd}
        {--activate : Set the 1-pallet minimum (after setup and assigning products)}
        {--allow-unassigned : With --activate: go ahead although products are missing a layer type or carton pack}
        {--dry-run : Report only; writes nothing}';

    protected $description = "Load Greenstone's pallet spec, or turn its pallet minimum on with --activate";

    public function handle(GreenstonePallet $greenstone, PalletProducts $products): int
    {
        $id = (int) $this->option('supplier');
        $supplier = $greenstone->supplier($id);
        if (! $supplier) {
            $found = Supplier::find($id)?->name;
            $this->error("Stopped: supplier {$id} is ".($found ? "\"{$found}\"" : 'not found').', not "'.GreenstonePallet::SUPPLIER.'". Nothing was changed.');

            return self::FAILURE;
        }
        $this->info("Supplier {$supplier->id}: {$supplier->name}".($this->option('dry-run') ? ' (dry run, nothing is written)' : ''));

        return $this->option('activate') ? $this->activate($supplier, $greenstone, $products) : $this->setUp($supplier);
    }

    private function setUp(Supplier $supplier): int
    {
        $dry = (bool) $this->option('dry-run');
        DB::transaction(function () use ($supplier, $dry) {
            $want = GreenstonePallet::SPEC;
            $spec = PalletSpec::where('supplier_id', $supplier->id)->where('name', $want['name'])->first();
            if (! $spec) {
                $this->line(($dry ? 'Would add' : 'Added')." spec \"{$want['name']}\": {$want['layers']} layers, {$want['max_weight_kg']} kg maximum (for reference).");
                $spec = $dry ? null : PalletSpec::create($want + ['supplier_id' => $supplier->id]);
            } else {
                $this->line("Spec \"{$spec->name}\" is already there: {$spec->layers} layers.");
                if ($spec->layers !== $want['layers']) {
                    $this->warn("  It has {$spec->layers} layers, not {$want['layers']}. Left as it is.");
                }
            }

            foreach (GreenstonePallet::LAYER_TYPES as $name => $cartons) {
                $type = $spec?->layerTypes()->where('name', $name)->first();
                if (! $type) {
                    $this->line(($dry ? 'Would add' : 'Added')." layer type \"{$name}\": {$cartons} cartons per layer.");
                    $dry || $spec->layerTypes()->create(['name' => $name, 'cartons_per_layer' => $cartons]);
                } else {
                    $this->line("Layer type \"{$name}\" is already there: {$type->cartons_per_layer} cartons per layer.");
                    if ($type->cartons_per_layer !== $cartons) {
                        $this->warn("  It has {$type->cartons_per_layer} cartons, not {$cartons}. Left as it is.");
                    }
                }
            }

            if (! $supplier->pallet_spec_id) {
                $this->line(($dry ? 'Would use' : 'Using')." \"{$want['name']}\" as the supplier's pallet spec.");
                $dry || $supplier->update(['pallet_spec_id' => $spec->id]);
            }
        });

        $this->line($supplier->min_order_pallets
            ? "The minimum is already on: {$supplier->min_order_pallets} pallet(s). Left as it is."
            : 'The minimum is off, so POs are not checked. Assign the products, then run this with --activate.');

        return self::SUCCESS;
    }

    private function activate(Supplier $supplier, GreenstonePallet $greenstone, PalletProducts $products): int
    {
        $spec = $supplier->palletSpec;
        if (! $spec || ! $spec->is_active || ! $spec->layerTypes()->exists()) {
            $this->error('Stopped: no active pallet spec is loaded. Run this without --activate first.');

            return self::FAILURE;
        }
        if ($supplier->min_order_pallets) {
            $this->info("The minimum is already on: {$supplier->min_order_pallets} pallet(s). Nothing to change.");

            return self::SUCCESS;
        }

        $missing = $products->missing($greenstone->products($supplier), $spec);
        if ($missing !== []) {
            $this->warn(count($missing).' product(s) are missing a layer type or carton pack. A PO with any of them would be blocked:');
            $this->table(['SKU', 'Product', 'Missing'], array_map('array_values', $missing));
            if (! $this->option('allow-unassigned')) {
                $this->error('Stopped: the minimum was not turned on. Assign them on the supplier page, or add --allow-unassigned.');

                return self::FAILURE;
            }
        } else {
            $this->line('Every Greenstone product has a layer type and carton pack.');
        }

        $min = GreenstonePallet::MIN_PALLETS;
        if ($this->option('dry-run')) {
            $this->info("Would set the minimum order to {$min} pallet.");

            return self::SUCCESS;
        }
        $supplier->update(['min_order_pallets' => $min]);
        $this->info("The minimum order is now {$min} pallet. POs below it can't be approved or sent without a manager's override.");

        return self::SUCCESS;
    }
}
