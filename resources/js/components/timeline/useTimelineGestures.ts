import { defaultDocument, useEventListener, useScrollLock } from '@vueuse/core';
import { ref, watch, type Ref } from 'vue';
import { zoomStep } from './timelineScale';
import type { useTimelineViewport } from './useTimelineViewport';

/** A press that moves less than this is a click. */
const DRAG_THRESHOLD_PX = 4;

type Gesture =
    | {
          mode: 'pan';
          pointerId: number;
          lastX: number;
          lastY: number;
      }
    | { mode: 'select'; pointerId: number; anchorDay: number }
    | { mode: 'column'; pointerId: number; startX: number; startWidth: number };

/**
 * How hands move a timeline: drag to pan, shift-drag to frame a period, ctrl+wheel or pinch to zoom,
 * a handle to resize the label column, and the keyboard. It only needs a scroller and a viewport, so
 * a page with its own track can have the same gestures.
 */
export function useTimelineGestures(options: {
    scroller: Ref<HTMLElement | null>;
    column: Ref<number>;
    setColumn: (width: number) => void;
    viewport: Pick<
        ReturnType<typeof useTimelineViewport>,
        | 'viewportWidth'
        | 'scrollX'
        | 'dayWidth'
        | 'glideTo'
        | 'glideZoom'
        | 'zoomAt'
        | 'panBy'
        | 'cancelGlide'
    > & { visibleDays: { readonly value: number } };
    /** What a press on the lanes leaves alone, because it does something of its own there. */
    ignoreSelector?: string;
    /** Told when a gesture starts, so whatever floats over the lanes can step aside. */
    onInteract?: () => void;
    /** What the keys do beyond moving and zooming. */
    actions: {
        fit: () => void;
        goToToday: () => void;
        toggleFullscreen: () => void;
        fullscreen: Ref<boolean>;
    };
}) {
    const { scroller, column, viewport, actions } = options;
    const {
        visibleDays,
        viewportWidth,
        scrollX,
        dayWidth,
        glideTo,
        glideZoom,
        zoomAt,
        panBy,
        cancelGlide,
    } = viewport;
    const ignoreSelector = options.ignoreSelector ?? 'button, a';

    let gesture: Gesture | null = null;
    /** Whether the last press moved, so that the click ending a drag is not taken for one. */
    let dragged = false;
    let pressedAt: { x: number; y: number } | null = null;
    const panning = ref(false);
    const selection = ref<{ from: number; until: number } | null>(null);
    const cursorDay = ref<number | null>(null);

    function isGesturing(): boolean {
        return gesture !== null;
    }

    function dayAtPointer(clientX: number): number {
        const rect = scroller.value?.getBoundingClientRect();

        return (
            (clientX - (rect?.left ?? 0) - column.value + scrollX.value) /
            dayWidth.value
        );
    }

    function isOverLanes(event: MouseEvent): boolean {
        const element = scroller.value;

        if (!element) {
            return false;
        }

        const rect = element.getBoundingClientRect();
        const x = event.clientX - rect.left;
        const y = event.clientY - rect.top;

        return (
            x > column.value &&
            x < element.clientWidth &&
            y < element.clientHeight
        );
    }

    /** Not a right click, nor the ctrl+click macOS takes for one: its menu may swallow the release. */
    function isPlainPress(event: PointerEvent): boolean {
        return event.button === 0 && !event.ctrlKey;
    }

    function pointerDown(event: PointerEvent): void {
        dragged = false;
        pressedAt = { x: event.clientX, y: event.clientY };

        if (
            event.pointerType !== 'mouse' ||
            !isPlainPress(event) ||
            !isOverLanes(event)
        ) {
            return;
        }

        scroller.value?.focus({ preventScroll: true });

        if ((event.target as HTMLElement).closest(ignoreSelector)) {
            return;
        }

        cancelGlide();
        options.onInteract?.();
        dragged = event.shiftKey;

        if (event.shiftKey) {
            const anchorDay = dayAtPointer(event.clientX);

            gesture = { mode: 'select', pointerId: event.pointerId, anchorDay };
            selection.value = { from: anchorDay, until: anchorDay };
        } else {
            gesture = {
                mode: 'pan',
                pointerId: event.pointerId,
                lastX: event.clientX,
                lastY: event.clientY,
            };
            panning.value = true;
        }

        scroller.value?.setPointerCapture(event.pointerId);
        event.preventDefault();
    }

    function pointerMove(event: PointerEvent): void {
        /* The release can go missing, so a gesture also ends when the button is found to be up. */
        if (gesture && event.buttons === 0) {
            pointerUp();
        }

        if (gesture?.mode === 'pan' && scroller.value) {
            dragged ||=
                pressedAt !== null &&
                Math.hypot(
                    event.clientX - pressedAt.x,
                    event.clientY - pressedAt.y,
                ) > DRAG_THRESHOLD_PX;
            /* Step by step: the days may be laid out anew during a drag, when more of them load. */
            scroller.value.scrollLeft -= event.clientX - gesture.lastX;
            scroller.value.scrollTop -= event.clientY - gesture.lastY;
            gesture.lastX = event.clientX;
            gesture.lastY = event.clientY;

            return;
        }

        if (gesture?.mode === 'select') {
            const day = dayAtPointer(event.clientX);

            selection.value = {
                from: Math.min(gesture.anchorDay, day),
                until: Math.max(gesture.anchorDay, day),
            };

            return;
        }

        if (gesture?.mode === 'column') {
            options.setColumn(
                gesture.startWidth + event.clientX - gesture.startX,
            );

            return;
        }

        cursorDay.value =
            event.pointerType === 'mouse' && isOverLanes(event)
                ? dayAtPointer(event.clientX)
                : null;
    }

    function pointerUp(): void {
        if (gesture?.mode === 'select' && selection.value) {
            const { from, until } = selection.value;

            if (until - from >= 0.5) {
                glideTo(until - from, from);
            }
        }

        gesture = null;
        panning.value = false;
        selection.value = null;
    }

    /** The day clicked on the lanes, unless the click ends a drag or is meant for something on them. */
    function clickedDay(event: MouseEvent): number | null {
        /* Measured as well: a drag whose moves went missing is not a click either. */
        const moved =
            dragged ||
            (pressedAt !== null &&
                Math.hypot(
                    event.clientX - pressedAt.x,
                    event.clientY - pressedAt.y,
                ) > DRAG_THRESHOLD_PX);

        return moved ||
            !isOverLanes(event) ||
            (event.target as HTMLElement).closest(ignoreSelector)
            ? null
            : dayAtPointer(event.clientX);
    }

    function pointerLeave(): void {
        cursorDay.value = null;
    }

    function startColumnResize(event: PointerEvent): void {
        if (!isPlainPress(event)) {
            return;
        }

        dragged = true;
        gesture = {
            mode: 'column',
            pointerId: event.pointerId,
            startX: event.clientX,
            startWidth: column.value,
        };
        scroller.value?.setPointerCapture(event.pointerId);
        event.preventDefault();
        event.stopPropagation();
    }

    /* Moving the scroller in the page, as full screen does, takes the capture away with no release. */
    useEventListener(scroller, 'lostpointercapture', pointerUp);

    useEventListener(
        scroller,
        'wheel',
        (event: WheelEvent) => {
            if (!event.ctrlKey && !event.metaKey) {
                return;
            }

            event.preventDefault();
            options.onInteract?.();

            const rect = scroller.value?.getBoundingClientRect();
            const anchor = Math.min(
                viewportWidth.value,
                Math.max(0, event.clientX - (rect?.left ?? 0) - column.value),
            );
            const delta = Math.min(
                60,
                Math.max(
                    -60,
                    event.deltaMode === 1 ? event.deltaY * 20 : event.deltaY,
                ),
            );

            zoomAt(visibleDays.value * Math.exp(delta * 0.01), anchor);
        },
        { passive: false },
    );

    let pinch: { distance: number; days: number } | null = null;

    function touchDistance(touches: TouchList): number {
        return Math.hypot(
            touches[0].clientX - touches[1].clientX,
            touches[0].clientY - touches[1].clientY,
        );
    }

    useEventListener(
        scroller,
        'touchstart',
        (event: TouchEvent) => {
            if (event.touches.length === 2) {
                pinch = {
                    distance: touchDistance(event.touches),
                    days: visibleDays.value,
                };
            }
        },
        { passive: true },
    );

    useEventListener(
        scroller,
        'touchmove',
        (event: TouchEvent) => {
            if (pinch && event.touches.length === 2) {
                event.preventDefault();

                const rect = scroller.value?.getBoundingClientRect();
                const middle =
                    (event.touches[0].clientX + event.touches[1].clientX) / 2;

                zoomAt(
                    pinch.days *
                        (pinch.distance / touchDistance(event.touches)),
                    Math.max(0, middle - (rect?.left ?? 0) - column.value),
                );
            }
        },
        { passive: false },
    );

    useEventListener(scroller, 'touchend', () => {
        pinch = null;
    });

    function onKeydown(event: KeyboardEvent): void {
        if (event.defaultPrevented) {
            return;
        }

        const target = event.target as HTMLElement;

        if (
            event.ctrlKey ||
            event.metaKey ||
            event.altKey ||
            target.closest(
                'input, textarea, select, [role="menu"], [role="tablist"], [role="slider"], [role="grid"]',
            )
        ) {
            return;
        }

        const keys: Record<string, () => void> = {
            ArrowLeft: () => panBy(-viewportWidth.value * 0.25),
            ArrowRight: () => panBy(viewportWidth.value * 0.25),
            '+': () => glideZoom(zoomStep(visibleDays.value, 'in')),
            '=': () => glideZoom(zoomStep(visibleDays.value, 'in')),
            '-': () => glideZoom(zoomStep(visibleDays.value, 'out')),
            '0': actions.fit,
            t: actions.goToToday,
            Home: actions.goToToday,
            f: actions.toggleFullscreen,
        };
        const action = keys[event.key];

        if (action) {
            event.preventDefault();
            action();
        }
    }

    /*
     * In full screen the keys hold wherever the focus is: closing a dialog or pressing a disabled
     * button leaves it on the body, out of reach of a listener on the timeline, and the tabs and the
     * slider keep the arrows for themselves. Heard on the way down, before a dialog or a menu closes
     * on the same Escape and is gone: that press is theirs.
     */
    useEventListener(
        'keydown',
        (event: KeyboardEvent) => {
            if (
                !actions.fullscreen.value ||
                defaultDocument?.querySelector('[data-dismissable-layer]')
            ) {
                return;
            }

            if (event.key === 'Escape') {
                actions.fullscreen.value = false;
            } else if (event.target === defaultDocument?.body) {
                onKeydown(event);
            }
        },
        { capture: true },
    );

    /* Nothing of the page moves under a full screen timeline, wherever the wheel is. */
    const pageLocked = useScrollLock(defaultDocument?.documentElement ?? null);

    watch(actions.fullscreen, (isFullscreen) => {
        pageLocked.value = isFullscreen;
    });

    return {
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
    };
}
