<?php

namespace App\Http\Requests\Operations;

use App\Http\Requests\Operations\Concerns\HandlesWorkOrderFields;
use App\Models\EquipmentIssue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CompleteEquipmentIssueRequest extends FormRequest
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
            'resolution_notes' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...$this->workOrderAttributes(), 'resolution_notes' => 'note'];
    }

    /** @return array{resolution_notes: string|null, vendor: string|null, cost_cents: int|null} */
    public function payload(): array
    {
        return [
            'resolution_notes' => $this->filled('resolution_notes') ? $this->string('resolution_notes')->toString() : null,
            'vendor' => $this->vendor(),
            'cost_cents' => $this->costCents(),
        ];
    }
}
