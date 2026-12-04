<?php

namespace App\Actions\Maintenance;

use App\Models\MaintenancePlan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Record that a preventive plan was carried out and compute its next due date and mileage.
 *
 * The next date is counted from the day the work was done (not from the previous due date), and the
 * next mileage from the current odometer of the vehicle: a late service does not shorten the next cycle.
 * A due value without its interval is cleared, so a finished one-off never comes due again.
 */
class RollMaintenancePlanForward
{
    /**
     * @param  CarbonInterface|null  $doneOn  The station-local day the work was done (today when omitted).
     */
    public function handle(MaintenancePlan $plan, ?CarbonInterface $doneOn = null): MaintenancePlan
    {
        $plan->loadMissing(['station:id,timezone', 'equipmentItem.vehicle']);

        $doneOn = $doneOn === null
            ? CarbonImmutable::now($plan->station->timezone)->startOfDay()
            : CarbonImmutable::parse($doneOn->toDateString());
        $odometer = $plan->equipmentItem?->vehicle?->odometer_km;

        $plan->update([
            'last_done_on' => $doneOn->toDateString(),
            'next_due_on' => $plan->interval_months === null
                ? null
                : $doneOn->addMonthsNoOverflow($plan->interval_months)->toDateString(),
            'next_due_km' => $plan->interval_km === null || $odometer === null
                ? null
                : $odometer + $plan->interval_km,
        ]);

        return $plan;
    }
}
