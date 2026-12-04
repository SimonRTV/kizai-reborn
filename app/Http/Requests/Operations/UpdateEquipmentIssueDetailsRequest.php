<?php

namespace App\Http\Requests\Operations;

use App\Http\Requests\Operations\Concerns\HandlesWorkOrderFields;
use App\Models\EquipmentIssue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEquipmentIssueDetailsRequest extends FormRequest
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

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->workOrderRules(),
            'expected_back_on' => ['nullable', 'date_format:Y-m-d'],
            'scheduled_for' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...$this->workOrderAttributes(), 'note' => 'note'];
    }

    /** @return array{expected_back_on: string|null, scheduled_for: string|null, vendor: string|null, cost_cents: int|null, note: string|null} */
    public function payload(): array
    {
        return [
            'expected_back_on' => $this->filled('expected_back_on') ? $this->string('expected_back_on')->toString() : null,
            'scheduled_for' => $this->filled('scheduled_for') ? $this->string('scheduled_for')->toString() : null,
            'vendor' => $this->vendor(),
            'cost_cents' => $this->costCents(),
            'note' => $this->filled('note') ? $this->string('note')->toString() : null,
        ];
    }
}
