<?php

namespace App\Actions\Maintenance;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Create or update a preventive maintenance plan.
 *
 * A missing first due date or mileage is derived from the interval (from today, from the current odometer).
 * The target of an existing plan never changes. When the due date of a plan changes, its open preventive
 * issues that were still planned on the previous due date follow it (a date booked on a work order, or the
 * date of an order left open after the plan rolled forward, is kept). A plan that is already due opens its
 * work orders right away instead of waiting for the nightly run.
 *
 * The responsible people replace the previous ones when the list is given (`null` keeps them): only the
 * assignable members of the station are kept. Work orders that are already open keep their own assignees.
 */
class SaveMaintenancePlan
{
    public function __construct(private OpenDueMaintenance $openDueMaintenance) {}

    /**
     * @param  array{equipment_item_id?: string|null, equipment_category_id?: int|null, name: string, interval_months: int|null, interval_km: int|null, lead_days: int, next_due_on: string|null, next_due_km: int|null, notes: string|null, is_active: bool, assignee_ids?: list<int>|null}  $data
     */
    public function handle(Station $station, User $actor, array $data, ?MaintenancePlan $plan = null): MaintenancePlan
    {
        $plan = DB::transaction(function () use ($station, $actor, $data, $plan): MaintenancePlan {
            $isNew = $plan === null;
            $plan = $isNew
                ? new MaintenancePlan([
                    'station_id' => $station->id,
                    'equipment_item_id' => $data['equipment_item_id'] ?? null,
                    'equipment_category_id' => $data['equipment_category_id'] ?? null,
                ])
                : MaintenancePlan::query()->lockForUpdate()->findOrFail($plan->id);

            $odometer = $plan->equipment_item_id === null
                ? null
                : EquipmentItem::query()->with('vehicle')->find($plan->equipment_item_id)?->vehicle?->odometer_km;
            $intervalKm = $odometer === null ? null : $data['interval_km'];
            $nextDueOn = $data['next_due_on'];
            $nextDueKm = $odometer === null ? null : $data['next_due_km'];

            if ($nextDueOn === null && $data['interval_months'] !== null) {
                $nextDueOn = CarbonImmutable::now($station->timezone)
                    ->startOfDay()
                    ->addMonthsNoOverflow($data['interval_months'])
                    ->toDateString();
            }

            if ($nextDueKm === null && $intervalKm !== null) {
                $nextDueKm = $odometer + $intervalKm;
            }

            $previousDueOn = $plan->next_due_on?->toDateString();

            $plan->fill([
                'name' => $data['name'],
                'interval_months' => $data['interval_months'],
                'interval_km' => $intervalKm,
                'lead_days' => $data['lead_days'],
                'next_due_on' => $nextDueOn,
                'next_due_km' => $nextDueKm,
                'notes' => $data['notes'],
                'is_active' => $data['is_active'],
            ])->save();

            if (! $isNew && $nextDueOn !== null && $previousDueOn !== $plan->next_due_on?->toDateString()) {
                $plan->issues()
                    ->where('type', EquipmentIssueType::Preventive)
                    ->where('status', EquipmentIssueStatus::Open)
                    ->when(
                        $previousDueOn === null,
                        fn ($query) => $query->whereNull('scheduled_for'),
                        fn ($query) => $query->whereDate('scheduled_for', $previousDueOn),
                    )
                    ->update(['scheduled_for' => $nextDueOn]);
            }

            if (($data['assignee_ids'] ?? null) !== null) {
                $this->syncAssignees($plan, $station, $actor, $data['assignee_ids']);
            }

            return $plan;
        });

        if ($plan->is_active) {
            $this->openDueMaintenance->handle(only: $plan, actor: $actor);
        }

        return $plan->refresh();
    }

    /**
     * @param  list<int>  $userIds
     */
    private function syncAssignees(MaintenancePlan $plan, Station $station, User $actor, array $userIds): void
    {
        $memberIds = $userIds === []
            ? []
            : AssignEquipmentIssue::assignableMembers($station, $userIds)->map(fn (User $member): int => $member->id)->all();
        $currentIds = $plan->assignees()->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();

        $plan->assignees()->detach(array_diff($currentIds, $memberIds));
        $plan->assignees()->attach(
            collect(array_diff($memberIds, $currentIds))->mapWithKeys(fn (int $id): array => [$id => ['assigned_by_id' => $actor->id]])->all(),
        );
    }
}
