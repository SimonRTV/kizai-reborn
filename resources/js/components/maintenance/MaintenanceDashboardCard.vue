<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CalendarClock } from '@lucide/vue';
import { index as maintenanceIndex } from '@/actions/App/Http/Controllers/MaintenanceController';
import { Button } from '@/components/ui/button';

/**
 * "Maintenance" card of the management dashboard: preventive work to plan, late work, equipment out of
 * service and equipment whose expected return has passed. Every figure links to its tab of the
 * maintenance page.
 */
defineProps<{
    summary: {
        due: number;
        overdue: number;
        in_progress: number;
        late: number;
    };
}>();
</script>

<template>
    <article class="bg-card overflow-hidden rounded-xl border shadow-sm">
        <div class="flex items-center justify-between gap-3 p-5">
            <div class="flex items-center gap-3">
                <CalendarClock class="text-primary size-5" />
                <div>
                    <h2 class="font-semibold">Maintenance</h2>
                    <p class="text-muted-foreground text-xs">
                        Entretiens préventifs et immobilisations
                    </p>
                </div>
            </div>
            <Button
                as-child
                variant="ghost"
                size="sm"
                class="min-h-11 sm:min-h-9"
            >
                <Link :href="maintenanceIndex()">Tout voir</Link>
            </Button>
        </div>
        <div class="grid grid-cols-2 divide-x divide-y border-t">
            <Link
                :href="maintenanceIndex()"
                class="hover:bg-muted/50 flex min-h-20 flex-col justify-center p-4 transition"
            >
                <span class="text-muted-foreground text-xs">À prévoir</span>
                <span class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ summary.due }}
                </span>
            </Link>
            <Link
                :href="maintenanceIndex()"
                class="hover:bg-muted/50 flex min-h-20 flex-col justify-center p-4 transition"
                :class="{ 'bg-kizai-terracotta/5': summary.overdue > 0 }"
            >
                <span class="text-muted-foreground text-xs">En retard</span>
                <span
                    class="mt-1 text-2xl font-semibold tabular-nums"
                    :class="{ 'text-kizai-terracotta': summary.overdue > 0 }"
                >
                    {{ summary.overdue }}
                </span>
            </Link>
            <Link
                :href="maintenanceIndex({ query: { tab: 'in_progress' } })"
                class="hover:bg-muted/50 flex min-h-20 flex-col justify-center p-4 transition"
            >
                <span class="text-muted-foreground text-xs">En cours</span>
                <span class="mt-1 text-2xl font-semibold tabular-nums">
                    {{ summary.in_progress }}
                </span>
            </Link>
            <Link
                :href="maintenanceIndex({ query: { tab: 'in_progress' } })"
                class="hover:bg-muted/50 flex min-h-20 flex-col justify-center p-4 transition"
                :class="{ 'bg-kizai-terracotta/5': summary.late > 0 }"
            >
                <span class="text-muted-foreground text-xs"
                    >Retour dépassé</span
                >
                <span
                    class="mt-1 text-2xl font-semibold tabular-nums"
                    :class="{ 'text-kizai-terracotta': summary.late > 0 }"
                >
                    {{ summary.late }}
                </span>
            </Link>
        </div>
    </article>
</template>
