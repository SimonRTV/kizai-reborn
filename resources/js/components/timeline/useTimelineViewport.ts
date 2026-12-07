import {
    useEventListener,
    usePreferredReducedMotion,
    useResizeObserver,
    watchDebounced,
} from '@vueuse/core';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    type Ref,
} from 'vue';
import { addDays, daysBetween } from './timelineDates';
import {
    DEFAULT_VISIBLE_DAYS,
    anchoredScroll,
    clampVisibleDays,
    timelineDomain,
    type TimelineDomain,
} from './timelineScale';

/** How long a jump or a preset glides, unless motion is reduced. */
const GLIDE_MS = 280;
/** The zoom a phone opens with. */
const NARROW_VISIBLE_DAYS = 14;
/** Bars are rendered this many screens beyond the view, so scrolling rarely has to render any. */
const RENDER_OVERSCAN = 0.75;
/** But never more pixels than this on each side: on a very wide screen, that share would be thousands of them. */
const MAX_RENDER_OVERSCAN_PX = 1500;

/**
 * Where the timeline looks: the zoom (as days on screen, so a resize keeps the same period), the
 * scroll position and the days around them to render. The scroller stays the source of truth for
 * the scroll position, and every change of zoom sets the content's width and the scroll in the same
 * tick, so the moment under the pointer never jumps.
 *
 * The timeline may be mounted out of sight, in a tab or a panel with no width yet. Nothing is
 * positioned on a guess then: the first real width does the initial positioning, and `ready` waits
 * for it. A timeline hidden later on comes back on the day it left.
 */
export function useTimelineViewport(options: {
    scroller: Ref<HTMLElement | null>;
    content: Ref<HTMLElement | null>;
    today: () => string;
    columnWidth: Ref<number>;
    /** Where to open, once the width is known; told the days on screen, the zoom being stored. */
    initialStart: (visibleDays: number) => string;
    /** Under which key the zoom is remembered. */
    visibleDaysKey: string;
}) {
    const { scroller, content, columnWidth } = options;
    const reducedMotion = usePreferredReducedMotion();

    /* Not `useStorage`: following the zoom of another tab would move this one's view to another date. */
    const visibleDays = ref(DEFAULT_VISIBLE_DAYS);

    function restoreZoom(): void {
        try {
            const stored = Number(localStorage.getItem(options.visibleDaysKey));

            if (stored > 0) {
                visibleDays.value = clampVisibleDays(stored);
            } else if (window.innerWidth < 640) {
                /* Days a finger can tap. */
                visibleDays.value = NARROW_VISIBLE_DAYS;
            }
        } catch {
            /* Storage may be refused: the zoom is then the default one. */
        }
    }

    watchDebounced(
        visibleDays,
        (days) => {
            try {
                localStorage.setItem(options.visibleDaysKey, String(days));
            } catch {
                /* As above. */
            }
        },
        { debounce: 150 },
    );

    const domain = shallowRef<TimelineDomain>(timelineDomain(options.today()));
    const viewportWidth = ref(0);
    const viewportHeight = ref(0);
    const scrollX = ref(0);
    const scrollY = ref(0);
    const ready = ref(false);

    /** Days rendered around the view; only moves once the view nears its edge. */
    const renderFrom = ref(0);
    const renderUntil = ref(0);

    const dayWidth = computed(() =>
        viewportWidth.value > 0
            ? viewportWidth.value / clampVisibleDays(visibleDays.value)
            : 32,
    );
    const contentWidth = computed(() => domain.value.days * dayWidth.value);
    const fromDay = computed(() => scrollX.value / dayWidth.value);
    const untilDay = computed(
        () => fromDay.value + viewportWidth.value / dayWidth.value,
    );
    /** The browser rounds the scroll, so a day whose edge is under a pixel away counts as reached. */
    const firstDay = computed(() =>
        Math.floor(fromDay.value + 1 / dayWidth.value),
    );
    const visibleFrom = computed(() =>
        addDays(domain.value.start, firstDay.value),
    );
    const visibleUntil = computed(() =>
        addDays(
            domain.value.start,
            Math.max(firstDay.value, Math.ceil(untilDay.value) - 1),
        ),
    );

    function updateRenderWindow(): void {
        const visible = untilDay.value - fromDay.value;
        const margin = Math.min(
            visible * RENDER_OVERSCAN,
            MAX_RENDER_OVERSCAN_PX / dayWidth.value,
        );

        if (
            fromDay.value - renderFrom.value < margin / 3 ||
            renderUntil.value - untilDay.value < margin / 3 ||
            renderUntil.value - renderFrom.value > visible + 3 * margin
        ) {
            renderFrom.value = fromDay.value - margin;
            renderUntil.value = untilDay.value + margin;
        }
    }

    function writeContentWidth(): void {
        if (content.value) {
            content.value.style.width = `${columnWidth.value + contentWidth.value}px`;
        }
    }

    let positioned = false;
    let hiddenAtDay: number | null = null;

    /** Opens on the page's start, at the first moment there is a real width to count it with. */
    async function positionInitially(): Promise<void> {
        positioned = true;

        const start = options.initialStart(clampVisibleDays(visibleDays.value));

        ensureDomain([start]);
        writeContentWidth();
        await nextTick();
        setView(visibleDays.value, dayOf(start) * dayWidth.value);
        ready.value = true;
    }

    function measure(): void {
        if (!scroller.value) {
            return;
        }

        const width = Math.max(
            0,
            scroller.value.clientWidth - columnWidth.value,
        );

        if (width === 0 && viewportWidth.value > 0) {
            hiddenAtDay = fromDay.value;
        }

        viewportWidth.value = width;
        viewportHeight.value = scroller.value.clientHeight;

        if (width === 0) {
            return;
        }

        if (!positioned) {
            void positionInitially();
        } else if (hiddenAtDay !== null) {
            const day = hiddenAtDay;

            hiddenAtDay = null;
            setView(visibleDays.value, day * dayWidth.value);
        }
    }

    /** Sets the zoom and the scroll position together, without waiting for a render. */
    function setView(days: number, scrollLeft: number): void {
        visibleDays.value = clampVisibleDays(days);
        writeContentWidth();

        if (scroller.value) {
            scroller.value.scrollLeft = scrollLeft;
            scrollX.value = scroller.value.scrollLeft;
        }

        updateRenderWindow();
    }

    let glide: number | null = null;
    let glideDays = 0;

    function cancelGlide(): void {
        if (glide !== null) {
            cancelAnimationFrame(glide);
            glide = null;
        }
    }

    /** The zoom on screen, or the one being glided to: what interrupts a glide must not freeze it halfway. */
    function settledDays(): number {
        return glide === null ? visibleDays.value : glideDays;
    }

    function widthFor(days: number): number {
        return viewportWidth.value / clampVisibleDays(days);
    }

    /** Glides to a zoom with a given day at the left edge. */
    function glideTo(days: number, startDay: number): void {
        cancelGlide();

        const target = clampVisibleDays(days);

        if (reducedMotion.value === 'reduce' || viewportWidth.value === 0) {
            setView(target, startDay * widthFor(target));

            return;
        }

        const fromVisible = clampVisibleDays(visibleDays.value);
        const fromStart = fromDay.value;
        const started = performance.now();

        const step = (now: number): void => {
            const progress = Math.min(1, (now - started) / GLIDE_MS);
            const eased = 1 - (1 - progress) ** 3;
            const current =
                progress === 1
                    ? target
                    : Math.exp(
                          Math.log(fromVisible) +
                              (Math.log(target) - Math.log(fromVisible)) *
                                  eased,
                      );

            setView(
                current,
                (fromStart + (startDay - fromStart) * eased) *
                    widthFor(current),
            );
            glide = progress < 1 ? requestAnimationFrame(step) : null;
        };

        glideDays = target;
        glide = requestAnimationFrame(step);
    }

    /** Jumps to a zoom with a given day at the left edge, as a drag on the overview does. */
    function setViewAtDay(days: number, startDay: number): void {
        cancelGlide();
        setView(days, startDay * widthFor(days));
    }

    /** Zooms keeping the moment `anchor` pixels into the view where it is. */
    function zoomAt(days: number, anchor = viewportWidth.value / 2): void {
        cancelGlide();

        const target = clampVisibleDays(days);

        setView(
            target,
            anchoredScroll(
                scrollX.value,
                anchor,
                dayWidth.value,
                widthFor(target),
            ),
        );
    }

    /** Glides to a zoom around the middle of the view. */
    function glideZoom(days: number): void {
        const target = clampVisibleDays(days);
        const middle = (fromDay.value + untilDay.value) / 2;

        glideTo(target, middle - target / 2);
    }

    function dayOf(date: string): number {
        return daysBetween(domain.value.start, date);
    }

    /** Stretches the domain to hold the given days, keeping the view on the same moment. */
    function ensureDomain(dates: string[]): void {
        const lastDay = addDays(domain.value.start, domain.value.days - 1);

        if (
            dates.every((date) => date >= domain.value.start && date <= lastDay)
        ) {
            return;
        }

        const asked = timelineDomain(options.today(), dates);
        const askedLastDay = addDays(asked.start, asked.days - 1);
        const start =
            asked.start < domain.value.start ? asked.start : domain.value.start;
        const last = askedLastDay > lastDay ? askedLastDay : lastDay;
        const next = { start, days: daysBetween(start, last) + 1 };

        const shift = daysBetween(next.start, domain.value.start);
        const left = scrollX.value + shift * dayWidth.value;

        domain.value = next;
        renderFrom.value += shift;
        renderUntil.value += shift;
        writeContentWidth();

        if (scroller.value) {
            scroller.value.scrollLeft = left;
            scrollX.value = scroller.value.scrollLeft;
        }
    }

    function panBy(pixels: number): void {
        cancelGlide();
        scroller.value?.scrollBy({
            left: pixels,
            behavior: reducedMotion.value === 'reduce' ? 'auto' : 'smooth',
        });
    }

    useEventListener(
        scroller,
        'scroll',
        () => {
            if (scroller.value) {
                scrollX.value = scroller.value.scrollLeft;
                scrollY.value = scroller.value.scrollTop;
                updateRenderWindow();
            }
        },
        { passive: true },
    );

    useResizeObserver(scroller, () => {
        const start = fromDay.value;
        const hadWidth = viewportWidth.value > 0;

        measure();

        if (viewportWidth.value > 0 && hadWidth) {
            setView(visibleDays.value, start * dayWidth.value);
        }
    });

    onMounted(() => {
        restoreZoom();
        measure();
    });

    onBeforeUnmount(cancelGlide);

    return {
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
        setView,
        setViewAtDay,
        glideTo,
        glideZoom,
        zoomAt,
        panBy,
        dayOf,
        ensureDomain,
        cancelGlide,
        writeContentWidth,
    };
}
