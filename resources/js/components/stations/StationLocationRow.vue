<script setup lang="ts">
import type { FormComponentRef } from '@inertiajs/core';
import { Form, Link } from '@inertiajs/vue3';
import { computed, ref, useTemplateRef } from 'vue';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import LocationController from '@/actions/App/Http/Controllers/LocationController';
import { ConfirmationAction } from '@/components/application';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { countLabel } from './types';
import type { LocationTypeOption, StationLocation } from './types';

const props = defineProps<{
    location: StationLocation;
    locationTypes: LocationTypeOption[];
    canViewEquipment: boolean;
}>();

const form = useTemplateRef<FormComponentRef>('form');
const isActive = ref(props.location.is_active);
const confirmOpen = ref(false);
const deactivationConfirmed = ref(false);

const itemsLabel = computed(() =>
    countLabel(props.location.items_count, 'objet', 'objets'),
);

const kitsLabel = computed(() =>
    props.location.kits_count > 0
        ? countLabel(
              props.location.kits_count,
              'kit rattaché',
              'kits rattachés',
          )
        : null,
);

const holdsEquipment = computed(
    () => props.location.items_count + props.location.kits_count > 0,
);

const deactivationDescription = computed(() => {
    const contents = [
        props.location.items_count > 0 ? itemsLabel.value : null,
        kitsLabel.value,
    ]
        .filter(Boolean)
        .join(' et ');

    return `« ${props.location.name} » compte encore ${contents}. Ce matériel y reste rattaché, mais l’emplacement ne sera plus proposé dans les formulaires.`;
});

/**
 * Deactivating a location that still holds equipment asks for confirmation first.
 */
function confirmBeforeDeactivation(): boolean {
    const deactivating = props.location.is_active && !isActive.value;

    if (!deactivating || !holdsEquipment.value || deactivationConfirmed.value) {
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
            v-bind="LocationController.update.form(location.id)"
            v-slot="{ errors, processing }"
            :options="{ preserveScroll: true }"
            :on-before="confirmBeforeDeactivation"
            class="grid gap-2"
        >
            <div class="grid grid-cols-2 gap-2">
                <Input
                    name="name"
                    required
                    maxlength="120"
                    aria-label="Nom de l’emplacement"
                    :default-value="location.name"
                    :aria-invalid="Boolean(errors.name)"
                />
                <NativeSelect
                    name="type"
                    class="h-10"
                    aria-label="Type d’emplacement"
                    :default-value="location.type"
                >
                    <option
                        v-for="type in locationTypes"
                        :key="type.value"
                        :value="type.value"
                    >
                        {{ type.label }}
                    </option>
                </NativeSelect>
            </div>
            <Input
                name="address"
                maxlength="255"
                aria-label="Adresse"
                :default-value="location.address ?? ''"
                placeholder="Adresse"
            />
            <Textarea
                name="notes"
                rows="2"
                maxlength="2000"
                aria-label="Notes"
                placeholder="Notes (accès, clés, horaires…)"
                :default-value="location.notes ?? ''"
            />
            <div
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-xs"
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
                    Emplacement actif
                </label>
                <p class="text-muted-foreground" data-test="location-usage">
                    <Link
                        v-if="canViewEquipment && location.items_count > 0"
                        :href="
                            EquipmentItemController.index({
                                query: { location: location.id },
                            })
                        "
                        class="text-primary font-medium underline-offset-4 hover:underline"
                    >
                        {{ itemsLabel }}
                    </Link>
                    <template v-else>{{ itemsLabel }}</template>
                    <template v-if="kitsLabel"> · {{ kitsLabel }}</template>
                </p>
            </div>
            <p
                v-if="location.is_active && !isActive && holdsEquipment"
                class="text-kizai-terracotta text-xs"
            >
                Cet emplacement contient encore du matériel : une confirmation
                sera demandée à l’enregistrement.
            </p>
            <InputError
                :message="
                    errors.name ?? errors.type ?? errors.address ?? errors.notes
                "
            />
            <Button
                type="submit"
                variant="outline"
                size="sm"
                :disabled="processing"
            >
                <Spinner v-if="processing" data-icon="inline-start" />
                Enregistrer l’emplacement
            </Button>
        </Form>
        <ConfirmationAction
            v-model:open="confirmOpen"
            title="Désactiver cet emplacement ?"
            :description="deactivationDescription"
            confirm-label="Désactiver l’emplacement"
            @confirm="deactivate"
        />
    </div>
</template>
