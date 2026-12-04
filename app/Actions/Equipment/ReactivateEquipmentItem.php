<?php

namespace App\Actions\Equipment;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Put a retired equipment item back into service (undo of a retirement); the item is reloaded and locked first.
 *
 * Its former kit membership is not restored: the item comes back as an individual element. An item
 * retired as unusable or missing (issue resolution) must get a usable condition first, otherwise it
 * would become bookable while out of order.
 */
class ReactivateEquipmentItem
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(EquipmentItem $equipmentItem, User $actor): EquipmentItem
    {
        return DB::transaction(function () use ($equipmentItem, $actor): EquipmentItem {
            $equipmentItem = EquipmentItem::query()->lockForUpdate()->findOrFail($equipmentItem->id);

            if ($equipmentItem->lifecycle_status !== EquipmentLifecycleStatus::Retired) {
                throw ValidationException::withMessages([
                    'equipment' => 'Seul un matériel retiré du service peut être réactivé.',
                ]);
            }

            if (in_array($equipmentItem->condition, [EquipmentCondition::Unusable, EquipmentCondition::Missing], true)) {
                throw ValidationException::withMessages([
                    'equipment' => 'Ce matériel est marqué inutilisable ou manquant : corrigez d’abord son état (« Modifier ») avant de le réactiver.',
                ]);
            }

            $before = $equipmentItem->only(['lifecycle_status', 'retired_at']);
            $equipmentItem->update([
                'lifecycle_status' => EquipmentLifecycleStatus::Active,
                'retired_at' => null,
            ]);
            $this->ledger->handle(
                $equipmentItem->station,
                $actor,
                LedgerEventType::EquipmentReturnedToService,
                "Matériel réactivé : {$equipmentItem->asset_tag}",
                [[
                    'equipment_item_id' => $equipmentItem->id,
                    'before' => $before,
                    'after' => $equipmentItem->fresh()?->only(['lifecycle_status', 'retired_at']),
                ]],
                ['payload' => ['reactivated' => true]],
            );

            return $equipmentItem->fresh(['category', 'currentLocation']) ?? $equipmentItem;
        }, attempts: 3);
    }
}
