<script setup lang="ts">
import { Form, Link, setLayoutProps, useHttp, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    CalendarCheck2,
    Check,
    ChevronDown,
    Package,
    Repeat2,
    RotateCcw,
    Search,
    Truck,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import ReservationAvailabilityController from '@/actions/App/Http/Controllers/ReservationAvailabilityController';
import {
    create,
    edit,
    index,
    show,
    store,
    update,
} from '@/actions/App/Http/Controllers/ReservationController';
import { PageHeader } from '@/components/application';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import ProductionSelect from '@/components/productions/ProductionSelect.vue';
import BlockingReservationsPopover from '@/components/reservations/BlockingReservationsPopover.vue';
import EquipmentTypePicker from '@/components/reservations/EquipmentTypePicker.vue';
import type {
    AvailabilityEquipment,
    AvailabilityEquipmentGroup,
    BlockingReservation,
} from '@/components/reservations/types';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { vehicleLabel } from '@/components/vehicles/vehicleLabels';
import { useInstantItemSearch } from '@/composables/useInstantItemSearch';
import type {
    HandoffMode,
    NamedOption,
    ProductionOption,
    Reservation,
    VehicleAvailability,
    VehicleOption,
} from '@/types';

type AvailabilityKit = {
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    location: string | null;
    equipment_count: number;
};

type UnavailableEquipment = AvailabilityEquipment & {
    reason: string;
    /** The reservations that hold the unit for the period. */
    reservations: BlockingReservation[];
    alternatives: AvailabilityEquipment[];
};

type AvailabilityResponse = {
    equipment: AvailabilityEquipment[];
    /** Free equipment by type, each with the units a quantity is taken from. */
    equipment_groups: AvailabilityEquipmentGroup[];
    kits: AvailabilityKit[];
    unavailable_equipment: UnavailableEquipment[];
    unavailable_kits: Array<AvailabilityKit & { reason: string }>;
    /** Vans in service with their availability for the period (empty without the permission to see them). */
    vehicles?: VehicleAvailability[];
};

const props = defineProps<{
    timezone: string;
    members: Array<{ id: number; name: string; can_self_service: boolean }>;
    equipmentCategories: NamedOption[];
    locations: NamedOption[];
    handoffModes: string[];
    canManage: boolean;
    /** Productions of the station a reservation may be linked to (empty without the permission to see them). */
    productions: ProductionOption[];
    /** Vans the equipment can travel in (empty without the permission to see the vehicles). */
    vehicles?: VehicleOption[];
    defaults?: {
        /** Equipment preselected from the planning (`?equipment=`). */
        equipment_items?: AvailabilityEquipment[];
        /** Kit preselected from the planning (`?kit=`). */
        kits?: AvailabilityKit[];
        production_id?: string | null;
        /** Van opened from its page (« Réserver ce véhicule »): booked as soon as it is available. */
        vehicle_id?: string | null;
        starts_at?: string | null;
        ends_at?: string | null;
        responsible_user_id: number;
        handoff_mode: HandoffMode;
    };
    copySource?: Reservation | null;
    reservation?: Reservation;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Réservations', href: index() },
        ...(props.reservation
            ? [
                  {
                      title: props.reservation.title,
                      href: show(props.reservation),
                  },
                  {
                      title: 'Modifier',
                      href: edit(props.reservation),
                  },
              ]
            : [{ title: 'Nouvelle réservation', href: create() }]),
    ],
});

const sourceReservation = computed(
    () => props.reservation ?? props.copySource ?? null,
);
/** A draft can be saved again without submitting it; any other edit keeps the reservation submitted. */
const isDraft = computed(() => props.reservation?.status === 'draft');
const selectedResponsibleUserId = ref(
    props.reservation?.responsible_user_id ??
        props.defaults?.responsible_user_id ??
        props.members[0]?.id,
);
const selectedResponsibleUser = computed(() =>
    props.members.find(
        (member) => member.id === Number(selectedResponsibleUserId.value),
    ),
);
const selectedResponsibleCanSelfService = computed(
    () => selectedResponsibleUser.value?.can_self_service ?? false,
);

function initialHandoffMode(): HandoffMode {
    const mode =
        sourceReservation.value?.handoff_mode ??
        props.defaults?.handoff_mode ??
        'manager';

    return mode === 'self_service' && selectedResponsibleCanSelfService.value
        ? 'self_service'
        : 'manager';
}

const selectedHandoffMode = ref<HandoffMode>(initialHandoffMode());
/** True while a saved or initial state is written back: the prefill watchers must not react to it. */
let applyingFormState = false;

watch(selectedResponsibleUserId, () => {
    if (applyingFormState) {
        return;
    }

    selectedHandoffMode.value = selectedResponsibleCanSelfService.value
        ? 'self_service'
        : 'manager';
});

function stationLocalInput(value?: string | null): string {
    if (!value) {
        return '';
    }

    if (!value.endsWith('Z') && !value.includes('+')) {
        return value.slice(0, 16);
    }

    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: props.timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(value));
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((candidate) => candidate.type === type)?.value;

    return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`;
}

const startsAt = ref(
    stationLocalInput(
        props.reservation?.starts_at ?? props.defaults?.starts_at,
    ),
);
const endsAt = ref(
    stationLocalInput(props.reservation?.ends_at ?? props.defaults?.ends_at),
);

/** Both values share the `YYYY-MM-DDTHH:mm` format, so comparing the strings compares the moments. */
const periodIsInvalid = computed(
    () => !!startsAt.value && !!endsAt.value && endsAt.value <= startsAt.value,
);

/*
 * Production, title and destination are held in state: choosing a production prefills the title,
 * the destination and the period while they are still empty, and never overwrites what was typed.
 */
const productionId = ref(
    props.reservation?.production_id ?? props.defaults?.production_id ?? '',
);
const title = ref(sourceReservation.value?.title ?? '');
const destination = ref(sourceReservation.value?.destination ?? '');
const purpose = ref(sourceReservation.value?.purpose ?? '');
const conflictOverrideReason = ref('');
const selectedProduction = computed(() =>
    props.productions.find(
        (production) => production.id === productionId.value,
    ),
);

function prefillFromProduction(): void {
    const production = selectedProduction.value;

    if (!production) {
        return;
    }

    if (!title.value.trim()) {
        title.value = production.name;
    }

    if (!destination.value.trim()) {
        destination.value = [
            production.location_name,
            production.location_address,
        ]
            .filter(Boolean)
            .join(', ');
    }

    // A production that already started would prefill a period in the past: the dates are then left to the user.
    if (
        !startsAt.value &&
        !endsAt.value &&
        production.starts_on >= stationToday()
    ) {
        startsAt.value = `${production.starts_on}T08:00`;
        endsAt.value = `${production.ends_on}T18:00`;
    }
}

/** Today (`YYYY-MM-DD`) in the station timezone. */
function stationToday(): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: props.timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
}

watch(productionId, () => {
    if (!applyingFormState) {
        prefillFromProduction();
    }
});

/** A new booking opened for a production (`?production=`) starts prefilled; edits and copies keep their own details. */
if (!sourceReservation.value) {
    prefillFromProduction();
}

const search = ref('');
const categoryId = ref('');
const locationId = ref('');
const equipmentGroups = ref<AvailabilityEquipmentGroup[]>([]);
const kits = ref<AvailabilityKit[]>([]);
const unavailableEquipment = ref<UnavailableEquipment[]>([]);
const unavailableKits = ref<Array<AvailabilityKit & { reason: string }>>([]);
const availabilityError = ref<string | null>(null);
/** Set when selected equipment or kits no longer exist and were taken out of the selection. */
const selectionWasPruned = ref(false);
const availabilityHttp = useHttp<Record<string, never>, AvailabilityResponse>();
let activeRequest: Promise<AvailabilityResponse> | null = null;
let requestSequence = 0;

const initialEquipment =
    (sourceReservation.value ? null : props.defaults?.equipment_items) ??
    sourceReservation.value?.items
        .filter((item) => !item.source_kit_id)
        .map((item): AvailabilityEquipment => ({
            id: item.equipment_item.id,
            asset_tag: item.equipment_item.asset_tag,
            name: item.equipment_item.name,
            image_url: item.equipment_item.image_url,
            category: item.equipment_item.category?.name ?? null,
            location: item.equipment_item.current_location?.name ?? null,
        })) ??
    [];
const initialKits =
    !sourceReservation.value && props.defaults?.kits?.length
        ? props.defaults.kits
        : Array.from(
              new Map(
                  (sourceReservation.value?.items ?? [])
                      .filter((item) => item.source_kit_id)
                      .map((item) => [
                          item.source_kit_id as string,
                          {
                              id: item.source_kit_id as string,
                              asset_tag: item.source_kit?.asset_tag ?? 'KIT',
                              name:
                                  item.source_kit_name ??
                                  item.source_kit?.name ??
                                  'Kit',
                              image_url: item.source_kit?.image_url ?? null,
                              location: null as string | null,
                              equipment_count:
                                  sourceReservation.value?.items.filter(
                                      (candidate) =>
                                          candidate.source_kit_id ===
                                          item.source_kit_id,
                                  ).length ?? 0,
                          },
                      ]),
              ).values(),
          );
const selectedEquipment = ref(
    new Map(initialEquipment.map((item) => [item.id, item])),
);
const selectedKits = ref(new Map(initialKits.map((kit) => [kit.id, kit])));
const selectedEquipmentList = computed(() => [
    ...selectedEquipment.value.values(),
]);
const selectedKitList = computed(() => [...selectedKits.value.values()]);
const selectedEquipmentIds = computed(
    () => new Set(selectedEquipment.value.keys()),
);
const selectedCount = computed(
    () =>
        selectedEquipmentList.value.length +
        selectedKitList.value.reduce(
            (total, kit) => total + kit.equipment_count,
            0,
        ),
);

function toggleEquipment(item: AvailabilityEquipment) {
    if (selectedEquipment.value.has(item.id)) {
        selectedEquipment.value.delete(item.id);
        unavailableEquipment.value = unavailableEquipment.value.filter(
            (candidate) => candidate.id !== item.id,
        );
    } else {
        selectedEquipment.value.set(item.id, item);
    }
}

function toggleKit(kit: AvailabilityKit) {
    if (selectedKits.value.has(kit.id)) {
        selectedKits.value.delete(kit.id);
        unavailableKits.value = unavailableKits.value.filter(
            (candidate) => candidate.id !== kit.id,
        );
    } else {
        selectedKits.value.set(kit.id, kit);
    }
}

/*
 * Vans: booking a van books its whole loadout kit and says the equipment travels in it (`vehicle_id`).
 * The van can also be chosen alone ("Charger dans un véhicule") when it is booked elsewhere, e.g. by
 * another reservation of the same production.
 */
const vehicleId = ref<string>(
    sourceReservation.value?.vehicle_id ?? props.defaults?.vehicle_id ?? '',
);
/** The van asked for from its page is booked once, the first time it is offered as available. */
let pendingVehicleBooking = props.reservation
    ? null
    : (props.defaults?.vehicle_id ?? null);
const vehicleAvailability = ref<VehicleAvailability[]>([]);
const vehicleOptions = computed(() => props.vehicles ?? []);
const chosenVehicle = computed(() =>
    vehicleOptions.value.find((vehicle) => vehicle.id === vehicleId.value),
);
const chosenVehicleNeedsBooking = computed(() => {
    const vehicle = chosenVehicle.value;

    if (!vehicle || !vehicle.kit_id || selectedKits.value.has(vehicle.kit_id)) {
        return false;
    }

    return !vehicleAvailability.value.find(
        (candidate) => candidate.id === vehicle.id,
    )?.booked_by_production;
});

function vehicleIsBooked(vehicle: VehicleAvailability): boolean {
    return selectedKits.value.has(vehicle.kit_id);
}

function bookPendingVehicle(): void {
    const vehicle = vehicleAvailability.value.find(
        (candidate) => candidate.id === pendingVehicleBooking,
    );

    if (!vehicle || !vehicle.available) {
        return;
    }

    pendingVehicleBooking = null;

    if (!vehicleIsBooked(vehicle)) {
        toggleVehicle(vehicle);
    }
}

function toggleVehicle(vehicle: VehicleAvailability): void {
    if (vehicleIsBooked(vehicle)) {
        selectedKits.value.delete(vehicle.kit_id);
        unavailableKits.value = unavailableKits.value.filter(
            (candidate) => candidate.id !== vehicle.kit_id,
        );

        if (vehicleId.value === vehicle.id) {
            vehicleId.value = '';
        }

        return;
    }

    selectedKits.value.set(vehicle.kit_id, {
        id: vehicle.kit_id,
        asset_tag: vehicle.kit_asset_tag,
        name: `Dotation fixe ${vehicleLabel(vehicle)}`,
        image_url: vehicle.image_url,
        location: null,
        equipment_count: vehicle.equipment_count,
    });
    vehicleId.value = vehicle.id;
}

function replaceEquipment(
    unavailable: AvailabilityEquipment,
    alternative: AvailabilityEquipment,
) {
    selectedEquipment.value.delete(unavailable.id);
    selectedEquipment.value.set(alternative.id, alternative);
    unavailableEquipment.value = unavailableEquipment.value.filter(
        (candidate) => candidate.id !== unavailable.id,
    );
}

async function cancelActiveRequest() {
    const request = activeRequest;

    if (!request) {
        return;
    }

    activeRequest = null;
    availabilityHttp.cancel();
    await request.catch(() => undefined);
}

/**
 * Takes out of the selection the equipment and kits the availability query rejected because they no
 * longer exist (a restored entry can be older than the catalogue).
 */
function dropRejectedSelection(
    sentEquipmentIds: string[],
    sentKitIds: string[],
): boolean {
    let dropped = false;

    for (const field of Object.keys(availabilityHttp.errors)) {
        const [, list, position] =
            /^(equipment_item_ids|kit_ids)\.(\d+)$/.exec(field) ?? [];

        if (!list) {
            continue;
        }

        const selection =
            list === 'kit_ids' ? selectedKits.value : selectedEquipment.value;
        const sentIds = list === 'kit_ids' ? sentKitIds : sentEquipmentIds;

        dropped = selection.delete(sentIds[Number(position)]) || dropped;
    }

    selectionWasPruned.value ||= dropped;

    return dropped;
}

async function loadAvailability() {
    const sequence = ++requestSequence;
    availabilityError.value = null;

    if (!startsAt.value || !endsAt.value || periodIsInvalid.value) {
        equipmentGroups.value = [];
        kits.value = [];
        vehicleAvailability.value = [];
        await cancelActiveRequest();

        return;
    }

    await cancelActiveRequest();

    if (sequence !== requestSequence) {
        return;
    }

    const sentEquipmentIds = selectedEquipmentList.value.map((item) => item.id);
    const sentKitIds = selectedKitList.value.map((kit) => kit.id);
    const request = availabilityHttp.submit(
        ReservationAvailabilityController({
            query: {
                starts_at: startsAt.value,
                ends_at: endsAt.value,
                search: search.value.trim() || undefined,
                equipment_category_id: categoryId.value || undefined,
                location_id: locationId.value || undefined,
                reservation_id: props.reservation?.id,
                equipment_item_ids: sentEquipmentIds,
                kit_ids: sentKitIds,
                production_id: productionId.value || undefined,
            },
        }),
    ) as Promise<AvailabilityResponse>;
    activeRequest = request;

    try {
        // A rejected query (422) resolves without a response; its errors are kept on the request state.
        const response = (await request) as AvailabilityResponse | undefined;

        if (activeRequest !== request) {
            return;
        }

        if (!response) {
            if (!dropRejectedSelection(sentEquipmentIds, sentKitIds)) {
                throw new Error('Availability request rejected.');
            }

            activeRequest = null;
            void loadAvailability();

            return;
        }

        equipmentGroups.value = response.equipment_groups;
        kits.value = response.kits;
        unavailableEquipment.value = response.unavailable_equipment;
        unavailableKits.value = response.unavailable_kits;
        vehicleAvailability.value = response.vehicles ?? [];
        bookPendingVehicle();
    } catch {
        if (activeRequest === request) {
            availabilityError.value =
                'La disponibilité n’a pas pu être vérifiée. Réessayez.';
        }
    } finally {
        if (activeRequest === request) {
            activeRequest = null;
        }
    }
}

useInstantItemSearch(search, () => void loadAvailability());
watch(
    [startsAt, endsAt, categoryId, locationId, productionId],
    () => void loadAvailability(),
);
onBeforeUnmount(() => availabilityHttp.cancel());

/*
 * Local entry: a new booking being filled in is kept in the browser (per user, station and entry URL) so
 * a reload or a later visit resumes it. It is dropped once the reservation is saved or the form reset.
 */
type FormState = {
    productionId: string;
    startsAt: string;
    endsAt: string;
    title: string;
    purpose: string;
    destination: string;
    responsibleUserId: number;
    handoffMode: HandoffMode;
    vehicleId: string;
    conflictOverrideReason: string;
    equipment: AvailabilityEquipment[];
    kits: AvailabilityKit[];
};

const page = usePage();
const savedEntryKey = props.reservation
    ? null
    : `kizai.reservation-entry.v1.${page.props.auth.user.id}.${page.props.auth.activeStation?.id ?? 'none'}.${page.url}`;
/** When the entry resumed on this visit was last saved (ISO date), `null` when the form started fresh. */
const restoredEntrySavedAt = ref<string | null>(null);
const resetDialogOpen = ref(false);
let entryWasSubmitted = false;

function currentFormState(): FormState {
    return {
        productionId: productionId.value,
        startsAt: startsAt.value,
        endsAt: endsAt.value,
        title: title.value,
        purpose: purpose.value,
        destination: destination.value,
        responsibleUserId: Number(selectedResponsibleUserId.value),
        handoffMode: selectedHandoffMode.value,
        vehicleId: vehicleId.value,
        conflictOverrideReason: conflictOverrideReason.value,
        equipment: selectedEquipmentList.value,
        kits: selectedKitList.value,
    };
}

/** What a fresh load of this page shows, to tell an untouched form apart and to reset to. */
const initialFormState = JSON.stringify(currentFormState());
const hasUnsavedEntry = computed(
    () => JSON.stringify(currentFormState()) !== initialFormState,
);
const restoredEntryDate = computed(() =>
    restoredEntrySavedAt.value
        ? new Intl.DateTimeFormat('fr-CH', {
              dateStyle: 'short',
              timeStyle: 'short',
          }).format(new Date(restoredEntrySavedAt.value))
        : null,
);

async function applyFormState(state: FormState): Promise<void> {
    applyingFormState = true;
    productionId.value = state.productionId;
    startsAt.value = state.startsAt;
    endsAt.value = state.endsAt;
    title.value = state.title;
    purpose.value = state.purpose;
    destination.value = state.destination;
    selectedResponsibleUserId.value = state.responsibleUserId;
    selectedHandoffMode.value = state.handoffMode;
    vehicleId.value = state.vehicleId;
    conflictOverrideReason.value = state.conflictOverrideReason;
    selectedEquipment.value = new Map(
        state.equipment.map((item) => [item.id, item]),
    );
    selectedKits.value = new Map(state.kits.map((kit) => [kit.id, kit]));
    unavailableEquipment.value = [];
    unavailableKits.value = [];
    await nextTick();
    applyingFormState = false;
}

/** Reads a saved entry, dropping what is malformed or refers to options that are no longer offered. */
function readSavedEntry(): { savedAt: string; state: FormState } | null {
    if (!savedEntryKey) {
        return null;
    }

    try {
        const saved = JSON.parse(localStorage.getItem(savedEntryKey) ?? 'null');
        const state = saved?.state;

        if (
            typeof saved?.savedAt !== 'string' ||
            Number.isNaN(Date.parse(saved.savedAt)) ||
            typeof state !== 'object' ||
            state === null
        ) {
            return null;
        }

        const text = (value: unknown): string =>
            typeof value === 'string' ? value : '';
        const selection = <T extends { id: string }>(value: unknown): T[] =>
            Array.isArray(value)
                ? value.filter(
                      (entry): entry is T =>
                          typeof entry?.id === 'string' &&
                          typeof entry?.name === 'string' &&
                          typeof entry?.asset_tag === 'string',
                  )
                : [];
        const initial = JSON.parse(initialFormState) as FormState;
        const responsible =
            props.members.find(
                (member) => member.id === Number(state.responsibleUserId),
            ) ??
            props.members.find(
                (member) => member.id === initial.responsibleUserId,
            );
        const productionId = text(state.productionId);
        const vehicleId = text(state.vehicleId);

        return {
            savedAt: saved.savedAt,
            state: {
                productionId: props.productions.some(
                    (production) => production.id === productionId,
                )
                    ? productionId
                    : '',
                startsAt: text(state.startsAt),
                endsAt: text(state.endsAt),
                title: text(state.title),
                purpose: text(state.purpose),
                destination: text(state.destination),
                responsibleUserId: responsible?.id ?? initial.responsibleUserId,
                handoffMode:
                    state.handoffMode === 'self_service' &&
                    responsible?.can_self_service
                        ? 'self_service'
                        : 'manager',
                vehicleId: vehicleOptions.value.some(
                    (vehicle) => vehicle.id === vehicleId,
                )
                    ? vehicleId
                    : '',
                conflictOverrideReason: props.canManage
                    ? text(state.conflictOverrideReason)
                    : '',
                equipment: selection<AvailabilityEquipment>(state.equipment),
                kits: selection<AvailabilityKit>(state.kits).filter(
                    (kit) => typeof kit.equipment_count === 'number',
                ),
            },
        };
    } catch {
        return null;
    }
}

function forgetSavedEntry(): void {
    if (!savedEntryKey) {
        return;
    }

    try {
        localStorage.removeItem(savedEntryKey);
    } catch {
        // Storage is unavailable (private mode, blocked): there is nothing to forget.
    }
}

async function restoreSavedEntry(): Promise<void> {
    const saved = readSavedEntry();

    if (!saved) {
        forgetSavedEntry();

        return;
    }

    // The saved selection already says whether the van asked for from its page is booked.
    pendingVehicleBooking = null;
    await applyFormState(saved.state);
    restoredEntrySavedAt.value = hasUnsavedEntry.value ? saved.savedAt : null;
}

/** Puts the form back to what a fresh load shows and forgets the saved entry. */
async function resetForm(clearErrors: () => void): Promise<void> {
    resetDialogOpen.value = false;
    forgetSavedEntry();
    restoredEntrySavedAt.value = null;
    selectionWasPruned.value = false;
    search.value = '';
    categoryId.value = '';
    locationId.value = '';
    pendingVehicleBooking = props.defaults?.vehicle_id ?? null;
    clearErrors();
    await applyFormState(JSON.parse(initialFormState) as FormState);
    void loadAvailability();
}

function forgetSubmittedEntry(): void {
    entryWasSubmitted = true;
    forgetSavedEntry();
}

watch(
    () => JSON.stringify(currentFormState()),
    (serializedState) => {
        if (!savedEntryKey || applyingFormState || entryWasSubmitted) {
            return;
        }

        if (serializedState === initialFormState) {
            forgetSavedEntry();

            return;
        }

        try {
            localStorage.setItem(
                savedEntryKey,
                JSON.stringify({
                    savedAt: new Date().toISOString(),
                    state: JSON.parse(serializedState),
                }),
            );
        } catch {
            // Storage is full or unavailable: the form keeps working without being saved.
        }
    },
);

onMounted(async () => {
    await restoreSavedEntry();
    void loadAvailability();
});
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader
                :title="
                    reservation
                        ? 'Modifier la réservation'
                        : 'Planifier une réservation'
                "
                :description="`Choisissez d’abord la période : Kizai ne propose ensuite que le matériel disponible. Heures affichées en ${timezone}.`"
            >
                <template v-if="copySource" #meta>
                    <div
                        class="border-primary/20 bg-primary/5 flex items-start gap-3 rounded-lg border p-4 text-sm"
                    >
                        <Repeat2 class="text-primary mt-0.5 size-4 shrink-0" />
                        <p>
                            Les détails et le matériel de
                            <strong>« {{ copySource.title }} »</strong> ont été
                            repris. Choisissez une nouvelle période avant
                            l’envoi.
                        </p>
                    </div>
                </template>
                <template #actions>
                    <Button as-child variant="outline">
                        <Link :href="reservation ? show(reservation) : index()">
                            <ArrowLeft class="size-4" />Retour
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <Form
                v-bind="reservation ? update.form(reservation) : store.form()"
                #default="{ errors, processing, clearErrors }"
                class="grid grid-cols-1 gap-7 lg:grid-cols-[minmax(0,1fr)_19rem] lg:items-start"
                @success="forgetSubmittedEntry"
            >
                <div
                    v-if="restoredEntryDate"
                    role="status"
                    class="border-primary/20 bg-primary/5 flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4 text-sm lg:col-span-2"
                >
                    <p>
                        Votre saisie du {{ restoredEntryDate }} a été reprise
                        depuis ce navigateur.
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="resetDialogOpen = true"
                    >
                        <RotateCcw class="size-4" />Réinitialiser
                    </Button>
                </div>
                <AlertDialog v-model:open="resetDialogOpen">
                    <AlertDialogContent>
                        <AlertDialogHeader>
                            <AlertDialogTitle
                                >Réinitialiser le formulaire ?</AlertDialogTitle
                            >
                            <AlertDialogDescription>
                                Votre saisie et le matériel sélectionné seront
                                effacés de ce navigateur. Cette action est
                                irréversible.
                            </AlertDialogDescription>
                        </AlertDialogHeader>
                        <AlertDialogFooter>
                            <AlertDialogCancel>Annuler</AlertDialogCancel>
                            <AlertDialogAction @click="resetForm(clearErrors)"
                                >Réinitialiser</AlertDialogAction
                            >
                        </AlertDialogFooter>
                    </AlertDialogContent>
                </AlertDialog>
                <div class="grid gap-7">
                    <section
                        v-if="productions.length"
                        class="bg-card grid gap-2 rounded-xl border p-5 shadow-sm md:p-7"
                    >
                        <Label for="production_id"
                            >Production (facultatif)</Label
                        >
                        <ProductionSelect
                            id="production_id"
                            v-model="productionId"
                            name="production_id"
                            :productions="productions"
                            aria-describedby="production_id_help"
                        />
                        <p
                            id="production_id_help"
                            class="text-muted-foreground text-xs"
                        >
                            Rattachez la réservation à un tournage ou à une
                            émission : le titre, la destination et la période
                            encore vides sont repris de la production.
                        </p>
                        <InputError :message="errors.production_id" />
                    </section>

                    <section
                        class="bg-card grid grid-cols-1 gap-5 rounded-xl border p-5 shadow-sm md:grid-cols-2 md:p-7"
                    >
                        <div class="md:col-span-2">
                            <p
                                class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                            >
                                1 · Période
                            </p>
                            <h2 class="mt-1 text-lg font-semibold">
                                Quand en avez-vous besoin ?
                            </h2>
                        </div>
                        <div class="grid gap-2">
                            <Label for="starts_at">Début</Label>
                            <Input
                                id="starts_at"
                                v-model="startsAt"
                                name="starts_at"
                                type="datetime-local"
                                required
                            />
                            <InputError :message="errors.starts_at" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="ends_at">Fin</Label>
                            <Input
                                id="ends_at"
                                v-model="endsAt"
                                name="ends_at"
                                type="datetime-local"
                                :min="startsAt || undefined"
                                :aria-invalid="periodIsInvalid || undefined"
                                required
                            />
                            <InputError
                                :message="
                                    periodIsInvalid
                                        ? 'La fin doit être postérieure au début.'
                                        : errors.ends_at
                                "
                            />
                        </div>
                    </section>

                    <section
                        v-if="vehicleOptions.length"
                        class="bg-card grid gap-5 rounded-xl border p-5 shadow-sm md:p-7"
                        aria-labelledby="vehicle-title"
                    >
                        <div>
                            <p
                                class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                            >
                                Véhicule (facultatif)
                            </p>
                            <h2
                                id="vehicle-title"
                                class="mt-1 text-lg font-semibold"
                            >
                                Partir avec un véhicule de production
                            </h2>
                            <p class="text-muted-foreground mt-1 text-sm">
                                Réserver un véhicule réserve aussi toute sa
                                dotation fixe : l’équipement installé ne se
                                réserve pas séparément. Un équipement installé
                                indisponible (maintenance, manquant…) n’empêche
                                pas le départ : le véhicule part sans lui.
                            </p>
                        </div>

                        <p
                            v-if="!vehicleAvailability.length"
                            class="bg-muted text-muted-foreground rounded-lg p-4 text-sm"
                        >
                            Choisissez la période pour voir les véhicules
                            disponibles.
                        </p>
                        <div
                            v-else
                            class="grid grid-cols-1 gap-3 sm:grid-cols-2"
                            role="group"
                            aria-label="Véhicules disponibles"
                        >
                            <button
                                v-for="vehicle in vehicleAvailability"
                                :key="vehicle.id"
                                type="button"
                                class="flex min-h-11 items-center gap-3 rounded-lg border p-3 text-left transition disabled:cursor-not-allowed disabled:opacity-60"
                                :class="
                                    vehicleIsBooked(vehicle)
                                        ? 'border-primary bg-primary/5'
                                        : 'hover:bg-muted/50'
                                "
                                :disabled="
                                    !vehicle.available &&
                                    !vehicleIsBooked(vehicle)
                                "
                                :aria-pressed="vehicleIsBooked(vehicle)"
                                @click="toggleVehicle(vehicle)"
                            >
                                <CatalogImage
                                    :src="vehicle.image_url"
                                    :alt="vehicle.name"
                                    class="size-14 shrink-0 rounded-lg border"
                                />
                                <span class="grid min-w-0 flex-1 gap-0.5">
                                    <strong class="truncate text-sm">{{
                                        vehicle.name
                                    }}</strong>
                                    <span class="text-muted-foreground text-xs">
                                        {{ vehicle.plate }} ·
                                        {{ vehicle.equipment_count }} éléments
                                        <template v-if="vehicle.seats">
                                            · {{ vehicle.seats }} places
                                        </template>
                                    </span>
                                    <span
                                        v-if="vehicle.reason"
                                        class="text-kizai-terracotta text-xs"
                                        >{{ vehicle.reason }}</span
                                    >
                                    <span
                                        v-else-if="vehicle.warning"
                                        class="text-kizai-mustard flex items-start gap-1 text-xs"
                                    >
                                        <AlertTriangle
                                            class="mt-0.5 size-3 shrink-0"
                                            aria-hidden="true"
                                        />{{ vehicle.warning }}</span
                                    >
                                </span>
                                <Check
                                    v-if="vehicleIsBooked(vehicle)"
                                    class="text-primary size-5 shrink-0"
                                    aria-hidden="true"
                                />
                                <Truck
                                    v-else
                                    class="text-muted-foreground size-5 shrink-0"
                                    aria-hidden="true"
                                />
                            </button>
                        </div>

                        <div class="grid gap-2">
                            <Label for="vehicle_id"
                                >Charger dans un véhicule</Label
                            >
                            <NativeSelect
                                id="vehicle_id"
                                v-model="vehicleId"
                                name="vehicle_id"
                                class="min-h-11"
                                aria-describedby="vehicle_id_help"
                            >
                                <option value="">Aucun véhicule</option>
                                <option
                                    v-for="vehicle in vehicleOptions"
                                    :key="vehicle.id"
                                    :value="vehicle.id"
                                >
                                    {{ vehicleLabel(vehicle)
                                    }}{{ vehicle.archived ? ' (archivé)' : '' }}
                                </option>
                            </NativeSelect>
                            <p
                                id="vehicle_id_help"
                                class="text-muted-foreground text-xs"
                            >
                                Le matériel de cette réservation voyage dans ce
                                véhicule : la liste de préparation devient le
                                contrôle du chargement.
                            </p>
                            <p
                                v-if="chosenVehicleNeedsBooking"
                                role="status"
                                class="border-kizai-mustard/50 bg-kizai-pale-mustard/15 flex items-start gap-2 rounded-lg border p-3 text-sm"
                            >
                                <AlertTriangle
                                    class="text-kizai-mustard mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                Ce véhicule n’est réservé ni par cette
                                réservation ni par une autre réservation de la
                                même production sur cette période. Réservez-le
                                ci-dessus ou vérifiez qu’il sera bien
                                disponible.
                            </p>
                            <InputError :message="errors.vehicle_id" />
                        </div>
                    </section>

                    <section
                        class="bg-card grid gap-5 rounded-xl border p-5 shadow-sm md:p-7"
                    >
                        <div>
                            <p
                                class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                            >
                                2 · Matériel
                            </p>
                            <h2 class="mt-1 text-lg font-semibold">
                                De quoi avez-vous besoin ?
                            </h2>
                        </div>

                        <div
                            class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-[1fr_12rem_12rem_auto]"
                        >
                            <label class="relative">
                                <span class="sr-only"
                                    >Rechercher le matériel</span
                                >
                                <Search
                                    class="text-muted-foreground absolute top-3 left-3 size-4"
                                />
                                <Input
                                    v-model="search"
                                    type="search"
                                    class="pl-9"
                                    placeholder="Caméra, micro, trépied, marque…"
                                    enterkeyhint="search"
                                    @keydown.enter.prevent="loadAvailability"
                                />
                            </label>
                            <label class="relative">
                                <span class="sr-only">Catégorie</span>
                                <NativeSelect
                                    v-model="categoryId"
                                    class="h-10 appearance-none pr-9"
                                >
                                    <option value="">
                                        Toutes les catégories
                                    </option>
                                    <option
                                        v-for="category in equipmentCategories"
                                        :key="category.id"
                                        :value="String(category.id)"
                                    >
                                        {{ category.name }}
                                    </option>
                                </NativeSelect>
                                <ChevronDown
                                    class="text-muted-foreground pointer-events-none absolute top-3 right-3 size-4"
                                />
                            </label>
                            <label class="relative">
                                <span class="sr-only">Emplacement</span>
                                <NativeSelect
                                    v-model="locationId"
                                    class="h-10 appearance-none pr-9"
                                >
                                    <option value="">
                                        Tous les emplacements
                                    </option>
                                    <option
                                        v-for="location in locations"
                                        :key="location.id"
                                        :value="String(location.id)"
                                    >
                                        {{ location.name }}
                                    </option>
                                </NativeSelect>
                                <ChevronDown
                                    class="text-muted-foreground pointer-events-none absolute top-3 right-3 size-4"
                                />
                            </label>
                            <Button
                                type="button"
                                variant="outline"
                                :disabled="availabilityHttp.processing"
                                @click="loadAvailability"
                            >
                                <Spinner v-if="availabilityHttp.processing" />
                                Rechercher
                            </Button>
                        </div>

                        <p
                            v-if="!startsAt || !endsAt"
                            class="bg-muted text-muted-foreground rounded-lg p-4 text-sm"
                        >
                            Renseignez le début et la fin pour afficher les
                            disponibilités.
                        </p>
                        <p
                            v-if="availabilityError"
                            class="text-destructive text-sm"
                        >
                            {{ availabilityError }}
                        </p>
                        <p
                            v-if="selectionWasPruned"
                            role="status"
                            class="bg-muted text-muted-foreground rounded-lg p-4 text-sm"
                        >
                            Du matériel de votre sélection n’existe plus et a
                            été retiré.
                        </p>

                        <div
                            v-if="
                                unavailableEquipment.length ||
                                unavailableKits.length
                            "
                            class="border-kizai-terracotta/30 bg-kizai-terracotta/5 grid gap-3 rounded-xl border p-4"
                        >
                            <div class="flex items-start gap-2 text-sm">
                                <AlertTriangle
                                    class="text-kizai-terracotta mt-0.5 size-4 shrink-0"
                                />
                                <div>
                                    <strong
                                        >La période affecte la
                                        sélection.</strong
                                    >
                                    <p class="text-muted-foreground">
                                        Retirez l’élément, choisissez une
                                        alternative ou documentez une dérogation
                                        si vous êtes responsable.
                                    </p>
                                </div>
                            </div>
                            <div
                                v-for="item in unavailableEquipment"
                                :key="item.id"
                                class="bg-background rounded-lg border p-3 text-sm"
                            >
                                <div class="flex justify-between gap-3">
                                    <span>
                                        <strong
                                            >{{ item.asset_tag }} ·
                                            {{ item.name }}</strong
                                        >
                                        <span
                                            class="text-muted-foreground block text-xs"
                                            >{{ item.reason }}</span
                                        >
                                        <BlockingReservationsPopover
                                            :reservations="item.reservations"
                                            :subject="item.asset_tag"
                                            :timezone="timezone"
                                        />
                                    </span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        @click="toggleEquipment(item)"
                                    >
                                        <X class="size-4" />Retirer
                                    </Button>
                                </div>
                                <div
                                    v-if="item.alternatives.length"
                                    class="mt-3 flex flex-wrap gap-2"
                                >
                                    <Button
                                        v-for="alternative in item.alternatives"
                                        :key="alternative.id"
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        @click="
                                            replaceEquipment(item, alternative)
                                        "
                                    >
                                        Choisir {{ alternative.asset_tag }}
                                    </Button>
                                </div>
                            </div>
                            <div
                                v-for="kit in unavailableKits"
                                :key="kit.id"
                                class="bg-background flex justify-between gap-3 rounded-lg border p-3 text-sm"
                            >
                                <span>
                                    <strong
                                        >{{ kit.asset_tag }} ·
                                        {{ kit.name }}</strong
                                    >
                                    <span
                                        class="text-muted-foreground block text-xs"
                                        >{{ kit.reason }}</span
                                    >
                                </span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    @click="toggleKit(kit)"
                                >
                                    <X class="size-4" />Retirer
                                </Button>
                            </div>
                        </div>

                        <div v-if="kits.length" class="grid gap-3">
                            <div class="flex items-center gap-2">
                                <Package
                                    class="text-primary size-4"
                                    aria-hidden="true"
                                />
                                <h3
                                    id="available-kits-title"
                                    class="text-sm leading-none font-medium"
                                >
                                    Kits entièrement disponibles
                                </h3>
                            </div>
                            <div
                                class="grid grid-cols-1 gap-3 sm:grid-cols-2"
                                role="group"
                                aria-labelledby="available-kits-title"
                            >
                                <button
                                    v-for="kit in kits"
                                    :key="kit.id"
                                    type="button"
                                    class="hover:border-primary hover:bg-primary/5 flex gap-3 rounded-lg border p-3 text-left"
                                    :class="{
                                        'border-primary bg-primary/5':
                                            selectedKits.has(kit.id),
                                    }"
                                    :aria-pressed="selectedKits.has(kit.id)"
                                    @click="toggleKit(kit)"
                                >
                                    <CatalogImage
                                        :src="kit.image_url"
                                        :alt="kit.name"
                                        kind="kit"
                                        class="size-14 rounded-lg border"
                                    />
                                    <span class="min-w-0 flex-1">
                                        <strong class="block truncate"
                                            >{{ kit.asset_tag }} ·
                                            {{ kit.name }}</strong
                                        >
                                        <span
                                            class="text-muted-foreground mt-1 block text-xs"
                                            >{{ kit.equipment_count }} éléments
                                            ·
                                            {{
                                                kit.location ??
                                                'Emplacement non défini'
                                            }}</span
                                        >
                                    </span>
                                    <Check
                                        v-if="selectedKits.has(kit.id)"
                                        class="text-primary size-5 shrink-0"
                                    />
                                </button>
                            </div>
                        </div>

                        <div class="grid gap-3">
                            <h3
                                id="available-equipment-title"
                                class="text-sm leading-none font-medium"
                            >
                                Matériel par type
                            </h3>
                            <p class="text-muted-foreground -mt-1 text-xs">
                                Indiquez la quantité voulue : Kizai attribue les
                                unités libres sur la période. Le matériel déjà
                                réservé ou en maintenance reste affiché, avec la
                                raison de son indisponibilité.
                            </p>
                            <EquipmentTypePicker
                                v-if="equipmentGroups.length"
                                :groups="equipmentGroups"
                                :selected-ids="selectedEquipmentIds"
                                :timezone="timezone"
                                aria-labelledby="available-equipment-title"
                                @toggle="toggleEquipment"
                            />
                            <p
                                v-else-if="
                                    startsAt &&
                                    endsAt &&
                                    !availabilityHttp.processing
                                "
                                class="bg-muted text-muted-foreground rounded-lg p-4 text-sm"
                            >
                                Aucun matériel ne correspond aux filtres.
                            </p>
                            <InputError
                                :message="
                                    errors.equipment_item_ids ?? errors.kit_ids
                                "
                            />
                        </div>
                    </section>

                    <section
                        class="bg-card grid grid-cols-1 gap-5 rounded-xl border p-5 shadow-sm md:grid-cols-2 md:p-7"
                    >
                        <div class="md:col-span-2">
                            <p
                                class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                            >
                                3 · Détails
                            </p>
                            <h2 class="mt-1 text-lg font-semibold">
                                Finaliser la demande
                            </h2>
                        </div>
                        <div class="grid gap-2 md:col-span-2">
                            <Label for="title">Titre</Label>
                            <Input
                                id="title"
                                v-model="title"
                                name="title"
                                required
                                maxlength="160"
                                placeholder="Direct du journal du soir"
                            />
                            <InputError :message="errors.title" />
                        </div>
                        <div class="grid gap-2 md:col-span-2">
                            <Label for="purpose">Objet</Label>
                            <Textarea
                                id="purpose"
                                v-model="purpose"
                                name="purpose"
                                required
                                rows="3"
                            />
                            <InputError :message="errors.purpose" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="destination"
                                >Destination / plateau</Label
                            >
                            <Input
                                id="destination"
                                v-model="destination"
                                name="destination"
                                required
                                maxlength="1000"
                                placeholder="Studio 2 ou adresse de tournage"
                            />
                            <InputError :message="errors.destination" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="responsible_user_id"
                                >Emprunteur responsable</Label
                            >
                            <div class="relative">
                                <NativeSelect
                                    id="responsible_user_id"
                                    v-model="selectedResponsibleUserId"
                                    name="responsible_user_id"
                                    required
                                    class="appearance-none pr-10"
                                >
                                    <option
                                        v-for="member in members"
                                        :key="member.id"
                                        :value="member.id"
                                    >
                                        {{ member.name }}
                                    </option>
                                </NativeSelect>
                                <ChevronDown
                                    class="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2"
                                />
                            </div>
                            <InputError :message="errors.responsible_user_id" />
                        </div>
                        <div
                            class="grid gap-2"
                            :class="{ 'md:col-span-2': !canManage }"
                        >
                            <Label for="handoff_mode">Mode de remise</Label>
                            <div class="relative">
                                <NativeSelect
                                    id="handoff_mode"
                                    v-model="selectedHandoffMode"
                                    name="handoff_mode"
                                    required
                                    class="appearance-none pr-10"
                                >
                                    <option value="manager">
                                        Remise par un responsable
                                    </option>
                                    <option
                                        v-if="selectedResponsibleCanSelfService"
                                        value="self_service"
                                    >
                                        Libre-service autorisé
                                    </option>
                                </NativeSelect>
                                <ChevronDown
                                    class="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2"
                                />
                            </div>
                            <p
                                v-if="!selectedResponsibleCanSelfService"
                                class="text-muted-foreground text-xs"
                            >
                                Cet emprunteur n’est pas autorisé au
                                libre-service.
                            </p>
                            <InputError :message="errors.handoff_mode" />
                        </div>
                        <div v-if="canManage" class="grid gap-2">
                            <Label for="conflict_override_reason"
                                >Motif de dérogation au conflit</Label
                            >
                            <Input
                                id="conflict_override_reason"
                                v-model="conflictOverrideReason"
                                name="conflict_override_reason"
                                placeholder="Obligatoire pour valider un conflit"
                                :aria-describedby="
                                    reservation?.conflict_override_reason
                                        ? 'conflict_override_previous'
                                        : undefined
                                "
                            />
                            <p
                                v-if="reservation?.conflict_override_reason"
                                id="conflict_override_previous"
                                class="text-muted-foreground text-xs"
                            >
                                Motif enregistré lors de la dernière validation
                                : «&nbsp;{{
                                    reservation.conflict_override_reason
                                }}&nbsp;». Il n’est pas repris : saisissez un
                                nouveau motif pour accepter à nouveau un
                                conflit.
                            </p>
                            <InputError
                                :message="errors.conflict_override_reason"
                            />
                        </div>
                    </section>
                </div>

                <aside
                    class="bg-card grid min-w-0 grid-cols-1 gap-4 rounded-xl border p-5 shadow-sm lg:sticky lg:top-6"
                >
                    <div>
                        <p
                            class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                        >
                            Sélection
                        </p>
                        <p class="mt-1 text-3xl font-semibold">
                            {{ selectedCount }}
                        </p>
                        <p class="text-muted-foreground text-xs">
                            éléments estimés
                        </p>
                    </div>
                    <div
                        v-if="selectedKitList.length"
                        class="grid grid-cols-1 gap-2"
                    >
                        <p class="text-xs font-semibold">Kits</p>
                        <button
                            v-for="kit in selectedKitList"
                            :key="kit.id"
                            type="button"
                            class="bg-muted flex items-center justify-between gap-2 rounded-lg p-2 text-left text-xs"
                            :aria-label="`Retirer le kit ${kit.asset_tag} ${kit.name} de la sélection`"
                            @click="toggleKit(kit)"
                        >
                            <span class="min-w-0 truncate"
                                ><span class="text-primary font-mono">{{
                                    kit.asset_tag
                                }}</span>
                                {{ kit.name }}</span
                            >
                            <X class="size-3.5 shrink-0" />
                        </button>
                    </div>
                    <div
                        v-if="selectedEquipmentList.length"
                        class="grid grid-cols-1 gap-2"
                    >
                        <p class="text-xs font-semibold">Matériel individuel</p>
                        <button
                            v-for="item in selectedEquipmentList"
                            :key="item.id"
                            type="button"
                            class="bg-muted flex items-center justify-between gap-2 rounded-lg p-2 text-left text-xs"
                            :aria-label="`Retirer ${item.asset_tag} ${item.name} de la sélection`"
                            @click="toggleEquipment(item)"
                        >
                            <span class="min-w-0 truncate"
                                ><span class="text-primary font-mono">{{
                                    item.asset_tag
                                }}</span>
                                {{ item.name }}</span
                            >
                            <X class="size-3.5 shrink-0" />
                        </button>
                    </div>
                    <p
                        v-if="!selectedCount"
                        class="text-muted-foreground text-sm"
                    >
                        Ajoutez au moins un matériel ou un kit.
                    </p>
                    <input
                        v-for="item in selectedEquipmentList"
                        :key="`equipment-${item.id}`"
                        type="hidden"
                        name="equipment_item_ids[]"
                        :value="item.id"
                    />
                    <input
                        v-for="kit in selectedKitList"
                        :key="`kit-${kit.id}`"
                        type="hidden"
                        name="kit_ids[]"
                        :value="kit.id"
                    />
                    <InputError :message="errors.reservation" />
                    <div class="grid gap-2 border-t pt-4">
                        <Button
                            type="submit"
                            name="submit"
                            value="1"
                            :disabled="
                                processing || !selectedCount || periodIsInvalid
                            "
                        >
                            <Spinner v-if="processing" />
                            <CalendarCheck2 class="size-4" />
                            {{
                                isDraft
                                    ? 'Soumettre la demande'
                                    : reservation
                                      ? 'Enregistrer les modifications'
                                      : 'Demander la réservation'
                            }}
                        </Button>
                        <Button
                            v-if="!reservation || isDraft"
                            type="submit"
                            variant="outline"
                            name="submit"
                            value="0"
                            :disabled="
                                processing || !selectedCount || periodIsInvalid
                            "
                        >
                            Enregistrer le brouillon
                        </Button>
                        <Button
                            v-if="savedEntryKey"
                            type="button"
                            variant="outline"
                            :disabled="processing || !hasUnsavedEntry"
                            @click="resetDialogOpen = true"
                        >
                            <RotateCcw class="size-4" />Réinitialiser le
                            formulaire
                        </Button>
                    </div>
                </aside>
            </Form>
        </main>
    </div>
</template>
