<?php

namespace App\Actions\Productions;

use App\Enums\ReservationStatus;
use App\Models\Production;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Archive a production: it becomes read-only and is no longer offered for new reservations.
 *
 * A production with reservations that are still open (requested, approved or with equipment out)
 * cannot be archived: close or cancel them first, so nothing is still planned for a hidden production.
 */
class ArchiveProduction
{
    public function handle(Production $production): Production
    {
        return DB::transaction(function () use ($production): Production {
            $production = Production::query()->lockForUpdate()->findOrFail($production->id);

            if ($production->archived_at !== null) {
                return $production;
            }

            $openStatuses = array_filter(ReservationStatus::cases(), fn (ReservationStatus $status): bool => $status->isBlocking());

            if ($production->reservations()->whereIn('status', $openStatuses)->exists()) {
                throw ValidationException::withMessages([
                    'production' => 'Cette production a encore des réservations en cours : terminez-les ou annulez-les avant de l’archiver.',
                ]);
            }

            $production->update(['archived_at' => now()]);

            return $production;
        });
    }
}
