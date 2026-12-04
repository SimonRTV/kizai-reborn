<?php

namespace App\Http\Requests\Operations;

use App\Actions\Issues\ResolveEquipmentIssue;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Http\Requests\Operations\Concerns\HandlesWorkOrderFields;
use App\Models\EquipmentIssue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ResolveEquipmentIssueRequest extends FormRequest
{
    use HandlesWorkOrderFields;

    /**
     * Issues of another station are hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $issue = $this->route('equipment_issue');

        abort_if($issue instanceof EquipmentIssue && $issue->station_id !== $this->user()?->current_station_id, 404);

        return $issue instanceof EquipmentIssue && ($this->user()?->can('resolve', $issue) ?? false);
    }

    /**
     * A resolution puts the equipment back into service or retires it. The location is only required
     * when it is used: equipment going back into service that is not out on a reservation.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'condition' => ['required', Rule::enum(EquipmentCondition::class)],
            'lifecycle_status' => ['required', Rule::in(array_column(ResolveEquipmentIssue::OUTCOMES, 'value'))],
            'location_id' => [
                Rule::requiredIf(fn (): bool => $this->input('lifecycle_status') === EquipmentLifecycleStatus::Active->value
                    && ! $this->equipmentIsCheckedOut()),
                'nullable',
                'integer',
                Rule::exists('locations', 'id')->where('station_id', $this->user()?->current_station_id),
            ],
            'resolution_notes' => ['required', 'string', 'max:4000'],
            ...$this->workOrderRules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return $this->workOrderAttributes();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lifecycle_status.in' => 'Un incident se résout en remettant le matériel en service ou en le retirant du service.',
            'location_id.required' => 'Indiquez l’emplacement du matériel remis en service.',
        ];
    }

    /**
     * Equipment going back into service cannot keep a missing or unusable condition.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $condition = EquipmentCondition::tryFrom((string) $this->input('condition'));

                if ($this->input('lifecycle_status') === EquipmentLifecycleStatus::Active->value
                    && in_array($condition, ResolveEquipmentIssue::OUT_OF_SERVICE_CONDITIONS, true)) {
                    $validator->errors()->add('condition', 'Un matériel remis en service ne peut pas rester manquant ou inutilisable.');
                }
            },
        ];
    }

    /** @return array{condition: string, lifecycle_status: string, location_id: int|null, resolution_notes: string, vendor: string|null, cost_cents: int|null} */
    public function payload(): array
    {
        return [
            'condition' => $this->string('condition')->toString(),
            'lifecycle_status' => $this->string('lifecycle_status')->toString(),
            'location_id' => $this->filled('location_id') ? $this->integer('location_id') : null,
            'resolution_notes' => $this->string('resolution_notes')->toString(),
            'vendor' => $this->vendor(),
            'cost_cents' => $this->costCents(),
        ];
    }

    private function equipmentIsCheckedOut(): bool
    {
        $issue = $this->route('equipment_issue');

        return $issue instanceof EquipmentIssue
            && $issue->equipmentItem->custody_status === EquipmentCustodyStatus::CheckedOut;
    }
}
