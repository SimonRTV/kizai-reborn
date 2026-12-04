<script setup lang="ts">
import type { FormComponentRef } from '@inertiajs/core';
import { Form, Link } from '@inertiajs/vue3';
import { computed, ref, useTemplateRef } from 'vue';
import EquipmentCategoryController from '@/actions/App/Http/Controllers/EquipmentCategoryController';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import { ConfirmationAction } from '@/components/application';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { countLabel, defaultCategoryColor } from './types';
import type { StationCategory } from './types';

const props = defineProps<{
    category: StationCategory;
    canViewEquipment: boolean;
}>();

const form = useTemplateRef<FormComponentRef>('form');
const color = ref(props.category.color ?? defaultCategoryColor);
const isActive = ref(props.category.is_active);
const confirmOpen = ref(false);
const deactivationConfirmed = ref(false);

const itemsLabel = computed(() =>
    countLabel(props.category.items_count, 'objet', 'objets'),
);

const deactivationDescription = computed(
    () =>
        `« ${props.category.name} » regroupe encore ${itemsLabel.value}. Ce matériel garde cette catégorie, mais elle ne sera plus proposée dans les formulaires.`,
);

/**
 * Deactivating a category that still groups equipment asks for confirmation first.
 */
function confirmBeforeDeactivation(): boolean {
    const deactivating = props.category.is_active && !isActive.value;

    if (
        !deactivating ||
        props.category.items_count === 0 ||
        deactivationConfirmed.value
    ) {
        deactivationConfirmed.value = false;

        return true;
    }

    confirmOpen.value = true;

    return false;
}

function deactivate(): void {
    deactivationConfirmed.value = true;
    confirmOpen.value = false;
    form.value?.submit();
}
</script>

<template>
    <div class="rounded-lg border p-3">
        <Form
            ref="form"
            v-bind="EquipmentCategoryController.update.form(category.id)"
            v-slot="{ errors, processing }"
            :options="{ preserveScroll: true }"
            :on-before="confirmBeforeDeactivation"
            class="grid grid-cols-[1fr_4rem_auto] items-center gap-2"
        >
            <Input
                name="name"
                required
                maxlength="120"
                aria-label="Nom de la catégorie"
                :default-value="category.name"
                :aria-invalid="Boolean(errors.name)"
            />
            <input
                v-model="color"
                name="color"
                type="color"
                aria-label="Couleur"
                class="bg-background h-9 w-full rounded-md border p-1"
            />
            <Button
                type="submit"
                variant="outline"
                size="sm"
                :disabled="processing"
            >
                <Spinner v-if="processing" data-icon="inline-start" />
                Enregistrer
            </Button>
            <div
                class="col-span-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-xs"
            >
                <label class="flex items-center gap-2">
                    <input type="hidden" name="is_active" value="0" />
                    <input
                        v-model="isActive"
                        type="checkbox"
                        name="is_active"
                        value="1"
                        class="accent-kizai-jade"
                    />
                    Catégorie active
                </label>
                <p class="text-muted-foreground" data-test="category-usage">
                    <Link
                        v-if="canViewEquipment && category.items_count > 0"
                        :href="
                            EquipmentItemController.index({
                                query: { category: category.id },
                            })
                        "
                        class="text-primary font-medium underline-offset-4 hover:underline"
                    >
                        {{ itemsLabel }}
                    </Link>
                    <template v-else>{{ itemsLabel }}</template>
                </p>
            </div>
            <p
                v-if="
                    category.is_active && !isActive && category.items_count > 0
                "
                class="text-kizai-terracotta col-span-3 text-xs"
            >
                Cette catégorie regroupe encore du matériel : une confirmation
                sera demandée à l’enregistrement.
            </p>
            <InputError
                class="col-span-3"
                :message="errors.name ?? errors.color"
            />
        </Form>
        <ConfirmationAction
            v-model:open="confirmOpen"
            title="Désactiver cette catégorie ?"
            :description="deactivationDescription"
            confirm-label="Désactiver la catégorie"
            @confirm="deactivate"
        />
    </div>
</template>
