<?php

namespace App\Actions\InventoryAudits;

use App\Actions\Equipment\EquipmentScanResolver;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\InventoryAuditResult;
use App\Enums\InventoryAuditStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Record one scanned code during an inventory: present, moved (found here but expected
 * elsewhere) or unknown. Scans never change the recorded location of equipment in service.
 *
 * Scanning equipment that was declared missing proves it exists: its missing-type issues are resolved
 * right away and it is recorded at the audited location (unless it is still out on a reservation), so
 * cancelling the inventory never leaves it without a location. It goes back into service and is exposed
 * on the returned audit as the `reactivatedEquipment` relation, unless it cannot be used: equipment whose
 * maintenance was started on an open issue, or whose condition is unusable, goes to maintenance instead
 * (an unusable item without any open incident gets a maintenance work order to check it).
 */
class ScanInventoryAudit
{
    public function __construct(
        private EquipmentScanResolver $scanResolver,
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
    ) {}

    public function handle(InventoryAudit $inventoryAudit, User $actor, string $code): InventoryAudit
    {
        return DB::transaction(function () use ($inventoryAudit, $actor, $code): InventoryAudit {
            $inventoryAudit = InventoryAudit::query()->lockForUpdate()->findOrFail($inventoryAudit->id);

            if ($inventoryAudit->status !== InventoryAuditStatus::InProgress) {
                throw ValidationException::withMessages(['inventory_audit' => $inventoryAudit->closedMessage()]);
            }

            $inventoryAudit->load('station');

            try {
                $scan = $this->scanResolver->resolve($inventoryAudit->station, $code);
            } catch (ValidationException) {
                return $this->recordUnknownCode($inventoryAudit, $actor, $code);
            }

            $ledgerItems = [];
            $reactivated = new Collection;

            foreach ($scan['equipment'] as $equipment) {
                $auditItem = $inventoryAudit->items()
                    ->where('equipment_item_id', $equipment->id)
                    ->lockForUpdate()
                    ->first();
                $expected = $auditItem !== null && $auditItem->expected;

                if ($auditItem === null) {
                    $auditItem = $inventoryAudit->items()->create([
                        'equipment_item_id' => $equipment->id,
                        'expected_location_id' => $equipment->current_location_id,
                        'expected' => false,
                    ]);
                }

                $auditItem->update([
                    'observed_location_id' => $inventoryAudit->location_id,
                    'scanned_by_id' => $actor->id,
                    'result' => $expected ? InventoryAuditResult::Present : InventoryAuditResult::Moved,
                    'raw_code' => $code,
                    'scanned_at' => now(),
                ]);

                $ledgerItems[] = ['equipment_item_id' => $equipment->id];

                if ($equipment->lifecycle_status === EquipmentLifecycleStatus::Missing) {
                    $found = $this->reactivateFoundEquipment($inventoryAudit, $equipment, $actor);

                    if ($found !== null) {
                        $reactivated->push($found);
                    }
                }
            }

            $this->ledger->handle(
                $inventoryAudit->station,
                $actor,
                LedgerEventType::InventoryAuditScanRecorded,
                "Scan d’inventaire : {$scan['label']}",
                $ledgerItems,
                ['payload' => ['inventory_audit_id' => $inventoryAudit->id, 'code' => $code]],
            );

            return $this->freshAudit($inventoryAudit)->setRelation('reactivatedEquipment', $reactivated);
        });
    }

    /**
     * Unknown codes are kept once per raw code as evidence; every scan is still ledgered.
     */
    private function recordUnknownCode(InventoryAudit $inventoryAudit, User $actor, string $code): InventoryAudit
    {
        $known = $inventoryAudit->items()
            ->whereNull('equipment_item_id')
            ->where('raw_code', $code)
            ->lockForUpdate()
            ->exists();

        if (! $known) {
            $inventoryAudit->items()->create([
                'expected' => false,
                'result' => InventoryAuditResult::Unknown,
                'observed_location_id' => $inventoryAudit->location_id,
                'scanned_by_id' => $actor->id,
                'raw_code' => $code,
                'scanned_at' => now(),
            ]);
        }

        $this->ledger->handle(
            $inventoryAudit->station,
            $actor,
            LedgerEventType::InventoryAuditScanRecorded,
            "Code inconnu relevé pendant {$inventoryAudit->name}",
            context: ['payload' => [
                'inventory_audit_id' => $inventoryAudit->id,
                'code' => $code,
                'result' => InventoryAuditResult::Unknown->value,
            ]],
        );

        return $this->freshAudit($inventoryAudit)->setRelation('reactivatedEquipment', new Collection);
    }

    /**
     * Missing equipment seen during an inventory is found again and its missing-type issues are resolved.
     *
     * A condition recorded as "missing" cannot describe equipment that was found: it falls back to
     * "worn" until someone records the real condition. Returns the equipment only when it went back into service.
     */
    private function reactivateFoundEquipment(InventoryAudit $inventoryAudit, EquipmentItem $equipment, User $actor): ?EquipmentItem
    {
        $equipment = EquipmentItem::query()->lockForUpdate()->findOrFail($equipment->id);

        if ($equipment->lifecycle_status !== EquipmentLifecycleStatus::Missing) {
            return null;
        }

        $before = $this->equipmentState($equipment);
        $maintenanceStarted = $equipment->issues()
            ->where('status', EquipmentIssueStatus::Open)
            ->whereNotNull('maintenance_started_at')
            ->exists();
        $backInService = ! $maintenanceStarted && $equipment->condition !== EquipmentCondition::Unusable;
        $needsCheckIssue = ! $backInService && $equipment->issues()
            ->holdingEquipmentOutOfService()
            ->where('type', '!=', EquipmentIssueType::Missing)
            ->doesntExist();
        $equipment->update([
            'lifecycle_status' => $backInService ? EquipmentLifecycleStatus::Active : EquipmentLifecycleStatus::Maintenance,
            'condition' => $equipment->condition === EquipmentCondition::Missing ? EquipmentCondition::Worn : $equipment->condition,
            'current_location_id' => $equipment->custody_status === EquipmentCustodyStatus::CheckedOut
                ? $equipment->current_location_id
                : $inventoryAudit->location_id,
        ]);

        $missingIssues = $equipment->issues()
            ->where('status', EquipmentIssueStatus::Open)
            ->where('type', EquipmentIssueType::Missing)
            ->lockForUpdate()
            ->get();
        $resolutionNotes = "Retrouvé lors de l’inventaire « {$inventoryAudit->name} ».";
        $checkIssue = ! $needsCheckIssue ? null : $equipment->issues()->create([
            'station_id' => $equipment->station_id,
            'opened_by_id' => $actor->id,
            'type' => EquipmentIssueType::Maintenance,
            'description' => "{$resolutionNotes} Son état est inutilisable : contrôlez-le avant de le remettre en service.",
            'opened_at' => now(),
            'maintenance_started_at' => now(),
        ]);

        foreach ($missingIssues as $issue) {
            $issue->update([
                'status' => EquipmentIssueStatus::Resolved,
                'resolved_by_id' => $actor->id,
                'resolution_notes' => $resolutionNotes,
                'resolved_at' => now(),
            ]);
        }

        $this->ledger->handle(
            $inventoryAudit->station,
            $actor,
            $backInService ? LedgerEventType::EquipmentReturnedToService : LedgerEventType::IssueOpened,
            $backInService
                ? "Matériel manquant retrouvé : {$equipment->asset_tag}"
                : "Matériel manquant retrouvé, mis en maintenance : {$equipment->asset_tag}",
            [[
                'equipment_item_id' => $equipment->id,
                'before' => $before,
                'after' => $this->equipmentState($equipment->refresh()),
            ]],
            ['payload' => [
                'inventory_audit_id' => $inventoryAudit->id,
                'notes' => $resolutionNotes,
                'resolved_issue_ids' => $missingIssues->modelKeys(),
                ...($checkIssue === null ? [] : ['issue_id' => $checkIssue->id]),
            ]],
        );

        foreach ($missingIssues as $issue) {
            $this->notifier->equipmentIssueStatusChanged($issue, $actor);
        }

        if ($checkIssue !== null) {
            $this->notifier->equipmentIssueOpened($checkIssue, $actor);
        }

        return $backInService ? $equipment : null;
    }

    /**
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

    private function freshAudit(InventoryAudit $inventoryAudit): InventoryAudit
    {
        return $inventoryAudit->fresh(['location', 'items.equipmentItem.currentLocation', 'items.scannedBy']) ?? $inventoryAudit;
    }
}
