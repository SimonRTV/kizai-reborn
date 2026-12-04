<?php

namespace App\Actions\InventoryAudits;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\InventoryAuditStatus;
use App\Enums\LedgerEventType;
use App\Models\InventoryAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Abandon an inventory started by mistake: nothing is reconciled and unscanned items are not marked missing.
 */
class CancelInventoryAudit
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(InventoryAudit $inventoryAudit, User $actor): InventoryAudit
    {
        return DB::transaction(function () use ($inventoryAudit, $actor): InventoryAudit {
            $inventoryAudit = InventoryAudit::query()->lockForUpdate()->findOrFail($inventoryAudit->id);

            if ($inventoryAudit->status !== InventoryAuditStatus::InProgress) {
                throw ValidationException::withMessages(['inventory_audit' => $inventoryAudit->closedMessage()]);
            }

            $inventoryAudit->update([
                'status' => InventoryAuditStatus::Cancelled,
                'completed_by_id' => $actor->id,
                'completed_at' => now(),
            ]);

            $this->ledger->handle(
                $inventoryAudit->station,
                $actor,
                LedgerEventType::InventoryAuditCancelled,
                "Inventaire annulé : {$inventoryAudit->name}",
                context: ['payload' => [
                    'inventory_audit_id' => $inventoryAudit->id,
                    'location_id' => $inventoryAudit->location_id,
                ]],
            );

            return $inventoryAudit->fresh(['location']) ?? $inventoryAudit;
        });
    }
}
