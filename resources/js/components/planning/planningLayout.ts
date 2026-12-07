import { show as reservationShow } from '@/actions/App/Http/Controllers/ReservationController';
import { addDays, daysBetween } from '@/components/timeline/timelineDates';
import { layoutLanes } from '@/components/timeline/timelineScale';
import type {
    TimelineEvent,
    TimelineFamily,
    TimelineLayout,
    TimelineRange,
    TimelineRowInput,
} from '@/components/timeline/timelineScale';
import { reservationStatusTone } from '@/lib/fullCalendarTheme';
import type { PlanningBar, PlanningRow, PlanningRowType } from './types';

/** How each kind of occupation looks on the timeline, in the order of the legend. */
export const planningFamilies: Record<string, TimelineFamily> = {
    requested: {
        label: 'Demandée',
        color: 'var(--planning-reserved)',
        look: 'tentative',
    },
    approved: { label: 'Approuvée', color: 'var(--planning-reserved)' },
    checked_out: { label: 'Sortie', color: 'var(--planning-checked-out)' },
    return_pending: {
        label: 'Retour en attente',
        color: 'var(--planning-return-pending)',
    },
    overdue: { label: 'En retard', color: 'var(--destructive)', look: 'solid' },
    maintenance: {
        label: 'Maintenance',
        color: 'var(--muted-foreground)',
        look: 'hatched',
    },
    preventive: {
        label: 'Entretien préventif',
        color: 'var(--muted-foreground)',
        look: 'hatched',
    },
};

/** The bars of the window as events of the timeline: their days are the ones of the station. */
export function planningEvents(
    bars: PlanningBar[],
    windowFrom: string,
    timezone: string,
): TimelineEvent[] {
    return bars.map((bar) => {
        const end = bar.open_ended
            ? 'retour non planifié'
            : formatInstant(bar.ends_at, timezone);
        const details = [
            {
                label: 'En retard depuis le',
                value:
                    bar.kind === 'overdue'
                        ? formatInstant(
                              bar.booked_ends_at ?? bar.ends_at,
                              timezone,
                          )
                        : null,
            },
            { label: 'Responsable', value: bar.responsible },
            {
                label: 'Production',
                value: bar.production
                    ? [bar.production.code, bar.production.name]
                          .filter(Boolean)
                          .join(' · ')
                    : null,
            },
            { label: 'Véhicule', value: bar.vehicle?.plate ?? null },
        ];

        return {
            id: bar.id,
            title: bar.title,
            start: addDays(windowFrom, Math.floor(bar.offset_start)),
            last: addDays(
                windowFrom,
                Math.max(
                    Math.floor(bar.offset_start),
                    Math.ceil(bar.offset_end) - 1,
                ),
            ),
            openEnded: bar.open_ended,
            family: bar.kind === 'overdue' ? 'overdue' : bar.status,
            when: `${formatInstant(bar.starts_at, timezone)} → ${end}`,
            details: details.filter(
                (detail): detail is { label: string; value: string } =>
                    Boolean(detail.value),
            ),
            href:
                bar.can_view_details && bar.reservation_id
                    ? reservationShow(bar.reservation_id).url
                    : undefined,
        };
    });
}

/** Every resource of the page as a row, in the order of the server, with its bars counted from the start of the domain. */
export function planningTimelineRows(
    rows: PlanningRow[],
    bars: PlanningBar[],
    events: TimelineEvent[],
    windowFrom: string,
    layout: TimelineLayout,
): TimelineRowInput[] {
    const shift = daysBetween(layout.start, windowFrom);
    const barsByRow = new Map<string, Parameters<typeof layoutLanes>[0]>();

    bars.forEach((bar, index) => {
        const placed = barsByRow.get(bar.row_id) ?? [];

        placed.push({
            event: events[index],
            offset: shift + bar.offset_start,
            span: bar.offset_end - bar.offset_start,
            startsBefore: bar.clipped_start,
            endsAfter: bar.clipped_end,
        });
        barsByRow.set(bar.row_id, placed);
    });

    return rows.map((row) => ({
        key: row.id,
        label: row.label,
        code: row.code,
        // The category is already the heading of the group.
        sublabel: row.sublabel === row.group ? null : row.sublabel,
        href: row.href,
        groupKey: row.group ?? undefined,
        groupLabel: row.group ?? undefined,
        band: row.band
            ? {
                  offset: shift + row.band.offset_start,
                  span: row.band.offset_end - row.band.offset_start,
              }
            : null,
        ...layoutLanes(barsByRow.get(row.id) ?? [], layout.labelDays),
    }));
}

/** The longest window the server sends (BuildPlanningTimeline::MAX_WINDOW_DAYS). */
export const maxWindowDays = 500;
/** Days that must be loaded on each side of the view, so that a small move shows its bars at once. */
const viewMarginDays = 14;
/** Days loaded before and after the view when some are missing, so that moving on rarely needs another request. */
const loadMarginDays = { before: 28, after: 56 };

/**
 * The window to load for the days on screen, or null when they are loaded already. It also keeps what is
 * loaded, so that going back is instant, unless that is more than the server sends.
 */
export function windowToLoad(
    loaded: TimelineRange,
    view: TimelineRange,
): { from: string; days: number } | null {
    if (
        loaded.from <= addDays(view.from, -viewMarginDays) &&
        loaded.until >= addDays(view.until, viewMarginDays)
    ) {
        return null;
    }

    const around = {
        from: addDays(view.from, -loadMarginDays.before),
        until: addDays(view.until, loadMarginDays.after),
    };
    const joined = {
        from: loaded.from < around.from ? loaded.from : around.from,
        until: loaded.until > around.until ? loaded.until : around.until,
    };
    const range =
        daysBetween(joined.from, joined.until) < maxWindowDays
            ? joined
            : around;

    return { from: range.from, days: daysBetween(range.from, range.until) + 1 };
}

/** Background, border and text classes of a bar: reservation statuses reuse the calendar colours. */
export function barTone(bar: PlanningBar): string {
    if (bar.kind === 'maintenance') {
        return 'border-dashed border-muted-foreground/45 bg-muted text-muted-foreground';
    }

    if (bar.kind === 'overdue') {
        return 'border-destructive bg-destructive text-white ring-2 ring-destructive/30';
    }

    return reservationStatusTone(bar.status);
}

/** Hatching drawn over maintenance bars (inline: the stripes follow the text colour). */
export const maintenanceHatch = {
    backgroundImage:
        'repeating-linear-gradient(135deg, color-mix(in oklab, currentColor 14%, transparent) 0 6px, transparent 6px 12px)',
};

export const statusLabels: Record<string, string> = {
    requested: 'Demandée',
    approved: 'Approuvée',
    checked_out: 'Sortie',
    return_pending: 'Retour en attente',
    maintenance: 'Maintenance',
    preventive: 'Entretien préventif',
};

/** Query key of the booking form that preselects the resource of a row. */
export const bookingQueryKey: Record<PlanningRowType, string> = {
    equipment: 'equipment',
    kit: 'kit',
    vehicle: 'vehicle',
    production: 'production',
};

/** Calendar date (`YYYY-MM-DD`) formatted without any timezone shift. */
export function formatDay(
    date: string,
    options: Intl.DateTimeFormatOptions,
): string {
    return new Intl.DateTimeFormat('fr-CH', {
        ...options,
        timeZone: 'UTC',
    }).format(new Date(`${date}T12:00:00Z`));
}

/** Instant formatted in the station timezone. */
export function formatInstant(value: string, timezone: string): string {
    return new Intl.DateTimeFormat('fr-CH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: timezone,
    }).format(new Date(value));
}
