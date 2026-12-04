<script setup lang="ts">
import { Gauge } from '@lucide/vue';
import { computed } from 'vue';
import { Input } from '@/components/ui/input';
import { formatKilometres } from '@/components/vehicles/vehicleLabels';

/**
 * Optional odometer reading of a van's chassis line (handover, return or inspection).
 * The value never blocks the form: it is only checked against the van's last known reading.
 */
const props = withDefaults(
    defineProps<{
        id: string;
        name: string;
        label: string;
        plate: string;
        /** Last known odometer of the van: a lower reading is refused by the server. */
        lastReading?: number | null;
        disabled?: boolean;
        placeholder?: string;
    }>(),
    { lastReading: null, disabled: false, placeholder: undefined },
);

const hintId = computed(() => `${props.id}-hint`);
</script>

<template>
    <div
        class="bg-muted/40 grid min-w-0 gap-2 rounded-lg border border-dashed p-3"
    >
        <label :for="id" class="flex items-center gap-2 text-sm font-medium">
            <Gauge class="text-primary size-4" aria-hidden="true" />
            {{ label }} (facultatif)
        </label>
        <Input
            :id="id"
            :name="name"
            type="number"
            inputmode="numeric"
            :min="lastReading ?? 0"
            step="1"
            :disabled="disabled"
            :placeholder="
                placeholder ?? (lastReading ? String(lastReading) : 'km')
            "
            :aria-describedby="hintId"
            class="min-h-11 max-w-56"
        />
        <p :id="hintId" class="text-muted-foreground text-xs">
            Véhicule {{ plate }}
            <template v-if="lastReading">
                · dernier relevé {{ formatKilometres(lastReading) }}</template
            >. Laissez vide si vous n’avez pas relevé le compteur.
        </p>
    </div>
</template>
