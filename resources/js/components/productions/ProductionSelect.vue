<script setup lang="ts">
import {
    formatProductionDays,
    productionLabel,
} from '@/components/productions/productionLabels';
import { NativeSelect } from '@/components/ui/native-select';
import type { ProductionOption } from '@/types';

/**
 * Optional production of a reservation or QR checkout (« Sans production » by default).
 *
 * The selection lives in state (`v-model`), so re-renders of the surrounding Inertia form never revert it.
 */
defineProps<{
    id: string;
    name: string;
    productions: ProductionOption[];
}>();

const selected = defineModel<string>({ default: '' });
</script>

<template>
    <NativeSelect :id="id" v-model="selected" :name="name" class="min-h-11">
        <option value="">Sans production</option>
        <option
            v-for="production in productions"
            :key="production.id"
            :value="production.id"
        >
            {{ productionLabel(production) }} ({{
                formatProductionDays(production.starts_on, production.ends_on)
            }})
        </option>
    </NativeSelect>
</template>
