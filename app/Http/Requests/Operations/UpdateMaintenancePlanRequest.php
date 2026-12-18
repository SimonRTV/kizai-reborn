<?php

namespace App\Http\Requests\Operations;

use App\Models\MaintenancePlan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class UpdateMaintenancePlanRequest extends StoreMaintenancePlanRequest
{
    /**
     * Plans of another station are hidden (404) before the policy check (403).
     */
    public function authorize(): bool
    {
        $plan = $this->route('maintenance_plan');

        abort_if($plan instanceof MaintenancePlan && $plan->station_id !== $this->user()?->current_station_id, 404);

        return $plan instanceof MaintenancePlan && ($this->user()?->can('update', $plan) ?? false);
    }

    /**
     * The target of an existing plan never changes: only its schedule is validated.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->planRules();
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $plan = $this->route('maintenance_plan');

                $this->validateSchedule($validator, $plan instanceof MaintenancePlan ? $plan->equipmentItem : null);
            },
        ];
    }

    /**
     * @return array{name: string, interval_months: int|null, interval_km: int|null, lead_days: int, next_due_on: string|null, next_due_km: int|null, notes: string|null, is_active: bool, assignee_ids: list<int>|null}
     */
    public function payload(): array
    {
        return $this->planPayload();
    }
}
