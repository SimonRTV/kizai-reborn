<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { ChevronDown, MapPin, QrCode, RotateCcw } from '@lucide/vue';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { store as reportReturn } from '@/actions/App/Http/Controllers/ReservationReturnController';
import ConditionSelect from '@/components/checkouts/ConditionSelect.vue';
import { custodyItemError } from '@/components/checkouts/custodyErrors';
import EvidencePhotoInput from '@/components/checkouts/EvidencePhotoInput.vue';
import { needsEvidencePhoto } from '@/components/checkouts/evidencePhotos';
import InputError from '@/components/InputError.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import MobileQrScanner from '@/components/scanning/MobileQrScanner.vue';
import { parseScanLabel } from '@/components/scanning/parseScanLabel';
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
 * Return report of issued lines: condition, return location (empty when missing), note (optional when the
 * condition is good) and evidence.
 *
 * As on the server, a photo is only required when the reported condition differs from the recorded one,
 * and a missing item needs its note but neither a photo nor a location.
 *
 * The choices of every line are held in state keyed by line id: the form slot re-renders whenever a line is
 * ticked or a submit fails, and a one-way `:value` binding would silently revert them.
 */
const props = defineProps<{
    active: boolean;
    reservation: ReservationDetail;
    locations: LocationOption[];
    timezone: string;
    initialEquipmentId: string | null;
}>();

const locationNames = computed(() =>
    Object.fromEntries(
        props.locations.map((location) => [location.id, location.name]),
    ),
);

/** Sort by recorded values so editing never moves a row under the user's cursor. */
function needsDetails(item: ReservationItem): boolean {
    const { condition, current_location_id } = item.equipment_item;
    return (
        condition !== 'good' || !locationNames.value[current_location_id ?? '']
    );
}

const issuedItems = computed(() =>
    props.reservation.items
        .filter((item) => item.status === 'issued')
        .sort((a, b) => Number(needsDetails(b)) - Number(needsDetails(a))),
);
const selected = reactive<Record<number, boolean>>({});
const conditions = reactive<Record<number, EquipmentCondition>>({});
const returnLocations = reactive<Record<number, number | ''>>({});
const expanded = reactive<Record<number, boolean>>({});
const scanning = ref(false);
const feedback = ref<{ tone: 'success' | 'error'; message: string } | null>(
    null,
);

/** Seed the defaults of lines that appear; lines already being filled in keep the user's choices. */
watch(
    issuedItems,
    (items) => {
        for (const item of items) {
            if (item.id in selected) {
                continue;
            }

            selected[item.id] = !scanning.value;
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

function selectAll(isSelected: boolean): void {
    for (const item of issuedItems.value) {
        selected[item.id] = isSelected;
    }
}

function startScanSelection(): void {
    scanning.value = true;
    selectAll(false);
}

function itemError(
    errors: Record<string, string>,
    id: number,
): string | undefined {
    return custodyItemError(errors, id, [
        'reservation_item_id',
        'condition',
        'notes',
        'location_id',
        'photos',
        'odometer_km',
    ]);
}

function showLocation(item: ReservationItem): boolean {
    return (
        expanded[item.id] ||
        !locationNames.value[item.equipment_item.current_location_id ?? ''] ||
        !locationNames.value[returnLocations[item.id]]
    );
}

function photoRequired(item: ReservationItem): boolean {
    return needsEvidencePhoto(
        conditions[item.id],
        item.equipment_item.condition,
    );
}

async function revealErrors(errors: Record<string, string>): Promise<void> {
    const invalid = issuedItems.value.filter((item) =>
        itemError(errors, item.id),
    );
    for (const item of invalid) {
        expanded[item.id] = true;
    }

    await nextTick();
    if (invalid.length) {
        document
            .getElementById(`return-${invalid[0].id}-fields`)
            ?.scrollIntoView({ block: 'center' });
    }
}

function selectScannedEquipment(equipmentId: string): void {
    const item = issuedItems.value.find(
        (line) => line.equipment_item_id === equipmentId,
    );
    if (!item) {
        feedback.value = {
            tone: 'error',
            message:
                'Cet appareil ne figure pas parmi les éléments encore sortis de cette réservation.',
        };
        return;
    }

    const label = item.equipment_item.asset_tag;
    feedback.value = {
        tone: 'success',
        message: selected[item.id]
            ? `${label} est déjà sélectionné.`
            : `${label} sélectionné pour le retour.`,
    };
    selected[item.id] = true;
}

function scanLabel(value: string): void {
    const label = parseScanLabel(value, window.location.origin);
    if (label?.type === 'equipment') {
        selectScannedEquipment(label.id);
    } else {
        feedback.value = {
            tone: 'error',
            message: 'Scannez l’étiquette Kizai de chaque appareil.',
        };
    }
}

watch(
    () => props.initialEquipmentId,
    (equipmentId) => {
        if (equipmentId) {
            startScanSelection();
            selectScannedEquipment(equipmentId);
        }
    },
    { immediate: true },
);

/**
 * Manual returns select indivisible kits together. During scanning each physical item is confirmed
 * separately, and the server checks that the complete kit is accounted for on submission.
 */
function toggle(item: ReservationItem, isSelected: boolean): void {
    const kit = item.source_kit;
    const lines =
        !scanning.value && kit?.is_indivisible
            ? issuedItems.value.filter((line) => line.source_kit_id === kit.id)
            : [item];

    for (const line of lines) {
        selected[line.id] = isSelected;
    }
}
</script>

<template>
    <section
        id="return-report"
        class="admin-panel bg-card @container min-w-0 rounded-xl border shadow-sm"
        aria-labelledby="return-title"
    >
        <Form
            v-bind="reportReturn.form(reservation.id)"
            #default="{ errors, processing }"
            :options="{ preserveScroll: true }"
            @error="revealErrors"
        >
            <div class="grid gap-3 p-3 @lg:p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2
                        id="return-title"
                        class="flex items-center gap-2 font-semibold"
                    >
                        <RotateCcw
                            class="text-primary size-5"
                            aria-hidden="true"
                        />
                        Signaler le retour
                    </h2>
                    <Button
                        v-if="!scanning"
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="processing"
                        @click="startScanSelection"
                    >
                        <QrCode />Scanner
                    </Button>
                </div>
                <template v-if="scanning">
                    <p class="text-sm">
                        Scannez ou cochez chaque appareil. Pour un kit
                        indivisible, signalez aussi les appareils manquants.
                    </p>
                    <MobileQrScanner
                        v-if="active"
                        continuous
                        :busy="processing"
                        :feedback="feedback"
                        @decoded="scanLabel"
                    />
                    <p
                        v-if="feedback"
                        role="status"
                        class="text-sm"
                        :class="{
                            'text-destructive': feedback.tone === 'error',
                        }"
                    >
                        {{ feedback.message }}
                    </p>
                </template>
                <p v-else class="text-muted-foreground text-sm">
                    Ouvrez une ligne pour modifier l’état ou l’emplacement,
                    ajouter une note ou une photo.
                    <template
                        v-if="
                            issuedItems.some(
                                (item) => item.source_kit?.is_indivisible,
                            )
                        "
                    >
                        Un kit indivisible se sélectionne en entier.
                    </template>
                </p>
            </div>
            <div
                class="bg-muted/40 flex flex-wrap items-center justify-between gap-2 border-y px-3 py-2 text-sm @lg:px-4"
            >
                <label
                    v-if="!scanning && issuedItems.length > 1"
                    class="flex min-h-7 cursor-pointer items-center gap-3 font-medium"
                >
                    <input
                        type="checkbox"
                        class="accent-kizai-jade size-4"
                        :checked="selectedCount === issuedItems.length"
                        :indeterminate="
                            selectedCount > 0 &&
                            selectedCount < issuedItems.length
                        "
                        :disabled="processing"
                        @change="
                            selectAll(
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    Tout sélectionner
                </label>
                <span class="text-muted-foreground tabular-nums" role="status">
                    {{ selectedCount }} sur {{ issuedItems.length }}
                    {{ selectedCount > 1 ? 'sélectionnés' : 'sélectionné' }}
                </span>
            </div>
            <div class="divide-y">
                <article
                    v-for="item in issuedItems"
                    :key="item.id"
                    class="flex min-w-0 items-start gap-3 px-3 @lg:px-4"
                    :class="{
                        'bg-primary/5':
                            selected[item.id] && itemError(errors, item.id),
                    }"
                >
                    <label
                        class="-mx-3 flex size-11 shrink-0 cursor-pointer items-center justify-center"
                    >
                        <input
                            :id="`return-${item.id}-selected`"
                            :aria-label="`${item.equipment_item.asset_tag} · ${item.equipment_item.name}`"
                            :checked="selected[item.id]"
                            :disabled="processing"
                            type="checkbox"
                            class="accent-kizai-jade size-4 cursor-pointer"
                            @change="
                                toggle(
                                    item,
                                    ($event.target as HTMLInputElement).checked,
                                )
                            "
                        />
                    </label>
                    <input
                        :disabled="!selected[item.id]"
                        type="hidden"
                        :name="`items[${item.id}][reservation_item_id]`"
                        :value="item.id"
                    />
                    <label
                        v-if="!selected[item.id]"
                        :for="`return-${item.id}-selected`"
                        class="text-muted-foreground min-w-0 flex-1 cursor-pointer py-3.5 text-sm wrap-anywhere"
                    >
                        <span class="mr-2 font-mono text-xs">{{
                            item.equipment_item.asset_tag
                        }}</span>
                        {{ item.equipment_item.name }}
                    </label>
                    <div v-show="selected[item.id]" class="min-w-0 flex-1">
                        <button
                            type="button"
                            :aria-expanded="!!expanded[item.id]"
                            :aria-controls="`return-${item.id}-fields`"
                            class="hover:text-primary focus-visible:ring-ring flex min-h-12 w-full cursor-pointer items-center gap-2 rounded-md py-2 text-left text-sm focus-visible:ring-2"
                            @click="expanded[item.id] = !expanded[item.id]"
                        >
                            <span
                                class="flex min-w-0 flex-1 flex-col gap-1 @2xl:flex-row @2xl:items-center @2xl:gap-4"
                            >
                                <span
                                    class="min-w-0 flex-1 font-medium wrap-anywhere"
                                >
                                    <span
                                        class="text-primary mr-2 inline-block font-mono text-xs font-semibold @2xl:min-w-16"
                                        >{{
                                            item.equipment_item.asset_tag
                                        }}</span
                                    >
                                    {{ item.equipment_item.name }}
                                </span>
                                <span
                                    class="flex flex-wrap items-center gap-2 @2xl:gap-4"
                                >
                                    <StatusBadge :value="conditions[item.id]" />
                                    <span
                                        v-if="conditions[item.id] !== 'missing'"
                                        class="text-muted-foreground flex min-w-0 items-center gap-1 text-xs wrap-anywhere @2xl:w-44"
                                    >
                                        <MapPin
                                            class="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {{
                                            locationNames[
                                                returnLocations[item.id]
                                            ] ?? 'À préciser'
                                        }}
                                    </span>
                                </span>
                            </span>
                            <ChevronDown
                                aria-hidden="true"
                                class="text-muted-foreground size-4 shrink-0"
                                :class="{ 'rotate-180': expanded[item.id] }"
                            />
                        </button>
                        <div
                            :id="`return-${item.id}-fields`"
                            class="grid min-w-0 grid-cols-1 *:scroll-my-24"
                        >
                            <div
                                class="grid grid-cols-1 gap-x-3 *:mb-3 @lg:grid-cols-[repeat(auto-fit,minmax(13rem,1fr))]"
                            >
                                <ConditionSelect
                                    v-show="expanded[item.id]"
                                    :id="`return-${item.id}-condition`"
                                    :name="`items[${item.id}][condition]`"
                                    v-model="conditions[item.id]"
                                    label="État au retour"
                                    :disabled="!selected[item.id]"
                                />
                                <div
                                    v-if="conditions[item.id] !== 'missing'"
                                    v-show="showLocation(item)"
                                    class="grid min-w-0 gap-2"
                                >
                                    <label
                                        :for="`return-${item.id}-location`"
                                        class="text-sm font-medium"
                                        >Retourné à</label
                                    >
                                    <NativeSelect
                                        :id="`return-${item.id}-location`"
                                        v-model="returnLocations[item.id]"
                                        :disabled="!selected[item.id]"
                                        :required="selected[item.id]"
                                        :name="`items[${item.id}][location_id]`"
                                        class="min-h-11"
                                    >
                                        <option value="">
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
                                </div>
                                <div
                                    v-show="
                                        expanded[item.id] ||
                                        conditions[item.id] !== 'good'
                                    "
                                    class="grid min-w-0 gap-2"
                                >
                                    <label
                                        :for="`return-${item.id}-notes`"
                                        class="text-sm font-medium"
                                        >{{
                                            conditions[item.id] === 'good'
                                                ? 'Note de retour (facultative)'
                                                : 'Note de retour obligatoire'
                                        }}</label
                                    >
                                    <Input
                                        :id="`return-${item.id}-notes`"
                                        :disabled="!selected[item.id]"
                                        :name="`items[${item.id}][notes]`"
                                        :required="
                                            conditions[item.id] !== 'good'
                                        "
                                        maxlength="2000"
                                        class="min-h-11"
                                        placeholder="Précisez les circonstances"
                                    />
                                </div>
                            </div>
                            <OdometerInput
                                class="mb-3"
                                v-if="item.equipment_item.vehicle"
                                :id="`return-${item.id}-odometer`"
                                :name="`items[${item.id}][odometer_km]`"
                                label="Kilométrage au retour"
                                :plate="item.equipment_item.vehicle.plate"
                                :last-reading="
                                    item.equipment_item.vehicle.odometer_km
                                "
                                :disabled="!selected[item.id]"
                            />
                            <EvidencePhotoInput
                                class="mb-3"
                                v-show="
                                    expanded[item.id] || photoRequired(item)
                                "
                                :id="`return-${item.id}-photos`"
                                :name="`items[${item.id}][photos][]`"
                                :disabled="!selected[item.id]"
                                :required="photoRequired(item)"
                            />
                            <InputError
                                class="mb-3"
                                :message="itemError(errors, item.id)"
                            />
                        </div>
                    </div>
                </article>
            </div>
            <div
                class="bg-card sticky bottom-0 z-10 flex flex-wrap items-center gap-2 rounded-b-xl border-t p-3 @lg:px-4"
            >
                <InputError
                    class="w-full"
                    :message="errors.items ?? errors.reservation"
                />
                <Button
                    type="submit"
                    class="w-full @lg:w-auto"
                    :disabled="processing || selectedCount === 0"
                >
                    <Spinner v-if="processing" />
                    <RotateCcw v-else class="size-4" />Envoyer le retour ({{
                        selectedCount
                    }})
                </Button>
            </div>
        </Form>
    </section>
</template>
