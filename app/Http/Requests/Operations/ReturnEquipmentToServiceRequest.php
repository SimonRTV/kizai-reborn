<?php

namespace App\Http\Requests\Operations;

use App\Actions\Issues\ResolveEquipmentIssue;
use App\Enums\EquipmentCondition;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReturnEquipmentToServiceRequest extends FormRequest
{
    /**
     * Equipment of another station is hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $equipmentItem = $this->route('equipment_item');

        abort_if(
            $equipmentItem instanceof EquipmentItem
            && $equipmentItem->station_id !== $this->user()?->current_station_id,
            404,
        );

        return $equipmentItem instanceof EquipmentItem
            && ($this->user()?->can('returnToService', [EquipmentIssue::class, $equipmentItem]) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'condition' => ['required', Rule::enum(EquipmentCondition::class)->except(ResolveEquipmentIssue::OUT_OF_SERVICE_CONDITIONS)],
            'location_id' => [
                'required',
                'integer',
                Rule::exists('locations', 'id')->where('station_id', $this->user()?->current_station_id),
            ],
            'notes' => ['required', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'location_id.required' => 'Indiquez l’emplacement du matériel remis en service.',
            'notes.required' => 'Décrivez ce qui a été fait avant la remise en service.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'condition' => 'état',
            'location_id' => 'emplacement',
            'notes' => 'note',
        ];
    }

    /** @return array{condition: string, location_id: int, notes: string} */
    public function payload(): array
    {
        return [
            'condition' => $this->string('condition')->toString(),
            'location_id' => $this->integer('location_id'),
            'notes' => $this->string('notes')->toString(),
        ];
    }
}
