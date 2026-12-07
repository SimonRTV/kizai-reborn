<script setup lang="ts">
import { computed } from 'vue';
import { addDays } from './timelineDates';
import { formatAxisDay } from './timelineScale';

/**
 * The day under the pointer, as a line over the lanes or as a label on the scale. It reads the day
 * itself, so that a move of the mouse updates this and nothing around it, and it rides on a transform:
 * moved by `left`, a line as tall as the lanes has that whole strip painted again on every move.
 */
const props = defineProps<{
    /** Read here rather than handed over as a value, which would render the parent on every move. */
    day: () => number | null;
    dayWidth: number;
    hidden: boolean;
    /** With a start of the domain it shows as the label on the scale; without, as the line. */
    domainStart?: string;
}>();

const left = computed(() => {
    const day = props.day();

    return day === null ? null : day * props.dayWidth;
});
const shownDay = computed(() => {
    const day = props.day();

    return day === null ? null : Math.floor(day);
});
const label = computed(() =>
    shownDay.value === null || !props.domainStart
        ? null
        : formatAxisDay(addDays(props.domainStart, shownDay.value)),
);
</script>

<template>
    <template v-if="left !== null && !hidden">
        <span
            v-if="domainStart"
            class="bg-foreground text-background absolute top-0.5 left-0 z-20 -translate-x-1/2 rounded-sm px-1.5 py-0.5 text-[0.625rem] font-medium whitespace-nowrap tabular-nums shadow-sm will-change-transform"
            :style="{ transform: `translateX(${left}px)` }"
            >{{ label }}</span
        >
        <div
            v-else
            class="bg-foreground/30 pointer-events-none absolute inset-y-0 left-0 w-px will-change-transform"
            :style="{ transform: `translateX(${left}px)` }"
        />
    </template>
</template>
