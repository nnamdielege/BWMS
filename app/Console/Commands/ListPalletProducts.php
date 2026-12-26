<?php

namespace App\Console\Commands;

use App\Models\PalletProductAssignment;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Purchasing\Pallets\CartonPack;
use App\Services\Purchasing\Pallets\GreenstonePallet;
use Illuminate\Console\Command;

/** Read-only: Greenstone's products with a proposed layer type and carton pack, to approve before anything is assigned. */
class ListPalletProducts extends Command
{
    protected $signature = 'pallets:list-products {--supplier=16 : Supplier id; refused unless it is Greenstone Drinks Pty Ltd}';

    protected $description = 'List Simple Drinks and Eternity products with proposed layer types and carton packs (read-only)';

    public function handle(GreenstonePallet $greenstone): int
    {
        $id = (int) $this->option('supplier');
        $supplier = $greenstone->supplier($id);
        if (! $supplier) {
            $this->error("Stopped: supplier {$id} is \"".(Supplier::find($id)->name ?? 'not found').'", not "'.GreenstonePallet::SUPPLIER.'".');

            return self::FAILURE;
        }

        $assigned = PalletProductAssignment::with(['layerType', 'cartonUnit'])->where('pallet_spec_id', $supplier->pallet_spec_id ?? 0)->get()->keyBy('product_id');
        $flagged = 0;
        $rows = $greenstone->products($supplier)->map(function (Product $p) use ($assigned, &$flagged) {
            $type = GreenstonePallet::layerType($p);
            $carton = CartonPack::propose($p);
            $flags = array_filter([$type ? null : 'fits neither layer type', $carton['problem'] ? "carton unclear: {$carton['problem']}" : null]);
            $flagged += $flags ? 1 : 0;
            $a = $assigned[$p->id] ?? null;

            return [
                $p->sku, $p->name, $p->supplier?->name ?? '(none)',
                $p->units->map(fn ($u) => "{$u->name} x{$u->base_qty}")->implode(', '),
                $carton['unit'] ? "{$carton['unit']->name} x{$carton['unit']->base_qty}" : '?',
                $type ?? '?',
                $a ? ($a->layerType?->name ?? '-').' / '.($a->cartonUnit?->name ?? '-') : '',
                implode('; ', $flags),
            ];
        });
        $this->info("Supplier {$supplier->id}: {$supplier->name}. Proposals only, nothing is changed.");
        $this->table(['SKU', 'Product', 'Supplier now', 'Packs', 'Carton pack', 'Proposed layer type', 'Assigned now', 'Check'], $rows->all());
        $this->line("{$rows->count()} product(s), {$flagged} to check.");

        return self::SUCCESS;
    }
}
