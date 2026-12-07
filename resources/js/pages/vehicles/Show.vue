<script setup lang="ts">
import {
    Form,
    Link,
    router,
    setLayoutProps,
    useForm,
    usePage,
} from '@inertiajs/vue3';
import {
    AlertTriangle,
    Archive,
    ArchiveRestore,
    CalendarDays,
    CalendarPlus,
    CircleAlert,
    ClipboardCheck,
    Gauge,
    History,
    PackageOpen,
    Pencil,
    Truck,
    Wrench,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import { store as startAudit } from '@/actions/App/Http/Controllers/InventoryAuditController';
import { show as productionShow } from '@/actions/App/Http/Controllers/ProductionController';
import {
    create as reservationCreate,
    show as reservationShow,
} from '@/actions/App/Http/Controllers/ReservationController';
import VehicleController from '@/actions/App/Http/Controllers/VehicleController';
import {
    ConfirmationAction,
    EmptyState,
    PageHeader,
} from '@/components/application';
import InputError from '@/components/InputError.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type {
    VehicleBoardEntry,
    VehicleEquipmentRow,
    VehicleProfile,
} from '@/components/vehicles/types';
import {
    formatCalendarDate,
    formatKilometres,
    formatVehiclePeriod,
    leftOutFittedItemLabel,
    maintenanceDueLabel,
    vehicleLabel,
    vehicleStatusLabel,
} from '@/components/vehicles/vehicleLabels';
import type { VehicleReservationSummary } from '@/types';

type VehicleDetail = VehicleProfile &
    VehicleBoardEntry & {
        vin: string | null;
        payload_kg: number | null;
        fuel_type: string | null;
        fuel_label: string | null;
        notes: string | null;
        location: { id: number; name: string } | null;
        kit: {
            id: string;
            asset_tag: string;
            name: string;
            archived_at: string | null;
        } | null;
    };

const props = defineProps<{
    vehicle: VehicleDetail;
    chassis: {
        id: string;
        asset_tag: string;
        name: string;
        manufacturer: string | null;
        model: string | null;
        serial_number: string | null;
        image_url: string | null;
        thumbnail_url: string | null;
        condition: string;
        lifecycle_status: string;
        custody_status: string;
        category: string | null;
    };
    /** The fitted loadout without the chassis; `in_van` says whether the item sits in the cargo space. */
    fittedItems: Array<VehicleEquipmentRow & { in_van: boolean }>;
    /** Equipment of open reservations travelling in the van, outside its loadout. */
    currentLoad: Array<
        VehicleEquipmentRow & { reservation: VehicleReservationSummary }
    >;
    /** Current and upcoming reservations booking the van or loading equipment into it. */
    planning: Array<VehicleReservationSummary & { books_vehicle: boolean }>;
    maintenance: {
        plans: Array<{
            id: number;
            name: string;
            interval_months: number | null;
            interval_km: number | null;
            next_due_on: string | null;
            next_due_km: number | null;
            last_done_on: string | null;
            is_overdue: boolean;
        }>;
        issues: Array<{
            id: number;
            type: string;
            type_label: string;
            status: string;
            opened_at: string;
            expected_back_on: string | null;
            vendor: string | null;
            description: string | null;
        }>;
    };
    odometerReadings: Array<{
        id: number;
        odometer_km: number;
        phase: string;
        phase_label: string;
        reported_at: string;
        actor: string | null;
        reservation: { id: string; title: string; can_view_details: boolean };
    }>;
    qrCode: string;
    timezone: string;
    links: { maintenance: string | null };
    permissions: {
        update: boolean;
        archive: boolean;
        restore: boolean;
        createReservation: boolean;
        auditLoadout: boolean;
        viewLedger: boolean;
    };
}>();

const title = computed(() =>
    vehicleLabel({ plate: props.vehicle.plate, name: props.chassis.name }),
);

setLayoutProps({
    breadcrumbs: [
        { title: 'Véhicules', href: VehicleController.index() },
        { title: title.value, href: VehicleController.show(props.vehicle.id) },
    ],
});

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);
const isArchived = computed(() => Boolean(props.vehicle.archived_at));
const archiveOpen = ref(false);
const archiveForm = useForm({});
const restoring = ref(false);
const fittedInVan = computed(
    () => props.fittedItems.filter((item) => item.in_van).length,
);
const auditName = computed(
    () =>
        `Chargement ${props.vehicle.plate} · ${new Intl.DateTimeFormat('fr-CH', { dateStyle: 'medium', timeZone: props.timezone }).format(new Date())}`,
);
const dateTime = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.timezone,
});
const modelLabel = computed(() =>
    [props.chassis.manufacturer, props.chassis.model].filter(Boolean).join(' '),
);

const facts = computed(() =>
    [
        { label: 'Plaque', value: props.vehicle.plate },
        { label: 'Modèle', value: modelLabel.value || null },
        { label: 'Numéro de châssis (VIN)', value: props.vehicle.vin },
        {
            label: 'Places',
            value: props.vehicle.seats ? String(props.vehicle.seats) : null,
        },
        {
            label: 'Charge utile',
            value: props.vehicle.payload_kg
                ? `${props.vehicle.payload_kg} kg`
                : null,
        },
        { label: 'Permis requis', value: props.vehicle.license_category },
        { label: 'Carburant', value: props.vehicle.fuel_label },
        {
            label: 'Kilométrage',
            value: formatKilometres(props.vehicle.odometer_km),
        },
        {
            label: 'Espace de chargement',
            value: props.vehicle.location?.name ?? null,
        },
    ].filter((fact) => fact.value),
);

function archiveVehicle(): void {
    archiveForm.submit(VehicleController.destroy(props.vehicle.id), {
        preserveScroll: true,
        onFinish: () => {
            archiveOpen.value = false;
        },
    });
}

function restoreVehicle(): void {
    router.post(
        VehicleController.restore(props.vehicle.id),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                restoring.value = true;
            },
            onFinish: () => {
                restoring.value = false;
            },
        },
    );
}

function period(reservation: VehicleReservationSummary): string {
    return formatVehiclePeriod(
        reservation.starts_at,
        reservation.ends_at,
        props.timezone,
    );
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader :title="chassis.name">
                <template #badge>
                    <StatusBadge
                        v-if="!isArchived"
                        :status="vehicle.status"
                        :label="
                            vehicle.status === 'available' &&
                            vehicle.left_out_fitted_items.length
                                ? vehicleStatusLabel(
                                      vehicle.status,
                                      vehicle.left_out_fitted_items.length,
                                  )
                                : undefined
                        "
                    />
                    <Badge v-if="isArchived" variant="outline">Archivé</Badge>
                </template>
                <template #meta>
                    <p
                        class="text-primary font-mono text-sm font-semibold tracking-wider"
                    >
                        {{ vehicle.plate }} · {{ chassis.asset_tag }}
                    </p>
                    <p class="text-muted-foreground text-sm">
                        {{
                            isArchived
                                ? 'Archivé'
                                : vehicleStatusLabel(
                                      vehicle.status,
                                      vehicle.left_out_fitted_items.length,
                                  )
                        }}
                        <template v-if="vehicle.current_reservation">
                            · {{ vehicle.current_reservation.title }}
                        </template>
                    </p>
                </template>
                <template #actions>
                    <Button
                        v-if="permissions.createReservation"
                        as-child
                        variant="outline"
                        class="min-h-11"
                    >
                        <Link
                            :href="
                                reservationCreate({
                                    query: { vehicle: vehicle.id },
                                })
                            "
                        >
                            <CalendarPlus data-icon="inline-start" />Réserver ce
                            véhicule
                        </Link>
                    </Button>
                    <Button v-if="permissions.update" as-child class="min-h-11">
                        <Link :href="VehicleController.edit(vehicle.id)">
                            <Pencil data-icon="inline-start" />Modifier
                        </Link>
                    </Button>
                    <Button
                        v-if="permissions.restore"
                        type="button"
                        class="min-h-11"
                        :disabled="restoring"
                        @click="restoreVehicle"
                    >
                        <Spinner v-if="restoring" data-icon="inline-start" />
                        <ArchiveRestore
                            v-else
                            data-icon="inline-start"
                        />Restaurer le véhicule
                    </Button>
                </template>
            </PageHeader>

            <Alert v-if="errors.vehicle" variant="destructive">
                <CircleAlert />
                <AlertTitle>Action impossible</AlertTitle>
                <AlertDescription>{{ errors.vehicle }}</AlertDescription>
            </Alert>

            <Alert
                v-if="!isArchived && vehicle.left_out_fitted_items.length"
                class="border-kizai-mustard/50 bg-kizai-pale-mustard/15"
            >
                <AlertTriangle class="text-kizai-mustard" />
                <AlertTitle>Le véhicule part sans :</AlertTitle>
                <AlertDescription>
                    <ul class="grid gap-1">
                        <li
                            v-for="item in vehicle.left_out_fitted_items"
                            :key="item.equipment_item_id"
                        >
                            {{ leftOutFittedItemLabel(item) }}
                        </li>
                    </ul>
                    <p>
                        Ces équipements restent au dépôt : le véhicule reste
                        réservable et part sans eux.
                    </p>
                </AlertDescription>
            </Alert>

            <!-- Fiche -->
            <section
                class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,18rem)_minmax(0,1fr)_auto]"
                aria-labelledby="vehicle-profile-title"
            >
                <h2 id="vehicle-profile-title" class="sr-only">
                    Fiche du véhicule
                </h2>
                <CatalogImage
                    :src="chassis.image_url"
                    :alt="chassis.name"
                    class="w-full max-w-72 place-self-center rounded-xl border shadow-sm"
                />
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
                        <div v-for="fact in facts" :key="fact.label">
                            <dt
                                class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                            >
                                {{ fact.label }}
                            </dt>
                            <dd class="mt-1 font-medium wrap-anywhere">
                                {{ fact.value }}
                            </dd>
                        </div>
                    </dl>
                    <p
                        v-if="vehicle.notes"
                        class="text-muted-foreground mt-4 border-t pt-4 text-sm wrap-anywhere whitespace-pre-line"
                    >
                        {{ vehicle.notes }}
                    </p>
                    <p class="mt-4 flex flex-wrap gap-1.5">
                        <StatusBadge :status="chassis.lifecycle_status" />
                        <StatusBadge :status="chassis.custody_status" />
                        <StatusBadge :status="chassis.condition" />
                    </p>
                </div>
                <div
                    class="admin-panel bg-card grid content-start justify-items-center gap-2 rounded-xl border p-5 shadow-sm"
                >
                    <img
                        :src="qrCode"
                        :alt="`Code QR de ${vehicle.kit?.asset_tag ?? chassis.asset_tag}`"
                        class="size-28 rounded-md bg-white"
                    />
                    <p class="text-muted-foreground font-mono text-xs">
                        {{ vehicle.kit?.asset_tag ?? chassis.asset_tag }}
                    </p>
                </div>
            </section>

            <!-- Dotation fixe -->
            <section
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                aria-labelledby="vehicle-loadout-title"
            >
                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                >
                    <div>
                        <div class="flex items-center gap-2">
                            <Truck
                                class="text-primary size-5"
                                aria-hidden="true"
                            />
                            <h2
                                id="vehicle-loadout-title"
                                class="font-semibold"
                            >
                                Dotation fixe
                            </h2>
                        </div>
                        <p class="text-muted-foreground mt-1 text-sm">
                            <template v-if="isArchived">
                                Un véhicule archivé libère sa dotation : la
                                restauration lui rend les éléments encore
                                libres.
                            </template>
                            <template v-else>
                                {{ fittedItems.length }} élément(s) installé(s),
                                {{ fittedInVan }} rangé(s) dans le véhicule.
                                Réserver le véhicule réserve toute sa dotation.
                            </template>
                        </p>
                    </div>
                    <Form
                        v-if="permissions.auditLoadout && vehicle.location"
                        v-bind="startAudit.form()"
                        #default="{ processing, errors: auditErrors }"
                        class="grid gap-1"
                    >
                        <input type="hidden" name="name" :value="auditName" />
                        <input
                            type="hidden"
                            name="location_id"
                            :value="vehicle.location.id"
                        />
                        <Button
                            type="submit"
                            variant="outline"
                            class="min-h-11"
                            :disabled="processing"
                        >
                            <Spinner
                                v-if="processing"
                                data-icon="inline-start"
                            />
                            <ClipboardCheck
                                v-else
                                data-icon="inline-start"
                            />Contrôler le chargement
                        </Button>
                        <InputError
                            :message="
                                auditErrors.location_id ?? auditErrors.name
                            "
                        />
                    </Form>
                </div>
                <ul v-if="fittedItems.length" class="mt-4 divide-y">
                    <li
                        v-for="item in fittedItems"
                        :key="item.id"
                        class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <Link
                            :href="equipmentShow(item.id)"
                            class="group flex min-h-11 min-w-0 items-center gap-3"
                        >
                            <CatalogImage
                                :src="item.thumbnail_url"
                                :alt="item.name"
                                class="size-12 shrink-0 rounded-lg border"
                            />
                            <span class="min-w-0">
                                <span
                                    class="text-primary block font-mono text-xs font-semibold"
                                    >{{ item.asset_tag }}</span
                                >
                                <span
                                    class="group-hover:text-primary block font-medium wrap-anywhere"
                                    >{{ item.name }}</span
                                >
                                <span
                                    class="text-muted-foreground block text-xs"
                                >
                                    {{
                                        item.in_van
                                            ? 'Dans le véhicule'
                                            : (item.current_location?.name ??
                                              'Emplacement non attribué')
                                    }}
                                </span>
                            </span>
                        </Link>
                        <div class="flex flex-wrap gap-1.5">
                            <Badge
                                v-if="!item.in_van && !isArchived"
                                variant="outline"
                                >Hors du véhicule</Badge
                            >
                            <StatusBadge :status="item.custody_status" />
                            <StatusBadge :status="item.condition" />
                        </div>
                    </li>
                </ul>
                <EmptyState
                    v-else
                    class="mt-4"
                    title="Aucun équipement installé."
                    description="Modifiez le véhicule pour choisir l’équipement qui y reste à demeure."
                    :icon="Truck"
                />
            </section>

            <!-- Chargement actuel -->
            <section
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                aria-labelledby="vehicle-load-title"
            >
                <div class="flex items-center gap-2">
                    <PackageOpen
                        class="text-primary size-5"
                        aria-hidden="true"
                    />
                    <h2 id="vehicle-load-title" class="font-semibold">
                        Chargement actuel
                    </h2>
                </div>
                <p class="text-muted-foreground mt-1 text-sm">
                    Matériel sorti sur des réservations qui voyagent dans ce
                    véhicule, en plus de sa dotation fixe.
                </p>
                <ul v-if="currentLoad.length" class="mt-4 divide-y">
                    <li
                        v-for="item in currentLoad"
                        :key="`${item.reservation.id}-${item.id}`"
                        class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <Link
                            :href="equipmentShow(item.id)"
                            class="group flex min-h-11 min-w-0 items-center gap-3"
                        >
                            <CatalogImage
                                :src="item.thumbnail_url"
                                :alt="item.name"
                                class="size-10 shrink-0 rounded-lg border"
                            />
                            <span class="min-w-0">
                                <span
                                    class="text-primary block font-mono text-xs font-semibold"
                                    >{{ item.asset_tag }}</span
                                >
                                <span
                                    class="group-hover:text-primary block font-medium wrap-anywhere"
                                    >{{ item.name }}</span
                                >
                            </span>
                        </Link>
                        <Link
                            v-if="item.reservation.can_view_details"
                            :href="reservationShow(item.reservation.id)"
                            class="text-muted-foreground hover:text-primary inline-flex min-h-11 items-center text-sm"
                        >
                            {{ item.reservation.title }}
                        </Link>
                        <span v-else class="text-muted-foreground text-sm">
                            {{ item.reservation.title }}
                        </span>
                    </li>
                </ul>
                <EmptyState
                    v-else
                    class="mt-4"
                    title="Aucun matériel supplémentaire à bord."
                    :icon="PackageOpen"
                />
            </section>

            <!-- Planning -->
            <section
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                aria-labelledby="vehicle-planning-title"
            >
                <div class="flex items-center gap-2">
                    <CalendarDays
                        class="text-primary size-5"
                        aria-hidden="true"
                    />
                    <h2 id="vehicle-planning-title" class="font-semibold">
                        Planning
                    </h2>
                </div>
                <p class="text-muted-foreground mt-1 text-sm">
                    Réservations en cours et à venir. Les heures sont affichées
                    dans le fuseau {{ timezone }}.
                </p>
                <ul v-if="planning.length" class="mt-4 divide-y">
                    <li
                        v-for="reservation in planning"
                        :key="reservation.id"
                        class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <Link
                                v-if="reservation.can_view_details"
                                :href="reservationShow(reservation.id)"
                                class="hover:text-primary inline-flex min-h-11 items-center font-medium wrap-anywhere sm:min-h-0"
                            >
                                {{ reservation.title }}
                            </Link>
                            <p v-else class="font-medium">
                                {{ reservation.title }}
                            </p>
                            <p class="text-muted-foreground text-sm">
                                {{ period(reservation) }}
                                <template v-if="reservation.responsible_user">
                                    · {{ reservation.responsible_user.name }}
                                </template>
                                <template v-if="reservation.production">
                                    ·
                                    <Link
                                        :href="
                                            productionShow(
                                                reservation.production.id,
                                            )
                                        "
                                        class="hover:text-primary underline-offset-4 hover:underline"
                                        >{{ reservation.production.name }}</Link
                                    >
                                </template>
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <Badge variant="secondary">
                                {{
                                    reservation.books_vehicle
                                        ? 'Réserve le véhicule'
                                        : 'Chargé à bord'
                                }}
                            </Badge>
                            <StatusBadge :status="reservation.status" />
                        </div>
                    </li>
                </ul>
                <EmptyState
                    v-else
                    class="mt-4"
                    title="Aucune réservation en cours ou à venir."
                    :icon="CalendarDays"
                />
            </section>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <!-- Entretien -->
                <section
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                    aria-labelledby="vehicle-maintenance-title"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <Wrench
                                class="text-primary size-5"
                                aria-hidden="true"
                            />
                            <h2
                                id="vehicle-maintenance-title"
                                class="font-semibold"
                            >
                                Entretien
                            </h2>
                        </div>
                        <Link
                            v-if="links.maintenance"
                            :href="links.maintenance"
                            class="text-primary inline-flex min-h-11 items-center text-sm underline-offset-4 hover:underline"
                        >
                            Planning d’entretien
                        </Link>
                    </div>
                    <ul
                        v-if="maintenance.plans.length"
                        class="mt-4 divide-y"
                        aria-label="Plans d’entretien"
                    >
                        <li
                            v-for="plan in maintenance.plans"
                            :key="plan.id"
                            class="flex items-center justify-between gap-3 py-3"
                        >
                            <div class="min-w-0">
                                <p class="font-medium">{{ plan.name }}</p>
                                <p class="text-muted-foreground text-sm">
                                    Prochaine échéance :
                                    {{ maintenanceDueLabel(plan) }}
                                    <template v-if="plan.last_done_on">
                                        · dernier le
                                        {{
                                            formatCalendarDate(
                                                plan.last_done_on,
                                            )
                                        }}
                                    </template>
                                </p>
                            </div>
                            <Badge v-if="plan.is_overdue" variant="destructive"
                                >En retard</Badge
                            >
                        </li>
                    </ul>
                    <p v-else class="text-muted-foreground mt-4 text-sm">
                        Aucun plan d’entretien ne couvre ce véhicule.
                    </p>
                    <template v-if="maintenance.issues.length">
                        <h3 class="mt-5 text-sm font-semibold">
                            Incidents ouverts
                        </h3>
                        <ul class="mt-2 divide-y">
                            <li
                                v-for="issue in maintenance.issues"
                                :key="issue.id"
                                class="py-3 text-sm"
                            >
                                <p
                                    class="flex flex-wrap items-center gap-2 font-medium"
                                >
                                    {{ issue.type_label }}
                                    <StatusBadge :status="issue.status" />
                                </p>
                                <p class="text-muted-foreground">
                                    Ouvert le
                                    {{
                                        dateTime.format(
                                            new Date(issue.opened_at),
                                        )
                                    }}
                                    <template v-if="issue.expected_back_on">
                                        · retour prévu le
                                        {{
                                            formatCalendarDate(
                                                issue.expected_back_on,
                                            )
                                        }}
                                    </template>
                                    <template v-if="issue.vendor">
                                        · {{ issue.vendor }}
                                    </template>
                                </p>
                                <p
                                    v-if="issue.description"
                                    class="mt-1 wrap-anywhere whitespace-pre-line"
                                >
                                    {{ issue.description }}
                                </p>
                            </li>
                        </ul>
                    </template>
                </section>

                <!-- Kilométrage -->
                <section
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                    aria-labelledby="vehicle-odometer-title"
                >
                    <div class="flex items-center gap-2">
                        <Gauge class="text-primary size-5" aria-hidden="true" />
                        <h2 id="vehicle-odometer-title" class="font-semibold">
                            Kilométrage
                        </h2>
                    </div>
                    <p class="mt-3 text-2xl font-semibold">
                        {{ formatKilometres(vehicle.odometer_km) }}
                    </p>
                    <ul
                        v-if="odometerReadings.length"
                        class="mt-4 divide-y"
                        aria-label="Relevés du compteur"
                    >
                        <li
                            v-for="reading in odometerReadings"
                            :key="reading.id"
                            class="flex items-start justify-between gap-3 py-3 text-sm"
                        >
                            <div class="min-w-0">
                                <p class="font-medium">
                                    {{ reading.phase_label }} ·
                                    {{
                                        dateTime.format(
                                            new Date(reading.reported_at),
                                        )
                                    }}
                                </p>
                                <p class="text-muted-foreground">
                                    <Link
                                        v-if="
                                            reading.reservation.can_view_details
                                        "
                                        :href="
                                            reservationShow(
                                                reading.reservation.id,
                                            )
                                        "
                                        class="hover:text-primary underline-offset-4 hover:underline"
                                        >{{ reading.reservation.title }}</Link
                                    >
                                    <template v-else>{{
                                        reading.reservation.title
                                    }}</template>
                                    <template v-if="reading.actor">
                                        · {{ reading.actor }}
                                    </template>
                                </p>
                            </div>
                            <span class="shrink-0 font-mono">{{
                                formatKilometres(reading.odometer_km)
                            }}</span>
                        </li>
                    </ul>
                    <p v-else class="text-muted-foreground mt-4 text-sm">
                        Aucun relevé pour l’instant : le kilométrage peut être
                        saisi à la sortie et au retour du véhicule.
                    </p>
                </section>
            </div>

            <!-- Registre -->
            <section
                v-if="permissions.viewLedger"
                class="admin-panel bg-card flex flex-col gap-3 rounded-xl border p-5 shadow-sm sm:flex-row sm:items-center sm:justify-between md:p-6"
                aria-labelledby="vehicle-ledger-title"
            >
                <div class="flex items-center gap-2">
                    <History class="text-primary size-5" aria-hidden="true" />
                    <div>
                        <h2 id="vehicle-ledger-title" class="font-semibold">
                            Registre
                        </h2>
                        <p class="text-muted-foreground text-sm">
                            L’historique du véhicule est tenu sur son châssis
                            {{ chassis.asset_tag }}.
                        </p>
                    </div>
                </div>
                <Button as-child variant="outline" class="min-h-11">
                    <Link :href="`${equipmentShow.url(chassis.id)}#ledger`">
                        Ouvrir le registre
                    </Link>
                </Button>
            </section>

            <section v-if="permissions.archive" class="border-t pt-4">
                <ConfirmationAction
                    v-model:open="archiveOpen"
                    title="Archiver ce véhicule ?"
                    description="Sa dotation fixe est libérée et il ne peut plus être réservé. Le châssis et son historique restent au catalogue, et vous pourrez le restaurer."
                    confirm-label="Archiver le véhicule"
                    pending-label="Archivage…"
                    cancel-label="Retour"
                    :processing="archiveForm.processing"
                    @confirm="archiveVehicle"
                >
                    <template #trigger>
                        <Button
                            type="button"
                            variant="outline"
                            class="text-kizai-terracotta min-h-11"
                        >
                            <Archive data-icon="inline-start" />Archiver le
                            véhicule
                        </Button>
                    </template>
                </ConfirmationAction>
            </section>
        </main>
    </div>
</template>
