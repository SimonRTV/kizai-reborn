<script setup lang="ts">
import { Form, Link, setLayoutProps, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarClock,
    Check,
    CheckCircle2,
    ClipboardCheck,
    Clapperboard,
    Download,
    FileText,
    History,
    ListChecks,
    PackageCheck,
    Pencil,
    Repeat2,
    ShieldCheck,
    Truck,
    Undo2,
    X,
} from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import { computed, nextTick, onMounted, ref, watchEffect } from 'vue';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import { show as productionShow } from '@/actions/App/Http/Controllers/ProductionController';
import {
    reservation as manifestExport,
    reservationPdf as manifestPdfExport,
} from '@/actions/App/Http/Controllers/ProductionManifestController';
import {
    approve,
    reject,
} from '@/actions/App/Http/Controllers/ReservationApprovalController';
import {
    create,
    destroy,
    edit,
    index,
    show as reservationShow,
} from '@/actions/App/Http/Controllers/ReservationController';
import { show as packingShow } from '@/actions/App/Http/Controllers/ReservationPackingController';
import { show as vehicleShow } from '@/actions/App/Http/Controllers/VehicleController';
import { ConfirmationAction, PageHeader } from '@/components/application';
import ConditionReportHistory from '@/components/condition-reports/ConditionReportHistory.vue';
import InputError from '@/components/InputError.vue';
import ReportIssueDialog from '@/components/issues/ReportIssueDialog.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { productionLabel } from '@/components/productions/productionLabels';
import ReservationExtendDialog from '@/components/reservations/ReservationExtendDialog.vue';
import ReservationHandoverPanel from '@/components/reservations/ReservationHandoverPanel.vue';
import ReservationInspectionPanel from '@/components/reservations/ReservationInspectionPanel.vue';
import ReservationReturnPanel from '@/components/reservations/ReservationReturnPanel.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { leftOutReasonLabel } from '@/components/vehicles/vehicleLabels';
import type { LocationOption, ReservationDetail } from '@/types';

const props = defineProps<{
    reservation: ReservationDetail;
    locations: LocationOption[];
    returnEquipmentId: string | null;
    permissions: {
        update: boolean;
        /** Server rule: managers, or the requester/responsible while nothing has been issued. */
        cancel: boolean;
        approve: boolean;
        checkout: boolean;
        pack: boolean;
        return: boolean;
        acceptReturn: boolean;
        repeat: boolean;
        /** Requester, responsible person or manager, while the reservation is approved or checked out. */
        extend?: boolean;
        /** Managers may extend over a conflict with a reason. */
        overrideConflicts?: boolean;
        viewProduction: boolean;
        viewVehicle?: boolean;
    };
    /** Replacement value of the manifest, for station managers only. */
    totals: {
        replacement_value_cents: number;
        without_value: number;
        currency: string;
    } | null;
    timezone: string;
}>();

watchEffect(() => {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Réservations', href: index() },
            {
                title: props.reservation.title,
                href: reservationShow(props.reservation),
            },
        ],
    });
});

const handoffLabels: Record<string, string> = {
    manager: 'Remise par un responsable',
    self_service: 'Libre-service',
};

const hasItemWithStatus = (status: string): boolean =>
    props.reservation.items.some((item) => item.status === status);

const canPrepare = computed(
    () =>
        props.permissions.pack &&
        ['approved', 'checked_out'].includes(props.reservation.status) &&
        hasItemWithStatus('reserved'),
);
const showsHandover = computed(
    () =>
        props.permissions.checkout &&
        ['approved', 'checked_out'].includes(props.reservation.status) &&
        hasItemWithStatus('reserved'),
);
const showsReturn = computed(
    () =>
        props.permissions.return &&
        ['checked_out', 'return_pending'].includes(props.reservation.status) &&
        hasItemWithStatus('issued'),
);
const showsInspection = computed(
    () =>
        props.permissions.acceptReturn && hasItemWithStatus('return_reported'),
);
const reservationTabs = computed(() =>
    [
        {
            value: 'manifest',
            label: 'Manifeste',
            icon: ListChecks,
            visible: true,
        },
        {
            value: 'handover',
            label: 'Remise',
            icon: ShieldCheck,
            visible: showsHandover.value,
        },
        {
            value: 'return-report',
            label: 'Retour',
            icon: Undo2,
            visible: showsReturn.value,
        },
        {
            value: 'inspection',
            label: 'Inspection',
            icon: ClipboardCheck,
            visible: showsInspection.value,
        },
        {
            value: 'reports',
            label: 'Constats',
            icon: History,
            visible: !!props.reservation.condition_reports?.length,
        },
    ].filter((tab) => tab.visible),
);

const selectedTab = ref('');
const activeTab = computed(() => {
    if (reservationTabs.value.some((tab) => tab.value === selectedTab.value)) {
        return selectedTab.value;
    }
    if (showsReturn.value) {
        return 'return-report';
    }
    return showsInspection.value ? 'inspection' : 'manifest';
});

function selectTab(value: string | number): void {
    if (activeTab.value === value) {
        return;
    }

    selectedTab.value = String(value);
    window.history.replaceState(window.history.state, '', `#${value}`);

    const tabs = document.getElementById('reservation-tabs');
    if (tabs && tabs.getBoundingClientRect().top < 0) {
        tabs.scrollIntoView();
    }
}

async function openLinkedTab(): Promise<void> {
    const hash = window.location.hash.slice(1);
    selectedTab.value = hash;
    if (hash && activeTab.value === hash) {
        await nextTick();
        document.getElementById(hash)?.scrollIntoView();
    }
}

onMounted(openLinkedTab);
useEventListener('hashchange', openLinkedTab);

const canCancel = computed(() => props.permissions.cancel);
/** Crews report a fault on the equipment they have in hand, without leaving the reservation. */
const page = usePage();
const canReportIssues = computed(() =>
    Boolean(page.props.auth.can.reportIssues),
);
const totalReplacementValue = computed(() =>
    props.totals
        ? new Intl.NumberFormat('fr-CH', {
              style: 'currency',
              currency: props.totals.currency,
          }).format(props.totals.replacement_value_cents / 100)
        : null,
);
const conflicts = computed(() => props.reservation.potential_conflicts ?? []);
/** Fitted items the van(s) leave without; only their tag, name, a generic reason and the expected return. */
const leftOutFittedItems = computed(
    () => props.reservation.left_out_fitted_items ?? [],
);
/** Once handed over, the warning tells what the van left without. */
const vanHasLeft = computed(() =>
    ['checked_out', 'return_pending', 'completed'].includes(
        props.reservation.status,
    ),
);
/** Fitted items left out of the booking that could travel again: saving or approving the reservation books them. */
const fittedItemsAvailableAgain = computed(
    () => props.reservation.fitted_items_available_again ?? [],
);
const hasClosingReason = computed(
    () =>
        Boolean(props.reservation.rejection_reason) ||
        Boolean(props.reservation.cancellation_reason),
);

const extendOpen = ref(false);
/**
 * Equipment still out after the booked end. A pending return (everything reported, waiting for the inspection)
 * has nothing left to report or extend, so only checked-out reservations show the banner.
 */
const isOverdue = computed(
    () =>
        props.reservation.status === 'checked_out' &&
        new Date(props.reservation.ends_at).getTime() < Date.now(),
);
const cancelOpen = ref(false);
const cancelForm = useForm({ reason: '' });

function cancelReservation(): void {
    cancelForm.submit(destroy(props.reservation), {
        preserveScroll: true,
        onSuccess: () => {
            cancelOpen.value = false;
            cancelForm.reset();
        },
    });
}

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: props.timezone,
    }).format(new Date(value));
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader
                :title="reservation.title"
                :description="`${reservation.destination} · ${reservation.responsible_user?.name ?? 'Non attribué'}`"
            >
                <template #badge>
                    <StatusBadge :value="reservation.status" />
                </template>
                <template #actions>
                    <Button
                        v-if="permissions.repeat"
                        as-child
                        variant="outline"
                    >
                        <Link
                            :href="create({ query: { copy: reservation.id } })"
                        >
                            <Repeat2 data-icon="inline-start" />Réserver à
                            nouveau
                        </Link>
                    </Button>
                    <Button
                        v-if="permissions.extend"
                        type="button"
                        variant="outline"
                        @click="extendOpen = true"
                    >
                        <CalendarClock data-icon="inline-start" />Prolonger
                    </Button>
                    <Button
                        v-if="permissions.update"
                        as-child
                        variant="outline"
                    >
                        <Link :href="edit(reservation)">
                            <Pencil data-icon="inline-start" />Modifier
                        </Link>
                    </Button>
                    <Button
                        v-if="canPrepare"
                        as-child
                        :variant="
                            showsHandover || showsReturn || showsInspection
                                ? 'outline'
                                : 'default'
                        "
                    >
                        <Link :href="packingShow(reservation)">
                            <PackageCheck data-icon="inline-start" />{{
                                reservation.vehicle
                                    ? 'Contrôler le chargement'
                                    : 'Préparer la remise'
                            }}
                        </Link>
                    </Button>
                    <Button
                        v-if="showsInspection"
                        as-child
                        :variant="
                            showsHandover || showsReturn ? 'outline' : 'default'
                        "
                    >
                        <a href="#inspection">
                            <ClipboardCheck data-icon="inline-start" />Inspecter
                            le retour
                        </a>
                    </Button>
                    <Button
                        v-if="showsReturn"
                        as-child
                        :variant="showsHandover ? 'outline' : 'default'"
                    >
                        <a href="#return-report">
                            <Undo2 data-icon="inline-start" />Enregistrer le
                            retour
                        </a>
                    </Button>
                    <Button v-if="showsHandover" as-child>
                        <a href="#handover">
                            <ShieldCheck data-icon="inline-start" />Remettre le
                            matériel
                        </a>
                    </Button>
                </template>
            </PageHeader>

            <ReservationExtendDialog
                v-if="permissions.extend"
                v-model:open="extendOpen"
                :reservation="reservation"
                :timezone="timezone"
                :can-override="permissions.overrideConflicts ?? false"
            />

            <section
                v-if="isOverdue"
                class="border-kizai-terracotta/30 bg-kizai-terracotta/5 flex flex-col gap-3 rounded-xl border p-5 sm:flex-row sm:items-center sm:justify-between"
                role="status"
            >
                <div class="flex items-start gap-3">
                    <AlertTriangle
                        class="text-kizai-terracotta mt-0.5 size-5 shrink-0"
                        aria-hidden="true"
                    />
                    <div>
                        <h2 class="font-semibold">Retour en retard</h2>
                        <p class="mt-1 text-sm">
                            Le matériel devait revenir le
                            {{ formatDate(reservation.ends_at) }}.
                            {{
                                permissions.extend
                                    ? 'Le tournage continue ? Prolongez la réservation pour que le planning reste juste ; sinon signalez le retour.'
                                    : 'Signalez le retour dès que possible ou demandez une prolongation à un responsable.'
                            }}
                        </p>
                    </div>
                </div>
                <Button
                    v-if="permissions.extend"
                    type="button"
                    variant="outline"
                    class="shrink-0"
                    @click="extendOpen = true"
                >
                    <CalendarClock data-icon="inline-start" />Prolonger
                </Button>
            </section>

            <section
                class="bg-card grid grid-cols-1 gap-4 rounded-xl border p-5 shadow-sm sm:grid-cols-2 lg:grid-cols-4"
            >
                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Période
                    </p>
                    <p class="mt-2 text-sm font-medium">
                        {{ formatDate(reservation.starts_at) }}
                    </p>
                    <p class="text-muted-foreground text-sm">
                        au {{ formatDate(reservation.ends_at) }}
                    </p>
                </div>
                <div>
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Remise
                    </p>
                    <p class="mt-2 text-sm font-medium">
                        {{
                            handoffLabels[reservation.handoff_mode] ??
                            reservation.handoff_mode
                        }}
                    </p>
                </div>
                <div class="sm:col-span-2">
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Objet
                    </p>
                    <p class="mt-2 text-sm whitespace-pre-line">
                        {{ reservation.purpose }}
                    </p>
                </div>
                <div
                    v-if="reservation.production"
                    class="border-t pt-4 sm:col-span-2"
                >
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Production
                    </p>
                    <Link
                        v-if="permissions.viewProduction"
                        :href="productionShow(reservation.production.id)"
                        class="text-primary mt-2 inline-flex min-h-11 items-center gap-2 text-sm font-medium hover:underline"
                    >
                        <Clapperboard class="size-4" aria-hidden="true" />{{
                            productionLabel(reservation.production)
                        }}
                    </Link>
                    <p
                        v-else
                        class="mt-2 inline-flex items-center gap-2 text-sm font-medium"
                    >
                        <Clapperboard class="size-4" aria-hidden="true" />{{
                            productionLabel(reservation.production)
                        }}
                    </p>
                </div>
                <div
                    v-if="reservation.vehicle"
                    class="border-t pt-4 sm:col-span-2"
                >
                    <p
                        class="text-muted-foreground text-xs font-semibold tracking-wide uppercase"
                    >
                        Véhicule
                    </p>
                    <Link
                        v-if="permissions.viewVehicle"
                        :href="vehicleShow(reservation.vehicle.id)"
                        class="text-primary mt-1 inline-flex min-h-11 items-center gap-2 text-sm font-medium underline-offset-4 hover:underline"
                    >
                        <Truck class="size-4" aria-hidden="true" />{{
                            reservation.vehicle.equipment_item?.name ??
                            'Véhicule'
                        }}
                        · {{ reservation.vehicle.plate }}
                    </Link>
                    <p
                        v-else
                        class="mt-2 inline-flex items-center gap-2 text-sm font-medium"
                    >
                        <Truck class="size-4" aria-hidden="true" />{{
                            reservation.vehicle.equipment_item?.name ??
                            'Véhicule'
                        }}
                        · {{ reservation.vehicle.plate }}
                    </p>
                </div>
            </section>

            <section
                v-if="leftOutFittedItems.length"
                class="border-kizai-mustard/50 bg-kizai-pale-mustard/15 flex items-start gap-3 rounded-xl border p-5"
                role="status"
                aria-labelledby="left-out-title"
            >
                <AlertTriangle
                    class="text-kizai-mustard mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div class="min-w-0">
                    <h2 id="left-out-title" class="font-semibold">
                        {{
                            vanHasLeft
                                ? 'Le véhicule est parti sans :'
                                : 'Le véhicule part sans :'
                        }}
                    </h2>
                    <ul class="mt-2 grid gap-1 text-sm">
                        <li
                            v-for="item in leftOutFittedItems"
                            :key="item.equipment_item_id"
                            class="wrap-anywhere"
                        >
                            <span class="text-primary font-mono text-xs">{{
                                item.asset_tag
                            }}</span>
                            · {{ item.name }} — {{ leftOutReasonLabel(item)
                            }}<template v-if="item.vehicle_plate">
                                · {{ item.vehicle_plate }}</template
                            >
                        </li>
                    </ul>
                    <p class="text-muted-foreground mt-2 text-xs">
                        {{
                            vanHasLeft
                                ? 'Ces équipements installés étaient indisponibles : ils sont restés au dépôt.'
                                : 'Ces équipements installés sont indisponibles : ils restent au dépôt et le véhicule part sans eux.'
                        }}
                    </p>
                </div>
            </section>

            <section
                v-if="fittedItemsAvailableAgain.length"
                class="border-kizai-jade/40 bg-kizai-soft-jade/15 flex items-start gap-3 rounded-xl border p-5"
                role="status"
                aria-labelledby="available-again-title"
            >
                <AlertTriangle
                    class="text-kizai-jade mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div class="min-w-0">
                    <h2 id="available-again-title" class="font-semibold">
                        De nouveau disponible pour le véhicule :
                    </h2>
                    <ul class="mt-2 grid gap-1 text-sm">
                        <li
                            v-for="item in fittedItemsAvailableAgain"
                            :key="item.equipment_item_id"
                            class="wrap-anywhere"
                        >
                            <span class="text-primary font-mono text-xs">{{
                                item.asset_tag
                            }}</span>
                            · {{ item.name
                            }}<template v-if="item.vehicle_plate">
                                · {{ item.vehicle_plate }}</template
                            >
                        </li>
                    </ul>
                    <p class="text-muted-foreground mt-2 text-xs">
                        Laissés hors de la réservation lors de son
                        enregistrement, ils peuvent de nouveau partir :
                        l’approbation ou une nouvelle modification de la
                        réservation les ajoute au véhicule avant la remise.
                    </p>
                </div>
            </section>

            <section
                class="overflow-hidden rounded-xl border shadow-sm"
                :class="
                    conflicts.length
                        ? 'border-kizai-terracotta/30 bg-kizai-terracotta/5'
                        : 'bg-card'
                "
            >
                <div class="flex items-start justify-between gap-4 p-5">
                    <div class="flex items-start gap-3">
                        <span
                            class="flex size-10 shrink-0 items-center justify-center rounded-lg"
                            :class="
                                conflicts.length
                                    ? 'bg-kizai-terracotta/10 text-kizai-terracotta'
                                    : 'bg-kizai-soft-jade/25 text-kizai-deep-jade'
                            "
                        >
                            <AlertTriangle
                                v-if="conflicts.length"
                                class="size-5"
                            />
                            <Check v-else class="size-5" />
                        </span>
                        <div>
                            <h2 class="font-semibold">Conflits potentiels</h2>
                            <p class="text-muted-foreground mt-1 text-xs">
                                Réservations actives utilisant le même matériel
                                sur une période qui se chevauche.
                            </p>
                        </div>
                    </div>
                    <span
                        v-if="conflicts.length"
                        class="bg-kizai-terracotta/10 text-kizai-terracotta rounded-full px-2.5 py-1 text-xs font-semibold"
                    >
                        {{ conflicts.length }} conflit(s)
                    </span>
                </div>
                <div
                    v-if="conflicts.length"
                    class="grid grid-cols-1 gap-3 border-t p-4 md:grid-cols-2 md:p-5"
                >
                    <article
                        v-for="conflict in conflicts"
                        :key="conflict.id"
                        class="bg-card grid gap-3 rounded-lg border p-4"
                    >
                        <div
                            class="flex flex-wrap items-start justify-between gap-2"
                        >
                            <div class="min-w-0">
                                <Link
                                    v-if="conflict.can_view_details"
                                    :href="reservationShow(conflict.id)"
                                    class="hover:text-primary block truncate font-medium"
                                >
                                    {{ conflict.title }}
                                </Link>
                                <p v-else class="truncate font-medium">
                                    {{ conflict.title }}
                                </p>
                                <p class="text-muted-foreground mt-1 text-xs">
                                    {{ conflict.responsible_user.name }}
                                </p>
                                <a
                                    v-if="conflict.responsible_user.email"
                                    :href="`mailto:${conflict.responsible_user.email}`"
                                    class="text-primary mt-1 block text-xs hover:underline"
                                >
                                    {{ conflict.responsible_user.email }}
                                </a>
                            </div>
                            <StatusBadge :value="conflict.status" />
                        </div>
                        <p class="text-muted-foreground text-xs tabular-nums">
                            {{ formatDate(conflict.starts_at) }} –
                            {{ formatDate(conflict.ends_at) }}
                        </p>
                        <div class="flex flex-wrap gap-1.5">
                            <span
                                v-for="item in conflict.equipment"
                                :key="item.id"
                                class="bg-kizai-terracotta/10 text-kizai-terracotta rounded-full px-2 py-1 font-mono text-[0.6875rem] font-semibold"
                            >
                                {{ item.asset_tag }}
                            </span>
                        </div>
                    </article>
                </div>
                <p v-else class="text-muted-foreground border-t p-5 text-sm">
                    Aucun conflit actif détecté pour cette période.
                </p>
            </section>

            <section
                v-if="hasClosingReason || reservation.conflict_override_reason"
                class="grid gap-4 rounded-xl border p-5"
                :class="
                    hasClosingReason
                        ? 'border-kizai-terracotta/30 bg-kizai-terracotta/5'
                        : 'border-kizai-mustard/30 bg-kizai-mustard/5'
                "
            >
                <div class="flex items-start gap-3">
                    <AlertTriangle
                        class="mt-0.5 size-5 shrink-0"
                        :class="
                            hasClosingReason
                                ? 'text-kizai-terracotta'
                                : 'text-kizai-mustard'
                        "
                    />
                    <div>
                        <h2 class="font-semibold">
                            {{
                                reservation.rejection_reason
                                    ? 'Réservation refusée'
                                    : reservation.cancellation_reason
                                      ? 'Réservation annulée'
                                      : 'Conflit accepté avec dérogation'
                            }}
                        </h2>
                        <p class="mt-1 text-sm whitespace-pre-line">
                            {{
                                reservation.rejection_reason ??
                                reservation.cancellation_reason ??
                                reservation.conflict_override_reason
                            }}
                        </p>
                        <p
                            v-if="
                                reservation.conflict_override_reason &&
                                reservation.approved_by
                            "
                            class="text-muted-foreground mt-2 text-xs"
                        >
                            Dérogation validée par
                            {{ reservation.approved_by.name }}.
                        </p>
                    </div>
                </div>
            </section>

            <TabsRoot
                id="reservation-tabs"
                :model-value="activeTab"
                :unmount-on-hide="false"
                class="grid min-w-0 grid-cols-1 gap-4"
                @update:model-value="selectTab"
            >
                <TabsList
                    v-if="reservationTabs.length > 1"
                    aria-label="Sections de la réservation"
                    class="bg-card sticky top-0 z-20 flex flex-wrap gap-1 rounded-xl border p-1 shadow-sm"
                >
                    <TabsTrigger
                        v-for="tab in reservationTabs"
                        :key="tab.value"
                        :value="tab.value"
                        class="text-muted-foreground hover:bg-muted focus-visible:ring-ring data-[state=active]:bg-primary data-[state=active]:text-primary-foreground flex min-h-10 flex-1 cursor-pointer items-center justify-center gap-2 rounded-lg px-2 text-sm font-medium focus-visible:ring-2"
                    >
                        <component
                            :is="tab.icon"
                            aria-hidden="true"
                            class="hidden size-4 sm:block"
                        />
                        {{ tab.label }}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="manifest">
                    <section
                        id="manifest"
                        class="bg-card scroll-mt-24 overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div
                            class="flex flex-wrap items-start justify-between gap-3 border-b p-5"
                        >
                            <div class="min-w-0">
                                <h2 class="font-semibold">
                                    Manifeste du matériel
                                </h2>
                                <p class="text-muted-foreground mt-1 text-xs">
                                    Chaque ligne conserve son propre état de
                                    garde, y compris lors des remises
                                    partielles.
                                </p>
                                <p v-if="totals" class="mt-2 text-sm">
                                    Valeur de remplacement :
                                    <strong>{{ totalReplacementValue }}</strong>
                                    <span
                                        v-if="totals.without_value"
                                        class="text-muted-foreground text-xs"
                                    >
                                        ({{ totals.without_value }} élément(s)
                                        sans valeur renseignée)
                                    </span>
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <Button as-child variant="outline" size="sm">
                                    <a
                                        :href="
                                            manifestPdfExport.url(
                                                reservation.id,
                                            )
                                        "
                                    >
                                        <FileText
                                            data-icon="inline-start"
                                        />Exporter le manifeste (PDF)
                                    </a>
                                </Button>
                                <Button as-child variant="outline" size="sm">
                                    <a
                                        :href="
                                            manifestExport.url(reservation.id)
                                        "
                                    >
                                        <Download
                                            data-icon="inline-start"
                                        />Exporter le manifeste (CSV)
                                    </a>
                                </Button>
                            </div>
                        </div>
                        <div class="divide-y">
                            <div
                                v-for="item in reservation.items"
                                :key="item.id"
                                class="flex items-center justify-between gap-3 p-4"
                            >
                                <Link
                                    :href="equipmentShow(item.equipment_item)"
                                    class="min-w-0"
                                >
                                    <p
                                        class="text-primary font-mono text-xs font-semibold"
                                    >
                                        {{ item.equipment_item.asset_tag }}
                                    </p>
                                    <p class="truncate font-medium">
                                        {{ item.equipment_item.name }}
                                    </p>
                                    <p class="text-muted-foreground text-xs">
                                        {{
                                            item.source_kit_name ??
                                            item.equipment_item.category
                                                ?.name ??
                                            'Élément individuel'
                                        }}
                                        ·
                                        {{
                                            item.equipment_item.current_location
                                                ?.name ?? 'Aucun emplacement'
                                        }}
                                    </p>
                                    <p
                                        v-if="
                                            item.status === 'not_issued' &&
                                            item.not_issued_reason
                                        "
                                        class="text-kizai-terracotta mt-1 text-xs whitespace-pre-line"
                                    >
                                        Non remis : {{ item.not_issued_reason }}
                                    </p>
                                </Link>
                                <div
                                    class="flex shrink-0 flex-col items-end gap-1"
                                >
                                    <StatusBadge :value="item.status" />
                                    <span
                                        v-if="item.prepared_at"
                                        class="text-primary flex items-center gap-1 text-[11px]"
                                    >
                                        <CheckCircle2 class="size-3.5" />Préparé
                                    </span>
                                    <ReportIssueDialog
                                        v-if="
                                            canReportIssues &&
                                            item.status === 'issued'
                                        "
                                        :equipment-item="item.equipment_item"
                                        size="sm"
                                        variant="outline"
                                    />
                                </div>
                            </div>
                        </div>
                    </section>
                </TabsContent>
                <TabsContent v-if="showsHandover" value="handover">
                    <ReservationHandoverPanel
                        id="handover"
                        class="scroll-mt-24"
                        :reservation="reservation"
                        :locations="locations"
                        :timezone="timezone"
                    />
                </TabsContent>
                <TabsContent v-if="showsReturn" value="return-report">
                    <ReservationReturnPanel
                        class="scroll-mt-24"
                        :key="reservation.id"
                        :active="activeTab === 'return-report'"
                        :initial-equipment-id="returnEquipmentId"
                        :reservation="reservation"
                        :locations="locations"
                        :timezone="timezone"
                    />
                </TabsContent>
                <TabsContent v-if="showsInspection" value="inspection">
                    <ReservationInspectionPanel
                        id="inspection"
                        class="scroll-mt-24"
                        :reservation="reservation"
                        :locations="locations"
                        :timezone="timezone"
                    />
                </TabsContent>
                <TabsContent
                    v-if="reservation.condition_reports?.length"
                    value="reports"
                >
                    <section
                        id="reports"
                        class="bg-card scroll-mt-24 overflow-hidden rounded-xl border shadow-sm"
                    >
                        <div class="border-b p-5">
                            <h2 class="font-semibold">Constats d’état</h2>
                            <p class="text-muted-foreground mt-1 text-xs">
                                État, notes et preuves enregistrés à chaque
                                remise, retour et inspection.
                            </p>
                        </div>
                        <div class="p-4 md:p-5">
                            <ConditionReportHistory
                                :reports="reservation.condition_reports"
                                :timezone="timezone"
                            />
                        </div>
                    </section>
                </TabsContent>
            </TabsRoot>

            <section
                v-if="permissions.approve && reservation.status === 'requested'"
                class="border-primary/25 bg-primary/5 grid grid-cols-1 gap-4 rounded-xl border p-5 md:grid-cols-2"
            >
                <Form
                    v-bind="approve.form(reservation)"
                    #default="{ errors, processing }"
                    class="grid min-w-0 grid-cols-1 gap-3"
                >
                    <h2 class="font-semibold">Approuver la réservation</h2>
                    <Input
                        name="conflict_override_reason"
                        aria-label="Motif de dérogation"
                        placeholder="Motif de dérogation uniquement si des conflits sont signalés"
                    />
                    <InputError
                        :message="
                            errors.conflict_override_reason ??
                            errors.reservation
                        "
                    />
                    <Button
                        type="submit"
                        class="h-auto whitespace-normal"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        <Check v-else class="size-4" />Approuver et bloquer la
                        disponibilité
                    </Button>
                </Form>
                <Form
                    v-bind="reject.form(reservation)"
                    #default="{ errors, processing }"
                    class="grid min-w-0 grid-cols-1 gap-3"
                >
                    <h2 class="font-semibold">Refuser la demande</h2>
                    <Input
                        name="reason"
                        required
                        aria-label="Motif du refus"
                        placeholder="Motif du refus"
                    />
                    <InputError
                        :message="errors.reason ?? errors.reservation"
                    />
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        <X v-else class="size-4" />Refuser la demande
                    </Button>
                </Form>
            </section>

            <section v-if="canCancel" class="border-t pt-4">
                <ConfirmationAction
                    v-model:open="cancelOpen"
                    title="Annuler cette réservation ?"
                    description="Son historique restera dans le registre. Indiquez le motif de l’annulation avant de confirmer."
                    confirm-label="Confirmer l’annulation"
                    pending-label="Annulation…"
                    cancel-label="Retour"
                    :processing="cancelForm.processing"
                    @confirm="cancelReservation"
                >
                    <template #trigger>
                        <Button type="button" variant="outline">
                            Annuler la réservation
                        </Button>
                    </template>
                    <template #details>
                        <div class="grid gap-2">
                            <Label for="cancellation-reason">
                                Motif de l’annulation
                            </Label>
                            <Input
                                id="cancellation-reason"
                                v-model="cancelForm.reason"
                                name="reason"
                                required
                                placeholder="Expliquez pourquoi la réservation est annulée"
                            />
                            <InputError
                                :message="
                                    cancelForm.errors.reason ??
                                    (
                                        cancelForm.errors as Record<
                                            string,
                                            string
                                        >
                                    ).reservation
                                "
                            />
                        </div>
                    </template>
                </ConfirmationAction>
            </section>
        </main>
    </div>
</template>
