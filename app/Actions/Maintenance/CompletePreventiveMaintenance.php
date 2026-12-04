<?php

namespace App\Actions\Maintenance;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Marquer comme fait": close a preventive work order whose equipment never left service.
 *
 * The equipment state is not touched (a quick check, a cleaning, a service done between two loans), the
 * final vendor and cost are kept and the plan is rolled forward. Equipment that was taken out of service
 * for the work goes back through "Remettre en service" instead.
 */
class CompletePreventiveMaintenance
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private RollMaintenancePlanForward $rollPlanForward,
    ) {}

    /**
     * @param  array{resolution_notes: string|null, vendor: string|null, cost_cents: int|null}  $data
     */
    public function handle(EquipmentIssue $issue, User $actor, array $data): EquipmentIssue
    {
        return DB::transaction(function () use ($issue, $actor, $data): EquipmentIssue {
            $issue = EquipmentIssue::query()->lockForUpdate()->findOrFail($issue->id);

            if ($issue->status === EquipmentIssueStatus::Resolved) {
                throw ValidationException::withMessages(['issue' => 'Cet entretien est déjà marqué comme fait.']);
            }

            if ($issue->type !== EquipmentIssueType::Preventive) {
                throw ValidationException::withMessages(['issue' => 'Seul un entretien préventif peut être marqué comme fait : résolvez cet incident depuis la file des incidents.']);
            }

            $equipment = $issue->equipmentItem()->lockForUpdate()->firstOrFail();

            if (in_array($equipment->lifecycle_status, [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing], true)) {
                throw ValidationException::withMessages(['issue' => 'Ce matériel est hors service : remettez-le en service pour clôturer son entretien.']);
            }

            $notes = $data['resolution_notes'] === null || trim($data['resolution_notes']) === ''
                ? 'Entretien effectué.'
                : trim($data['resolution_notes']);

            $issue->update([
                'status' => EquipmentIssueStatus::Resolved,
                'resolved_by_id' => $actor->id,
                'resolution_notes' => $notes,
                'resolved_at' => now(),
                'vendor' => $data['vendor'] ?? $issue->vendor,
                'cost_cents' => $data['cost_cents'] ?? $issue->cost_cents,
            ]);

            if ($issue->maintenancePlan !== null) {
                $this->rollPlanForward->handle($issue->maintenancePlan);
            }

            $state = [
                'condition' => $equipment->condition->value,
                'lifecycle_status' => $equipment->lifecycle_status->value,
                'custody_status' => $equipment->custody_status->value,
                'current_location_id' => $equipment->current_location_id,
            ];

            $this->ledger->handle(
                $issue->station,
                $actor,
                LedgerEventType::IssueResolved,
                "Entretien effectué pour {$equipment->asset_tag}",
                [['equipment_item_id' => $equipment->id, 'before' => $state, 'after' => $state]],
                ['payload' => array_filter([
                    'resolution_notes' => $notes,
                    'vendor' => $issue->vendor,
                    'cost_cents' => $issue->cost_cents,
                    'plan_id' => $issue->maintenance_plan_id,
                ], fn (mixed $value): bool => $value !== null)],
            );

            return $issue;
        }, attempts: 3);
    }
}
