<?php

namespace App\Services\Purchasing\Pallets;

use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Greenstone Drinks' figures and product rules, for the two set-up commands only. The app itself
 * knows nothing about Greenstone: it reads the spec these commands load.
 */
class GreenstonePallet
{
    public const SUPPLIER = 'Greenstone Drinks Pty Ltd';

    public const SPEC = ['name' => 'Pallet 1', 'layers' => 6, 'max_weight_kg' => 1350];

    public const SODAS = 'Sodas';

    public const JUICE = 'Juice & Iced Tea';

    public const LAYER_TYPES = [self::SODAS => 26, self::JUICE => 31];

    public const MIN_PALLETS = 1;

    public function __construct(private PalletProducts $products) {}

    /** The supplier, or null when that id isn't Greenstone. */
    public function supplier(int $id): ?Supplier
    {
        $supplier = Supplier::find($id);

        return $supplier && strcasecmp(trim($supplier->name), self::SUPPLIER) === 0 ? $supplier : null;
    }

    /** Everything bought from Greenstone, plus every Simple Drinks and Eternity product whoever its supplier is. @return Collection<int, Product> */
    public function products(Supplier $supplier): Collection
    {
        return $this->products->for($supplier, $supplier->palletSpec, fn (Builder $q) => $q
            ->where('name', 'like', 'Simple %')->orWhere('name', 'like', 'Eternity%')
            ->orWhereHas('category', fn ($c) => $c->where('name', 'like', 'Simple Drinks%')->orWhere('name', 'like', 'Eternity%'))
            ->orWhereHas('range', fn ($r) => $r->where('name', 'like', 'Simple%')->orWhere('name', 'like', 'Eternity%')));
    }

    /** The layer type a product should go on, or null when it fits neither. Load `category` first. */
    public static function layerType(Product $p): ?string
    {
        $name = $p->name;

        return match (true) {
            preg_match('/^Simple Organic\b/i', $name) && preg_match('/\b330\s*ml\b/i', self::spaced($name)) => self::SODAS,
            (bool) preg_match('/^Eternity\b.*\bIced Tea\b/i', $name) => self::JUICE,
            preg_match('/^Simple\b(?! Organic\b)/i', $name) && preg_match('/\b325\s*ml\b/i', self::spaced($name))
                && preg_match('/\b(juices?|smoothies?|superfoods?)\b/i', $name.' '.$p->category?->name) => self::JUICE,
            default => null,
        };
    }

    /** "12x330mL" as "12 x 330mL", so the size is a word of its own. */
    private static function spaced(string $name): string
    {
        return (string) preg_replace('/(\d)\s*x\s*(\d)/i', '$1 x $2', $name);
    }
}
