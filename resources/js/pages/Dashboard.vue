<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowRight,
    Boxes,
    Building2,
    CalendarDays,
    CheckCircle2,
    ClipboardCheck,
    Clock3,
    MailOpen,
    MapPin,
    PackageCheck,
    PackageOpen,
    Plus,
    QrCode,
    ScrollText,
    Settings,
    ShieldCheck,
    UserRound,
    UsersRound,
    Wrench,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';
import { index as issuesIndex } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import {
    index as equipmentIndex,
    show as equipmentShow,
} from '@/actions/App/Http/Controllers/EquipmentItemController';
import { index as ledgerIndex } from '@/actions/App/Http/Controllers/LedgerController';
import {
    create as reservationCreate,
    index as reservationsIndex,
    show as reservationShow,
} from '@/actions/App/Http/Controllers/ReservationController';
import { show as packingShow } from '@/actions/App/Http/Controllers/ReservationPackingController';
import {
    create as stationCreate,
    edit as stationEdit,
} from '@/actions/App/Http/Controllers/StationController';
import { PageHeader } from '@/components/application';
import MaintenanceDashboardCard from '@/components/maintenance/MaintenanceDashboardCard.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import DashboardProductions from '@/components/productions/DashboardProductions.vue';
import type { DashboardProduction } from '@/components/productions/DashboardProductions.vue';
import ReservationDecisionDialog from '@/components/reservations/ReservationDecisionDialog.vue';
import VehiclesDashboardCard from '@/components/vehicles/VehiclesDashboardCard.vue';
import type { DashboardVehicle } from '@/components/vehicles/VehiclesDashboardCard.vue';
import { Button } from '@/components/ui/button';
import { dashboard as dashboardRoute } from '@/routes';
import type {
    EquipmentIssue,
    EquipmentItem,
    MembershipRole,
    Reservation,
    ReservationConflictPair,
    ReservationItem,
} from '@/types';

type MetricKey =
    | 'available'
    | 'checked_out'
    | 'departures_today'
    | 'departures_week'
    | 'due_today'
    | 'maintenance'
    | 'missing'
    | 'open_issues'
    | 'overdue'
    | 'pending_approvals'
    | 'pending_handover'
    | 'pending_inspection'
    | 'returns_week'
    | 'upcoming';

type AgendaReservation = Pick<
    Reservation,
    'id' | 'title' | 'status' | 'starts_at' | 'ends_at'
> & {
    responsible_user?: { id: number; name: string } | null;
    items_count: number;
};

type Agenda = {
    departures: AgendaReservation[];
    returns: AgendaReservation[];
};

type MemberWorkspace = {
    attention: Reservation[];
    equipment_in_care: Reservation[];
};

type ManagementWorkspace = {
    pending_approvals: Reservation[];
    reservation_conflicts: ReservationConflictPair[];
    handover_reservations: Reservation[];
    returns_to_inspect: Reservation[];
    overdue_reservations: Reservation[];
    checked_out_reservations: Reservation[];
    agenda: { today: Agenda; week: Agenda };
    open_issues: EquipmentIssue[];
    unavailable_equipment: EquipmentItem[];
};

const props = defineProps<{
    dashboard: {
        mode: 'management' | 'member' | 'no_station';
        role: MembershipRole | null;
        capabilities: {
            can_auto_approve: boolean;
            can_self_service: boolean;
            can_manage: boolean;
        };
        metrics: Partial<Record<MetricKey, number>>;
    };
    memberWorkspace: MemberWorkspace | null;
    managementWorkspace: ManagementWorkspace | null;
    managerSummary: {
        members: number;
        managers: number;
        pending_invitations: number;
        active_locations: number;
        active_equipment: number;
        available_equipment: number;
        availability_percent: number;
        stale_approvals: number;
        aging_issues: number;
        equipment_without_category: number;
        equipment_without_location: number;
        expired_invitations: number;
    } | null;
    /** Productions running today or starting within a week (all for managers, their own for members). */
    productionsAgenda?: DashboardProduction[];
    /** Preventive work to plan and equipment out for maintenance (managers allowed to see issues). */
    maintenanceSummary?: {
        due: number;
        overdue: number;
        in_progress: number;
        late: number;
    } | null;
    /** Vans in service and where they stand (managers allowed to see the vehicles). */
    vehiclesBoard?: { total: number; vehicles: DashboardVehicle[] } | null;
    timezone: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Tableau de bord', href: dashboardRoute() }],
    },
});

const page = usePage();
/** Links to feature pages follow the same policy abilities as the sidebar. */
const can = computed(() => page.props.auth.can);

const roleLabels: Record<MembershipRole, string> = {
    technician: 'Technicien',
    manager: 'Responsable',
    member: 'Membre',
};

const isManagementView = computed(() => props.dashboard.mode === 'management');
const hasStation = computed(() => props.dashboard.mode !== 'no_station');
const selectedReservation = ref<Reservation | null>(null);
const decisionOpen = ref(false);
/** Departures still to hand over and loans still to come back, for today and for the coming days. */
function agendaBlock(
    key: string,
    title: string,
    agenda: Agenda,
    departuresCount: number,
    returnsCount: number,
    format: (value: string) => string,
) {
    return {
        key,
        title,
        format,
        columns: [
            {
                key: 'departures',
                label: 'Départs',
                count: departuresCount,
                reservations: agenda.departures,
                empty: 'Aucun départ prévu.',
                date: 'starts_at' as const,
            },
            {
                key: 'returns',
                label: 'Retours',
                count: returnsCount,
                reservations: agenda.returns,
                empty: 'Aucun retour attendu.',
                date: 'ends_at' as const,
            },
        ],
    };
}

const agendaBlocks = computed(() => {
    const agenda = props.managementWorkspace?.agenda;
    const metrics = props.dashboard.metrics;

    if (!agenda) {
        return [];
    }

    return [
        agendaBlock(
            'today',
            'Aujourd’hui',
            agenda.today,
            metrics.departures_today ?? 0,
            metrics.due_today ?? 0,
            formatTime,
        ),
        agendaBlock(
            'week',
            '7 prochains jours',
            agenda.week,
            metrics.departures_week ?? 0,
            metrics.returns_week ?? 0,
            formatDay,
        ),
    ];
});
const memberKpis = computed(() => [
    {
        key: 'pending_approvals',
        label: 'Demandes en attente',
        value: props.dashboard.metrics.pending_approvals ?? 0,
        alert: false,
    },
    {
        key: 'upcoming',
        label: 'Sorties à venir',
        value: props.dashboard.metrics.upcoming ?? 0,
        alert: false,
    },
    {
        key: 'checked_out',
        label: 'Réservations en cours',
        value: props.dashboard.metrics.checked_out ?? 0,
        alert: false,
    },
    {
        key: 'due_today',
        label: 'Retours aujourd’hui',
        value: props.dashboard.metrics.due_today ?? 0,
        alert: false,
    },
    {
        key: 'overdue',
        label: 'Retours en retard',
        value: props.dashboard.metrics.overdue ?? 0,
        alert: (props.dashboard.metrics.overdue ?? 0) > 0,
    },
    {
        key: 'available',
        label: 'Matériels disponibles',
        value: props.dashboard.metrics.available ?? 0,
        alert: false,
    },
]);
const equipmentInCare = computed(() =>
    (props.memberWorkspace?.equipment_in_care ?? []).flatMap((reservation) =>
        reservation.items.map((item) => ({ reservation, item })),
    ),
);

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}

function formatTime(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}

function formatDay(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: props.timezone,
    }).format(new Date(value));
}

function formatRelative(value: string): string {
    const seconds = (new Date(value).getTime() - Date.now()) / 1000;
    const formatter = new Intl.RelativeTimeFormat('fr', { numeric: 'auto' });
    const units: Array<[Intl.RelativeTimeFormatUnit, number]> = [
        ['year', 31_536_000],
        ['month', 2_592_000],
        ['week', 604_800],
        ['day', 86_400],
        ['hour', 3_600],
        ['minute', 60],
    ];
    const [unit, divisor] =
        units.find(([, threshold]) => Math.abs(seconds) >= threshold) ??
        (['minute', 60] as const);

    return formatter.format(Math.round(seconds / divisor), unit);
}

function openDecision(reservation: Reservation): void {
    selectedReservation.value = reservation;
    decisionOpen.value = true;
}

function reservationHandoverUrl(reservation: Reservation): string {
    return packingShow.url(reservation);
}

/** A loan is only late while equipment is still out: a reported return awaits the inspection instead. */
function isOverdue(reservation: Reservation): boolean {
    return (
        ['checked_out', 'return_pending'].includes(reservation.status) &&
        reservation.items.some((item) => item.status === 'issued') &&
        new Date(reservation.ends_at).getTime() < Date.now()
    );
}

function memberActionLabel(reservation: Reservation): string {
    if (isOverdue(reservation)) {
        return 'Régulariser le retour';
    }

    return {
        draft: 'Terminer la demande',
        requested: 'Suivre la demande',
        approved: 'Préparer le retrait',
        checked_out: 'Gérer le retour',
        return_pending: 'Suivre l’inspection',
        completed: 'Voir le détail',
        rejected: 'Voir le motif',
        cancelled: 'Voir le détail',
    }[reservation.status];
}

function issuedItems(reservation: Reservation): ReservationItem[] {
    return reservation.items.filter((item) =>
        ['issued', 'return_reported'].includes(item.status),
    );
}
</script>

<template>
    <div class="admin-page flex flex-1 flex-col">
        <PageHeader v-if="!hasStation" title="Tableau de bord" />
        <section
            v-if="!hasStation"
            aria-labelledby="onboarding-title"
            class="bg-card mx-auto grid w-full max-w-3xl gap-6 overflow-hidden rounded-xl border shadow-sm"
        >
            <div class="bg-kizai-deep-jade grid gap-3 p-6 text-white md:p-8">
                <span
                    class="flex size-11 items-center justify-center rounded-lg bg-white/10"
                >
                    <Building2 class="size-5" />
                </span>
                <p
                    class="text-xs font-semibold tracking-[0.16em] uppercase opacity-80"
                >
                    Bienvenue
                </p>
                <h2 id="onboarding-title" class="text-3xl font-semibold">
                    Commencez par rejoindre une station
                </h2>
                <p class="text-sm opacity-85">
                    Le matériel, les réservations et les remises sont organisés
                    par station.
                    <template v-if="can.createStation">
                        Créez votre espace de travail pour commencer.
                    </template>
                    <template v-else>
                        Vous y accédez dès qu’un responsable vous a invité.
                    </template>
                </p>
            </div>
            <div class="grid gap-4 px-6 pb-6 md:px-8 md:pb-8">
                <Button v-if="can.createStation" as-child class="w-fit">
                    <Link :href="stationCreate()">
                        <Plus class="size-4" />Créer une station
                    </Link>
                </Button>
                <p
                    v-if="can.createStation"
                    class="text-muted-foreground flex items-start gap-2 text-sm"
                >
                    <MailOpen class="text-primary mt-0.5 size-4 shrink-0" />
                    Vous pouvez aussi rejoindre une station via une invitation.
                </p>
                <p v-else class="flex items-start gap-2 text-sm font-medium">
                    <MailOpen class="text-primary mt-0.5 size-4 shrink-0" />
                    Demandez à un responsable de vous inviter : l’invitation
                    arrive par e-mail et ouvre directement sa station.
                </p>
            </div>
        </section>

        <PageHeader
            v-if="hasStation"
            :eyebrow="
                (dashboard.role ? roleLabels[dashboard.role] : '') +
                ' · ' +
                (isManagementView ? 'Pilotage' : 'Mon activité')
            "
            :title="
                isManagementView
                    ? 'Ce qui demande votre attention'
                    : 'Ce que vous devez voir et faire'
            "
            :description="
                isManagementView
                    ? 'Décidez, contrôlez les retours et gardez une vue immédiate sur le matériel hors station.'
                    : 'Suivez vos demandes, vos prochaines réservations et le matériel actuellement sous votre responsabilité.'
            "
        >
            <template
                v-if="
                    can.createReservations ||
                    (can.checkout &&
                        (isManagementView ||
                            dashboard.capabilities.can_self_service))
                "
                #actions
            >
                <Button
                    v-if="
                        can.checkout &&
                        (isManagementView ||
                            dashboard.capabilities.can_self_service)
                    "
                    as-child
                    variant="outline"
                >
                    <Link :href="checkoutCreate()">
                        <QrCode class="size-4" />Scanner / sortir
                    </Link>
                </Button>
                <Button v-if="can.createReservations" as-child>
                    <Link :href="reservationCreate()">
                        <CalendarDays class="size-4" />Planifier une réservation
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <template v-if="isManagementView && managementWorkspace">
            <section aria-labelledby="attention-title" class="grid gap-4">
                <div
                    class="flex flex-col justify-between gap-2 sm:flex-row sm:items-end"
                >
                    <div>
                        <h2 id="attention-title" class="text-xl font-semibold">
                            À traiter maintenant
                        </h2>
                        <p class="text-muted-foreground text-sm">
                            Les décisions et exceptions sont affichées avant les
                            indicateurs généraux.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2 text-xs">
                        <span
                            class="bg-card rounded-full border px-3 py-1.5 font-medium"
                            >{{ dashboard.metrics.due_today ?? 0 }} retour(s)
                            aujourd’hui</span
                        >
                        <span
                            class="bg-card rounded-full border px-3 py-1.5 font-medium"
                            >{{ dashboard.metrics.checked_out ?? 0 }} élément(s)
                            sorti(s)</span
                        >
                    </div>
                </div>

                <div
                    class="grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-4"
                >
                    <article
                        class="bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div class="flex items-start justify-between gap-3 p-5">
                            <div class="flex gap-3">
                                <span
                                    class="bg-kizai-pale-mustard/40 text-kizai-charcoal flex size-10 shrink-0 items-center justify-center rounded-lg"
                                >
                                    <ClipboardCheck class="size-5" />
                                </span>
                                <div>
                                    <h3 class="font-semibold">
                                        Demandes à décider
                                    </h3>
                                    <p class="text-muted-foreground text-xs">
                                        Approuver, refuser ou examiner un
                                        conflit
                                    </p>
                                </div>
                            </div>
                            <span class="text-2xl font-semibold tabular-nums">{{
                                dashboard.metrics.pending_approvals ?? 0
                            }}</span>
                        </div>
                        <div
                            v-if="managementWorkspace.pending_approvals.length"
                            class="divide-y border-t"
                        >
                            <button
                                v-for="reservation in managementWorkspace.pending_approvals"
                                :key="reservation.id"
                                type="button"
                                class="group hover:bg-muted/50 flex w-full items-center justify-between gap-3 p-4 text-left transition"
                                @click="openDecision(reservation)"
                            >
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <p class="truncate text-sm font-medium">
                                            {{ reservation.title }}
                                        </p>
                                        <span
                                            v-if="
                                                reservation.approval_conflicts
                                                    ?.length
                                            "
                                            class="bg-kizai-terracotta/10 text-kizai-terracotta shrink-0 rounded-full px-2 py-0.5 text-[0.6875rem] font-semibold"
                                        >
                                            {{
                                                reservation.approval_conflicts
                                                    .length
                                            }}
                                            conflit(s)
                                        </span>
                                    </div>
                                    <p
                                        class="text-muted-foreground mt-1 truncate text-xs"
                                    >
                                        {{ reservation.responsible_user?.name }}
                                        ·
                                        {{
                                            formatRelative(
                                                reservation.starts_at,
                                            )
                                        }}
                                    </p>
                                </div>
                                <span
                                    class="text-primary shrink-0 text-xs font-semibold"
                                    >Décider</span
                                >
                            </button>
                        </div>
                        <p
                            v-else
                            class="text-muted-foreground border-t p-6 text-center text-sm"
                        >
                            Aucune demande en attente.
                        </p>
                        <Button
                            v-if="can.viewReservations"
                            as-child
                            variant="ghost"
                            class="w-full justify-between rounded-none border-t"
                        >
                            <Link
                                :href="
                                    reservationsIndex({
                                        query: {
                                            view: 'list',
                                            status: 'requested',
                                        },
                                    })
                                "
                                >Voir la file d’approbation<ArrowRight
                                    class="size-4"
                            /></Link>
                        </Button>
                    </article>

                    <article
                        class="bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div class="flex items-start justify-between gap-3 p-5">
                            <div class="flex gap-3">
                                <span
                                    class="bg-kizai-soft-jade/25 text-kizai-deep-jade flex size-10 shrink-0 items-center justify-center rounded-lg"
                                >
                                    <PackageOpen class="size-5" />
                                </span>
                                <div>
                                    <h3 class="font-semibold">
                                        Remises à effectuer
                                    </h3>
                                    <p class="text-muted-foreground text-xs">
                                        Préparer et remettre le matériel réservé
                                    </p>
                                </div>
                            </div>
                            <span class="text-2xl font-semibold tabular-nums">{{
                                dashboard.metrics.pending_handover ?? 0
                            }}</span>
                        </div>
                        <div
                            v-if="
                                managementWorkspace.handover_reservations.length
                            "
                            class="divide-y border-t"
                        >
                            <Link
                                v-for="reservation in managementWorkspace.handover_reservations"
                                :key="reservation.id"
                                :href="reservationHandoverUrl(reservation)"
                                class="group hover:bg-muted/50 flex items-center justify-between gap-3 p-4 transition"
                            >
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium">
                                        {{ reservation.title }}
                                    </p>
                                    <p
                                        class="text-muted-foreground mt-1 truncate text-xs"
                                    >
                                        {{ reservation.responsible_user?.name }}
                                        ·
                                        {{ reservation.items.length }}
                                        élément(s) ·
                                        {{
                                            formatRelative(
                                                reservation.starts_at,
                                            )
                                        }}
                                    </p>
                                </div>
                                <span
                                    class="text-primary shrink-0 text-xs font-semibold"
                                    >Remettre</span
                                >
                            </Link>
                        </div>
                        <p
                            v-else
                            class="text-muted-foreground border-t p-6 text-center text-sm"
                        >
                            Aucune remise à effectuer.
                        </p>
                        <Button
                            v-if="can.viewReservations"
                            as-child
                            variant="ghost"
                            class="w-full justify-between rounded-none border-t"
                        >
                            <Link
                                :href="
                                    reservationsIndex({
                                        query: {
                                            view: 'list',
                                            attention: 'handover',
                                        },
                                    })
                                "
                                >Voir toutes les remises<ArrowRight
                                    class="size-4"
                            /></Link>
                        </Button>
                    </article>

                    <article
                        class="bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div class="flex items-start justify-between gap-3 p-5">
                            <div class="flex gap-3">
                                <span
                                    class="bg-kizai-soft-jade/25 text-kizai-deep-jade flex size-10 shrink-0 items-center justify-center rounded-lg"
                                >
                                    <PackageCheck class="size-5" />
                                </span>
                                <div>
                                    <h3 class="font-semibold">
                                        Retours à inspecter
                                    </h3>
                                    <p class="text-muted-foreground text-xs">
                                        Contrôler l’état et accepter le retour
                                    </p>
                                </div>
                            </div>
                            <span class="text-2xl font-semibold tabular-nums">{{
                                dashboard.metrics.pending_inspection ?? 0
                            }}</span>
                        </div>
                        <div
                            v-if="managementWorkspace.returns_to_inspect.length"
                            class="divide-y border-t"
                        >
                            <Link
                                v-for="reservation in managementWorkspace.returns_to_inspect"
                                :key="reservation.id"
                                :href="reservationShow(reservation)"
                                class="group hover:bg-muted/50 flex items-center justify-between gap-3 p-4 transition"
                            >
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium">
                                        {{ reservation.title }}
                                    </p>
                                    <p
                                        class="text-muted-foreground mt-1 truncate text-xs"
                                    >
                                        {{ reservation.responsible_user?.name }}
                                        ·
                                        {{ reservation.items.length }}
                                        élément(s)
                                    </p>
                                </div>
                                <span
                                    class="text-primary shrink-0 text-xs font-semibold"
                                    >Inspecter</span
                                >
                            </Link>
                        </div>
                        <p
                            v-else
                            class="text-muted-foreground border-t p-6 text-center text-sm"
                        >
                            Aucun retour à inspecter.
                        </p>
                        <Button
                            v-if="can.viewReservations"
                            as-child
                            variant="ghost"
                            class="w-full justify-between rounded-none border-t"
                        >
                            <Link
                                :href="
                                    reservationsIndex({
                                        query: {
                                            view: 'list',
                                            attention: 'inspection',
                                        },
                                    })
                                "
                                >Voir tous les retours<ArrowRight
                                    class="size-4"
                            /></Link>
                        </Button>
                    </article>

                    <article
                        class="border-kizai-terracotta/30 bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div class="flex items-start justify-between gap-3 p-5">
                            <div class="flex gap-3">
                                <span
                                    class="bg-kizai-terracotta/10 text-kizai-terracotta flex size-10 shrink-0 items-center justify-center rounded-lg"
                                >
                                    <Clock3 class="size-5" />
                                </span>
                                <div>
                                    <h3 class="font-semibold">
                                        Retours en retard
                                    </h3>
                                    <p class="text-muted-foreground text-xs">
                                        Identifier immédiatement le responsable
                                    </p>
                                </div>
                            </div>
                            <span
                                class="text-kizai-terracotta text-2xl font-semibold tabular-nums"
                                >{{ dashboard.metrics.overdue ?? 0 }}</span
                            >
                        </div>
                        <div
                            v-if="
                                managementWorkspace.overdue_reservations.length
                            "
                            class="divide-y border-t"
                        >
                            <Link
                                v-for="reservation in managementWorkspace.overdue_reservations"
                                :key="reservation.id"
                                :href="reservationShow(reservation)"
                                class="group hover:bg-muted/50 flex items-center justify-between gap-3 p-4 transition"
                            >
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium">
                                        {{ reservation.title }}
                                    </p>
                                    <p
                                        class="text-kizai-terracotta mt-1 truncate text-xs"
                                    >
                                        {{ reservation.responsible_user?.name }}
                                        · dû
                                        {{ formatDate(reservation.ends_at) }}
                                    </p>
                                </div>
                                <ArrowRight
                                    class="text-primary size-4 shrink-0"
                                />
                            </Link>
                        </div>
                        <p
                            v-else
                            class="text-muted-foreground border-t p-6 text-center text-sm"
                        >
                            Aucun retour en retard.
                        </p>
                        <Button
                            v-if="can.viewReservations"
                            as-child
                            variant="ghost"
                            class="w-full justify-between rounded-none border-t"
                        >
                            <Link
                                :href="
                                    reservationsIndex({
                                        query: {
                                            view: 'list',
                                            attention: 'overdue',
                                        },
                                    })
                                "
                                >Voir les retards<ArrowRight class="size-4"
                            /></Link>
                        </Button>
                    </article>
                </div>
            </section>

            <DashboardProductions
                v-if="can.viewProductions"
                :productions="productionsAgenda ?? []"
            />

            <section aria-labelledby="agenda-title" class="grid gap-4">
                <div
                    class="flex flex-col justify-between gap-2 sm:flex-row sm:items-end"
                >
                    <div>
                        <h2 id="agenda-title" class="text-xl font-semibold">
                            Départs et retours
                        </h2>
                        <p class="text-muted-foreground text-sm">
                            Le matériel qui doit encore quitter la station ou y
                            revenir.
                        </p>
                    </div>
                    <Button
                        v-if="can.viewReservations"
                        as-child
                        size="sm"
                        variant="outline"
                    >
                        <Link
                            :href="
                                reservationsIndex({
                                    query: { view: 'calendar' },
                                })
                            "
                        >
                            <CalendarDays class="size-4" />Ouvrir le calendrier
                        </Link>
                    </Button>
                </div>
                <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
                    <article
                        v-for="block in agendaBlocks"
                        :key="block.key"
                        class="bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <h3 class="border-b px-5 py-4 font-semibold">
                            {{ block.title }}
                        </h3>
                        <div
                            class="grid grid-cols-1 sm:grid-cols-2 sm:divide-x"
                        >
                            <div
                                v-for="column in block.columns"
                                :key="column.key"
                                class="border-b last:border-b-0 sm:border-b-0"
                            >
                                <p
                                    class="text-muted-foreground flex items-center justify-between gap-3 px-5 pt-4 text-xs font-semibold tracking-wide uppercase"
                                >
                                    {{ column.label }}
                                    <span
                                        class="text-foreground text-lg tabular-nums"
                                        >{{ column.count }}</span
                                    >
                                </p>
                                <ul
                                    v-if="column.reservations.length"
                                    class="mt-2 divide-y"
                                >
                                    <li
                                        v-for="reservation in column.reservations"
                                        :key="reservation.id"
                                    >
                                        <Link
                                            :href="reservationShow(reservation)"
                                            class="hover:bg-muted/50 flex items-center justify-between gap-3 px-5 py-3 transition"
                                        >
                                            <span class="min-w-0">
                                                <span
                                                    class="block truncate text-sm font-medium"
                                                    >{{
                                                        reservation.title
                                                    }}</span
                                                >
                                                <span
                                                    class="text-muted-foreground block truncate text-xs"
                                                >
                                                    {{
                                                        reservation
                                                            .responsible_user
                                                            ?.name
                                                    }}
                                                    ·
                                                    {{
                                                        reservation.items_count
                                                    }}
                                                    élément(s)
                                                </span>
                                            </span>
                                            <span
                                                class="text-muted-foreground shrink-0 text-xs tabular-nums"
                                                >{{
                                                    block.format(
                                                        reservation[
                                                            column.date
                                                        ],
                                                    )
                                                }}</span
                                            >
                                        </Link>
                                    </li>
                                </ul>
                                <p
                                    v-else
                                    class="text-muted-foreground px-5 py-4 text-sm"
                                >
                                    {{ column.empty }}
                                </p>
                                <p
                                    v-if="
                                        column.count >
                                        column.reservations.length
                                    "
                                    class="text-muted-foreground border-t px-5 py-2 text-xs"
                                >
                                    +
                                    {{
                                        column.count -
                                        column.reservations.length
                                    }}
                                    autre(s) dans le calendrier
                                </p>
                            </div>
                        </div>
                    </article>
                </div>
            </section>

            <section
                aria-labelledby="reservation-conflicts-title"
                class="border-kizai-terracotta/30 bg-card overflow-hidden rounded-xl border shadow-sm"
            >
                <div
                    class="bg-kizai-terracotta/5 flex flex-col justify-between gap-3 p-5 sm:flex-row sm:items-center"
                >
                    <div class="flex items-start gap-3">
                        <span
                            class="bg-kizai-terracotta/10 text-kizai-terracotta flex size-10 shrink-0 items-center justify-center rounded-lg"
                        >
                            <AlertTriangle class="size-5" />
                        </span>
                        <div>
                            <h2
                                id="reservation-conflicts-title"
                                class="font-semibold"
                            >
                                Conflits de réservation
                            </h2>
                            <p class="text-muted-foreground mt-1 text-xs">
                                Périodes qui se chevauchent pour le même
                                matériel, tous statuts actifs confondus.
                            </p>
                        </div>
                    </div>
                    <span
                        class="bg-kizai-terracotta/10 text-kizai-terracotta self-start rounded-full px-3 py-1.5 text-xs font-semibold sm:self-auto"
                    >
                        {{ managementWorkspace.reservation_conflicts.length }}
                        conflit(s)
                    </span>
                </div>
                <div
                    v-if="managementWorkspace.reservation_conflicts.length"
                    class="grid grid-cols-1 gap-4 border-t p-4 xl:grid-cols-2 xl:p-5"
                >
                    <article
                        v-for="pair in managementWorkspace.reservation_conflicts"
                        :key="pair.key"
                        class="grid gap-3 rounded-lg border p-4"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                v-for="item in pair.equipment"
                                :key="item.id"
                                class="bg-kizai-terracotta/10 text-kizai-terracotta rounded-full px-2 py-1 font-mono text-[0.6875rem] font-semibold"
                            >
                                {{ item.asset_tag }}
                            </span>
                        </div>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <Link
                                v-for="reservation in [
                                    pair.reservation,
                                    pair.conflicting_reservation,
                                ]"
                                :key="reservation.id"
                                :href="reservationShow(reservation)"
                                class="bg-muted/60 hover:bg-muted grid gap-2 rounded-md p-3 transition"
                            >
                                <div
                                    class="flex flex-wrap items-start justify-between gap-2"
                                >
                                    <p
                                        class="min-w-0 truncate text-sm font-medium"
                                    >
                                        {{ reservation.title }}
                                    </p>
                                    <StatusBadge :value="reservation.status" />
                                </div>
                                <p class="text-muted-foreground text-xs">
                                    {{ reservation.responsible_user.name }}
                                </p>
                                <p
                                    class="text-muted-foreground text-xs tabular-nums"
                                >
                                    {{ formatDate(reservation.starts_at) }} –
                                    {{ formatDate(reservation.ends_at) }}
                                </p>
                            </Link>
                        </div>
                    </article>
                </div>
                <div
                    v-else
                    class="text-muted-foreground flex items-center gap-3 border-t p-5 text-sm"
                >
                    <CheckCircle2 class="text-primary size-5 shrink-0" />
                    Aucun chevauchement actif détecté pour le matériel réservé.
                </div>
            </section>

            <section class="grid grid-cols-1 gap-4 xl:grid-cols-3">
                <article
                    class="bg-card overflow-hidden rounded-xl border shadow-sm xl:col-span-2"
                >
                    <div
                        class="flex flex-col justify-between gap-3 border-b p-5 sm:flex-row sm:items-center"
                    >
                        <div class="flex items-center gap-3">
                            <PackageOpen class="text-primary size-5" />
                            <div>
                                <h2 class="font-semibold">
                                    Matériel actuellement sorti
                                </h2>
                                <p class="text-muted-foreground text-xs">
                                    Qui détient quoi et jusqu’à quand
                                </p>
                            </div>
                        </div>
                        <Button
                            v-if="can.viewEquipment"
                            as-child
                            size="sm"
                            variant="outline"
                        >
                            <Link
                                :href="
                                    equipmentIndex({
                                        query: { custody: 'checked_out' },
                                    })
                                "
                                >Ouvrir l’inventaire</Link
                            >
                        </Button>
                    </div>
                    <div
                        v-if="
                            managementWorkspace.checked_out_reservations.length
                        "
                        class="divide-y"
                    >
                        <Link
                            v-for="reservation in managementWorkspace.checked_out_reservations"
                            :key="reservation.id"
                            :href="reservationShow(reservation)"
                            class="hover:bg-muted/50 grid grid-cols-1 gap-3 p-4 transition sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-center md:p-5"
                        >
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="truncate font-medium">
                                        {{ reservation.title }}
                                    </p>
                                    <StatusBadge :value="reservation.status" />
                                </div>
                                <p
                                    class="text-muted-foreground mt-1 flex items-center gap-1 text-sm"
                                >
                                    <UserRound class="size-3.5" />{{
                                        reservation.responsible_user?.name
                                    }}
                                </p>
                            </div>
                            <p
                                class="text-sm tabular-nums"
                                :class="
                                    isOverdue(reservation)
                                        ? 'text-kizai-terracotta font-medium'
                                        : 'text-muted-foreground'
                                "
                            >
                                Retour {{ formatDate(reservation.ends_at) }}
                            </p>
                            <span
                                class="bg-muted rounded-full px-2.5 py-1 text-xs font-medium"
                                >{{
                                    issuedItems(reservation).length
                                }}
                                élément(s)</span
                            >
                        </Link>
                    </div>
                    <p
                        v-else
                        class="text-muted-foreground p-10 text-center text-sm"
                    >
                        Aucun matériel n’est actuellement sorti.
                    </p>
                </article>

                <div class="grid gap-4">
                    <article
                        class="bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div
                            class="flex items-center justify-between gap-3 p-5"
                        >
                            <div class="flex items-center gap-3">
                                <AlertTriangle
                                    class="text-kizai-terracotta size-5"
                                />
                                <div>
                                    <h2 class="font-semibold">
                                        Incidents ouverts
                                    </h2>
                                    <p class="text-muted-foreground text-xs">
                                        {{ dashboard.metrics.open_issues ?? 0 }}
                                        à résoudre
                                    </p>
                                </div>
                            </div>
                            <Button
                                v-if="can.viewIssues"
                                as-child
                                variant="outline"
                                size="sm"
                            >
                                <Link
                                    :href="
                                        issuesIndex({
                                            query: { status: 'open' },
                                        })
                                    "
                                    >Tout voir</Link
                                >
                            </Button>
                        </div>
                        <div
                            v-if="managementWorkspace.open_issues.length"
                            class="divide-y border-t"
                        >
                            <Link
                                v-for="issue in managementWorkspace.open_issues"
                                :key="issue.id"
                                :href="
                                    issue.equipment_item
                                        ? equipmentShow(issue.equipment_item)
                                        : issuesIndex({
                                              query: { status: 'open' },
                                          })
                                "
                                class="hover:bg-muted/50 flex items-center justify-between gap-3 p-4 transition"
                            >
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium">
                                        {{ issue.equipment_item?.name }}
                                    </p>
                                    <p
                                        class="text-muted-foreground mt-1 truncate text-xs"
                                    >
                                        {{ issue.equipment_item?.asset_tag }} ·
                                        {{ issue.description }}
                                    </p>
                                </div>
                                <StatusBadge :value="issue.type" />
                            </Link>
                        </div>
                        <p
                            v-else
                            class="text-muted-foreground border-t p-6 text-center text-sm"
                        >
                            Aucun incident ouvert.
                        </p>
                    </article>

                    <article
                        class="bg-card overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div
                            class="flex items-center justify-between gap-3 p-5"
                        >
                            <div class="flex items-center gap-3">
                                <Wrench class="text-primary size-5" />
                                <div>
                                    <h2 class="font-semibold">
                                        Maintenance et manquants
                                    </h2>
                                    <p class="text-muted-foreground text-xs">
                                        {{ dashboard.metrics.maintenance ?? 0 }}
                                        en maintenance ·
                                        {{ dashboard.metrics.missing ?? 0 }}
                                        manquant(s)
                                    </p>
                                </div>
                            </div>
                            <Button
                                v-if="can.viewIssues"
                                as-child
                                variant="outline"
                                size="sm"
                            >
                                <Link :href="issuesIndex()">Tout voir</Link>
                            </Button>
                        </div>
                        <div
                            v-if="
                                managementWorkspace.unavailable_equipment.length
                            "
                            class="divide-y border-t"
                        >
                            <Link
                                v-for="item in managementWorkspace.unavailable_equipment"
                                :key="item.id"
                                :href="equipmentShow(item)"
                                class="hover:bg-muted/50 flex items-center justify-between gap-3 p-4 transition"
                            >
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium">
                                        {{ item.name }}
                                    </p>
                                    <p
                                        class="text-muted-foreground mt-1 truncate font-mono text-xs"
                                    >
                                        {{ item.asset_tag }}
                                    </p>
                                </div>
                                <StatusBadge :value="item.lifecycle_status" />
                            </Link>
                        </div>
                        <p
                            v-else
                            class="text-muted-foreground border-t p-6 text-center text-sm"
                        >
                            Aucun matériel indisponible pour cette raison.
                        </p>
                    </article>

                    <MaintenanceDashboardCard
                        v-if="maintenanceSummary"
                        :summary="maintenanceSummary"
                    />

                    <VehiclesDashboardCard
                        v-if="vehiclesBoard"
                        :board="vehiclesBoard"
                        :timezone="timezone"
                    />
                </div>
            </section>

            <section
                v-if="dashboard.capabilities.can_manage && managerSummary"
                class="bg-card rounded-xl border p-5 shadow-sm"
            >
                <div
                    class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center"
                >
                    <div class="flex items-start gap-3">
                        <ShieldCheck class="text-primary mt-0.5 size-5" />
                        <div>
                            <h2 class="font-semibold">
                                Administration de la station
                            </h2>
                            <p class="text-muted-foreground mt-1 text-sm">
                                Gouvernance, accès et traçabilité restent
                                séparés du pilotage quotidien.
                            </p>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="can.viewLedger"
                            as-child
                            variant="outline"
                            size="sm"
                        >
                            <Link :href="ledgerIndex()">
                                <ScrollText class="size-4" />Consulter le
                                registre
                            </Link>
                        </Button>
                        <Button
                            v-if="can.manageStation"
                            as-child
                            size="sm"
                            variant="outline"
                        >
                            <Link :href="stationEdit()">
                                <Settings class="size-4" />Administrer la
                                station
                            </Link>
                        </Button>
                    </div>
                </div>
                <div
                    class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4"
                >
                    <div class="bg-muted/60 rounded-lg p-4">
                        <UsersRound class="text-primary size-4" />
                        <p class="mt-3 text-2xl font-semibold tabular-nums">
                            {{ managerSummary.members }}
                        </p>
                        <p class="text-muted-foreground text-xs">Membres</p>
                    </div>
                    <div class="bg-muted/60 rounded-lg p-4">
                        <ShieldCheck class="text-primary size-4" />
                        <p class="mt-3 text-2xl font-semibold tabular-nums">
                            {{ managerSummary.managers }}
                        </p>
                        <p class="text-muted-foreground text-xs">
                            Responsables
                        </p>
                    </div>
                    <div class="bg-muted/60 rounded-lg p-4">
                        <Clock3 class="text-primary size-4" />
                        <p class="mt-3 text-2xl font-semibold tabular-nums">
                            {{ managerSummary.pending_invitations }}
                        </p>
                        <p class="text-muted-foreground text-xs">
                            Invitations en attente
                        </p>
                    </div>
                    <div class="bg-muted/60 rounded-lg p-4">
                        <MapPin class="text-primary size-4" />
                        <p class="mt-3 text-2xl font-semibold tabular-nums">
                            {{ managerSummary.active_locations }}
                        </p>
                        <p class="text-muted-foreground text-xs">
                            Emplacements actifs
                        </p>
                    </div>
                </div>
                <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <article class="rounded-lg border p-4">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <h3 class="font-semibold">
                                    Santé opérationnelle
                                </h3>
                                <p class="text-muted-foreground mt-1 text-xs">
                                    Disponibilité réelle du parc actif.
                                </p>
                            </div>
                            <span
                                class="text-3xl font-semibold tabular-nums"
                                :class="
                                    managerSummary.availability_percent < 70
                                        ? 'text-kizai-terracotta'
                                        : 'text-primary'
                                "
                            >
                                {{ managerSummary.availability_percent }}%
                            </span>
                        </div>
                        <div
                            class="bg-muted mt-4 h-2 overflow-hidden rounded-full"
                        >
                            <div
                                class="bg-primary h-full rounded-full transition-all"
                                :style="{
                                    width: `${managerSummary.availability_percent}%`,
                                }"
                            ></div>
                        </div>
                        <p class="text-muted-foreground mt-3 text-xs">
                            {{ managerSummary.available_equipment }}
                            disponible(s) sur
                            {{ managerSummary.active_equipment }} élément(s)
                            actif(s)
                        </p>
                    </article>

                    <article class="rounded-lg border p-4">
                        <div class="flex items-start gap-3">
                            <AlertTriangle
                                class="text-kizai-terracotta mt-0.5 size-5"
                            />
                            <div>
                                <h3 class="font-semibold">Points à corriger</h3>
                                <p class="text-muted-foreground mt-1 text-xs">
                                    Les éléments qui fragilisent les opérations
                                    ou le catalogue.
                                </p>
                            </div>
                        </div>
                        <div
                            v-if="
                                managerSummary.stale_approvals ||
                                managerSummary.aging_issues ||
                                managerSummary.equipment_without_category ||
                                managerSummary.equipment_without_location ||
                                managerSummary.expired_invitations
                            "
                            class="mt-4 grid gap-2 text-sm"
                        >
                            <Link
                                v-if="managerSummary.stale_approvals"
                                :href="
                                    reservationsIndex({
                                        query: {
                                            view: 'list',
                                            status: 'requested',
                                        },
                                    })
                                "
                                class="bg-muted/60 hover:bg-muted flex justify-between gap-3 rounded-md px-3 py-2"
                            >
                                <span
                                    >Demandes en attente depuis plus de 24
                                    h</span
                                >
                                <strong>{{
                                    managerSummary.stale_approvals
                                }}</strong>
                            </Link>
                            <Link
                                v-if="managerSummary.aging_issues"
                                :href="
                                    issuesIndex({ query: { status: 'open' } })
                                "
                                class="bg-muted/60 hover:bg-muted flex justify-between gap-3 rounded-md px-3 py-2"
                            >
                                <span
                                    >Incidents ouverts depuis plus de 7
                                    jours</span
                                >
                                <strong>{{
                                    managerSummary.aging_issues
                                }}</strong>
                            </Link>
                            <Link
                                v-if="managerSummary.equipment_without_category"
                                :href="
                                    equipmentIndex({
                                        query: {
                                            without: 'category',
                                            lifecycle: 'active',
                                        },
                                    })
                                "
                                class="bg-muted/60 hover:bg-muted flex justify-between gap-3 rounded-md px-3 py-2"
                            >
                                <span>Matériels actifs sans catégorie</span>
                                <strong>{{
                                    managerSummary.equipment_without_category
                                }}</strong>
                            </Link>
                            <Link
                                v-if="managerSummary.equipment_without_location"
                                :href="
                                    equipmentIndex({
                                        query: {
                                            without: 'location',
                                            lifecycle: 'active',
                                        },
                                    })
                                "
                                class="bg-muted/60 hover:bg-muted flex justify-between gap-3 rounded-md px-3 py-2"
                            >
                                <span>Matériels actifs sans emplacement</span>
                                <strong>{{
                                    managerSummary.equipment_without_location
                                }}</strong>
                            </Link>
                            <Link
                                v-if="managerSummary.expired_invitations"
                                :href="stationEdit()"
                                class="bg-muted/60 hover:bg-muted flex justify-between gap-3 rounded-md px-3 py-2"
                            >
                                <span>Invitations expirées à nettoyer</span>
                                <strong>{{
                                    managerSummary.expired_invitations
                                }}</strong>
                            </Link>
                        </div>
                        <div
                            v-else
                            class="bg-primary/5 text-primary mt-4 flex items-center gap-2 rounded-md px-3 py-2 text-sm"
                        >
                            <CheckCircle2 class="size-4" />Aucun point de
                            configuration urgent.
                        </div>
                    </article>
                </div>
            </section>
        </template>

        <template v-else-if="memberWorkspace">
            <section aria-label="Mes indicateurs">
                <dl
                    class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6"
                >
                    <div
                        v-for="kpi in memberKpis"
                        :key="kpi.key"
                        class="bg-card rounded-xl border p-4 shadow-sm"
                        :class="kpi.alert ? 'border-kizai-terracotta/40' : ''"
                    >
                        <dt class="text-muted-foreground text-xs">
                            {{ kpi.label }}
                        </dt>
                        <dd
                            class="mt-1 text-2xl font-semibold tabular-nums"
                            :class="kpi.alert ? 'text-kizai-terracotta' : ''"
                        >
                            {{ kpi.value }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section
                class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.35fr)_minmax(20rem,0.65fr)]"
            >
                <article
                    class="bg-card overflow-hidden rounded-xl border shadow-sm"
                >
                    <div
                        class="flex flex-col justify-between gap-3 border-b p-5 sm:flex-row sm:items-center"
                    >
                        <div class="flex items-center gap-3">
                            <ClipboardCheck class="text-primary size-5" />
                            <div>
                                <h2 class="font-semibold">
                                    À faire et à suivre
                                </h2>
                                <p class="text-muted-foreground text-xs">
                                    Vos demandes actives, classées par échéance
                                </p>
                            </div>
                        </div>
                        <Button as-child size="sm" variant="outline">
                            <Link
                                :href="
                                    reservationsIndex({
                                        query: { view: 'list', scope: 'mine' },
                                    })
                                "
                                >Toutes mes réservations</Link
                            >
                        </Button>
                    </div>
                    <div
                        v-if="memberWorkspace.attention.length"
                        class="divide-y"
                    >
                        <Link
                            v-for="reservation in memberWorkspace.attention"
                            :key="reservation.id"
                            :href="reservationShow(reservation)"
                            class="hover:bg-muted/50 grid grid-cols-1 gap-3 p-4 transition sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center md:p-5"
                        >
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="truncate font-medium">
                                        {{ reservation.title }}
                                    </p>
                                    <StatusBadge :value="reservation.status" />
                                    <span
                                        v-if="isOverdue(reservation)"
                                        class="text-kizai-terracotta text-xs font-semibold"
                                        >En retard</span
                                    >
                                </div>
                                <p
                                    class="text-muted-foreground mt-1 truncate text-sm"
                                >
                                    {{ reservation.destination }} ·
                                    {{ reservation.items.length }} élément(s)
                                </p>
                            </div>
                            <div class="sm:text-right">
                                <p
                                    class="text-sm tabular-nums"
                                    :class="
                                        isOverdue(reservation)
                                            ? 'text-kizai-terracotta font-medium'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    {{ formatDate(reservation.ends_at) }}
                                </p>
                                <p
                                    class="mt-0.5 text-xs"
                                    :class="
                                        isOverdue(reservation)
                                            ? 'text-kizai-terracotta font-semibold'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    {{ formatRelative(reservation.ends_at) }}
                                </p>
                                <p
                                    class="text-primary mt-1 text-xs font-semibold"
                                >
                                    {{ memberActionLabel(reservation) }}
                                </p>
                            </div>
                        </Link>
                    </div>
                    <div v-else class="p-12 text-center">
                        <CheckCircle2 class="text-primary mx-auto size-8" />
                        <p class="mt-3 font-medium">
                            Rien ne demande votre attention
                        </p>
                        <p class="text-muted-foreground mt-1 text-sm">
                            Vous n’avez aucune réservation active.
                        </p>
                    </div>
                </article>

                <aside class="grid content-start gap-4">
                    <article class="bg-card rounded-xl border p-5 shadow-sm">
                        <div class="flex items-center gap-3">
                            <Boxes class="text-primary size-5" />
                            <div>
                                <h2 class="font-semibold">Accès au matériel</h2>
                                <p class="text-muted-foreground text-xs">
                                    Vos possibilités dans cette station
                                </p>
                            </div>
                        </div>
                        <div class="mt-5 grid gap-3 text-sm">
                            <div
                                class="flex items-center justify-between gap-3"
                            >
                                <span>Sortie en libre-service</span>
                                <span
                                    class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold"
                                    :class="
                                        dashboard.capabilities.can_self_service
                                            ? 'bg-primary/10 text-primary'
                                            : 'bg-muted text-muted-foreground'
                                    "
                                >
                                    {{
                                        dashboard.capabilities.can_self_service
                                            ? 'Autorisé'
                                            : 'Par un responsable'
                                    }}
                                </span>
                            </div>
                            <div
                                class="flex items-center justify-between gap-3"
                            >
                                <span>Réservation sans validation</span>
                                <span
                                    class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold"
                                    :class="
                                        dashboard.capabilities.can_auto_approve
                                            ? 'bg-primary/10 text-primary'
                                            : 'bg-muted text-muted-foreground'
                                    "
                                >
                                    {{
                                        dashboard.capabilities.can_auto_approve
                                            ? 'Autorisé'
                                            : 'Validation requise'
                                    }}
                                </span>
                            </div>
                        </div>
                        <div class="mt-5 grid gap-2">
                            <Button
                                v-if="can.viewEquipment"
                                as-child
                                variant="outline"
                            >
                                <Link
                                    :href="
                                        equipmentIndex({
                                            query: { custody: 'available' },
                                        })
                                    "
                                    >Voir le matériel disponible</Link
                                >
                            </Button>
                            <Button
                                v-if="
                                    can.checkout &&
                                    dashboard.capabilities.can_self_service
                                "
                                as-child
                            >
                                <Link :href="checkoutCreate()">
                                    <QrCode class="size-4" />Scanner du matériel
                                </Link>
                            </Button>
                        </div>
                    </article>
                </aside>
            </section>

            <DashboardProductions
                v-if="can.viewProductions"
                :productions="productionsAgenda ?? []"
                personal
            />

            <section aria-labelledby="custody-title" class="grid gap-4">
                <div>
                    <h2 id="custody-title" class="text-xl font-semibold">
                        Matériel sous ma responsabilité
                    </h2>
                    <p class="text-muted-foreground text-sm">
                        Chaque élément actuellement remis, son état de retour et
                        son échéance.
                    </p>
                </div>
                <div
                    v-if="equipmentInCare.length"
                    class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
                >
                    <Link
                        v-for="entry in equipmentInCare"
                        :key="entry.item.id"
                        :href="reservationShow(entry.reservation)"
                        class="group bg-card hover:border-primary/40 rounded-xl border p-5 shadow-sm transition hover:-translate-y-0.5"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <span
                                class="bg-primary/10 text-primary flex size-10 shrink-0 items-center justify-center rounded-lg"
                            >
                                <PackageOpen class="size-5" />
                            </span>
                            <StatusBadge :value="entry.item.status" />
                        </div>
                        <p class="mt-4 font-semibold">
                            {{ entry.item.equipment_item.name }}
                        </p>
                        <p class="text-muted-foreground mt-1 font-mono text-xs">
                            {{ entry.item.equipment_item.asset_tag }}
                        </p>
                        <div
                            class="mt-4 flex items-end justify-between gap-3 border-t pt-4"
                        >
                            <div>
                                <p class="text-muted-foreground text-xs">
                                    Retour prévu
                                </p>
                                <p
                                    class="mt-1 text-sm font-medium tabular-nums"
                                    :class="
                                        isOverdue(entry.reservation)
                                            ? 'text-kizai-terracotta'
                                            : ''
                                    "
                                >
                                    {{ formatDate(entry.reservation.ends_at) }}
                                </p>
                            </div>
                            <ArrowRight
                                class="text-primary size-4 transition group-hover:translate-x-0.5"
                            />
                        </div>
                    </Link>
                </div>
                <div
                    v-else
                    class="bg-card rounded-xl border border-dashed p-10 text-center"
                >
                    <PackageCheck class="text-primary mx-auto size-8" />
                    <p class="mt-3 font-medium">
                        Aucun matériel n’est actuellement sous votre garde
                    </p>
                </div>
            </section>
        </template>

        <ReservationDecisionDialog
            v-if="isManagementView"
            v-model:open="decisionOpen"
            :reservation="selectedReservation"
            :timezone="timezone"
            @decided="selectedReservation = null"
        />
    </div>
</template>
