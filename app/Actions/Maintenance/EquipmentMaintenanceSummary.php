<?php

namespace App\Actions\Maintenance;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The "Maintenance" section of an equipment page.
 *
 * Every member sees the preventive plans that concern the item (its own and those of its category) and how
 * many problems are being followed up, so nobody reports the same fault twice. The open work orders and
 * the history of the last resolved ones are for the people who may view the issues of the station.
 *
 * @phpstan-type PlanRow array{id: int, name: string, scope: 'item'|'category', interval_months: int|null, interval_km: int|null, lead_days: int, next_due_on: string|null, next_due_km: int|null, last_done_on: string|null, is_active: bool, notes: string|null, state: string, assignees: list<array{id: int, name: string}>}
 * @phpstan-type IssueRow array{id: int, type: string, description: string, resolution_notes: string|null, opened_at: string, resolved_at: string|null, scheduled_for: string|null, expected_back_on: string|null, vendor: string|null, cost_cents: int|null, plan: array{id: int, name: string}|null, assignees: list<array{id: int, name: string}>}
 */
class EquipmentMaintenanceSummary
{
    /** Number of resolved issues listed as history. */
    public const HISTORY_LIMIT = 5;

    public function __construct(private MaintenancePlanSchedule $schedule) {}

    /**
     * @return array{plans: list<PlanRow>, open_issues_count: int, open_issues: list<IssueRow>|null, history: list<IssueRow>|null, has_vehicle: bool, odometer_km: int|null, can_plan: bool, can_view_issues: bool, members: list<array{id: int, name: string}>}
     */
    public function handle(EquipmentItem $equipmentItem, User $user): array
    {
        $equipmentItem->loadMissing(['station', 'vehicle']);
        $station = $equipmentItem->station;
        $today = CarbonImmutable::now($station->timezone)->startOfDay();
        $vehicle = $equipmentItem->vehicle;
        $canViewIssues = Gate::forUser($user)->allows('viewAny', EquipmentIssue::class);

        $plans = Gate::forUser($user)->allows('viewAny', MaintenancePlan::class)
            ? array_map(function (MaintenancePlan $plan) use ($equipmentItem, $station, $today): array {
                $plan->setRelation('station', $station);
                $plan->setRelation('equipmentItem', $plan->equipment_item_id === null ? null : $equipmentItem);

                return $this->planRow($plan, $today);
            }, array_values(MaintenancePlan::query()
                ->where('station_id', $equipmentItem->station_id)
                ->where(fn (Builder $query) => $query
                    ->where('equipment_item_id', $equipmentItem->id)
                    ->when($equipmentItem->equipment_category_id !== null, fn (Builder $query) => $query
                        ->orWhere('equipment_category_id', $equipmentItem->equipment_category_id)))
                ->orderByRaw('next_due_on is null')
                ->orderBy('next_due_on')
                ->orderBy('name')
                ->with('assignees:id,name')
                ->get()
                ->all()))
            : [];
        $canPlan = $equipmentItem->lifecycle_status !== EquipmentLifecycleStatus::Retired
            && Gate::forUser($user)->allows('create', MaintenancePlan::class);

        $openIssues = $equipmentItem->issues()
            ->where('status', EquipmentIssueStatus::Open)
            ->with(['maintenancePlan:id,name', 'assignees:id,name'])
            ->oldest('opened_at')
            ->oldest('id')
            ->get();

        return [
            'plans' => $plans,
            'open_issues_count' => $openIssues->count(),
            'open_issues' => $canViewIssues
                ? array_values($openIssues->map(fn (EquipmentIssue $issue): array => $this->issueRow($issue))->all())
                : null,
            'history' => $canViewIssues
                ? array_values($equipmentItem->issues()
                    ->where('status', EquipmentIssueStatus::Resolved)
                    ->with(['maintenancePlan:id,name', 'assignees:id,name'])
                    ->latest('resolved_at')
                    ->latest('id')
                    ->limit(self::HISTORY_LIMIT)
                    ->get()
                    ->map(fn (EquipmentIssue $issue): array => $this->issueRow($issue))
                    ->all())
                : null,
            'has_vehicle' => $vehicle !== null,
            'odometer_km' => $vehicle?->odometer_km,
            'can_plan' => $canPlan,
            'can_view_issues' => $canViewIssues,
            // The members a new plan can be assigned to: only for the people who may plan.
            'members' => $canPlan
                ? array_values(AssignEquipmentIssue::assignableMembers($station)->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])->all())
                : [],
        ];
    }

    /**
     * @return PlanRow
     */
    private function planRow(MaintenancePlan $plan, CarbonImmutable $today): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'scope' => $plan->equipment_item_id === null ? 'category' : 'item',
            'interval_months' => $plan->interval_months,
            'interval_km' => $plan->interval_km,
            'lead_days' => $plan->lead_days,
            'next_due_on' => $plan->next_due_on?->toDateString(),
            'next_due_km' => $plan->next_due_km,
            'last_done_on' => $plan->last_done_on?->toDateString(),
            'is_active' => $plan->is_active,
            'notes' => $plan->notes,
            'state' => $plan->is_active ? $this->schedule->state($plan, $today) : 'inactive',
            'assignees' => MaintenanceOverview::assignees($plan),
        ];
    }

    /**
     * @return IssueRow
     */
    private function issueRow(EquipmentIssue $issue): array
    {
        return [
            'id' => $issue->id,
            'type' => $issue->type->value,
            'description' => $issue->description,
            'resolution_notes' => $issue->resolution_notes,
            'opened_at' => $issue->opened_at->toIso8601String(),
            'resolved_at' => $issue->resolved_at?->toIso8601String(),
            'scheduled_for' => $issue->scheduled_for?->toDateString(),
            'expected_back_on' => $issue->expected_back_on?->toDateString(),
            'vendor' => $issue->vendor,
            'cost_cents' => $issue->cost_cents,
            'plan' => $issue->maintenancePlan?->only(['id', 'name']),
            'assignees' => MaintenanceOverview::assignees($issue),
        ];
    }
}
