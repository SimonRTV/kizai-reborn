<?php

namespace App\Actions\Kits;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\LedgerEventType;
use App\Models\Kit;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Archive a kit and free its members for other kits; the image and the history are kept.
 */
class ArchiveKit
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(Kit $kit, User $actor): Kit
    {
        return DB::transaction(function () use ($kit, $actor): Kit {
            $kit = Kit::query()->lockForUpdate()->findOrFail($kit->id);

            if ($kit->archived_at !== null) {
                throw ValidationException::withMessages(['kit' => 'Ce kit est déjà archivé.']);
            }

            if ($kit->vehicle()->whereNull('archived_at')->exists()) {
                throw ValidationException::withMessages([
                    'kit' => 'Ce kit est la dotation fixe d’un véhicule : il ne peut pas être archivé séparément.',
                ]);
            }

            /** @var Collection<int, string> $itemIds */
            $itemIds = $kit->equipmentItems()->pluck('equipment_items.id');
            $kit->update(['archived_at' => now()]);
            $kit->equipmentItems()->detach();

            $this->ledger->handle(
                $kit->station,
                $actor,
                LedgerEventType::KitUpdated,
                "Kit archivé : {$kit->name}",
                $itemIds->map(fn (string $id): array => [
                    'equipment_item_id' => $id,
                    'before' => ['kit_id' => $kit->id],
                    'after' => ['kit_id' => null],
                ])->all(),
                ['kit_id' => $kit->id],
            );

            return $kit;
        });
    }
}
