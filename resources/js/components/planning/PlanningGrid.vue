<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { show as reservationShow } from '@/actions/App/Http/Controllers/ReservationController';
import { cn } from '@/lib/utils';
import type { LaidOutBar } from './planningLayout';
import {
    barTone,
    formatDay,
    formatInstant,
    layoutLanes,
    maintenanceHatch,
    statusLabels,
} from './planningLayout';
import type { PlanningBar, PlanningColumn, PlanningRow } from './types';

/**
 * Light Gantt of the station planning: a sticky resource column, one column per day and the bars of each
 * row on as many lanes as needed. Bars of viewable reservations are links; empty days are buttons that open
 * the booking form for that resource and day.
 */
const props = defineProps<{
    rows: PlanningRow[];
    bars: PlanningBar[];
    columns: PlanningColumn[];
    timezone: string;
    canCreate: boolean;
}>();
const emit = defineEmits<{ create: [row: PlanningRow, date: string] }>();

const days = computed(() => props.columns.length);
/** Narrower days for longer windows; the grid scrolls horizontally once it no longer fits. */
const dayWidth = computed(() =>
    days.value <= 7 ? '7rem' : days.value <= 14 ? '4.5rem' : '2.75rem',
);
const gridStyle = computed(() => ({
    gridTemplateColumns: `var(--planning-label) repeat(${days.value}, minmax(${dayWidth.value}, 1fr))`,
}));
const laneHeight = 2.25;

const rowsWithBars = computed(() => {
    const barsByRow = new Map<string, PlanningBar[]>();

    for (const bar of props.bars) {
        barsByRow.set(bar.row_id, [...(barsByRow.get(bar.row_id) ?? []), bar]);
    }

    return props.rows.map((row, index) => {
        const layout = layoutLanes(barsByRow.get(row.id) ?? []);

        return {
            row,
            bars: layout.bars,
            height: `${layout.lanes * laneHeight + 0.5}rem`,
            heading:
                row.group !== null &&
                (index === 0 || props.rows[index - 1].group !== row.group)
                    ? row.group
                    : null,
        };
    });
});

function percent(offset: number): string {
    return `${(offset / days.value) * 100}%`;
}

function barStyle(bar: LaidOutBar): Record<string, string> {
    return {
        left: percent(bar.offset_start),
        width: `max(${percent(bar.offset_end - bar.offset_start)}, 0.75rem)`,
        top: `${bar.lane * laneHeight + 0.25}rem`,
        height: `${laneHeight - 0.25}rem`,
        ...(bar.kind === 'maintenance' ? maintenanceHatch : {}),
    };
}

function barLabel(bar: PlanningBar, row: PlanningRow): string {
    const period = `du ${formatInstant(bar.starts_at, props.timezone)} au ${
        bar.open_ended
            ? 'retour non planifié'
            : formatInstant(bar.ends_at, props.timezone)
    }`;
    const parts = [
        bar.title,
        bar.kind === 'overdue'
            ? `En retard depuis le ${formatInstant(bar.booked_ends_at ?? bar.ends_at, props.timezone)}`
            : (statusLabels[bar.status] ?? bar.status),
        period,
        bar.responsible ? `Responsable : ${bar.responsible}` : null,
        bar.production
            ? `Production : ${[bar.production.code, bar.production.name].filter(Boolean).join(' · ')}`
            : null,
        bar.vehicle ? `Véhicule : ${bar.vehicle.plate}` : null,
        row.label,
    ];

    return parts.filter(Boolean).join(' · ');
}

function dayLabel(column: PlanningColumn): string {
    return formatDay(column.date, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });
}
</script>

<template>
    <div
        class="bg-card max-h-[75vh] overflow-auto overscroll-x-contain rounded-xl border shadow-sm [--planning-label:9.5rem] sm:[--planning-label:15rem]"
        role="region"
        aria-label="Planning des ressources"
        tabindex="0"
    >
        <div class="grid min-w-max" :style="gridStyle">
            <div
                class="bg-muted text-muted-foreground sticky top-0 left-0 z-30 flex items-end border-r border-b px-3 py-2 text-xs font-semibold tracking-wide uppercase"
            >
                Ressource
            </div>
            <div
                v-for="column in columns"
                :key="column.date"
                class="sticky top-0 z-20 border-b border-l px-1 py-2 text-center text-xs"
                :class="
                    column.is_today
                        ? 'bg-kizai-soft-jade/40 text-kizai-deep-jade dark:bg-kizai-deep-jade dark:text-kizai-soft-jade font-semibold'
                        : column.is_weekend
                          ? 'bg-muted text-muted-foreground'
                          : 'bg-muted text-foreground'
                "
                :aria-label="dayLabel(column)"
            >
                <span class="block text-[11px] tracking-wide uppercase">
                    {{ formatDay(column.date, { weekday: 'short' }) }}
                </span>
                <span class="block tabular-nums">
                    {{
                        formatDay(column.date, {
                            day: 'numeric',
                            month: days > 14 ? undefined : 'short',
                        })
                    }}
                </span>
            </div>

            <template v-for="entry in rowsWithBars" :key="entry.row.id">
                <div
                    v-if="entry.heading"
                    class="bg-muted/60 col-span-full border-b"
                    role="presentation"
                >
                    <p
                        class="text-muted-foreground sticky left-0 w-max px-3 py-1.5 text-xs font-semibold tracking-wide uppercase"
                    >
                        {{ entry.heading }}
                    </p>
                </div>

                <div
                    class="bg-card sticky left-0 z-10 flex min-h-12 flex-col justify-center border-r border-b px-3 py-1.5"
                    :style="{ minHeight: entry.height }"
                >
                    <Link
                        v-if="entry.row.href"
                        :href="entry.row.href"
                        class="hover:text-primary focus-visible:ring-ring min-w-0 rounded-sm outline-none focus-visible:ring-2"
                    >
                        <span class="block truncate text-sm font-medium">{{
                            entry.row.label
                        }}</span>
                    </Link>
                    <span v-else class="block truncate text-sm font-medium">{{
                        entry.row.label
                    }}</span>
                    <span
                        class="text-muted-foreground block truncate text-[11px]"
                    >
                        <span
                            v-if="entry.row.code"
                            class="text-primary font-mono font-semibold"
                            >{{ entry.row.code }}</span
                        >
                        <template v-if="entry.row.code && entry.row.sublabel">
                            ·
                        </template>
                        {{ entry.row.sublabel }}
                    </span>
                </div>

                <div
                    class="relative border-b"
                    :style="{
                        gridColumn: `2 / span ${days}`,
                        minHeight: entry.height,
                    }"
                >
                    <div
                        class="absolute inset-0 grid"
                        :style="{
                            gridTemplateColumns: `repeat(${days}, minmax(0, 1fr))`,
                        }"
                    >
                        <template v-for="column in columns" :key="column.date">
                            <button
                                v-if="canCreate"
                                type="button"
                                class="hover:bg-accent/40 focus-visible:ring-ring border-l transition-colors outline-none focus-visible:ring-2 focus-visible:ring-inset"
                                :class="{
                                    'bg-kizai-soft-jade/15 dark:bg-kizai-soft-jade/10':
                                        column.is_today,
                                    'bg-muted/40':
                                        column.is_weekend && !column.is_today,
                                }"
                                :aria-label="`Réserver ${entry.row.label} le ${dayLabel(column)}`"
                                @click="emit('create', entry.row, column.date)"
                            />
                            <div
                                v-else
                                class="border-l"
                                :class="{
                                    'bg-kizai-soft-jade/15 dark:bg-kizai-soft-jade/10':
                                        column.is_today,
                                    'bg-muted/40':
                                        column.is_weekend && !column.is_today,
                                }"
                            />
                        </template>
                    </div>

                    <div
                        v-if="entry.row.band"
                        class="border-primary/25 bg-primary/5 pointer-events-none absolute inset-y-0 border-x border-dashed"
                        :style="{
                            left: percent(entry.row.band.offset_start),
                            width: percent(
                                entry.row.band.offset_end -
                                    entry.row.band.offset_start,
                            ),
                        }"
                        aria-hidden="true"
                    />

                    <template v-for="bar in entry.bars" :key="bar.id">
                        <Link
                            v-if="bar.can_view_details && bar.reservation_id"
                            :href="reservationShow(bar.reservation_id)"
                            :class="
                                cn(
                                    'focus-visible:ring-ring absolute z-[1] flex min-w-0 items-center gap-1 overflow-hidden rounded-md border px-1.5 text-[11px] font-semibold shadow-xs outline-none hover:brightness-95 focus-visible:ring-2 focus-visible:ring-offset-1',
                                    barTone(bar),
                                    bar.clipped_start && 'rounded-l-none',
                                    bar.clipped_end && 'rounded-r-none',
                                )
                            "
                            :style="barStyle(bar)"
                            :aria-label="barLabel(bar, entry.row)"
                            :title="barLabel(bar, entry.row)"
                        >
                            <ChevronLeft
                                v-if="bar.clipped_start"
                                class="size-3 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ bar.title }}</span>
                            <span
                                v-if="bar.kind === 'overdue'"
                                class="shrink-0 rounded bg-white/20 px-1 text-[10px]"
                                >en retard</span
                            >
                            <ChevronRight
                                v-if="bar.clipped_end"
                                class="ml-auto size-3 shrink-0"
                                aria-hidden="true"
                            />
                        </Link>
                        <div
                            v-else
                            :class="
                                cn(
                                    'focus-visible:ring-ring absolute z-[1] flex min-w-0 items-center gap-1 overflow-hidden rounded-md border px-1.5 text-[11px] font-semibold outline-none focus-visible:ring-2',
                                    barTone(bar),
                                    bar.clipped_start && 'rounded-l-none',
                                    bar.clipped_end && 'rounded-r-none',
                                )
                            "
                            :style="barStyle(bar)"
                            role="note"
                            tabindex="0"
                            :aria-label="barLabel(bar, entry.row)"
                            :title="barLabel(bar, entry.row)"
                        >
                            <ChevronLeft
                                v-if="bar.clipped_start"
                                class="size-3 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ bar.title }}</span>
                            <span
                                v-if="bar.kind === 'overdue'"
                                class="shrink-0 rounded bg-white/20 px-1 text-[10px]"
                                >en retard</span
                            >
                            <ChevronRight
                                v-if="bar.clipped_end"
                                class="ml-auto size-3 shrink-0"
                                aria-hidden="true"
                            />
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </div>
</template>
