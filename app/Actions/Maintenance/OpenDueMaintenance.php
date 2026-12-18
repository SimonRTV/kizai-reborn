<?php

namespace App\Actions\Maintenance;

use App\Actions\Issues\AssignEquipmentIssue;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Open the preventive work orders of every plan that has come due.
 *
 * Each concerned item in service gets ONE open preventive issue per plan (a category plan fans out to the
 * active items of its category); running it again opens nothing new. The equipment stays in service: a
 * manager decides when to start the maintenance. The station managers are told once per plan and run.
 * The work orders are assigned to the responsible people of the plan who are still assignable, and they
 * are told as well.
 *
 * Before looking at due dates, a plan whose preventive issue was resolved without rolling it forward
 * (equipment put back into service through another path) is brought up to date.
 */
class OpenDueMaintenance
{
    public function __construct(
        private MaintenancePlanSchedule $schedule,
        private RollMaintenancePlanForward $rollForward,
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
    ) {}

    /**
     * @param  MaintenancePlan|null  $only  Limit the run to one plan (used right after it is saved).
     * @param  User|null  $actor  The manager who triggered the run, not notified about it.
     * @return int the number of preventive issues opened
     */
    public function handle(?CarbonInterface $now = null, ?MaintenancePlan $only = null, ?User $actor = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $opened = 0;

        MaintenancePlan::query()
            ->where('is_active', true)
            ->whereHas('station', fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($only !== null, fn (Builder $query) => $query->whereKey($only?->id))
            ->with(['station', 'equipmentItem.vehicle'])
            ->lazyById()
            ->each(function (MaintenancePlan $plan) use ($now, $actor, &$opened): void {
                $opened += $this->openFor($plan, $now, $actor);
            });

        return $opened;
    }

    private function openFor(MaintenancePlan $plan, CarbonImmutable $now, ?User $actor): int
    {
        return DB::transaction(function () use ($plan, $now, $actor): int {
            // Serialize concurrent runs (nightly command and a plan just saved) on the same plan.
            $locked = MaintenancePlan::query()->whereKey($plan->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->is_active) {
                return 0;
            }

            $plan->setRawAttributes($locked->getAttributes(), true);
            $today = $this->schedule->today($plan, $now);
            $this->catchUpWithResolvedIssues($plan);

            if (! $this->schedule->isDue($plan, $today)) {
                return 0;
            }

            $alreadyOpen = $plan->issues()
                ->where('type', EquipmentIssueType::Preventive)
                ->where('status', EquipmentIssueStatus::Open)
                ->pluck('equipment_item_id')
                ->all();
            $items = $this->schedule->concernedItems($plan)
                ->reject(fn (EquipmentItem $item): bool => in_array($item->id, $alreadyOpen, true))
                ->values();

            if ($items->isEmpty()) {
                return 0;
            }

            $description = $plan->notes === null || trim($plan->notes) === ''
                ? $plan->name
                : "{$plan->name}\n\n".trim($plan->notes);
            $scheduledFor = $plan->next_due_on?->toDateString();
            $ledgerItems = [];
            $planAssigneeIds = $plan->assignees()->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();
            $assignees = $planAssigneeIds === []
                ? new EloquentCollection
                : AssignEquipmentIssue::assignableMembers($plan->station, $planAssigneeIds);
            $assignments = $assignees->mapWithKeys(fn (User $member): array => [$member->id => ['assigned_by_id' => $actor?->id]])->all();

            foreach ($items as $item) {
                $issue = $item->issues()->create([
                    'station_id' => $plan->station_id,
                    'maintenance_plan_id' => $plan->id,
                    'opened_by_id' => null,
                    'type' => EquipmentIssueType::Preventive,
                    'description' => $description,
                    'opened_at' => $now,
                    'scheduled_for' => $scheduledFor,
                ]);
                $issue->assignees()->attach($assignments);

                $state = $this->equipmentState($item);
                $ledgerItems[] = ['equipment_item_id' => $item->id, 'before' => $state, 'after' => $state];
            }

            $this->ledger->handle(
                $plan->station,
                null,
                LedgerEventType::IssueOpened,
                "Entretien préventif à prévoir : {$plan->name}",
                $ledgerItems,
                ['payload' => array_filter([
                    'description' => $description,
                    'issue_type' => EquipmentIssueType::Preventive->value,
                    'plan_id' => $plan->id,
                    'scheduled_for' => $scheduledFor,
                    'next_due_km' => $plan->next_due_km,
                    'assignee_ids' => array_keys($assignments) ?: null,
                ], fn (mixed $value): bool => $value !== null)],
            );

            $this->notifier->maintenanceDue($plan, $items->count(), $actor, $assignees);

            return $items->count();
        }, attempts: 3);
    }

    /**
     * Roll the plan forward when its latest preventive issue was resolved after the plan was last marked done.
     */
    private function catchUpWithResolvedIssues(MaintenancePlan $plan): void
    {
        $resolvedAt = $plan->issues()
            ->where('type', EquipmentIssueType::Preventive)
            ->where('status', EquipmentIssueStatus::Resolved)
            ->whereNotNull('resolved_at')
            ->latest('resolved_at')
            ->first()
            ?->resolved_at;

        if ($resolvedAt === null) {
            return;
        }

        $doneOn = CarbonImmutable::instance($resolvedAt)->setTimezone($plan->station->timezone)->startOfDay();

        if ($plan->last_done_on === null || $plan->last_done_on->toDateString() < $doneOn->toDateString()) {
            $this->rollForward->handle($plan, $doneOn);
        }
    }

    /**
     * The operational projection recorded in ledger before/after snapshots.
     *
     * @return array{condition: string, lifecycle_status: string, custody_status: string, current_location_id: int|null}
     */
    private function equipmentState(EquipmentItem $equipmentItem): array
    {
        return [
            'condition' => $equipmentItem->condition->value,
            'lifecycle_status' => $equipmentItem->lifecycle_status->value,
            'custody_status' => $equipmentItem->custody_status->value,
            'current_location_id' => $equipmentItem->current_location_id,
        ];
    }
}
