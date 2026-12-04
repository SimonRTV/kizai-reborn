<?php

namespace App\Http\Requests\Catalog;

use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateEquipmentItemRequest extends StoreEquipmentItemRequest
{
    public function authorize(): bool
    {
        $equipmentItem = $this->route('equipment_item');

        abort_if($equipmentItem instanceof EquipmentItem && $equipmentItem->station_id !== $this->user()?->current_station_id, 404);

        return $equipmentItem instanceof EquipmentItem && ($this->user()?->can('update', $equipmentItem) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $equipmentItem = $this->route('equipment_item');

        return $this->equipmentRules($equipmentItem instanceof EquipmentItem ? $equipmentItem : null);
    }
}
