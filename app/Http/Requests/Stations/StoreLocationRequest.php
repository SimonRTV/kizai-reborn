<?php

namespace App\Http\Requests\Stations;

use App\Enums\LocationType;
use App\Models\Location;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Location::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::locationRules($this->user(), null);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function locationRules(mixed $user, ?Location $location): array
    {
        $stationId = $user instanceof User ? $user->current_station_id : null;

        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('locations', 'name')->where('station_id', $stationId)->ignore($location?->id)],
            'type' => ['required', Rule::enum(LocationType::class)],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
