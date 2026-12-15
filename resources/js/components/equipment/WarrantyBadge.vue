<script setup lang="ts">
import { ShieldAlert, ShieldCheck } from '@lucide/vue';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';

/**
 * Warranty state of an equipment item. The server only sends `warranty_until` to station managers,
 * so the badge renders nothing for everyone else.
 */
/** `compact` shows only the shield icon, with the full wording as a tooltip and for screen readers. */
const props = defineProps<{
    warrantyUntil?: string | null;
    compact?: boolean;
}>();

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
    <span
        v-if="warrantyDate && compact"
        class="shrink-0"
        :class="expired ? 'text-kizai-terracotta' : 'text-muted-foreground'"
        :title="
            expired
                ? `Garantie échue le ${dateLabel}`
                : `Garantie jusqu’au ${dateLabel}`
        "
    >
        <ShieldAlert v-if="expired" class="size-4" aria-hidden="true" />
        <ShieldCheck v-else class="size-4" aria-hidden="true" />
        <span class="sr-only">{{
            expired
                ? `Garantie échue le ${dateLabel}`
                : `Garantie jusqu’au ${dateLabel}`
        }}</span>
    </span>
    <Badge
        v-else-if="warrantyDate && expired"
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
