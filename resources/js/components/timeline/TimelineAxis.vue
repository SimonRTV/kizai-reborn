<script setup lang="ts">
import { computed } from 'vue';
import type { AxisSegment, TimelineAxis } from './timelineScale';

const props = defineProps<{
    dayWidth: number;
    axis: TimelineAxis;
    /** Days from the start of the domain. */
    todayDay: number;
    /** The stretch that a shift-drag is selecting. */
    selection: { from: number; until: number } | null;
}>();

const emit = defineEmits<{
    (event: 'zoom-to', payload: { offset: number; span: number }): void;
}>();

/** Bottom labels only show on segments wide enough to read them. */
function segmentWidth(segment: AxisSegment): number {
    return segment.span * props.dayWidth;
}

const selectionLabel = computed(() => {
    if (!props.selection) {
        return null;
    }

    const days = Math.max(
        1,
        Math.round(props.selection.until - props.selection.from),
    );

    return `${days} jour${days > 1 ? 's' : ''}`;
});
</script>

<template>
    <div class="relative h-14 select-none" aria-hidden="true">
        <button
            v-for="segment in axis.top"
            :key="segment.key"
            type="button"
            tabindex="-1"
            class="hover:bg-accent/70 absolute top-0 flex h-7 items-center overflow-clip border-s text-xs font-semibold transition-colors"
            :style="{
                left: `${segment.offset * dayWidth}px`,
                width: `${segment.span * dayWidth}px`,
            }"
            :title="`Zoomer sur ${segment.title}`"
            @click="
                emit('zoom-to', { offset: segment.offset, span: segment.span })
            "
        >
            <span
                class="sticky left-[calc(var(--timeline-column)+0.5rem)] truncate px-2 first-letter:uppercase"
                >{{ segment.label }}</span
            >
        </button>

        <div class="bg-border absolute inset-x-0 top-7 h-px" />

        <div
            v-for="segment in axis.bottom"
            :key="segment.key"
            class="border-border/60 text-muted-foreground absolute bottom-0 flex h-7 flex-col items-center justify-center overflow-clip border-s text-[0.6875rem] leading-tight tabular-nums"
            :class="{
                'bg-foreground/[0.03]': segment.isWeekend,
                'text-primary font-semibold': segment.isCurrent,
            }"
            :style="{
                left: `${segment.offset * dayWidth}px`,
                width: `${segment.span * dayWidth}px`,
            }"
            :title="segment.title"
        >
            <template
                v-if="
                    segmentWidth(segment) >= (axis.scale === 'hours' ? 22 : 14)
                "
            >
                <span
                    v-if="segment.secondary"
                    class="text-[0.625rem] opacity-70"
                    >{{ segment.secondary }}</span
                >
                <span class="truncate">{{ segment.label }}</span>
            </template>
        </div>

        <div
            v-if="selection"
            class="border-primary bg-primary/15 absolute inset-y-0 border-x"
            :style="{
                left: `${selection.from * dayWidth}px`,
                width: `${(selection.until - selection.from) * dayWidth}px`,
            }"
        >
            <span
                class="bg-primary text-primary-foreground absolute top-1 left-1/2 -translate-x-1/2 rounded-sm px-1.5 py-0.5 text-[0.625rem] font-medium whitespace-nowrap"
            >
                {{ selectionLabel }}
            </span>
        </div>

        <span
            class="bg-primary text-primary-foreground absolute bottom-0.5 z-10 -translate-x-1/2 rounded-full px-1.5 py-px text-[0.625rem] font-semibold whitespace-nowrap shadow-sm"
            :style="{ left: `${(todayDay + 0.5) * dayWidth}px` }"
            >Aujourd’hui</span
        >

        <slot />
    </div>
</template>
