<?php

namespace App\Actions\Maintenance;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\MaintenancePlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mark a due plan that has no open work order as done: its schedule moves forward.
 *
 * A plan with open preventive issues is completed through them, one item at a time. The confirmation is
 * recorded: for a plan on one item, a preventive work order is opened and resolved at once (so it shows in
 * the maintenance history of the item), and every completion writes a ledger entry with its actor.
 */
class CompleteMaintenancePlan
{
    public function __construct(
        private RollMaintenancePlanForward $rollForward,
        private RecordLedgerEntry $ledger,
    ) {}

    public function handle(MaintenancePlan $plan, User $actor): MaintenancePlan
    {
        return DB::transaction(function () use ($plan, $actor): MaintenancePlan {
            $plan = MaintenancePlan::query()->lockForUpdate()->findOrFail($plan->id);

            $hasOpenWorkOrders = $plan->issues()
                ->where('type', EquipmentIssueType::Preventive)
                ->where('status', EquipmentIssueStatus::Open)
                ->exists();

            if ($hasOpenWorkOrders) {
                throw ValidationException::withMessages([
                    'plan' => 'Des entretiens sont ouverts pour ce plan : marquez-les comme faits un par un.',
                ]);
            }

            $plan->loadMissing(['station', 'equipmentItem']);
            $previousDueOn = $plan->next_due_on?->toDateString();
            $notes = 'Entretien marqué comme fait depuis le plan.';
            $equipment = $plan->equipmentItem;
            $issue = $equipment === null ? null : EquipmentIssue::query()->create([
                'station_id' => $plan->station_id,
                'equipment_item_id' => $equipment->id,
                'maintenance_plan_id' => $plan->id,
                'opened_by_id' => $actor->id,
                'resolved_by_id' => $actor->id,
                'type' => EquipmentIssueType::Preventive,
                'status' => EquipmentIssueStatus::Resolved,
                'description' => $plan->name,
                'resolution_notes' => $notes,
                'opened_at' => now(),
                'resolved_at' => now(),
                'scheduled_for' => $previousDueOn,
            ]);

            $plan = $this->rollForward->handle($plan);
            $state = $equipment === null ? null : [
                'condition' => $equipment->condition->value,
                'lifecycle_status' => $equipment->lifecycle_status->value,
                'custody_status' => $equipment->custody_status->value,
                'current_location_id' => $equipment->current_location_id,
            ];

            $this->ledger->handle(
                $plan->station,
                $actor,
                LedgerEventType::IssueResolved,
                $equipment === null
                    ? "Entretien « {$plan->name} » marqué comme fait"
                    : "Entretien « {$plan->name} » marqué comme fait pour {$equipment->asset_tag}",
                $equipment === null ? [] : [['equipment_item_id' => $equipment->id, 'before' => $state, 'after' => $state]],
                ['payload' => array_filter([
                    'resolution_notes' => $notes,
                    'plan_id' => $plan->id,
                    'issue_id' => $issue?->id,
                    'previous_due_on' => $previousDueOn,
                    'next_due_on' => $plan->next_due_on?->toDateString(),
                    'odometer_km' => $equipment === null ? null : $plan->equipmentItem?->vehicle?->odometer_km,
                ], fn (mixed $value): bool => $value !== null)],
            );

            return $plan;
        });
    }
}
