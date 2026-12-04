import { reservationStatusTone } from '@/lib/fullCalendarTheme';
import type { PlanningBar, PlanningRowType } from './types';

/** A bar with the lane (sub-row) it is drawn on, so overlapping bars of one row never hide each other. */
export type LaidOutBar = PlanningBar & { lane: number };

/**
 * Greedy lane assignment: each bar takes the first lane whose last bar ends before it starts.
 */
export function layoutLanes(bars: PlanningBar[]): {
    bars: LaidOutBar[];
    lanes: number;
} {
    const laneEnds: number[] = [];
    const laidOut = [...bars]
        .sort(
            (first, second) =>
                first.offset_start - second.offset_start ||
                second.offset_end - first.offset_end,
        )
        .map((bar): LaidOutBar => {
            let lane = laneEnds.findIndex((end) => end <= bar.offset_start);

            if (lane === -1) {
                lane = laneEnds.length;
                laneEnds.push(bar.offset_end);
            } else {
                laneEnds[lane] = bar.offset_end;
            }

            return { ...bar, lane };
        });

    return { bars: laidOut, lanes: Math.max(1, laneEnds.length) };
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
