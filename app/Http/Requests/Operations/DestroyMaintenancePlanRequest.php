<?php

namespace App\Http\Requests\Operations;

use App\Models\MaintenancePlan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Deleting a plan, or marking a due plan without work order as done: both need the right to manage it.
 */
class DestroyMaintenancePlanRequest extends FormRequest
{
    /**
     * Plans of another station are hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $plan = $this->route('maintenance_plan');

        abort_if($plan instanceof MaintenancePlan && $plan->station_id !== $this->user()?->current_station_id, 404);

        return $plan instanceof MaintenancePlan && ($this->user()?->can('delete', $plan) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [];
    }
}
