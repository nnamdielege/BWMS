<script setup lang="ts">
// Next-day delivery: the portal said so, or the date is one of the area's next-day weekdays (Order::isNextDay()).
defineProps<{ delivery?: { next_day: boolean; cutoff_at?: string | null } | null }>();
</script>

<template>
    <span
        v-if="delivery?.next_day"
        class="whitespace-nowrap rounded bg-violet-100 px-1.5 py-0.5 text-xs font-normal text-violet-900 dark:bg-violet-950 dark:text-violet-200"
        :title="delivery.cutoff_at ? `Ordered for next-day delivery; cut-off ${delivery.cutoff_at}` : 'Next-day delivery'"
        >Next-day</span
    >
</template>
