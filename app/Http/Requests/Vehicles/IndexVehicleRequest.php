<?php

namespace App\Http\Requests\Vehicles;

use App\Models\Vehicle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Vehicle list filters: the archived vans instead of the fleet in service.
 */
class IndexVehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Vehicle::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'archived' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['archived' => 'filtre des véhicules archivés'];
    }

    /**
     * @return array{archived: bool}
     */
    public function filters(): array
    {
        return ['archived' => $this->boolean('archived')];
    }
}
