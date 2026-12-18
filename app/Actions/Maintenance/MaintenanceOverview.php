<?php

namespace App\Actions\Maintenance;

use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The maintenance workload of a station: what is to plan, what is out of service and what is late.
 *
 * "To do" lists the open preventive work orders of active plans on equipment still in service (equipment out of service is
 * followed under "in progress" or in the incident queue, retired equipment is no longer serviced), plus the
 * plans that are due without any open work order (nothing in service to fan out to yet). "In progress" lists the equipment
 * whose lifecycle is maintenance, with the open issue that explains it (the one whose maintenance was started), counted out of service from the day
 * its maintenance started. The expected return of an item is the latest one of its open issues, as for
 * availability. The same rows feed the maintenance page, the dashboard tile and the daily digest, so their
 * figures always agree.
 *
 * @phpstan-type EquipmentRow array{id: string, asset_tag: string, name: string, condition: string, lifecycle_status: string, custody_status: string, current_location_id: int|null}
 * @phpstan-type PlanReference array{id: int, name: string}
 * @phpstan-type AssigneeReference array{id: int, name: string}
 * @phpstan-type TodoRow array{key: string, kind: 'issue'|'plan', state: string, due_on: string|null, due_km: int|null, odometer_km: int|null, issue_id: int|null, description: string, vendor: string|null, cost_cents: int|null, expected_back_on: string|null, plan: PlanReference|null, assignees: list<AssigneeReference>, equipment_item: EquipmentRow|null, category: array{id: int, name: string}|null}
 * @phpstan-type InProgressRow array{equipment_item: EquipmentRow, issue: array{id: int, type: string, description: string, vendor: string|null, cost_cents: int|null, expected_back_on: string|null, scheduled_for: string|null, opened_at: string, plan: PlanReference|null, assignees: list<AssigneeReference>}|null, open_issues_count: int, expected_back_on: string|null, days_out: int|null, is_late: bool}
 */
class MaintenanceOverview
{
    private const EQUIPMENT_COLUMNS = ['id', 'station_id', 'asset_tag', 'name', 'condition', 'lifecycle_status', 'custody_status', 'current_location_id', 'equipment_category_id'];

    public function __construct(private MaintenancePlanSchedule $schedule) {}

    /**
     * The figures of the dashboard tile and of the daily digest.
     *
     * @param  list<TodoRow>|null  $todo  The rows of todo() when the caller already built them.
     * @return array{due: int, overdue: int, in_progress: int, late: int}
     */
    public function counts(Station $station, ?CarbonInterface $now = null, ?array $todo = null): array
    {
        $todo ??= $this->todo($station, $now);
        $today = $this->today($station, $now);

        return [
            'due' => count($todo),
            'overdue' => count(array_filter($todo, fn (array $row): bool => $row['state'] === MaintenancePlanSchedule::OVERDUE)),
            'in_progress' => $station->equipmentItems()->where('lifecycle_status', EquipmentLifecycleStatus::Maintenance)->count(),
            'late' => $station->equipmentItems()
                ->where('lifecycle_status', EquipmentLifecycleStatus::Maintenance)
                ->whereHas('issues', fn (Builder $query) => $query
                    ->where('status', EquipmentIssueStatus::Open)
                    ->whereDate('expected_back_on', '<', $today))
                ->whereDoesntHave('issues', fn (Builder $query) => $query
                    ->where('status', EquipmentIssueStatus::Open)
                    ->whereDate('expected_back_on', '>=', $today))
                ->count(),
        ];
    }

    /**
     * Preventive work to plan, soonest first (work without a date comes last).
     *
     * @return list<TodoRow>
     */
    public function todo(Station $station, ?CarbonInterface $now = null): array
    {
        $today = CarbonImmutable::parse($this->today($station, $now));

        $issues = $station->equipmentIssues()
            ->where('type', EquipmentIssueType::Preventive)
            ->where('status', EquipmentIssueStatus::Open)
            ->whereHas('equipmentItem', fn (Builder $query) => $query->where('lifecycle_status', EquipmentLifecycleStatus::Active))
            ->whereDoesntHave('maintenancePlan', fn (Builder $query) => $query->where('is_active', false))
            ->with([
                'equipmentItem' => fn ($query) => $query->select(self::EQUIPMENT_COLUMNS)->with('vehicle:id,equipment_item_id,odometer_km'),
                'maintenancePlan',
                'assignees:id,name',
            ])
            ->get();

        $plans = $station->maintenancePlans()
            ->where('is_active', true)
            ->whereDoesntHave('issues', fn (Builder $query) => $query
                ->where('type', EquipmentIssueType::Preventive)
                ->where('status', EquipmentIssueStatus::Open))
            ->whereDoesntHave('equipmentItem', fn (Builder $query) => $query->where('lifecycle_status', EquipmentLifecycleStatus::Retired))
            ->with([
                'equipmentItem' => fn ($query) => $query->select(self::EQUIPMENT_COLUMNS)->with('vehicle:id,equipment_item_id,odometer_km'),
                'category:id,name',
                'assignees:id,name',
            ])
            ->get()
            ->each(fn (MaintenancePlan $plan): MaintenancePlan => $plan->setRelation('station', $station))
            ->filter(fn (MaintenancePlan $plan): bool => $this->schedule->isDue($plan, $today));

        $rows = [];

        foreach ($issues as $issue) {
            $rows[] = $this->issueRow($issue, $today);
        }

        foreach ($plans as $plan) {
            $rows[] = $this->planRow($plan, $today);
        }

        $sortKey = fn (array $row): string => ($row['due_on'] ?? '9999-12-31').'|'.($row['equipment_item']['asset_tag'] ?? '').'|'.$row['key'];
        usort($rows, fn (array $first, array $second): int => strcmp($sortKey($first), $sortKey($second)));

        return $rows;
    }

    /**
     * Equipment whose lifecycle is maintenance, the longest out of service first.
     *
     * @return list<InProgressRow>
     */
    public function inProgress(Station $station, ?CarbonInterface $now = null): array
    {
        $today = $this->today($station, $now);

        return array_values($station->equipmentItems()
            ->where('lifecycle_status', EquipmentLifecycleStatus::Maintenance)
            ->with(['issues' => fn (HasMany $query) => $query
                ->where('status', EquipmentIssueStatus::Open)
                ->with(['maintenancePlan:id,name', 'assignees:id,name'])
                ->oldest('opened_at')
                ->oldest('id')])
            ->orderBy('asset_tag')
            ->get(self::EQUIPMENT_COLUMNS)
            ->map(function (EquipmentItem $equipment) use ($today, $station): array {
                // The work order is the issue whose maintenance was started; the oldest open one otherwise.
                $issue = $equipment->issues->first(fn (EquipmentIssue $openIssue): bool => $openIssue->maintenance_started_at !== null)
                    ?? $equipment->issues->first();
                $expectedBackOn = $equipment->issues
                    ->map(fn (EquipmentIssue $openIssue): ?string => $openIssue->expected_back_on?->toDateString())
                    ->filter()
                    ->sort()
                    ->last();
                $outOfServiceSince = $equipment->issues
                    ->map(fn (EquipmentIssue $openIssue): ?CarbonInterface => $openIssue->maintenance_started_at)
                    ->filter()
                    ->sort()
                    ->first() ?? $issue?->opened_at;

                return [
                    'equipment_item' => $this->equipmentRow($equipment),
                    'issue' => $issue === null ? null : [
                        'id' => $issue->id,
                        'type' => $issue->type->value,
                        'description' => $issue->description,
                        'vendor' => $issue->vendor,
                        'cost_cents' => $issue->cost_cents,
                        'expected_back_on' => $issue->expected_back_on?->toDateString(),
                        'scheduled_for' => $issue->scheduled_for?->toDateString(),
                        'opened_at' => $issue->opened_at->toIso8601String(),
                        'plan' => $issue->maintenancePlan?->only(['id', 'name']),
                        'assignees' => self::assignees($issue),
                    ],
                    'open_issues_count' => $equipment->issues->count(),
                    'expected_back_on' => $expectedBackOn,
                    'days_out' => $outOfServiceSince === null
                        ? null
                        : (int) CarbonImmutable::parse(CarbonImmutable::instance($outOfServiceSince)->setTimezone($station->timezone)->toDateString())
                            ->diffInDays(CarbonImmutable::parse($today)),
                    'is_late' => $expectedBackOn !== null && $expectedBackOn < $today,
                ];
            })
            ->sortByDesc(fn (array $row): int => $row['days_out'] ?? -1)
            ->all());
    }

    /**
     * Today's calendar date (Y-m-d) in the timezone of the station.
     */
    public function today(Station $station, ?CarbonInterface $now = null): string
    {
        return CarbonImmutable::instance($now ?? now())->setTimezone($station->timezone)->toDateString();
    }

    /**
     * @return TodoRow
     */
    private function issueRow(EquipmentIssue $issue, CarbonImmutable $today): array
    {
        $plan = $issue->maintenancePlan;
        $odometer = $issue->equipmentItem->vehicle?->odometer_km;
        $dueOn = $issue->scheduled_for?->toDateString();
        $dueKm = $odometer === null ? null : $plan?->next_due_km;
        $state = match (true) {
            $dueOn !== null && $dueOn < $today->toDateString(),
            $dueKm !== null && $odometer >= $dueKm => MaintenancePlanSchedule::OVERDUE,
            default => MaintenancePlanSchedule::DUE,
        };

        return [
            'key' => "issue-{$issue->id}",
            'kind' => 'issue',
            'state' => $state,
            'due_on' => $dueOn,
            'due_km' => $dueKm,
            'odometer_km' => $odometer,
            'issue_id' => $issue->id,
            'description' => $issue->description,
            'vendor' => $issue->vendor,
            'cost_cents' => $issue->cost_cents,
            'expected_back_on' => $issue->expected_back_on?->toDateString(),
            'plan' => $plan?->only(['id', 'name']),
            'assignees' => self::assignees($issue),
            'equipment_item' => $this->equipmentRow($issue->equipmentItem),
            'category' => null,
        ];
    }

    /**
     * @return TodoRow
     */
    private function planRow(MaintenancePlan $plan, CarbonImmutable $today): array
    {
        $odometer = $this->schedule->odometer($plan);

        return [
            'key' => "plan-{$plan->id}",
            'kind' => 'plan',
            'state' => $this->schedule->state($plan, $today),
            'due_on' => $plan->next_due_on?->toDateString(),
            'due_km' => $odometer === null ? null : $plan->next_due_km,
            'odometer_km' => $odometer,
            'issue_id' => null,
            'description' => $plan->notes ?? '',
            'vendor' => null,
            'cost_cents' => null,
            'expected_back_on' => null,
            'plan' => $plan->only(['id', 'name']),
            'assignees' => self::assignees($plan),
            'equipment_item' => $plan->equipmentItem === null ? null : $this->equipmentRow($plan->equipmentItem),
            'category' => $plan->category?->only(['id', 'name']),
        ];
    }

    /**
     * The members responsible for a work order or for a plan, by name.
     *
     * @return list<AssigneeReference>
     */
    public static function assignees(EquipmentIssue|MaintenancePlan $assignable): array
    {
        return array_values($assignable->assignees
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
            ->all());
    }

    /**
     * @return EquipmentRow
     */
    private function equipmentRow(EquipmentItem $equipment): array
    {
        return [
            'id' => $equipment->id,
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'condition' => $equipment->condition->value,
            'lifecycle_status' => $equipment->lifecycle_status->value,
            'custody_status' => $equipment->custody_status->value,
            'current_location_id' => $equipment->current_location_id,
        ];
    }
}
