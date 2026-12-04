<?php

namespace App\Actions\Maintenance;

use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Tell whether a preventive plan is due and which equipment it concerns.
 *
 * A plan is due once its date falls inside the lead window, or once the odometer of its vehicle is within
 * KM_MARGIN of the planned mileage. It is overdue once the date has passed or the mileage is reached.
 */
class MaintenancePlanSchedule
{
    /** How many kilometres before the planned mileage a vehicle service is announced. */
    public const KM_MARGIN = 500;

    public const OVERDUE = 'overdue';

    public const DUE = 'due';

    public const SCHEDULED = 'scheduled';

    public const UNSCHEDULED = 'unscheduled';

    /**
     * Today's calendar date in the timezone of the plan's station.
     */
    public function today(MaintenancePlan $plan, ?CarbonInterface $now = null): CarbonImmutable
    {
        return CarbonImmutable::instance($now ?? now())->setTimezone($plan->station->timezone)->startOfDay();
    }

    /**
     * The odometer of the vehicle the plan's item is the chassis of, if any.
     */
    public function odometer(MaintenancePlan $plan): ?int
    {
        return $plan->equipmentItem?->vehicle?->odometer_km;
    }

    /**
     * @return self::OVERDUE|self::DUE|self::SCHEDULED|self::UNSCHEDULED
     */
    public function state(MaintenancePlan $plan, CarbonInterface $today): string
    {
        $date = $plan->next_due_on?->toDateString();
        $odometer = $plan->next_due_km === null ? null : $this->odometer($plan);

        if ($date === null && $odometer === null) {
            return self::UNSCHEDULED;
        }

        if (($date !== null && $date < $today->toDateString()) || ($odometer !== null && $odometer >= $plan->next_due_km)) {
            return self::OVERDUE;
        }

        $leadLimit = CarbonImmutable::parse($today->toDateString())->addDays($plan->lead_days)->toDateString();

        if (($date !== null && $date <= $leadLimit) || ($odometer !== null && $odometer >= $plan->next_due_km - self::KM_MARGIN)) {
            return self::DUE;
        }

        return self::SCHEDULED;
    }

    public function isDue(MaintenancePlan $plan, CarbonInterface $today): bool
    {
        return in_array($this->state($plan, $today), [self::DUE, self::OVERDUE], true);
    }

    /**
     * The equipment in service the plan applies to: its item, or every active item of its category.
     *
     * @return Collection<int, EquipmentItem>
     */
    public function concernedItems(MaintenancePlan $plan): Collection
    {
        return EquipmentItem::query()
            ->where('station_id', $plan->station_id)
            ->where('lifecycle_status', EquipmentLifecycleStatus::Active)
            ->when(
                $plan->equipment_item_id !== null,
                fn ($query) => $query->whereKey($plan->equipment_item_id),
                fn ($query) => $query->where('equipment_category_id', $plan->equipment_category_id),
            )
            ->orderBy('asset_tag')
            ->get();
    }
}
