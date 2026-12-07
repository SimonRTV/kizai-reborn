<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CalendarX2, ChevronRight } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { show as reservationShow } from '@/actions/App/Http/Controllers/ReservationController';
import { cn } from '@/lib/utils';
import {
    barTone,
    formatDay,
    formatInstant,
    maintenanceHatch,
    statusLabels,
} from './planningLayout';
import type { PlanningBar, PlanningColumn, PlanningRow } from './types';

/**
 * Condensed « agenda du jour » for phones: what occupies the resources of the page on one of the days in sight
 * on the timeline (two weeks at most).
 */
const props = defineProps<{
    rows: PlanningRow[];
    bars: PlanningBar[];
    columns: PlanningColumn[];
    timezone: string;
    /** The first day to offer. */
    from: string;
}>();

const shownColumns = computed(() =>
    props.columns.filter((column) => column.date >= props.from).slice(0, 14),
);

function defaultDay(): string {
    return (
        shownColumns.value.find((column) => column.is_today)?.date ??
        shownColumns.value[0]?.date ??
        ''
    );
}

const selectedDay = ref(defaultDay());

watch(
    () => shownColumns.value.map((column) => column.date),
    (dates) => {
        if (!dates.includes(selectedDay.value)) {
            selectedDay.value = defaultDay();
        }
    },
);

const selectedIndex = computed(() =>
    props.columns.findIndex((column) => column.date === selectedDay.value),
);
const rowsById = computed(
    () => new Map(props.rows.map((row) => [row.id, row])),
);
const entries = computed(() => {
    const index = selectedIndex.value;

    if (index < 0) {
        return [];
    }

    return props.bars
        .filter((bar) => bar.offset_start < index + 1 && bar.offset_end > index)
        .map((bar) => ({ bar, row: rowsById.value.get(bar.row_id) }))
        .filter(
            (entry): entry is { bar: PlanningBar; row: PlanningRow } =>
                entry.row !== undefined,
        )
        .sort((first, second) =>
            first.bar.starts_at.localeCompare(second.bar.starts_at),
        );
});

function period(bar: PlanningBar): string {
    const end = bar.open_ended
        ? 'retour non planifié'
        : formatInstant(bar.ends_at, props.timezone);

    return `${formatInstant(bar.starts_at, props.timezone)} → ${end}`;
}
</script>

<template>
    <section
        class="grid grid-cols-1 gap-3"
        aria-labelledby="planning-day-agenda-title"
    >
        <div class="flex items-baseline justify-between gap-2">
            <h2 id="planning-day-agenda-title" class="font-semibold">
                Agenda du jour
            </h2>
            <p class="text-muted-foreground text-xs first-letter:uppercase">
                {{
                    selectedDay
                        ? formatDay(selectedDay, {
                              weekday: 'long',
                              day: 'numeric',
                              month: 'long',
                          })
                        : ''
                }}
            </p>
        </div>
        <div
            class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1"
            role="group"
            aria-label="Jour affiché"
        >
            <button
                v-for="column in shownColumns"
                :key="column.date"
                type="button"
                class="focus-visible:ring-ring flex min-h-11 min-w-12 shrink-0 flex-col items-center justify-center rounded-lg border px-2 text-xs outline-none focus-visible:ring-2"
                :class="
                    column.date === selectedDay
                        ? 'bg-primary text-primary-foreground border-primary'
                        : column.is_today
                          ? 'border-kizai-jade bg-kizai-soft-jade/20'
                          : 'bg-card'
                "
                :aria-pressed="column.date === selectedDay"
                :aria-label="
                    formatDay(column.date, {
                        weekday: 'long',
                        day: 'numeric',
                        month: 'long',
                    })
                "
                @click="selectedDay = column.date"
            >
                <span class="uppercase">{{
                    formatDay(column.date, { weekday: 'short' })
                }}</span>
                <span class="font-semibold tabular-nums">{{
                    formatDay(column.date, { day: 'numeric' })
                }}</span>
            </button>
        </div>

        <ul v-if="entries.length" class="bg-card divide-y rounded-xl border">
            <li v-for="entry in entries" :key="entry.bar.id">
                <component
                    :is="
                        entry.bar.can_view_details && entry.bar.reservation_id
                            ? Link
                            : 'div'
                    "
                    v-bind="
                        entry.bar.can_view_details && entry.bar.reservation_id
                            ? {
                                  href: reservationShow(
                                      entry.bar.reservation_id,
                                  ).url,
                              }
                            : {}
                    "
                    class="flex min-h-14 items-center gap-3 p-3"
                >
                    <span
                        :class="
                            cn(
                                'h-10 w-1.5 shrink-0 rounded-full border',
                                barTone(entry.bar),
                            )
                        "
                        :style="
                            entry.bar.kind === 'maintenance'
                                ? maintenanceHatch
                                : undefined
                        "
                        aria-hidden="true"
                    />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium">{{
                            entry.bar.title
                        }}</span>
                        <span
                            class="text-muted-foreground block truncate text-xs"
                        >
                            {{ entry.row.code ? `${entry.row.code} · ` : ''
                            }}{{ entry.row.label }}
                        </span>
                        <span
                            class="block text-xs tabular-nums"
                            :class="
                                entry.bar.kind === 'overdue'
                                    ? 'text-kizai-terracotta font-medium'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{
                                entry.bar.kind === 'overdue'
                                    ? 'En retard'
                                    : (statusLabels[entry.bar.status] ??
                                      entry.bar.status)
                            }}
                            · {{ period(entry.bar) }}
                        </span>
                    </span>
                    <ChevronRight
                        v-if="
                            entry.bar.can_view_details &&
                            entry.bar.reservation_id
                        "
                        class="text-muted-foreground size-4 shrink-0"
                        aria-hidden="true"
                    />
                </component>
            </li>
        </ul>
        <div
            v-else
            class="bg-card text-muted-foreground flex items-center gap-3 rounded-xl border border-dashed p-4 text-sm"
        >
            <CalendarX2 class="size-5 shrink-0" aria-hidden="true" />
            Rien de prévu ce jour-là pour les ressources de cette page.
        </div>
    </section>
</template>
