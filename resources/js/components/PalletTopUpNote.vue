<script setup lang="ts">
import { type PalletTopUp } from '@/lib/pallets';

/** On a PO made from reorder suggestions: what was added to reach the pallet minimum, or why nothing was. */
defineProps<{ topUp: PalletTopUp }>();
</script>

<template>
    <p v-if="topUp.status === 'filled'" class="text-sm text-muted-foreground" data-test="pallet-top-up">
        {{ topUp.cartons }} {{ topUp.cartons === 1 ? 'carton was' : 'cartons were' }} added to the suggestion to reach the pallet minimum. Each line
        shows what was suggested and what was added.
    </p>
    <div
        v-else
        class="rounded-md border border-amber-300 bg-amber-50 p-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100"
        data-test="pallet-top-up"
    >
        <p class="font-medium">Not topped up to the pallet minimum. These are the quantities suggested from sales.</p>
        <ul>
            <li v-for="r in topUp.reasons" :key="r">{{ r }}</li>
        </ul>
    </div>
</template>
