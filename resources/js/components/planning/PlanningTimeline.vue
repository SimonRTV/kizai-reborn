<script setup lang="ts">
import { computed } from 'vue';
import Timeline from '@/components/timeline/Timeline.vue';
import type {
    TimelineLayout,
    TimelineRange,
    TimelineRowInput,
} from '@/components/timeline/timelineScale';
import {
    planningEvents,
    planningFamilies,
    planningTimelineRows,
} from './planningLayout';
import type { PlanningBar, PlanningRow, PlanningWindow } from './types';

/**
 * The station planning on the shared timeline: a row per resource, free or not, and what occupies it.
 * Bars of viewable reservations are links; a click on a free day asks for a booking.
 */
const props = defineProps<{
    rows: PlanningRow[];
    bars: PlanningBar[];
    window: PlanningWindow;
    timezone: string;
    canCreate: boolean;
    /** The first day to show. */
    start: string;
    /** With no resource at all. */
    emptyText: string;
    loading: boolean;
    loadFailed: boolean;
}>();
const emit = defineEmits<{
    create: [row: PlanningRow, date: string];
    viewChange: [view: TimelineRange];
}>();

const text = computed(() => ({
    regionLabel: 'Planning des ressources',
    rowNoun: 'Ressource',
    empty: props.emptyText,
    fit: 'Ajuster aux réservations',
    flaggedCount: (count: number): string => `${count} en retard`,
    flagged: 'Retour en retard',
    pick: 'Réserver',
}));

const events = computed(() =>
    planningEvents(props.bars, props.window.from, props.timezone),
);
const range = computed<TimelineRange>(() => ({
    from: props.window.from,
    until: props.window.to,
}));
const overdueIds = computed(
    () =>
        new Set(
            props.bars
                .filter((bar) => bar.kind === 'overdue')
                .map((bar) => bar.id),
        ),
);

function layoutRows(layout: TimelineLayout): TimelineRowInput[] {
    return planningTimelineRows(
        props.rows,
        props.bars,
        events.value,
        props.window.from,
        layout,
    );
}

function pick({ rowKey, date }: { rowKey: string; date: string }): void {
    const row = props.rows.find((candidate) => candidate.id === rowKey);

    if (row) {
        emit('create', row, date);
    }
}
</script>

<template>
    <Timeline
        :events="events"
        :layout-rows="layoutRows"
        :families="planningFamilies"
        :today="window.today"
        :initial-start="start"
        storage-key="kizai:planning:timeline"
        :text="text"
        :flagged-ids="overdueIds"
        :range="range"
        :loading="loading"
        :load-failed="loadFailed"
        :pickable="canCreate"
        @pick="pick"
        @view-change="emit('viewChange', $event)"
    />
</template>
