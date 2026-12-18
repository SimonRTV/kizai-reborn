<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    CalendarClock,
    CircleCheck,
    ClipboardList,
    History,
    Hourglass,
    Power,
    PowerOff,
    Trash2,
    TriangleAlert,
    Wrench,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { index as issuesIndex } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import MaintenanceController from '@/actions/App/Http/Controllers/MaintenanceController';
import MaintenancePlanController from '@/actions/App/Http/Controllers/MaintenancePlanController';
import {
    ConfirmationAction,
    EmptyState,
    PageHeader,
} from '@/components/application';
import AssignIssueDialog from '@/components/issues/AssignIssueDialog.vue';
import IssueAssignees from '@/components/issues/IssueAssignees.vue';
import IssueDetailsDialog from '@/components/issues/IssueDetailsDialog.vue';
import ReturnToServiceDialog from '@/components/issues/ReturnToServiceDialog.vue';
import StartMaintenanceDialog from '@/components/issues/StartMaintenanceDialog.vue';
import CompleteMaintenanceDialog from '@/components/maintenance/CompleteMaintenanceDialog.vue';
import MaintenancePlanDialog from '@/components/maintenance/MaintenancePlanDialog.vue';
import SimplePagination from '@/components/material/SimplePagination.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
import type { NamedOption, UserReference } from '@/types';
import type { Pagination } from '@/types/pagination';

type MaintenanceTab = 'todo' | 'in_progress' | 'plans' | 'history';
type DueState = 'overdue' | 'due' | 'scheduled' | 'unscheduled' | 'inactive';

type EquipmentRow = {
    id: string;
    asset_tag: string;
    name: string;
    condition: string;
    lifecycle_status: string;
    custody_status: string;
    current_location_id: number | null;
};

type PlanReference = { id: number; name: string };

type TodoRow = {
    key: string;
    kind: 'issue' | 'plan';
    state: DueState;
    due_on: string | null;
    due_km: number | null;
    odometer_km: number | null;
    issue_id: number | null;
    description: string;
    vendor: string | null;
    cost_cents: number | null;
    expected_back_on: string | null;
    plan: PlanReference | null;
    assignees: UserReference[];
    equipment_item: EquipmentRow | null;
    category: NamedOption | null;
};

type InProgressRow = {
    equipment_item: EquipmentRow;
    issue: {
        id: number;
        type: string;
        description: string;
        vendor: string | null;
        cost_cents: number | null;
        expected_back_on: string | null;
        scheduled_for: string | null;
        opened_at: string;
        plan: PlanReference | null;
        assignees: UserReference[];
    } | null;
    open_issues_count: number;
    expected_back_on: string | null;
    days_out: number | null;
    is_late: boolean;
};

type PlanRow = {
    id: number;
    name: string;
    equipment_item_id: string | null;
    equipment_category_id: number | null;
    interval_months: number | null;
    interval_km: number | null;
    lead_days: number;
    next_due_on: string | null;
    next_due_km: number | null;
    last_done_on: string | null;
    is_active: boolean;
    notes: string | null;
    equipment_item: { id: string; asset_tag: string; name: string } | null;
    category: NamedOption | null;
    odometer_km: number | null;
    state: DueState;
    open_issues_count: number;
    assignees: UserReference[];
};

type HistoryRow = {
    id: number;
    type: string;
    description: string;
    resolution_notes: string | null;
    opened_at: string;
    resolved_at: string | null;
    duration_days: number | null;
    vendor: string | null;
    cost_cents: number | null;
    equipment_item: { id: string; asset_tag: string; name: string };
    plan: PlanReference | null;
    resolved_by: UserReference | null;
    assignees: UserReference[];
};

const props = defineProps<{
    tab: MaintenanceTab;
    todo: TodoRow[];
    inProgress: InProgressRow[];
    plans: PlanRow[];
    history: Pagination<HistoryRow> & {
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    historyTotalCostCents: number;
    period: string;
    periods: string[];
    counts: { due: number; overdue: number; in_progress: number; late: number };
    /** Optional prop: only loaded (partial reload) when the plan dialog opens. */
    targets?: {
        items: Array<{
            id: string;
            asset_tag: string;
            name: string;
            odometer_km: number | null;
        }>;
        categories: NamedOption[];
    };
    timezone: string;
    currency: string;
    today: string;
    locations: NamedOption[];
    conditions: Array<{ value: string; label: string }>;
    canManage: boolean;
    canManagePlans: boolean;
    /** Members a work order or a plan can be assigned to; empty for people who cannot assign. */
    members: UserReference[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Maintenance', href: MaintenanceController.index() },
        ],
    },
});

const tabs = computed<
    Array<{ value: MaintenanceTab; label: string; count: number | null }>
>(() => [
    { value: 'todo', label: 'À faire', count: props.todo.length },
    { value: 'in_progress', label: 'En cours', count: props.inProgress.length },
    { value: 'plans', label: 'Plans', count: props.plans.length },
    { value: 'history', label: 'Historique', count: null },
]);

const periodLabels: Record<string, string> = {
    '3m': '3 derniers mois',
    '12m': '12 derniers mois',
    all: 'Depuis le début',
};

const activeTab = ref<MaintenanceTab>(props.tab);
const periodFilter = ref(props.period);
const planToDelete = ref<PlanRow | null>(null);
const deleting = ref(false);
const busyPlanId = ref<number | null>(null);
const loadingTargets = ref(false);
const loadedTargets = ref(props.targets ?? null);

/**
 * A full visit (the redirect back after a refused plan) never carries the optional targets: the lists
 * already loaded stay in place so the open dialog keeps its choices.
 */
watch(
    () => props.targets,
    (targets) => {
        if (targets) {
            loadedTargets.value = targets;
        }
    },
);

/**
 * The equipment and categories a new plan can target are only fetched when the plan dialog opens
 * (optional prop), and refreshed at each opening so the list follows the catalog.
 */
function loadTargets(): void {
    router.reload({
        only: ['targets'],
        onStart: () => {
            loadingTargets.value = true;
        },
        onFinish: () => {
            loadingTargets.value = false;
        },
    });
}

watch(
    () => props.tab,
    (tab) => {
        activeTab.value = tab;
    },
);
watch(
    () => props.period,
    (period) => {
        periodFilter.value = period;
    },
);

/** The tab lives in the URL so it survives the redirect that follows every action. */
function activateTab(tab: MaintenanceTab): void {
    if (tab === activeTab.value) {
        return;
    }

    activeTab.value = tab;
    router.get(
        MaintenanceController.index().url,
        {
            ...(tab === 'todo' ? {} : { tab }),
            ...(props.period === '12m' ? {} : { period: props.period }),
        },
        {
            only: ['tab'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
}

function changePeriod(period: string): void {
    router.get(
        MaintenanceController.index().url,
        { tab: 'history', ...(period === '12m' ? {} : { period }) },
        { preserveState: true, preserveScroll: true },
    );
}

const dayFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});
const dateTimeFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: props.timezone,
});
const costFormatter = new Intl.NumberFormat('fr-CH', {
    style: 'currency',
    currency: props.currency,
});

/** Calendar dates (`Y-m-d`) carry no time: they are formatted as is, without a timezone shift. */
function formatDay(value: string): string {
    return dayFormatter.format(new Date(`${value}T00:00:00Z`));
}

function formatDate(value: string): string {
    return dateTimeFormatter.format(new Date(value));
}

function formatCost(cents: number): string {
    return costFormatter.format(cents / 100);
}

function formatKm(value: number): string {
    return `${value.toLocaleString('fr-CH')} km`;
}

function equipmentLabel(equipment: {
    asset_tag: string;
    name: string;
}): string {
    return `${equipment.asset_tag} · ${equipment.name}`;
}

const stateLabels: Record<DueState, string> = {
    overdue: 'En retard',
    due: 'À prévoir',
    scheduled: 'Planifié',
    unscheduled: 'Sans échéance',
    inactive: 'Inactif',
};

/** Maintenance and preventive issues are work orders; a damage or a loss keeps the incident wording. */
function isWorkOrder(type: string): boolean {
    return type === 'maintenance' || type === 'preventive';
}

function stateClasses(state: DueState): string {
    if (state === 'overdue') {
        return 'bg-kizai-terracotta/15 text-kizai-terracotta';
    }

    if (state === 'due') {
        return 'bg-kizai-pale-mustard/45 text-kizai-charcoal dark:bg-kizai-mustard/20 dark:text-kizai-pale-mustard';
    }

    return 'bg-muted text-muted-foreground';
}

function intervalLabel(plan: PlanRow): string {
    const parts: string[] = [];

    if (plan.interval_months) {
        parts.push(
            plan.interval_months === 12
                ? 'Tous les ans'
                : `Tous les ${plan.interval_months} mois`,
        );
    }

    if (plan.interval_km) {
        parts.push(`tous les ${formatKm(plan.interval_km)}`);
    }

    return parts.join(' ou ') || 'Sans intervalle';
}

function nextDueLabel(plan: PlanRow): string {
    const parts: string[] = [];

    if (plan.next_due_on) {
        parts.push(formatDay(plan.next_due_on));
    }

    if (plan.next_due_km !== null) {
        parts.push(formatKm(plan.next_due_km));
    }

    return parts.join(' ou ') || '—';
}

function planPayload(plan: PlanRow) {
    return {
        name: plan.name,
        interval_months: plan.interval_months,
        interval_km: plan.interval_km,
        lead_days: plan.lead_days,
        next_due_on: plan.next_due_on,
        next_due_km: plan.next_due_km,
        notes: plan.notes,
    };
}

function toggleActive(plan: PlanRow): void {
    router.patch(
        MaintenancePlanController.update(plan.id).url,
        { ...planPayload(plan), is_active: !plan.is_active },
        {
            preserveScroll: true,
            onStart: () => {
                busyPlanId.value = plan.id;
            },
            onFinish: () => {
                busyPlanId.value = null;
            },
        },
    );
}

function completePlan(planId: number): void {
    router.post(
        MaintenancePlanController.complete(planId).url,
        {},
        {
            preserveScroll: true,
            onStart: () => {
                busyPlanId.value = planId;
            },
            onFinish: () => {
                busyPlanId.value = null;
            },
        },
    );
}

function deletePlan(): void {
    if (!planToDelete.value) {
        return;
    }

    router.delete(
        MaintenancePlanController.destroy(planToDelete.value.id).url,
        {
            preserveScroll: true,
            onStart: () => {
                deleting.value = true;
            },
            onFinish: () => {
                deleting.value = false;
                planToDelete.value = null;
            },
        },
    );
}

const deleteOpen = computed({
    get: () => planToDelete.value !== null,
    set: (open: boolean) => {
        if (!open) {
            planToDelete.value = null;
        }
    },
});
</script>

<template>
    <div class="admin-page flex flex-1 flex-col">
        <PageHeader
            title="Maintenance"
            description="Les entretiens à prévoir, le matériel immobilisé, les plans préventifs et l’historique des interventions."
        >
            <template #actions>
                <Button as-child variant="outline">
                    <Link :href="issuesIndex({ query: { status: 'open' } })">
                        <TriangleAlert class="size-4" />Incidents
                    </Link>
                </Button>
                <MaintenancePlanDialog
                    v-if="canManagePlans"
                    :items="loadedTargets?.items"
                    :categories="loadedTargets?.categories"
                    :members="members"
                    :loading-targets="loadingTargets"
                    @opened="loadTargets"
                />
            </template>
        </PageHeader>

        <p
            class="bg-muted/50 text-muted-foreground rounded-lg p-3 text-sm"
            data-test="maintenance-explainer"
        >
            <strong class="text-foreground">Maintenance</strong> : le travail
            d’atelier, planifié ou en cours (entretiens préventifs, matériel
            immobilisé). Les problèmes imprévus, comme un dommage ou une perte,
            se signalent et se suivent comme
            <strong class="text-foreground">incidents</strong>.
        </p>

        <section
            class="grid grid-cols-2 gap-3 lg:grid-cols-4"
            aria-label="Synthèse de la maintenance"
        >
            <div class="bg-card rounded-xl border p-4 shadow-sm">
                <p class="text-muted-foreground text-xs">À prévoir</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ counts.due }}
                </p>
            </div>
            <div
                class="bg-card rounded-xl border p-4 shadow-sm"
                :class="{
                    'border-kizai-terracotta/40 bg-kizai-terracotta/5':
                        counts.overdue > 0,
                }"
            >
                <p class="text-muted-foreground text-xs">En retard</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ counts.overdue }}
                </p>
            </div>
            <div class="bg-card rounded-xl border p-4 shadow-sm">
                <p class="text-muted-foreground text-xs">En maintenance</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ counts.in_progress }}
                </p>
            </div>
            <div
                class="bg-card rounded-xl border p-4 shadow-sm"
                :class="{
                    'border-kizai-terracotta/40 bg-kizai-terracotta/5':
                        counts.late > 0,
                }"
            >
                <p class="text-muted-foreground text-xs">Retour dépassé</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ counts.late }}
                </p>
            </div>
        </section>

        <div class="bg-card overflow-x-auto rounded-xl border p-1 shadow-sm">
            <div
                class="grid min-w-[26rem] grid-cols-4 gap-1 sm:min-w-0"
                role="tablist"
                aria-label="Sections de la maintenance"
            >
                <Button
                    v-for="option in tabs"
                    :id="`maintenance-tab-${option.value}`"
                    :key="option.value"
                    type="button"
                    size="sm"
                    role="tab"
                    :variant="activeTab === option.value ? 'outline' : 'ghost'"
                    :aria-selected="activeTab === option.value"
                    :aria-controls="`maintenance-panel-${option.value}`"
                    @click="activateTab(option.value)"
                >
                    {{ option.label }}
                    <span
                        v-if="option.count !== null"
                        class="text-muted-foreground text-xs tabular-nums"
                    >
                        {{ option.count }}
                    </span>
                </Button>
            </div>
        </div>

        <section
            v-show="activeTab === 'todo'"
            id="maintenance-panel-todo"
            role="tabpanel"
            aria-labelledby="maintenance-tab-todo"
            class="grid gap-4"
        >
            <template v-if="todo.length">
                <article
                    v-for="row in todo"
                    :key="row.key"
                    data-test="todo-row"
                    class="bg-card rounded-xl border p-5 shadow-sm"
                    :class="{
                        'border-kizai-terracotta/40 bg-kizai-terracotta/5':
                            row.state === 'overdue',
                    }"
                >
                    <div class="flex gap-3">
                        <div
                            class="bg-primary/10 text-primary flex size-9 shrink-0 items-center justify-center self-start rounded-lg"
                        >
                            <CalendarClock class="size-5" aria-hidden="true" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <template v-if="row.equipment_item">
                                    <Link
                                        :href="
                                            equipmentShow(row.equipment_item)
                                        "
                                        class="text-primary font-mono text-xs font-semibold"
                                    >
                                        {{ row.equipment_item.asset_tag }}
                                    </Link>
                                    <h2 class="font-semibold">
                                        {{ row.equipment_item.name }}
                                    </h2>
                                </template>
                                <h2 v-else class="font-semibold">
                                    Catégorie {{ row.category?.name }}
                                </h2>
                                <span
                                    class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                    :class="stateClasses(row.state)"
                                >
                                    {{ stateLabels[row.state] }}
                                </span>
                                <StatusBadge
                                    v-if="
                                        row.equipment_item &&
                                        row.equipment_item.custody_status !==
                                            'available'
                                    "
                                    :value="row.equipment_item.custody_status"
                                />
                            </div>
                            <p v-if="row.plan" class="mt-1 text-sm font-medium">
                                {{ row.plan.name }}
                            </p>
                            <p class="text-muted-foreground mt-1 text-xs">
                                <template v-if="row.due_on">
                                    Échéance le {{ formatDay(row.due_on) }}
                                </template>
                                <template v-if="row.due_on && row.due_km">
                                    ·
                                </template>
                                <template v-if="row.due_km !== null">
                                    Échéance à {{ formatKm(row.due_km) }}
                                    <template v-if="row.odometer_km !== null">
                                        (compteur
                                        {{ formatKm(row.odometer_km) }})
                                    </template>
                                </template>
                                <template
                                    v-if="!row.due_on && row.due_km === null"
                                >
                                    Sans échéance fixée
                                </template>
                            </p>
                            <p
                                v-if="
                                    row.description &&
                                    row.description !== row.plan?.name
                                "
                                class="mt-2 text-sm whitespace-pre-line"
                            >
                                {{ row.description }}
                            </p>
                            <p
                                v-if="row.kind === 'plan'"
                                class="text-muted-foreground mt-2 text-xs"
                            >
                                Aucun matériel en service n’a d’ordre de travail
                                pour ce plan : marquez-le comme fait pour le
                                reprogrammer.
                            </p>
                            <IssueAssignees
                                v-if="row.kind === 'issue'"
                                :assignees="row.assignees"
                                :placeholder="
                                    canManage ? 'personne pour l’instant' : ''
                                "
                                class="mt-3"
                            />
                        </div>
                    </div>
                    <div
                        v-if="canManage"
                        class="mt-4 flex flex-wrap justify-end gap-2 border-t pt-4"
                    >
                        <template
                            v-if="
                                row.kind === 'issue' &&
                                row.issue_id !== null &&
                                row.equipment_item
                            "
                        >
                            <AssignIssueDialog
                                :issue="{
                                    id: row.issue_id,
                                    assignees: row.assignees,
                                }"
                                :members="members"
                                :equipment-label="
                                    equipmentLabel(row.equipment_item)
                                "
                                work-order
                            />
                            <IssueDetailsDialog
                                :issue="{
                                    id: row.issue_id,
                                    scheduled_for: row.due_on,
                                    expected_back_on: row.expected_back_on,
                                    vendor: row.vendor,
                                    cost_cents: row.cost_cents,
                                }"
                                :equipment-label="
                                    equipmentLabel(row.equipment_item)
                                "
                                :currency="currency"
                            />
                            <StartMaintenanceDialog
                                :equipment-item="row.equipment_item"
                                :issue-id="row.issue_id"
                                :default-description="row.plan?.name ?? ''"
                                label="Démarrer la maintenance"
                                size="sm"
                            />
                            <CompleteMaintenanceDialog
                                :issue="{
                                    id: row.issue_id,
                                    vendor: row.vendor,
                                    cost_cents: row.cost_cents,
                                }"
                                :equipment-label="
                                    equipmentLabel(row.equipment_item)
                                "
                                :plan-name="row.plan?.name"
                                :currency="currency"
                            />
                        </template>
                        <Button
                            v-else-if="
                                row.kind === 'plan' &&
                                row.plan &&
                                canManagePlans
                            "
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="busyPlanId === row.plan.id"
                            @click="completePlan(row.plan.id)"
                        >
                            <CircleCheck class="size-4" />Marquer comme fait
                        </Button>
                    </div>
                </article>
            </template>
            <EmptyState
                v-else
                :icon="CircleCheck"
                title="Aucun entretien à prévoir"
                description="Les ordres de travail s’ouvrent ici à l’approche de l’échéance d’un plan."
                class="rounded-xl border border-dashed"
            />
        </section>

        <section
            v-show="activeTab === 'in_progress'"
            id="maintenance-panel-in_progress"
            role="tabpanel"
            aria-labelledby="maintenance-tab-in_progress"
            class="grid gap-4"
        >
            <template v-if="inProgress.length">
                <article
                    v-for="row in inProgress"
                    :key="row.equipment_item.id"
                    data-test="in-progress-row"
                    class="bg-card rounded-xl border p-5 shadow-sm"
                    :class="{
                        'border-kizai-terracotta/40 bg-kizai-terracotta/5':
                            row.is_late,
                    }"
                >
                    <div class="flex gap-3">
                        <div
                            class="bg-kizai-terracotta/10 text-kizai-terracotta flex size-9 shrink-0 items-center justify-center self-start rounded-lg"
                        >
                            <Wrench class="size-5" aria-hidden="true" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <Link
                                    :href="equipmentShow(row.equipment_item)"
                                    class="text-primary font-mono text-xs font-semibold"
                                >
                                    {{ row.equipment_item.asset_tag }}
                                </Link>
                                <h2 class="font-semibold">
                                    {{ row.equipment_item.name }}
                                </h2>
                                <StatusBadge
                                    v-if="row.issue"
                                    :value="row.issue.type"
                                />
                                <span
                                    v-if="row.is_late"
                                    class="bg-kizai-terracotta/15 text-kizai-terracotta rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                >
                                    Retour dépassé
                                </span>
                            </div>
                            <p
                                v-if="row.issue"
                                class="mt-2 text-sm whitespace-pre-line"
                            >
                                {{ row.issue.description }}
                            </p>
                            <p
                                v-else
                                class="text-muted-foreground mt-2 text-sm"
                            >
                                Aucun incident ouvert n’explique cette
                                immobilisation : remettez le matériel en service
                                dès qu’il est utilisable.
                            </p>
                            <dl
                                class="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-xs"
                            >
                                <div
                                    v-if="row.days_out !== null"
                                    class="flex gap-1"
                                >
                                    <dt class="text-muted-foreground">
                                        Immobilisé depuis :
                                    </dt>
                                    <dd class="font-medium">
                                        {{
                                            row.days_out === 0
                                                ? 'aujourd’hui'
                                                : row.days_out === 1
                                                  ? '1 jour'
                                                  : `${row.days_out} jours`
                                        }}
                                    </dd>
                                </div>
                                <div class="flex gap-1">
                                    <dt class="text-muted-foreground">
                                        Retour prévu :
                                    </dt>
                                    <dd class="font-medium">
                                        {{
                                            row.expected_back_on
                                                ? formatDay(
                                                      row.expected_back_on,
                                                  )
                                                : 'non renseigné'
                                        }}
                                    </dd>
                                </div>
                                <div
                                    v-if="row.issue?.vendor"
                                    class="flex gap-1"
                                >
                                    <dt class="text-muted-foreground">
                                        Prestataire :
                                    </dt>
                                    <dd class="font-medium">
                                        {{ row.issue.vendor }}
                                    </dd>
                                </div>
                                <div
                                    v-if="
                                        typeof row.issue?.cost_cents ===
                                        'number'
                                    "
                                    class="flex gap-1"
                                >
                                    <dt class="text-muted-foreground">
                                        Coût :
                                    </dt>
                                    <dd class="font-medium tabular-nums">
                                        {{ formatCost(row.issue.cost_cents) }}
                                    </dd>
                                </div>
                                <div
                                    v-if="row.open_issues_count > 1"
                                    class="flex gap-1"
                                >
                                    <dt class="text-muted-foreground">
                                        Incidents ouverts :
                                    </dt>
                                    <dd class="font-medium">
                                        {{ row.open_issues_count }}
                                    </dd>
                                </div>
                            </dl>
                            <IssueAssignees
                                v-if="row.issue"
                                :assignees="row.issue.assignees"
                                :placeholder="
                                    canManage ? 'personne pour l’instant' : ''
                                "
                                class="mt-3"
                            />
                        </div>
                    </div>
                    <div
                        v-if="canManage"
                        class="mt-4 flex flex-wrap justify-end gap-2 border-t pt-4"
                    >
                        <AssignIssueDialog
                            v-if="row.issue"
                            :issue="row.issue"
                            :members="members"
                            :equipment-label="
                                equipmentLabel(row.equipment_item)
                            "
                            :work-order="isWorkOrder(row.issue.type)"
                        />
                        <IssueDetailsDialog
                            v-if="row.issue"
                            :issue="row.issue"
                            :equipment-label="
                                equipmentLabel(row.equipment_item)
                            "
                            :currency="currency"
                        />
                        <ReturnToServiceDialog
                            :equipment-item="row.equipment_item"
                            :locations="locations"
                            :conditions="conditions"
                            size="sm"
                        />
                    </div>
                </article>
            </template>
            <EmptyState
                v-else
                :icon="Wrench"
                title="Aucun matériel en maintenance"
                class="rounded-xl border border-dashed"
            />
        </section>

        <section
            v-show="activeTab === 'plans'"
            id="maintenance-panel-plans"
            role="tabpanel"
            aria-labelledby="maintenance-tab-plans"
            class="grid gap-4"
        >
            <div
                v-if="plans.length"
                class="bg-card overflow-x-auto rounded-xl border shadow-sm"
            >
                <table class="w-full min-w-[46rem] text-sm">
                    <caption class="sr-only">
                        Plans d’entretien préventif
                    </caption>
                    <thead
                        class="text-muted-foreground border-b text-left text-xs"
                    >
                        <tr>
                            <th scope="col" class="p-3 font-medium">Plan</th>
                            <th scope="col" class="p-3 font-medium">Cible</th>
                            <th scope="col" class="p-3 font-medium">
                                Intervalle
                            </th>
                            <th scope="col" class="p-3 font-medium">Dernier</th>
                            <th scope="col" class="p-3 font-medium">
                                Prochain
                            </th>
                            <th scope="col" class="p-3 font-medium">
                                <span class="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="plan in plans"
                            :key="plan.id"
                            data-test="plan-row"
                            :class="{ 'opacity-60': !plan.is_active }"
                        >
                            <th scope="row" class="p-3 text-left align-top">
                                <span class="font-medium">{{ plan.name }}</span>
                                <span
                                    class="mt-1 block w-fit rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                    :class="stateClasses(plan.state)"
                                >
                                    {{ stateLabels[plan.state] }}
                                </span>
                                <IssueAssignees
                                    :assignees="plan.assignees"
                                    class="mt-2 font-normal"
                                />
                            </th>
                            <td class="p-3 align-top">
                                <Link
                                    v-if="plan.equipment_item"
                                    :href="equipmentShow(plan.equipment_item)"
                                    class="hover:text-primary"
                                >
                                    <span
                                        class="text-primary font-mono text-xs font-semibold"
                                        >{{
                                            plan.equipment_item.asset_tag
                                        }}</span
                                    >
                                    · {{ plan.equipment_item.name }}
                                </Link>
                                <template v-else>
                                    Catégorie {{ plan.category?.name }}
                                </template>
                                <span
                                    v-if="plan.open_issues_count"
                                    class="text-muted-foreground block text-xs"
                                >
                                    {{ plan.open_issues_count }} ordre(s) de
                                    travail ouvert(s)
                                </span>
                            </td>
                            <td class="p-3 align-top">
                                {{ intervalLabel(plan) }}
                                <span
                                    class="text-muted-foreground block text-xs"
                                >
                                    Prévenu {{ plan.lead_days }} j avant
                                </span>
                            </td>
                            <td class="p-3 align-top">
                                {{
                                    plan.last_done_on
                                        ? formatDay(plan.last_done_on)
                                        : '—'
                                }}
                            </td>
                            <td class="p-3 align-top">
                                {{ nextDueLabel(plan) }}
                                <span
                                    v-if="plan.odometer_km !== null"
                                    class="text-muted-foreground block text-xs"
                                >
                                    Compteur {{ formatKm(plan.odometer_km) }}
                                </span>
                            </td>
                            <td class="p-3 align-top">
                                <div
                                    v-if="canManagePlans"
                                    class="flex flex-wrap justify-end gap-2"
                                >
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        :disabled="busyPlanId === plan.id"
                                        :aria-pressed="plan.is_active"
                                        @click="toggleActive(plan)"
                                    >
                                        <PowerOff
                                            v-if="plan.is_active"
                                            class="size-4"
                                        />
                                        <Power v-else class="size-4" />
                                        {{
                                            plan.is_active
                                                ? 'Désactiver'
                                                : 'Activer'
                                        }}
                                    </Button>
                                    <MaintenancePlanDialog
                                        :plan="plan"
                                        :members="members"
                                        size="sm"
                                        variant="outline"
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-sm"
                                        @click="planToDelete = plan"
                                    >
                                        <Trash2 class="size-4" />
                                        <span class="sr-only">
                                            Supprimer {{ plan.name }}
                                        </span>
                                    </Button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-else
                :icon="ClipboardList"
                title="Aucun plan d’entretien"
                description="Créez un plan pour un matériel, un véhicule ou toute une catégorie : nettoyage de capteur, contrôle électrique, service, expertise…"
                class="rounded-xl border border-dashed"
            >
                <template v-if="canManagePlans" #actions>
                    <MaintenancePlanDialog
                        :items="loadedTargets?.items"
                        :categories="loadedTargets?.categories"
                        :members="members"
                        :loading-targets="loadingTargets"
                        @opened="loadTargets"
                    />
                </template>
            </EmptyState>
        </section>

        <section
            v-show="activeTab === 'history'"
            id="maintenance-panel-history"
            role="tabpanel"
            aria-labelledby="maintenance-tab-history"
            class="grid gap-4"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <NativeSelect
                    v-model="periodFilter"
                    aria-label="Période de l’historique"
                    class="border-input min-h-11 w-auto shadow-xs sm:min-h-9"
                    @update:model-value="changePeriod(String($event))"
                >
                    <option
                        v-for="option in periods"
                        :key="option"
                        :value="option"
                    >
                        {{ periodLabels[option] ?? option }}
                    </option>
                </NativeSelect>
                <p class="text-sm" data-test="history-total">
                    <span class="text-muted-foreground">
                        {{ history.total }} intervention(s) · Coût total :
                    </span>
                    <strong class="tabular-nums">{{
                        formatCost(historyTotalCostCents)
                    }}</strong>
                </p>
            </div>

            <template v-if="history.data.length">
                <article
                    v-for="issue in history.data"
                    :key="issue.id"
                    data-test="history-row"
                    class="bg-card rounded-xl border p-5 shadow-sm"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <Link
                            :href="equipmentShow(issue.equipment_item)"
                            class="text-primary font-mono text-xs font-semibold"
                        >
                            {{ issue.equipment_item.asset_tag }}
                        </Link>
                        <h2 class="font-semibold">
                            {{ issue.equipment_item.name }}
                        </h2>
                        <StatusBadge :value="issue.type" />
                        <span
                            v-if="typeof issue.cost_cents === 'number'"
                            class="ml-auto font-semibold tabular-nums"
                        >
                            {{ formatCost(issue.cost_cents) }}
                        </span>
                    </div>
                    <p v-if="issue.plan" class="mt-1 text-sm font-medium">
                        {{ issue.plan.name }}
                    </p>
                    <p class="mt-2 text-sm whitespace-pre-line">
                        {{ issue.description }}
                    </p>
                    <p
                        v-if="issue.resolution_notes"
                        class="bg-muted/60 mt-3 rounded-lg p-3 text-sm whitespace-pre-line"
                    >
                        <strong>Fait :</strong> {{ issue.resolution_notes }}
                    </p>
                    <IssueAssignees :assignees="issue.assignees" class="mt-3" />
                    <p class="text-muted-foreground mt-3 text-xs">
                        Du {{ formatDate(issue.opened_at) }}
                        <template v-if="issue.resolved_at">
                            au {{ formatDate(issue.resolved_at) }}
                        </template>
                        <template v-if="issue.duration_days !== null">
                            ·
                            {{
                                issue.duration_days === 0
                                    ? 'dans la journée'
                                    : issue.duration_days === 1
                                      ? '1 jour'
                                      : `${issue.duration_days} jours`
                            }}
                        </template>
                        <template v-if="issue.vendor">
                            · {{ issue.vendor }}
                        </template>
                        <template v-if="issue.resolved_by">
                            · clôturé par {{ issue.resolved_by.name }}
                        </template>
                    </p>
                </article>
            </template>
            <EmptyState
                v-else
                :icon="History"
                title="Aucune intervention sur cette période"
                class="rounded-xl border border-dashed"
            />

            <SimplePagination
                label="Pagination de l’historique de maintenance"
                :current-page="history.current_page"
                :last-page="history.last_page"
                :prev-url="history.prev_page_url"
                :next-url="history.next_page_url"
                preserve-scroll
            />
        </section>

        <p class="text-muted-foreground flex items-center gap-2 text-xs">
            <Hourglass class="size-4" aria-hidden="true" />
            Les dommages et le matériel manquant se traitent dans la file des
            <Link
                :href="issuesIndex({ query: { status: 'open' } })"
                class="text-primary underline underline-offset-2"
                >incidents</Link
            >.
        </p>

        <ConfirmationAction
            v-model:open="deleteOpen"
            title="Supprimer ce plan d’entretien ?"
            :description="`« ${planToDelete?.name ?? ''} » ne sera plus programmé. Ses ordres de travail non démarrés sont clôturés ; l’historique des interventions est conservé.`"
            confirm-label="Supprimer le plan"
            pending-label="Suppression…"
            :processing="deleting"
            @confirm="deletePlan"
        />
    </div>
</template>
