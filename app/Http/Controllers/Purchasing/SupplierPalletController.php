<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\PalletProductAssignment;
use App\Models\PalletSpec;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Supplier;
use App\Services\Purchasing\Pallets\CartonPack;
use App\Services\Purchasing\Pallets\PalletProducts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Supplier page → Pallet & minimum order: specs with their layer types, the minimum, and product assignments. */
class SupplierPalletController extends Controller
{
    public function __construct(private PalletProducts $products) {}

    /** What the supplier page's section needs. @return array<string, mixed> */
    public function props(Supplier $supplier): array
    {
        $specs = PalletSpec::with('layerTypes')->where('supplier_id', $supplier->id)->orderBy('id')->get();
        $spec = $specs->firstWhere('id', $supplier->pallet_spec_id) ?? $specs->first();
        $assigned = $spec ? $spec->assignments()->get()->keyBy('product_id') : collect();

        return [
            'specs' => $specs->map(fn (PalletSpec $s) => [...$s->only(['id', 'name', 'layers', 'max_weight_kg', 'is_active']),
                'layer_types' => $s->layerTypes->map->only(['id', 'name', 'cartons_per_layer'])->values()])->values(),
            'min_order_pallets' => $supplier->min_order_pallets,
            'pallet_spec_id' => $supplier->pallet_spec_id,
            // The spec the products below are assigned on.
            'assign_spec_id' => $spec?->id,
            'products' => $spec ? $this->products->for($supplier, $spec)->map(fn (Product $p) => [
                ...$p->only(['id', 'sku', 'name', 'base_unit']),
                'units' => $p->units->map->only(['id', 'name', 'base_qty', 'default_purchase'])->values(),
                'layer_type_id' => ($assigned[$p->id] ?? null)?->pallet_layer_type_id,
                'carton_unit_id' => ($assigned[$p->id] ?? null)?->carton_unit_id,
                'proposed_carton_id' => ($proposal = CartonPack::propose($p))['unit']?->id,
                'carton_problem' => $proposal['problem'],
            ])->values() : [],
        ];
    }

    public function storeSpec(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->saveSpec(new PalletSpec(['supplier_id' => $supplier->id]), $this->validatedSpec($request, $supplier));

        return back()->with('success', 'Pallet spec added.');
    }

    public function updateSpec(Request $request, Supplier $supplier, PalletSpec $spec): RedirectResponse
    {
        abort_unless($spec->supplier_id === $supplier->id, 404);
        $data = $this->validatedSpec($request, $supplier, $spec);
        if (! $data['is_active'] && $supplier->min_order_pallets && $supplier->pallet_spec_id === $spec->id) {
            throw ValidationException::withMessages(['is_active' => 'The minimum order uses this spec. Clear the minimum or choose another spec first.']);
        }
        $this->saveSpec($spec, $data);

        return back()->with('success', "Pallet spec {$spec->name} saved.");
    }

    public function minimum(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validate([
            'min_order_pallets' => ['nullable', 'integer', 'min:1', 'max:100'],
            'pallet_spec_id' => ['nullable', 'required_with:min_order_pallets', 'integer',
                Rule::exists('pallet_specs', 'id')->where('supplier_id', $supplier->id)->where('is_active', true)],
        ], ['pallet_spec_id.required_with' => 'Choose the pallet spec the minimum uses.', 'pallet_spec_id.exists' => 'Choose an active pallet spec.']);
        $supplier->update($data);

        $spec = $supplier->refresh()->palletSpec;
        $missing = $supplier->min_order_pallets && $spec ? $this->products->missing($this->products->for($supplier, $spec), $spec) : [];

        return back()->with('success', $supplier->min_order_pallets ? "Minimum order set to {$supplier->min_order_pallets} pallet(s)." : 'No pallet minimum: POs are not checked.')
            ->with('warning', $missing === [] ? null : count($missing).' product(s) are missing a layer type or carton pack. A PO with any of them is blocked until it\'s fixed or overridden: '
                .collect($missing)->take(10)->pluck('sku')->implode(', ').(count($missing) > 10 ? '…' : '.'));
    }

    /** Set the layer type and carton pack of any number of products at once. */
    public function assign(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validate([
            'pallet_spec_id' => ['required', 'integer', Rule::exists('pallet_specs', 'id')->where('supplier_id', $supplier->id)],
            'products' => ['required', 'array', 'min:1', 'max:500'],
            'products.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'products.*.layer_type_id' => ['nullable', 'integer', Rule::exists('pallet_layer_types', 'id')->where('pallet_spec_id', (int) $request->input('pallet_spec_id'))],
            'products.*.carton_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
        ]);
        $owners = ProductUnit::whereIn('id', array_filter(array_column($data['products'], 'carton_unit_id')))->pluck('product_id', 'id');
        foreach ($data['products'] as $i => $row) {
            if (($row['carton_unit_id'] ?? null) && (int) $owners[$row['carton_unit_id']] !== (int) $row['product_id']) {
                throw ValidationException::withMessages(["products.{$i}.carton_unit_id" => "That carton pack isn't one of the product's packs."]);
            }
        }

        DB::transaction(function () use ($data) {
            foreach ($data['products'] as $row) {
                $key = ['pallet_spec_id' => $data['pallet_spec_id'], 'product_id' => $row['product_id']];
                $values = ['pallet_layer_type_id' => $row['layer_type_id'] ?? null, 'carton_unit_id' => $row['carton_unit_id'] ?? null];
                array_filter($values) ? PalletProductAssignment::updateOrCreate($key, $values) : PalletProductAssignment::where($key)->first()?->delete();
            }
        });

        return back()->with('success', count($data['products']).' product(s) saved.');
    }

    /** @return array<string, mixed> */
    private function validatedSpec(Request $request, Supplier $supplier, ?PalletSpec $spec = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('pallet_specs')->where('supplier_id', $supplier->id)->ignore($spec?->id)],
            'layers' => ['required', 'integer', 'min:1', 'max:100'],
            'max_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
            'layer_types' => ['required', 'array', 'min:1', 'max:50'],
            'layer_types.*.id' => ['nullable', 'integer', Rule::exists('pallet_layer_types', 'id')->where('pallet_spec_id', $spec?->id ?? 0)],
            'layer_types.*.name' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'layer_types.*.cartons_per_layer' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);
    }

    private function saveSpec(PalletSpec $spec, array $data): void
    {
        DB::transaction(function () use ($spec, $data) {
            $spec->fill(collect($data)->except('layer_types')->all())->save();
            $keep = array_filter(array_column($data['layer_types'], 'id'));
            foreach ($spec->layerTypes()->whereNotIn('id', $keep)->withCount('assignments')->get() as $gone) {
                if ($gone->assignments_count > 0) {
                    throw ValidationException::withMessages(['layer_types' => "{$gone->name} still has {$gone->assignments_count} product(s). Move them to another layer type first."]);
                }
                $gone->delete();
            }
            foreach ($data['layer_types'] as $row) {
                $spec->layerTypes()->updateOrCreate(['id' => $row['id'] ?? null], ['name' => $row['name'], 'cartons_per_layer' => $row['cartons_per_layer']]);
            }
        });
    }
}
