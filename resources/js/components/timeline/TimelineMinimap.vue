<script setup lang="ts">
import { computed, ref } from 'vue';
import { addDays, daysBetween } from './timelineDates';
import {
    MIN_VISIBLE_DAYS,
    densityByWeek,
    familyOf,
    overviewMonths,
    overviewRange,
    type TimelineRange,
    type TimelineEvent,
    type TimelineFamily,
} from './timelineScale';

const props = defineProps<{
    events: TimelineEvent[];
    today: string;
    families: Record<string, TimelineFamily>;
    /** The period rows are loaded for, hatched around; none when everything is at hand. */
    loaded?: TimelineRange;
    visibleFrom: string;
    visibleUntil: string;
    loading: boolean;
}>();

const emit = defineEmits<{
    /** Asks for a stretch of the overview on screen; with no `days` the zoom stays as it is. */
    (event: 'view', payload: { from: string; days: number | null }): void;
}>();

const dragging = ref(false);

/** Holds still during a drag, whose days are counted from it. The same object while the period stays, so that moving the brush draws nothing but the brush. */
const range = computed<TimelineRange>((previous) => {
    if (dragging.value && previous) {
        return previous;
    }

    const visible = { from: props.visibleFrom, until: props.visibleUntil };
    const next = overviewRange(props.today, props.loaded ?? visible, visible);

    return previous?.from === next.from && previous.until === next.until
        ? previous
        : next;
});
const days = computed(
    () => daysBetween(range.value.from, range.value.until) + 1,
);
const months = computed(() => overviewMonths(range.value));
const percent = (day: number): number => (day / days.value) * 100;

const density = computed(() => {
    const { buckets, peak } = densityByWeek(
        props.events,
        range.value.from,
        days.value,
    );
    const known = Object.keys(props.families);

    return buckets
        .filter((bucket) => bucket.total > 0)
        .map((bucket) => {
            let stacked = 0;

            return {
                offset: bucket.offset,
                segments: [
                    ...known.filter((family) => bucket.counts[family]),
                    ...Object.keys(bucket.counts).filter(
                        (family) => !known.includes(family),
                    ),
                ].map((family) => {
                    const height = ((bucket.counts[family] ?? 0) / peak) * 100;
                    const segment = {
                        family,
                        height,
                        bottom: stacked,
                        color: familyOf(props.families, family).color,
                    };

                    stacked += height;

                    return segment;
                }),
            };
        });
});

const brush = computed(() => ({
    left: percent(daysBetween(range.value.from, props.visibleFrom)),
    width: percent(daysBetween(props.visibleFrom, props.visibleUntil) + 1),
}));
const todayLeft = computed(() =>
    percent(daysBetween(range.value.from, props.today) + 0.5),
);

/** Stretches of the overview whose rows are not loaded, hatched like the lanes. */
const unloaded = computed(() => {
    if (!props.loaded) {
        return [];
    }

    const before = daysBetween(range.value.from, props.loaded.from);
    const after = daysBetween(range.value.from, props.loaded.until) + 1;

    return [
        before > 0 ? { offset: 0, span: before } : null,
        after < days.value ? { offset: after, span: days.value - after } : null,
    ].filter((band) => band !== null);
});

const track = ref<HTMLElement | null>(null);
type Drag = {
    mode: 'move' | 'start' | 'end';
    pointerDay: number;
    from: number;
    span: number;
};
let drag: Drag | null = null;

function dayAt(clientX: number): number {
    const rect = track.value?.getBoundingClientRect();

    return rect && rect.width > 0
        ? ((clientX - rect.left) / rect.width) * days.value
        : 0;
}

function emitView(from: number, span: number, resizing: boolean): void {
    const clampedFrom = Math.max(0, Math.min(days.value - span, from));

    emit('view', {
        from: addDays(range.value.from, Math.round(clampedFrom)),
        days: resizing ? span : null,
    });
}

function start(event: PointerEvent, mode: Drag['mode']): void {
    event.preventDefault();
    event.stopPropagation();

    const from = daysBetween(range.value.from, props.visibleFrom);
    const span = daysBetween(props.visibleFrom, props.visibleUntil) + 1;
    const pointerDay = dayAt(event.clientX);

    drag = { mode, pointerDay, from, span };
    dragging.value = true;
    track.value?.setPointerCapture(event.pointerId);
}

/** A press on the track outside the brush centres the view there and keeps dragging it. */
function press(event: PointerEvent): void {
    const span = daysBetween(props.visibleFrom, props.visibleUntil) + 1;
    const from = dayAt(event.clientX) - span / 2;

    emitView(from, span, false);
    drag = { mode: 'move', pointerDay: dayAt(event.clientX), from, span };
    dragging.value = true;
    track.value?.setPointerCapture(event.pointerId);
}

function move(event: PointerEvent): void {
    if (!drag) {
        return;
    }

    const delta = dayAt(event.clientX) - drag.pointerDay;

    if (drag.mode === 'move') {
        emitView(drag.from + delta, drag.span, false);
    } else if (drag.mode === 'start') {
        const from = Math.min(
            drag.from + delta,
            drag.from + drag.span - MIN_VISIBLE_DAYS,
        );

        emitView(from, drag.span + (drag.from - from), true);
    } else {
        emitView(
            drag.from,
            Math.max(MIN_VISIBLE_DAYS, drag.span + delta),
            true,
        );
    }
}

function end(): void {
    drag = null;
    dragging.value = false;
}
</script>

<template>
    <div
        class="bg-muted/40 hidden border-t px-3 py-2 select-none sm:block"
        aria-hidden="true"
    >
        <div
            ref="track"
            class="bg-background relative h-9 cursor-pointer touch-none overflow-hidden rounded-md border"
            @pointerdown="press"
            @pointermove="move"
            @pointerup="end"
            @pointercancel="end"
        >
            <div v-memo="[months, unloaded, days, loading]" class="contents">
                <div
                    v-for="month in months"
                    :key="month.key"
                    class="border-border/50 text-muted-foreground pointer-events-none absolute inset-y-0 overflow-hidden border-s ps-1 pt-px text-[0.5625rem] leading-3 whitespace-nowrap"
                    :class="{
                        'text-foreground font-semibold':
                            month.key.endsWith('-01-01'),
                    }"
                    :style="{
                        left: `${percent(month.offset)}%`,
                        width: `${percent(month.span)}%`,
                    }"
                >
                    {{ month.label }}
                </div>

                <div
                    v-for="band in unloaded"
                    :key="band.offset"
                    class="timeline-unloaded pointer-events-none absolute inset-y-0"
                    :class="{ 'timeline-unloaded-active': loading }"
                    :style="{
                        left: `${percent(band.offset)}%`,
                        width: `${percent(band.span)}%`,
                    }"
                />
            </div>

            <div
                v-memo="[density, days]"
                class="pointer-events-none absolute inset-x-0 top-3 bottom-0"
            >
                <div
                    v-for="week in density"
                    :key="week.offset"
                    class="absolute inset-y-0"
                    :style="{
                        left: `${percent(week.offset)}%`,
                        width: `calc(${percent(7)}% - 1px)`,
                    }"
                >
                    <div
                        v-for="segment in week.segments"
                        :key="segment.family"
                        class="absolute inset-x-0 opacity-80"
                        :style="{
                            bottom: `${segment.bottom}%`,
                            height: `${segment.height}%`,
                            backgroundColor: segment.color,
                        }"
                    />
                </div>
            </div>

            <div
                class="bg-primary pointer-events-none absolute inset-y-0 w-0.5"
                :style="{ left: `${todayLeft}%` }"
            />

            <div
                class="border-primary bg-primary/10 hover:bg-primary/15 absolute inset-y-0 cursor-grab rounded-[3px] border-2 transition-colors"
                :class="{ 'bg-primary/20 cursor-grabbing': dragging }"
                :style="{ left: `${brush.left}%`, width: `${brush.width}%` }"
                data-brush
                @pointerdown="start($event, 'move')"
            >
                <div
                    class="absolute inset-y-0 -left-1 w-2 cursor-ew-resize"
                    data-brush-start
                    @pointerdown="start($event, 'start')"
                />
                <div
                    class="absolute inset-y-0 -right-1 w-2 cursor-ew-resize"
                    data-brush-end
                    @pointerdown="start($event, 'end')"
                />
            </div>
        </div>
    </div>
</template>
