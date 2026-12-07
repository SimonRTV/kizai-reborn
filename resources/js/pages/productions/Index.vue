<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    CalendarDays,
    Clapperboard,
    MapPin,
    Plus,
    Search,
    UserRound,
    UsersRound,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import {
    create,
    index,
    show,
} from '@/actions/App/Http/Controllers/ProductionController';
import { EmptyState, PageHeader } from '@/components/application';
import SimplePagination from '@/components/material/SimplePagination.vue';
import StatusBadge from '@/components/material/StatusBadge.vue';
import {
    formatProductionDays,
    productionPhaseLabels,
} from '@/components/productions/productionLabels';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useInstantItemSearch } from '@/composables/useInstantItemSearch';
import type { Production, ProductionPhase, UserReference } from '@/types';
import type { Pagination } from '@/types/pagination';

type Period = 'open' | 'upcoming' | 'current' | 'finished' | 'archived';

type ProductionCard = Production & {
    phase: ProductionPhase;
    lead_user: UserReference | null;
    crew_count: number;
    reservations_count: number;
};

const props = defineProps<{
    productions: Pagination<ProductionCard> & {
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { period: Period; search: string | null };
    counts: Record<Period, number>;
    canCreate: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Productions', href: index() }],
    },
});

const periods: Array<{ value: Period; label: string }> = [
    { value: 'open', label: 'En cours et à venir' },
    { value: 'current', label: 'En cours' },
    { value: 'upcoming', label: 'À venir' },
    { value: 'finished', label: 'Terminées' },
    { value: 'archived', label: 'Archivées' },
];

const search = ref(props.filters.search ?? '');

watch(
    () => props.filters.search,
    (value) => {
        if ((value ?? '') !== search.value.trim()) {
            search.value = value ?? '';
        }
    },
);

function query(period: Period = props.filters.period) {
    return {
        ...(period === 'open' ? {} : { period }),
        ...(search.value.trim() ? { search: search.value.trim() } : {}),
    };
}

function applySearch(): void {
    if (search.value.trim() === (props.filters.search ?? '')) {
        return;
    }

    router.get(index().url, query(), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

useInstantItemSearch(search, applySearch);
</script>

<template>
    <div class="flex flex-1 flex-col">
        <main
            class="admin-page mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6 lg:p-8"
        >
            <PageHeader
                title="Productions"
                description="Tournages et émissions de la station : chaque production regroupe ses réservations, son équipe et son manifeste de matériel."
            >
                <template v-if="canCreate" #actions>
                    <Button as-child class="min-h-11">
                        <Link :href="create()">
                            <Plus data-icon="inline-start" />Nouvelle production
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <section
                class="bg-card grid gap-3 rounded-xl border p-3 shadow-sm sm:p-4"
            >
                <nav
                    class="flex gap-2 overflow-x-auto pb-1"
                    aria-label="Période des productions"
                >
                    <Button
                        v-for="period in periods"
                        :key="period.value"
                        as-child
                        size="sm"
                        class="min-h-11 shrink-0"
                        :variant="
                            filters.period === period.value
                                ? 'secondary'
                                : 'ghost'
                        "
                    >
                        <Link
                            :href="index({ query: query(period.value) })"
                            preserve-state
                            :aria-current="
                                filters.period === period.value
                                    ? 'page'
                                    : undefined
                            "
                        >
                            {{ period.label }}
                            <span
                                class="text-muted-foreground text-xs tabular-nums"
                                >{{ counts[period.value] }}</span
                            >
                        </Link>
                    </Button>
                </nav>
                <form
                    class="relative"
                    role="search"
                    @submit.prevent="applySearch"
                >
                    <label for="production-search" class="sr-only"
                        >Rechercher une production</label
                    >
                    <Search
                        class="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        id="production-search"
                        v-model="search"
                        type="search"
                        class="min-h-11 pl-9"
                        placeholder="Nom, code, client ou lieu…"
                        enterkeyhint="search"
                    />
                </form>
            </section>

            <section
                v-if="productions.data.length"
                class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
                aria-label="Liste des productions"
            >
                <Link
                    v-for="production in productions.data"
                    :key="production.id"
                    :href="show(production.id)"
                    class="bg-card hover:border-primary focus-visible:ring-ring/50 flex flex-col gap-4 rounded-xl border p-5 shadow-sm transition outline-none focus-visible:ring-[3px]"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p
                                v-if="production.code"
                                class="text-primary font-mono text-xs font-semibold"
                            >
                                {{ production.code }}
                            </p>
                            <h2 class="truncate text-lg font-semibold">
                                {{ production.name }}
                            </h2>
                            <p
                                v-if="production.client"
                                class="text-muted-foreground truncate text-sm"
                            >
                                {{ production.client }}
                            </p>
                        </div>
                        <StatusBadge :value="production.status" />
                    </div>
                    <dl class="text-muted-foreground grid gap-2 text-sm">
                        <div class="flex items-center gap-2">
                            <CalendarDays
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <dt class="sr-only">Dates</dt>
                            <dd class="tabular-nums">
                                {{
                                    formatProductionDays(
                                        production.starts_on,
                                        production.ends_on,
                                    )
                                }}
                            </dd>
                        </div>
                        <div
                            v-if="production.location_name"
                            class="flex items-center gap-2"
                        >
                            <MapPin
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <dt class="sr-only">Lieu</dt>
                            <dd class="truncate">
                                {{ production.location_name }}
                            </dd>
                        </div>
                        <div class="flex items-center gap-2">
                            <UserRound
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <dt class="sr-only">Chef de production</dt>
                            <dd class="truncate">
                                {{
                                    production.lead_user?.name ??
                                    'Sans chef de production'
                                }}
                            </dd>
                        </div>
                    </dl>
                    <div
                        class="mt-auto flex flex-wrap items-center justify-between gap-2 border-t pt-3 text-xs"
                    >
                        <span
                            class="font-semibold"
                            :class="
                                production.phase === 'current'
                                    ? 'text-kizai-jade'
                                    : 'text-muted-foreground'
                            "
                            >{{ productionPhaseLabels[production.phase] }}</span
                        >
                        <span
                            class="text-muted-foreground inline-flex items-center gap-3"
                        >
                            <span class="inline-flex items-center gap-1">
                                <UsersRound
                                    class="size-3.5"
                                    aria-hidden="true"
                                />{{ production.crew_count }} en équipe
                            </span>
                            <span
                                >{{
                                    production.reservations_count
                                }}
                                réservation(s)</span
                            >
                        </span>
                    </div>
                </Link>
            </section>

            <EmptyState
                v-else
                :icon="Clapperboard"
                title="Aucune production ne correspond"
                :description="
                    filters.search
                        ? 'Modifiez la recherche ou changez de période.'
                        : 'Créez une production pour regrouper les réservations d’un tournage ou d’une émission.'
                "
            >
                <template v-if="canCreate" #actions>
                    <Button as-child class="min-h-11">
                        <Link :href="create()">
                            <Plus data-icon="inline-start" />Nouvelle production
                        </Link>
                    </Button>
                </template>
            </EmptyState>

            <SimplePagination
                label="Pagination des productions"
                :current-page="productions.current_page"
                :last-page="productions.last_page"
                :prev-url="productions.prev_page_url"
                :next-url="productions.next_page_url"
                :summary="`${productions.from ?? 0}–${productions.to ?? 0} sur ${productions.total} productions`"
            />
        </main>
    </div>
</template>
