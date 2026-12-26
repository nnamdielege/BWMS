<?php

namespace App\Services\Purchasing\Pallets;

use App\Models\PalletProductAssignment;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Purchasing\ReorderPlanner;

/**
 * "Fill pallet": suggests whole layers for the room left on the last pallet, each going to the
 * product with the least stock cover (available + on order + already on this PO, over daily sales).
 * With no sales to go on, nothing is suggested and the buyer picks. Never saves anything.
 */
class PalletFill
{
    public function __construct(private PalletCalculator $calculator, private ReorderPlanner $planner) {}

    /**
     * @param  list<array{product_id: int, qty_base: int}>  $lines  as on the form
     * @return ?array{free_layers: int, manual: bool, products: list<array<string, mixed>>}
     */
    public function suggest(Supplier $supplier, array $lines, ?PurchaseOrder $po = null): ?array
    {
        $check = $this->calculator->check($supplier, $lines);
        if ($check === null || $check['spec'] === null) {
            return null;
        }

        $assignments = PalletProductAssignment::with(['layerType', 'cartonUnit', 'product.units'])->where('pallet_spec_id', $check['spec']['id'])
            ->whereNotNull('pallet_layer_type_id')->whereNotNull('carton_unit_id')
            ->whereHas('product', fn ($q) => $q->where('is_active', true))->get()
            ->filter(fn (PalletProductAssignment $a) => $this->buyUnit($a) !== null);
        $cover = $this->planner->stockCover($assignments->pluck('product_id')->all(), $po?->id);

        $rows = [];
        foreach ($assignments as $a) {
            $c = $cover[$a->product_id];
            $onForm = array_sum(array_column(array_filter($lines, fn ($l) => (int) $l['product_id'] === $a->product_id), 'qty_base'));
            $rows[$a->product_id] = ['a' => $a, 'daily' => $c['daily'], 'available' => $c['available'], 'on_order' => $c['on_order'],
                'stock' => max(0, $c['available'] + $c['on_order'] + $onForm), 'layers' => 0];
        }
        $selling = array_filter($rows, fn ($r) => $r['daily'] > 0);
        for ($i = 0; $selling && $i < $check['free_layers']; $i++) {
            uasort($selling, fn ($x, $y) => [$x['stock'] / $x['daily'], $x['a']->product->sku] <=> [$y['stock'] / $y['daily'], $y['a']->product->sku]);
            $id = array_key_first($selling);
            $selling[$id]['layers']++;
            $selling[$id]['stock'] += $rows[$id]['a']->layerType->cartons_per_layer * $rows[$id]['a']->cartonUnit->base_qty;
            $rows[$id]['layers']++;
        }

        // Least cover first; products with no sales last.
        uasort($rows, fn ($x, $y) => [$x['daily'] > 0 ? 0 : 1, $x['daily'] > 0 ? $x['stock'] / $x['daily'] : 0, $x['a']->product->sku]
            <=> [$y['daily'] > 0 ? 0 : 1, $y['daily'] > 0 ? $y['stock'] / $y['daily'] : 0, $y['a']->product->sku]);

        return ['free_layers' => $check['free_layers'], 'manual' => $selling === [], 'products' => array_values(array_map(fn ($r) => $this->row($r), $rows))];
    }

    private function row(array $r): array
    {
        /** @var PalletProductAssignment $a */
        $a = $r['a'];
        $unit = $this->buyUnit($a);
        $line = $this->planner->draftLines([['product_id' => $a->product_id, 'qty_base' => $unit->base_qty, 'product_unit_id' => $unit->id]])[0];

        return [
            'product' => $a->product->only(['id', 'sku', 'name', 'base_unit', 'avg_cost', 'gst_free'])
                + ['units' => $a->product->units->map->only(['id', 'name', 'base_qty', 'purchasable'])->values()->all()],
            'product_unit_id' => $unit->id, 'unit_cost' => $line['unit_cost'], 'tax_rate' => $a->product->defaultTaxRate(),
            'packs_per_carton' => intdiv($a->cartonUnit->base_qty, $unit->base_qty),
            'layer_type' => $a->layerType->name, 'cartons_per_layer' => $a->layerType->cartons_per_layer,
            'available' => $r['available'], 'on_order' => $r['on_order'], 'daily' => round($r['daily'], 2),
            'cover_days' => $r['daily'] > 0 ? round(max(0, $r['available'] + $r['on_order']) / $r['daily'], 1) : null,
            'suggested_cartons' => $r['layers'] * $a->layerType->cartons_per_layer,
        ];
    }

    /** The pack to order cartons in: the carton itself, else the largest purchasable pack that makes one up exactly. */
    private function buyUnit(PalletProductAssignment $a): ?ProductUnit
    {
        return $a->cartonUnit->purchasable ? $a->cartonUnit
            : $a->product->units->where('purchasable', true)->filter(fn ($u) => $a->cartonUnit->base_qty % $u->base_qty === 0)->sortByDesc('base_qty')->first();
    }
}
