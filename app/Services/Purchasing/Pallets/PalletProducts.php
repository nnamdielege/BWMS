<?php

namespace App\Services\Purchasing\Pallets;

use App\Models\PalletProductAssignment;
use App\Models\PalletSpec;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Purchasing\ReorderPlanner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The products a supplier's pallet has to know about, and which still need a layer type or carton pack. */
class PalletProducts
{
    public function __construct(private ReorderPlanner $planner) {}

    /**
     * Active products bought from the supplier: their usual supplier, else the supplier of the last PO
     * (as reorder suggestions do), plus anything already on the spec and whatever $also adds.
     *
     * @param  ?callable(Builder): mixed  $also  an extra "or where"
     * @return Collection<int, Product>
     */
    public function for(Supplier $supplier, ?PalletSpec $spec, ?callable $also = null): Collection
    {
        $lastBought = $this->planner->productsLastBoughtFrom($supplier->id);

        return Product::query()->where('is_active', true)
            ->where(function (Builder $q) use ($supplier, $spec, $lastBought, $also) {
                $q->where('supplier_id', $supplier->id)
                    ->orWhere(fn ($w) => $w->whereNull('supplier_id')->whereIn('id', $lastBought))
                    ->orWhereIn('id', PalletProductAssignment::where('pallet_spec_id', $spec?->id ?? 0)->select('product_id'));
                if ($also) {
                    $q->orWhere(fn ($w) => $also($w));
                }
            })
            ->with(['units', 'supplier:id,name', 'category:id,name'])->orderBy('name')->get();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<array{sku: string, name: string, missing: string}>
     */
    public function missing(Collection $products, PalletSpec $spec): array
    {
        $assigned = $spec->assignments()->get()->keyBy('product_id');

        return $products->map(function (Product $p) use ($assigned) {
            $missing = array_filter([
                ($assigned[$p->id] ?? null)?->pallet_layer_type_id ? null : 'layer type',
                ($assigned[$p->id] ?? null)?->carton_unit_id ? null : 'carton pack',
            ]);

            return $missing ? ['sku' => $p->sku, 'name' => $p->name, 'missing' => implode(' and ', $missing)] : null;
        })->filter()->values()->all();
    }
}
