<?php

namespace App\Actions\Equipment;

use App\Actions\Issues\ResolveEquipmentIssue;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Maintenance\RollMaintenancePlanForward;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\MaintenancePlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Put equipment that is in maintenance or missing back into service.
 *
 * The explicit way out of an unavailability, with or without an open issue: the item becomes active with
 * the given condition and location, and every open issue that kept it out of service is resolved with the
 * same note: the incidents and the preventive work orders whose maintenance was started. A preventive work
 * order that was only opened ahead of its due date stays open: that maintenance was not carried out.
 * Custody is never touched: equipment still out on a reservation keeps its recorded location.
 * The plan of every resolved preventive work order is rolled forward right away (from today), so the
 * maintenance page shows the next due date at once instead of waiting for the nightly catch-up.
 */
class ReturnEquipmentToService
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
        private RollMaintenancePlanForward $rollPlanForward,
    ) {}

    /**
     * @param  array{condition: string, location_id: int, notes: string}  $data
     */
    public function handle(EquipmentItem $equipmentItem, User $actor, array $data): EquipmentItem
    {
        return DB::transaction(function () use ($equipmentItem, $actor, $data): EquipmentItem {
            $equipmentItem = EquipmentItem::query()->lockForUpdate()->findOrFail($equipmentItem->id);
            $condition = EquipmentCondition::from($data['condition']);

            if (! in_array($equipmentItem->lifecycle_status, [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing], true)) {
                throw ValidationException::withMessages([
                    'equipment' => 'Seul un matériel en maintenance ou manquant peut être remis en service.',
                ]);
            }

            if (in_array($condition, ResolveEquipmentIssue::OUT_OF_SERVICE_CONDITIONS, true)) {
                throw ValidationException::withMessages([
                    'condition' => 'Un matériel remis en service ne peut pas rester manquant ou inutilisable.',
                ]);
            }

            $before = $this->equipmentState($equipmentItem);
            $equipmentItem->update([
                'condition' => $condition,
                'lifecycle_status' => EquipmentLifecycleStatus::Active,
                'retired_at' => null,
                'current_location_id' => $equipmentItem->custody_status === EquipmentCustodyStatus::CheckedOut
                    ? $equipmentItem->current_location_id
                    : $data['location_id'],
            ]);

            $openIssues = $equipmentItem->issues()
                ->holdingEquipmentOutOfService()
                ->lockForUpdate()
                ->get();

            foreach ($openIssues as $issue) {
                $issue->update([
                    'status' => EquipmentIssueStatus::Resolved,
                    'resolved_by_id' => $actor->id,
                    'resolution_notes' => $data['notes'],
                    'resolved_at' => now(),
                ]);
            }

            $this->rollPlansForward($openIssues);

            $this->ledger->handle(
                $equipmentItem->station,
                $actor,
                LedgerEventType::EquipmentReturnedToService,
                "Matériel remis en service : {$equipmentItem->asset_tag}",
                [[
                    'equipment_item_id' => $equipmentItem->id,
                    'before' => $before,
                    'after' => $this->equipmentState($equipmentItem->refresh()),
                ]],
                ['payload' => [
                    'notes' => $data['notes'],
                    'resolved_issue_ids' => $openIssues->modelKeys(),
                ]],
            );

            foreach ($openIssues as $issue) {
                $this->notifier->equipmentIssueStatusChanged($issue, $actor);
            }

            return $equipmentItem->fresh(['category', 'currentLocation']) ?? $equipmentItem;
        }, attempts: 3);
    }

    /**
     * Roll forward, once each, the plans of the resolved preventive work orders.
     *
     * @param  Collection<int, EquipmentIssue>  $resolvedIssues
     */
    private function rollPlansForward(Collection $resolvedIssues): void
    {
        $planIds = $resolvedIssues
            ->filter(fn (EquipmentIssue $issue): bool => $issue->type === EquipmentIssueType::Preventive && $issue->maintenance_plan_id !== null)
            ->map(fn (EquipmentIssue $issue): int => (int) $issue->maintenance_plan_id)
            ->unique()
            ->values()
            ->all();

        if ($planIds === []) {
            return;
        }

        MaintenancePlan::query()
            ->whereKey($planIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(fn (MaintenancePlan $plan): MaintenancePlan => $this->rollPlanForward->handle($plan));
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
