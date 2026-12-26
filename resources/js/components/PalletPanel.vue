<script setup lang="ts">
import { type PalletCheck } from '@/lib/pallets';
import { computed } from 'vue';

/** How full the pallet is. Every figure comes from the server; the slot is for the PO form's buttons. */
const props = defineProps<{ check: PalletCheck; stale?: boolean }>();

const status = computed(
    () =>
        ({
            met: { label: 'Minimum met', class: 'bg-green-100 text-green-900 dark:bg-green-950 dark:text-green-200' },
            not_met: { label: 'Below minimum', class: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200' },
            unconfirmed: { label: "Can't be confirmed", class: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200' },
        })[props.check.status],
);
const used = computed(() => props.check.types.filter((t) => t.cartons > 0));
const pct = computed(() => (props.check.required_layers ? Math.min(100, (props.check.full_layers / props.check.required_layers) * 100) : 0));
</script>

<template>
    <section class="space-y-3 rounded-lg border p-4 text-sm" :class="{ 'opacity-60': stale }" aria-live="polite" data-test="pallet-panel">
        <div class="flex flex-wrap items-baseline gap-x-6 gap-y-1">
            <h2 class="font-semibold">
                Pallet <span v-if="check.spec" class="font-normal text-muted-foreground">{{ check.spec.name }}</span>
            </h2>
            <span class="rounded px-2 py-0.5 text-xs font-semibold" :class="status.class">{{ status.label }}</span>
            <span
                ><span class="mr-1 text-muted-foreground">Full layers</span>
                <span class="font-semibold tabular-nums">{{ check.full_layers }} of {{ check.required_layers }}</span></span
            >
            <span
                ><span class="text-muted-foreground">Cartons</span> <span class="tabular-nums">{{ check.total_cartons }}</span></span
            >
            <span
                ><span class="text-muted-foreground">Pallets needed</span> <span class="tabular-nums">{{ check.pallets }}</span></span
            >
            <span class="text-xs text-muted-foreground">Minimum {{ check.min_pallets }} {{ check.min_pallets === 1 ? 'pallet' : 'pallets' }}</span>
        </div>
        <div class="h-2 overflow-hidden rounded-full bg-muted" aria-hidden="true">
            <div class="h-full" :class="check.status === 'met' ? 'bg-green-600' : 'bg-amber-500'" :style="{ width: `${pct}%` }" />
        </div>
        <ul v-if="used.length" class="space-y-0.5">
            <li v-for="t in used" :key="t.id">
                <span class="font-medium">{{ t.name }}:</span> {{ t.cartons }} {{ t.cartons === 1 ? 'carton' : 'cartons' }}, {{ t.full_layers }} full
                {{ t.full_layers === 1 ? 'layer' : 'layers'
                }}<template v-if="t.part_cartons"> + {{ t.part_cartons }} of {{ t.cartons_per_layer }} in a part layer</template>
            </li>
        </ul>
        <ul v-if="check.problems.length" class="space-y-0.5 text-red-700 dark:text-red-400">
            <li v-for="(p, i) in check.problems" :key="i">
                <template v-if="p.sku"
                    ><span class="font-mono">{{ p.sku }}</span> {{ p.name }} </template
                >{{ p.message }}
            </li>
        </ul>
        <ul v-if="check.missing.length" class="space-y-0.5 font-medium text-amber-800 dark:text-amber-300">
            <li v-for="m in check.missing" :key="m">{{ m }}</li>
        </ul>
        <ul v-if="check.warnings.length" class="space-y-0.5 text-muted-foreground">
            <li v-for="w in check.warnings" :key="w">{{ w }}</li>
        </ul>
        <slot />
    </section>
</template>
