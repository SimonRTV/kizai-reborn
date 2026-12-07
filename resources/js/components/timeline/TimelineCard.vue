<script setup lang="ts">
import { AlertTriangle } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import { daysBetween } from './timelineDates';
import {
    familyOf,
    type TimelineBar,
    type TimelineFamily,
} from './timelineScale';

const props = defineProps<{
    bar: TimelineBar;
    families: Record<string, TimelineFamily>;
    /** The row the bar is on. */
    rowLabel: string;
    /** The box to sit beside, in viewport pixels. */
    anchor: { left: number; right: number; top: number; bottom: number };
    /** Why the event is pointed out, if it is. */
    flaggedText?: string | null;
}>();

const GAP = 8;
const EDGE = 8;

const card = ref<HTMLElement | null>(null);
const width = ref(0);
const height = ref(0);

/** Before the first paint, or the card shows where a card of no size would sit, then jumps to its place. */
function measure(): void {
    width.value = card.value?.offsetWidth ?? 0;
    height.value = card.value?.offsetHeight ?? 0;
}

onMounted(measure);
watch(() => props.bar, measure, { flush: 'post' });

const family = computed(() => familyOf(props.families, props.bar.event.family));

const duration = computed(() => {
    /* What goes on past the loaded period has no known length. */
    if (props.bar.startsBefore || props.bar.endsAfter) {
        return null;
    }

    const days = daysBetween(props.bar.event.start, props.bar.event.last) + 1;

    return days > 1 ? `${days} jours` : null;
});

const position = computed(() => {
    const above = props.anchor.top - height.value - GAP;
    const top =
        above >= EDGE
            ? above
            : Math.min(
                  props.anchor.bottom + GAP,
                  window.innerHeight - height.value - EDGE,
              );
    const left = Math.min(
        Math.max(
            EDGE,
            (props.anchor.left + props.anchor.right) / 2 - width.value / 2,
        ),
        window.innerWidth - width.value - EDGE,
    );

    return { top: `${top}px`, left: `${left}px` };
});
</script>

<template>
    <div
        ref="card"
        class="animate-in bg-popover text-popover-foreground animation-duration-100 fade-in-0 pointer-events-none fixed z-[60] flex w-72 max-w-[calc(100vw-1rem)] flex-col gap-2 rounded-lg border p-3 text-sm shadow-lg"
        :style="position"
        role="tooltip"
    >
        <p class="text-muted-foreground flex items-center gap-2 text-xs">
            <span
                class="size-2 shrink-0 rounded-full"
                :style="{ backgroundColor: family.color }"
            />
            {{ family.label }}
        </p>
        <p class="leading-snug font-medium">{{ bar.event.title }}</p>
        <p class="text-muted-foreground text-xs tabular-nums">
            {{ bar.event.when }}<span v-if="duration"> · {{ duration }}</span>
        </p>
        <p class="border-t pt-2 text-xs font-medium">{{ rowLabel }}</p>
        <dl
            v-if="bar.event.details?.length"
            class="flex flex-col gap-1 text-xs"
        >
            <div
                v-for="detail in bar.event.details"
                :key="detail.label"
                class="flex gap-2"
            >
                <dt class="text-muted-foreground shrink-0">
                    {{ detail.label }}
                </dt>
                <dd class="line-clamp-1 min-w-0">{{ detail.value }}</dd>
            </div>
        </dl>
        <p
            v-if="flaggedText"
            class="text-destructive flex items-center gap-1.5 text-xs font-medium"
        >
            <AlertTriangle class="size-3.5 shrink-0" />
            {{ flaggedText }}
        </p>
    </div>
</template>
