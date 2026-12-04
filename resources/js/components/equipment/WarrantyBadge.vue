<script setup lang="ts">
import { ShieldAlert, ShieldCheck } from '@lucide/vue';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';

/**
 * Warranty state of an equipment item. The server only sends `warranty_until` to station managers,
 * so the badge renders nothing for everyone else.
 */
const props = defineProps<{ warrantyUntil?: string | null }>();

const warrantyDate = computed(() => {
    if (!props.warrantyUntil) {
        return null;
    }

    const [year, month, day] = props.warrantyUntil
        .slice(0, 10)
        .split('-')
        .map(Number);

    return new Date(year, month - 1, day);
});
const expired = computed(() => {
    if (!warrantyDate.value) {
        return false;
    }

    const today = new Date();
    today.setHours(0, 0, 0, 0);

    return warrantyDate.value < today;
});
const dateLabel = computed(() =>
    warrantyDate.value
        ? new Intl.DateTimeFormat('fr-CH', { dateStyle: 'medium' }).format(
              warrantyDate.value,
          )
        : '',
);
</script>

<template>
    <Badge
        v-if="warrantyDate && expired"
        variant="outline"
        class="border-kizai-terracotta/40 text-kizai-terracotta"
        :title="`Garantie échue le ${dateLabel}`"
    >
        <ShieldAlert aria-hidden="true" />Garantie expirée
    </Badge>
    <Badge v-else-if="warrantyDate" variant="outline">
        <ShieldCheck aria-hidden="true" />Garantie jusqu’au {{ dateLabel }}
    </Badge>
</template>
