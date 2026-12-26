<?php

namespace App\Services\Purchasing\Pallets;

use App\Models\PalletProductAssignment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;

/**
 * How full a supplier's pallets are for an order, and whether it meets their minimum. The one
 * place this is worked out: the PO screens, approving, sending and the PDF all use it.
 *
 * Everything is counted in cartons, converted from base units through the pack each product's
 * assignment names as its carton (never the base unit by default). A layer holds one layer type;
 * products of the same type share layers and any types share a pallet. Only full layers count
 * towards the minimum. A product with no layer type, no carton pack, or a quantity that isn't
 * whole cartons means the minimum can't be confirmed. Weight is never considered.
 */
class PalletCalculator
{
    public const MET = 'met';

    public const NOT_MET = 'not_met';

    public const UNCONFIRMED = 'unconfirmed';

    /** @return ?array<string, mixed> null when the supplier has no pallet minimum */
    public function forPurchaseOrder(PurchaseOrder $po): ?array
    {
        return $this->check($po->supplier, $po->lines()->get(['product_id', 'qty_ordered_base'])
            ->map(fn ($l) => ['product_id' => $l->product_id, 'qty_base' => $l->qty_ordered_base])->all());
    }

    /**
     * @param  list<array{product_id: int, qty_base: int}>  $lines
     * @return ?array<string, mixed> null when the supplier has no pallet minimum
     */
    public function check(Supplier $supplier, array $lines): ?array
    {
        if (! $supplier->min_order_pallets) {
            return null;
        }
        $spec = $supplier->palletSpec?->is_active ? $supplier->palletSpec->load('layerTypes') : null;

        $base = [];
        foreach ($lines as $line) {
            $base[$line['product_id']] = ($base[$line['product_id']] ?? 0) + (int) $line['qty_base'];
        }
        $base = array_filter($base, fn ($qty) => $qty > 0);
        $products = Product::withTrashed()->whereIn('id', array_keys($base))->get()->keyBy('id');
        $assigned = $spec
            ? PalletProductAssignment::with(['cartonUnit', 'layerType'])->where('pallet_spec_id', $spec->id)->whereIn('product_id', array_keys($base))->get()->keyBy('product_id')
            : collect();

        $problems = $spec ? [] : [['product_id' => null, 'sku' => null, 'name' => null, 'message' => "{$supplier->name} has a pallet minimum but no active pallet spec."]];
        $cartons = [];
        $perProduct = [];
        foreach ($spec ? $base : [] as $id => $qty) {
            /** @var ?PalletProductAssignment $a */
            $a = $assigned[$id] ?? null;
            $carton = $a?->cartonUnit;
            $message = match (true) {
                ! $a?->layerType && ! $carton => 'has no layer type or carton pack',
                ! $a->layerType => 'has no layer type',
                ! $carton => 'has no carton pack',
                $qty % $carton->base_qty !== 0 => "isn't in whole cartons ({$qty} {$products[$id]->base_unit}, {$carton->base_qty} to a {$carton->name})",
                default => null,
            };
            if ($message !== null) {
                $problems[] = ['product_id' => $id, 'sku' => $products[$id]->sku, 'name' => $products[$id]->name, 'message' => $message];
            }
            if (! $a?->layerType || ! $carton) {
                continue;
            }
            $n = intdiv($qty, $carton->base_qty);
            $cartons[$a->pallet_layer_type_id] = ($cartons[$a->pallet_layer_type_id] ?? 0) + $n;
            $perProduct[] = ['product_id' => $id, 'layer_type_id' => $a->pallet_layer_type_id, 'cartons' => $n,
                'carton_unit' => $carton->only(['id', 'name', 'base_qty', 'purchasable'])];
        }

        $types = [];
        foreach ($spec?->layerTypes ?? [] as $type) {
            $n = $cartons[$type->id] ?? 0;
            $rest = $n % $type->cartons_per_layer;
            $types[] = ['id' => $type->id, 'name' => $type->name, 'cartons_per_layer' => $type->cartons_per_layer, 'cartons' => $n,
                'full_layers' => intdiv($n, $type->cartons_per_layer), 'part_cartons' => $rest, 'to_finish' => $rest ? $type->cartons_per_layer - $rest : 0];
        }

        $layers = $spec?->layers ?? 0;
        $required = $layers * $supplier->min_order_pallets;
        $full = array_sum(array_column($types, 'full_layers'));
        $part = count(array_filter($types, fn ($t) => $t['to_finish'] > 0));
        $pallets = $layers ? (int) ceil(($full + $part) / $layers) : 0;
        $enough = $spec !== null && $full >= $required;
        $short = $this->shortfall($types, max(0, $required - $full));

        return [
            'spec' => $spec?->only(['id', 'name', 'layers']),
            'min_pallets' => $supplier->min_order_pallets,
            'required_layers' => $required,
            'types' => $types,
            'products' => $perProduct,
            'total_cartons' => array_sum(array_column($types, 'cartons')),
            'full_layers' => $full,
            'part_layers' => $part,
            'pallets' => $pallets,
            'free_layers' => max(0, max($required, $pallets * $layers) - $full - $part),
            'status' => $problems !== [] ? self::UNCONFIRMED : ($enough ? self::MET : self::NOT_MET),
            'problems' => $problems,
            'cartons_short' => $short['cartons'],
            'layers_short' => $short['layers'],
            'missing' => $spec ? $short['messages'] : [],
            'warnings' => $enough ? $this->warnings($types, $pallets, $layers, $full + $part) : [],
        ];
    }

    /**
     * What still has to be added for $needed more full layers: the part layers that take the fewest
     * cartons first, then whole layers.
     *
     * @return array{cartons: int, layers: int, messages: list<string>}
     */
    private function shortfall(array $types, int $needed): array
    {
        $parts = array_filter($types, fn ($t) => $t['to_finish'] > 0);
        usort($parts, fn ($a, $b) => $a['to_finish'] <=> $b['to_finish']);
        $finish = array_slice($parts, 0, $needed);
        $layers = $needed - count($finish);
        $messages = array_map(fn ($t) => "Add {$t['to_finish']} {$t['name']} ".self::plural('carton', $t['to_finish']).' to finish this layer.', $finish);
        if ($layers > 0) {
            $messages[] = "{$layers} more full ".self::plural('layer', $layers).' needed.';
        }

        return ['cartons' => array_sum(array_column($finish, 'to_finish')), 'layers' => $layers, 'messages' => $messages];
    }

    /** Over the minimum with a part layer or a part pallet: worth knowing, never blocks. @return list<string> */
    private function warnings(array $types, int $pallets, int $layers, int $used): array
    {
        $out = [];
        foreach ($types as $t) {
            if ($t['to_finish'] > 0) {
                $out[] = "{$t['name']}: {$t['part_cartons']} ".self::plural('carton', $t['part_cartons'])." in a part layer. {$t['to_finish']} more would complete it.";
            }
        }
        $free = $pallets * $layers - $used;
        if ($free > 0) {
            $out[] = "The last pallet is part full: room for {$free} more ".self::plural('layer', $free).'.';
        }

        return $out;
    }

    private static function plural(string $word, int $n): string
    {
        return $n === 1 ? $word : "{$word}s";
    }
}
