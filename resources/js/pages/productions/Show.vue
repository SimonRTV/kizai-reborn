<script setup lang="ts">
import { Form, Link, setLayoutProps, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Archive,
    ArchiveRestore,
    CalendarPlus,
    Download,
    FileText,
    Pencil,
    Printer,
    Truck,
    UsersRound,
} from '@lucide/vue';
import { computed, ref, watchEffect } from 'vue';
import { index as issuesIndex } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import {
    destroy,
    edit,
    index,
    restore,
    show,
} from '@/actions/App/Http/Controllers/ProductionController';
import {
    production as manifestExport,
    productionPdf as manifestPdfExport,
} from '@/actions/App/Http/Controllers/ProductionManifestController';
import { show as vehicleShow } from '@/actions/App/Http/Controllers/VehicleController';
import {
    create as reservationCreate,
    show as reservationShow,
} from '@/actions/App/Http/Controllers/ReservationController';
import {
    ConfirmationAction,
    EmptyState,
    PageHeader,
} from '@/components/application';
import InputError from '@/components/InputError.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import {
    formatProductionDay,
    formatProductionDays,
    productionPhaseLabels,
} from '@/components/productions/productionLabels';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type {
    EquipmentIssueType,
    EquipmentItemReference,
    ProductionCrewMember,
    ProductionManifestRow,
    ProductionPhase,
    ProductionStatus,
    ReservationStatus,
    UserContact,
    UserReference,
} from '@/types';

type ProductionReservation = {
    id: string;
    title: string;
    status: ReservationStatus;
    starts_at: string;
    ends_at: string;
    destination: string;
    responsible_user: UserReference | null;
    items_count: number;
    can_view: boolean;
};

type ProductionVehicle = {
    id: string;
    plate: string;
    asset_tag: string | null;
    name: string | null;
    reservation_ids: string[];
};

type ProductionIssue = {
    id: number;
    type: EquipmentIssueType;
    opened_at: string;
    expected_back_on: string | null;
    /** Only sent to users who may read the issue queue. */
    description: string | null;
    equipment_item: EquipmentItemReference;
};

const props = defineProps<{
    production: {
        id: string;
        code: string | null;
        name: string;
        client: string | null;
        status: ProductionStatus;
        phase: ProductionPhase;
        starts_on: string;
        ends_on: string;
        location_name: string | null;
        location_address: string | null;
        notes: string | null;
        archived_at: string | null;
        lead_user: UserContact | null;
        created_by: UserReference | null;
        crew: ProductionCrewMember[];
    };
    reservations: ProductionReservation[];
    /** Reservations of the production the user is not concerned by. */
    hiddenReservationsCount: number;
    manifest: ProductionManifestRow[];
    /** Replacement values and repair costs, for station managers only. */
    totals: {
        replacement_value_cents: number;
        without_value: number;
        currency: string;
        issue_cost_cents: number;
    } | null;
    vehicles: ProductionVehicle[];
    openIssues: ProductionIssue[];
    permissions: {
        update: boolean;
        archive: boolean;
        restore: boolean;
        createReservation: boolean;
        viewIssues: boolean;
    };
    timezone: string;
}>();

/** Vans link to their page for members allowed to see the vehicles of the station. */
const canViewVehicles = computed(() =>
    Boolean(usePage().props.auth.can.viewVehicles),
);

watchEffect(() => {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Productions', href: index() },
            { title: props.production.name, href: show(props.production.id) },
        ],
    });
});

const reservationTitles = computed(
    () =>
        new Map(
            props.reservations.map((reservation) => [
                reservation.id,
                reservation.title,
            ]),
        ),
);
const printedOn = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'long',
    timeZone: props.timezone,
}).format(new Date());

const issueTypeLabels: Record<EquipmentIssueType, string> = {
    damage: 'Dommage',
    missing: 'Manquant',
    maintenance: 'Maintenance',
    preventive: 'Entretien préventif',
};

const archiveOpen = ref(false);
const archiveForm = useForm({});

function archiveProduction(): void {
    archiveForm.submit(destroy(props.production.id), {
        preserveScroll: true,
        onFinish: () => {
            archiveOpen.value = false;
        },
    });
}

function formatDateTime(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}

function money(cents: number): string {
    return new Intl.NumberFormat('fr-CH', {
        style: 'currency',
        currency: props.totals?.currency ?? 'CHF',
    }).format(cents / 100);
}

/** Out-of-service states win over custody: a missing item is « Manquant », not « Disponible ». */
function currentStatus(row: ProductionManifestRow): string {
    return row.lifecycle_status === 'active'
        ? row.custody_status
        : row.lifecycle_status;
}

function modelLabel(row: ProductionManifestRow): string {
    return [row.manufacturer, row.model].filter(Boolean).join(' ') || '—';
}

function printManifest(): void {
    window.print();
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page production-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                :title="production.name"
                :description="production.client ?? undefined"
            >
                <template #badge>
                    <StatusBadge :value="production.status" />
                    <span
                        class="bg-muted text-muted-foreground rounded-full px-2.5 py-1 text-xs font-semibold"
                        >{{ productionPhaseLabels[production.phase] }}</span
                    >
                </template>
                <template v-if="production.code" #meta>
                    <p class="text-primary font-mono text-sm font-semibold">
                        {{ production.code }}
                    </p>
                </template>
                <template #actions>
                    <Button
                        v-if="permissions.createReservation"
                        as-child
                        class="h-auto min-h-11 max-w-full whitespace-normal"
                    >
                        <Link
                            :href="
                                reservationCreate({
                                    query: { production: production.id },
                                })
                            "
                        >
                            <CalendarPlus data-icon="inline-start" />Nouvelle
                            réservation pour cette production
                        </Link>
                    </Button>
                    <Button
                        v-if="permissions.update"
                        as-child
                        variant="outline"
                        class="min-h-11"
                    >
                        <Link :href="edit(production.id)">
                            <Pencil data-icon="inline-start" />Modifier
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <section
                v-if="production.archived_at"
                class="border-kizai-mustard/30 bg-kizai-mustard/5 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4"
            >
                <p class="text-sm">
                    <strong>Production archivée.</strong> Elle reste consultable
                    mais ne peut plus être modifiée ni réservée.
                </p>
                <Form
                    v-if="permissions.restore"
                    v-bind="restore.form(production.id)"
                    #default="{ processing }"
                >
                    <Button
                        type="submit"
                        variant="outline"
                        class="min-h-11"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        <ArchiveRestore v-else data-icon="inline-start" />
                        Restaurer la production
                    </Button>
                </Form>
            </section>

            <section
                class="bg-card grid grid-cols-1 gap-5 rounded-xl border p-5 shadow-sm sm:grid-cols-2 lg:grid-cols-4"
                aria-label="Informations de la production"
            >
                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Dates
                    </p>
                    <p class="mt-2 text-sm font-medium tabular-nums">
                        {{
                            formatProductionDays(
                                production.starts_on,
                                production.ends_on,
                            )
                        }}
                    </p>
                </div>
                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Lieu
                    </p>
                    <p class="mt-2 text-sm font-medium">
                        {{ production.location_name ?? 'Non précisé' }}
                    </p>
                    <p
                        v-if="production.location_address"
                        class="text-muted-foreground text-sm"
                    >
                        {{ production.location_address }}
                    </p>
                </div>
                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Chef de production
                    </p>
                    <template v-if="production.lead_user">
                        <p class="mt-2 text-sm font-medium">
                            {{ production.lead_user.name }}
                        </p>
                        <a
                            :href="`mailto:${production.lead_user.email}`"
                            class="text-primary text-sm break-all hover:underline"
                            >{{ production.lead_user.email }}</a
                        >
                    </template>
                    <p v-else class="text-muted-foreground mt-2 text-sm">
                        Non attribué
                    </p>
                </div>
                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Client / programme
                    </p>
                    <p class="mt-2 text-sm font-medium">
                        {{ production.client ?? 'Non précisé' }}
                    </p>
                    <p
                        v-if="production.created_by"
                        class="text-muted-foreground text-xs"
                    >
                        Créée par {{ production.created_by.name }}
                    </p>
                </div>
                <div
                    v-if="production.notes"
                    class="border-t pt-4 sm:col-span-2 lg:col-span-4"
                >
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Notes
                    </p>
                    <p class="mt-2 text-sm whitespace-pre-line">
                        {{ production.notes }}
                    </p>
                </div>
            </section>

            <section
                class="bg-card overflow-hidden rounded-xl border shadow-sm"
                aria-labelledby="crew-title"
            >
                <div class="flex items-center gap-3 border-b p-5">
                    <UsersRound
                        class="text-primary size-5"
                        aria-hidden="true"
                    />
                    <h2 id="crew-title" class="font-semibold">
                        Équipe ({{ production.crew.length }})
                    </h2>
                </div>
                <ul
                    v-if="production.crew.length"
                    class="grid grid-cols-1 gap-px sm:grid-cols-2 lg:grid-cols-3"
                >
                    <li
                        v-for="member in production.crew"
                        :key="member.id"
                        class="p-4"
                    >
                        <p class="font-medium">{{ member.name }}</p>
                        <p class="text-muted-foreground text-sm">
                            {{ member.role_label ?? 'Rôle non précisé' }}
                        </p>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground p-5 text-sm">
                    Aucun membre n’a encore été ajouté à l’équipe.
                </p>
            </section>

            <section
                v-if="vehicles.length"
                class="bg-card overflow-hidden rounded-xl border shadow-sm"
                aria-labelledby="vehicles-title"
            >
                <div class="flex items-center gap-3 border-b p-5">
                    <Truck class="text-primary size-5" aria-hidden="true" />
                    <h2 id="vehicles-title" class="font-semibold">
                        Véhicules réservés
                    </h2>
                </div>
                <ul class="divide-y">
                    <li
                        v-for="vehicle in vehicles"
                        :key="vehicle.id"
                        class="flex flex-wrap items-center justify-between gap-2 p-4"
                    >
                        <div class="min-w-0">
                            <component
                                :is="canViewVehicles ? Link : 'p'"
                                v-bind="
                                    canViewVehicles
                                        ? { href: vehicleShow(vehicle.id) }
                                        : {}
                                "
                                class="inline-flex min-h-11 items-center gap-1 font-medium"
                                :class="{
                                    'text-primary underline-offset-4 hover:underline':
                                        canViewVehicles,
                                }"
                            >
                                <span
                                    v-if="vehicle.asset_tag"
                                    class="text-primary font-mono text-xs font-semibold"
                                    >{{ vehicle.asset_tag }}
                                </span>
                                {{ vehicle.name ?? 'Véhicule' }}
                            </component>
                            <p class="text-muted-foreground text-sm">
                                Plaque {{ vehicle.plate }}
                            </p>
                        </div>
                        <p class="text-muted-foreground text-xs">
                            {{
                                vehicle.reservation_ids
                                    .map((id) => reservationTitles.get(id))
                                    .filter(Boolean)
                                    .join(', ')
                            }}
                        </p>
                    </li>
                </ul>
            </section>

            <section
                class="bg-card overflow-hidden rounded-xl border shadow-sm"
                aria-labelledby="reservations-title"
            >
                <div class="border-b p-5">
                    <h2 id="reservations-title" class="font-semibold">
                        Réservations ({{ reservations.length }})
                    </h2>
                    <p class="text-muted-foreground mt-1 text-xs">
                        Les réservations annulées ou refusées ne sont pas
                        listées.
                    </p>
                </div>
                <ul v-if="reservations.length" class="divide-y">
                    <li
                        v-for="reservation in reservations"
                        :key="reservation.id"
                    >
                        <component
                            :is="reservation.can_view ? Link : 'div'"
                            :href="
                                reservation.can_view
                                    ? reservationShow(reservation.id).url
                                    : undefined
                            "
                            class="flex min-h-14 flex-wrap items-center justify-between gap-x-4 gap-y-2 p-4"
                            :class="{
                                'hover:bg-muted/50 transition':
                                    reservation.can_view,
                            }"
                        >
                            <div class="min-w-0">
                                <p class="truncate font-medium">
                                    {{ reservation.title }}
                                </p>
                                <p class="text-muted-foreground mt-1 text-sm">
                                    {{
                                        reservation.responsible_user?.name ??
                                        'Non attribué'
                                    }}
                                    · {{ reservation.items_count }} élément(s) ·
                                    {{ reservation.destination }}
                                </p>
                            </div>
                            <div
                                class="flex flex-wrap items-center gap-3 text-sm"
                            >
                                <span
                                    class="text-muted-foreground tabular-nums"
                                >
                                    {{ formatDateTime(reservation.starts_at) }}
                                    →
                                    {{ formatDateTime(reservation.ends_at) }}
                                </span>
                                <StatusBadge :value="reservation.status" />
                            </div>
                        </component>
                    </li>
                </ul>
                <EmptyState
                    v-else
                    title="Aucune réservation pour cette production"
                    description="Réservez le matériel du tournage : il apparaîtra ici et dans le manifeste."
                />
                <p
                    v-if="hiddenReservationsCount"
                    class="text-muted-foreground border-t p-4 text-xs"
                >
                    {{ hiddenReservationsCount }} autre(s) réservation(s) de
                    cette production concernent d’autres personnes : seuls
                    l’équipe et les responsables de la station les voient.
                </p>
            </section>

            <section
                class="production-manifest-print bg-card overflow-hidden rounded-xl border shadow-sm"
                aria-labelledby="manifest-title"
            >
                <div
                    class="flex flex-wrap items-start justify-between gap-3 border-b p-5"
                >
                    <div class="min-w-0">
                        <h2 id="manifest-title" class="font-semibold">
                            Manifeste du matériel ({{ manifest.length }})
                        </h2>
                        <p
                            class="production-print-hidden text-muted-foreground mt-1 text-xs"
                        >
                            Chaque matériel réservé pour la production, avec son
                            numéro de série — utile pour l’assurance ou un
                            carnet ATA. Les brouillons n’y figurent pas et le
                            matériel non remis n’entre pas dans la valeur
                            totale.
                        </p>
                        <p class="production-print-only mt-1 text-sm">
                            {{ production.code ? `${production.code} · ` : ''
                            }}{{ production.name }} ·
                            {{
                                formatProductionDays(
                                    production.starts_on,
                                    production.ends_on,
                                )
                            }}{{
                                production.location_name
                                    ? ` · ${production.location_name}`
                                    : ''
                            }}
                            · imprimé le {{ printedOn }}
                        </p>
                    </div>
                    <div
                        v-if="manifest.length"
                        class="production-print-hidden flex flex-wrap gap-2"
                    >
                        <Button as-child variant="outline" class="min-h-11">
                            <a :href="manifestPdfExport.url(production.id)">
                                <FileText data-icon="inline-start" />Exporter le
                                manifeste (PDF)
                            </a>
                        </Button>
                        <Button as-child variant="outline" class="min-h-11">
                            <a :href="manifestExport.url(production.id)">
                                <Download data-icon="inline-start" />Exporter le
                                manifeste (CSV)
                            </a>
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            @click="printManifest"
                        >
                            <Printer data-icon="inline-start" />Imprimer
                        </Button>
                    </div>
                </div>
                <ul
                    v-if="manifest.length"
                    class="production-manifest-cards divide-y sm:hidden"
                >
                    <li
                        v-for="row in manifest"
                        :key="row.id"
                        class="grid gap-2 p-4"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link
                                    :href="equipmentShow(row.id)"
                                    class="text-primary inline-flex min-h-11 items-center font-mono text-xs font-semibold hover:underline"
                                    >{{ row.asset_tag }}</Link
                                >
                                <p class="font-medium break-words">
                                    {{ row.name }}
                                </p>
                            </div>
                            <div class="flex shrink-0 flex-col items-end gap-1">
                                <StatusBadge :value="currentStatus(row)" />
                                <span
                                    v-if="row.line_status === 'not_issued'"
                                    class="text-kizai-terracotta text-xs"
                                    >Non remis</span
                                >
                            </div>
                        </div>
                        <dl
                            class="text-muted-foreground grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-xs"
                        >
                            <dt>Modèle</dt>
                            <dd class="text-foreground">
                                {{ modelLabel(row) }}
                            </dd>
                            <dt>N° de série</dt>
                            <dd class="text-foreground font-mono break-all">
                                {{ row.serial_number ?? '—' }}
                            </dd>
                            <template v-if="row.kits.length">
                                <dt>Kit</dt>
                                <dd class="text-foreground">
                                    {{ row.kits.join(', ') }}
                                </dd>
                            </template>
                            <template v-if="totals">
                                <dt>Valeur</dt>
                                <dd class="text-foreground tabular-nums">
                                    {{
                                        typeof row.replacement_value_cents ===
                                        'number'
                                            ? money(row.replacement_value_cents)
                                            : '—'
                                    }}
                                </dd>
                            </template>
                        </dl>
                    </li>
                    <li v-if="totals" class="p-4 text-sm font-semibold">
                        Valeur de remplacement totale :
                        <span class="tabular-nums">{{
                            money(totals.replacement_value_cents)
                        }}</span>
                        <span
                            v-if="totals.without_value"
                            class="text-muted-foreground block text-xs font-normal"
                        >
                            {{ totals.without_value }} élément(s) sans valeur
                            renseignée
                        </span>
                    </li>
                </ul>
                <div
                    v-if="manifest.length"
                    class="production-manifest-table hidden overflow-x-auto sm:block"
                >
                    <table class="w-full min-w-[44rem] text-left text-sm">
                        <thead
                            class="text-muted-foreground border-b text-xs tracking-wide uppercase"
                        >
                            <tr>
                                <th scope="col" class="px-4 py-3 font-semibold">
                                    Identifiant
                                </th>
                                <th scope="col" class="px-4 py-3 font-semibold">
                                    Nom
                                </th>
                                <th scope="col" class="px-4 py-3 font-semibold">
                                    Modèle
                                </th>
                                <th scope="col" class="px-4 py-3 font-semibold">
                                    N° de série
                                </th>
                                <th scope="col" class="px-4 py-3 font-semibold">
                                    Kit
                                </th>
                                <th scope="col" class="px-4 py-3 font-semibold">
                                    Statut actuel
                                </th>
                                <th
                                    v-if="totals"
                                    scope="col"
                                    class="px-4 py-3 text-right font-semibold"
                                >
                                    Valeur de remplacement
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="row in manifest" :key="row.id">
                                <td class="px-4 py-3">
                                    <Link
                                        :href="equipmentShow(row.id)"
                                        class="text-primary font-mono text-xs font-semibold hover:underline"
                                        >{{ row.asset_tag }}</Link
                                    >
                                </td>
                                <td class="px-4 py-3 font-medium">
                                    {{ row.name }}
                                    <span
                                        v-if="row.category"
                                        class="text-muted-foreground block text-xs font-normal"
                                        >{{ row.category }}</span
                                    >
                                </td>
                                <td class="px-4 py-3">{{ modelLabel(row) }}</td>
                                <td class="px-4 py-3 font-mono text-xs">
                                    {{ row.serial_number ?? '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    {{ row.kits.join(', ') || '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    <StatusBadge :value="currentStatus(row)" />
                                    <span
                                        v-if="row.line_status === 'not_issued'"
                                        class="text-kizai-terracotta mt-1 block text-xs"
                                        >Non remis</span
                                    >
                                </td>
                                <td
                                    v-if="totals"
                                    class="px-4 py-3 text-right tabular-nums"
                                >
                                    {{
                                        typeof row.replacement_value_cents ===
                                        'number'
                                            ? money(row.replacement_value_cents)
                                            : '—'
                                    }}
                                </td>
                            </tr>
                        </tbody>
                        <tfoot v-if="totals" class="border-t font-semibold">
                            <tr>
                                <th scope="row" colspan="6" class="px-4 py-3">
                                    Valeur de remplacement totale
                                    <span
                                        v-if="totals.without_value"
                                        class="text-muted-foreground block text-xs font-normal"
                                    >
                                        {{ totals.without_value }} élément(s)
                                        sans valeur renseignée
                                    </span>
                                </th>
                                <td class="px-4 py-3 text-right tabular-nums">
                                    {{ money(totals.replacement_value_cents) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p v-else class="text-muted-foreground p-5 text-sm">
                    Aucun matériel réservé pour l’instant.
                </p>
                <p
                    v-if="totals && totals.issue_cost_cents > 0"
                    class="production-print-hidden text-muted-foreground border-t p-4 text-sm"
                >
                    Coût des réparations liées à cette production :
                    <strong class="text-foreground">{{
                        money(totals.issue_cost_cents)
                    }}</strong>
                </p>
            </section>

            <section
                v-if="openIssues.length"
                class="border-kizai-terracotta/30 bg-kizai-terracotta/5 overflow-hidden rounded-xl border"
                aria-labelledby="issues-title"
            >
                <div
                    class="flex flex-wrap items-center justify-between gap-3 p-5"
                >
                    <div class="flex items-center gap-3">
                        <AlertTriangle
                            class="text-kizai-terracotta size-5"
                            aria-hidden="true"
                        />
                        <h2 id="issues-title" class="font-semibold">
                            Incidents ouverts sur ce matériel ({{
                                openIssues.length
                            }})
                        </h2>
                    </div>
                    <Button
                        v-if="permissions.viewIssues"
                        as-child
                        variant="outline"
                        class="min-h-11"
                    >
                        <Link :href="issuesIndex()">Voir les incidents</Link>
                    </Button>
                </div>
                <ul class="bg-card divide-y border-t">
                    <li v-for="issue in openIssues" :key="issue.id" class="p-4">
                        <p class="font-medium">
                            <span
                                class="text-primary font-mono text-xs font-semibold"
                                >{{ issue.equipment_item.asset_tag }}</span
                            >
                            · {{ issue.equipment_item.name }} ·
                            {{ issueTypeLabels[issue.type] }}
                        </p>
                        <p class="text-muted-foreground mt-1 text-sm">
                            Ouvert le {{ formatDateTime(issue.opened_at) }}
                            <template v-if="issue.expected_back_on">
                                · retour prévu le
                                {{
                                    formatProductionDay(issue.expected_back_on)
                                }}
                            </template>
                        </p>
                        <p
                            v-if="issue.description"
                            class="mt-2 text-sm whitespace-pre-line"
                        >
                            {{ issue.description }}
                        </p>
                    </li>
                </ul>
            </section>

            <section v-if="permissions.archive" class="border-t pt-4">
                <ConfirmationAction
                    v-model:open="archiveOpen"
                    title="Archiver cette production ?"
                    description="Elle restera consultable avec ses réservations et son manifeste, mais ne pourra plus être modifiée ni choisie pour une réservation. Vous pourrez la restaurer."
                    confirm-label="Archiver la production"
                    pending-label="Archivage…"
                    cancel-label="Retour"
                    :processing="archiveForm.processing"
                    @confirm="archiveProduction"
                >
                    <template #trigger>
                        <Button
                            type="button"
                            variant="outline"
                            class="text-kizai-terracotta min-h-11"
                        >
                            <Archive data-icon="inline-start" />Archiver la
                            production
                        </Button>
                    </template>
                </ConfirmationAction>
                <InputError
                    class="mt-2"
                    :message="
                        (archiveForm.errors as Record<string, string>)
                            .production
                    "
                />
            </section>
        </main>
    </div>
</template>

<style>
.production-print-only {
    display: none;
}

/*
 * « Imprimer » prints the manifest alone: the application chrome and the other sections of the page are left out.
 * The rules are tied to the manifest section, so they have no effect on any other page.
 */
@media print {
    @page {
        margin: 12mm;
    }

    body:has(.production-manifest-print) [data-slot='sidebar'],
    body:has(.production-manifest-print) .admin-topbar,
    body:has(.production-manifest-print) [data-sonner-toaster],
    .production-page > :not(.production-manifest-print),
    .production-manifest-print .production-print-hidden {
        display: none !important;
    }

    .production-manifest-print .production-print-only,
    .production-manifest-print .production-manifest-table {
        display: block !important;
    }

    .production-manifest-print .production-manifest-cards {
        display: none !important;
    }

    .production-page {
        max-width: none !important;
        padding: 0 !important;
    }

    .production-manifest-print {
        overflow: visible !important;
        border: 0 !important;
        border-radius: 0 !important;
        background: #fff !important;
        box-shadow: none !important;
        color: #000 !important;
    }

    .production-manifest-print > div {
        overflow: visible !important;
    }

    .production-manifest-print table {
        min-width: 0 !important;
        font-size: 9pt;
    }

    .production-manifest-print tr {
        break-inside: avoid;
    }

    .production-manifest-print a {
        color: inherit !important;
        text-decoration: none !important;
    }
}
</style>
