<?php

namespace App\Http\Requests\Stations;

use App\Models\EquipmentCategory;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEquipmentCategoryRequest extends FormRequest
{
    /**
     * A category of another station is hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $category = $this->route('equipment_category');

        abort_unless($user instanceof User && $category instanceof EquipmentCategory && $category->station_id === $user->current_station_id, 404);

        return $user->can('update', $category);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $category = $this->route('equipment_category');

        return StoreEquipmentCategoryRequest::categoryRules($this->user(), $category instanceof EquipmentCategory ? $category : null);
    }
}
