<?php

namespace App\Http\Requests\Stations;

use App\Models\EquipmentCategory;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEquipmentCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', EquipmentCategory::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::categoryRules($this->user(), null);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function categoryRules(mixed $user, ?EquipmentCategory $category): array
    {
        $stationId = $user instanceof User ? $user->current_station_id : null;

        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('equipment_categories', 'name')->where('station_id', $stationId)->ignore($category?->id)],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
