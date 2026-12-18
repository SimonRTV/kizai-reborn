import type { ReservationStatus } from '@/types';

export type PlanningGroup = 'category' | 'kit' | 'vehicle' | 'production';

export type PlanningRowType = 'equipment' | 'kit' | 'vehicle' | 'production';

/** One resource of the station planning (BuildPlanningTimeline). */
export type PlanningRow = {
    id: string;
    type: PlanningRowType;
    label: string;
    code: string | null;
    sublabel: string | null;
    /** Category heading of equipment rows (rows arrive sorted by it). */
    group: string | null;
    /** Resource page, when the viewer may open it. */
    href: string | null;
    /** Period of a production, in day offsets from the start of the window. */
    band: { offset_start: number; offset_end: number } | null;
};

export type PlanningBarKind = 'reservation' | 'maintenance' | 'overdue';

/** What occupies a row, positioned in day offsets from the start of the window (station wall clock). */
export type PlanningBar = {
    id: string;
    row_id: string;
    reservation_id: string | null;
    /** « Réservé » for other people's reservations when the viewer does not manage the station. */
    title: string;
    status: ReservationStatus | 'maintenance' | 'preventive';
    starts_at: string;
    ends_at: string;
    /** Booked end of a reservation (an overdue bar runs until now). */
    booked_ends_at: string | null;
    kind: PlanningBarKind;
    can_view_details: boolean;
    responsible: string | null;
    production: { id: string; code: string | null; name: string } | null;
    vehicle: { id: string; plate: string } | null;
    items_count: number;
    /** Maintenance without an expected return date. */
    open_ended: boolean;
    offset_start: number;
    offset_end: number;
    clipped_start: boolean;
    clipped_end: boolean;
};

export type PlanningColumn = {
    date: string;
    is_today: boolean;
    is_weekend: boolean;
};

export type PlanningWindow = {
    from: string;
    to: string;
    days: number;
    starts_at: string;
    ends_at: string;
    /** Monday of the current week. */
    current_from: string;
    today: string;
};

export type PlanningRowPage = {
    data: PlanningRow[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type PlanningFilters = {
    from: string;
    days: number;
    group: PlanningGroup;
    category: number | null;
    location: number | null;
    search: string | null;
    page: number;
    /** Only maintenance: no reservation bars, and only the resources concerned by maintenance. */
    maintenance: boolean;
};
