<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import { store as reportReturn } from '@/actions/App/Http/Controllers/ReservationReturnController';
import ConditionSelect from '@/components/checkouts/ConditionSelect.vue';
import { custodyItemError } from '@/components/checkouts/custodyErrors';
import EvidencePhotoInput from '@/components/checkouts/EvidencePhotoInput.vue';
import { needsEvidencePhoto } from '@/components/checkouts/evidencePhotos';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import OdometerInput from '@/components/vehicles/OdometerInput.vue';
import type {
    EquipmentCondition,
    LocationOption,
    ReservationDetail,
    ReservationItem,
} from '@/types';

/**
 * Return report of issued lines: condition, return location (empty when missing), note and evidence.
 *
 * As on the server, a photo is only required when the reported condition differs from the recorded one,
 * and a missing item needs its note but neither a photo nor a location.
 *
 * The choices of every line are held in state keyed by line id: the form slot re-renders whenever a line is
 * ticked or a submit fails, and a one-way `:value` binding would silently revert them.
 */
const props = defineProps<{
    reservation: ReservationDetail;
    locations: LocationOption[];
    timezone: string;
}>();

const issuedItems = computed(() =>
    props.reservation.items.filter((item) => item.status === 'issued'),
);
const selected = reactive<Record<number, boolean>>({});
const conditions = reactive<Record<number, EquipmentCondition>>({});
const returnLocations = reactive<Record<number, number | ''>>({});

/** Seed the defaults of lines that appear; lines already being filled in keep the user's choices. */
watch(
    issuedItems,
    (items) => {
        for (const item of items) {
            if (item.id in selected) {
                continue;
            }

            selected[item.id] = true;
            conditions[item.id] = item.equipment_item.condition;
            returnLocations[item.id] =
                item.equipment_item.current_location_id ?? '';
        }
    },
    { immediate: true },
);
const selectedCount = computed(
    () => issuedItems.value.filter((item) => selected[item.id]).length,
);

/**
 * Ticks or unticks a line; the lines of an indivisible kit (a van's fitted loadout) follow together,
 * as the server refuses to report the return of only part of such a kit (a fitted item that did not come back is
 * declared missing instead).
 */
function toggle(item: ReservationItem, isSelected: boolean): void {
    const kit = item.source_kit;
    const lines = kit?.is_indivisible
        ? issuedItems.value.filter((line) => line.source_kit_id === kit.id)
        : [item];

    for (const line of lines) {
        selected[line.id] = isSelected;
    }
}
</script>

<template>
    <section
        class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
        aria-labelledby="return-title"
    >
        <div class="flex items-center gap-3">
            <RotateCcw class="text-primary size-5" aria-hidden="true" />
            <div>
                <h2 id="return-title" class="font-semibold">
                    Signaler le retour
                </h2>
                <p class="text-muted-foreground text-xs">
                    Une photo n’est demandée que si l’état a changé. Un élément
                    manquant ne demande ni photo ni emplacement : décrivez-le
                    dans la note.
                </p>
            </div>
        </div>
        <Form
            v-bind="reportReturn.form(reservation.id)"
            #default="{ errors, processing }"
            :options="{ preserveScroll: true }"
            class="mt-5 grid grid-cols-1 gap-4"
        >
            <article
                v-for="item in issuedItems"
                :key="item.id"
                class="grid min-w-0 gap-4 rounded-lg border p-4"
                :class="{ 'opacity-60': !selected[item.id] }"
            >
                <label class="flex items-center gap-3 font-medium">
                    <input
                        :checked="selected[item.id]"
                        type="checkbox"
                        class="accent-kizai-jade size-4"
                        @change="
                            toggle(
                                item,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span class="min-w-0">
                        <span class="text-primary font-mono text-xs">{{
                            item.equipment_item.asset_tag
                        }}</span>
                        · {{ item.equipment_item.name }}
                    </span>
                </label>
                <input
                    :disabled="!selected[item.id]"
                    type="hidden"
                    :name="`items[${item.id}][reservation_item_id]`"
                    :value="item.id"
                />
                <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                    <ConditionSelect
                        :id="`return-${item.id}-condition`"
                        :name="`items[${item.id}][condition]`"
                        v-model="conditions[item.id]"
                        label="État au retour"
                        :disabled="!selected[item.id]"
                    />
                    <div class="grid min-w-0 gap-2">
                        <label
                            :for="`return-${item.id}-location`"
                            class="text-sm font-medium"
                            >Retourné à</label
                        >
                        <NativeSelect
                            :id="`return-${item.id}-location`"
                            v-model="returnLocations[item.id]"
                            :disabled="!selected[item.id]"
                            :required="
                                selected[item.id] &&
                                conditions[item.id] !== 'missing'
                            "
                            :name="`items[${item.id}][location_id]`"
                            class="min-h-11"
                        >
                            <option value="">
                                Manquant / aucun emplacement
                            </option>
                            <option
                                v-for="location in locations"
                                :key="location.id"
                                :value="location.id"
                            >
                                {{ location.name }}
                            </option>
                        </NativeSelect>
                    </div>
                    <div class="grid min-w-0 gap-2">
                        <label
                            :for="`return-${item.id}-notes`"
                            class="text-sm font-medium"
                            >Note de retour obligatoire</label
                        >
                        <Input
                            :id="`return-${item.id}-notes`"
                            :disabled="!selected[item.id]"
                            :name="`items[${item.id}][notes]`"
                            required
                            maxlength="2000"
                            placeholder="Comment et où le matériel a été retourné"
                        />
                    </div>
                </div>
                <OdometerInput
                    v-if="item.equipment_item.vehicle"
                    :id="`return-${item.id}-odometer`"
                    :name="`items[${item.id}][odometer_km]`"
                    label="Kilométrage au retour"
                    :plate="item.equipment_item.vehicle.plate"
                    :last-reading="item.equipment_item.vehicle.odometer_km"
                    :disabled="!selected[item.id]"
                />
                <EvidencePhotoInput
                    :id="`return-${item.id}-photos`"
                    :name="`items[${item.id}][photos][]`"
                    :disabled="!selected[item.id]"
                    :required="
                        needsEvidencePhoto(
                            conditions[item.id],
                            item.equipment_item.condition,
                        )
                    "
                />
                <InputError
                    :message="
                        custodyItemError(errors, item.id, [
                            'reservation_item_id',
                            'condition',
                            'notes',
                            'location_id',
                            'photos',
                            'odometer_km',
                        ])
                    "
                />
            </article>
            <InputError :message="errors.items ?? errors.reservation" />
            <Button
                type="submit"
                class="h-auto min-h-9 justify-self-start whitespace-normal"
                :disabled="processing || selectedCount === 0"
            >
                <Spinner v-if="processing" />
                <RotateCcw v-else class="size-4" />Envoyer les retours
                sélectionnés
            </Button>
        </Form>
    </section>
</template>
