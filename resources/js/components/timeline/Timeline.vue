<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    ChevronsDownUp,
    ChevronsUpDown,
    Expand,
    Keyboard,
    Maximize,
    Minimize,
    Minus,
    Plus,
    SlidersHorizontal,
} from '@lucide/vue';
import {
    useElementSize,
    useMediaQuery,
    useStorage,
    watchDebounced,
} from '@vueuse/core';
import { SliderRange, SliderRoot, SliderThumb, SliderTrack } from 'reka-ui';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import TimelineAxis from './TimelineAxis.vue';
import TimelineCard from './TimelineCard.vue';
import TimelineCursor from './TimelineCursor.vue';
import TimelineMinimap from './TimelineMinimap.vue';
import TimelineRow from './TimelineRow.vue';
import { addDays } from './timelineDates';
import {
    MIN_LABELLED_DAY_WIDTH,
    TIMELINE_PRESETS,
    axisTier,
    eventsExtent,
    fitView,
    flaggedBars,
    formatPeriod,
    labelRoomDays,
    matchingPreset,
    sliderToZoom,
    timelineAxis,
    timelineEntries,
    unloadedBands,
    visibleSlice,
    weekendBands,
    zoomStep,
    zoomToSlider,
    type TimelineRange,
    type TimelineBar,
    type TimelineEvent,
    type TimelineFamily,
    type TimelineLayout,
    type TimelineRowInput,
    type TimelineRowModel,
} from './timelineScale';
import { useTimelineGestures } from './useTimelineGestures';
import { useTimelineViewport } from './useTimelineViewport';

/**
 * A timeline to scroll and zoom through, ported from Kano. It knows nothing of what it shows: the page
 * says what its rows are, in which order, and how its families of events look. Events are fetched as
 * the view moves: the days outside `range` are hatched, so that they never look free.
 */
const props = defineProps<{
    /** The events drawn on the rows. */
    events: TimelineEvent[];
    /** The rows in the order to show them, for the whole domain. */
    layoutRows: (layout: TimelineLayout) => TimelineRowInput[];
    families: Record<string, TimelineFamily>;
    today: string;
    /** Where to open, as `Y-m-d`. */
    initialStart: string;
    /** The prefix of everything remembered: `${storageKey}-column`, `-overview`, `-collapsed`, `-visible-days`. */
    storageKey: string;
    text: {
        regionLabel: string;
        /** The header of the label column. */
        rowNoun: string;
        /** With no row at all. */
        empty: string;
        /** The zoom button that frames the events. */
        fit: string;
        /** The button that walks through the flagged events. */
        flaggedCount: (count: number) => string;
        /** On the hover card of a flagged event. */
        flagged: string;
        /** What a click on a free day does, when days are clickable. */
        pick?: string;
    };
    /** Events to point out, e.g. overdue equipment. */
    flaggedIds?: Set<string>;
    /** The period the events are loaded for. */
    range: TimelineRange;
    /** Whether the page is fetching events. */
    loading?: boolean;
    /** Whether the last fetch failed, so the days on screen may be missing. */
    loadFailed?: boolean;
    /** Whether a click on a day of a row means something to the page. */
    pickable?: boolean;
}>();

const emit = defineEmits<{
    /** A day clicked on a row, or the first day in sight with the button of the row. */
    pick: [payload: { rowKey: string; date: string }];
    /** The days on screen once the view has settled, the first and the last included. */
    viewChange: [payload: TimelineRange];
}>();

const AXIS_HEIGHT = 56;
const LANE_HEIGHT = 24;
const LANE_PADDING = 12;
const MIN_ROW_HEIGHT = 48;
/** Narrower days are too small to aim at. */
const MIN_PICK_DAY_WIDTH = 10;
const DEFAULT_COLUMN = 260;
const COLLAPSED_ROW_HEIGHT = 36;
const GROUP_ROW_HEIGHT = 30;
const ROW_OVERSCAN = 400;
/** How long a change of zoom waits before bars are put back on lanes, which moves rows. */
const LAYOUT_DELAY_MS = 140;
const HOVER_DELAY_MS = 120;
const MIN_COLUMN = 180;
const MAX_COLUMN = 520;

const root = ref<HTMLElement | null>(null);
const scroller = ref<HTMLElement | null>(null);
const content = ref<HTMLElement | null>(null);

/* Read once mounted: the server does not know what this browser remembers. */
const storage = { initOnMounted: true };
const storedColumn = useStorage(
    `${props.storageKey}-column`,
    DEFAULT_COLUMN,
    undefined,
    storage,
);
const showOverview = useStorage(
    `${props.storageKey}-overview`,
    true,
    undefined,
    storage,
);
const collapsedRows = useStorage<string[]>(
    `${props.storageKey}-collapsed`,
    [],
    undefined,
    storage,
);
const collapsedGroups = ref<string[]>([]);
const fullscreen = ref(false);
const holderHeight = ref<number | null>(null);

/** The hover card never shows on a screen that cannot hover, so the bars say it themselves there. */
const noHover = useMediaQuery('(hover: none)');

const { width: scrollerWidth } = useElementSize(scroller);
/** On a narrow screen the label column never takes more than about half of it. */
const column = computed(() =>
    scrollerWidth.value > 0
        ? Math.min(
              storedColumn.value,
              Math.max(150, scrollerWidth.value * 0.45),
          )
        : storedColumn.value,
);

const viewport = useTimelineViewport({
    scroller,
    content,
    today: () => props.today,
    columnWidth: column,
    initialStart: () => props.initialStart,
    visibleDaysKey: `${props.storageKey}-visible-days`,
});
const {
    visibleDays,
    domain,
    viewportWidth,
    viewportHeight,
    scrollX,
    scrollY,
    ready,
    renderFrom,
    renderUntil,
    dayWidth,
    contentWidth,
    fromDay,
    untilDay,
    visibleFrom,
    visibleUntil,
    measure,
    settledDays,
    setViewAtDay,
    glideTo,
    glideZoom,
    zoomAt,
    dayOf,
    ensureDomain,
} = viewport;

watch(column, () => {
    /* With no width yet, a day has no real one either: `measure` then puts the view back by itself. */
    const hadWidth = viewportWidth.value > 0;
    const start = fromDay.value;

    measure();

    if (hadWidth && ready.value && viewportWidth.value > 0) {
        setViewAtDay(visibleDays.value, start);
    }
});

/** Below the width that gives titles any room, every width lays out the same lanes, so they all count as one. */
function settledLayoutWidth(width: number): number {
    return width < MIN_LABELLED_DAY_WIDTH ? 0 : width;
}

/** The width of a day the lanes are laid out for; settles after a gesture so rows do not jump during it. */
const layoutDayWidth = ref(settledLayoutWidth(dayWidth.value));
let layoutTimer: ReturnType<typeof setTimeout> | null = null;

watch(dayWidth, (width) => {
    if (layoutTimer) {
        clearTimeout(layoutTimer);
    }

    layoutTimer = setTimeout(() => {
        layoutDayWidth.value = settledLayoutWidth(width);
    }, LAYOUT_DELAY_MS);
});

/** What the events span; the domain always reaches it. */
const eventsSpan = computed(() => eventsExtent(props.events));

watch(
    eventsSpan,
    (extent) => {
        if (extent) {
            ensureDomain([extent.from, extent.until]);
        }
    },
    { immediate: true },
);

function labelDays(event: TimelineEvent): number {
    return labelRoomDays(event.title, layoutDayWidth.value);
}

const rowModels = computed<TimelineRowModel[]>(() => {
    const collapsed = new Set(collapsedRows.value);

    return props
        .layoutRows({
            start: domain.value.start,
            days: domain.value.days,
            labelDays,
        })
        .map((row) => {
            const isCollapsed = collapsed.has(row.key);

            return {
                ...row,
                collapsed: isCollapsed,
                height: isCollapsed
                    ? COLLAPSED_ROW_HEIGHT
                    : Math.max(
                          MIN_ROW_HEIGHT,
                          row.lanes * LANE_HEIGHT + LANE_PADDING,
                      ),
            };
        });
});

const entries = computed(() =>
    timelineEntries(rowModels.value, collapsedGroups.value, GROUP_ROW_HEIGHT),
);

const heights = computed(() => entries.value.map((entry) => entry.height));
const tops = computed(() => {
    let top = 0;

    return heights.value.map((height) => {
        const current = top;

        top += height;

        return current;
    });
});
const totalHeight = computed(() =>
    heights.value.reduce((total, height) => total + height, 0),
);
/** The same object until another row comes in or goes, so that a scroll within a row renders nothing. */
const slice = computed<{ first: number; last: number }>((previous) => {
    const next = visibleSlice(
        tops.value,
        heights.value,
        scrollY.value,
        Math.max(0, viewportHeight.value - AXIS_HEIGHT),
        ROW_OVERSCAN,
    );

    return previous?.first === next.first && previous.last === next.last
        ? previous
        : next;
});
const renderedEntries = computed(() =>
    entries.value
        .slice(slice.value.first, slice.value.last)
        .map((entry, index) => ({
            entry,
            top: tops.value[slice.value.first + index],
        })),
);

/** Nothing to draw yet: the first frame, or rows on their way with none to keep on screen. */
const skeletonVisible = computed(
    () => !ready.value || (Boolean(props.loading) && !rowModels.value.length),
);

const allCollapsed = computed(
    () =>
        rowModels.value.length > 0 &&
        rowModels.value.every((row) => row.collapsed),
);

function toggleRow(key: string): void {
    collapsedRows.value = collapsedRows.value.includes(key)
        ? collapsedRows.value.filter((collapsed) => collapsed !== key)
        : [...collapsedRows.value, key];
}

function toggleGroup(key: string): void {
    const group = key.slice('group:'.length);

    collapsedGroups.value = collapsedGroups.value.includes(group)
        ? collapsedGroups.value.filter((collapsed) => collapsed !== group)
        : [...collapsedGroups.value, group];
}

function toggleAll(): void {
    collapsedRows.value = allCollapsed.value
        ? []
        : rowModels.value.map((row) => row.key);
}

type RowHint = { direction: 'before' | 'after'; day: number; date: string };

/** For a row with nothing in sight, the closest event out of sight; the same objects until one of them changes. */
const hints = computed<Map<string, RowHint>>((previous) => {
    const found = new Map<string, RowHint>();

    for (const { entry } of renderedEntries.value) {
        if (entry.type !== 'row') {
            continue;
        }

        const { bars } = entry.row;

        if (
            !bars.length ||
            bars.some(
                (bar) =>
                    bar.offset < untilDay.value &&
                    bar.offset + bar.span > fromDay.value,
            )
        ) {
            continue;
        }

        const after = bars.reduce<TimelineBar | null>(
            (nearest, bar) =>
                bar.offset >= untilDay.value &&
                (!nearest || bar.offset < nearest.offset)
                    ? bar
                    : nearest,
            null,
        );
        const before = bars.reduce<TimelineBar | null>(
            (nearest, bar) =>
                bar.offset + bar.span <= fromDay.value &&
                (!nearest || bar.offset > nearest.offset)
                    ? bar
                    : nearest,
            null,
        );
        const nearest = after ?? before;

        if (nearest) {
            const date = addDays(
                domain.value.start,
                Math.floor(nearest.offset),
            );
            const direction = after ? 'after' : 'before';
            const known = previous?.get(entry.key);

            found.set(
                entry.key,
                known?.direction === direction &&
                    known.day === nearest.offset &&
                    known.date === date
                    ? known
                    : { direction, day: nearest.offset, date },
            );
        }
    }

    return previous?.size === found.size &&
        [...found].every(([key, hint]) => previous.get(key) === hint)
        ? previous
        : found;
});

/** The scale only looks at the width of a day through its thresholds, so it is built again when one is crossed. */
const axisDayWidth = computed(() => axisTier(dayWidth.value));
const axis = computed(() =>
    timelineAxis(
        domain.value.start,
        axisDayWidth.value,
        renderFrom.value,
        renderUntil.value,
        props.today,
    ),
);
const todayDay = computed(() => dayOf(props.today));
const todayOffscreen = computed<'before' | 'after' | null>(() =>
    todayDay.value + 1 <= fromDay.value
        ? 'before'
        : todayDay.value >= untilDay.value
          ? 'after'
          : null,
);
const weekends = computed(() =>
    dayWidth.value >= 3
        ? weekendBands(renderFrom.value, renderUntil.value)
        : [],
);
const unloaded = computed(() =>
    unloadedBands(
        domain.value.start,
        props.range,
        renderFrom.value,
        renderUntil.value,
    ),
);
const visiblyUnloaded = computed(
    () =>
        unloadedBands(
            domain.value.start,
            props.range,
            fromDay.value,
            untilDay.value,
        ).length > 0,
);

/** Lines between the cells of the scale, heavier between its long periods. */
const gridLines = computed(() => {
    const strong = new Set(axis.value.top.map((segment) => segment.offset));

    return [
        ...axis.value.top.map((segment) => ({
            key: `t${segment.key}`,
            offset: segment.offset,
            strong: true,
        })),
        ...axis.value.bottom
            .filter((segment) => !strong.has(segment.offset))
            .map((segment) => ({
                key: `b${segment.key}`,
                offset: segment.offset,
                strong: false,
            })),
    ];
});

function hash(text: string): number {
    let value = 7;

    for (const character of text) {
        value = (value * 31 + character.charCodeAt(0)) % 9973;
    }

    return value;
}

/** While rows load, placeholders in the days that are coming, always in the same places. */
const placeholders = computed(() => {
    if (!props.loading || !ready.value) {
        return [];
    }

    return renderedEntries.value.flatMap(({ entry, top }) =>
        entry.type !== 'row'
            ? []
            : unloaded.value.flatMap((band) => {
                  const firstWeek = Math.floor(band.offset / 7);
                  const lastWeek = Math.floor((band.offset + band.span) / 7);
                  const step = Math.max(
                      1,
                      Math.ceil((lastWeek - firstWeek) / 14),
                  );
                  const items: {
                      key: string;
                      left: number;
                      width: number;
                      top: number;
                      height: number;
                  }[] = [];

                  for (let week = firstWeek; week <= lastWeek; week += step) {
                      const seed = hash(
                          `${entry.key}:${domain.value.start}:${week}`,
                      );

                      if (seed % 3 === 2) {
                          continue;
                      }

                      const offset = week * 7 + (seed % 5);
                      const span = 1 + (seed % 4);

                      if (
                          offset >= band.offset &&
                          offset + span <= band.offset + band.span
                      ) {
                          items.push({
                              key: `${entry.key}-${week}`,
                              left: offset * dayWidth.value,
                              width: Math.max(14, span * dayWidth.value),
                              height: Math.min(16, entry.height - 12),
                              top:
                                  top +
                                  6 +
                                  (seed % Math.max(1, entry.height - 28)),
                          });
                      }
                  }

                  return items;
              }),
    );
});

/* Loading: tells the page what is on screen, once the view has settled. */
function reportView(): void {
    if (ready.value) {
        emit('viewChange', {
            from: visibleFrom.value,
            until: visibleUntil.value,
        });
    }
}

watchDebounced([visibleFrom, visibleUntil, ready], reportView, {
    debounce: 180,
});

/* Bars that just arrived fade in; a change made elsewhere draws the eye to itself. */
const freshIds = shallowRef(new Set<string>());
let knownIds = new Set(props.events.map((event) => event.id));
let freshTimer: ReturnType<typeof setTimeout> | null = null;

watch(
    () => props.events,
    (events) => {
        const ids = new Set(events.map((event) => event.id));
        const fresh = new Set([...ids].filter((id) => !knownIds.has(id)));

        knownIds = ids;

        if (fresh.size) {
            freshIds.value = fresh;

            if (freshTimer) {
                clearTimeout(freshTimer);
            }

            freshTimer = setTimeout(() => {
                freshIds.value = new Set();
            }, 700);
        }
    },
);

const preset = computed(() => matchingPreset(visibleDays.value));
const sliderValue = computed(() => [zoomToSlider(visibleDays.value)]);
const period = computed(() =>
    formatPeriod(visibleFrom.value, visibleUntil.value),
);

function fit(): void {
    if (eventsSpan.value) {
        const view = fitView(domain.value.start, eventsSpan.value);

        glideTo(view.visibleDays, view.startDay);
    }
}

function goToToday(): void {
    glideTo(settledDays(), todayDay.value - Math.min(7, settledDays() * 0.2));
}

function move(direction: -1 | 1): void {
    glideTo(settledDays(), fromDay.value + direction * settledDays() * 0.5);
}

/* Flash on a day we were asked to go to. */
const flashedDay = ref<number | null>(null);
let flashTimer: ReturnType<typeof setTimeout> | null = null;

function goToDate(date: string): void {
    ensureDomain([date]);
    glideTo(settledDays(), dayOf(date) - Math.min(7, settledDays() * 0.2));
    flashedDay.value = dayOf(date);

    if (flashTimer) {
        clearTimeout(flashTimer);
    }

    flashTimer = setTimeout(() => {
        flashedDay.value = null;
    }, 1800);
}

function goToDay(day: number): void {
    glideTo(settledDays(), day - settledDays() * 0.15);
}

const jumpOpen = ref(false);
const jumpValue = ref('');

watch(jumpOpen, (isOpen) => {
    if (isOpen) {
        jumpValue.value = visibleFrom.value;
    }
});

/** A year still being typed, like 0002, is a valid date too, so only a press of the button goes there. */
function jump(): void {
    if (/^20\d{2}-\d{2}-\d{2}$/.test(jumpValue.value)) {
        jumpOpen.value = false;
        goToDate(jumpValue.value);
    }
}

function viewFromOverview(payload: {
    from: string;
    days: number | null;
}): void {
    setViewAtDay(payload.days ?? visibleDays.value, dayOf(payload.from));
}

function zoomToSegment(payload: { offset: number; span: number }): void {
    glideTo(payload.span, payload.offset);
}

/* The events pointed out, to walk through them one after the other. */
const flagged = computed(() =>
    flaggedBars(entries.value, tops.value, props.flaggedIds),
);
const pulsedId = ref<string | null>(null);
let lastFlagId: string | null = null;
let pulseTimer: ReturnType<typeof setTimeout> | null = null;

function nextFlag(): void {
    const list = flagged.value;

    if (!list.length) {
        return;
    }

    const index = list.findIndex((bar) => bar.id === lastFlagId);
    const target = list[(index + 1) % list.length];

    goToDay(target.offset);

    /* At once: the glide sets the horizontal scroll on every frame, which would cut a smooth one short. */
    if (scroller.value) {
        scroller.value.scrollTop = target.top;
    }

    lastFlagId = target.id;
    pulsedId.value = target.id;

    if (pulseTimer) {
        clearTimeout(pulseTimer);
    }

    pulseTimer = setTimeout(() => {
        pulsedId.value = null;
    }, 2400);
}

/* The hover card, one for all the bars. */
type Hovered = {
    bar: TimelineBar;
    rowLabel: string;
    anchor: { left: number; right: number; top: number; bottom: number };
};
const hovered = ref<Hovered | null>(null);
let hoverTimer: ReturnType<typeof setTimeout> | null = null;

function clearHover(): void {
    if (hoverTimer) {
        clearTimeout(hoverTimer);
        hoverTimer = null;
    }

    hovered.value = null;
}

function toggleFullscreen(): void {
    fullscreen.value = !fullscreen.value;
}

/* Out of the flow in full screen: its height stays in the page, so that the page has not moved on the way back. */
watch(
    fullscreen,
    (isFullscreen) => {
        holderHeight.value = isFullscreen
            ? (root.value?.offsetHeight ?? null)
            : null;
        clearHover();
    },
    { flush: 'pre' },
);

const {
    panning,
    selection,
    cursorDay,
    isGesturing,
    pointerDown,
    pointerMove,
    pointerUp,
    pointerLeave,
    clickedDay,
    startColumnResize,
    onKeydown,
} = useTimelineGestures({
    scroller,
    column,
    setColumn: (width) => {
        storedColumn.value = Math.min(MAX_COLUMN, Math.max(MIN_COLUMN, width));
    },
    viewport,
    ignoreSelector: 'button, a, [data-timeline-bar]',
    onInteract: clearHover,
    actions: { fit, goToToday, toggleFullscreen, fullscreen },
});

/** A click on the lanes: the row is found by its height, as a press on them is captured by the scroller. */
function pickDay(event: MouseEvent): void {
    const day = clickedDay(event);

    if (
        !props.pickable ||
        day === null ||
        dayWidth.value < MIN_PICK_DAY_WIDTH ||
        !scroller.value
    ) {
        return;
    }

    const y =
        event.clientY -
        scroller.value.getBoundingClientRect().top -
        AXIS_HEIGHT;

    if (y < 0) {
        return;
    }

    const index = tops.value.findLastIndex((top) => top <= y + scrollY.value);
    const entry = entries.value[index];

    if (
        entry?.type === 'row' &&
        y + scrollY.value < tops.value[index] + entry.height
    ) {
        emit('pick', {
            rowKey: entry.key,
            date: addDays(domain.value.start, Math.floor(day)),
        });
    }
}

const rowPickDate = computed(() =>
    todayOffscreen.value ? visibleFrom.value : props.today,
);

/** The button of a row: today when it is in sight, else the first day that is. */
function pickRow(rowKey: string): void {
    emit('pick', {
        rowKey,
        date: rowPickDate.value,
    });
}

/** The stable handles the rows and the cursor read through, so that what moves does not render what does not. */
function renderWindow(): { from: number; until: number } {
    return { from: renderFrom.value, until: renderUntil.value };
}

function readCursorDay(): number | null {
    return cursorDay.value;
}

function barEnter(payload: {
    bar: TimelineBar;
    rowLabel: string;
    element: HTMLElement;
    clientX: number | null;
}): void {
    if (isGesturing()) {
        return;
    }

    clearHover();
    hoverTimer = setTimeout(() => {
        const rect = payload.element.getBoundingClientRect();
        const scrollerRect = scroller.value?.getBoundingClientRect();
        const leftEdge = (scrollerRect?.left ?? 0) + column.value;
        const left = Math.max(leftEdge, rect.left);
        const right = Math.min(scrollerRect?.right ?? rect.right, rect.right);
        const x = payload.clientX ?? (left + right) / 2;

        hovered.value = {
            bar: payload.bar,
            rowLabel: payload.rowLabel,
            anchor: { left: x, right: x, top: rect.top, bottom: rect.bottom },
        };
    }, HOVER_DELAY_MS);
}

const shortcuts = computed<{ keys: string[]; label: string }[]>(() => [
    { keys: ['Ctrl', 'molette'], label: 'Zoomer sous le pointeur' },
    { keys: ['Glisser'], label: 'Se déplacer dans le temps' },
    { keys: ['Maj', 'glisser'], label: 'Zoomer sur une période' },
    { keys: ['←', '→'], label: 'Avancer ou reculer' },
    { keys: ['+', '−'], label: 'Zoom avant ou arrière' },
    { keys: ['0'], label: props.text.fit },
    { keys: ['T'], label: 'Revenir à aujourd’hui' },
    { keys: ['F'], label: 'Plein écran' },
    ...(props.pickable && props.text.pick
        ? [{ keys: ['Clic'], label: props.text.pick }]
        : []),
]);

onBeforeUnmount(() => {
    for (const timer of [
        layoutTimer,
        freshTimer,
        flashTimer,
        pulseTimer,
        hoverTimer,
    ]) {
        if (timer) {
            clearTimeout(timer);
        }
    }
});
</script>

<template>
    <div
        :class="fullscreen ? 'min-w-0' : 'contents'"
        :style="
            holderHeight === null ? undefined : { height: `${holderHeight}px` }
        "
    >
        <div
            ref="root"
            class="bg-card text-card-foreground @container flex min-h-0 flex-col overflow-hidden border"
            :class="fullscreen ? 'fixed inset-0 z-50' : 'relative rounded-xl'"
            :style="{ '--timeline-column': `${column}px` }"
            role="region"
            :aria-label="text.regionLabel"
            @keydown="onKeydown"
        >
            <div
                class="bg-muted/40 flex flex-wrap items-center gap-x-3 gap-y-2 border-b px-3 py-2.5"
            >
                <div class="flex min-w-0 items-center gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        title="Revenir à aujourd’hui (T)"
                        @click="goToToday"
                    >
                        <ArrowLeft
                            v-if="todayOffscreen === 'before'"
                            data-icon="inline-start"
                        />
                        Aujourd’hui
                        <ArrowRight
                            v-if="todayOffscreen === 'after'"
                            data-icon="inline-end"
                        />
                    </Button>
                    <div class="flex items-center">
                        <Button
                            aria-label="Période précédente"
                            size="icon-sm"
                            variant="ghost"
                            @click="move(-1)"
                        >
                            <ChevronLeft />
                        </Button>
                        <Button
                            aria-label="Période suivante"
                            size="icon-sm"
                            variant="ghost"
                            @click="move(1)"
                        >
                            <ChevronRight />
                        </Button>
                    </div>
                    <Popover v-model:open="jumpOpen">
                        <PopoverTrigger as-child>
                            <Button
                                variant="ghost"
                                size="sm"
                                class="min-w-0 shrink px-2 text-base font-medium tabular-nums"
                                title="Aller à une date"
                            >
                                <CalendarDays
                                    data-icon="inline-start"
                                    class="text-muted-foreground"
                                />
                                <span
                                    class="min-w-0 truncate first-letter:uppercase"
                                    >{{ period }}</span
                                >
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="start" class="w-auto p-3">
                            <form
                                class="flex items-end gap-2"
                                @submit.prevent="jump"
                            >
                                <label class="grid gap-1 text-xs font-medium">
                                    Aller à une date
                                    <Input
                                        v-model="jumpValue"
                                        type="date"
                                        min="2000-01-01"
                                        max="2099-12-31"
                                        required
                                    />
                                </label>
                                <Button type="submit">Aller</Button>
                            </form>
                        </PopoverContent>
                    </Popover>
                </div>

                <div
                    class="ms-auto flex flex-wrap items-center justify-end gap-2"
                >
                    <Button
                        v-if="flagged.length"
                        variant="outline"
                        size="sm"
                        class="text-destructive"
                        :title="`${text.flagged} : aller au suivant`"
                        @click="nextFlag"
                    >
                        <AlertTriangle data-icon="inline-start" />
                        {{ text.flaggedCount(flagged.length) }}
                    </Button>

                    <div
                        class="bg-muted hidden rounded-lg p-1 @3xl:flex"
                        role="group"
                        aria-label="Durée affichée"
                    >
                        <Button
                            v-for="option in TIMELINE_PRESETS"
                            :key="option.key"
                            type="button"
                            size="sm"
                            :variant="
                                preset === option.key ? 'secondary' : 'ghost'
                            "
                            class="h-7 px-2.5 shadow-none"
                            :aria-pressed="preset === option.key"
                            @click="glideZoom(option.days)"
                        >
                            {{ option.label }}
                        </Button>
                    </div>

                    <div class="flex items-center gap-1">
                        <Button
                            aria-label="Zoom arrière"
                            title="Zoom arrière (−)"
                            size="icon-sm"
                            variant="ghost"
                            @click="glideZoom(zoomStep(visibleDays, 'out'))"
                        >
                            <Minus />
                        </Button>
                        <SliderRoot
                            class="relative hidden h-5 w-24 touch-none items-center select-none @5xl:flex"
                            :model-value="sliderValue"
                            :min="0"
                            :max="100"
                            :step="0.5"
                            aria-label="Zoom"
                            @update:model-value="
                                (value) =>
                                    value && zoomAt(sliderToZoom(value[0]))
                            "
                        >
                            <SliderTrack
                                class="bg-muted relative h-1 grow rounded-full"
                            >
                                <SliderRange
                                    class="bg-primary/60 absolute h-full rounded-full"
                                />
                            </SliderTrack>
                            <SliderThumb
                                class="border-primary bg-card outline-ring/50 block size-3.5 rounded-full border-2 shadow-sm focus-visible:outline-3"
                            />
                        </SliderRoot>
                        <Button
                            aria-label="Zoom avant"
                            title="Zoom avant (+)"
                            size="icon-sm"
                            variant="ghost"
                            @click="glideZoom(zoomStep(visibleDays, 'in'))"
                        >
                            <Plus />
                        </Button>
                        <Button
                            :aria-label="text.fit"
                            :title="`${text.fit} (0)`"
                            size="icon-sm"
                            variant="ghost"
                            :disabled="!events.length"
                            @click="fit"
                        >
                            <Expand />
                        </Button>
                    </div>

                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button
                                aria-label="Options d’affichage"
                                title="Options d’affichage"
                                size="icon-sm"
                                variant="ghost"
                            >
                                <SlidersHorizontal />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-56">
                            <DropdownMenuCheckboxItem v-model="showOverview"
                                >Vue d’ensemble</DropdownMenuCheckboxItem
                            >
                            <DropdownMenuItem @click="toggleAll">{{
                                allCollapsed ? 'Tout déplier' : 'Tout réduire'
                            }}</DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>

                    <Popover>
                        <PopoverTrigger as-child>
                            <Button
                                aria-label="Raccourcis"
                                title="Raccourcis"
                                size="icon-sm"
                                variant="ghost"
                                class="hidden md:inline-flex"
                            >
                                <Keyboard />
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent align="end" class="w-72">
                            <p class="mb-2 text-sm font-medium">
                                Naviguer dans la chronologie
                            </p>
                            <ul class="flex flex-col gap-1.5 text-xs">
                                <li
                                    v-for="shortcut in shortcuts"
                                    :key="shortcut.label"
                                    class="flex items-center justify-between gap-3"
                                >
                                    <span class="text-muted-foreground">{{
                                        shortcut.label
                                    }}</span>
                                    <span class="flex shrink-0 gap-1">
                                        <Kbd
                                            v-for="key in shortcut.keys"
                                            :key="key"
                                            >{{ key }}</Kbd
                                        >
                                    </span>
                                </li>
                            </ul>
                        </PopoverContent>
                    </Popover>

                    <Button
                        :aria-label="
                            fullscreen
                                ? 'Quitter le plein écran'
                                : 'Plein écran'
                        "
                        :title="
                            fullscreen
                                ? 'Quitter le plein écran (F)'
                                : 'Plein écran (F)'
                        "
                        size="icon-sm"
                        variant="ghost"
                        @click="toggleFullscreen"
                    >
                        <Minimize v-if="fullscreen" />
                        <Maximize v-else />
                    </Button>
                </div>
            </div>

            <div class="relative flex min-h-0 flex-1 flex-col">
                <div
                    v-if="loading"
                    class="timeline-progress bg-primary/15 absolute inset-x-0 top-0 z-50 h-0.5 overflow-hidden"
                    role="progressbar"
                    aria-label="Chargement du planning"
                >
                    <div class="bg-primary h-full w-1/3 rounded-full" />
                </div>

                <div
                    v-if="visiblyUnloaded && (loading || loadFailed) && ready"
                    class="bg-card absolute top-16 z-40 flex w-max max-w-[calc(100%-1rem)] -translate-x-1/2 items-center gap-2 rounded-full border px-3 py-1 text-xs whitespace-nowrap shadow-md @max-3xl:left-1/2! @max-3xl:whitespace-normal"
                    :style="{
                        left: `calc(var(--timeline-column) + (100% - var(--timeline-column)) / 2)`,
                    }"
                    role="status"
                >
                    <template v-if="loading">
                        <Spinner class="size-3.5" />
                        Chargement de la période…
                    </template>
                    <template v-else>
                        <AlertTriangle class="text-destructive size-3.5" />
                        Cette période n’a pas pu être chargée.
                        <button
                            type="button"
                            class="font-medium underline underline-offset-2"
                            @click="reportView"
                        >
                            Réessayer
                        </button>
                    </template>
                </div>

                <div
                    ref="scroller"
                    class="focus-visible:ring-ring/50 relative min-h-0 flex-1 overflow-auto outline-none focus-visible:ring-2 focus-visible:ring-inset"
                    :class="[
                        panning ? 'cursor-grabbing select-none' : '',
                        fullscreen
                            ? ''
                            : 'max-h-[max(26rem,calc(100svh-15rem))]',
                        !fullscreen
                            ? 'overscroll-x-contain'
                            : 'overscroll-contain',
                    ]"
                    tabindex="0"
                    aria-label="Chronologie : faites glisser pour vous déplacer, Ctrl et molette pour zoomer"
                    @pointerdown="pointerDown"
                    @pointermove="pointerMove"
                    @pointerup="pointerUp"
                    @pointercancel="pointerUp"
                    @pointerleave="pointerLeave"
                    @click="pickDay"
                    @scroll.passive="clearHover"
                >
                    <div
                        ref="content"
                        class="relative min-w-full"
                        :style="{ width: `${column + contentWidth}px` }"
                    >
                        <div
                            class="bg-card sticky top-0 z-30 flex border-b"
                            :style="{ height: `${AXIS_HEIGHT}px` }"
                        >
                            <div
                                class="bg-card sticky left-0 z-40 flex w-(--timeline-column) shrink-0 items-end justify-between gap-2 border-e py-1.5 ps-3 pe-2"
                            >
                                <span
                                    class="text-muted-foreground text-xs font-medium"
                                    >{{ text.rowNoun
                                    }}<span
                                        class="ms-1 tabular-nums opacity-70"
                                        >{{ rowModels.length }}</span
                                    ></span
                                >
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    class="size-6"
                                    :aria-label="
                                        allCollapsed
                                            ? 'Tout déplier'
                                            : 'Tout réduire'
                                    "
                                    :title="
                                        allCollapsed
                                            ? 'Tout déplier'
                                            : 'Tout réduire'
                                    "
                                    @click="toggleAll"
                                >
                                    <ChevronsUpDown v-if="allCollapsed" />
                                    <ChevronsDownUp v-else />
                                </Button>
                                <div
                                    class="hover:bg-primary/30 absolute inset-y-0 -right-1 z-10 w-2 cursor-col-resize touch-none"
                                    title="Redimensionner la colonne"
                                    data-column-handle
                                    @pointerdown="startColumnResize"
                                />
                            </div>
                            <TimelineAxis
                                class="min-w-0 flex-1"
                                :day-width="dayWidth"
                                :axis="axis"
                                :today-day="todayDay"
                                :selection="selection"
                                @zoom-to="zoomToSegment"
                            >
                                <TimelineCursor
                                    :day="readCursorDay"
                                    :day-width="dayWidth"
                                    :domain-start="domain.start"
                                    :hidden="Boolean(selection)"
                                />
                            </TimelineAxis>
                        </div>

                        <div
                            class="relative"
                            :class="
                                panning
                                    ? ''
                                    : pickable && dayWidth >= MIN_PICK_DAY_WIDTH
                                      ? 'cursor-cell'
                                      : 'cursor-grab'
                            "
                            :style="{
                                height: `${Math.max(totalHeight, skeletonVisible ? 320 : rowModels.length ? 0 : 180)}px`,
                            }"
                        >
                            <div
                                v-memo="[
                                    weekends,
                                    gridLines,
                                    unloaded,
                                    loading,
                                    dayWidth,
                                    todayDay,
                                ]"
                                class="pointer-events-none absolute inset-y-0 right-0 overflow-clip"
                                :style="{ left: 'var(--timeline-column)' }"
                                aria-hidden="true"
                            >
                                <div
                                    v-for="band in weekends"
                                    :key="band.offset"
                                    class="bg-foreground/[0.035] absolute inset-y-0"
                                    :style="{
                                        left: `${band.offset * dayWidth}px`,
                                        width: `${band.span * dayWidth}px`,
                                    }"
                                />
                                <div
                                    v-for="line in gridLines"
                                    :key="line.key"
                                    class="absolute inset-y-0 w-px"
                                    :class="
                                        line.strong
                                            ? 'bg-border'
                                            : 'bg-border/40'
                                    "
                                    :style="{
                                        left: `${line.offset * dayWidth}px`,
                                    }"
                                />
                                <div
                                    v-for="band in unloaded"
                                    :key="band.offset"
                                    class="timeline-unloaded absolute inset-y-0"
                                    :class="{
                                        'timeline-unloaded-active': loading,
                                    }"
                                    :style="{
                                        left: `${band.offset * dayWidth}px`,
                                        width: `${band.span * dayWidth}px`,
                                    }"
                                />
                                <div
                                    v-if="dayWidth >= 20"
                                    class="bg-primary/[0.06] absolute inset-y-0"
                                    :style="{
                                        left: `${todayDay * dayWidth}px`,
                                        width: `${dayWidth}px`,
                                    }"
                                />
                            </div>

                            <template v-if="ready">
                                <template
                                    v-for="{ entry, top } in renderedEntries"
                                    :key="entry.key"
                                >
                                    <div
                                        v-if="entry.type === 'group'"
                                        class="bg-muted/60 absolute inset-x-0 flex border-b"
                                        :style="{
                                            top: `${top}px`,
                                            height: `${entry.height}px`,
                                        }"
                                    >
                                        <button
                                            type="button"
                                            class="bg-muted sticky left-0 z-20 flex w-(--timeline-column) shrink-0 items-center gap-1.5 border-e px-2 text-xs font-semibold"
                                            :aria-expanded="!entry.collapsed"
                                            @click="toggleGroup(entry.key)"
                                        >
                                            <ChevronRight
                                                class="size-3.5 transition-transform"
                                                :class="{
                                                    'rotate-90':
                                                        !entry.collapsed,
                                                }"
                                            />
                                            <span class="truncate">{{
                                                entry.label
                                            }}</span>
                                            <span
                                                class="text-muted-foreground font-normal tabular-nums"
                                                >{{ entry.count }}</span
                                            >
                                        </button>
                                    </div>
                                    <TimelineRow
                                        v-else
                                        :style="{ top: `${top}px` }"
                                        :row="entry.row"
                                        :families="families"
                                        :native-titles="noHover"
                                        :day-width="dayWidth"
                                        :render-window="renderWindow"
                                        :hint="hints.get(entry.key) ?? null"
                                        :lane-height="LANE_HEIGHT"
                                        :flagged-ids="flaggedIds"
                                        :fresh-ids="freshIds"
                                        :pulsed-id="pulsedId"
                                        :today="today"
                                        :action-label="
                                            pickable ? text.pick : undefined
                                        "
                                        :action-date="
                                            formatPeriod(
                                                rowPickDate,
                                                rowPickDate,
                                            )
                                        "
                                        @toggle="toggleRow"
                                        @action="pickRow"
                                        @bar-enter="barEnter"
                                        @bar-leave="clearHover"
                                        @go-to-day="goToDay"
                                    />
                                </template>
                            </template>

                            <div
                                v-if="skeletonVisible"
                                class="absolute inset-x-0 top-0 flex flex-col"
                                role="status"
                                aria-label="Chargement du planning"
                            >
                                <div
                                    v-for="index in 5"
                                    :key="index"
                                    class="flex h-16 border-b"
                                >
                                    <div
                                        class="bg-card sticky left-0 z-20 flex w-(--timeline-column) shrink-0 flex-col justify-center gap-2 border-e px-3"
                                    >
                                        <Skeleton class="h-3.5 w-3/4" />
                                        <Skeleton class="h-3 w-1/2" />
                                    </div>
                                    <div class="relative flex-1">
                                        <Skeleton
                                            v-for="bar in 3"
                                            :key="bar"
                                            class="absolute h-4"
                                            :style="{
                                                top: `${10 + ((index * bar * 13) % 34)}px`,
                                                left: `${scrollX + ((index * 7 + bar * 23) % 70) * (viewportWidth / 100)}px`,
                                                width: `${(4 + (((index + bar) * 5) % 12)) * (viewportWidth / 100)}px`,
                                            }"
                                        />
                                    </div>
                                </div>
                            </div>

                            <div
                                v-else-if="!rowModels.length"
                                class="text-muted-foreground sticky left-(--timeline-column) flex h-44 w-(--empty-width) items-center justify-center p-6 text-center text-sm"
                                :style="{
                                    '--empty-width': `${viewportWidth}px`,
                                }"
                            >
                                {{ text.empty }}
                            </div>

                            <div
                                class="pointer-events-none absolute inset-y-0 right-0 z-[15] overflow-clip"
                                :style="{ left: 'var(--timeline-column)' }"
                                aria-hidden="true"
                            >
                                <div
                                    v-if="placeholders.length"
                                    class="absolute inset-0 animate-pulse"
                                >
                                    <div
                                        v-for="item in placeholders"
                                        :key="item.key"
                                        class="bg-muted-foreground/20 absolute rounded-sm"
                                        :style="{
                                            left: `${item.left}px`,
                                            width: `${item.width}px`,
                                            top: `${item.top}px`,
                                            height: `${item.height}px`,
                                        }"
                                    />
                                </div>
                                <div
                                    class="bg-primary/70 absolute inset-y-0 w-0.5"
                                    :style="{
                                        left: `${(todayDay + 0.5) * dayWidth - 1}px`,
                                    }"
                                />
                                <div
                                    v-if="flashedDay !== null"
                                    class="timeline-day-flash absolute inset-y-0"
                                    :style="{
                                        left: `${flashedDay * dayWidth}px`,
                                        width: `${Math.max(3, dayWidth)}px`,
                                    }"
                                />
                                <TimelineCursor
                                    :day="readCursorDay"
                                    :day-width="dayWidth"
                                    :hidden="panning || Boolean(selection)"
                                />
                                <div
                                    v-if="selection"
                                    class="border-primary bg-primary/10 absolute inset-y-0 border-x"
                                    :style="{
                                        left: `${selection.from * dayWidth}px`,
                                        width: `${(selection.until - selection.from) * dayWidth}px`,
                                    }"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <TimelineMinimap
                v-if="showOverview && ready"
                :events="events"
                :today="today"
                :families="families"
                :loaded="range"
                :visible-from="visibleFrom"
                :visible-until="visibleUntil"
                :loading="loading ?? false"
                @view="viewFromOverview"
            />

            <Teleport v-if="hovered" to="body">
                <TimelineCard
                    :bar="hovered.bar"
                    :families="families"
                    :row-label="hovered.rowLabel"
                    :anchor="hovered.anchor"
                    :flagged-text="
                        flaggedIds?.has(hovered.bar.event.id)
                            ? text.flagged
                            : null
                    "
                />
            </Teleport>
        </div>
    </div>
</template>

<style>
.timeline-bar {
    --bar-fill: color-mix(in oklab, var(--event-color) 32%, var(--card));
    background-color: var(--bar-fill);
    color: color-mix(in oklab, var(--event-color) 40%, var(--foreground));
    border-inline-start: 2px solid var(--event-color);
    box-shadow: inset 0 0 0 1px
        color-mix(in oklab, var(--event-color) 22%, transparent);
    transition: background-color 150ms;
}

:hover > .timeline-bar {
    --bar-fill: color-mix(in oklab, var(--event-color) 45%, var(--card));
}

.timeline-bar-tentative {
    --bar-fill: color-mix(in oklab, var(--event-color) 12%, var(--card));
    border: 1px dashed var(--event-color);
    box-shadow: none;
}

.timeline-bar-hatched {
    --bar-fill: color-mix(in oklab, var(--event-color) 14%, var(--card));
    border: 1px dashed color-mix(in oklab, var(--event-color) 60%, transparent);
    box-shadow: none;
    background-image: repeating-linear-gradient(
        135deg,
        color-mix(in oklab, var(--event-color) 18%, transparent) 0 6px,
        transparent 6px 12px
    );
}

.timeline-bar-solid,
:hover > .timeline-bar-solid {
    --bar-fill: var(--event-color);
    color: white;
}

/* Days whose rows are not loaded: hatched, and sweeping while they come in. */
.timeline-unloaded {
    overflow: clip;
    background-image: repeating-linear-gradient(
        -45deg,
        transparent 0 6px,
        color-mix(in oklab, var(--foreground) 5%, transparent) 6px 7px
    );
    background-color: color-mix(in oklab, var(--foreground) 2%, transparent);
}

.timeline-unloaded-active::after {
    content: '';
    position: absolute;
    inset-block: 0;
    left: 0;
    width: 40%;
    background: linear-gradient(
        90deg,
        transparent,
        color-mix(in oklab, var(--primary) 10%, transparent),
        transparent
    );
    animation: timeline-sweep 1.4s ease-in-out infinite;
}

.timeline-progress > div {
    animation: timeline-progress 1.1s ease-in-out infinite;
}

.timeline-bar-fresh {
    animation: timeline-fresh 0.5s ease-out;
}

.timeline-bar-pulse {
    animation: timeline-pulse 0.8s ease-in-out 3;
}

.timeline-day-flash {
    background: color-mix(in oklab, var(--primary) 22%, transparent);
    animation: timeline-flash 1.8s ease-out forwards;
}

/* On a transform, not on the background: that would paint the whole band again on every frame. */
@keyframes timeline-sweep {
    from {
        transform: translateX(-90%);
    }
    to {
        transform: translateX(240%);
    }
}

@keyframes timeline-progress {
    from {
        transform: translateX(-100%);
    }
    to {
        transform: translateX(300%);
    }
}

@keyframes timeline-fresh {
    from {
        opacity: 0;
        transform: scaleX(0.92);
    }
}

@keyframes timeline-pulse {
    50% {
        filter: drop-shadow(0 0 6px var(--destructive));
    }
}

@keyframes timeline-flash {
    to {
        opacity: 0;
    }
}

@media (prefers-reduced-motion: reduce) {
    .timeline-unloaded-active::after,
    .timeline-progress > div,
    .timeline-bar-fresh,
    .timeline-bar-pulse {
        animation: none;
    }
}
</style>
