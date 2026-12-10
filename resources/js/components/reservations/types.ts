import type { ReservationConflictSummary } from '@/types';

export type AvailabilityEquipment = {
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    category: string | null;
    location: string | null;
};

/**
 * A reservation that blocks a unit for the period. Without `can_view_details` (other people's reservation,
 * for a member) the title is « Réservé » and the contact of the responsible person is left out.
 */
export type BlockingReservation = Omit<ReservationConflictSummary, 'equipment'>;

/** A unit that cannot be booked for the period, with the reason shown to the user. */
export type UnavailableAvailabilityEquipment = AvailabilityEquipment & {
    reason: string;
    /** The reservations that hold the unit (empty when it is unavailable for another reason, e.g. maintenance). */
    reservations: BlockingReservation[];
};

/** Equipment of one type (same category, manufacturer and model), free units in the order they are taken. */
export type AvailabilityEquipmentGroup = {
    key: string;
    category: string | null;
    /** What the unit names have in common ("Caméra cinéma"), when they share a prefix. */
    name: string | null;
    manufacturer: string | null;
    model: string | null;
    image_url: string | null;
    available_count: number;
    items: AvailabilityEquipment[];
    /** Units of the type that are booked, out or in maintenance for the period (never selectable here). */
    unavailable_items: UnavailableAvailabilityEquipment[];
};
