<?php

namespace App\Actions\Kits;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\LedgerEntry;
use App\Models\LedgerEntryItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bring an archived kit back with the members it had when it was archived.
 *
 * Members that were retired or moved to another kit in the meantime are left out: the kit comes
 * back with the elements that are still free, and can be completed from its form.
 */
class RestoreKit
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(Kit $kit, User $actor): Kit
    {
        return DB::transaction(function () use ($kit, $actor): Kit {
            $kit = Kit::query()->lockForUpdate()->findOrFail($kit->id);

            if ($kit->archived_at === null) {
                throw ValidationException::withMessages(['kit' => 'Ce kit n’est pas archivé.']);
            }

            if ($kit->vehicle()->whereNotNull('archived_at')->exists()) {
                throw ValidationException::withMessages([
                    'kit' => 'Ce kit est la dotation fixe d’un véhicule archivé : restaurez le véhicule pour le reprendre.',
                ]);
            }

            $memberIds = $this->restorableMemberIds($kit);
            $kit->update(['archived_at' => null]);
            $kit->equipmentItems()->sync($memberIds->all());

            $this->ledger->handle(
                $kit->station,
                $actor,
                LedgerEventType::KitUpdated,
                "Kit restauré : {$kit->name}",
                $memberIds->map(fn (string $id): array => [
                    'equipment_item_id' => $id,
                    'before' => ['kit_id' => null],
                    'after' => ['kit_id' => $kit->id],
                ])->all(),
                ['kit_id' => $kit->id],
            );

            return $kit->fresh(['homeLocation', 'equipmentItems']) ?? $kit;
        });
    }

    /**
     * Members recorded by the archive ledger entry that are still in service and in no other kit.
     *
     * An archived kit is frozen, so its latest "kit updated" entry is always the archive itself.
     *
     * @return Collection<int, string>
     */
    private function restorableMemberIds(Kit $kit): Collection
    {
        $archiveEntry = LedgerEntry::query()
            ->where('station_id', $kit->station_id)
            ->where('kit_id', $kit->id)
            ->where('event_type', LedgerEventType::KitUpdated)
            ->latest('sequence')
            ->first();

        if ($archiveEntry === null) {
            return collect();
        }

        $formerMemberIds = $archiveEntry->items
            ->filter(fn (LedgerEntryItem $item): bool => ($item->before_state['kit_id'] ?? null) === $kit->id
                && ($item->after_state['kit_id'] ?? null) === null)
            ->pluck('equipment_item_id')
            ->filter()
            ->values();

        return EquipmentItem::query()
            ->where('station_id', $kit->station_id)
            ->whereIn('id', $formerMemberIds)
            ->where('lifecycle_status', '!=', EquipmentLifecycleStatus::Retired)
            ->whereDoesntHave('kits', fn (Builder $query) => $query->where('kits.id', '!=', $kit->id))
            ->orderBy('asset_tag')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values();
    }
}
