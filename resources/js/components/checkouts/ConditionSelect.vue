<script setup lang="ts">
import { NativeSelect } from '@/components/ui/native-select';
import type { EquipmentCondition } from '@/types';

/**
 * Native condition select for multipart custody forms (handover, return, inspection, QR checkout).
 *
 * The selection lives in state (`v-model`, or `default-value` when uncontrolled) so re-renders of the
 * surrounding Inertia form, such as ticking a line or a failed submit, never revert it.
 */
defineProps<{
    id: string;
    name: string;
    label: string;
    defaultValue?: EquipmentCondition;
    modelValue?: EquipmentCondition;
    disabled?: boolean;
}>();

const emit = defineEmits<{
    'update:modelValue': [condition: EquipmentCondition];
}>();

const conditionOptions: Array<{ value: EquipmentCondition; label: string }> = [
    { value: 'good', label: 'Bon' },
    { value: 'worn', label: 'Usé mais utilisable' },
    { value: 'damaged_usable', label: 'Endommagé mais utilisable' },
    { value: 'unusable', label: 'Inutilisable' },
    { value: 'missing', label: 'Perdu / manquant' },
];
</script>

<template>
    <div class="grid min-w-0 gap-2">
        <label :for="id" class="text-sm font-medium">{{ label }}</label>
        <NativeSelect
            :id="id"
            :name="name"
            :disabled="disabled"
            :model-value="modelValue"
            :default-value="defaultValue"
            class="min-h-11"
            @update:model-value="
                emit('update:modelValue', $event as EquipmentCondition)
            "
        >
            <option
                v-for="option in conditionOptions"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </option>
        </NativeSelect>
    </div>
</template>
