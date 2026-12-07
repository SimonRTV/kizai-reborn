<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarPlus,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
} from '@lucide/vue';
import { computed } from 'vue';
import {
    barGeometry,
    familyOf,
    formatAxisDay,
    labelPlacement,
} from './timelineScale';
import type {
    TimelineBar,
    TimelineFamily,
    TimelineRowModel,
} from './timelineScale';

const props = defineProps<{
    row: TimelineRowModel;
    families: Record<string, TimelineFamily>;
    /** Whether the bars carry a native tooltip, for the screens the hover card never shows on. */
    nativeTitles: boolean;
    dayWidth: number;
    /** The days rendered, read here so that a row whose bars stay the same does not render when they move. */
    renderWindow: () => { from: number; until: number };
    /** The closest event out of sight, when nothing is in sight. */
    hint: { direction: 'before' | 'after'; day: number; date: string } | null;
    laneHeight: number;
    flaggedIds?: Set<string>;
    freshIds: Set<string>;
    pulsedId: string | null;
    today: string;
    /** The name of the button next to the label; none without it. */
    actionLabel?: string;
    /** The day the button is for. */
    actionDate?: string;
}>();

const emit = defineEmits<{
    toggle: [key: string];
    action: [key: string];
    barEnter: [
        payload: {
            bar: TimelineBar;
            rowLabel: string;
            element: HTMLElement;
            clientX: number | null;
        },
    ];
    barLeave: [];
    goToDay: [day: number];
}>();

/** What a bar needs to draw itself at this zoom. */
function barView(bar: TimelineBar) {
    const geometry = barGeometry(bar, props.dayWidth);
    const room = Math.max(geometry.width, bar.reserved * props.dayWidth);

    return {
        ...geometry,
        room,
        placement: labelPlacement(bar.event.title, geometry.width, room),
    };
}

type VisibleBar = { bar: TimelineBar; view: ReturnType<typeof barView> };

/* The previous value while the same bars are drawn the same way: the window moving past a row leaves it alone. */
const visibleBars = computed<VisibleBar[]>((previous) => {
    const { from, until } = props.renderWindow();
    const next = props.row.bars
        .filter((bar) => bar.offset <= until && bar.offset + bar.span >= from)
        .map((bar) => ({ bar, view: barView(bar) }));
    const unchanged =
        previous?.length === next.length &&
        next.every(({ bar, view }, index) => {
            const known = previous[index];

            return (
                bar === known.bar &&
                view.left === known.view.left &&
                view.width === known.view.width &&
                view.room === known.view.room &&
                view.placement === known.view.placement
            );
        });

    return unchanged ? previous : next;
});

/** A collapsed row puts all its bars on one thin line. */
function barBox(
    bar: TimelineBar,
    view: VisibleBar['view'],
): Record<string, string> {
    const style = {
        left: `${view.left}px`,
        '--event-color': familyOf(props.families, bar.event.family).color,
    };

    if (props.row.collapsed) {
        return {
            ...style,
            width: `${view.width}px`,
            top: `${props.row.height / 2 - 7}px`,
            height: '14px',
        };
    }

    return {
        ...style,
        width: `${view.placement === 'after' ? view.room : view.width}px`,
        top: `${(props.row.height - props.row.lanes * props.laneHeight) / 2 + bar.lane * props.laneHeight + 2}px`,
        height: `${props.laneHeight - 4}px`,
    };
}

function isFlagged(bar: TimelineBar): boolean {
    return props.flaggedIds?.has(bar.event.id) ?? false;
}

function lookOf(bar: TimelineBar): string {
    return `timeline-bar-${familyOf(props.families, bar.event.family).look ?? 'soft'}`;
}

function enter(bar: TimelineBar, event: MouseEvent | FocusEvent): void {
    emit('barEnter', {
        bar,
        rowLabel: props.row.label,
        element: event.currentTarget as HTMLElement,
        clientX: 'clientX' in event ? event.clientX : null,
    });
}

function ariaLabel(bar: TimelineBar): string {
    return [
        bar.event.title,
        familyOf(props.families, bar.event.family).label,
        bar.event.when,
        ...(bar.event.details ?? []).map(
            (detail) => `${detail.label} : ${detail.value}`,
        ),
        props.row.label,
    ].join(' · ');
}
</script>

<template>
    <div
        class="group/row hover:bg-foreground/[0.018] absolute inset-x-0 flex border-b"
        :style="{ height: `${row.height}px` }"
    >
        <div
            class="bg-card sticky left-0 z-20 flex w-(--timeline-column) shrink-0 border-e group-hover/row:bg-[color-mix(in_oklab,var(--foreground)_2%,var(--card))]"
        >
            <button
                type="button"
                class="text-muted-foreground hover:text-foreground flex w-6 shrink-0 items-center justify-center transition-colors"
                :aria-expanded="!row.collapsed"
                :aria-label="`${row.collapsed ? 'Déplier' : 'Réduire'} ${row.label}`"
                @click="emit('toggle', row.key)"
            >
                <ChevronDown
                    class="size-3.5 transition-transform"
                    :class="{ '-rotate-90': row.collapsed }"
                />
            </button>
            <div class="flex min-w-0 flex-1 flex-col justify-center py-1 pe-2">
                <component
                    :is="row.href ? Link : 'span'"
                    v-bind="row.href ? { href: row.href } : {}"
                    class="outline-ring/50 truncate rounded-sm text-sm leading-snug font-medium focus-visible:outline-3"
                    :class="{ 'underline-offset-4 hover:underline': row.href }"
                    :title="row.label"
                    >{{ row.label }}</component
                >
                <span
                    v-if="!row.collapsed && (row.code || row.sublabel)"
                    class="text-muted-foreground truncate text-xs"
                >
                    <span
                        v-if="row.code"
                        class="text-primary font-mono font-semibold"
                        >{{ row.code }}</span
                    >
                    <template v-if="row.code && row.sublabel"> · </template>
                    {{ row.sublabel }}
                </span>
            </div>
            <button
                v-if="actionLabel"
                type="button"
                class="text-muted-foreground outline-ring/50 hover:bg-accent hover:text-foreground me-1 hidden size-8 shrink-0 items-center justify-center self-center rounded-md opacity-0 transition-opacity group-hover/row:opacity-100 focus-visible:opacity-100 focus-visible:outline-3 sm:flex [@media(hover:none)]:opacity-100"
                :aria-label="`${actionLabel} ${row.label}, ${actionDate}`"
                :title="`${actionLabel} ${row.label}, ${actionDate}`"
                @click="emit('action', row.key)"
            >
                <CalendarPlus class="size-4" />
            </button>
        </div>

        <div class="relative min-w-0 flex-1">
            <div
                v-if="row.band"
                class="border-primary/25 bg-primary/5 pointer-events-none absolute inset-y-0 border-x border-dashed"
                :style="{
                    left: `${row.band.offset * dayWidth}px`,
                    width: `${row.band.span * dayWidth}px`,
                }"
                aria-hidden="true"
            />

            <component
                :is="bar.event.href ? Link : 'div'"
                v-for="{ bar, view } in visibleBars"
                :key="bar.event.id"
                v-bind="
                    bar.event.href
                        ? { href: bar.event.href, draggable: false }
                        : { role: 'note', tabindex: 0 }
                "
                class="group/bar outline-ring/50 absolute z-10 flex min-w-0 items-center rounded-sm text-left text-xs hover:z-[11] focus-visible:z-[11] focus-visible:outline-3"
                :class="{
                    'cursor-default': !bar.event.href,
                    'opacity-65 transition-opacity hover:opacity-100 focus-visible:opacity-100':
                        bar.event.last < today,
                    'timeline-bar-fresh': freshIds.has(bar.event.id),
                    'timeline-bar-pulse': pulsedId === bar.event.id,
                }"
                :style="barBox(bar, view)"
                :aria-label="ariaLabel(bar)"
                :title="nativeTitles ? ariaLabel(bar) : undefined"
                data-timeline-bar
                @mouseenter="enter(bar, $event)"
                @mouseleave="emit('barLeave')"
                @focus="enter(bar, $event)"
                @blur="emit('barLeave')"
            >
                <span
                    class="timeline-bar flex h-full shrink-0 items-center overflow-clip rounded-sm"
                    :class="[
                        lookOf(bar),
                        {
                            'rounded-s-none': bar.startsBefore,
                            'rounded-e-none': bar.endsAfter,
                        },
                    ]"
                    :style="{ width: `${view.width}px` }"
                >
                    <span
                        v-if="view.placement === 'inside' && !row.collapsed"
                        class="sticky left-[calc(var(--timeline-column)+0.25rem)] flex min-w-0 items-center gap-1 truncate px-1.5 font-medium"
                    >
                        <AlertTriangle
                            v-if="isFlagged(bar)"
                            class="size-3 shrink-0"
                        />
                        <span class="truncate">{{ bar.event.title }}</span>
                    </span>
                </span>
                <span
                    v-if="view.placement === 'after' && !row.collapsed"
                    class="text-muted-foreground group-hover/bar:text-foreground min-w-0 truncate ps-1"
                    >{{ bar.event.title }}</span
                >
            </component>

            <div
                v-if="hint"
                class="pointer-events-none absolute inset-0 flex items-center"
                :class="{ 'justify-end': hint.direction === 'after' }"
            >
                <button
                    type="button"
                    class="bg-card text-muted-foreground hover:text-foreground pointer-events-auto sticky z-10 flex items-center gap-1 rounded-full border px-2 py-0.5 text-[0.6875rem] whitespace-nowrap shadow-xs transition-colors"
                    :class="
                        hint.direction === 'before'
                            ? 'left-[calc(var(--timeline-column)+0.5rem)]'
                            : 'right-2'
                    "
                    :title="`Aller au ${formatAxisDay(hint.date)}`"
                    @click="emit('goToDay', hint.day)"
                >
                    <ChevronLeft
                        v-if="hint.direction === 'before'"
                        class="size-3"
                    />
                    {{ formatAxisDay(hint.date) }}
                    <ChevronRight
                        v-if="hint.direction === 'after'"
                        class="size-3"
                    />
                </button>
            </div>
        </div>
    </div>
</template>
