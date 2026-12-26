<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import ProductPicker, { type PickedProduct } from '@/components/ProductPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type LayerType = { id: number | null; name: string; cartons_per_layer: number | null };
type Spec = { id: number; name: string; layers: number; max_weight_kg: string | null; is_active: boolean; layer_types: LayerType[] };
type Row = {
    id: number;
    sku: string;
    name: string;
    base_unit: string;
    units: { id: number; name: string; base_qty: number; default_purchase: boolean }[];
    layer_type_id: number | null;
    carton_unit_id: number | null;
    proposed_carton_id: number | null;
    carton_problem: string | null;
};
export interface SupplierPalletProps {
    specs: Spec[];
    min_order_pallets: number | null;
    pallet_spec_id: number | null;
    assign_spec_id: number | null;
    products: Row[];
}

const props = defineProps<{ supplierId: number; pallets: SupplierPalletProps; readOnly: boolean }>();

// Spec and layer types. One spec is edited at a time; "New spec" starts a blank one.
const blank = () => ({
    name: '',
    layers: null as number | null,
    max_weight_kg: null as string | null,
    is_active: true,
    layer_types: [{ id: null, name: '', cartons_per_layer: null }] as LayerType[],
});
const toForm = (s?: Spec) =>
    s
        ? {
              name: s.name,
              layers: s.layers as number | null,
              max_weight_kg: s.max_weight_kg,
              is_active: s.is_active,
              layer_types: s.layer_types.map((t) => ({ ...t })),
          }
        : blank();
const editing = ref<number | null>(props.pallets.assign_spec_id);
const spec = useForm(toForm(props.pallets.specs.find((s) => s.id === editing.value)));
const pickSpec = (id: number | null) => {
    editing.value = id;
    Object.assign(spec, toForm(props.pallets.specs.find((s) => s.id === id)));
    spec.clearErrors();
};
const saveSpec = () => {
    if (editing.value) spec.put(route('suppliers.pallet-specs.update', [props.supplierId, editing.value]), { preserveScroll: true });
    else spec.post(route('suppliers.pallet-specs.store', props.supplierId), { preserveScroll: true });
};
watch(
    () => props.pallets.specs,
    (specs) => pickSpec(specs.some((s) => s.id === editing.value) ? editing.value : (specs[specs.length - 1]?.id ?? null)),
);

// Minimum order.
const minimum = useForm({ min_order_pallets: props.pallets.min_order_pallets, pallet_spec_id: props.pallets.pallet_spec_id });
const saveMinimum = () =>
    minimum
        .transform((d) => ({ ...d, min_order_pallets: d.min_order_pallets || null }))
        .put(route('suppliers.pallet-minimum', props.supplierId), { preserveScroll: true });

// Product assignments, on the spec the minimum uses (else the first).
const rows = ref<Row[]>([]);
const selected = ref<number[]>([]);
const filter = ref('');
watch(
    () => props.pallets.products,
    (list) => {
        rows.value = list.map((r) => ({ ...r }));
        selected.value = [];
    },
    { immediate: true },
);
const assignSpec = computed(() => props.pallets.specs.find((s) => s.id === props.pallets.assign_spec_id) ?? null);
const shown = computed(() => {
    const q = filter.value.trim().toLowerCase();
    return rows.value.filter((r) => !q || `${r.sku} ${r.name}`.toLowerCase().includes(q));
});
const saved = (r: Row) => props.pallets.products.find((p) => p.id === r.id);
const changed = computed(() =>
    rows.value.filter((r) => r.layer_type_id !== (saved(r)?.layer_type_id ?? null) || r.carton_unit_id !== (saved(r)?.carton_unit_id ?? null)),
);
const missing = computed(() => props.pallets.products.filter((r) => !r.layer_type_id || !r.carton_unit_id));
const allShown = computed({
    get: () => shown.value.length > 0 && shown.value.every((r) => selected.value.includes(r.id)),
    set: (on: boolean) => (selected.value = on ? shown.value.map((r) => r.id) : []),
});
const bulkType = ref<number | null>(null);
const bulkCarton = ref<'keep' | 'proposed' | 'default'>('proposed');
const applyBulk = () => {
    for (const r of rows.value.filter((x) => selected.value.includes(x.id))) {
        if (bulkType.value) r.layer_type_id = bulkType.value;
        if (bulkCarton.value === 'proposed') r.carton_unit_id = r.carton_unit_id ?? r.proposed_carton_id;
        if (bulkCarton.value === 'default') r.carton_unit_id = r.units.find((u) => u.default_purchase)?.id ?? r.carton_unit_id;
    }
};
const addProduct = (p: PickedProduct) => {
    if (!rows.value.some((r) => r.id === p.id))
        rows.value.push({
            id: p.id,
            sku: p.sku,
            name: p.name,
            base_unit: p.base_unit,
            units: p.units,
            layer_type_id: null,
            carton_unit_id: null,
            proposed_carton_id: null,
            carton_problem: null,
        });
};
const assignment = useForm({
    pallet_spec_id: null as number | null,
    products: [] as { product_id: number; layer_type_id: number | null; carton_unit_id: number | null }[],
});
const saveAssignments = () => {
    assignment.pallet_spec_id = props.pallets.assign_spec_id;
    assignment.products = changed.value.map((r) => ({ product_id: r.id, layer_type_id: r.layer_type_id, carton_unit_id: r.carton_unit_id }));
    assignment.put(route('suppliers.pallet-assignments', props.supplierId), { preserveScroll: true });
};
const firstError = (errors: Record<string, string>) => Object.values(errors)[0];
</script>

<template>
    <section class="max-w-5xl space-y-6 border-t p-4 text-sm" data-test="supplier-pallets">
        <div>
            <h2 class="text-base font-semibold">Pallet &amp; minimum order</h2>
            <p class="text-muted-foreground">
                For suppliers with a minimum order in pallets. Leave the minimum empty and purchase orders aren't checked.
            </p>
        </div>

        <form class="space-y-3" @submit.prevent="saveSpec">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="font-semibold">Pallet spec</h3>
                <select
                    v-if="pallets.specs.length"
                    :value="editing ?? ''"
                    class="h-8 rounded-md border bg-background px-2"
                    aria-label="Pallet spec to edit"
                    @change="pickSpec(Number(($event.target as HTMLSelectElement).value) || null)"
                >
                    <option v-for="s in pallets.specs" :key="s.id" :value="s.id">{{ s.name }}{{ s.is_active ? '' : ' (inactive)' }}</option>
                    <option v-if="!readOnly" value="">New spec…</option>
                </select>
            </div>
            <fieldset v-if="!readOnly || editing" :disabled="readOnly" class="space-y-3">
                <div class="grid gap-3 sm:grid-cols-4">
                    <div class="grid gap-1">
                        <Label for="spec-name">Name</Label><Input id="spec-name" v-model="spec.name" required /><InputError
                            :message="spec.errors.name"
                        />
                    </div>
                    <div class="grid gap-1">
                        <Label for="spec-layers">Layers per pallet</Label
                        ><Input id="spec-layers" v-model.number="spec.layers as number" type="number" min="1" required /><InputError
                            :message="spec.errors.layers"
                        />
                    </div>
                    <div class="grid gap-1">
                        <Label for="spec-weight">Maximum weight (kg)</Label
                        ><Input id="spec-weight" v-model="spec.max_weight_kg as string" type="number" min="0" step="0.01" />
                        <span class="text-xs text-muted-foreground">For reference only. Not checked.</span>
                    </div>
                    <label class="flex items-center gap-2 sm:pt-6"><input v-model="spec.is_active" type="checkbox" /> Active</label>
                </div>
                <div class="space-y-2">
                    <Label>Layer types</Label>
                    <div v-for="(t, i) in spec.layer_types" :key="i" class="flex flex-wrap items-center gap-2">
                        <Input v-model="t.name" class="h-8 w-56" placeholder="Name" :aria-label="`Layer type ${i + 1} name`" required />
                        <Input
                            v-model.number="t.cartons_per_layer as number"
                            type="number"
                            min="1"
                            class="h-8 w-24"
                            :aria-label="`Layer type ${i + 1} cartons per layer`"
                            required
                        />
                        <span class="text-muted-foreground"
                            >cartons per layer<template v-if="t.cartons_per_layer && spec.layers"
                                >, {{ t.cartons_per_layer * spec.layers }} per full pallet</template
                            ></span
                        >
                        <Button v-if="spec.layer_types.length > 1" type="button" size="sm" variant="ghost" @click="spec.layer_types.splice(i, 1)"
                            >Remove</Button
                        >
                    </div>
                    <Button type="button" size="sm" variant="outline" @click="spec.layer_types.push({ id: null, name: '', cartons_per_layer: null })"
                        >Add layer type</Button
                    >
                </div>
                <InputError :message="spec.errors.is_active || spec.errors.layer_types || firstError(spec.errors as Record<string, string>)" />
                <Button v-if="!readOnly" type="submit" size="sm" :disabled="spec.processing">{{ editing ? 'Save spec' : 'Add spec' }}</Button>
            </fieldset>
        </form>

        <section v-if="assignSpec" class="space-y-3">
            <h3 class="font-semibold">Products on {{ assignSpec.name }}</h3>
            <p class="text-muted-foreground">
                Each product needs a layer type and the pack that is one carton. Listed: products bought from this supplier, plus any you add.
            </p>
            <p v-if="missing.length" class="rounded-md border border-amber-300 bg-amber-50 p-2 text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                {{ missing.length }} {{ missing.length === 1 ? 'product is' : 'products are' }} missing a layer type or carton pack.
                {{
                    pallets.min_order_pallets
                        ? 'A PO with any of them is blocked until it is fixed or overridden.'
                        : 'With a minimum set, a PO with any of them would be blocked.'
                }}
            </p>
            <div v-if="!readOnly" class="flex flex-wrap items-end gap-2">
                <div class="grid gap-1">
                    <Label for="pallet-filter">Filter</Label><Input id="pallet-filter" v-model="filter" class="h-8 w-48" placeholder="SKU or name" />
                </div>
                <div class="grid gap-1">
                    <Label for="bulk-type">Layer type for selected</Label>
                    <select id="bulk-type" v-model="bulkType" class="h-8 rounded-md border bg-background px-2">
                        <option :value="null">Leave as is</option>
                        <option v-for="t in assignSpec.layer_types" :key="t.id ?? 0" :value="t.id">{{ t.name }} ({{ t.cartons_per_layer }})</option>
                    </select>
                </div>
                <div class="grid gap-1">
                    <Label for="bulk-carton">Carton pack for selected</Label>
                    <select id="bulk-carton" v-model="bulkCarton" class="h-8 rounded-md border bg-background px-2">
                        <option value="proposed">Fill in clear Carton / Case packs</option>
                        <option value="default">Use each default purchase pack</option>
                        <option value="keep">Leave as is</option>
                    </select>
                </div>
                <Button type="button" size="sm" variant="outline" :disabled="!selected.length" @click="applyBulk"
                    >Apply to {{ selected.length }} selected</Button
                >
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="border-b text-muted-foreground">
                        <tr>
                            <th v-if="!readOnly" class="w-8 py-1"><input v-model="allShown" type="checkbox" aria-label="Select all shown" /></th>
                            <th class="py-1">Product</th>
                            <th>Layer type</th>
                            <th>Carton pack</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in shown" :key="r.id" class="border-b align-top">
                            <td v-if="!readOnly" class="py-1">
                                <input v-model="selected" type="checkbox" :value="r.id" :aria-label="`Select ${r.sku}`" />
                            </td>
                            <td class="py-1">
                                <span class="font-mono">{{ r.sku }}</span> {{ r.name }}
                            </td>
                            <td class="py-1">
                                <select
                                    v-model="r.layer_type_id"
                                    :disabled="readOnly"
                                    class="h-8 rounded-md border bg-background px-1"
                                    :aria-label="`Layer type of ${r.sku}`"
                                >
                                    <option :value="null">Not set</option>
                                    <option v-for="t in assignSpec.layer_types" :key="t.id ?? 0" :value="t.id">{{ t.name }}</option>
                                </select>
                            </td>
                            <td class="py-1">
                                <select
                                    v-model="r.carton_unit_id"
                                    :disabled="readOnly"
                                    class="h-8 rounded-md border bg-background px-1"
                                    :aria-label="`Carton pack of ${r.sku}`"
                                >
                                    <option :value="null">Not set</option>
                                    <option v-for="u in r.units" :key="u.id" :value="u.id">{{ u.name }} ×{{ u.base_qty }}</option>
                                </select>
                                <div v-if="!r.carton_unit_id && r.carton_problem" class="text-xs text-amber-700 dark:text-amber-400">
                                    Unclear: {{ r.carton_problem }}
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!shown.length">
                            <td :colspan="readOnly ? 3 : 4" class="py-4 text-center text-muted-foreground">
                                {{ rows.length ? 'No product matches the filter.' : 'No products yet. Add one below.' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <InputError :message="firstError(assignment.errors as Record<string, string>)" />
            <div v-if="!readOnly" class="flex flex-wrap items-center gap-3">
                <Button type="button" size="sm" :disabled="!changed.length || assignment.processing" @click="saveAssignments"
                    >Save {{ changed.length || '' }} product changes</Button
                >
                <ProductPicker class="w-80" placeholder="Add another product: SKU or name" @pick="addProduct" />
            </div>
        </section>

        <form v-if="pallets.specs.length" class="space-y-3" @submit.prevent="saveMinimum">
            <h3 class="font-semibold">Minimum order</h3>
            <fieldset :disabled="readOnly" class="flex flex-wrap items-end gap-3">
                <div class="grid gap-1">
                    <Label for="min-pallets">Minimum (pallets)</Label
                    ><Input
                        id="min-pallets"
                        v-model.number="minimum.min_order_pallets as number"
                        type="number"
                        min="1"
                        class="h-8 w-28"
                        placeholder="none"
                    />
                </div>
                <div class="grid gap-1">
                    <Label for="min-spec">Pallet spec</Label>
                    <select id="min-spec" v-model="minimum.pallet_spec_id" class="h-8 rounded-md border bg-background px-2">
                        <option :value="null">None</option>
                        <option v-for="s in pallets.specs.filter((x) => x.is_active)" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </div>
                <Button v-if="!readOnly" type="submit" size="sm" :disabled="minimum.processing">Save minimum</Button>
            </fieldset>
            <InputError :message="minimum.errors.min_order_pallets || minimum.errors.pallet_spec_id" />
        </form>
    </section>
</template>
