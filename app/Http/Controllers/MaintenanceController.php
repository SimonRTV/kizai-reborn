<?php

namespace App\Http\Controllers;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Actions\Issues\ResolveEquipmentIssue;
use App\Actions\Maintenance\MaintenanceOverview;
use App\Actions\Maintenance\MaintenancePlanSchedule;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Operations\IndexMaintenanceRequest;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Inertia\Inertia;
use Inertia\Response;

class MaintenanceController extends Controller
{
    /** Number of resolved work orders per page of the history tab. */
    private const HISTORY_PER_PAGE = 20;

    /**
     * The heavy lists are closures so switching tabs (a partial reload of `tab`) does not rebuild them.
     */
    public function index(IndexMaintenanceRequest $request, MaintenanceOverview $overview, MaintenancePlanSchedule $schedule): Response
    {
        $station = $this->currentStation($request);
        $user = $request->user();
        $period = $request->period();
        $history = $this->history($station, $period);
        $canManagePlans = $user->can('create', MaintenancePlan::class);
        $canManage = $user->can(EquipmentIssuePolicy::MANAGE) && $user->canInStation($station, StationCapability::ManageMaintenance);
        $todo = null;
        $todoRows = function () use (&$todo, $overview, $station): array {
            return $todo ??= $overview->todo($station);
        };

        return Inertia::render('maintenance/Index', [
            'tab' => $request->tab(),
            'todo' => $todoRows,
            'inProgress' => fn () => $overview->inProgress($station),
            'plans' => fn () => $this->plans($station, $schedule),
            'history' => fn () => (clone $history)
                ->with(['equipmentItem:id,asset_tag,name', 'maintenancePlan:id,name', 'resolvedBy:id,name', 'assignees:id,name'])
                ->latest('resolved_at')
                ->latest('id')
                ->paginate(self::HISTORY_PER_PAGE, pageName: 'history_page')
                ->withQueryString()
                ->through(fn (EquipmentIssue $issue): array => [
                    'id' => $issue->id,
                    'type' => $issue->type->value,
                    'description' => $issue->description,
                    'resolution_notes' => $issue->resolution_notes,
                    'opened_at' => $issue->opened_at->toIso8601String(),
                    'resolved_at' => $issue->resolved_at?->toIso8601String(),
                    'duration_days' => $issue->resolved_at === null
                        ? null
                        : (int) CarbonImmutable::parse(($issue->maintenance_started_at ?? $issue->opened_at)->copy()->setTimezone($station->timezone)->toDateString())
                            ->diffInDays(CarbonImmutable::parse($issue->resolved_at->copy()->setTimezone($station->timezone)->toDateString())),
                    'vendor' => $issue->vendor,
                    'cost_cents' => $issue->cost_cents,
                    'equipment_item' => $issue->equipmentItem->only(['id', 'asset_tag', 'name']),
                    'plan' => $issue->maintenancePlan?->only(['id', 'name']),
                    'resolved_by' => $issue->resolvedBy?->only(['id', 'name']),
                    'assignees' => MaintenanceOverview::assignees($issue),
                ]),
            'historyTotalCostCents' => fn () => (int) (clone $history)->sum('cost_cents'),
            'period' => $period,
            'periods' => array_keys(IndexMaintenanceRequest::PERIODS),
            'counts' => fn () => $overview->counts($station, todo: $todoRows()),
            // Every item in service of the station: only sent when the plan dialog asks for it (partial reload).
            'targets' => Inertia::optional(fn () => ! $canManagePlans ? ['items' => [], 'categories' => []] : [
                'items' => $station->equipmentItems()
                    ->where('lifecycle_status', '!=', EquipmentLifecycleStatus::Retired)
                    ->with('vehicle:id,equipment_item_id,odometer_km')
                    ->orderBy('asset_tag')
                    ->get(['id', 'asset_tag', 'name'])
                    ->map(fn (EquipmentItem $item): array => [
                        'id' => $item->id,
                        'asset_tag' => $item->asset_tag,
                        'name' => $item->name,
                        'odometer_km' => $item->vehicle?->odometer_km,
                    ])
                    ->values(),
                'categories' => $station->equipmentCategories()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            ]),
            'timezone' => $station->timezone,
            'currency' => $station->currency,
            'today' => $overview->today($station),
            'locations' => fn () => $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'conditions' => collect(EquipmentCondition::cases())
                ->reject(fn (EquipmentCondition $condition): bool => in_array($condition, ResolveEquipmentIssue::OUT_OF_SERVICE_CONDITIONS, true))
                ->map(fn (EquipmentCondition $condition): array => ['value' => $condition->value, 'label' => $condition->label()])
                ->values(),
            'canManage' => $canManage,
            // The members a work order or a plan can be assigned to: only for the people who may assign.
            'members' => fn () => $canManage || $canManagePlans
                ? AssignEquipmentIssue::assignableMembers($station)->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])->values()
                : [],
            'canManagePlans' => $canManagePlans,
        ]);
    }

    /**
     * Resolved maintenance and preventive work orders of the period.
     *
     * @return HasMany<EquipmentIssue, Station>
     */
    private function history(Station $station, string $period): HasMany
    {
        $months = IndexMaintenanceRequest::PERIODS[$period];

        $history = $station->equipmentIssues();
        $history->where('status', EquipmentIssueStatus::Resolved)->whereIn('type', EquipmentIssueType::maintenanceWork());

        if ($months !== null) {
            $history->where('resolved_at', '>=', CarbonImmutable::now($station->timezone)->subMonthsNoOverflow($months)->startOfDay()->utc());
        }

        return $history;
    }

    /**
     * Every plan of the station with its target and its due state, the soonest due first.
     *
     * @return list<array<string, mixed>>
     */
    private function plans(Station $station, MaintenancePlanSchedule $schedule): array
    {
        $today = CarbonImmutable::now($station->timezone)->startOfDay();

        return array_values($station->maintenancePlans()
            ->with([
                'equipmentItem' => fn ($query) => $query->select(['id', 'asset_tag', 'name'])->with('vehicle:id,equipment_item_id,odometer_km'),
                'category:id,name',
                'assignees:id,name',
            ])
            ->withCount(['issues as open_issues_count' => fn (Builder $query) => $query->where('status', EquipmentIssueStatus::Open)])
            ->orderByDesc('is_active')
            ->orderByRaw('next_due_on is null')
            ->orderBy('next_due_on')
            ->orderBy('name')
            ->get()
            ->map(function (MaintenancePlan $plan) use ($schedule, $station, $today): array {
                $plan->setRelation('station', $station);

                return [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'equipment_item_id' => $plan->equipment_item_id,
                    'equipment_category_id' => $plan->equipment_category_id,
                    'interval_months' => $plan->interval_months,
                    'interval_km' => $plan->interval_km,
                    'lead_days' => $plan->lead_days,
                    'next_due_on' => $plan->next_due_on?->toDateString(),
                    'next_due_km' => $plan->next_due_km,
                    'last_done_on' => $plan->last_done_on?->toDateString(),
                    'is_active' => $plan->is_active,
                    'notes' => $plan->notes,
                    'equipment_item' => $plan->equipmentItem?->only(['id', 'asset_tag', 'name']),
                    'category' => $plan->category?->only(['id', 'name']),
                    'odometer_km' => $schedule->odometer($plan),
                    'state' => $plan->is_active ? $schedule->state($plan, $today) : 'inactive',
                    'open_issues_count' => (int) $plan->getAttribute('open_issues_count'),
                    'assignees' => MaintenanceOverview::assignees($plan),
                ];
            })
            ->all());
    }
}
