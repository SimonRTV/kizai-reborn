<?php

namespace App\Http\Requests\Operations;

use App\Models\InventoryAudit;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CompleteInventoryAuditRequest extends FormRequest
{
    /**
     * Audits of another station are hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $inventoryAudit = $this->route('inventory_audit');

        abort_if($inventoryAudit instanceof InventoryAudit && $inventoryAudit->station_id !== $this->user()?->current_station_id, 404);

        return $inventoryAudit instanceof InventoryAudit && ($this->user()?->can('complete', $inventoryAudit) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $inventoryAudit = $this->route('inventory_audit');
        $auditId = $inventoryAudit instanceof InventoryAudit ? $inventoryAudit->id : '';
        $auditItemRule = Rule::exists('inventory_audit_items', 'equipment_item_id')->where('inventory_audit_id', $auditId);

        return [
            'move_equipment_item_ids' => ['sometimes', 'array'],
            'move_equipment_item_ids.*' => ['ulid', 'distinct', $auditItemRule],
            'missing_equipment_item_ids' => ['sometimes', 'array'],
            'missing_equipment_item_ids.*' => ['ulid', 'distinct', $auditItemRule],
        ];
    }

    /** @return array{move_equipment_item_ids: list<string>, missing_equipment_item_ids: list<string>} */
    public function payload(): array
    {
        return [
            'move_equipment_item_ids' => array_values(array_map(strval(...), $this->array('move_equipment_item_ids'))),
            'missing_equipment_item_ids' => array_values(array_map(strval(...), $this->array('missing_equipment_item_ids'))),
        ];
    }
}
