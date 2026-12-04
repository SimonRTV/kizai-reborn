<?php

namespace App\Http\Requests\Operations;

use App\Enums\EquipmentIssueStatus;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEquipmentMaintenanceRequest extends FormRequest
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
            && ($this->user()?->can('startMaintenance', [EquipmentIssue::class, $equipmentItem]) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $equipmentItem = $this->route('equipment_item');
        $equipmentItem = $equipmentItem instanceof EquipmentItem ? $equipmentItem : null;

        return [
            'description' => ['required', 'string', 'max:4000'],
            'expected_back_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$this->today()],
            'vendor' => ['nullable', 'string', 'max:160'],
            'issue_id' => [
                'nullable',
                'integer',
                Rule::exists('equipment_issues', 'id')
                    ->where('equipment_item_id', $equipmentItem?->id)
                    ->where('station_id', $this->user()?->current_station_id)
                    ->where('status', EquipmentIssueStatus::Open->value),
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'description.required' => 'Décrivez la maintenance à effectuer.',
            'expected_back_on.after_or_equal' => 'Le retour prévu ne peut pas être dans le passé.',
            'issue_id.exists' => 'Cet ordre de travail n’est plus ouvert pour ce matériel.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'expected_back_on' => 'retour prévu',
            'vendor' => 'prestataire',
        ];
    }

    public function description(): string
    {
        return $this->string('description')->toString();
    }

    /**
     * The expected return date (Y-m-d, station-local), when known.
     */
    public function expectedBackOn(): ?string
    {
        return $this->filled('expected_back_on') ? $this->string('expected_back_on')->toString() : null;
    }

    /**
     * The repairer or workshop the equipment is sent to, when known.
     */
    public function vendor(): ?string
    {
        return $this->filled('vendor') ? $this->string('vendor')->trim()->toString() : null;
    }

    /**
     * The open issue of the item the maintenance is attached to, when the caller names one.
     */
    public function issueId(): ?int
    {
        return $this->filled('issue_id') ? $this->integer('issue_id') : null;
    }

    /**
     * Today's date in the timezone of the active station.
     */
    private function today(): string
    {
        return now($this->user()?->currentStation?->timezone)->toDateString();
    }
}
