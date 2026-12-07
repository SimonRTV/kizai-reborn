<script setup lang="ts">
import type {
    CalendarApi,
    CalendarOptions,
    DateClickInfo,
    DatesSetInfo,
    EventClickInfo,
} from '@fullcalendar/vue3';
import FullCalendar from '@fullcalendar/vue3';
import dayGridPlugin from '@fullcalendar/vue3/daygrid';
import interactionPlugin from '@fullcalendar/vue3/interaction';
import listPlugin from '@fullcalendar/vue3/list';
import frLocale from '@fullcalendar/vue3/locales/fr';
import timeGridPlugin from '@fullcalendar/vue3/timegrid';
import '@fullcalendar/vue3/skeleton.css';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    CalendarDays,
    CalendarPlus,
    CalendarRange,
    ChevronLeft,
    ChevronRight,
    ChartGantt,
    Clapperboard,
    ClipboardList,
    Clock3,
    List,
    MapPin,
    PackageOpen,
    Truck,
    UserRound,
} from '@lucide/vue';
import { computed, nextTick, onMounted, ref } from 'vue';
import { index as planningIndex } from '@/actions/App/Http/Controllers/PlanningController';
import {
    create,
    index,
    show,
} from '@/actions/App/Http/Controllers/ReservationController';
import { PageHeader } from '@/components/application';
import SimplePagination from '@/components/material/SimplePagination.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { productionLabel } from '@/components/productions/productionLabels';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
import {
    kizaiFullCalendarTheme,
    kizaiTimeGridTheme,
} from '@/lib/fullCalendarTheme';
import type { NamedOption, Reservation, ReservationStatus } from '@/types';

type CalendarView = 'dayGridMonth' | 'timeGridWeek' | 'listMonth';
type PageView = 'calendar' | 'list';
type AttentionFilter = '' | 'overdue' | 'due_today' | 'handover' | 'inspection';
type FullCalendarInstance = { getApi: () => CalendarApi };
type ReservationPaginator = {
    data: Reservation[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    total: number;
};

const props = defineProps<{
    month: string;
    timezone: string;
    reservations: Reservation[] | ReservationPaginator;
    filters: {
        view: PageView;
        status: ReservationStatus | null;
        scope: 'all' | 'mine';
        attention: Exclude<AttentionFilter, ''> | null;
        responsible: number | null;
        production: string | null;
    };
    /** Productions offered as a filter (empty without the permission to see them). */
    productions: Array<{ id: string; code: string | null; name: string }>;
    responsiblePeople: NamedOption[];
    canManage: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Réservations', href: index() }],
    },
});

const page = usePage();
/** Booking entry points follow the `create` reservation policy (permission and station). */
const canCreateReservations = computed(
    () => page.props.auth.can.createReservations,
);
/** The resource planning is listed in the navigation once its route exists (any member may read it). */
const canViewPlanning = computed(() => page.props.auth.can.viewPlanning);
/** Members read the station calendar anonymised; their list always stays limited to their own reservations. */
const showsScopeFilter = computed(
    () => props.canManage || pageView.value === 'calendar',
);

const fullCalendar = ref<FullCalendarInstance | null>(null);
const calendarView = ref<CalendarView>('dayGridMonth');
const pageView = ref<PageView>(props.filters.view);
const statusFilter = ref(props.filters.status ?? '');
const scopeFilter = ref(props.filters.scope);
const attentionFilter = ref<AttentionFilter>(props.filters.attention ?? '');
const responsibleFilter = ref(
    props.filters.responsible ? String(props.filters.responsible) : '',
);
const productionFilter = ref(props.filters.production ?? '');
const visibleReservations = computed(() =>
    Array.isArray(props.reservations)
        ? props.reservations
        : props.reservations.data,
);
const pagination = computed(() =>
    Array.isArray(props.reservations) ? null : props.reservations,
);
const reservationTotal = computed(() =>
    Array.isArray(props.reservations)
        ? props.reservations.length
        : props.reservations.total,
);

const statusLabels: Record<ReservationStatus, string> = {
    approved: 'Approuvée',
    cancelled: 'Annulée',
    checked_out: 'Sortie',
    completed: 'Terminée',
    draft: 'Brouillon',
    rejected: 'Refusée',
    requested: 'Demandée',
    return_pending: 'Retour en attente',
};
const reservationStatuses: ReservationStatus[] = [
    'draft',
    'requested',
    'approved',
    'checked_out',
    'return_pending',
    'completed',
    'rejected',
    'cancelled',
];

const monthStart = computed(() => new Date(`${props.month}-01T12:00:00`));
const monthTitle = computed(() =>
    new Intl.DateTimeFormat('fr-CH', {
        month: 'long',
        year: 'numeric',
    }).format(monthStart.value),
);

/** Today's date (`YYYY-MM-DD`) in the station timezone. */
function stationToday(): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: props.timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(new Date());
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((candidate) => candidate.type === type)?.value;

    return `${part('year')}-${part('month')}-${part('day')}`;
}

/** The day a freshly loaded month opens on: today when it lies in that month, its first day otherwise. */
function defaultFocusDate(month: string): string {
    const today = stationToday();

    return today.startsWith(month) ? today : `${month}-01`;
}

function shiftDate(date: string, days: number): string {
    const shifted = new Date(`${date}T12:00:00Z`);
    shifted.setUTCDate(shifted.getUTCDate() + days);

    return shifted.toISOString().slice(0, 10);
}

/** Day (`YYYY-MM-DD`) the week view is anchored on; the month and agenda views only use its month. */
const focusDate = ref(defaultFocusDate(props.month));
const weekTitle = ref<string | null>(null);
const title = computed(() =>
    calendarView.value === 'timeGridWeek' && weekTitle.value
        ? weekTitle.value
        : monthTitle.value,
);
const calendarEvents = computed(() =>
    visibleReservations.value.map((reservation) => ({
        id: String(reservation.id),
        title: reservation.title,
        start: reservation.starts_at,
        end: reservation.ends_at,
        extendedProps: {
            status: reservation.status,
            destination: reservation.destination,
            responsible: reservation.responsible_user?.name ?? 'Non attribué',
            canViewDetails: reservation.can_view_details !== false,
            production: reservation.production
                ? productionLabel(reservation.production)
                : null,
            vehicle: reservation.vehicle?.plate ?? null,
        },
    })),
);
const calendarOptions = computed<CalendarOptions>(() => ({
    ...kizaiFullCalendarTheme,
    plugins: [dayGridPlugin, timeGridPlugin, listPlugin, interactionPlugin],
    initialView: calendarView.value,
    initialDate: focusDate.value.startsWith(props.month)
        ? focusDate.value
        : `${props.month}-01`,
    events: calendarEvents.value,
    headerToolbar: false,
    // The page scrolls, never the calendar: an agenda squeezed into the default aspect ratio is unusable on phones.
    height: 'auto',
    locale: frLocale,
    timeZone: props.timezone,
    firstDay: 1,
    fixedWeekCount: false,
    showNonCurrentDates: true,
    dayMaxEvents: 3,
    moreLinkClick: 'popover',
    eventDisplay: 'block',
    displayEventEnd: false,
    eventTimeFormat: {
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    },
    noEventsText: 'Aucune réservation planifiée ce mois-ci.',
    editable: false,
    selectable: false,
    navLinks: false,
    dateClick: createFromCalendar,
    eventClick: openReservation,
    datesSet: (info: DatesSetInfo) => {
        weekTitle.value =
            info.view.type === 'timeGridWeek' ? info.view.title : null;
    },
    views: {
        timeGridWeek: {
            allDaySlot: true,
            allDayText: 'Journée',
            nowIndicator: true,
            slotMinTime: '06:00:00',
            slotMaxTime: '24:00:00',
            slotDuration: '01:00:00',
            slotHeaderFormat: {
                hour: '2-digit',
                minute: '2-digit',
                hour12: false,
            },
            dayHeaderFormat: {
                weekday: 'short',
                day: 'numeric',
                month: 'numeric',
            },
            displayEventEnd: true,
            ...kizaiTimeGridTheme,
        },
    },
}));

function queryParameters(month = props.month) {
    return {
        month,
        view: pageView.value,
        scope: scopeFilter.value,
        status: statusFilter.value || undefined,
        attention: attentionFilter.value || undefined,
        responsible: responsibleFilter.value || undefined,
        production: productionFilter.value || undefined,
    };
}

/**
 * @param focus Day the calendar shows once the month is loaded (only meaningful for the week view).
 */
function visitFilters(
    month = props.month,
    focus = month === props.month ? focusDate.value : defaultFocusDate(month),
): void {
    focusDate.value = focus;
    router.get(index().url, queryParameters(month), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onSuccess: () => {
            if (pageView.value === 'calendar') {
                void nextTick(() => {
                    fullCalendar.value?.getApi().gotoDate(focus);
                });
            }
        },
    });
}

/** Phones cannot fit a seven-column grid: they get the agenda whenever the calendar opens. */
function prefersAgendaView(): boolean {
    return window.matchMedia('(max-width: 767px)').matches;
}

function changePageView(view: PageView): void {
    if (view === 'calendar' && prefersAgendaView()) {
        calendarView.value = 'listMonth';
    }

    if (view === 'list' && !props.canManage) {
        scopeFilter.value = 'mine';
    }

    pageView.value = view;
    visitFilters();
}

function applyStatus(): void {
    if (statusFilter.value) {
        attentionFilter.value = '';
    }

    visitFilters();
}

function applyAttention(): void {
    if (attentionFilter.value) {
        statusFilter.value = '';
        pageView.value = 'list';
    }

    visitFilters();
}

function clearFilters(): void {
    statusFilter.value = '';
    scopeFilter.value = props.canManage ? 'all' : 'mine';
    attentionFilter.value = '';
    responsibleFilter.value = '';
    productionFilter.value = '';
    visitFilters();
}

function moveMonth(offset: number): void {
    const target = new Date(monthStart.value);
    target.setMonth(target.getMonth() + offset);
    visitFilters(
        `${target.getFullYear()}-${String(target.getMonth() + 1).padStart(2, '0')}`,
    );
}

/**
 * Week view: stay on the loaded month when possible, otherwise load the month of the target week.
 *
 * The focused day always lies in the loaded month, and the server loads that month's whole six-week grid,
 * so a week straddling two months is complete.
 */
function moveWeek(offset: number): void {
    const target = shiftDate(focusDate.value, offset * 7);
    const month = target.slice(0, 7);

    if (month !== props.month) {
        visitFilters(month, target);

        return;
    }

    focusDate.value = target;
    fullCalendar.value?.getApi().gotoDate(target);
}

function movePeriod(offset: number): void {
    if (calendarView.value === 'timeGridWeek') {
        moveWeek(offset);
    } else {
        moveMonth(offset);
    }
}

function goToToday(): void {
    const today = stationToday();

    visitFilters(today.slice(0, 7), today);
}

function changeCalendarView(view: CalendarView): void {
    calendarView.value = view;
    fullCalendar.value
        ?.getApi()
        .changeView(
            view,
            focusDate.value.startsWith(props.month)
                ? focusDate.value
                : `${props.month}-01`,
        );
}

/**
 * Open the booking form for a clicked day (09:00–17:00) or, in the week view, for the clicked time slot
 * (two hours from the slot, in station time).
 */
function createFor(day: string, time: string | null = null): void {
    let startsAt = `${day}T09:00`;
    let endsAt = `${day}T17:00`;

    if (time !== null && /^\d{2}:\d{2}$/.test(time)) {
        const slotEnd = new Date(`${day}T${time}:00Z`);
        slotEnd.setUTCHours(slotEnd.getUTCHours() + 2);
        startsAt = `${day}T${time}`;
        endsAt = slotEnd.toISOString().slice(0, 16);
    }

    router.visit(
        create({
            query: { starts_at: startsAt, ends_at: endsAt },
        }),
    );
}

function createFromCalendar(info: DateClickInfo): void {
    if (!canCreateReservations.value) {
        return;
    }

    createFor(
        info.dateStr.slice(0, 10),
        info.allDay ? null : info.dateStr.slice(11, 16),
    );
}

function openReservation(info: EventClickInfo): void {
    const reservation = visibleReservations.value.find(
        (candidate) => candidate.id === info.event.id,
    );

    if (reservation && reservation.can_view_details !== false) {
        router.visit(show(reservation));
    }
}

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}

/**
 * Equipment still out after the booked end: a pending return (everything reported, waiting for the inspection)
 * is back at the station, so only checked-out reservations are late (same rule as the dashboard).
 */
function isOverdue(reservation: Reservation): boolean {
    return (
        reservation.status === 'checked_out' &&
        new Date(reservation.ends_at).getTime() < Date.now()
    );
}

function actionLabel(reservation: Reservation): string {
    if (props.canManage && reservation.status === 'requested') {
        return 'Examiner et décider';
    }

    if (props.canManage && reservation.status === 'return_pending') {
        return 'Inspecter le retour';
    }

    if (reservation.status === 'checked_out') {
        return 'Gérer la sortie';
    }

    return 'Voir le détail';
}

onMounted(() => {
    if (pageView.value === 'calendar' && prefersAgendaView()) {
        changeCalendarView('listMonth');
    }
});
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-[1600px] flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                title="Réservations"
                :description="`Utilisez le calendrier pour planifier et la liste pour traiter une file précise dans le fuseau ${timezone}.`"
            >
                <template #meta>
                    <p
                        class="text-primary text-xs font-semibold tracking-[0.16em] uppercase"
                    >
                        Planification et suivi
                    </p>
                </template>
                <template
                    v-if="canCreateReservations || canViewPlanning"
                    #actions
                >
                    <Button v-if="canViewPlanning" as-child variant="outline">
                        <Link :href="planningIndex()">
                            <ChartGantt data-icon="inline-start" />Planning par
                            ressource
                        </Link>
                    </Button>
                    <Button v-if="canCreateReservations" as-child>
                        <Link :href="create()">
                            <CalendarPlus data-icon="inline-start" />Nouvelle
                            réservation
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <section class="bg-card rounded-xl border p-3 shadow-sm sm:p-4">
                <div
                    class="flex flex-col justify-between gap-3 lg:flex-row lg:items-center"
                >
                    <div
                        class="bg-muted grid grid-cols-2 rounded-lg p-1 lg:w-72"
                        role="group"
                        aria-label="Affichage des réservations"
                    >
                        <Button
                            type="button"
                            size="sm"
                            :variant="
                                pageView === 'calendar' ? 'secondary' : 'ghost'
                            "
                            class="shadow-none"
                            :aria-pressed="pageView === 'calendar'"
                            @click="changePageView('calendar')"
                        >
                            <CalendarDays class="size-4" />Calendrier
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            :variant="
                                pageView === 'list' ? 'secondary' : 'ghost'
                            "
                            class="shadow-none"
                            :aria-pressed="pageView === 'list'"
                            @click="changePageView('list')"
                        >
                            <ClipboardList class="size-4" />Liste de suivi
                        </Button>
                    </div>

                    <div
                        v-if="pageView === 'calendar'"
                        class="flex items-center justify-between gap-2 sm:gap-3"
                    >
                        <div class="flex items-center gap-1">
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                @click="movePeriod(-1)"
                            >
                                <ChevronLeft class="size-4" />
                                <span class="sr-only">{{
                                    calendarView === 'timeGridWeek'
                                        ? 'Semaine précédente'
                                        : 'Mois précédent'
                                }}</span>
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                @click="movePeriod(1)"
                            >
                                <ChevronRight class="size-4" />
                                <span class="sr-only">{{
                                    calendarView === 'timeGridWeek'
                                        ? 'Semaine suivante'
                                        : 'Mois suivant'
                                }}</span>
                            </Button>
                        </div>
                        <h2
                            class="min-w-0 flex-1 text-center text-lg font-semibold tracking-tight first-letter:uppercase sm:text-xl"
                            aria-live="polite"
                        >
                            {{ title }}
                        </h2>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="goToToday"
                        >
                            Aujourd’hui
                        </Button>
                    </div>
                </div>

                <div
                    class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-[repeat(5,minmax(0,1fr))_auto]"
                >
                    <NativeSelect
                        v-if="showsScopeFilter"
                        v-model="scopeFilter"
                        aria-label="Périmètre"
                        class="border-input h-9 py-0 shadow-xs"
                        @change="visitFilters()"
                    >
                        <option value="all">
                            {{
                                canManage
                                    ? 'Planning de la station'
                                    : 'Planning de la station (lecture seule)'
                            }}
                        </option>
                        <option value="mine">Mes réservations</option>
                    </NativeSelect>
                    <NativeSelect
                        v-model="statusFilter"
                        aria-label="État"
                        class="border-input h-9 py-0 shadow-xs"
                        @change="applyStatus"
                    >
                        <option value="">Tous les états</option>
                        <option
                            v-for="status in reservationStatuses"
                            :key="status"
                            :value="status"
                        >
                            {{ statusLabels[status] }}
                        </option>
                    </NativeSelect>
                    <NativeSelect
                        v-model="attentionFilter"
                        aria-label="Échéance"
                        class="border-input h-9 py-0 shadow-xs"
                        @change="applyAttention"
                    >
                        <option value="">Toutes les échéances</option>
                        <option value="due_today">À rendre aujourd’hui</option>
                        <option value="overdue">Retours en retard</option>
                        <option value="handover">Remises à effectuer</option>
                        <option value="inspection">Retours à inspecter</option>
                    </NativeSelect>
                    <NativeSelect
                        v-if="canManage"
                        v-model="responsibleFilter"
                        aria-label="Personne responsable"
                        class="border-input h-9 py-0 shadow-xs"
                        @change="visitFilters()"
                    >
                        <option value="">
                            Toutes les personnes responsables
                        </option>
                        <option
                            v-for="person in responsiblePeople"
                            :key="person.id"
                            :value="String(person.id)"
                        >
                            {{ person.name }}
                        </option>
                    </NativeSelect>
                    <NativeSelect
                        v-if="productions.length"
                        v-model="productionFilter"
                        aria-label="Production"
                        class="border-input h-9 py-0 shadow-xs"
                        @change="visitFilters()"
                    >
                        <option value="">Toutes les productions</option>
                        <option
                            v-for="production in productions"
                            :key="production.id"
                            :value="production.id"
                        >
                            {{ productionLabel(production) }}
                        </option>
                    </NativeSelect>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="clearFilters"
                    >
                        Réinitialiser
                    </Button>
                </div>
            </section>

            <template v-if="pageView === 'calendar'">
                <section
                    class="flex flex-col gap-3"
                    aria-label="Calendrier de planification des réservations"
                >
                    <div class="flex justify-end">
                        <div
                            class="bg-muted grid grid-cols-3 rounded-lg p-1"
                            role="group"
                            aria-label="Vue du calendrier"
                        >
                            <Button
                                type="button"
                                size="sm"
                                :variant="
                                    calendarView === 'dayGridMonth'
                                        ? 'secondary'
                                        : 'ghost'
                                "
                                class="shadow-none"
                                :aria-pressed="calendarView === 'dayGridMonth'"
                                @click="changeCalendarView('dayGridMonth')"
                            >
                                <CalendarDays class="size-4" />Mois
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :variant="
                                    calendarView === 'timeGridWeek'
                                        ? 'secondary'
                                        : 'ghost'
                                "
                                class="shadow-none"
                                :aria-pressed="calendarView === 'timeGridWeek'"
                                @click="changeCalendarView('timeGridWeek')"
                            >
                                <CalendarRange class="size-4" />Semaine
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :variant="
                                    calendarView === 'listMonth'
                                        ? 'secondary'
                                        : 'ghost'
                                "
                                class="shadow-none"
                                :aria-pressed="calendarView === 'listMonth'"
                                @click="changeCalendarView('listMonth')"
                            >
                                <List class="size-4" />Agenda
                            </Button>
                        </div>
                    </div>
                    <div
                        :class="{
                            'overflow-x-auto': calendarView === 'timeGridWeek',
                        }"
                    >
                        <div
                            :class="{
                                'min-w-[44rem]':
                                    calendarView === 'timeGridWeek',
                            }"
                        >
                            <FullCalendar
                                :key="month"
                                ref="fullCalendar"
                                :options="calendarOptions"
                            >
                                <template #eventContent="arg">
                                    <div
                                        v-if="arg.view.type === 'listMonth'"
                                        class="grid min-w-0 gap-2"
                                    >
                                        <div
                                            class="flex min-w-0 items-start justify-between gap-3"
                                        >
                                            <div class="min-w-0">
                                                <p
                                                    class="truncate font-semibold"
                                                >
                                                    {{ arg.event.title }}
                                                </p>
                                                <p
                                                    class="mt-0.5 text-xs font-medium opacity-75"
                                                >
                                                    {{ arg.timeText }}
                                                </p>
                                            </div>
                                            <StatusBadge
                                                :value="
                                                    String(
                                                        arg.event.extendedProps
                                                            .status,
                                                    )
                                                "
                                            />
                                        </div>
                                        <div
                                            class="flex flex-wrap gap-x-4 gap-y-1 text-xs opacity-80"
                                        >
                                            <span
                                                class="inline-flex items-center gap-1"
                                            >
                                                <MapPin class="size-3.5" />{{
                                                    arg.event.extendedProps
                                                        .destination
                                                }}
                                            </span>
                                            <span
                                                class="inline-flex items-center gap-1"
                                            >
                                                <UserRound class="size-3.5" />{{
                                                    arg.event.extendedProps
                                                        .responsible
                                                }}
                                            </span>
                                            <span
                                                v-if="
                                                    arg.event.extendedProps
                                                        .production
                                                "
                                                class="inline-flex items-center gap-1"
                                            >
                                                <Clapperboard
                                                    class="size-3.5"
                                                />{{
                                                    arg.event.extendedProps
                                                        .production
                                                }}
                                            </span>
                                            <span
                                                v-if="
                                                    arg.event.extendedProps
                                                        .vehicle
                                                "
                                                class="inline-flex items-center gap-1"
                                            >
                                                <Truck class="size-3.5" />{{
                                                    arg.event.extendedProps
                                                        .vehicle
                                                }}
                                            </span>
                                        </div>
                                    </div>
                                    <div
                                        v-else-if="
                                            arg.view.type === 'timeGridWeek'
                                        "
                                        class="grid min-w-0 flex-1 gap-0.5"
                                    >
                                        <span
                                            v-if="arg.timeText"
                                            class="truncate text-[10px] font-semibold tabular-nums opacity-75"
                                        >
                                            {{ arg.timeText }}
                                        </span>
                                        <span
                                            class="text-[11px] leading-tight font-semibold wrap-anywhere"
                                        >
                                            {{ arg.event.title }}
                                        </span>
                                        <span
                                            v-if="
                                                arg.event.extendedProps
                                                    .production
                                            "
                                            class="truncate text-[10px] opacity-75"
                                        >
                                            {{
                                                arg.event.extendedProps
                                                    .production
                                            }}
                                        </span>
                                    </div>
                                    <div
                                        v-else
                                        class="flex min-w-0 items-center gap-1.5"
                                    >
                                        <span
                                            v-if="arg.timeText"
                                            class="shrink-0 text-[10px] font-semibold tabular-nums opacity-75"
                                        >
                                            {{ arg.timeText }}
                                        </span>
                                        <span
                                            class="truncate text-[11px] font-semibold"
                                            :title="
                                                arg.event.extendedProps
                                                    .production ?? undefined
                                            "
                                        >
                                            {{ arg.event.title }}
                                        </span>
                                    </div>
                                </template>
                            </FullCalendar>
                        </div>
                    </div>
                </section>

                <div
                    class="bg-card text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border px-4 py-3 text-xs"
                >
                    <span class="text-foreground font-semibold">Légende</span>
                    <span class="inline-flex items-center gap-1.5">
                        <span
                            class="bg-kizai-pale-mustard size-2 rounded-full"
                        ></span>
                        Demandée
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span
                            class="bg-kizai-mustard size-2 rounded-full"
                        ></span>
                        Approuvée
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="bg-kizai-jade size-2 rounded-full"></span>
                        Sortie
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span
                            class="bg-kizai-terracotta size-2 rounded-full"
                        ></span>
                        Retour en attente
                    </span>
                </div>
            </template>

            <section
                v-else
                class="bg-card overflow-hidden rounded-xl border shadow-sm"
                aria-label="Liste de suivi des réservations"
            >
                <div
                    class="flex flex-col justify-between gap-2 border-b p-5 sm:flex-row sm:items-center"
                >
                    <div>
                        <h2 class="font-semibold">Liste de suivi</h2>
                        <p class="text-muted-foreground mt-1 text-xs">
                            {{ reservationTotal }} réservation(s) correspondant
                            aux filtres
                        </p>
                    </div>
                </div>
                <div v-if="visibleReservations.length" class="divide-y">
                    <Link
                        v-for="reservation in visibleReservations"
                        :key="reservation.id"
                        :href="show(reservation)"
                        class="hover:bg-muted/50 grid grid-cols-1 gap-4 p-4 transition sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-center md:p-5"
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
                            <div
                                class="text-muted-foreground mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm"
                            >
                                <span class="inline-flex items-center gap-1">
                                    <UserRound class="size-3.5" />{{
                                        reservation.responsible_user?.name ??
                                        'Non attribué'
                                    }}
                                </span>
                                <span class="inline-flex items-center gap-1">
                                    <MapPin class="size-3.5" />{{
                                        reservation.destination
                                    }}
                                </span>
                                <span class="inline-flex items-center gap-1">
                                    <PackageOpen class="size-3.5" />{{
                                        reservation.items.length
                                    }}
                                    élément(s)
                                </span>
                                <span
                                    v-if="reservation.production"
                                    class="text-foreground inline-flex items-center gap-1 font-medium"
                                >
                                    <Clapperboard class="size-3.5" />{{
                                        productionLabel(reservation.production)
                                    }}
                                </span>
                                <span
                                    v-if="reservation.vehicle"
                                    class="text-foreground inline-flex items-center gap-1 font-medium"
                                >
                                    <Truck class="size-3.5" />{{
                                        reservation.vehicle.plate
                                    }}
                                </span>
                            </div>
                        </div>
                        <div class="text-sm tabular-nums sm:text-right">
                            <p>{{ formatDate(reservation.starts_at) }}</p>
                            <p
                                class="mt-1"
                                :class="
                                    isOverdue(reservation)
                                        ? 'text-kizai-terracotta font-medium'
                                        : 'text-muted-foreground'
                                "
                            >
                                → {{ formatDate(reservation.ends_at) }}
                            </p>
                        </div>
                        <span
                            class="text-primary inline-flex items-center gap-1 text-xs font-semibold"
                        >
                            {{ actionLabel(reservation) }}
                            <ChevronRight class="size-4" />
                        </span>
                    </Link>
                </div>
                <div v-else class="p-14 text-center">
                    <Clock3 class="text-primary mx-auto size-8" />
                    <p class="mt-3 font-medium">
                        Aucune réservation ne correspond à cette file
                    </p>
                    <Button
                        class="mt-4"
                        variant="outline"
                        @click="clearFilters"
                    >
                        Réinitialiser les filtres
                    </Button>
                </div>
                <div
                    v-if="pagination && pagination.last_page > 1"
                    class="border-t p-4"
                >
                    <SimplePagination
                        label="Pagination des réservations"
                        :current-page="pagination.current_page"
                        :last-page="pagination.last_page"
                        :prev-url="pagination.prev_page_url"
                        :next-url="pagination.next_page_url"
                        preserve-scroll
                    />
                </div>
            </section>
        </main>
    </div>
</template>
