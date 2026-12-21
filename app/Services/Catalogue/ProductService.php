<?php

namespace App\Services\Catalogue;

use App\Models\Barcode;
use App\Models\ChannelListing;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves a product with its pack sizes and barcodes atomically.
 */
class ProductService
{
    /**
     * @param  array<string, mixed>  $data  validated ProductRequest data
     */
    public function save(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $wasSellable = $this->sellableListedPackIds($product);
            $product->fill(Arr::except($data, ['units']))->save();

            $units = collect($data['units']);
            $this->assertBarcodesFree($product, $units->pluck('barcodes')->flatten()->all());

            // Packs dropped from the form go first, so another pack can take over a removed one's name.
            if ($product->exists) {
                $this->deleteRemovedUnits($product, $units->pluck('id')->filter()->map(fn ($id) => (int) $id)->all());
            }

            $keptIds = [];
            foreach ($units as $row) {
                $unit = isset($row['id'])
                    ? $product->units()->whereKey($row['id'])->firstOrFail()
                    : new ProductUnit(['product_id' => $product->id]);

                $unit->product()->associate($product);
                $unit->fill([
                    'name' => $row['name'],
                    'code' => $row['code'] ?? null,
                    'base_qty' => (int) $row['base_qty'],
                    'is_base' => (int) $row['base_qty'] === 1,
                    'purchasable' => (bool) ($row['purchasable'] ?? true),
                    'sellable' => (bool) ($row['sellable'] ?? true),
                    'default_purchase' => (bool) ($row['default_purchase'] ?? false),
                    'default_sale' => (bool) ($row['default_sale'] ?? false),
                ]);
                $this->saveUnit($unit);
                $keptIds[] = $unit->id;

                $this->syncBarcodes($unit, $row['barcodes'] ?? []);
            }

            $this->deleteRemovedUnits($product, $keptIds);
            $this->assertListedPacksSellable($product, $wasSellable);

            return $product->load('units.barcodes');
        });
    }

    private function saveUnit(ProductUnit $unit): void
    {
        // A pack size's base quantity is immutable once saved: historic
        // quantities entered in that unit would otherwise change meaning.
        if ($unit->exists && $unit->isDirty('base_qty')) {
            throw ValidationException::withMessages([
                'units' => "The quantity of pack size \"{$unit->getOriginal('name')}\" cannot be changed. Add a new pack size instead.",
            ]);
        }

        try {
            $unit->save();
        } catch (QueryException $e) {
            // unique (product_id, name): e.g. two packs swapping names in one save. A message, never a 500.
            if (($e->errorInfo[1] ?? null) === 1062 && str_contains($e->getMessage(), 'product_units_product_id_name_unique')) {
                throw ValidationException::withMessages(['units' => "This product already has a pack called {$unit->name}."]);
            }
            throw $e;
        }
    }

    /** @param  list<string>  $codes */
    private function syncBarcodes(ProductUnit $unit, array $codes): void
    {
        $unit->barcodes()->whereNotIn('barcode', $codes)->get()->each->delete();

        $existing = $unit->barcodes()->pluck('barcode')->all();
        foreach (array_diff($codes, $existing) as $code) {
            $unit->barcodes()->create(['barcode' => $code, 'type' => Barcode::guessType($code)]);
        }
    }

    /** @param  list<string>  $codes */
    private function assertBarcodesFree(Product $product, array $codes): void
    {
        if ($codes === []) {
            return;
        }

        $taken = Barcode::whereIn('barcode', $codes)
            ->whereHas('unit', fn ($q) => $q->where('product_id', '!=', $product->id))
            ->with('unit.product:id,sku')
            ->get();

        if ($taken->isNotEmpty()) {
            $list = $taken->map(fn (Barcode $b) => "{$b->barcode} (on {$b->unit->product->sku})")->implode(', ');
            throw ValidationException::withMessages(['units' => "Barcode already in use: {$list}."]);
        }
    }

    /**
     * A pack a channel sells (an Ordermentum or portal listing points at it) must stay sellable:
     * otherwise every order for it fails to save and is lost (seen 2026-11/12). Only this save is
     * judged: a listed pack it turns unsellable is refused, one that already was is left to
     * listedPackWarning(), so it doesn't block unrelated edits.
     *
     * @param  list<int>  $wasSellable  listed packs that were sellable before the save
     */
    private function assertListedPacksSellable(Product $product, array $wasSellable): void
    {
        $listed = ChannelListing::where('product_id', $product->id)->whereIn('product_unit_id', $wasSellable)
            ->whereHas('unit', fn ($q) => $q->where('sellable', false))->with('unit:id,name')->get();
        if ($listed->isNotEmpty()) {
            throw ValidationException::withMessages(['units' => $listed->groupBy('product_unit_id')->map(fn ($l) => sprintf(
                'Pack "%s" is sold on %s, so it must stay sellable. Point the listing at another pack first.',
                $l->first()->unit->name, $l->map(fn (ChannelListing $x) => self::channelName($x->channel))->unique()->implode(' and '),
            ))->implode(' ')]);
        }
    }

    /** @return list<int> the product's listed packs that are sellable now */
    private function sellableListedPackIds(Product $product): array
    {
        return $product->exists
            ? ChannelListing::where('product_id', $product->id)->whereHas('unit', fn ($q) => $q->where('sellable', true))
                ->pluck('product_unit_id')->unique()->map(fn ($id) => (int) $id)->values()->all()
            : [];
    }

    /** A listed pack that is already unsellable: its orders fail. Shown as a warning, never a reason to refuse a save. */
    public static function listedPackWarning(Product $product): ?string
    {
        $listed = ChannelListing::where('product_id', $product->id)
            ->whereHas('unit', fn ($q) => $q->where('sellable', false))->with('unit:id,name')->get();
        if ($listed->isEmpty()) {
            return null;
        }

        return $listed->groupBy('product_unit_id')->map(fn ($l) => sprintf(
            'Pack "%s" is sold on %s but isn\'t sellable, so its orders can\'t be saved. Make it sellable, or point the listing at another pack.',
            $l->first()->unit->name, $l->map(fn (ChannelListing $x) => self::channelName($x->channel))->unique()->implode(' and '),
        ))->implode(' ');
    }

    private static function channelName(string $channel): string
    {
        return $channel === 'ordermentum' ? 'Ordermentum' : ucfirst($channel);
    }

    /** @param  list<int>  $keptIds */
    private function deleteRemovedUnits(Product $product, array $keptIds): void
    {
        foreach ($product->units()->whereNotIn('id', $keptIds)->get() as $unit) {
            $channels = ChannelListing::where('product_unit_id', $unit->id)->pluck('channel')->unique();
            if ($channels->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'units' => "Pack size \"{$unit->name}\" is sold on ".$channels->map(fn ($c) => self::channelName($c))->implode(' and ').' and cannot be removed. Point the listing at another pack first.',
                ]);
            }
            try {
                $unit->barcodes()->delete();
                $unit->delete();
            } catch (QueryException) {
                // Referenced by orders/receipts/listings (FK restrict).
                throw ValidationException::withMessages([
                    'units' => "Pack size \"{$unit->name}\" is in use and cannot be removed.",
                ]);
            }
        }
    }
}
