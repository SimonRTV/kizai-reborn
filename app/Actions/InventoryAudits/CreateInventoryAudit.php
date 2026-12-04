<?php

namespace App\Actions\InventoryAudits;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\InventoryAuditStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\InventoryAudit;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Start a physical inventory by freezing the list of equipment expected at a location.
 *
 * Only one inventory may be in progress per location: the location row is locked while checking.
 */
class CreateInventoryAudit
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    /**
     * @param  array{name: string, location_id: int}  $data
     */
    public function handle(Station $station, User $actor, array $data): InventoryAudit
    {
        return DB::transaction(function () use ($station, $actor, $data): InventoryAudit {
            $station->locations()->whereKey($data['location_id'])->lockForUpdate()->firstOrFail();

            $alreadyInProgress = $station->inventoryAudits()
                ->where('location_id', $data['location_id'])
                ->where('status', InventoryAuditStatus::InProgress)
                ->exists();

            if ($alreadyInProgress) {
                throw ValidationException::withMessages([
                    'location_id' => 'Un inventaire est déjà en cours pour cet emplacement. Terminez-le ou annulez-le avant d’en démarrer un autre.',
                ]);
            }

            $equipment = $station->equipmentItems()
                ->where('current_location_id', $data['location_id'])
                ->whereIn('lifecycle_status', [EquipmentLifecycleStatus::Active, EquipmentLifecycleStatus::Maintenance])
                ->where('custody_status', '!=', EquipmentCustodyStatus::CheckedOut)
                ->lockForUpdate()
                ->get();

            $audit = $station->inventoryAudits()->create([
                'location_id' => $data['location_id'],
                'created_by_id' => $actor->id,
                'name' => $data['name'],
                'started_at' => now(),
            ]);

            foreach ($equipment as $item) {
                $audit->items()->create([
                    'equipment_item_id' => $item->id,
                    'expected_location_id' => $data['location_id'],
                ]);
            }

            $this->ledger->handle(
                $station,
                $actor,
                LedgerEventType::InventoryAuditStarted,
                "Inventaire démarré : {$audit->name}",
                $equipment->map(fn (EquipmentItem $item): array => ['equipment_item_id' => $item->id])->values()->all(),
                ['payload' => [
                    'inventory_audit_id' => $audit->id,
                    'location_id' => $audit->location_id,
                    'expected_count' => $equipment->count(),
                ]],
            );

            return $audit->fresh(['location', 'items.equipmentItem']) ?? $audit;
        });
    }
}
