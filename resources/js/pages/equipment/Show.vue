<script setup lang="ts">
import type {
    CalendarApi,
    CalendarOptions,
    EventClickInfo,
} from '@fullcalendar/vue3';
import FullCalendar from '@fullcalendar/vue3';
import dayGridPlugin from '@fullcalendar/vue3/daygrid';
import listPlugin from '@fullcalendar/vue3/list';
import frLocale from '@fullcalendar/vue3/locales/fr';
import '@fullcalendar/vue3/skeleton.css';
import { Link, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import {
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    CircleAlert,
    History,
    List,
    Pencil,
    Printer,
    RotateCcw,
    ScrollText,
    Trash2,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { index as issuesIndex } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import EquipmentItemController from '@/actions/App/Http/Controllers/EquipmentItemController';
import KitController from '@/actions/App/Http/Controllers/KitController';
import QrLabelController from '@/actions/App/Http/Controllers/QrLabelController';
import { show as reservationShow } from '@/actions/App/Http/Controllers/ReservationController';
import { ConfirmationAction, PageHeader } from '@/components/application';
import WarrantyBadge from '@/components/equipment/WarrantyBadge.vue';
import UpdateConditionDialog from '@/components/equipment/UpdateConditionDialog.vue';
import ReportIssueDialog from '@/components/issues/ReportIssueDialog.vue';
import ReturnToServiceDialog from '@/components/issues/ReturnToServiceDialog.vue';
import StartMaintenanceDialog from '@/components/issues/StartMaintenanceDialog.vue';
import EquipmentLedgerPanel from '@/components/ledger/EquipmentLedgerPanel.vue';
import EquipmentMaintenanceSection from '@/components/maintenance/EquipmentMaintenanceSection.vue';
import type { EquipmentMaintenance } from '@/components/maintenance/EquipmentMaintenanceSection.vue';
import CatalogImage from '@/components/material/CatalogImage.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { kizaiFullCalendarTheme } from '@/lib/fullCalendarTheme';
import type {
    EquipmentBooking,
    EquipmentItem,
    LedgerEntrySummaryPage,
    NamedOption,
    Reservation,
} from '@/types';

type CalendarView = 'dayGridMonth' | 'listMonth';
type FullCalendarInstance = {
    getApi: () => CalendarApi & { render: () => void };
};
type EquipmentTab = 'calendar' | 'history' | 'ledger';

const props = defineProps<{
    equipmentItem: EquipmentItem;
    bookingReservations: EquipmentBooking[];
    ledger: LedgerEntrySummaryPage | null;
    timezone: string;
    canManage: boolean;
    permissions: {
        update: boolean;
        updateCondition?: boolean;
        retire: boolean;
        reactivate?: boolean;
        returnToService?: boolean;
        startMaintenance: boolean;
        printLabels: boolean;
        exportLedger: boolean;
        viewIssues: boolean;
        reportIssue?: boolean;
    };
    /** Conditions a technician may set from the « État et photo » dialog. */
    conditions?: Array<{ value: string; label: string }>;
    /** Preventive plans, open issues and maintenance history of this equipment. */
    maintenance?: EquipmentMaintenance;
    qrCode: string;
    /** Active locations offered when putting the equipment back into service. */
    serviceLocations?: NamedOption[];
    /** Requested or approved reservations that still expect this equipment: they block its retirement. */
    retirementBlockers?: Array<
        Pick<Reservation, 'id' | 'title' | 'starts_at' | 'ends_at'>
    >;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: 'Matériel', href: EquipmentItemController.index() },
        {
            title: props.equipmentItem.name,
            href: EquipmentItemController.show(props.equipmentItem.id),
        },
    ],
});

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);
const fullCalendar = ref<FullCalendarInstance | null>(null);
const calendarView = ref<CalendarView>('dayGridMonth');
const activeTab = ref<EquipmentTab>('calendar');
const retireOpen = ref(false);
const retiring = ref(false);
const reactivateOpen = ref(false);
const reactivating = ref(false);
const retirementBlockers = computed(() => props.retirementBlockers ?? []);
const blockerDateFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: props.timezone,
});

function blockerPeriod(blocker: {
    starts_at: string;
    ends_at: string;
}): string {
    return `${blockerDateFormatter.format(new Date(blocker.starts_at))} – ${blockerDateFormatter.format(new Date(blocker.ends_at))}`;
}
const equipmentTabs: EquipmentTab[] = [
    'calendar',
    ...(props.canManage ? (['history'] as const) : []),
    ...(props.ledger !== null ? (['ledger'] as const) : []),
];
const reservationItemLabels: Record<string, string> = {
    issued: 'Remis',
    missing: 'Manquant',
    not_issued: 'Non remis',
    reserved: 'Réservé',
    return_reported: 'Retour signalé',
    returned: 'Retourné',
};
const modelLabel = computed(() =>
    [props.equipmentItem.manufacturer, props.equipmentItem.model]
        .filter(Boolean)
        .join(' '),
);
const canStartMaintenance = computed(
    () =>
        props.permissions.startMaintenance &&
        props.equipmentItem.lifecycle_status === 'active' &&
        props.equipmentItem.custody_status === 'available',
);
const acquisitionDate = computed(() => {
    if (!props.equipmentItem.acquired_on) {
        return null;
    }

    const [year, month, day] = props.equipmentItem.acquired_on
        .split('-')
        .map(Number);

    return new Date(year, month - 1, day);
});
const acquisitionDateLabel = computed(() =>
    acquisitionDate.value
        ? new Intl.DateTimeFormat('fr-CH', { dateStyle: 'long' }).format(
              acquisitionDate.value,
          )
        : null,
);
const equipmentAge = computed(() => {
    if (!acquisitionDate.value) {
        return null;
    }

    const today = new Date();
    let totalMonths =
        (today.getFullYear() - acquisitionDate.value.getFullYear()) * 12 +
        today.getMonth() -
        acquisitionDate.value.getMonth();

    if (today.getDate() < acquisitionDate.value.getDate()) {
        totalMonths -= 1;
    }

    const years = Math.floor(totalMonths / 12);
    const months = totalMonths % 12;

    if (years === 0 && months === 0) {
        return 'Moins d’un mois';
    }

    if (years === 0) {
        return `${months} mois`;
    }

    const yearsLabel = `${years} ${years === 1 ? 'an' : 'ans'}`;

    return months === 0 ? yearsLabel : `${yearsLabel} et ${months} mois`;
});
/**
 * Purchase and warranty details. The server may leave them out for colleagues who are not allowed to see
 * them, so only the values actually present in the payload are listed.
 */
const valueDetails = computed(() => {
    const item = props.equipmentItem;
    const currency = page.props.auth.activeStation?.currency ?? 'CHF';
    const money = (cents: number): string =>
        new Intl.NumberFormat('fr-CH', { style: 'currency', currency }).format(
            cents / 100,
        );
    const details: Array<{ label: string; value: string }> = [];

    if (typeof item.purchase_price_cents === 'number') {
        details.push({
            label: 'Prix d’achat',
            value: money(item.purchase_price_cents),
        });
    }

    if (typeof item.replacement_value_cents === 'number') {
        details.push({
            label: 'Valeur de remplacement',
            value: money(item.replacement_value_cents),
        });
    }

    if (item.warranty_until) {
        const [year, month, day] = item.warranty_until
            .slice(0, 10)
            .split('-')
            .map(Number);

        details.push({
            label: 'Garantie jusqu’au',
            value: new Intl.DateTimeFormat('fr-CH', {
                dateStyle: 'long',
            }).format(new Date(year, month - 1, day)),
        });
    }

    if (item.supplier) {
        details.push({ label: 'Fournisseur', value: item.supplier });
    }

    if (item.invoice_reference) {
        details.push({
            label: 'Référence de facture',
            value: item.invoice_reference,
        });
    }

    return details;
});
const calendarEvents = computed(() =>
    props.bookingReservations.map((reservation) => ({
        id: String(reservation.id),
        title: reservation.title,
        start: reservation.starts_at,
        end: reservation.ends_at,
        extendedProps: {
            status: reservation.status,
            itemStatus: reservation.item_status,
            canViewDetails: reservation.can_view_details,
        },
    })),
);
const initialCalendarDate = computed(() => {
    const now = new Date();
    const nextBooking = calendarEvents.value
        .filter(
            (event) =>
                !['cancelled', 'rejected'].includes(
                    String(event.extendedProps.status),
                ) && new Date(event.end) >= now,
        )
        .sort(
            (first, second) =>
                new Date(first.start).getTime() -
                new Date(second.start).getTime(),
        )[0];

    return nextBooking?.start ?? now.toISOString();
});
const calendarDate = ref(new Date(initialCalendarDate.value));
const calendarTitle = computed(() =>
    new Intl.DateTimeFormat('fr-CH', {
        month: 'long',
        year: 'numeric',
        timeZone: props.timezone,
    }).format(calendarDate.value),
);
const calendarOptions = computed<CalendarOptions>(() => ({
    ...kizaiFullCalendarTheme,
    plugins: [dayGridPlugin, listPlugin],
    initialView: calendarView.value,
    initialDate: initialCalendarDate.value,
    events: calendarEvents.value,
    headerToolbar: false,
    locale: frLocale,
    height: 'auto',
    timeZone: props.timezone,
    firstDay: 1,
    fixedWeekCount: false,
    showNonCurrentDates: true,
    dayMaxEvents: 3,
    moreLinkClick: 'popover',
    listDayClass: 'grid min-w-0 gap-2',
    listDayBodyClass: 'grid min-w-0 gap-2',
    eventDisplay: 'block',
    displayEventEnd: true,
    eventTimeFormat: {
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    },
    noEventsText: 'Aucune réservation pour ce matériel ce mois-ci.',
    editable: false,
    selectable: false,
    navLinks: false,
    eventClick: openReservation,
}));

function syncCalendarDate(): void {
    const date = fullCalendar.value?.getApi().getDate();

    if (date) {
        calendarDate.value = date;
    }
}

function moveMonth(offset: number): void {
    const calendar = fullCalendar.value?.getApi();

    if (!calendar) {
        return;
    }

    if (offset < 0) {
        calendar.prev();
    } else {
        calendar.next();
    }

    syncCalendarDate();
}

function goToToday(): void {
    fullCalendar.value?.getApi().today();
    syncCalendarDate();
}

function changeView(view: CalendarView): void {
    calendarView.value = view;
    fullCalendar.value?.getApi().changeView(view);
    syncCalendarDate();
}

function tabFromHash(): EquipmentTab {
    const hash = window.location.hash.slice(1);

    return equipmentTabs.includes(hash as EquipmentTab)
        ? (hash as EquipmentTab)
        : 'calendar';
}

function refreshCalendar(): void {
    if (activeTab.value !== 'calendar') {
        return;
    }

    void nextTick(() => {
        fullCalendar.value?.getApi().render();
        syncCalendarDate();
    });
}

function activateTab(tab: EquipmentTab, updateUrl = true): void {
    activeTab.value = tab;

    if (updateUrl && window.location.hash !== `#${tab}`) {
        window.history.pushState(window.history.state, '', `#${tab}`);
    }

    refreshCalendar();
}

function syncTabFromHash(): void {
    activateTab(tabFromHash(), false);
}

function handleTabClick(event: MouseEvent, tab: EquipmentTab): void {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }

    event.preventDefault();
    activateTab(tab);
}

function handleTabKeydown(event: KeyboardEvent, tab: EquipmentTab): void {
    const currentIndex = equipmentTabs.indexOf(tab);
    let nextIndex: number | null = null;

    if (event.key === 'ArrowRight') {
        nextIndex = (currentIndex + 1) % equipmentTabs.length;
    } else if (event.key === 'ArrowLeft') {
        nextIndex =
            (currentIndex - 1 + equipmentTabs.length) % equipmentTabs.length;
    } else if (event.key === 'Home') {
        nextIndex = 0;
    } else if (event.key === 'End') {
        nextIndex = equipmentTabs.length - 1;
    }

    if (nextIndex === null) {
        return;
    }

    event.preventDefault();
    const nextTab = equipmentTabs[nextIndex];
    activateTab(nextTab);

    void nextTick(() => {
        document.getElementById(`${nextTab}-tab`)?.focus();
    });
}

function openReservation(info: EventClickInfo): void {
    const reservation = props.bookingReservations.find(
        (booking) => booking.id === info.event.id,
    );

    if (reservation?.can_view_details) {
        router.visit(reservationShow(reservation.id));
    }
}

/** A calendar date (`Y-m-d`), formatted without a timezone shift. */
function formatRentalDay(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeZone: 'UTC',
    }).format(new Date(`${value.slice(0, 10)}T00:00:00Z`));
}

function retire(): void {
    router.delete(EquipmentItemController.destroy(props.equipmentItem.id), {
        preserveScroll: true,
        onStart: () => {
            retiring.value = true;
        },
        onSuccess: () => {
            retireOpen.value = false;
        },
        onError: () => {
            retireOpen.value = false;
        },
        onFinish: () => {
            retiring.value = false;
        },
    });
}

function reactivate(): void {
    router.post(
        EquipmentItemController.reactivate(props.equipmentItem.id),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                reactivating.value = true;
            },
            onFinish: () => {
                reactivating.value = false;
                reactivateOpen.value = false;
            },
        },
    );
}

onMounted(() => {
    if (window.matchMedia('(max-width: 767px)').matches) {
        changeView('listMonth');
    }

    syncTabFromHash();
    window.addEventListener('hashchange', syncTabFromHash);
    window.addEventListener('popstate', syncTabFromHash);
});

onBeforeUnmount(() => {
    window.removeEventListener('hashchange', syncTabFromHash);
    window.removeEventListener('popstate', syncTabFromHash);
});
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader :title="equipmentItem.name">
                <template #meta>
                    <p
                        class="text-primary font-mono text-sm font-semibold tracking-wider"
                    >
                        {{ equipmentItem.asset_tag }}
                    </p>
                    <p v-if="modelLabel" class="text-muted-foreground text-sm">
                        {{ modelLabel }}
                    </p>
                    <p
                        v-if="equipmentItem.is_external_rental"
                        class="text-kizai-mustard text-sm font-medium"
                    >
                        Location externe{{
                            equipmentItem.rental_due_back_on
                                ? ` · à rendre au loueur le ${formatRentalDay(equipmentItem.rental_due_back_on)}`
                                : ''
                        }}
                    </p>
                </template>
                <template #actions>
                    <ReportIssueDialog
                        v-if="
                            permissions.reportIssue &&
                            equipmentItem.lifecycle_status !== 'retired'
                        "
                        :equipment-item="equipmentItem"
                        :open-issues-count="maintenance?.open_issues_count"
                    />
                    <StartMaintenanceDialog
                        v-if="canStartMaintenance"
                        :equipment-item="equipmentItem"
                    />
                    <ReturnToServiceDialog
                        v-if="permissions.returnToService"
                        :equipment-item="equipmentItem"
                        :locations="serviceLocations ?? []"
                    />
                    <Button
                        v-if="permissions.printLabels"
                        as-child
                        variant="outline"
                    >
                        <a
                            :href="
                                QrLabelController.print({
                                    query: {
                                        equipment_item_ids: [equipmentItem.id],
                                    },
                                }).url
                            "
                            target="_blank"
                            rel="noopener"
                        >
                            <Printer data-icon="inline-start" />Imprimer
                            l’étiquette QR
                        </a>
                    </Button>
                    <UpdateConditionDialog
                        v-if="
                            permissions.updateCondition && !permissions.update
                        "
                        :equipment-item="equipmentItem"
                        :conditions="conditions ?? []"
                    />
                    <Button v-if="permissions.update" as-child>
                        <Link
                            :href="
                                EquipmentItemController.edit(equipmentItem.id)
                            "
                        >
                            <Pencil data-icon="inline-start" />Modifier
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <Alert v-if="errors.equipment" variant="destructive">
                <CircleAlert />
                <AlertTitle>Action impossible</AlertTitle>
                <AlertDescription>{{ errors.equipment }}</AlertDescription>
            </Alert>

            <section
                class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4"
            >
                <CatalogImage
                    :src="equipmentItem.image_url"
                    :alt="equipmentItem.name"
                    class="w-full max-w-72 self-start justify-self-center rounded-xl border shadow-sm lg:row-span-2"
                />
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm lg:col-span-2"
                >
                    <p
                        class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                    >
                        État actuel
                    </p>
                    <div class="mt-4 flex flex-wrap gap-2">
                        <StatusBadge :status="equipmentItem.lifecycle_status" />
                        <StatusBadge :status="equipmentItem.custody_status" />
                        <StatusBadge :status="equipmentItem.condition" />
                        <WarrantyBadge
                            :warranty-until="equipmentItem.warranty_until"
                        />
                    </div>
                </div>
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <p
                        class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                    >
                        Emplacement
                    </p>
                    <p class="mt-3 text-lg font-semibold">
                        {{
                            equipmentItem.current_location?.name ??
                            'Non attribué'
                        }}
                    </p>
                </div>
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <p
                        class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                    >
                        Kit physique
                    </p>
                    <p class="mt-3 text-lg font-semibold">
                        <Link
                            v-if="equipmentItem.kits?.[0]"
                            :href="KitController.show(equipmentItem.kits[0].id)"
                            class="hover:text-primary underline-offset-4 hover:underline"
                        >
                            {{ equipmentItem.kits[0].name }}
                        </Link>
                        <template v-else>Élément individuel</template>
                    </p>
                </div>
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <p
                        class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                    >
                        Âge
                    </p>
                    <p class="mt-3 text-lg font-semibold">
                        {{ equipmentAge ?? 'Non renseigné' }}
                    </p>
                    <p
                        v-if="acquisitionDateLabel"
                        class="text-muted-foreground mt-1 text-sm"
                    >
                        Acquis le {{ acquisitionDateLabel }}
                    </p>
                    <p v-else class="text-muted-foreground mt-1 text-sm">
                        Ajoutez une date d’acquisition.
                    </p>
                </div>
                <div
                    class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                >
                    <img
                        :src="qrCode"
                        :alt="`Code QR de ${equipmentItem.asset_tag}`"
                        class="size-28 rounded-md bg-white"
                    />
                </div>
            </section>

            <section
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
                aria-labelledby="identification-title"
            >
                <h2
                    id="identification-title"
                    class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                >
                    Identification
                </h2>
                <dl
                    class="mt-4 grid grid-cols-1 gap-x-6 gap-y-4 text-sm sm:grid-cols-2"
                >
                    <div>
                        <dt class="text-muted-foreground">Catégorie</dt>
                        <dd class="mt-1 font-medium">
                            {{
                                equipmentItem.category?.name ?? 'Sans catégorie'
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            Fabricant et modèle
                        </dt>
                        <dd class="mt-1 font-medium wrap-anywhere">
                            {{ modelLabel || 'Non renseigné' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Numéro de série</dt>
                        <dd
                            v-if="equipmentItem.serial_number"
                            class="mt-1 font-mono font-medium wrap-anywhere"
                        >
                            {{ equipmentItem.serial_number }}
                        </dd>
                        <dd v-else class="mt-1 font-medium">Non renseigné</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            Date d’acquisition
                        </dt>
                        <dd class="mt-1 font-medium">
                            <template v-if="acquisitionDateLabel">
                                {{ acquisitionDateLabel }}
                                <span
                                    v-if="equipmentAge"
                                    class="text-muted-foreground font-normal"
                                >
                                    · {{ equipmentAge }}
                                </span>
                            </template>
                            <template v-else>Non renseignée</template>
                        </dd>
                    </div>
                    <div v-for="detail in valueDetails" :key="detail.label">
                        <dt class="text-muted-foreground">
                            {{ detail.label }}
                        </dt>
                        <dd class="mt-1 font-medium wrap-anywhere">
                            {{ detail.value }}
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-muted-foreground">
                            Description et notes d’identification
                        </dt>
                        <dd
                            v-if="equipmentItem.description"
                            class="mt-1 wrap-anywhere whitespace-pre-line"
                        >
                            {{ equipmentItem.description }}
                        </dd>
                        <dd v-else class="text-muted-foreground mt-1">
                            Aucune description.
                        </dd>
                    </div>
                </dl>
            </section>

            <EquipmentMaintenanceSection
                v-if="maintenance"
                :equipment-item="equipmentItem"
                :maintenance="maintenance"
                :timezone="timezone"
            />

            <div class="grid grid-cols-1 gap-4">
                <div
                    class="bg-card overflow-x-auto rounded-xl border p-1 shadow-sm"
                >
                    <div
                        class="grid gap-1 sm:min-w-0"
                        :class="
                            equipmentTabs.length === 3
                                ? 'min-w-[34rem] grid-cols-3'
                                : equipmentTabs.length === 2
                                  ? 'grid-cols-2'
                                  : 'grid-cols-1'
                        "
                        role="tablist"
                        aria-label="Sections du matériel"
                        aria-orientation="horizontal"
                    >
                        <Button
                            as-child
                            size="sm"
                            :variant="
                                activeTab === 'calendar' ? 'outline' : 'ghost'
                            "
                        >
                            <a
                                id="calendar-tab"
                                href="#calendar"
                                role="tab"
                                aria-controls="calendar"
                                :aria-selected="activeTab === 'calendar'"
                                :tabindex="activeTab === 'calendar' ? 0 : -1"
                                @click="handleTabClick($event, 'calendar')"
                                @keydown="handleTabKeydown($event, 'calendar')"
                            >
                                <CalendarDays data-icon="inline-start" />
                                Calendrier
                            </a>
                        </Button>
                        <Button
                            v-if="canManage"
                            as-child
                            size="sm"
                            :variant="
                                activeTab === 'history' ? 'outline' : 'ghost'
                            "
                        >
                            <a
                                id="history-tab"
                                href="#history"
                                role="tab"
                                aria-controls="history"
                                :aria-selected="activeTab === 'history'"
                                :tabindex="activeTab === 'history' ? 0 : -1"
                                @click="handleTabClick($event, 'history')"
                                @keydown="handleTabKeydown($event, 'history')"
                            >
                                <History data-icon="inline-start" />Historique
                            </a>
                        </Button>
                        <Button
                            v-if="ledger !== null"
                            as-child
                            size="sm"
                            :variant="
                                activeTab === 'ledger' ? 'outline' : 'ghost'
                            "
                        >
                            <a
                                id="ledger-tab"
                                href="#ledger"
                                role="tab"
                                aria-controls="ledger"
                                :aria-selected="activeTab === 'ledger'"
                                :tabindex="activeTab === 'ledger' ? 0 : -1"
                                @click="handleTabClick($event, 'ledger')"
                                @keydown="handleTabKeydown($event, 'ledger')"
                            >
                                <ScrollText data-icon="inline-start" />Registre
                                complet
                            </a>
                        </Button>
                    </div>
                </div>

                <section
                    v-show="activeTab === 'calendar'"
                    id="calendar"
                    role="tabpanel"
                    aria-labelledby="calendar-tab"
                    tabindex="0"
                    class="admin-panel bg-card rounded-xl border p-3 shadow-sm sm:p-4 md:p-5"
                >
                    <div
                        class="flex flex-col justify-between gap-3 lg:flex-row lg:items-center"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <CalendarDays
                                    class="text-primary size-5"
                                    aria-hidden="true"
                                />
                                <h2 class="font-semibold">
                                    Calendrier des réservations
                                </h2>
                            </div>
                            <p class="text-muted-foreground mt-1 text-sm">
                                Périodes de réservation de cet élément. Les
                                heures sont affichées dans le fuseau
                                {{ timezone }}.
                            </p>
                        </div>

                        <div
                            class="flex flex-col gap-2 sm:flex-row sm:items-center"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <div class="flex items-center gap-1">
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        @click="moveMonth(-1)"
                                    >
                                        <ChevronLeft class="size-4" />
                                        <span class="sr-only">
                                            Mois précédent
                                        </span>
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        @click="moveMonth(1)"
                                    >
                                        <ChevronRight class="size-4" />
                                        <span class="sr-only">
                                            Mois suivant
                                        </span>
                                    </Button>
                                </div>
                                <h3
                                    class="min-w-0 flex-1 text-center text-base font-semibold tracking-tight sm:min-w-36"
                                >
                                    {{ calendarTitle }}
                                </h3>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    @click="goToToday"
                                >
                                    Aujourd’hui
                                </Button>
                            </div>

                            <div
                                class="bg-muted grid grid-cols-2 rounded-lg p-1"
                                role="group"
                                aria-label="Vue du calendrier"
                            >
                                <Button
                                    size="sm"
                                    :variant="
                                        calendarView === 'dayGridMonth'
                                            ? 'outline'
                                            : 'ghost'
                                    "
                                    :aria-pressed="
                                        calendarView === 'dayGridMonth'
                                    "
                                    @click="changeView('dayGridMonth')"
                                >
                                    <CalendarDays data-icon="inline-start" />
                                    Mois
                                </Button>
                                <Button
                                    size="sm"
                                    :variant="
                                        calendarView === 'listMonth'
                                            ? 'outline'
                                            : 'ghost'
                                    "
                                    :aria-pressed="calendarView === 'listMonth'"
                                    @click="changeView('listMonth')"
                                >
                                    <List data-icon="inline-start" />Agenda
                                </Button>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4">
                        <FullCalendar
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
                                            <p class="truncate font-semibold">
                                                {{ arg.event.title }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-xs font-medium opacity-75"
                                            >
                                                {{ arg.timeText }} ·
                                                {{
                                                    reservationItemLabels[
                                                        String(
                                                            arg.event
                                                                .extendedProps
                                                                .itemStatus,
                                                        )
                                                    ] ??
                                                    arg.event.extendedProps
                                                        .itemStatus
                                                }}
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
                                    >
                                        {{ arg.event.title }}
                                    </span>
                                </div>
                            </template>
                        </FullCalendar>
                    </div>
                </section>

                <div
                    v-if="canManage"
                    v-show="activeTab === 'history'"
                    id="history"
                    class="grid gap-4"
                    role="tabpanel"
                    aria-labelledby="history-tab"
                    tabindex="0"
                >
                    <section
                        v-if="equipmentItem.reservation_items?.length"
                        class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                    >
                        <h2 class="font-semibold">
                            Historique des réservations
                        </h2>
                        <div class="mt-4 divide-y">
                            <template
                                v-for="line in equipmentItem.reservation_items"
                                :key="line.id"
                            >
                                <Link
                                    v-if="line.reservation"
                                    :href="reservationShow(line.reservation.id)"
                                    class="hover:text-primary flex items-center justify-between gap-3 py-3"
                                >
                                    <span class="font-medium">
                                        {{ line.reservation.title }}
                                    </span>
                                    <StatusBadge :status="line.status" />
                                </Link>
                                <div
                                    v-else
                                    class="flex items-center justify-between gap-3 py-3"
                                >
                                    <span class="font-medium">
                                        Réservation
                                    </span>
                                    <StatusBadge :status="line.status" />
                                </div>
                            </template>
                        </div>
                    </section>

                    <section
                        v-if="equipmentItem.issues?.length"
                        class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <h2 class="font-semibold">Incidents du matériel</h2>
                            <Button
                                v-if="permissions.viewIssues"
                                as-child
                                variant="outline"
                                size="sm"
                            >
                                <Link :href="issuesIndex()">
                                    Ouvrir la file
                                </Link>
                            </Button>
                        </div>
                        <div class="mt-4 divide-y">
                            <div
                                v-for="issue in equipmentItem.issues"
                                :key="issue.id"
                                class="py-3"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <StatusBadge :value="issue.type" />
                                    <StatusBadge :value="issue.status" />
                                </div>
                                <p class="mt-2 text-sm">
                                    {{ issue.description }}
                                </p>
                                <p
                                    v-if="issue.reservation"
                                    class="text-muted-foreground mt-1 text-xs"
                                >
                                    {{ issue.reservation.title }}
                                </p>
                            </div>
                        </div>
                    </section>

                    <section
                        v-if="
                            !equipmentItem.reservation_items?.length &&
                            !equipmentItem.issues?.length
                        "
                        class="admin-panel bg-card rounded-xl border p-5 shadow-sm md:p-6"
                    >
                        <p class="text-muted-foreground text-sm">
                            Aucun historique pour ce matériel pour le moment.
                        </p>
                    </section>
                </div>

                <section
                    v-if="ledger !== null"
                    v-show="activeTab === 'ledger'"
                    id="ledger"
                    role="tabpanel"
                    aria-labelledby="ledger-tab"
                    tabindex="0"
                >
                    <EquipmentLedgerPanel
                        :equipment-item="equipmentItem"
                        :entries="ledger"
                        :can-export="permissions.exportLedger"
                        :timezone="timezone"
                    />
                </section>
            </div>

            <section
                v-if="
                    permissions.retire &&
                    equipmentItem.lifecycle_status !== 'retired'
                "
                class="grid justify-items-end gap-3"
                aria-label="Retrait du service"
            >
                <Alert v-if="retirementBlockers.length" class="w-full">
                    <CircleAlert />
                    <AlertTitle>
                        Retrait impossible : ce matériel est encore réservé
                    </AlertTitle>
                    <AlertDescription>
                        <p>
                            Retirez-le de ces réservations ou annulez-les avant
                            de le retirer du service.
                        </p>
                        <ul class="mt-2 grid gap-1">
                            <li
                                v-for="blocker in retirementBlockers"
                                :key="blocker.id"
                            >
                                <Link
                                    :href="reservationShow(blocker.id)"
                                    class="text-primary inline-flex min-h-11 items-center font-medium underline-offset-4 hover:underline sm:min-h-0"
                                >
                                    {{ blocker.title }}
                                </Link>
                                <span class="text-muted-foreground">
                                    · {{ blockerPeriod(blocker) }}
                                </span>
                            </li>
                        </ul>
                    </AlertDescription>
                </Alert>
                <ConfirmationAction
                    v-else
                    v-model:open="retireOpen"
                    :title="
                        equipmentItem.is_external_rental
                            ? 'Marquer ce matériel comme rendu au loueur ?'
                            : 'Retirer ce matériel du service ?'
                    "
                    :description="`${equipmentItem.name} ne sera plus disponible à la réservation${equipmentItem.kits?.[0] ? ` et sortira du kit « ${equipmentItem.kits[0].name} »` : ''}. Il disparaît du catalogue, son historique sera conservé et il pourra être réactivé.`"
                    :confirm-label="
                        equipmentItem.is_external_rental
                            ? 'Rendu au loueur'
                            : 'Retirer du service'
                    "
                    pending-label="Retrait…"
                    :processing="retiring"
                    @confirm="retire"
                >
                    <template #trigger>
                        <Button type="button" variant="destructive">
                            <Trash2 data-icon="inline-start" />{{
                                equipmentItem.is_external_rental
                                    ? 'Rendu au loueur'
                                    : 'Retirer le matériel du service'
                            }}
                        </Button>
                    </template>
                </ConfirmationAction>
            </section>

            <div v-if="permissions.reactivate" class="flex justify-end">
                <ConfirmationAction
                    v-model:open="reactivateOpen"
                    title="Réactiver ce matériel ?"
                    :description="`${equipmentItem.name} redeviendra actif et réservable, comme élément individuel.`"
                    confirm-label="Réactiver"
                    pending-label="Réactivation…"
                    confirm-variant="default"
                    :processing="reactivating"
                    @confirm="reactivate"
                >
                    <template #trigger>
                        <Button type="button" variant="outline">
                            <RotateCcw data-icon="inline-start" />Réactiver le
                            matériel
                        </Button>
                    </template>
                </ConfirmationAction>
            </div>
        </main>
    </div>
</template>
