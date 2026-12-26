<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { postJson, type PalletCheck, type PalletFill, type PalletLineProduct } from '@/lib/pallets';
import { computed, ref, watch } from 'vue';

/** Cartons to add to the form for one product. Nothing is saved until the buyer saves the PO. */
export type ExtraCartons = { product: PalletLineProduct; cartons: number; cartonBase: number; unitId?: number; unitCost?: string; taxRate?: number };

const props = defineProps<{ check: PalletCheck; products: PalletLineProduct[]; request: Record<string, unknown> }>();
const emit = defineEmits<{ add: [extras: ExtraCartons[]] }>();

const open = ref<'round' | 'fill' | null>(null);
const productOf = (id: number) => props.products.find((p) => p.id === id);

// Round up: part layers with one product are topped up at once; with several, the buyer splits the extra cartons.
const parts = computed(() =>
    props.check.types.filter((t) => t.to_finish > 0).map((t) => ({ type: t, rows: props.check.products.filter((p) => p.layer_type_id === t.id) })),
);
const split = ref<Record<number, number>>({});
const splitTotal = (rows: PalletCheck['products']) => rows.reduce((s, r) => s + (Number(split.value[r.product_id]) || 0), 0);
const toChoose = computed(() => parts.value.filter((p) => p.rows.length > 1));
const splitReady = computed(() => toChoose.value.every((p) => splitTotal(p.rows) === p.type.to_finish));
const extrasFor = (rows: PalletCheck['products'], qty: (id: number) => number): ExtraCartons[] =>
    rows
        .filter((r) => qty(r.product_id) > 0 && productOf(r.product_id))
        .map((r) => ({
            product: productOf(r.product_id)!,
            cartons: qty(r.product_id),
            cartonBase: r.carton_unit.base_qty,
            unitId: r.carton_unit.id,
        }));
const roundUp = () => {
    if (toChoose.value.length) {
        split.value = {};
        open.value = 'round';
        return;
    }
    applyRoundUp();
};
const applyRoundUp = () => {
    emit(
        'add',
        parts.value.flatMap((p) =>
            p.rows.length === 1 ? extrasFor(p.rows, () => p.type.to_finish) : extrasFor(p.rows, (id) => Number(split.value[id]) || 0),
        ),
    );
    open.value = null;
};

// Fill pallet: whole layers suggested by the server, lowest stock cover first. The numbers stay editable.
const fill = ref<PalletFill | null>(null);
const cartons = ref<Record<number, number>>({});
const loading = ref(false);
const failed = ref(false);
const loadFill = async () => {
    loading.value = true;
    failed.value = false;
    try {
        fill.value = await postJson<PalletFill>(route('purchase-orders.pallet-fill'), props.request);
        cartons.value = Object.fromEntries(fill.value.products.map((p) => [p.product.id, p.suggested_cartons]));
        open.value = 'fill';
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
};
const applyFill = () => {
    emit(
        'add',
        (fill.value?.products ?? [])
            .filter((p) => (Number(cartons.value[p.product.id]) || 0) > 0)
            .map((p) => ({
                product: p.product,
                cartons: Number(cartons.value[p.product.id]),
                cartonBase: p.packs_per_carton * (p.product.units.find((u) => u.id === p.product_unit_id)?.base_qty ?? 1),
                unitId: p.product_unit_id,
                unitCost: p.unit_cost,
                taxRate: p.tax_rate,
            })),
    );
    open.value = null;
};
const fillTotal = computed(() => Object.values(cartons.value).reduce((s, n) => s + (Number(n) || 0), 0));

// The lines changed under an open box: its numbers no longer fit.
watch(
    () => props.check,
    () => (open.value = null),
);
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            <Button type="button" size="sm" variant="outline" :disabled="!check.part_layers" @click="roundUp">Round up layers</Button>
            <Button type="button" size="sm" variant="outline" :disabled="!check.free_layers || loading" @click="loadFill">Fill pallet</Button>
            <span v-if="failed" class="text-red-600" role="alert">Suggestions couldn't be loaded. Try again.</span>
            <span class="text-xs text-muted-foreground">These only change the lines below. Save the PO to keep them.</span>
        </div>

        <div v-if="open === 'round'" class="max-w-xl space-y-3 rounded-md border p-3">
            <div v-for="p in toChoose" :key="p.type.id" class="space-y-1">
                <p class="font-medium">
                    Share {{ p.type.to_finish }} more {{ p.type.name }} {{ p.type.to_finish === 1 ? 'carton' : 'cartons' }} between:
                </p>
                <label v-for="r in p.rows" :key="r.product_id" class="flex items-center gap-2">
                    <Input v-model.number="split[r.product_id]" type="number" min="0" :max="p.type.to_finish" class="h-8 w-20" />
                    <span
                        ><span class="font-mono">{{ productOf(r.product_id)?.sku }}</span> {{ productOf(r.product_id)?.name }}
                        <span class="text-muted-foreground">(has {{ r.cartons }})</span></span
                    >
                </label>
                <p class="text-xs text-muted-foreground">{{ splitTotal(p.rows) }} of {{ p.type.to_finish }} shared</p>
            </div>
            <div class="flex gap-2">
                <Button type="button" size="sm" :disabled="!splitReady" @click="applyRoundUp">Add cartons</Button>
                <Button type="button" size="sm" variant="ghost" @click="open = null">Cancel</Button>
            </div>
        </div>

        <div v-if="open === 'fill' && fill" class="space-y-3 rounded-md border p-3">
            <p>
                Room for {{ fill.free_layers }} more {{ fill.free_layers === 1 ? 'layer' : 'layers' }}.
                <template v-if="fill.manual">There are no recent sales to go on, so choose the cartons yourself.</template>
                <template v-else
                    >Suggested for the lowest stock cover first (available + on order, against recent sales). Change anything you like.</template
                >
            </p>
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="border-b text-muted-foreground">
                        <tr>
                            <th class="py-1">Product</th>
                            <th>Layer type</th>
                            <th class="text-right">Available</th>
                            <th class="text-right">On order</th>
                            <th class="text-right">Days cover</th>
                            <th class="w-28 pl-4">Cartons</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in fill.products" :key="p.product.id" class="border-b">
                            <td class="py-1">
                                <span class="font-mono">{{ p.product.sku }}</span> {{ p.product.name }}
                            </td>
                            <td>{{ p.layer_type }} ({{ p.cartons_per_layer }})</td>
                            <td class="text-right tabular-nums">{{ p.available }}</td>
                            <td class="text-right tabular-nums">{{ p.on_order }}</td>
                            <td class="text-right tabular-nums">{{ p.cover_days ?? 'no sales' }}</td>
                            <td class="pl-4">
                                <Input
                                    v-model.number="cartons[p.product.id]"
                                    type="number"
                                    min="0"
                                    class="h-8"
                                    :aria-label="`Cartons of ${p.product.sku}`"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="flex gap-2">
                <Button type="button" size="sm" :disabled="!fillTotal" @click="applyFill">Add to the PO</Button>
                <Button type="button" size="sm" variant="ghost" @click="open = null">Cancel</Button>
            </div>
        </div>
    </div>
</template>
