<?php

namespace App\Actions\Maintenance;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\MaintenancePlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Delete a preventive plan together with the work orders nobody started.
 *
 * Open preventive issues of the plan are closed when their equipment is still in service; the ones whose
 * equipment was taken out of service stay open (without their plan) until it is put back into service.
 * Resolved issues keep the history of the work done.
 */
class DeleteMaintenancePlan
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(MaintenancePlan $plan, User $actor): void
    {
        DB::transaction(function () use ($plan, $actor): void {
            $plan = MaintenancePlan::query()->lockForUpdate()->findOrFail($plan->id);

            $pending = $plan->issues()
                ->where('type', EquipmentIssueType::Preventive)
                ->where('status', EquipmentIssueStatus::Open)
                ->whereHas('equipmentItem', fn ($query) => $query->whereNotIn('lifecycle_status', [
                    EquipmentLifecycleStatus::Maintenance,
                    EquipmentLifecycleStatus::Missing,
                ]))
                ->with('equipmentItem')
                ->lockForUpdate()
                ->get();

            if ($pending->isNotEmpty()) {
                $notes = "Plan d’entretien « {$plan->name} » supprimé.";

                EquipmentIssue::query()->whereKey($pending->modelKeys())->update([
                    'status' => EquipmentIssueStatus::Resolved,
                    'resolved_by_id' => $actor->id,
                    'resolution_notes' => $notes,
                    'resolved_at' => now(),
                ]);

                $this->ledger->handle(
                    $plan->station,
                    $actor,
                    LedgerEventType::IssueResolved,
                    "Entretien annulé : plan « {$plan->name} » supprimé",
                    $pending->map(function (EquipmentIssue $issue): array {
                        $state = [
                            'condition' => $issue->equipmentItem->condition->value,
                            'lifecycle_status' => $issue->equipmentItem->lifecycle_status->value,
                            'custody_status' => $issue->equipmentItem->custody_status->value,
                            'current_location_id' => $issue->equipmentItem->current_location_id,
                        ];

                        return ['equipment_item_id' => $issue->equipment_item_id, 'before' => $state, 'after' => $state];
                    })->unique('equipment_item_id')->values()->all(),
                    ['payload' => ['resolution_notes' => $notes, 'plan_id' => $plan->id, 'plan_deleted' => true]],
                );
            }

            $plan->delete();
        });
    }
}
