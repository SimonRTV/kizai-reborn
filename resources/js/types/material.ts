import type { User } from './auth';
import type { Pagination } from './pagination';

/*
 * Material-management domain types shared by every feature package.
 * Field names match the Eloquent JSON (snake_case) the controllers send.
 */

export type EquipmentCondition =
    | 'good'
    | 'worn'
    | 'damaged_usable'
    | 'unusable'
    | 'missing';
export type EquipmentLifecycleStatus =
    | 'active'
    | 'maintenance'
    | 'missing'
    | 'retired';
export type EquipmentCustodyStatus =
    | 'available'
    | 'checked_out'
    | 'pending_inspection';
export type ReservationStatus =
    | 'draft'
    | 'requested'
    | 'approved'
    | 'checked_out'
    | 'return_pending'
    | 'completed'
    | 'rejected'
    | 'cancelled';
export type ReservationItemStatus =
    | 'reserved'
    | 'issued'
    | 'not_issued'
    | 'return_reported'
    | 'returned'
    | 'missing';
export type HandoffMode = 'manager' | 'self_service';
export type StationPermission = 'can_auto_approve' | 'can_self_service';
export type LocationType =
    | 'storage'
    | 'studio'
    | 'vehicle'
    | 'offsite'
    | 'other';
export type EquipmentIssueType =
    | 'damage'
    | 'missing'
    | 'maintenance'
    | 'preventive';
export type EquipmentIssueStatus = 'open' | 'resolved';
export type ConditionReportPhase =
    | 'checkout'
    | 'return_reported'
    | 'return_accepted';
export type InventoryAuditStatus = 'in_progress' | 'completed' | 'cancelled';
export type ProductionStatus =
    | 'planned'
    | 'confirmed'
    | 'wrapped'
    | 'cancelled';
export type InventoryAuditResult =
    | 'pending'
    | 'present'
    | 'moved'
    | 'missing'
    | 'unknown';
export type LedgerEventType =
    | 'equipment.created'
    | 'equipment.updated'
    | 'equipment.retired'
    | 'equipment.returned_to_service'
    | 'kit.created'
    | 'kit.updated'
    | 'kit.membership_changed'
    | 'vehicle.created'
    | 'vehicle.updated'
    | 'reservation.created'
    | 'reservation.updated'
    | 'reservation.extended'
    | 'reservation.approved'
    | 'reservation.rejected'
    | 'reservation.cancelled'
    | 'reservation.conflict_overridden'
    | 'reservation.preparation_updated'
    | 'equipment.checked_out'
    | 'equipment.return_reported'
    | 'equipment.return_accepted'
    | 'issue.opened'
    | 'issue.resolved'
    | 'issue.updated'
    | 'inventory_audit.started'
    | 'inventory_audit.scan_recorded'
    | 'inventory_audit.completed'
    | 'inventory_audit.cancelled'
    | 'ledger.correction';

export type NamedOption = { id: number; name: string };

export type UserReference = Pick<User, 'id' | 'name'>;

export type UserContact = Pick<User, 'id' | 'name' | 'email'>;

/* Catalog */

export type EquipmentCategory = {
    id: number;
    name: string;
    color: string | null;
    is_active: boolean;
};

export type Location = {
    id: number;
    name: string;
    type: LocationType;
    address: string | null;
    notes: string | null;
    is_active: boolean;
};

export type LocationOption = NamedOption;

export type EquipmentItem = {
    id: string;
    asset_tag: string;
    name: string;
    manufacturer: string | null;
    model: string | null;
    serial_number: string | null;
    acquired_on: string | null;
    purchase_price_cents?: number | null;
    replacement_value_cents?: number | null;
    warranty_until?: string | null;
    supplier?: string | null;
    invoice_reference?: string | null;
    description: string | null;
    image_url: string | null;
    thumbnail_url: string | null;
    condition: EquipmentCondition;
    lifecycle_status: EquipmentLifecycleStatus;
    custody_status: EquipmentCustodyStatus;
    equipment_category_id: number | null;
    current_location_id: number | null;
    retired_at?: string | null;
    /** Rented from outside for a production, due back to the rental company on `rental_due_back_on`. */
    is_external_rental?: boolean;
    rental_due_back_on?: string | null;
    category?: NamedOption | null;
    current_location?: NamedOption | null;
    kits?: Kit[];
    issues?: EquipmentIssue[];
    reservation_items?: ReservationItem[];
    vehicle?: VehicleReference | null;
    maintenance_plans?: MaintenancePlan[];
};

export type EquipmentItemReference = Pick<
    EquipmentItem,
    'id' | 'asset_tag' | 'name'
>;

/**
 * A fitted item a van leaves without (`VehicleLoadoutAvailability`): only safe details, never the issue itself.
 */
export type LeftOutFittedItem = {
    equipment_item_id: string;
    asset_tag: string;
    name: string;
    reason: 'maintenance' | 'missing' | 'retired' | 'pending_inspection';
    /** « en maintenance », « manquant », « hors service », « en attente d’inspection » */
    reason_label: string;
    /** `YYYY-MM-DD` */
    expected_back_on: string | null;
    vehicle_plate: string | null;
};

export type Kit = {
    id: string;
    asset_tag: string;
    name: string;
    description: string | null;
    image_url: string | null;
    thumbnail_url: string | null;
    home_location_id: number | null;
    is_indivisible?: boolean;
    archived_at?: string | null;
    home_location?: NamedOption | null;
    equipment_items: EquipmentItem[];
    vehicle?: VehicleReference | null;
    /** Set on a van's loadout: the fitted items it would leave without now (they do not keep it at the depot). */
    left_out_fitted_items?: LeftOutFittedItem[];
};

export type KitSummary = Pick<
    Kit,
    'id' | 'asset_tag' | 'name' | 'image_url' | 'thumbnail_url'
>;

/* Condition reports (evidence photos are media-library records) */

export type ConditionReportPhoto = {
    id: string;
    name: string;
    mime_type: string;
};

/** Shape produced by `App\Actions\ConditionReports\SerializeConditionReports`. */
export type ConditionReportSummary = {
    id: number;
    phase: ConditionReportPhase;
    phase_label: string;
    condition: EquipmentCondition;
    disposition: string | null;
    notes: string | null;
    odometer_km?: number | null;
    reported_at: string;
    actor: UserReference | null;
    location: NamedOption | null;
    reservation_item_id: number | null;
    equipment_item_id: string;
    photos: ConditionReportPhoto[];
};

/* Reservations */

export type CheckoutSource = {
    type: 'equipment' | 'kit';
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    thumbnail_url: string | null;
    item_count: number;
};

export type CheckoutItem = {
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    thumbnail_url: string | null;
    condition: EquipmentCondition;
    lifecycle_status: string;
    custody_status: string;
    category: { id: number; name: string } | null;
    current_location: { id: number; name: string } | null;
    source_kit: { id: string; asset_tag: string; name: string } | null;
    available: boolean;
    unavailable_reason: string | null;
    /** A van's fitted item that stays at the depot: the van leaves without it. */
    left_out: boolean;
};

export type CheckoutCart = {
    station_id: number;
    sources: CheckoutSource[];
    items: CheckoutItem[];
    item_ids: string[];
    available_item_ids: string[];
    available_count: number;
    fingerprint: string;
};

export type ReservationItem = {
    id: number;
    status: ReservationItemStatus;
    equipment_item_id: string;
    source_kit_id: string | null;
    source_kit_name: string | null;
    equipment_item: EquipmentItem;
    /** Why a released line was not handed over (set when the status is `not_issued`). */
    not_issued_reason?: string | null;
    /** Set on the reservation page for a van's fitted line that stays at the depot when the van leaves now. */
    left_behind_reason?: string | null;
    /** Short reason of `left_behind_reason`: « en maintenance (retour prévu le 12.12.2026) ». */
    left_behind_label?: string | null;
    prepared_at?: string | null;
    prepared_by?: UserReference | null;
    /** `is_indivisible` is sent on the reservation page: such a kit is handed over whole. */
    source_kit?: (KitSummary & Pick<Kit, 'is_indivisible'>) | null;
    reservation?: Pick<
        Reservation,
        'id' | 'title' | 'starts_at' | 'ends_at' | 'status'
    >;
};

export type Reservation = {
    id: string;
    title: string;
    purpose: string;
    destination: string;
    handoff_mode: HandoffMode;
    status: ReservationStatus;
    starts_at: string;
    ends_at: string;
    requested_by_id: number | null;
    responsible_user_id: number | null;
    production_id?: string | null;
    vehicle_id?: string | null;
    production?: ProductionReference | null;
    vehicle?: VehicleReference | null;
    responsible_user?: UserContact;
    requested_by?: UserContact | null;
    approved_by?: UserReference | null;
    items: ReservationItem[];
    condition_reports?: ConditionReportSummary[];
    conflict_override_reason?: string | null;
    rejection_reason?: string | null;
    cancellation_reason?: string | null;
    approval_conflicts?: ReservationConflictSummary[];
    /** What the van(s) of the reservation leave (or left) without (reservation page). */
    left_out_fitted_items?: LeftOutFittedItem[];
    /** Fitted items left out of the booking that could travel again: saving or approving the reservation books them. */
    fitted_items_available_again?: Pick<
        LeftOutFittedItem,
        'equipment_item_id' | 'asset_tag' | 'name' | 'vehicle_plate'
    >[];
    potential_conflicts?: ReservationConflictSummary[];
    /** False for other people's reservations in a member's read-only station calendar (title « Réservé »). */
    can_view_details?: boolean;
};

/** Reservation as sent to `reservations/Show.vue` and its custody panels. */
export type ReservationDetail = Reservation & {
    responsible_user: UserContact;
    requested_by: UserContact | null;
    approved_by: UserReference | null;
    condition_reports: ConditionReportSummary[];
    potential_conflicts: ReservationConflictSummary[];
};

export type ReservationConflictSummary = Pick<
    Reservation,
    'id' | 'title' | 'status' | 'starts_at' | 'ends_at'
> & {
    responsible_user: {
        id: number | null;
        name: string;
        email: string | null;
    };
    can_view_details: boolean;
    equipment: EquipmentItemReference[];
};

export type ReservationConflictPair = {
    key: string;
    reservation: Omit<ReservationConflictSummary, 'equipment'>;
    conflicting_reservation: Omit<ReservationConflictSummary, 'equipment'>;
    equipment: EquipmentItemReference[];
};

export type EquipmentBooking = Pick<
    Reservation,
    'id' | 'title' | 'status' | 'starts_at' | 'ends_at'
> & {
    item_status: ReservationItemStatus;
    can_view_details: boolean;
    responsible_user: UserContact | null;
};

/* Issues */

export type EquipmentIssue = {
    id: number;
    type: EquipmentIssueType;
    status: EquipmentIssueStatus;
    description: string;
    resolution_notes: string | null;
    opened_at: string;
    resolved_at: string | null;
    scheduled_for?: string | null;
    expected_back_on?: string | null;
    vendor?: string | null;
    cost_cents?: number | null;
    maintenance_plan_id?: number | null;
    equipment_item?: EquipmentItem;
    reservation?: Pick<Reservation, 'id' | 'title'> | null;
    condition_report?: ConditionReportSummary | null;
    opened_by?: UserReference | null;
    maintenance_plan?: Pick<MaintenancePlan, 'id' | 'name'> | null;
    /** Members responsible for the repair or its follow-up. */
    assignees?: UserReference[];
    /** A lost item retired from the inventory was replaced, by this item when it was named. */
    is_replaced?: boolean;
    replacement_equipment_item?: Pick<
        EquipmentItem,
        'id' | 'asset_tag' | 'name'
    > | null;
};

/* Maintenance plans (preventive) */

export type MaintenancePlan = {
    id: number;
    name: string;
    equipment_item_id: string | null;
    equipment_category_id: number | null;
    interval_months: number | null;
    interval_km: number | null;
    lead_days: number;
    next_due_on: string | null;
    next_due_km: number | null;
    last_done_on: string | null;
    is_active: boolean;
    notes: string | null;
    equipment_item?: EquipmentItemReference | null;
    category?: NamedOption | null;
    issues?: EquipmentIssue[];
};

/* Productions */

export type ProductionCrewMember = UserContact & {
    role_label: string | null;
};

export type Production = {
    id: string;
    code: string | null;
    name: string;
    client: string | null;
    status: ProductionStatus;
    starts_on: string;
    ends_on: string;
    location_name: string | null;
    location_address: string | null;
    notes: string | null;
    created_by_id: number | null;
    lead_user_id: number | null;
    archived_at?: string | null;
    created_by?: UserReference | null;
    lead_user?: UserContact | null;
    crew?: ProductionCrewMember[];
    reservations?: Reservation[];
    reservations_count?: number;
};

export type ProductionReference = Pick<
    Production,
    'id' | 'code' | 'name' | 'status'
>;

/** Production offered in the reservation and QR checkout selects (`SelectableProductions::options`). */
export type ProductionOption = Pick<
    Production,
    | 'id'
    | 'code'
    | 'name'
    | 'status'
    | 'starts_on'
    | 'ends_on'
    | 'location_name'
    | 'location_address'
>;

/** Where a production stands today (computed by the server in the station timezone). */
export type ProductionPhase = 'upcoming' | 'current' | 'finished' | 'archived';

/** One equipment item of a production manifest (`ProductionManifest::rows`); the value is only sent to managers. */
export type ProductionManifestRow = {
    id: string;
    asset_tag: string;
    name: string;
    manufacturer: string | null;
    model: string | null;
    serial_number: string | null;
    category: string | null;
    kits: string[];
    condition: EquipmentCondition;
    lifecycle_status: EquipmentLifecycleStatus;
    custody_status: EquipmentCustodyStatus;
    line_status: ReservationItemStatus;
    reservation_ids: string[];
    replacement_value_cents?: number | null;
};

/* Vehicles (production vans) */

export type Vehicle = {
    id: string;
    /** The chassis: the van itself as a bookable equipment item. */
    equipment_item_id: string;
    /** The permanent fitted loadout: an indivisible kit holding the chassis and every fitted item. */
    kit_id: string | null;
    /** The location of type `vehicle` that stands for the cargo space. */
    location_id: number | null;
    plate: string;
    vin: string | null;
    seats: number | null;
    payload_kg: number | null;
    license_category: string | null;
    fuel_type: string | null;
    odometer_km: number;
    notes: string | null;
    archived_at?: string | null;
    equipment_item?: EquipmentItem;
    kit?: Kit | null;
    location?: NamedOption | null;
    reservations?: Reservation[];
};

export type VehicleReference = Pick<Vehicle, 'id' | 'plate'> & {
    equipment_item?: EquipmentItemReference;
    /** Sent with the chassis of a reservation line, for the optional odometer readings. */
    odometer_km?: number;
};

/** A reservation as shown on a van card or planning (`VehicleBoard::summary`); masked for unrelated members. */
export type VehicleReservationSummary = {
    id: string;
    title: string;
    status: ReservationStatus;
    starts_at: string;
    ends_at: string;
    can_view_details: boolean;
    responsible_user: UserReference | null;
    production: { id: string; name: string } | null;
};

/** A van as offered by the reservation availability endpoint for a period. */
export type VehicleAvailability = {
    id: string;
    plate: string;
    name: string;
    asset_tag: string;
    image_url: string | null;
    seats: number | null;
    kit_id: string;
    kit_asset_tag: string;
    equipment_count: number;
    available: boolean;
    reason: string | null;
    /** « Dotation incomplète : … — le véhicule partira sans. » when an available van leaves fitted items behind. */
    warning: string | null;
    left_out_fitted_items: LeftOutFittedItem[];
    /** Another reservation of the chosen production already holds the van for an overlapping period. */
    booked_by_production: boolean;
};

/** A van the equipment of a reservation can travel in (reservation form option). */
export type VehicleOption = {
    id: string;
    plate: string;
    name: string;
    asset_tag: string;
    kit_id: string | null;
    archived: boolean;
};

/* Ledger */

export type LedgerState = Record<string, unknown>;

export type LedgerEntryItem = {
    id: number;
    equipment_item_id?: string | null;
    before_state: LedgerState | null;
    after_state: LedgerState | null;
    equipment_item?: EquipmentItemReference | null;
};

export type LedgerEntry = {
    id: number;
    sequence: number;
    event_type: LedgerEventType;
    actor_name: string;
    actor_email: string | null;
    summary: string;
    payload: Record<string, unknown>;
    occurred_at: string;
    corrects_entry_id: number | null;
    items: LedgerEntryItem[];
    reservation?: Pick<Reservation, 'id' | 'title'> | null;
    kit?: Pick<Kit, 'id' | 'name'> | null;
};

/** Ledger entry as listed in an equipment item's ledger tab. */
export type LedgerEntrySummary = Pick<
    LedgerEntry,
    | 'id'
    | 'sequence'
    | 'event_type'
    | 'actor_name'
    | 'actor_email'
    | 'summary'
    | 'payload'
    | 'occurred_at'
    | 'corrects_entry_id'
    | 'items'
    | 'reservation'
>;

/** Paginated ledger tab of an equipment item (`ledger_page` query parameter). */
export type LedgerEntrySummaryPage = Pagination<LedgerEntrySummary> & {
    prev_page_url: string | null;
    next_page_url: string | null;
};

/* Inventory audits */

export type InventoryAuditItem = {
    id: number;
    equipment_item_id: string | null;
    expected_location_id: number | null;
    observed_location_id: number | null;
    expected: boolean;
    result: InventoryAuditResult;
    raw_code: string | null;
    scanned_at: string | null;
    scanned_by?: UserReference | null;
    equipment_item?: EquipmentItem | null;
};

export type InventoryAudit = {
    id: string;
    name: string;
    status: InventoryAuditStatus;
    started_at: string;
    completed_at: string | null;
    location: NamedOption;
    created_by?: UserReference | null;
    completed_by?: UserReference | null;
    items: InventoryAuditItem[];
    expected_count?: number;
    scanned_count?: number;
    discrepancy_count?: number;
};
