<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { AlertTriangle, Check } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import { update as acceptReturn } from '@/actions/App/Http/Controllers/ReservationReturnController';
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
 * Manager inspection of reported returns: final condition, storage location, availability and evidence.
 *
 * The location has no default on purpose: the manager confirms where the item is actually stored.
 * As on the server, the note is optional only for an item in good condition that is not sent to maintenance
 * (the note becomes the work order). The location is required unless the item is missing, and a photo is only required when the
 * accepted condition differs from the recorded one (never for a missing item).
 * Availability is optional; the server derives it from the condition when left empty.
 * The choices of every line are held in state keyed by line id so re-renders of the form never revert them.
 */
const props = defineProps<{
    reservation: ReservationDetail;
    locations: LocationOption[];
    timezone: string;
}>();

const reportedItems = computed(() =>
    props.reservation.items.filter((item) => item.status === 'return_reported'),
);
const selected = reactive<Record<number, boolean>>({});
const conditions = reactive<Record<number, EquipmentCondition>>({});
const storageLocations = reactive<Record<number, number | ''>>({});
const dispositions = reactive<Record<number, '' | 'active' | 'maintenance'>>(
    {},
);

/** Seed the defaults of lines that appear; lines already being filled in keep the manager's choices. */
watch(
    reportedItems,
    (items) => {
        for (const item of items) {
            if (item.id in selected) {
                continue;
            }

            selected[item.id] = true;
            conditions[item.id] = item.equipment_item.condition;
            storageLocations[item.id] = '';
            dispositions[item.id] = '';
        }
    },
    { immediate: true },
);
const selectedCount = computed(
    () => reportedItems.value.filter((item) => selected[item.id]).length,
);

/**
 * Ticks or unticks a line; the lines of an indivisible kit (a van's fitted loadout) follow together,
 * as the server refuses to inspect the return of only part of such a kit (a fitted item that did not come back is
 * declared missing instead).
 */
function toggle(item: ReservationItem, isSelected: boolean): void {
    const kit = item.source_kit;
    const lines = kit?.is_indivisible
        ? reportedItems.value.filter((line) => line.source_kit_id === kit.id)
        : [item];

    for (const line of lines) {
        selected[line.id] = isSelected;
    }
}

/** Mirrors the server: a note unless the item is good and is not sent to maintenance. */
function noteRequired(id: number): boolean {
    return conditions[id] !== 'good' || dispositions[id] === 'maintenance';
}
</script>

<template>
    <section
        class="border-kizai-mustard/40 bg-kizai-pale-mustard/10 rounded-xl border p-5"
        aria-labelledby="inspection-title"
    >
        <div class="flex items-center gap-3">
            <AlertTriangle
                class="text-kizai-mustard size-5"
                aria-hidden="true"
            />
            <div>
                <h2 id="inspection-title" class="font-semibold">
                    Inspection obligatoire
                </h2>
                <p class="text-muted-foreground text-xs">
                    Confirmez l’état final avant de rendre le matériel à nouveau
                    disponible. Une photo n’est demandée que si l’état accepté
                    diffère de l’état enregistré ; un élément manquant ne
                    demande ni photo ni emplacement.
                </p>
            </div>
        </div>
        <Form
            v-bind="acceptReturn.form(reservation.id)"
            #default="{ errors, processing }"
            :options="{ preserveScroll: true }"
            class="mt-5 grid grid-cols-1 gap-4"
        >
            <article
                v-for="item in reportedItems"
                :key="item.id"
                class="bg-card grid min-w-0 gap-4 rounded-lg border p-4"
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
                <div
                    class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4"
                >
                    <ConditionSelect
                        :id="`inspection-${item.id}-condition`"
                        :name="`items[${item.id}][condition]`"
                        v-model="conditions[item.id]"
                        label="État accepté"
                        :disabled="!selected[item.id]"
                    />
                    <div class="grid min-w-0 gap-2">
                        <label
                            :for="`inspection-${item.id}-location`"
                            class="text-sm font-medium"
                            >Emplacement</label
                        >
                        <NativeSelect
                            :id="`inspection-${item.id}-location`"
                            v-model="storageLocations[item.id]"
                            :disabled="!selected[item.id]"
                            :required="
                                selected[item.id] &&
                                conditions[item.id] !== 'missing'
                            "
                            :name="`items[${item.id}][location_id]`"
                            class="min-h-11"
                        >
                            <option value="">Aucun emplacement</option>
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
                            :for="`inspection-${item.id}-disposition`"
                            class="text-sm font-medium"
                            >Disponibilité</label
                        >
                        <NativeSelect
                            :id="`inspection-${item.id}-disposition`"
                            v-model="dispositions[item.id]"
                            :disabled="!selected[item.id]"
                            :name="`items[${item.id}][disposition]`"
                            class="min-h-11"
                        >
                            <option value="">Selon l’état accepté</option>
                            <option value="active">Remettre en service</option>
                            <option value="maintenance">
                                Envoyer en maintenance
                            </option>
                        </NativeSelect>
                        <p class="text-muted-foreground text-xs">
                            Le matériel inutilisable part toujours en
                            maintenance.
                        </p>
                    </div>
                    <div class="grid min-w-0 gap-2">
                        <label
                            :for="`inspection-${item.id}-notes`"
                            class="text-sm font-medium"
                            >{{
                                !noteRequired(item.id)
                                    ? 'Note d’inspection (facultative)'
                                    : 'Note d’inspection obligatoire'
                            }}</label
                        >
                        <Input
                            :id="`inspection-${item.id}-notes`"
                            :disabled="!selected[item.id]"
                            :name="`items[${item.id}][notes]`"
                            :required="noteRequired(item.id)"
                            maxlength="2000"
                        />
                    </div>
                </div>
                <OdometerInput
                    v-if="item.equipment_item.vehicle"
                    :id="`inspection-${item.id}-odometer`"
                    :name="`items[${item.id}][odometer_km]`"
                    label="Kilométrage au retour"
                    :plate="item.equipment_item.vehicle.plate"
                    :last-reading="item.equipment_item.vehicle.odometer_km"
                    :disabled="!selected[item.id]"
                    placeholder="Relevé signalé conservé si vide"
                />
                <EvidencePhotoInput
                    :id="`inspection-${item.id}-photos`"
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
                            'disposition',
                            'photos',
                            'odometer_km',
                        ])
                    "
                />
            </article>
            <InputError :message="errors.items ?? errors.reservation" />
            <Button
                type="submit"
                class="h-auto justify-self-start whitespace-normal"
                :disabled="processing || selectedCount === 0"
            >
                <Spinner v-if="processing" />
                <Check v-else class="size-4" />Accepter les retours inspectés
            </Button>
        </Form>
    </section>
</template>
