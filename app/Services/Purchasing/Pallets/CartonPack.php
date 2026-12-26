<?php

namespace App\Services\Purchasing\Pallets;

use App\Models\Product;
use App\Models\ProductUnit;

/**
 * Proposes which of a product's packs is one carton, for a person to confirm. Only a pack that
 * says it's a carton or case counts; anything else ("Unit" x1, two different cartons, a size that
 * disagrees with the product name) is unclear and left for a person to choose.
 */
final class CartonPack
{
    private const NAMES = '/^(carton|ctn|case)s?\b/i';

    /** @return array{unit: ?ProductUnit, problem: ?string} load `units` first */
    public static function propose(Product $product): array
    {
        $named = $product->units->filter(fn (ProductUnit $u) => preg_match(self::NAMES, trim($u->name)) === 1)->values();
        if ($named->isEmpty()) {
            return ['unit' => null, 'problem' => 'no pack is named Carton or Case'];
        }
        if ($named->pluck('base_qty')->unique()->count() > 1) {
            return ['unit' => null, 'problem' => 'more than one carton size: '.$named->map(fn ($u) => "{$u->name} x{$u->base_qty}")->implode(', ')];
        }
        $unit = $named->firstWhere('default_purchase', true) ?? $named->firstWhere('purchasable', true) ?? $named->first();
        // A x1 carton is right only when stock is counted in cartons.
        if ($unit->base_qty === 1 && ! preg_match('/^(carton|ctn|case|unit)s?$/i', trim($product->base_unit))) {
            return ['unit' => null, 'problem' => "{$unit->name} is x1 but stock is counted in {$product->base_unit}"];
        }
        $inName = self::sizeInName($product->name);
        if ($inName !== null && $unit->base_qty > 1 && $unit->base_qty !== $inName) {
            return ['unit' => null, 'problem' => "{$unit->name} is x{$unit->base_qty} but the name says {$inName}"];
        }

        return ['unit' => $unit, 'problem' => null];
    }

    /** "12x330mL" or "250ml x 24": how many are in the carton, going by the product name. */
    private static function sizeInName(string $name): ?int
    {
        return match (true) {
            preg_match('/(\d+)\s*x\s*\d+(\.\d+)?\s*(ml|l|g|kg)\b/i', $name, $m) === 1,
            preg_match('/\d\s*(?:ml|l|g|kg)\s*x\s*(\d+)\b/i', $name, $m) === 1 => (int) $m[1],
            default => null,
        };
    }
}
