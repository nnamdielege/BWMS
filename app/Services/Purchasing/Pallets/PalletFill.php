<?php

namespace App\Services\Purchasing\Pallets;

use App\Models\PalletProductAssignment;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\Supplier;
use App\Services\Purchasing\ReorderPlanner;
use Illuminate\Support\Collection;

/**
 * Which products fill a pallet, lowest stock cover first (PalletCalculator says how much is missing).
 *
 * suggest() is "Fill pallet" on the PO form: suggests whole layers for the room left on the last pallet, each going to the
 * product with the least stock cover (available + on order + already on this PO, over daily sales).
 * With no sales to go on, nothing is suggested and the buyer picks.
 *
 * topUp() brings a reorder suggestion up to the supplier's minimum. Neither saves anything.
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

        $rows = $this->rows($this->assignments($check['spec']['id']), $lines, $po?->id);
        $selling = array_filter($rows, fn ($r) => $r['daily'] > 0);
        for ($i = 0; $selling && $i < $check['free_layers']; $i++) {
            $id = $this->lowestCover($selling);
            $selling[$id]['stock'] += $rows[$id]['a']->layerType->cartons_per_layer * $rows[$id]['a']->cartonUnit->base_qty;
            $rows[$id]['layers']++;
        }

        // Least cover first; products with no sales last.
        uasort($rows, fn ($x, $y) => [$x['daily'] > 0 ? 0 : 1, $x['daily'] > 0 ? $x['stock'] / $x['daily'] : 0, $x['a']->product->sku]
            <=> [$y['daily'] > 0 ? 0 : 1, $y['daily'] > 0 ? $y['stock'] / $y['daily'] : 0, $y['a']->product->sku]);

        return ['free_layers' => $check['free_layers'], 'manual' => $selling === [], 'products' => array_values(array_map(fn ($r) => $this->row($r), $rows))];
    }

    /**
     * Bring a reorder suggestion up to the supplier's pallet minimum: part layers first (the one that takes
     * the fewest cartons), then whole layers, each to the product with the least stock cover. Quantities are
     * only ever added to. Nothing is added when the minimum is already met, can't be confirmed, or no
     * suitable product has recent sales; the reason is given for the last two.
     *
     * @param  list<array<string, mixed>>  $lines  from ReorderPlanner::draftLines()
     * @param  bool  $excludeSuggested  suggested POs are being redrafted, so don't count as on order
     * @return array{lines: list<array<string, mixed>>, top_up: ?array{status: string, cartons: int, reasons: list<string>}}
     */
    public function topUp(Supplier $supplier, array $lines, ?PurchaseOrder $po = null, bool $excludeSuggested = false): array
    {
        $order = array_map(fn ($l) => ['product_id' => $l['product_id'], 'qty_base' => $l['qty_ordered'] * $l['base_qty']], $lines);
        $check = $this->calculator->check($supplier, $order);
        if ($check === null || $check['status'] === PalletCalculator::MET) {
            return ['lines' => $lines, 'top_up' => null];
        }
        if ($check['status'] === PalletCalculator::UNCONFIRMED) {
            return $this->notFilled($lines, array_map(fn ($p) => trim("{$p['sku']} {$p['name']} {$p['message']}"), $check['problems']));
        }

        $rows = $this->rows($this->canTopUp($supplier, $this->assignments($check['spec']['id']), array_column($lines, 'product_id')), $order, $po?->id, $excludeSuggested);
        $selling = array_filter($rows, fn ($r) => $r['daily'] > 0);
        if ($selling === []) {
            return $this->notFilled($lines, ['No product on this pallet has recent sales to go on.', ...$check['missing']]);
        }

        // Each pass completes one more full layer, so this ends when the minimum is met.
        $added = [];
        while ($check['status'] === PalletCalculator::NOT_MET) {
            $parts = array_filter($check['types'], fn ($t) => $t['to_finish'] > 0 && $this->ofType($selling, $t['id']) !== []);
            usort($parts, fn ($x, $y) => $x['to_finish'] <=> $y['to_finish']);
            $id = $this->lowestCover($parts ? $this->ofType($selling, $parts[0]['id']) : $selling);
            $cartons = $parts ? $parts[0]['to_finish'] : $selling[$id]['a']->layerType->cartons_per_layer;
            $base = $cartons * $selling[$id]['a']->cartonUnit->base_qty;

            $added[$id] = ($added[$id] ?? 0) + $cartons;
            $selling[$id]['stock'] += $base;
            $order[] = ['product_id' => $id, 'qty_base' => $base];
            $check = $this->calculator->check($supplier, $order);
        }

        return ['lines' => $this->addCartons($lines, $added, $selling), 'top_up' => ['status' => 'filled', 'cartons' => array_sum($added), 'reasons' => []]];
    }

    /** @param  list<string>  $reasons */
    private function notFilled(array $lines, array $reasons): array
    {
        return ['lines' => $lines, 'top_up' => ['status' => 'not_filled', 'cartons' => 0, 'reasons' => $reasons]];
    }

    /**
     * The extra cartons on each product's own line when its pack makes up whole cartons, else on a new line.
     * Every line keeps what was suggested and what was added.
     *
     * @param  array<int, int>  $added  product id => cartons
     */
    private function addCartons(array $lines, array $added, array $rows): array
    {
        $limit = Setting::reorder()['pallet_cover_weeks'];
        $note = fn (array $line, int $packs) => ['suggested_packs' => $packs, 'pack' => $line['pack'], 'suggested_base' => $packs * $line['base_qty'],
            'added_cartons' => 0, 'added_base' => 0, 'cover_weeks' => null, 'limit_weeks' => $limit, 'over_cover' => false];
        $lines = array_map(fn ($l) => $l + ['suggestion' => $note($l, $l['qty_ordered'])], $lines);

        foreach ($added as $id => $cartons) {
            /** @var PalletProductAssignment $a */
            $a = $rows[$id]['a'];
            $base = $cartons * $a->cartonUnit->base_qty;
            $i = collect($lines)->search(fn ($l) => $l['product_id'] === $id && $a->cartonUnit->base_qty % $l['base_qty'] === 0);
            if ($i === false) {
                $new = $this->planner->draftLines([['product_id' => $id, 'qty_base' => $base, 'product_unit_id' => $this->buyUnit($a)->id]])[0];
                $i = count($lines);
                $lines[$i] = $new + ['suggestion' => $note($new, 0)];
            } else {
                $lines[$i]['qty_ordered'] += intdiv($base, $lines[$i]['base_qty']);
            }
            $weeks = $rows[$id]['stock'] / $rows[$id]['daily'] / 7;
            $lines[$i]['suggestion'] = ['added_cartons' => $cartons, 'added_base' => $base, 'cover_weeks' => round($weeks, 1), 'over_cover' => $weeks > $limit] + $lines[$i]['suggestion'];
        }

        return $lines;
    }

    /**
     * Products a top-up may add: the same ones suggestions are made for (stock-tracked, sold on a channel,
     * included in suggested POs, not bought from someone else), or already on this order.
     *
     * @param  list<int>  $onOrder  product ids
     */
    private function canTopUp(Supplier $supplier, Collection $assignments, array $onOrder): Collection
    {
        $from = $this->planner->supplierIds($assignments->pluck('product'));

        return $assignments->filter(function (PalletProductAssignment $a) use ($supplier, $onOrder, $from) {
            /** @var Product $p */
            $p = $a->product;

            return in_array($p->id, $onOrder, true)
                || ($p->is_stock_tracked && $p->sell_channels !== 'none' && $p->auto_reorder && in_array($from[$p->id], [null, $supplier->id], true));
        });
    }

    /** Active products on the spec with a layer type, a carton pack and a pack to buy cartons in. @return Collection<int, PalletProductAssignment> */
    private function assignments(int $specId): Collection
    {
        return PalletProductAssignment::with(['layerType', 'cartonUnit', 'product.units'])->where('pallet_spec_id', $specId)
            ->whereNotNull('pallet_layer_type_id')->whereNotNull('carton_unit_id')
            ->whereHas('product', fn ($q) => $q->where('is_active', true))->get()
            ->filter(fn (PalletProductAssignment $a) => $this->buyUnit($a) !== null);
    }

    /** Each product's stock (available + on order + on this order) and daily sales, by product id. */
    private function rows(Collection $assignments, array $lines, ?int $exceptPo, bool $excludeSuggested = false): array
    {
        $cover = $this->planner->stockCover($assignments->pluck('product_id')->all(), $exceptPo, $excludeSuggested);
        $rows = [];
        foreach ($assignments as $a) {
            $c = $cover[$a->product_id];
            $onForm = array_sum(array_column(array_filter($lines, fn ($l) => (int) $l['product_id'] === $a->product_id), 'qty_base'));
            $rows[$a->product_id] = ['a' => $a, 'daily' => $c['daily'], 'available' => $c['available'], 'on_order' => $c['on_order'],
                'stock' => max(0, $c['available'] + $c['on_order'] + $onForm), 'layers' => 0];
        }

        return $rows;
    }

    private function ofType(array $rows, int $typeId): array
    {
        return array_filter($rows, fn ($r) => $r['a']->pallet_layer_type_id === $typeId);
    }

    /** The product id with the fewest days of stock, by SKU when equal. $rows must all have sales. */
    private function lowestCover(array $rows): int
    {
        uasort($rows, fn ($x, $y) => [$x['stock'] / $x['daily'], $x['a']->product->sku] <=> [$y['stock'] / $y['daily'], $y['a']->product->sku]);

        return array_key_first($rows);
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
