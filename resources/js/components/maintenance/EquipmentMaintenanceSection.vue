<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { CalendarClock, Wrench } from '@lucide/vue';
import { computed } from 'vue';
import { index as issuesIndex } from '@/actions/App/Http/Controllers/EquipmentIssueController';
import { index as maintenanceIndex } from '@/actions/App/Http/Controllers/MaintenanceController';
import IssueAssignees from '@/components/issues/IssueAssignees.vue';
import MaintenancePlanDialog from '@/components/maintenance/MaintenancePlanDialog.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';

type PlanRow = {
    id: number;
    name: string;
    scope: 'item' | 'category';
    interval_months: number | null;
    interval_km: number | null;
    lead_days: number;
    next_due_on: string | null;
    next_due_km: number | null;
    last_done_on: string | null;
    is_active: boolean;
    notes: string | null;
    state: 'overdue' | 'due' | 'scheduled' | 'unscheduled' | 'inactive';
    assignees: Array<{ id: number; name: string }>;
};

type IssueRow = {
    id: number;
    type: string;
    description: string;
    resolution_notes: string | null;
    opened_at: string;
    resolved_at: string | null;
    scheduled_for: string | null;
    expected_back_on: string | null;
    vendor: string | null;
    cost_cents: number | null;
    plan: { id: number; name: string } | null;
    assignees: Array<{ id: number; name: string }>;
};

export type EquipmentMaintenance = {
    plans: PlanRow[];
    open_issues_count: number;
    /** `null` for colleagues who may not view the issues of the station. */
    open_issues: IssueRow[] | null;
    history: IssueRow[] | null;
    has_vehicle: boolean;
    odometer_km: number | null;
    can_plan: boolean;
    can_view_issues: boolean;
    /** Members a new plan can be assigned to; empty for people who cannot plan. */
    members: Array<{ id: number; name: string }>;
};

/**
 * "Maintenance" section of the equipment page: the preventive plans that concern the item, the problems
 * being followed up and the last interventions. Managers plan an entretien for the item from here.
 */
const props = defineProps<{
    equipmentItem: { id: string; asset_tag: string; name: string };
    maintenance: EquipmentMaintenance;
    timezone: string;
}>();

const page = usePage();
const currency = computed(
    () => page.props.auth.activeStation?.currency ?? 'CHF',
);

const dayFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});
const dateFormatter = computed(
    () =>
        new Intl.DateTimeFormat('fr-CH', {
            dateStyle: 'medium',
            timeZone: props.timezone,
        }),
);

/** Calendar dates (`Y-m-d`) carry no time: they are formatted as is, without a timezone shift. */
function formatDay(value: string): string {
    return dayFormatter.format(new Date(`${value}T00:00:00Z`));
}

function formatDate(value: string): string {
    return dateFormatter.value.format(new Date(value));
}

function formatCost(cents: number): string {
    return new Intl.NumberFormat('fr-CH', {
        style: 'currency',
        currency: currency.value,
    }).format(cents / 100);
}

function formatKm(value: number): string {
    return `${value.toLocaleString('fr-CH')} km`;
}

const stateLabels: Record<PlanRow['state'], string> = {
    overdue: 'En retard',
    due: 'À prévoir',
    scheduled: 'Planifié',
    unscheduled: 'Sans échéance',
    inactive: 'Inactif',
};

function stateClasses(state: PlanRow['state']): string {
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
                ? 'tous les ans'
                : `tous les ${plan.interval_months} mois`,
        );
    }

    if (plan.interval_km) {
        parts.push(`tous les ${formatKm(plan.interval_km)}`);
    }

    return parts.join(' ou ');
}

function nextDueLabel(plan: PlanRow): string {
    const parts: string[] = [];

    if (plan.next_due_on) {
        parts.push(formatDay(plan.next_due_on));
    }

    if (plan.next_due_km !== null && props.maintenance.has_vehicle) {
        parts.push(formatKm(plan.next_due_km));
    }

    return parts.join(' ou ') || 'non fixée';
}

const isEmpty = computed(
    () =>
        !props.maintenance.plans.length &&
        !props.maintenance.open_issues_count &&
        !props.maintenance.history?.length,
);
</script>

<template>
    <section
        class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
        aria-labelledby="equipment-maintenance-title"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <Wrench class="text-primary size-5" aria-hidden="true" />
                <h2
                    id="equipment-maintenance-title"
                    class="admin-eyebrow text-muted-foreground text-xs font-semibold uppercase"
                >
                    Maintenance
                </h2>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="maintenance.can_view_issues"
                    as-child
                    variant="outline"
                    size="sm"
                >
                    <Link :href="maintenanceIndex()">Page maintenance</Link>
                </Button>
                <MaintenancePlanDialog
                    v-if="maintenance.can_plan"
                    :preset-item="{
                        id: equipmentItem.id,
                        asset_tag: equipmentItem.asset_tag,
                        name: equipmentItem.name,
                        odometer_km: maintenance.odometer_km,
                    }"
                    :members="maintenance.members"
                    trigger-label="Planifier un entretien"
                    size="sm"
                    variant="outline"
                />
            </div>
        </div>

        <p v-if="isEmpty" class="text-muted-foreground mt-4 text-sm">
            Aucun entretien planifié et aucun problème en cours pour ce
            matériel.
        </p>

        <p
            v-if="maintenance.has_vehicle && maintenance.odometer_km !== null"
            class="text-muted-foreground mt-4 text-sm"
        >
            Compteur :
            <strong class="text-foreground tabular-nums">{{
                formatKm(maintenance.odometer_km)
            }}</strong>
        </p>

        <div v-if="maintenance.plans.length" class="mt-4">
            <h3 class="text-sm font-semibold">Entretiens planifiés</h3>
            <ul class="mt-2 divide-y">
                <li
                    v-for="plan in maintenance.plans"
                    :key="plan.id"
                    data-test="equipment-plan"
                    class="flex flex-wrap items-start justify-between gap-3 py-3"
                >
                    <div class="min-w-0">
                        <p class="flex items-center gap-2 text-sm font-medium">
                            <CalendarClock
                                class="text-muted-foreground size-4 shrink-0"
                                aria-hidden="true"
                            />
                            {{ plan.name }}
                        </p>
                        <p class="text-muted-foreground mt-1 text-xs">
                            {{
                                plan.scope === 'category'
                                    ? 'Plan de la catégorie'
                                    : 'Plan de ce matériel'
                            }}
                            <template v-if="intervalLabel(plan)">
                                · {{ intervalLabel(plan) }}
                            </template>
                            <template v-if="plan.last_done_on">
                                · dernier le {{ formatDay(plan.last_done_on) }}
                            </template>
                        </p>
                        <IssueAssignees
                            :assignees="plan.assignees"
                            class="mt-2"
                        />
                    </div>
                    <div class="text-right">
                        <p class="text-sm font-medium">
                            Prochaine échéance : {{ nextDueLabel(plan) }}
                        </p>
                        <span
                            class="mt-1 inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold"
                            :class="stateClasses(plan.state)"
                        >
                            {{ stateLabels[plan.state] }}
                        </span>
                    </div>
                </li>
            </ul>
        </div>

        <div v-if="maintenance.open_issues_count" class="mt-4">
            <div class="flex items-center justify-between gap-3">
                <h3 class="text-sm font-semibold">Problèmes en cours</h3>
                <Button
                    v-if="maintenance.can_view_issues"
                    as-child
                    variant="outline"
                    size="sm"
                >
                    <Link :href="issuesIndex({ query: { status: 'open' } })">
                        Ouvrir la file
                    </Link>
                </Button>
            </div>
            <ul v-if="maintenance.open_issues" class="mt-2 divide-y">
                <li
                    v-for="issue in maintenance.open_issues"
                    :key="issue.id"
                    data-test="equipment-open-issue"
                    class="py-3"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <StatusBadge :value="issue.type" />
                        <span class="text-muted-foreground text-xs">
                            Ouvert le {{ formatDate(issue.opened_at) }}
                        </span>
                        <span
                            v-if="issue.expected_back_on"
                            class="text-xs font-medium"
                        >
                            · Retour prévu le
                            {{ formatDay(issue.expected_back_on) }}
                        </span>
                        <span
                            v-else-if="issue.scheduled_for"
                            class="text-xs font-medium"
                        >
                            · Prévu le {{ formatDay(issue.scheduled_for) }}
                        </span>
                    </div>
                    <p class="mt-2 text-sm whitespace-pre-line">
                        {{ issue.description }}
                    </p>
                    <p
                        v-if="issue.vendor"
                        class="text-muted-foreground mt-1 text-xs"
                    >
                        Prestataire : {{ issue.vendor }}
                    </p>
                    <IssueAssignees :assignees="issue.assignees" class="mt-2" />
                </li>
            </ul>
            <p v-else class="text-muted-foreground mt-2 text-sm">
                {{
                    maintenance.open_issues_count === 1
                        ? 'Un problème est déjà signalé sur ce matériel et suivi par les responsables.'
                        : `${maintenance.open_issues_count} problèmes sont déjà signalés sur ce matériel et suivis par les responsables.`
                }}
            </p>
        </div>

        <div v-if="maintenance.history?.length" class="mt-4">
            <h3 class="text-sm font-semibold">Dernières interventions</h3>
            <ul class="mt-2 divide-y">
                <li
                    v-for="issue in maintenance.history"
                    :key="issue.id"
                    data-test="equipment-maintenance-history"
                    class="py-3"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <StatusBadge :value="issue.type" />
                        <span class="text-muted-foreground text-xs">
                            Ouvert le {{ formatDate(issue.opened_at) }}
                            <template v-if="issue.resolved_at">
                                · résolu le {{ formatDate(issue.resolved_at) }}
                            </template>
                        </span>
                        <span
                            v-if="typeof issue.cost_cents === 'number'"
                            class="ml-auto text-sm font-semibold tabular-nums"
                        >
                            {{ formatCost(issue.cost_cents) }}
                        </span>
                    </div>
                    <p class="mt-2 text-sm whitespace-pre-line">
                        {{ issue.description }}
                    </p>
                    <p
                        v-if="issue.resolution_notes"
                        class="text-muted-foreground mt-1 text-sm whitespace-pre-line"
                    >
                        <strong>Résolution :</strong>
                        {{ issue.resolution_notes }}
                        <template v-if="issue.vendor">
                            ({{ issue.vendor }})
                        </template>
                    </p>
                    <IssueAssignees :assignees="issue.assignees" class="mt-2" />
                </li>
            </ul>
        </div>
    </section>
</template>
