<?php

namespace App\Http\Requests\Productions;

use App\Enums\ProductionStatus;
use App\Models\Production;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Production::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $stationId = $this->user()?->current_station_id;
        $production = $this->route('production');
        $isStationMember = Rule::exists('station_user', 'user_id')->where('station_id', $stationId);

        return [
            'code' => [
                'nullable', 'string', 'max:40',
                Rule::unique('productions', 'code')
                    ->where('station_id', $stationId)
                    ->ignore($production instanceof Production ? $production->id : null),
            ],
            'name' => ['required', 'string', 'max:160'],
            'client' => ['nullable', 'string', 'max:160'],
            'status' => ['required', Rule::enum(ProductionStatus::class)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'location_name' => ['nullable', 'string', 'max:160'],
            'location_address' => ['nullable', 'string', 'max:255'],
            'lead_user_id' => ['nullable', 'integer', $isStationMember],
            'notes' => ['nullable', 'string', 'max:4000'],
            'crew' => ['sometimes', 'array', 'max:100'],
            'crew.*.user_id' => ['required', 'integer', 'distinct', $isStationMember],
            'crew.*.role_label' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'code' => 'code',
            'name' => 'nom',
            'client' => 'client / programme',
            'status' => 'statut',
            'starts_on' => 'début',
            'ends_on' => 'fin',
            'location_name' => 'lieu',
            'location_address' => 'adresse',
            'lead_user_id' => 'chef de production',
            'notes' => 'notes',
            'crew' => 'équipe',
            'crew.*.user_id' => 'membre de l’équipe',
            'crew.*.role_label' => 'rôle',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.unique' => 'Ce code est déjà utilisé par une autre production de la station.',
            'ends_on.after_or_equal' => 'La production ne peut pas se terminer avant son début.',
            'lead_user_id.exists' => 'La personne responsable de la production doit être membre de la station.',
            'crew.*.user_id.exists' => 'Chaque membre de l’équipe doit être membre de la station.',
            'crew.*.user_id.distinct' => 'Une même personne ne peut figurer qu’une fois dans l’équipe.',
        ];
    }

    /**
     * The validated production data for SaveProduction.
     *
     * @return array{code: string|null, name: string, client: string|null, status: string, starts_on: string, ends_on: string, location_name: string|null, location_address: string|null, lead_user_id: int|null, notes: string|null, crew: list<array{user_id: int, role_label: string|null}>}
     */
    public function payload(): array
    {
        $crew = [];

        foreach ($this->array('crew') as $member) {
            if (! is_array($member)) {
                continue;
            }

            $crew[] = [
                'user_id' => (int) ($member['user_id'] ?? 0),
                'role_label' => filled($member['role_label'] ?? null) ? trim((string) $member['role_label']) : null,
            ];
        }

        return [
            'code' => $this->optionalString('code'),
            'name' => $this->string('name')->trim()->toString(),
            'client' => $this->optionalString('client'),
            'status' => $this->string('status')->toString(),
            'starts_on' => $this->string('starts_on')->toString(),
            'ends_on' => $this->string('ends_on')->toString(),
            'location_name' => $this->optionalString('location_name'),
            'location_address' => $this->optionalString('location_address'),
            'lead_user_id' => $this->filled('lead_user_id') ? $this->integer('lead_user_id') : null,
            'notes' => $this->optionalString('notes'),
            'crew' => $crew,
        ];
    }

    private function optionalString(string $key): ?string
    {
        $value = $this->string($key)->trim()->toString();

        return $value !== '' ? $value : null;
    }
}
