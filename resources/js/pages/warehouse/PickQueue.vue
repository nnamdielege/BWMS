<script setup lang="ts">
import HeldBadge, { type Hold } from '@/components/HeldBadge.vue';
import InputError from '@/components/InputError.vue';
import MovedBadge from '@/components/MovedBadge.vue';
import NextDayBadge from '@/components/NextDayBadge.vue';
import SourceBadge from '@/components/SourceBadge.vue';
import WaitingForStock, { type StockWait } from '@/components/WaitingForStock.vue';
import WarehouseLayout from '@/layouts/WarehouseLayout.vue';
import { dayGroups } from '@/lib/deliveryDays';
import { useAutoRefresh } from '@/lib/useAutoRefresh';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

type Run = {
    id: number;
    date: string;
    label: string;
    area: string;
    waiting: number;
    active: number;
    orders: { id: number; number: string; customer: string | null; channel: string; moved_from: string | null; delivery: { next_day: boolean; cutoff_at: string | null } | null; hold: Hold | null; oversold_skus: string[] }[];
    held: number;
    waiting_stock: StockWait[];
    lists: { id: number; number: string; claimed_by: string | null; mine: boolean; lines: number; stage: { key: string; label: string } }[];
};
const props = defineProps<{
    today: string;
    canCancel: boolean;
    runs: Run[];
    unassigned: { id: number; number: string; customer: string | null; channel: string; postcode: string | null; suburb: string | null }[];
}>();

useAutoRefresh(['runs', 'unassigned']);

const errors = computed(() => usePage().props.errors as Record<string, string>);
const groups = computed(() => dayGroups(props.runs, (r) => r.date, props.today));
const start = (run: Run) => router.post(route('pick.start', run.id));
const claim = (id: number, takeOver = false) => {
    if (takeOver && !confirm('Someone else is picking this list. Take it over?')) return;
    router.post(route('pick.claim', id), { take_over: takeOver });
};
</script>

<template>
    <Head title="Pick & pack (phone/handheld)" />
    <WarehouseLayout>
        <InputError :message="errors.pick || errors.order" class="mb-3" />

        <section v-for="group in groups" :key="group.key" class="mb-5">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide" :class="group.overdue ? 'text-red-700 dark:text-red-300' : 'text-muted-foreground'">{{ group.label }}</h2>
            <div v-for="run in group.items" :key="run.id" class="mb-3 rounded-xl border p-3">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="text-base font-semibold">{{ group.overdue ? run.label : run.area }}</div>
                        <div class="text-sm text-muted-foreground">{{ run.active }} order(s) · {{ run.waiting }} waiting to pick</div>
                        <div v-if="run.held" class="mt-1 text-xs font-semibold text-amber-900 dark:text-amber-200">HELD: {{ run.held }} waiting for payment</div>
                    </div>
                    <Link :href="route('pick.manifest', run.id)" class="rounded-md border px-3 py-2 text-sm">Manifest</Link>
                </div>

                <ul v-if="run.orders.length" class="mt-2 space-y-1 text-sm">
                    <li v-for="o in run.orders" :key="o.id" class="flex items-center justify-between gap-2">
                        <span class="min-w-0 truncate"><span class="font-mono">{{ o.number }}</span> {{ o.customer }}</span>
                        <span class="flex shrink-0 items-center gap-1"><span v-if="o.oversold_skus.length" class="rounded bg-red-100 px-1.5 text-xs font-semibold text-red-800 dark:bg-red-950 dark:text-red-200">Oversold: {{ o.oversold_skus.join(', ') }}</span><HeldBadge :hold="o.hold" /><MovedBadge :from="o.moved_from" /><NextDayBadge :delivery="o.delivery" /><SourceBadge :channel="o.channel" /></span>
                    </li>
                </ul>

                <div v-for="l in run.lists" :key="l.id" class="mt-3 flex items-center justify-between gap-2 rounded-lg bg-muted/60 p-2">
                    <div class="text-sm">
                        <span class="font-mono">{{ l.number }}</span> · {{ l.stage.label }}
                        <div class="text-xs text-muted-foreground">{{ l.claimed_by ? (l.mine ? 'You' : l.claimed_by) : 'Not claimed' }}</div>
                    </div>
                    <button v-if="!l.claimed_by || l.mine" class="h-12 rounded-lg bg-primary px-4 font-semibold text-primary-foreground" @click="claim(l.id)">
                        {{ l.mine ? 'Continue' : 'Start' }}
                    </button>
                    <button v-else class="h-12 rounded-lg border px-4 text-sm" @click="claim(l.id, true)">Take over</button>
                </div>

                <WaitingForStock :orders="run.waiting_stock" :can-cancel="canCancel" class="mt-3" />

                <button v-if="run.waiting" class="mt-3 h-12 w-full rounded-lg bg-primary font-semibold text-primary-foreground" @click="start(run)">
                    Pick {{ run.waiting }} new order(s)
                </button>
            </div>
        </section>

        <p v-if="!groups.length" class="py-8 text-center text-muted-foreground">No runs waiting.</p>

        <section v-if="unassigned.length" class="mt-6 rounded-xl border border-amber-300 p-3 dark:border-amber-800">
            <h2 class="mb-1 font-semibold text-amber-800 dark:text-amber-200">Orders without a run ({{ unassigned.length }})</h2>
            <p class="mb-2 text-sm text-muted-foreground">Their address matches no delivery area. Set the run on the order, or add the postcode in Settings → Delivery areas.</p>
            <ul class="space-y-1 text-sm">
                <li v-for="o in unassigned" :key="o.id">
                    <Link :href="route('orders.show', o.id)" class="font-mono underline">{{ o.number }}</Link>
                    {{ o.customer }} <span class="text-muted-foreground">{{ o.suburb }} {{ o.postcode }}</span> <SourceBadge :channel="o.channel" />
                </li>
            </ul>
        </section>
    </WarehouseLayout>
</template>
