<?php

namespace App\Http\Requests\Operations;

use App\Actions\Issues\ReportEquipmentIssue;
use App\Enums\EquipmentIssueType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEquipmentIssueRequest extends FormRequest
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
            && ($this->user()?->can('report', [EquipmentIssue::class, $equipmentItem]) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(array_column(ReportEquipmentIssue::TYPES, 'value'))],
            'description' => ['required', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'type.required' => 'Choisissez le type de problème.',
            'type.in' => 'Choisissez le type de problème.',
            'description.required' => 'Décrivez le problème constaté.',
        ];
    }

    public function type(): EquipmentIssueType
    {
        return EquipmentIssueType::from($this->string('type')->toString());
    }

    public function description(): string
    {
        return $this->string('description')->toString();
    }
}
