<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    CalendarDays,
    CalendarPlus,
    ChartGantt,
    Search,
    Wrench,
    X,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { index } from '@/actions/App/Http/Controllers/PlanningController';
import {
    create,
    index as reservationsIndex,
} from '@/actions/App/Http/Controllers/ReservationController';
import { EmptyState, PageHeader } from '@/components/application';
import SimplePagination from '@/components/material/SimplePagination.vue';
import PlanningDayAgenda from '@/components/planning/PlanningDayAgenda.vue';
import PlanningTimeline from '@/components/planning/PlanningTimeline.vue';
import {
    bookingQueryKey,
    planningFamilies,
    windowToLoad,
} from '@/components/planning/planningLayout';
import type {
    PlanningBar,
    PlanningColumn,
    PlanningFilters,
    PlanningGroup,
    PlanningRow,
    PlanningRowPage,
    PlanningWindow,
} from '@/components/planning/types';
import { addDays } from '@/components/timeline/timelineDates';
import type { TimelineRange } from '@/components/timeline/timelineScale';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Switch } from '@/components/ui/switch';
import type { NamedOption } from '@/types';

const props = defineProps<{
    window: PlanningWindow;
    columns: PlanningColumn[];
    rows: PlanningRowPage;
    bars: PlanningBar[];
    timezone: string;
    filters: PlanningFilters;
    /** Groupings the viewer may use (each lists resources they may see). */
    groups: PlanningGroup[];
    categories: NamedOption[];
    locations: NamedOption[];
    canManage: boolean;
    canCreate: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Planning', href: index() }],
    },
});

const groupLabels: Record<PlanningGroup, string> = {
    category: 'Catégories',
    kit: 'Kits',
    vehicle: 'Véhicules',
    production: 'Productions',
};
const group = ref<PlanningGroup>(props.filters.group);
const category = ref(
    props.filters.category ? String(props.filters.category) : '',
);
const location = ref(
    props.filters.location ? String(props.filters.location) : '',
);
const search = ref(props.filters.search ?? '');
const maintenanceOnly = ref(props.filters.maintenance);

const showsCategoryFilter = computed(() =>
    ['category', 'kit'].includes(group.value),
);
const showsLocationFilter = computed(() => group.value !== 'production');
/** Productions hold no equipment: the maintenance filter does not apply to them. */
const showsMaintenanceFilter = computed(() => group.value !== 'production');
const hasFilters = computed(() =>
    Boolean(
        category.value ||
        location.value ||
        search.value.trim() ||
        (showsMaintenanceFilter.value && maintenanceOnly.value),
    ),
);
const emptyText = computed(() => {
    if (hasFilters.value) {
        return 'Aucune ressource ne correspond aux filtres.';
    }

    return group.value === 'production'
        ? 'Aucune production sur cette période.'
        : 'Aucune ressource à planifier.';
});
/** Preventive work looks like any other maintenance. */
const legend = computed(() =>
    Object.fromEntries(
        Object.entries(planningFamilies).filter(
            ([key]) => key !== 'preventive',
        ),
    ),
);
const rowSummary = computed(() =>
    props.rows.from && props.rows.to
        ? `Ressources ${props.rows.from}–${props.rows.to} sur ${props.rows.total}`
        : undefined,
);

/** Where the timeline opens: where it was left, else around today, else on the period of the link. */
const VIEW_KEY = 'planning-timeline';
const remembered = router.restore(VIEW_KEY) as TimelineRange | undefined;
const timelineStart =
    remembered?.from ??
    (props.window.today >= props.window.from &&
    props.window.today <= props.window.to
        ? addDays(props.window.current_from, -7)
        : props.window.from);
const view = ref<TimelineRange | null>(null);
const agendaFrom = computed(() => {
    const from = view.value?.from ?? timelineStart;
    const until = view.value?.until ?? addDays(from, 13);

    return props.window.today >= from && props.window.today <= until
        ? props.window.today
        : from;
});

const loading = ref(false);
const loadFailed = ref(false);
/** Asks again for the resources that could not be fetched: until then, the rows are not the ones of the filters. */
const retryList = ref<(() => void) | null>(null);
/** Whether the running request is for other filters, whose pages are not known yet. */
let changingFilters = false;
/** Asks the running request, if any, to stop: a later one knows the latest filters and the latest period. */
let cancelLoad: (() => void) | null = null;

/** The period asked for last: one the server cannot send in full is not asked for again and again. */
let requestedWindow = '';

/**
 * Fetches the resources and their bars. Every request goes through here and in the background, so that the
 * timeline never interrupts a visit to another page, and an earlier answer never replaces a later one.
 */
function load(
    changes: Partial<Record<string, string | number | undefined>> = {},
    purpose: 'filters' | 'page' | 'view' = 'filters',
): void {
    cancelLoad?.();

    let cancelled = false;

    loading.value = true;
    loadFailed.value = false;
    // The period on screen does not replace the resources that are still to be fetched.
    const changesList = purpose !== 'view' || retryList.value !== null;
    retryList.value = null;
    changingFilters = purpose === 'filters';

    const fail = (): false => {
        loadFailed.value = true;

        if (changesList) {
            retryList.value = () => load(changes, purpose);
        }

        return false;
    };

    router.get(
        index().url,
        {
            from: props.window.from,
            days: props.window.days,
            group: group.value,
            category:
                showsCategoryFilter.value && category.value
                    ? category.value
                    : undefined,
            location:
                showsLocationFilter.value && location.value
                    ? location.value
                    : undefined,
            search: search.value.trim() || undefined,
            maintenance:
                showsMaintenanceFilter.value && maintenanceOnly.value
                    ? 1
                    : undefined,
            ...changes,
        },
        {
            only: ['window', 'columns', 'rows', 'bars', 'filters'],
            async: true,
            preserveState: true,
            preserveScroll: true,
            // A page of resources is a step of the history, a period is not.
            replace: purpose !== 'page',
            onCancelToken: (token) => {
                cancelLoad = () => {
                    cancelled = true;
                    cancelLoad = null;
                    loading.value = false;
                    requestedWindow = '';
                    token.cancel();
                };
            },
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () => {
                if (cancelled) {
                    return;
                }

                cancelLoad = null;
                loading.value = false;
                changingFilters = false;

                // The view may have moved on while the request was running.
                if (!loadFailed.value) {
                    loadView();
                }
            },
        },
    );
}

/** Loads the days on screen when some are missing. */
function loadView(retry = false): void {
    const next = view.value
        ? windowToLoad(
              { from: props.window.from, until: props.window.to },
              view.value,
          )
        : null;

    if (!next || (!retry && requestedWindow === JSON.stringify(next))) {
        return;
    }

    requestedWindow = JSON.stringify(next);
    load({ ...next, page: keptPage() }, 'view');
}

function showView(next: TimelineRange): void {
    view.value = next;
    router.remember(next, VIEW_KEY);

    // A running request loads the view when it is done.
    if (!loading.value) {
        loadView(loadFailed.value);
    }
}

/** The links of the pagination go through `load` too, or their answer and one for the timeline could cross. */
function changePage(event: MouseEvent): void {
    const link = (event.target as HTMLElement).closest('a[rel]');

    if (
        !link ||
        event.button !== 0 ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }

    event.preventDefault();
    event.stopPropagation();

    // The link still counts the pages of the previous filters.
    if (changingFilters || retryList.value) {
        return;
    }

    load(
        {
            page:
                props.rows.current_page +
                (link.getAttribute('rel') === 'next' ? 1 : -1),
        },
        'page',
    );
}

function changeGroup(value: PlanningGroup): void {
    group.value = value;
    load();
}

/**
 * Page of resources kept when only the period changes: equipment, kit and van rows do not depend on the dates,
 * while the production rows are the productions of the period and the rows of the maintenance filter are the
 * resources with maintenance in the period, so they start again from the first page.
 */
function keptPage(): number | undefined {
    return retryList.value === null &&
        group.value !== 'production' &&
        !maintenanceOnly.value &&
        props.rows.current_page > 1
        ? props.rows.current_page
        : undefined;
}

function setMaintenanceOnly(value: boolean): void {
    maintenanceOnly.value = value;
    load();
}

async function clearFilters(): Promise<void> {
    category.value = '';
    location.value = '';
    search.value = '';
    maintenanceOnly.value = false;
    // Let the search watcher run first, then drop the debounced load it scheduled: one request is enough.
    await nextTick();
    clearTimeout(searchTimer);
    load();
}

let searchTimer: ReturnType<typeof setTimeout> | undefined;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => load(), 350);
});

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
    cancelLoad?.();
});

/** An empty day opens the booking form for that resource, from 09:00 to 17:00 (station time). */
function createAt(row: PlanningRow, date: string): void {
    router.visit(
        create({
            query: {
                starts_at: `${date}T09:00`,
                ends_at: `${date}T17:00`,
                [bookingQueryKey[row.type]]: row.id,
            },
        }),
    );
}
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main class="admin-page flex flex-1 flex-col">
            <PageHeader
                title="Planning"
                eyebrow="Planning par ressource"
                :description="`Occupation du matériel, des kits, des véhicules et des productions de la station, jour par jour (fuseau ${timezone}).`"
            >
                <template #actions>
                    <Button as-child variant="outline">
                        <Link :href="reservationsIndex()">
                            <CalendarDays data-icon="inline-start" />Calendrier
                            des réservations
                        </Link>
                    </Button>
                    <Button v-if="canCreate" as-child>
                        <Link :href="create()">
                            <CalendarPlus data-icon="inline-start" />Nouvelle
                            réservation
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <section
                class="bg-card flex flex-col gap-3 rounded-xl border p-3 shadow-sm"
                aria-label="Affichage et filtres"
            >
                <div
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3"
                >
                    <div
                        v-if="groups.length > 1"
                        class="bg-muted flex w-full gap-1 rounded-lg p-1 sm:w-auto"
                        role="group"
                        aria-label="Regrouper par"
                    >
                        <Button
                            v-for="option in groups"
                            :key="option"
                            type="button"
                            size="sm"
                            :variant="group === option ? 'outline' : 'ghost'"
                            class="flex-1 sm:flex-none"
                            :aria-pressed="group === option"
                            @click="changeGroup(option)"
                        >
                            {{ groupLabels[option] }}
                        </Button>
                    </div>
                    <label
                        v-if="showsMaintenanceFilter"
                        class="flex min-h-9 cursor-pointer items-center gap-2 text-sm font-medium"
                    >
                        <Switch
                            :model-value="maintenanceOnly"
                            @update:model-value="setMaintenanceOnly"
                        />
                        <Wrench
                            class="text-muted-foreground size-4"
                            aria-hidden="true"
                        />
                        Maintenance uniquement
                    </label>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t pt-3">
                    <label class="relative block min-w-full flex-1 sm:min-w-64">
                        <span class="sr-only">Rechercher une ressource</span>
                        <Search
                            class="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                            aria-hidden="true"
                        />
                        <Input
                            v-model="search"
                            type="search"
                            class="h-11 pl-9 sm:h-9"
                            :placeholder="
                                group === 'production'
                                    ? 'Nom ou code de la production'
                                    : group === 'vehicle'
                                      ? 'Plaque ou nom du véhicule'
                                      : 'Numéro d’inventaire, nom, marque…'
                            "
                        />
                    </label>
                    <div v-if="showsCategoryFilter" class="w-full sm:w-56">
                        <NativeSelect
                            v-model="category"
                            aria-label="Catégorie"
                            class="border-input h-11 py-0 shadow-xs sm:h-9"
                            @change="load()"
                        >
                            <option value="">Toutes les catégories</option>
                            <option
                                v-for="option in categories"
                                :key="option.id"
                                :value="String(option.id)"
                            >
                                {{ option.name }}
                            </option>
                        </NativeSelect>
                    </div>
                    <div v-if="showsLocationFilter" class="w-full sm:w-56">
                        <NativeSelect
                            v-model="location"
                            aria-label="Emplacement"
                            class="border-input h-11 py-0 shadow-xs sm:h-9"
                            @change="load()"
                        >
                            <option value="">Tous les emplacements</option>
                            <option
                                v-for="option in locations"
                                :key="option.id"
                                :value="String(option.id)"
                            >
                                {{ option.name }}
                            </option>
                        </NativeSelect>
                    </div>
                    <Button
                        v-if="hasFilters"
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="clearFilters"
                    >
                        <X class="size-4" />Réinitialiser
                    </Button>
                </div>
            </section>

            <EmptyState
                v-if="!groups.length"
                :icon="ChartGantt"
                title="Aucune ressource à afficher"
                description="Votre rôle ne permet pas de consulter le matériel, les kits, les véhicules ni les productions de la station."
            />

            <template v-else>
                <PlanningDayAgenda
                    class="sm:hidden"
                    :rows="rows.data"
                    :bars="bars"
                    :columns="columns"
                    :timezone="timezone"
                    :from="agendaFrom"
                />

                <section class="grid gap-3" :aria-label="groupLabels[group]">
                    <p v-if="!canManage" class="text-muted-foreground text-xs">
                        Les réservations des autres personnes apparaissent comme
                        « Réservé ».
                    </p>
                    <Alert v-if="retryList" variant="destructive">
                        <AlertDescription
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            Les ressources n’ont pas pu être chargées : celles
                            affichées ne correspondent pas à votre choix.
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                @click="retryList?.()"
                            >
                                Réessayer
                            </Button>
                        </AlertDescription>
                    </Alert>
                    <PlanningTimeline
                        :rows="rows.data"
                        :bars="bars"
                        :window="window"
                        :timezone="timezone"
                        :can-create="canCreate"
                        :start="timelineStart"
                        :empty-text="emptyText"
                        :loading="loading"
                        :load-failed="loadFailed"
                        @create="createAt"
                        @view-change="showView"
                    />
                    <SimplePagination
                        label="Pagination des ressources"
                        :current-page="rows.current_page"
                        :last-page="rows.last_page"
                        :prev-url="rows.prev_page_url"
                        :next-url="rows.next_page_url"
                        :summary="rowSummary"
                        :only="['window', 'columns', 'rows', 'bars', 'filters']"
                        preserve-scroll
                        preserve-state
                        @click.capture="changePage"
                    />
                </section>

                <div
                    class="bg-card text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border px-4 py-3 text-xs"
                >
                    <span class="text-foreground font-semibold">Légende</span>
                    <span
                        v-for="(family, key) in legend"
                        :key="key"
                        class="inline-flex items-center gap-1.5"
                    >
                        <span
                            class="timeline-bar size-3 rounded-sm"
                            :class="`timeline-bar-${family.look ?? 'soft'}`"
                            :style="{ '--event-color': family.color }"
                        ></span>
                        {{ family.label }}
                    </span>
                    <span
                        v-if="group === 'production'"
                        class="inline-flex items-center gap-1.5"
                    >
                        <span
                            class="border-primary/25 bg-primary/5 size-3 rounded-sm border border-dashed"
                        ></span>
                        Dates de la production
                    </span>
                </div>
            </template>
        </main>
    </div>
</template>
