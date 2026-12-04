<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import { computed, ref } from 'vue';
import EquipmentServiceController from '@/actions/App/Http/Controllers/EquipmentServiceController';
import InputError from '@/components/InputError.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import type { NamedOption } from '@/types';

/**
 * "Remettre en service" button and dialog for equipment in maintenance or declared missing.
 * Every open issue of the item is resolved with the note. Renders nothing for other equipment.
 */
const props = withDefaults(
    defineProps<{
        equipmentItem: {
            id: string;
            asset_tag: string;
            name: string;
            condition: string;
            lifecycle_status: string;
            custody_status?: string;
            current_location_id?: number | null;
        };
        locations: NamedOption[];
        /** Conditions an item in service may have. */
        conditions?: Array<{ value: string; label: string }>;
        size?: 'default' | 'sm';
    }>(),
    {
        conditions: () => [
            { value: 'good', label: 'Bon' },
            { value: 'worn', label: 'Usé mais utilisable' },
            { value: 'damaged_usable', label: 'Endommagé mais utilisable' },
        ],
        size: 'default',
    },
);

const open = ref(false);

const usableConditions = computed(() =>
    props.conditions.filter(
        (condition) => !['missing', 'unusable'].includes(condition.value),
    ),
);
const defaultCondition = computed(() =>
    usableConditions.value.some(
        (condition) => condition.value === props.equipmentItem.condition,
    )
        ? props.equipmentItem.condition
        : (usableConditions.value[0]?.value ?? 'good'),
);
const isCheckedOut = computed(
    () => props.equipmentItem.custody_status === 'checked_out',
);
</script>

<template>
    <div
        v-if="
            ['maintenance', 'missing'].includes(equipmentItem.lifecycle_status)
        "
        class="contents"
    >
        <AlertDialog v-model:open="open">
            <AlertDialogTrigger as-child>
                <Button
                    type="button"
                    variant="outline"
                    :size="size"
                    class="min-h-11 sm:min-h-9"
                >
                    <RotateCcw class="size-4" />Remettre en service
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
                <Form
                    v-bind="EquipmentServiceController.form(equipmentItem)"
                    #default="{ errors, processing }"
                    class="grid gap-4"
                    :options="{ preserveScroll: true }"
                    reset-on-success
                    @success="open = false"
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            Remettre ce matériel en service ?
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {{ equipmentItem.asset_tag }} ·
                            {{ equipmentItem.name }} redeviendra réservable et
                            ses incidents ouverts et l’entretien en cours seront
                            résolus avec votre note. Un entretien préventif non
                            démarré reste à faire.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <div class="grid gap-2">
                        <Label :for="`service-condition-${equipmentItem.id}`">
                            État constaté
                        </Label>
                        <NativeSelect
                            :id="`service-condition-${equipmentItem.id}`"
                            name="condition"
                            required
                            :default-value="defaultCondition"
                        >
                            <option
                                v-for="condition in usableConditions"
                                :key="condition.value"
                                :value="condition.value"
                            >
                                {{ condition.label }}
                            </option>
                        </NativeSelect>
                        <InputError :message="errors.condition" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`service-location-${equipmentItem.id}`">
                            Emplacement de rangement
                        </Label>
                        <NativeSelect
                            :id="`service-location-${equipmentItem.id}`"
                            name="location_id"
                            required
                            :default-value="
                                equipmentItem.current_location_id ?? ''
                            "
                        >
                            <option value="" disabled>
                                Choisir un emplacement
                            </option>
                            <option
                                v-for="location in locations"
                                :key="location.id"
                                :value="location.id"
                            >
                                {{ location.name }}
                            </option>
                        </NativeSelect>
                        <p
                            v-if="isCheckedOut"
                            class="text-muted-foreground text-xs"
                        >
                            Ce matériel est actuellement sorti : son emplacement
                            ne changera qu’à son retour.
                        </p>
                        <InputError :message="errors.location_id" />
                    </div>
                    <div class="grid gap-2">
                        <Label :for="`service-notes-${equipmentItem.id}`">
                            Ce qui a été fait
                        </Label>
                        <textarea
                            :id="`service-notes-${equipmentItem.id}`"
                            name="notes"
                            required
                            maxlength="4000"
                            rows="3"
                            class="bg-background rounded-md border px-3 py-2 text-sm"
                            placeholder="Réparation effectuée, matériel retrouvé, contrôle réalisé…"
                        ></textarea>
                        <InputError
                            :message="errors.notes ?? errors.equipment"
                        />
                    </div>
                    <AlertDialogFooter>
                        <AlertDialogCancel :disabled="processing">
                            Annuler
                        </AlertDialogCancel>
                        <Button type="submit" :disabled="processing">
                            <Spinner v-if="processing" />
                            <RotateCcw v-else class="size-4" />Remettre en
                            service
                        </Button>
                    </AlertDialogFooter>
                </Form>
            </AlertDialogContent>
        </AlertDialog>
    </div>
</template>
