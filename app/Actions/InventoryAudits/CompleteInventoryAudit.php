<?php

namespace App\Actions\InventoryAudits;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\InventoryAuditResult;
use App\Enums\InventoryAuditStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Close an inventory: unscanned expected items become missing, and only the explicitly
 * selected corrections (move here / declare missing) change the equipment projection.
 *
 * Equipment declared missing gets an open missing-type issue (managers are notified like for any
 * other issue), so it shows up in the issue queue and can be put back into service later.
 */
class CompleteInventoryAudit
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
    ) {}

    /**
     * @param  array{move_equipment_item_ids: array<int, string>, missing_equipment_item_ids: array<int, string>}  $data
     */
    public function handle(InventoryAudit $inventoryAudit, User $actor, array $data): InventoryAudit
    {
        return DB::transaction(function () use ($inventoryAudit, $actor, $data): InventoryAudit {
            $inventoryAudit = InventoryAudit::query()->lockForUpdate()->findOrFail($inventoryAudit->id);

            if ($inventoryAudit->status !== InventoryAuditStatus::InProgress) {
                throw ValidationException::withMessages(['inventory_audit' => $inventoryAudit->closedMessage()]);
            }

            $inventoryAudit->load(['station', 'location']);
            $inventoryAudit->items()
                ->where('result', InventoryAuditResult::Pending)
                ->update(['result' => InventoryAuditResult::Missing]);

            $auditItems = $inventoryAudit->items()
                ->whereNotNull('equipment_item_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('equipment_item_id');
            $moveIds = collect($data['move_equipment_item_ids'])->unique()->values();
            $missingIds = collect($data['missing_equipment_item_ids'])->unique()->values();

            if ($moveIds->intersect($missingIds)->isNotEmpty()) {
                throw ValidationException::withMessages(['inventory_audit' => 'Un même matériel ne peut pas être déplacé et déclaré manquant.']);
            }

            foreach ($moveIds as $equipmentId) {
                if ($auditItems->get($equipmentId)?->result !== InventoryAuditResult::Moved) {
                    throw ValidationException::withMessages(['move_equipment_item_ids' => 'Seuls les matériels trouvés hors emplacement peuvent être déplacés.']);
                }
            }

            foreach ($missingIds as $equipmentId) {
                if ($auditItems->get($equipmentId)?->result !== InventoryAuditResult::Missing) {
                    throw ValidationException::withMessages(['missing_equipment_item_ids' => 'Seuls les matériels non retrouvés peuvent être déclarés manquants.']);
                }
            }

            $equipment = EquipmentItem::query()
                ->whereIn('id', $moveIds->merge($missingIds)->all())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $ledgerItems = [];
            $openedIssues = [];

            foreach ($moveIds as $equipmentId) {
                $item = $this->reconciliable($equipment->get($equipmentId));
                $before = $this->equipmentState($item);
                $item->update(['current_location_id' => $inventoryAudit->location_id]);
                $ledgerItems[] = ['equipment_item_id' => $item->id, 'before' => $before, 'after' => $this->equipmentState($item->refresh())];
            }

            foreach ($missingIds as $equipmentId) {
                $item = $this->reconciliable($equipment->get($equipmentId));
                $before = $this->equipmentState($item);
                $item->update(['current_location_id' => null, 'lifecycle_status' => EquipmentLifecycleStatus::Missing]);
                $ledgerItems[] = ['equipment_item_id' => $item->id, 'before' => $before, 'after' => $this->equipmentState($item->refresh())];

                $issue = $this->openMissingIssue($inventoryAudit, $item, $actor);

                if ($issue !== null) {
                    $openedIssues[] = $issue;
                }
            }

            $inventoryAudit->update([
                'status' => InventoryAuditStatus::Completed,
                'completed_by_id' => $actor->id,
                'completed_at' => now(),
            ]);

            /** @var array<string, int> $counts */
            $counts = $inventoryAudit->items()
                ->toBase()
                ->selectRaw('result, count(*) as aggregate')
                ->groupBy('result')
                ->pluck('aggregate', 'result')
                ->map(fn (mixed $count): int => (int) $count)
                ->all();

            $this->ledger->handle(
                $inventoryAudit->station,
                $actor,
                LedgerEventType::InventoryAuditCompleted,
                "Inventaire terminé : {$inventoryAudit->name}",
                $ledgerItems,
                ['payload' => [
                    'inventory_audit_id' => $inventoryAudit->id,
                    'location_id' => $inventoryAudit->location_id,
                    'counts' => $counts,
                    'moved_equipment_item_ids' => $moveIds->all(),
                    'missing_equipment_item_ids' => $missingIds->all(),
                    'opened_issue_ids' => array_map(fn (EquipmentIssue $issue): int => $issue->id, $openedIssues),
                ]],
            );

            foreach ($openedIssues as $issue) {
                $this->notifier->equipmentIssueOpened($issue, $actor);
            }

            return $inventoryAudit->fresh(['location', 'items.equipmentItem.currentLocation', 'items.scannedBy']) ?? $inventoryAudit;
        });
    }

    /**
     * Open the missing-type issue of an item declared missing, unless one is already open.
     */
    private function openMissingIssue(InventoryAudit $inventoryAudit, EquipmentItem $item, User $actor): ?EquipmentIssue
    {
        $alreadyOpen = $item->issues()
            ->where('status', EquipmentIssueStatus::Open)
            ->where('type', EquipmentIssueType::Missing)
            ->exists();

        if ($alreadyOpen) {
            return null;
        }

        return $item->issues()->create([
            'station_id' => $inventoryAudit->station_id,
            'opened_by_id' => $actor->id,
            'type' => EquipmentIssueType::Missing,
            'description' => "Non retrouvé lors de l’inventaire « {$inventoryAudit->name} » ({$inventoryAudit->location->name}).",
            'opened_at' => now(),
        ]);
    }

    private function reconciliable(?EquipmentItem $equipment): EquipmentItem
    {
        if ($equipment === null) {
            throw ValidationException::withMessages(['inventory_audit' => 'Un matériel à rapprocher est introuvable.']);
        }

        if ($equipment->custody_status === EquipmentCustodyStatus::CheckedOut) {
            throw ValidationException::withMessages(['inventory_audit' => "Le matériel {$equipment->asset_tag} est actuellement sorti et ne peut pas être rapproché."]);
        }

        return $equipment;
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
}
