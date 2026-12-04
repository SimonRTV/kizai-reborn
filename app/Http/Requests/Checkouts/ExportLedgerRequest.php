<?php

namespace App\Http\Requests\Checkouts;

use App\Models\EquipmentItem;
use App\Models\LedgerEntry;
use App\Models\User;

class ExportLedgerRequest extends IndexLedgerRequest
{
    /**
     * Equipment of another station is hidden (404) before the export permission (403).
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $equipmentItem = $this->route('equipment_item');

        abort_if(
            $equipmentItem instanceof EquipmentItem && $equipmentItem->station_id !== $user?->current_station_id,
            404,
        );

        return $user instanceof User && $user->can('export', LedgerEntry::class);
    }
}
