<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Tags } from '@lucide/vue';
import { ref } from 'vue';
import EquipmentCategoryController from '@/actions/App/Http/Controllers/EquipmentCategoryController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import StationCategoryRow from './StationCategoryRow.vue';
import { defaultCategoryColor } from './types';
import type { StationCategory } from './types';

defineProps<{
    categories: StationCategory[];
    canViewEquipment: boolean;
}>();

const newCategoryColor = ref(defaultCategoryColor);

function resetNewCategoryColor(): void {
    newCategoryColor.value = defaultCategoryColor;
}
</script>

<template>
    <section class="admin-panel bg-card rounded-xl border p-5 shadow-sm">
        <div class="flex items-center gap-3">
            <Tags class="text-primary size-5" />
            <h2 class="font-semibold">Catégories de matériel</h2>
        </div>
        <Form
            v-bind="EquipmentCategoryController.store.form()"
            v-slot="{ errors, processing }"
            :options="{ preserveScroll: true }"
            reset-on-success
            class="bg-muted/30 mt-5 grid grid-cols-[1fr_5rem] gap-3 rounded-lg border p-4"
            @success="resetNewCategoryColor"
        >
            <Input
                name="name"
                required
                maxlength="120"
                aria-label="Nom de la catégorie"
                placeholder="Caméras"
                :aria-invalid="Boolean(errors.name)"
            />
            <input
                v-model="newCategoryColor"
                name="color"
                type="color"
                aria-label="Couleur"
                class="bg-background h-9 w-full rounded-md border p-1"
            />
            <input type="hidden" name="is_active" value="1" />
            <InputError
                class="col-span-2"
                :message="errors.name ?? errors.color"
            />
            <Button
                type="submit"
                class="col-span-2 w-fit"
                :disabled="processing"
            >
                <Spinner v-if="processing" data-icon="inline-start" />
                Ajouter
            </Button>
        </Form>
        <div class="mt-4 grid gap-3">
            <StationCategoryRow
                v-for="category in categories"
                :key="category.id"
                :category="category"
                :can-view-equipment="canViewEquipment"
            />
        </div>
    </section>
</template>
