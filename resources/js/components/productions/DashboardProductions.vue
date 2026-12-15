<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Clapperboard, MapPin, UserRound } from '@lucide/vue';
import {
    index as productionsIndex,
    show as productionShow,
} from '@/actions/App/Http/Controllers/ProductionController';
import StatusBadge from '@/components/material/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    formatProductionDays,
    productionPhaseLabels,
} from '@/components/productions/productionLabels';
import type { ProductionStatus } from '@/types';

/**
 * Compact dashboard block: productions running today or starting within a week.
 *
 * Managers get every production of the station, members the ones they created, lead or crew on.
 */
export type DashboardProduction = {
    id: string;
    code: string | null;
    name: string;
    client: string | null;
    status: ProductionStatus;
    phase: 'current' | 'upcoming';
    starts_on: string;
    ends_on: string;
    location_name: string | null;
    lead_user: { id: number; name: string } | null;
    reservations_count: number;
};

defineProps<{
    productions: DashboardProduction[];
    /** Members only follow their own productions. */
    personal?: boolean;
}>();
</script>

<template>
    <section
        v-if="productions.length"
        aria-labelledby="dashboard-productions-title"
        class="bg-card overflow-hidden rounded-xl border shadow-sm"
    >
        <div
            class="flex items-center justify-between gap-3 border-b p-4 md:p-5"
        >
            <div class="flex min-w-0 items-center gap-3">
                <span
                    class="bg-primary/10 text-primary flex size-10 shrink-0 items-center justify-center rounded-lg"
                >
                    <Clapperboard class="size-5" aria-hidden="true" />
                </span>
                <div class="min-w-0">
                    <h2 id="dashboard-productions-title" class="font-semibold">
                        {{
                            personal
                                ? 'Mes productions en cours et à venir'
                                : 'Productions en cours et à venir'
                        }}
                    </h2>
                    <p class="text-muted-foreground text-xs">
                        Aujourd’hui et les 7 prochains jours
                    </p>
                </div>
            </div>
            <Button as-child variant="outline" size="sm" class="shrink-0">
                <Link :href="productionsIndex()">
                    Toutes<ArrowRight
                        data-icon="inline-end"
                        aria-hidden="true"
                    />
                </Link>
            </Button>
        </div>
        <ul class="divide-y">
            <li v-for="production in productions" :key="production.id">
                <Link
                    :href="productionShow(production.id)"
                    class="hover:bg-muted/50 flex min-h-14 flex-wrap items-center justify-between gap-x-4 gap-y-1 p-4 transition"
                >
                    <div class="min-w-0">
                        <p class="truncate font-medium">
                            <span
                                v-if="production.code"
                                class="text-primary font-mono text-xs font-semibold"
                                >{{ production.code }}
                            </span>
                            {{ production.name }}
                        </p>
                        <p
                            class="text-muted-foreground mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs"
                        >
                            <span class="tabular-nums">{{
                                formatProductionDays(
                                    production.starts_on,
                                    production.ends_on,
                                )
                            }}</span>
                            <span
                                v-if="production.location_name"
                                class="inline-flex items-center gap-1"
                            >
                                <MapPin class="size-3.5" aria-hidden="true" />{{
                                    production.location_name
                                }}
                            </span>
                            <span
                                v-if="production.lead_user"
                                class="inline-flex items-center gap-1"
                            >
                                <UserRound
                                    class="size-3.5"
                                    aria-hidden="true"
                                />{{ production.lead_user.name }}
                            </span>
                            <span
                                >{{
                                    production.reservations_count
                                }}
                                réservation(s)</span
                            >
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <span
                            class="text-xs font-semibold"
                            :class="
                                production.phase === 'current'
                                    ? 'text-kizai-jade'
                                    : 'text-muted-foreground'
                            "
                            >{{ productionPhaseLabels[production.phase] }}</span
                        >
                        <StatusBadge :value="production.status" />
                    </div>
                </Link>
            </li>
        </ul>
    </section>
</template>
