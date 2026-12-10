<script setup lang="ts">
import { Check, Pipette } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { defaultCategoryColor } from './types';

const props = defineProps<{ initial: string | null; error?: string }>();
const color = ref(props.initial?.toLowerCase() ?? '');
const picker = computed({
    get: () => color.value || defaultCategoryColor,
    set: (value: string) => (color.value = value),
});
const palette = [
    { color: defaultCategoryColor, name: 'Jade' },
    { color: '#3865de', name: 'Bleu' },
    { color: '#7749bf', name: 'Violet' },
    { color: '#b84475', name: 'Rose' },
    { color: '#ba572f', name: 'Terracotta' },
    { color: '#aa7723', name: 'Ocre' },
];
</script>

<template>
    <fieldset class="grid gap-3">
        <legend class="mb-2 text-sm font-medium">Couleur</legend>
        <input v-model="color" type="hidden" name="color" />
        <div class="flex flex-wrap items-center gap-2">
            <button
                v-for="swatch in palette"
                :key="swatch.color"
                type="button"
                :aria-label="swatch.name"
                :title="swatch.name"
                :aria-pressed="color === swatch.color"
                class="aria-pressed:ring-ring grid size-8 place-items-center rounded-full border border-black/10 text-white aria-pressed:ring-2 aria-pressed:ring-offset-2"
                :style="{ backgroundColor: swatch.color }"
                @click="color = swatch.color"
            >
                <Check v-if="color === swatch.color" class="size-4" />
            </button>
            <label
                class="focus-within:ring-ring relative grid size-8 cursor-pointer place-items-center overflow-hidden rounded-full border focus-within:ring-2"
                title="Couleur personnalisée"
            >
                <Pipette class="size-4" />
                <input
                    v-model="picker"
                    type="color"
                    aria-label="Couleur personnalisée"
                    class="absolute inset-0 h-full w-full cursor-pointer opacity-0"
                />
            </label>
        </div>
        <div class="text-muted-foreground flex items-center gap-3 text-xs">
            <span
                class="size-3 rounded-full border"
                :style="{ backgroundColor: color || 'transparent' }"
            />
            <span class="font-mono">{{
                color ? color.toUpperCase() : 'Sans couleur'
            }}</span>
            <button
                v-if="color"
                type="button"
                class="text-primary underline underline-offset-2"
                @click="color = ''"
            >
                Retirer la couleur
            </button>
        </div>
        <InputError :message="error" />
    </fieldset>
</template>
