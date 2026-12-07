import { addDays, daysBetween, startOfWeek } from './timelineDates';

/*
 * The geometry of a timeline, free of the DOM and of what the timeline is about: everything is
 * counted in days from the start of the laid out domain, and only turned into pixels with the
 * width of a day.
 */

/** A period of days, both included. */
export type TimelineRange = { from: string; until: string };

/** Something that takes time on a row. Its days are the ones of the page's time zone, never the browser's. */
export type TimelineEvent = {
    id: string;
    /** The title on the lanes and on the hover card. */
    title: string;
    /** The first and the last day it touches, as `Y-m-d`. */
    start: string;
    last: string;
    /** No known end: `last` is only where the loaded period stops. */
    openEnded?: boolean;
    /** Its colour and its legend, among the families of the page. */
    family: string;
    /** The exact period, for the hover card and assistive technology. */
    when: string;
    /** More lines on the hover card. */
    details?: { label: string; value: string }[];
    /** Where the bar leads; without one it only tells. */
    href?: string;
};

/** An event on the lanes, counted in days from the start of the range it was laid out over. */
export type TimelineBar = {
    event: TimelineEvent;
    /** Days from the start of the range to the start of the event, hours included as a share of a day. */
    offset: number;
    /** How long it lasts, in days. */
    span: number;
    /** Days its title may take from its start: its span, or the free room after it when that is longer. */
    reserved: number;
    lane: number;
    startsBefore: boolean;
    endsAfter: boolean;
};

/** The closest the timeline zooms in, in days on screen. */
export const MIN_VISIBLE_DAYS = 3;

/** The furthest it zooms out. A page that loads as the view moves must be able to load this much. */
export const MAX_VISIBLE_DAYS = 366;

export const TIMELINE_PRESETS = [
    { key: '2w', label: '2 sem.', days: 14 },
    { key: '6w', label: '6 sem.', days: 42 },
    { key: '3m', label: 'Trimestre', days: 91 },
    { key: '6m', label: 'Semestre', days: 182 },
    { key: '1y', label: 'Année', days: 365 },
] as const;

export type TimelinePresetKey = (typeof TIMELINE_PRESETS)[number]['key'];

/** From this width of a day on, the scale shows the hours. */
export const HOURLY_DAY_WIDTH = 96;

/** Below this width of a day, titles stay out of the lanes and go to the card on hover. */
export const MIN_LABELLED_DAY_WIDTH = 16;
/** Rough width of a character of the bar titles. */
const LABEL_CHAR_WIDTH = 6.5;
const LABEL_PADDING = 16;
/** Narrower room carries no title rather than a cut-off letter or two. */
const MIN_LABEL_WIDTH = 36;
const MIN_BAR_WIDTH = 3;
/** Less than ten seconds apart, the rounding of an offset: one bar ends as the other starts. */
const SAME_INSTANT_DAYS = 0.0001;

export function clampVisibleDays(days: number): number {
    return Math.min(MAX_VISIBLE_DAYS, Math.max(MIN_VISIBLE_DAYS, days));
}

/** The zoom of a timeline nobody has chosen one for. */
export const DEFAULT_VISIBLE_DAYS = 42;

/** The preset the zoom is on, give or take the few percent a resize or a gesture leaves. */
export function matchingPreset(
    visibleDays: number,
): TimelinePresetKey | undefined {
    return TIMELINE_PRESETS.find(
        (preset) => Math.abs(preset.days - visibleDays) / preset.days < 0.04,
    )?.key;
}

/** One click of the zoom buttons: towards the next preset when one is close, else a fixed ratio. */
export function zoomStep(visibleDays: number, direction: 'in' | 'out'): number {
    return clampVisibleDays(
        direction === 'in' ? visibleDays / 1.5 : visibleDays * 1.5,
    );
}

/** The zoom slider's position, 0 (furthest out) to 100 (closest in), on a log scale. */
export function zoomToSlider(visibleDays: number): number {
    return (
        (100 * Math.log(MAX_VISIBLE_DAYS / clampVisibleDays(visibleDays))) /
        Math.log(MAX_VISIBLE_DAYS / MIN_VISIBLE_DAYS)
    );
}

export function sliderToZoom(position: number): number {
    return clampVisibleDays(
        MAX_VISIBLE_DAYS *
            (MAX_VISIBLE_DAYS / MIN_VISIBLE_DAYS) ** (-position / 100),
    );
}

/** The scroll position that keeps the same moment under a point `anchor` pixels into the viewport. */
export function anchoredScroll(
    scrollLeft: number,
    anchor: number,
    fromDayWidth: number,
    toDayWidth: number,
): number {
    return ((scrollLeft + anchor) / fromDayWidth) * toDayWidth - anchor;
}

export type TimelineDomain = { start: string; days: number };

/**
 * The days that can be scrolled to: a couple of years around today, more if a date asks for it,
 * from a Monday so the weeks line up. Loading follows the view, so a wide domain costs nothing.
 */
export function timelineDomain(
    today: string,
    dates: string[] = [],
    yearsAround = 2,
): TimelineDomain {
    const around = yearsAround * 366;
    const earliest = dates.reduce(
        (soonest, date) => (date < soonest ? date : soonest),
        addDays(today, -around),
    );
    const latest = dates.reduce(
        (furthest, date) => (date > furthest ? date : furthest),
        addDays(today, around),
    );
    const start = startOfWeek(addDays(earliest, -28));

    return { start, days: daysBetween(start, latest) + 29 };
}

export type AxisScale = 'hours' | 'days' | 'weeks' | 'months';

export function axisScale(dayWidth: number): AxisScale {
    if (dayWidth >= HOURLY_DAY_WIDTH) {
        return 'hours';
    }

    if (dayWidth >= 20) {
        return 'days';
    }

    return dayWidth >= 6 ? 'weeks' : 'months';
}

/** The ISO 8601 week number of a `Y-m-d` day. */
export function isoWeek(date: string): number {
    const thursday = addDays(startOfWeek(date), 3);
    const firstOfYear = `${thursday.slice(0, 4)}-01-01`;

    return Math.floor(daysBetween(firstOfYear, thursday) / 7) + 1;
}

export type AxisSegment = {
    key: string;
    label: string;
    /** A longer form, for the tooltip and assistive technology. */
    title: string;
    offset: number;
    span: number;
    /** Set on the segments that open the day of today. */
    isCurrent?: boolean;
    secondary?: string;
    /** The day of a segment that falls on a weekend. */
    isWeekend?: boolean;
};

export type TimelineAxis = {
    scale: AxisScale;
    top: AxisSegment[];
    bottom: AxisSegment[];
};

function formatter(options: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
    return new Intl.DateTimeFormat('fr-CH', { timeZone: 'UTC', ...options });
}

const FORMATS = {
    day: formatter({
        weekday: 'short',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    }),
    dayShort: formatter({ weekday: 'short', day: 'numeric', month: 'short' }),
    weekday: formatter({ weekday: 'narrow' }),
    month: formatter({ month: 'long', year: 'numeric' }),
    monthShort: formatter({ month: 'short' }),
    monthNarrow: formatter({ month: 'narrow' }),
    range: formatter({ day: 'numeric', month: 'short', year: 'numeric' }),
};

function utc(date: string): Date {
    return new Date(`${date.slice(0, 10)}T00:00:00Z`);
}

/** "lun. 5 oct.", the day under the pointer. */
export function formatAxisDay(date: string): string {
    return FORMATS.dayShort.format(utc(date));
}

/** "28 sept. – 8 nov. 2026", the period on screen. */
export function formatPeriod(from: string, until: string): string {
    return FORMATS.range.formatRange(utc(from), utc(until));
}

function firstOfMonth(date: string): string {
    return `${date.slice(0, 7)}-01`;
}

function firstOfNextMonth(date: string): string {
    const [year, month] = date.split('-').map(Number);

    return new Date(Date.UTC(year, month, 1)).toISOString().slice(0, 10);
}

/** Runs of whole days cut by `nextStart`, from the one holding `fromDay` past `untilDay`. */
function periods(
    domainStart: string,
    fromDay: number,
    untilDay: number,
    opening: (date: string) => string,
    next: (date: string) => string,
): { start: string; offset: number; span: number }[] {
    const found: { start: string; offset: number; span: number }[] = [];
    const until = addDays(domainStart, Math.ceil(untilDay));
    let start = opening(addDays(domainStart, Math.floor(fromDay)));

    while (start <= until) {
        const after = next(start);

        found.push({
            start,
            offset: daysBetween(domainStart, start),
            span: daysBetween(start, after),
        });
        start = after;
    }

    return found;
}

function monthSegments(
    domainStart: string,
    fromDay: number,
    untilDay: number,
): AxisSegment[] {
    return periods(
        domainStart,
        fromDay,
        untilDay,
        firstOfMonth,
        firstOfNextMonth,
    ).map(({ start, offset, span }) => ({
        key: start.slice(0, 7),
        label: FORMATS.month.format(utc(start)),
        title: FORMATS.month.format(utc(start)),
        offset,
        span,
    }));
}

function daySegments(
    domainStart: string,
    fromDay: number,
    untilDay: number,
    today: string,
    label: (date: string) => string,
): AxisSegment[] {
    return periods(
        domainStart,
        fromDay,
        untilDay,
        (date) => date,
        (date) => addDays(date, 1),
    ).map(({ start, offset, span }) => ({
        key: start,
        label: label(start),
        title: FORMATS.day.format(utc(start)),
        offset,
        span,
        isCurrent: start === today,
        isWeekend: utc(start).getUTCDay() % 6 === 0,
    }));
}

/** Every width of a day at which `timelineAxis` changes what it returns, widest first. */
const AXIS_TIERS = [528, 176, HOURLY_DAY_WIDTH, 24, 20, 6, 1.5];

/** The width of a day that gives the same scale as this one, and stays the same until a threshold is crossed. */
export function axisTier(dayWidth: number): number {
    return AXIS_TIERS.find((tier) => dayWidth >= tier) ?? 1;
}

function hourStep(dayWidth: number): number {
    if (dayWidth >= 528) {
        return 1;
    }

    return dayWidth >= 176 ? 3 : 6;
}

/**
 * The two rows of the scale for a width of a day, over the days on screen. The top row names long
 * periods the pointer can zoom into; the bottom row counts what the width has room for.
 */
export function timelineAxis(
    domainStart: string,
    dayWidth: number,
    fromDay: number,
    untilDay: number,
    today: string,
): TimelineAxis {
    const scale = axisScale(dayWidth);

    if (scale === 'hours') {
        const days = daySegments(
            domainStart,
            fromDay,
            untilDay,
            today,
            (date) => FORMATS.dayShort.format(utc(date)),
        );
        const step = hourStep(dayWidth);

        return {
            scale,
            top: days,
            bottom: days.flatMap((day) =>
                Array.from({ length: 24 / step }, (_, index) => ({
                    key: `${day.key}-${index}`,
                    label: `${String(index * step).padStart(2, '0')}h`,
                    title: `${day.title}, ${String(index * step).padStart(2, '0')}h`,
                    offset: day.offset + (index * step) / 24,
                    span: step / 24,
                })),
            ),
        };
    }

    if (scale === 'days') {
        return {
            scale,
            top: monthSegments(domainStart, fromDay, untilDay),
            bottom: daySegments(domainStart, fromDay, untilDay, today, (date) =>
                String(Number(date.slice(8, 10))),
            ).map((day) => ({
                ...day,
                secondary:
                    dayWidth >= 24
                        ? FORMATS.weekday.format(utc(day.key))
                        : undefined,
            })),
        };
    }

    if (scale === 'weeks') {
        const currentWeek = startOfWeek(today);

        return {
            scale,
            top: monthSegments(domainStart, fromDay, untilDay),
            bottom: periods(
                domainStart,
                fromDay,
                untilDay,
                startOfWeek,
                (date) => addDays(date, 7),
            ).map(({ start, offset, span }) => ({
                key: start,
                label: `S${isoWeek(start)}`,
                title: `Semaine ${isoWeek(start)}, du ${formatPeriod(start, addDays(start, 6))}`,
                offset,
                span,
                isCurrent: start === currentWeek,
            })),
        };
    }

    const months = periods(
        domainStart,
        fromDay,
        untilDay,
        firstOfMonth,
        firstOfNextMonth,
    );

    return {
        scale,
        top: periods(
            domainStart,
            fromDay,
            untilDay,
            (date) => `${date.slice(0, 4)}-01-01`,
            (date) => `${Number(date.slice(0, 4)) + 1}-01-01`,
        ).map(({ start, offset, span }) => ({
            key: start.slice(0, 4),
            label: start.slice(0, 4),
            title: `Année ${start.slice(0, 4)}`,
            offset,
            span,
        })),
        bottom: months.map(({ start, offset, span }) => ({
            key: start,
            label: (dayWidth >= 1.5
                ? FORMATS.monthShort
                : FORMATS.monthNarrow
            ).format(utc(start)),
            title: FORMATS.month.format(utc(start)),
            offset,
            span,
            isCurrent: start === firstOfMonth(today),
        })),
    };
}

/**
 * How a family of events reads on a timeline. The look says more than the colour: `tentative` is not
 * settled yet, `hatched` is out of order, and `solid` asks for attention.
 */
export type TimelineFamily = {
    label: string;
    color: string;
    look?: 'soft' | 'tentative' | 'hatched' | 'solid';
};

/** For a family the page did not describe: the timeline stays standing and names it as it is. */
const UNKNOWN_FAMILY_COLOR = '#64748b';

export function familyOf(
    families: Record<string, TimelineFamily>,
    family: string,
): TimelineFamily {
    return families[family] ?? { label: family, color: UNKNOWN_FAMILY_COLOR };
}

/** What a page is asked to lay its rows out over: the whole domain, at the settled zoom. */
export type TimelineLayout = {
    start: string;
    days: number;
    /** The days the title of an event needs, at the settled zoom. */
    labelDays: (event: TimelineEvent) => number;
};

/**
 * A line of the timeline as a page describes it. Rows come in the order the page wants them; the
 * same event may be on several rows, so nothing here assumes an event has one row.
 */
export type TimelineRowInput = {
    key: string;
    label: string;
    sublabel?: string | null;
    /** A short code in front of the sublabel, like an inventory number. */
    code?: string | null;
    /** Where the label leads; without one it is plain text. */
    href?: string | null;
    /** Rows sharing a key sit under one header, the first one seen coming first. */
    groupKey?: string;
    groupLabel?: string;
    /** A period shown behind the bars, like the dates of a production. */
    band?: DayBand | null;
    bars: TimelineBar[];
    /** At least one, so that a row with nothing on it still shows that it is free. */
    lanes: number;
};

/** A row laid out: its input with the height it takes and whether it is collapsed. */
export type TimelineRowModel = TimelineRowInput & {
    collapsed: boolean;
    height: number;
};

export type TimelineEntry =
    | {
          type: 'group';
          key: string;
          label: string;
          count: number;
          collapsed: boolean;
          height: number;
      }
    | { type: 'row'; key: string; row: TimelineRowModel; height: number };

function rowEntry(row: TimelineRowModel): TimelineEntry {
    return { type: 'row', key: row.key, row, height: row.height };
}

/** Rows under the headers of their groups, in the order the page gave them. */
export function timelineEntries(
    rows: TimelineRowModel[],
    collapsedGroups: string[],
    groupHeight: number,
): TimelineEntry[] {
    if (!rows.some((row) => row.groupKey !== undefined)) {
        return rows.map(rowEntry);
    }

    const groups = new Map<string, TimelineRowModel[]>();

    for (const row of rows) {
        const key = row.groupKey ?? '';

        groups.set(key, [...(groups.get(key) ?? []), row]);
    }

    return [...groups.entries()].flatMap(([key, grouped]): TimelineEntry[] => {
        const isCollapsed = collapsedGroups.includes(key);

        return [
            {
                type: 'group',
                key: `group:${key}`,
                label: grouped[0].groupLabel ?? key,
                count: grouped.length,
                collapsed: isCollapsed,
                height: groupHeight,
            },
            ...(isCollapsed ? [] : grouped.map(rowEntry)),
        ];
    });
}

/** The events pointed out, in time order, to walk through them; an event on several rows counts once. */
export function flaggedBars(
    entries: TimelineEntry[],
    tops: number[],
    flaggedIds?: Set<string>,
): { id: string; offset: number; top: number }[] {
    const bars = new Map<string, { id: string; offset: number; top: number }>();

    entries.forEach((entry, index) => {
        if (entry.type === 'row') {
            for (const bar of entry.row.bars) {
                const id = bar.event.id;

                if (flaggedIds?.has(id) && !bars.has(id)) {
                    bars.set(id, { id, offset: bar.offset, top: tops[index] });
                }
            }
        }
    });

    return [...bars.values()].sort(
        (first, second) => first.offset - second.offset,
    );
}

export type DayBand = { offset: number; span: number };

/** The weekends touching the days on screen; the domain starts on a Monday. */
export function weekendBands(fromDay: number, untilDay: number): DayBand[] {
    const bands: DayBand[] = [];

    for (
        let week = Math.floor((fromDay - 6) / 7);
        week * 7 + 5 <= untilDay;
        week++
    ) {
        bands.push({ offset: week * 7 + 5, span: 2 });
    }

    return bands;
}

/** The parts of the days on screen whose events have not been loaded. */
export function unloadedBands(
    domainStart: string,
    loaded: TimelineRange,
    fromDay: number,
    untilDay: number,
): DayBand[] {
    const loadedFrom = daysBetween(domainStart, loaded.from);
    const loadedUntil = daysBetween(domainStart, loaded.until) + 1;
    const bands: DayBand[] = [];

    if (fromDay < loadedFrom) {
        bands.push({
            offset: fromDay,
            span: Math.min(untilDay, loadedFrom) - fromDay,
        });
    }

    if (untilDay > loadedUntil) {
        const start = Math.max(fromDay, loadedUntil);

        bands.push({ offset: start, span: untilDay - start });
    }

    return bands;
}

export type BarGeometry = { left: number; width: number };

/** Where a bar sits in pixels: from its start to its end on the clock, at any zoom. */
export function barGeometry(
    bar: Pick<TimelineBar, 'offset' | 'span'>,
    dayWidth: number,
): BarGeometry {
    return {
        left: bar.offset * dayWidth,
        width: Math.max(MIN_BAR_WIDTH, bar.span * dayWidth),
    };
}

/**
 * Bars on as few lanes as possible. Only the ones that really overlap need several lanes, so two lanes
 * always mean two things at once; a title longer than its bar only uses the room free after it.
 */
export function layoutLanes(
    bars: Omit<TimelineBar, 'lane' | 'reserved'>[],
    labelDays: (event: TimelineEvent) => number,
): { bars: TimelineBar[]; lanes: number } {
    const lanes: TimelineBar[][] = [];

    for (const bar of [...bars].sort(
        (first, second) =>
            first.offset - second.offset || second.span - first.span,
    )) {
        let lane = lanes.findIndex((placed) => {
            const previous = placed[placed.length - 1];

            return (
                previous.offset + previous.span <=
                bar.offset + SAME_INSTANT_DAYS
            );
        });

        if (lane === -1) {
            lane = lanes.push([]) - 1;
        }

        lanes[lane].push({ ...bar, lane, reserved: bar.span });
    }

    for (const placed of lanes) {
        placed.forEach((bar, index) => {
            const room = (placed[index + 1]?.offset ?? Infinity) - bar.offset;

            bar.reserved = Math.max(
                bar.span,
                Math.min(room, bar.span + labelDays(bar.event)),
            );
        });
    }

    return { bars: lanes.flat(), lanes: Math.max(1, lanes.length) };
}

/** Days a title needs to be readable, none on the overviews. */
export function labelRoomDays(label: string, dayWidth: number): number {
    return dayWidth < MIN_LABELLED_DAY_WIDTH
        ? 0
        : Math.ceil(labelWidth(label) / dayWidth);
}

export function labelWidth(label: string): number {
    return label.length * LABEL_CHAR_WIDTH + LABEL_PADDING;
}

export type LabelPlacement = 'inside' | 'after' | 'none';

/** Whether a title goes in its bar, right after it in the room kept on the lane, or to the card. */
export function labelPlacement(
    label: string,
    barWidth: number,
    roomWidth: number,
): LabelPlacement {
    if (barWidth >= labelWidth(label)) {
        return 'inside';
    }

    const roomAfter = roomWidth - barWidth;

    if (roomAfter >= MIN_LABEL_WIDTH && roomAfter > barWidth) {
        return 'after';
    }

    return barWidth >= MIN_LABEL_WIDTH ? 'inside' : 'none';
}

export type DensityBucket = {
    offset: number;
    span: number;
    counts: Record<string, number>;
    total: number;
};

/**
 * The events of a stretch of days counted per week, by the days they touch, for the overview.
 * Counted under whatever family the event says it is in: each page has its own vocabulary.
 */
export function densityByWeek(
    events: TimelineEvent[],
    start: string,
    days: number,
): { buckets: DensityBucket[]; peak: number } {
    const weeks = Math.ceil(days / 7);
    const buckets: DensityBucket[] = Array.from(
        { length: weeks },
        (_, week) => ({ offset: week * 7, span: 7, counts: {}, total: 0 }),
    );

    for (const event of events) {
        const family = event.family;
        const first = Math.max(
            0,
            Math.floor(daysBetween(start, event.start) / 7),
        );
        const last = Math.min(
            weeks - 1,
            Math.floor(daysBetween(start, event.last) / 7),
        );

        for (let week = first; week <= last; week++) {
            buckets[week].counts[family] =
                (buckets[week].counts[family] ?? 0) + 1;
            buckets[week].total++;
        }
    }

    return {
        buckets,
        peak: buckets.reduce((peak, bucket) => Math.max(peak, bucket.total), 0),
    };
}

/**
 * The stretch the overview draws: from a few months back to most of a year ahead, in whole months,
 * reaching further to hold what is loaded or on screen.
 */
export function overviewRange(
    today: string,
    loaded: TimelineRange,
    visible: TimelineRange,
): TimelineRange {
    const from = [addDays(today, -92), loaded.from, visible.from].sort()[0];
    const until = [addDays(today, 274), loaded.until, visible.until]
        .sort()
        .at(-1) as string;

    return {
        from: firstOfMonth(from),
        until: addDays(firstOfNextMonth(until), -1),
    };
}

/** The months of a stretch of days, for the overview's scale. */
export function overviewMonths(range: TimelineRange): AxisSegment[] {
    return periods(
        range.from,
        0,
        daysBetween(range.from, range.until),
        firstOfMonth,
        firstOfNextMonth,
    )
        .filter(({ start }) => start <= range.until)
        .map(({ start, offset, span }) => ({
            key: start,
            label: start.endsWith('-01-01')
                ? start.slice(0, 4)
                : FORMATS.monthShort.format(utc(start)),
            title: FORMATS.month.format(utc(start)),
            offset,
            span,
        }));
}

/** The first and last day events reach, or null with no event. */
export function eventsExtent(events: TimelineEvent[]): TimelineRange | null {
    if (!events.length) {
        return null;
    }

    return {
        from: events.map((event) => event.start).sort()[0],
        until: events
            .map((event) => (event.openEnded ? event.start : event.last))
            .sort()
            .at(-1) as string,
    };
}

/** The zoom and first day that show a stretch of days whole, with a little air around it. */
export function fitView(
    domainStart: string,
    range: TimelineRange,
): { visibleDays: number; startDay: number } {
    const span = daysBetween(range.from, range.until) + 1;
    const margin = Math.max(1, Math.round(span * 0.04));
    const visibleDays = clampVisibleDays(span + 2 * margin);

    return {
        visibleDays,
        startDay:
            daysBetween(domainStart, range.from) + (span - visibleDays) / 2,
    };
}

/** The items of a stack of known heights crossing a scrolled viewport, with some overscan. */
export function visibleSlice(
    tops: number[],
    heights: number[],
    scrollTop: number,
    viewportHeight: number,
    overscan: number,
): { first: number; last: number } {
    const from = scrollTop - overscan;
    const until = scrollTop + viewportHeight + overscan;
    let first = 0;

    while (first < tops.length && tops[first] + heights[first] <= from) {
        first++;
    }

    let last = first;

    while (last < tops.length && tops[last] < until) {
        last++;
    }

    return { first, last };
}
