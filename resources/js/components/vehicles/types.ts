import type { LeftOutFittedItem, VehicleReservationSummary } from '@/types';
import type { VehicleStatus } from './vehicleLabels';

/** The fields every van card and page shows (`VehicleController::profile`). */
export type VehicleProfile = {
    id: string;
    plate: string;
    seats: number | null;
    odometer_km: number;
    license_category: string | null;
    archived_at: string | null;
    kit_id: string | null;
    location_id: number | null;
    equipment_item: {
        id: string;
        asset_tag: string;
        name: string;
        manufacturer: string | null;
        model: string | null;
        image_url: string | null;
        thumbnail_url: string | null;
    };
};

/** Where the van stands now and what comes next (`VehicleBoard::handle`). */
export type VehicleBoardEntry = {
    status: VehicleStatus;
    /** Fitted items the van would leave without now; they do not change its status. */
    left_out_fitted_items: LeftOutFittedItem[];
    current_reservation: VehicleReservationSummary | null;
    next_reservation: VehicleReservationSummary | null;
    next_maintenance: {
        id: number;
        name: string;
        next_due_on: string | null;
        next_due_km: number | null;
    } | null;
};

/** An equipment row of the loadout or of the current load (`VehicleController::equipmentRow`). */
export type VehicleEquipmentRow = {
    id: string;
    asset_tag: string;
    name: string;
    thumbnail_url: string | null;
    category: string | null;
    condition: string;
    lifecycle_status: string;
    custody_status: string;
    current_location: { id: number; name: string } | null;
};
