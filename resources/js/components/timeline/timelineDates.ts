/*
 * Counting in `Y-m-d` days, without going through the local time zone.
 */

/** Adds days to an ISO `Y-m-d` date without going through the local time zone. */
export function addDays(date: string, days: number): string {
    const [year, month, day] = date.split('-').map(Number);
    const shifted = new Date(Date.UTC(year, month - 1, day + days));

    return shifted.toISOString().slice(0, 10);
}

function utcDate(date: string): Date {
    const [year, month, day] = date.slice(0, 10).split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, day));
}

/** Whole days from one `Y-m-d` date to another. */
export function daysBetween(from: string, to: string): number {
    return Math.round(
        (utcDate(to).getTime() - utcDate(from).getTime()) / 86_400_000,
    );
}

/** The Monday of the week holding the given day. */
export function startOfWeek(date: string): string {
    return addDays(date.slice(0, 10), -((utcDate(date).getUTCDay() + 6) % 7));
}
