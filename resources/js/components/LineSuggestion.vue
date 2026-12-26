<script setup lang="ts">
import { type LineSuggestion } from '@/lib/pallets';
import { computed } from 'vue';

/** Under a PO line: what sales suggested, what was added to fill the pallet, and a warning when that is a lot of stock. */
const props = defineProps<{ suggestion: LineSuggestion; qtyBase: number }>();

const toppedUp = computed(() => props.suggestion.suggested_base + props.suggestion.added_base);
</script>

<template>
    <div class="text-xs text-muted-foreground" data-test="line-suggestion">
        Suggested {{ suggestion.suggested_packs }} {{ suggestion.pack
        }}<template v-if="suggestion.added_cartons">
            ·
            <span class="font-medium"
                >+{{ suggestion.added_cartons }} {{ suggestion.added_cartons === 1 ? 'carton' : 'cartons' }} to fill the pallet</span
            >
        </template>
        <template v-if="qtyBase !== toppedUp"> · changed since</template>
        <div v-if="suggestion.over_cover && qtyBase >= toppedUp" class="font-medium text-amber-700 dark:text-amber-400">
            About {{ suggestion.cover_weeks }} weeks of stock with this PO, over the {{ suggestion.limit_weeks }}-week limit.
        </div>
    </div>
</template>
