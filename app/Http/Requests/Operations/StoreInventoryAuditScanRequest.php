<?php

namespace App\Http\Requests\Operations;

use App\Models\InventoryAudit;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreInventoryAuditScanRequest extends FormRequest
{
    /**
     * Audits of another station are hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $inventoryAudit = $this->route('inventory_audit');

        abort_if($inventoryAudit instanceof InventoryAudit && $inventoryAudit->station_id !== $this->user()?->current_station_id, 404);

        return $inventoryAudit instanceof InventoryAudit && ($this->user()?->can('scan', $inventoryAudit) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:2048'],
        ];
    }

    /**
     * The global `code` attribute is the two-factor code; name the scanned value instead.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['code' => 'code scanné'];
    }

    public function code(): string
    {
        return trim($this->string('code')->toString());
    }
}
