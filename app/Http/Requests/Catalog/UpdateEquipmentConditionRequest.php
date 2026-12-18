<?php

namespace App\Http\Requests\Catalog;

use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Condition and catalog photo of an item, the only catalogue details technicians keep up to date.
 */
class UpdateEquipmentConditionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $equipmentItem = $this->route('equipment_item');

        abort_if($equipmentItem instanceof EquipmentItem && $equipmentItem->station_id !== $this->user()?->current_station_id, 404);

        return $equipmentItem instanceof EquipmentItem && ($this->user()?->can('updateCondition', $equipmentItem) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $equipmentItem = $this->route('equipment_item');

        return [
            'condition' => ['required', Rule::in(StoreEquipmentItemRequest::allowedConditions($equipmentItem instanceof EquipmentItem ? $equipmentItem : null))],
            'image' => StoreEquipmentItemRequest::imageRules(),
            'remove_image' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['condition' => 'état', 'image' => 'image'];
    }

    /**
     * @return array{condition: mixed, image?: mixed, remove_image?: mixed}
     */
    public function payload(): array
    {
        /** @var array{condition: mixed, image?: mixed, remove_image?: mixed} $validated */
        $validated = $this->validated();

        return $validated;
    }
}
