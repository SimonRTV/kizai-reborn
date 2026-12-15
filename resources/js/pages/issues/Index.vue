<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarClock,
    CheckCircle2,
    PackageX,
    UserRound,
    Wrench,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import EquipmentIssueController from '@/actions/App/Http/Controllers/EquipmentIssueController';
import { show as equipmentShow } from '@/actions/App/Http/Controllers/EquipmentItemController';
import { index as maintenanceIndex } from '@/actions/App/Http/Controllers/MaintenanceController';
import { EmptyState, PageHeader } from '@/components/application';
import ConditionReportHistory from '@/components/condition-reports/ConditionReportHistory.vue';
import AssignIssueDialog from '@/components/issues/AssignIssueDialog.vue';
import IssueDetailsDialog from '@/components/issues/IssueDetailsDialog.vue';
import IssueResolutionForm from '@/components/issues/IssueResolutionForm.vue';
import ReturnToServiceDialog from '@/components/issues/ReturnToServiceDialog.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
import type {
    EquipmentIssue,
    EquipmentItem,
    NamedOption,
    UserReference,
} from '@/types';
import type { Pagination } from '@/types/pagination';

type IssueFilter = 'open' | 'resolved' | 'all';

type IssueEquipment = Pick<
    EquipmentItem,
    | 'id'
    | 'asset_tag'
    | 'name'
    | 'condition'
    | 'lifecycle_status'
    | 'custody_status'
    | 'current_location_id'
>;

type IssueCard = Omit<EquipmentIssue, 'equipment_item' | 'assignees'> & {
    assignees: UserReference[];
    /** The equipment with the number of issues still open on it. */
    equipment_item: IssueEquipment & { open_issues_count: number };
    opened_by: UserReference | null;
    resolved_by: UserReference | null;
};

const props = defineProps<{
    issues: Pagination<IssueCard>;
    status: string;
    type: string;
    /** False for members who only see the incidents assigned to them (read-only, without costs). */
    seesWholeQueue: boolean;
    /** « me » when only the issues assigned to the current user are listed. */
    assigned: 'me' | null;
    /** Active owners and managers of the station, who can be assigned. */
    members: UserReference[];
    types: Array<{ value: string; label: string }>;
    /** Equipment in maintenance or missing that no open issue explains. */
    outOfService: IssueEquipment[];
    timezone: string;
    currency: string;
    locations: NamedOption[];
    conditions: Array<{ value: string; label: string }>;
    lifecycleStatuses: string[];
    canManage: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Incidents', href: EquipmentIssueController.index() },
        ],
    },
});

const filters: Array<{ value: IssueFilter; label: string }> = [
    { value: 'open', label: 'Ouverts' },
    { value: 'resolved', label: 'Résolus' },
    { value: 'all', label: 'Tous' },
];

const typeFilter = ref(props.type);

watch(
    () => props.type,
    (type) => {
        typeFilter.value = type;
    },
);

const dateTimeFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.timezone,
});
const dayFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

function formatDate(value: string): string {
    return dateTimeFormatter.format(new Date(value));
}

/** Calendar dates (`Y-m-d`) carry no time: they are formatted as is, without a timezone shift. */
function formatDay(value: string): string {
    return dayFormatter.format(new Date(`${value}T00:00:00Z`));
}

function formatCost(cents: number): string {
    return new Intl.NumberFormat('fr-CH', {
        style: 'currency',
        currency: props.currency,
    }).format(cents / 100);
}

function query(overrides: {
    status?: string;
    type?: string;
    assigned?: 'me' | null;
    page?: number;
}) {
    const status = overrides.status ?? props.status;
    const type = overrides.type ?? props.type;
    const assigned =
        overrides.assigned === undefined ? props.assigned : overrides.assigned;

    return {
        status,
        ...(type === 'all' ? {} : { type }),
        ...(assigned ? { assigned } : {}),
        ...(overrides.page && overrides.page > 1
            ? { page: overrides.page }
            : {}),
    };
}

function filter(overrides: {
    status?: IssueFilter;
    type?: string;
    assigned?: 'me' | null;
}): void {
    router.get(EquipmentIssueController.index().url, query(overrides), {
        preserveState: true,
        preserveScroll: true,
    });
}

function pageUrl(page: number): string {
    return EquipmentIssueController.index({ query: query({ page }) }).url;
}

function isOutOfService(equipment: IssueEquipment): boolean {
    return ['maintenance', 'missing'].includes(equipment.lifecycle_status);
}
</script>

<template>
    <div class="admin-page flex flex-1 flex-col">
        <PageHeader
            :title="
                seesWholeQueue ? 'Incidents et maintenance' : 'Mes incidents'
            "
            :description="
                seesWholeQueue
                    ? 'Les dommages, le matériel manquant et les immobilisations pour maintenance restent visibles jusqu’à leur résolution.'
                    : 'Les incidents dont vous êtes responsable. Les responsables de la station les font avancer et les résolvent.'
            "
        >
            <template v-if="seesWholeQueue" #actions>
                <Button as-child variant="outline">
                    <Link :href="maintenanceIndex()">
                        <CalendarClock class="size-4" />Entretiens et plans
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <p
            v-if="seesWholeQueue"
            class="bg-muted/50 text-muted-foreground rounded-lg p-3 text-sm"
            data-test="issues-explainer"
        >
            <strong class="text-foreground">Incident</strong> : un problème
            constaté sur un matériel (dommage, perte, panne ou entretien dû).
            Chaque incident est un dossier que l’on assigne, suit et résout. La
            page <strong class="text-foreground">Maintenance</strong> montre le
            côté atelier : matériel immobilisé, entretiens à venir et plans
            préventifs.
        </p>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div
                class="flex flex-wrap gap-2"
                role="group"
                aria-label="Filtrer les incidents par statut"
            >
                <Button
                    v-for="option in filters"
                    :key="option.value"
                    type="button"
                    size="sm"
                    :variant="status === option.value ? 'default' : 'outline'"
                    :aria-pressed="status === option.value"
                    @click="filter({ status: option.value })"
                >
                    {{ option.label }}
                </Button>
                <Button
                    v-if="seesWholeQueue"
                    type="button"
                    size="sm"
                    :variant="assigned === 'me' ? 'default' : 'outline'"
                    :aria-pressed="assigned === 'me'"
                    @click="
                        filter({ assigned: assigned === 'me' ? null : 'me' })
                    "
                >
                    <UserRound class="size-4" />Assignés à moi
                </Button>
            </div>
            <NativeSelect
                v-model="typeFilter"
                aria-label="Filtrer les incidents par type"
                class="border-input h-9 w-auto py-0 shadow-xs"
                @update:model-value="filter({ type: String($event) })"
            >
                <option value="all">Tous les types</option>
                <option
                    v-for="option in types"
                    :key="option.value"
                    :value="option.value"
                >
                    {{ option.label }}
                </option>
            </NativeSelect>
        </div>

        <section
            v-if="outOfService.length"
            aria-labelledby="out-of-service-title"
            class="border-kizai-terracotta/30 bg-kizai-terracotta/5 grid gap-3 rounded-xl border p-5"
        >
            <div class="flex items-start gap-3">
                <PackageX
                    class="text-kizai-terracotta mt-0.5 size-5 shrink-0"
                    aria-hidden="true"
                />
                <div>
                    <h2 id="out-of-service-title" class="font-semibold">
                        Hors service sans incident ouvert
                    </h2>
                    <p class="text-muted-foreground text-xs">
                        Ce matériel est en maintenance ou manquant alors
                        qu’aucun incident ne le suit : remettez-le en service
                        dès qu’il est de nouveau utilisable.
                    </p>
                </div>
            </div>
            <ul class="grid gap-2">
                <li
                    v-for="equipment in outOfService"
                    :key="equipment.id"
                    class="bg-background flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3"
                >
                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                        <Link
                            :href="equipmentShow(equipment)"
                            class="text-primary font-mono text-xs font-semibold"
                        >
                            {{ equipment.asset_tag }}
                        </Link>
                        <span class="truncate text-sm font-medium">{{
                            equipment.name
                        }}</span>
                        <StatusBadge :value="equipment.lifecycle_status" />
                    </div>
                    <ReturnToServiceDialog
                        v-if="canManage"
                        :equipment-item="equipment"
                        :locations="locations"
                        :conditions="conditions"
                        size="sm"
                    />
                </li>
            </ul>
        </section>

        <div v-if="issues.data.length" class="grid gap-4">
            <article
                v-for="issue in issues.data"
                :key="issue.id"
                class="admin-panel bg-card rounded-xl border p-5 shadow-sm"
            >
                <div class="flex gap-3">
                    <div
                        data-test="issue-type-icon"
                        class="bg-kizai-terracotta/10 text-kizai-terracotta flex size-9 shrink-0 items-center justify-center self-start rounded-lg"
                    >
                        <AlertTriangle
                            v-if="issue.type === 'missing'"
                            class="size-5"
                            aria-hidden="true"
                        />
                        <Wrench v-else class="size-5" aria-hidden="true" />
                    </div>
                    <div class="min-w-0 flex-1">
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
                            <StatusBadge :value="issue.status" />
                        </div>
                        <p class="mt-2 text-sm whitespace-pre-line">
                            {{ issue.description }}
                        </p>
                        <p class="text-muted-foreground mt-2 text-xs">
                            Ouvert le {{ formatDate(issue.opened_at) }}
                            <span v-if="issue.opened_by">
                                par {{ issue.opened_by.name }}</span
                            >
                            <span v-if="issue.reservation">
                                · {{ issue.reservation.title }}</span
                            >
                        </p>
                        <dl
                            v-if="
                                issue.maintenance_plan ||
                                issue.scheduled_for ||
                                issue.expected_back_on ||
                                issue.vendor ||
                                typeof issue.cost_cents === 'number'
                            "
                            class="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-xs"
                        >
                            <div
                                v-if="issue.maintenance_plan"
                                class="flex gap-1"
                            >
                                <dt class="text-muted-foreground">
                                    Plan d’entretien :
                                </dt>
                                <dd class="font-medium">
                                    {{ issue.maintenance_plan.name }}
                                </dd>
                            </div>
                            <div v-if="issue.scheduled_for" class="flex gap-1">
                                <dt class="text-muted-foreground">
                                    Intervention prévue :
                                </dt>
                                <dd class="font-medium">
                                    {{ formatDay(issue.scheduled_for) }}
                                </dd>
                            </div>
                            <div
                                v-if="issue.expected_back_on"
                                class="flex gap-1"
                            >
                                <dt class="text-muted-foreground">
                                    Retour prévu :
                                </dt>
                                <dd class="font-medium">
                                    {{ formatDay(issue.expected_back_on) }}
                                </dd>
                            </div>
                            <div v-if="issue.vendor" class="flex gap-1">
                                <dt class="text-muted-foreground">
                                    Prestataire :
                                </dt>
                                <dd class="font-medium">{{ issue.vendor }}</dd>
                            </div>
                            <div
                                v-if="typeof issue.cost_cents === 'number'"
                                class="flex gap-1"
                            >
                                <dt class="text-muted-foreground">Coût :</dt>
                                <dd class="font-medium tabular-nums">
                                    {{ formatCost(issue.cost_cents) }}
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <p
                    v-if="issue.assignees.length"
                    class="mt-3 flex flex-wrap items-center gap-1.5 text-sm"
                >
                    <UserRound
                        class="text-muted-foreground size-4"
                        aria-hidden="true"
                    />
                    <span class="text-muted-foreground">Responsables :</span>
                    <span class="font-medium">{{
                        issue.assignees.map((user) => user.name).join(', ')
                    }}</span>
                </p>

                <div v-if="issue.condition_report" class="mt-4">
                    <ConditionReportHistory
                        :reports="[issue.condition_report]"
                        :timezone="timezone"
                        :show-item="false"
                    />
                </div>

                <div
                    v-if="canManage && issue.status === 'open'"
                    data-test="issue-follow-up"
                    class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t pt-4"
                >
                    <p class="text-muted-foreground text-xs">
                        Responsables, dates prévues, prestataire, coût et notes
                        de suivi restent modifiables tant que l’incident est
                        ouvert.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <AssignIssueDialog
                            :issue="issue"
                            :members="members"
                            :equipment-label="`${issue.equipment_item.asset_tag} · ${issue.equipment_item.name}`"
                        />
                        <IssueDetailsDialog
                            :issue="issue"
                            :equipment-label="`${issue.equipment_item.asset_tag} · ${issue.equipment_item.name}`"
                            :currency="currency"
                            size="sm"
                        />
                    </div>
                </div>

                <IssueResolutionForm
                    v-if="canManage && issue.status === 'open'"
                    :issue="issue"
                    :locations="locations"
                    :conditions="conditions"
                    :lifecycle-statuses="lifecycleStatuses"
                />

                <div
                    v-if="
                        canManage &&
                        issue.status === 'open' &&
                        isOutOfService(issue.equipment_item) &&
                        issue.equipment_item.open_issues_count > 1
                    "
                    data-test="return-to-service-all"
                    class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t pt-4"
                >
                    <p class="text-muted-foreground text-xs">
                        Ce matériel a
                        {{ issue.equipment_item.open_issues_count }} incidents
                        ouverts : la remise en service les résout tous en une
                        fois.
                    </p>
                    <ReturnToServiceDialog
                        :equipment-item="issue.equipment_item"
                        :locations="locations"
                        :conditions="conditions"
                        size="sm"
                    />
                </div>

                <div
                    v-if="issue.status === 'resolved'"
                    class="bg-muted/60 mt-4 rounded-lg p-3 text-sm"
                >
                    <p class="whitespace-pre-line">
                        <strong>Résolution :</strong>
                        {{ issue.resolution_notes }}
                    </p>
                    <p v-if="issue.is_replaced" class="mt-1">
                        <strong>Remplacé</strong>
                        <template v-if="issue.replacement_equipment_item">
                            par
                            <Link
                                :href="
                                    equipmentShow(
                                        issue.replacement_equipment_item.id,
                                    )
                                "
                                class="text-primary font-mono text-xs underline-offset-2 hover:underline"
                                >{{
                                    issue.replacement_equipment_item.asset_tag
                                }}</Link
                            >
                            · {{ issue.replacement_equipment_item.name }}
                        </template>
                    </p>
                    <p
                        v-if="issue.resolved_at"
                        class="text-muted-foreground mt-1 text-xs"
                    >
                        Résolu le {{ formatDate(issue.resolved_at) }}
                        <span v-if="issue.resolved_by">
                            par {{ issue.resolved_by.name }}</span
                        >
                    </p>
                </div>

                <div
                    v-if="
                        canManage &&
                        issue.status === 'resolved' &&
                        isOutOfService(issue.equipment_item)
                    "
                    class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t pt-4"
                >
                    <p class="text-muted-foreground text-xs">
                        Le matériel est toujours hors service.
                    </p>
                    <ReturnToServiceDialog
                        :equipment-item="issue.equipment_item"
                        :locations="locations"
                        :conditions="conditions"
                        size="sm"
                    />
                </div>
            </article>
        </div>

        <EmptyState
            v-else
            :icon="CheckCircle2"
            title="Aucun incident matériel correspondant"
            class="rounded-xl border border-dashed"
        />

        <nav
            v-if="issues.last_page > 1"
            aria-label="Pagination des incidents"
            class="flex items-center justify-between gap-4"
        >
            <Button
                v-if="issues.current_page > 1"
                variant="outline"
                size="sm"
                as-child
            >
                <Link :href="pageUrl(issues.current_page - 1)">Précédent</Link>
            </Button>
            <span v-else />
            <span class="text-muted-foreground text-sm"
                >Page {{ issues.current_page }} sur {{ issues.last_page }} ·
                {{ issues.total }} incident(s)</span
            >
            <Button
                v-if="issues.current_page < issues.last_page"
                variant="outline"
                size="sm"
                as-child
            >
                <Link :href="pageUrl(issues.current_page + 1)">Suivant</Link>
            </Button>
            <span v-else />
        </nav>
    </div>
</template>
