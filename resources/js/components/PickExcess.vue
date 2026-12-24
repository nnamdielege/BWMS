<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

export type ExcessRow = {
    order_line_id: number;
    order: { id: number; number: string; customer: string | null };
    sku: string;
    name: string;
    picked_base: number;
    needed_base: number;
    picked: string;
    needed: string;
    excess: string;
    return_to: { bin: string; lot: string | null; qty: string }[];
};

const props = defineProps<{ pickListId: number; rows: ExcessRow[] }>();

const saving = ref(false);
const bins = (r: ExcessRow) => r.return_to.map((b) => `${b.qty} to ${b.bin}${b.lot ? ` (lot ${b.lot})` : ''}`).join(', ');
const decide = (r: ExcessRow, choice: 'returned' | 'sent') => {
    const question = choice === 'returned' ? `Have you put back ${bins(r)}?` : `Send all ${r.picked} of ${r.sku}? The order now needs only ${r.needed}.`;
    if (!confirm(question)) return;
    saving.value = true;
    router.post(
        route('pick-lists.excess', [props.pickListId, r.order_line_id]),
        { choice, picked_base: r.picked_base, needed_base: r.needed_base },
        { preserveScroll: true, onFinish: () => (saving.value = false) },
    );
};
</script>

<template>
    <div v-for="r in rows" :key="r.order_line_id" role="alert" class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-200">
        <div class="font-semibold">{{ r.order.number }} was changed after picking. It can't be dispatched yet.</div>
        <div class="mt-1">
            {{ r.name }} <span class="font-mono text-xs">{{ r.sku }}</span>
        </div>
        <div class="tabular-nums">
            Picked <b>{{ r.picked }}</b> · order now needs <b>{{ r.needed }}</b> · <b>{{ r.excess }}</b> too many
        </div>
        <div class="mt-2 grid gap-2 sm:grid-cols-2">
            <button type="button" class="min-h-12 rounded-lg bg-primary px-3 py-2 font-semibold text-primary-foreground disabled:opacity-50" :disabled="saving" @click="decide(r, 'returned')">
                Returned {{ bins(r) }}
            </button>
            <button type="button" class="min-h-12 rounded-lg border border-current px-3 py-2 font-semibold disabled:opacity-50" :disabled="saving" @click="decide(r, 'sent')">
                Send all {{ r.picked }}
            </button>
        </div>
    </div>
</template>
