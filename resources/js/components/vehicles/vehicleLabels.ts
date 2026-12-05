/**
 * Where a van stands now (`VehicleBoard` status): the chassis lifecycle, its custody, a running booking, or free.
 */
export type VehicleStatus =
    | 'available'
    | 'reserved'
    | 'checked_out'
    | 'pending_inspection'
    | 'maintenance'
    | 'missing'
    | 'retired';

export const vehicleStatusLabels: Record<VehicleStatus, string> = {
    available: 'Disponible',
    reserved: 'Réservé',
    checked_out: 'Sorti',
    pending_inspection: 'Retour à inspecter',
    maintenance: 'En maintenance',
    missing: 'Manquant',
    retired: 'Retiré du service',
};

const kilometres = new Intl.NumberFormat('fr-CH', { maximumFractionDigits: 0 });

/** « 84 200 km » */
export function formatKilometres(value: number): string {
    return `${kilometres.format(value)} km`;
}

/** « Car régie 1 · VD 123 456 » */
export function vehicleLabel(vehicle: {
    plate: string;
    name?: string | null;
}): string {
    return vehicle.name ? `${vehicle.name} · ${vehicle.plate}` : vehicle.plate;
}

/** Reservation period in the station timezone: « 12 déc., 08:00 – 12 déc., 18:00 ». */
export function formatVehiclePeriod(
    startsAt: string,
    endsAt: string,
    timezone: string,
): string {
    const formatter = new Intl.DateTimeFormat('fr-CH', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone,
    });

    return `${formatter.format(new Date(startsAt))} – ${formatter.format(new Date(endsAt))}`;
}

const calendarDate = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

/** A calendar date (`YYYY-MM-DD`), shown as is whatever the browser timezone. */
export function formatCalendarDate(value: string): string {
    return calendarDate.format(new Date(`${value}T00:00:00Z`));
}

/** « Révision · 12 mars 2027 ou 90 000 km » */
export function maintenanceDueLabel(plan: {
    next_due_on: string | null;
    next_due_km: number | null;
}): string {
    return (
        [
            plan.next_due_on ? formatCalendarDate(plan.next_due_on) : null,
            plan.next_due_km !== null
                ? formatKilometres(plan.next_due_km)
                : null,
        ]
            .filter(Boolean)
            .join(' ou ') || 'Échéance non planifiée'
    );
}

/** « Disponible · dotation incomplète » when an available van would leave fitted items behind. */
export function vehicleStatusLabel(
    status: VehicleStatus,
    leftOutCount: number,
): string {
    return status === 'available' && leftOutCount > 0
        ? 'Disponible · dotation incomplète'
        : vehicleStatusLabels[status];
}

/** « en maintenance (retour prévu le 12.12.2026) », dated like the server's warnings and notifications. */
export function leftOutReasonLabel(item: {
    reason_label: string;
    expected_back_on: string | null;
}): string {
    if (!item.expected_back_on) {
        return item.reason_label;
    }

    const [year, month, day] = item.expected_back_on.split('-');

    return `${item.reason_label} (retour prévu le ${day}.${month}.${year})`;
}

/** « CR1-004 Caméra HDC-3500 en maintenance (retour prévu le 12.12.2026) » */
export function leftOutFittedItemLabel(item: {
    asset_tag: string;
    name: string;
    reason_label: string;
    expected_back_on: string | null;
}): string {
    return `${item.asset_tag} ${item.name} ${leftOutReasonLabel(item)}`;
}
