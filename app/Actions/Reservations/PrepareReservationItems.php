<?php

namespace App\Actions\Reservations;

use App\Actions\Equipment\EquipmentScanResolver;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mark the reserved lines matching a scanned equipment or kit code as prepared (idempotent).
 */
class PrepareReservationItems
{
    public function __construct(
        private EquipmentScanResolver $scanResolver,
        private RecordLedgerEntry $ledger,
    ) {}

    public function handle(Reservation $reservation, User $actor, string $code): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $code): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if (! in_array($reservation->status, [ReservationStatus::Approved, ReservationStatus::CheckedOut], true)) {
                throw ValidationException::withMessages(['reservation' => 'Seules les réservations approuvées peuvent être préparées.']);
            }

            $reservation->load('station');
            $scan = $this->scanResolver->resolve($reservation->station, $code);
            $scannedIds = $scan['equipment']->pluck('id');
            $reservationItems = $reservation->items()
                ->whereIn('equipment_item_id', $scannedIds)
                ->where('status', ReservationItemStatus::Reserved)
                ->lockForUpdate()
                ->get();

            if ($reservationItems->count() !== $scannedIds->unique()->count()) {
                throw ValidationException::withMessages(['code' => "{$scan['label']} ne correspond pas entièrement au matériel restant à préparer."]);
            }

            $equipment = EquipmentItem::query()
                ->whereIn('id', $scannedIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($reservationItems as $reservationItem) {
                $item = $equipment->get($reservationItem->equipment_item_id);

                if ($item === null) {
                    throw ValidationException::withMessages(['code' => "Le matériel {$reservationItem->equipment_item_id} n’est plus disponible pour la préparation."]);
                }

                if ($item->lifecycle_status !== EquipmentLifecycleStatus::Active
                    || $item->custody_status !== EquipmentCustodyStatus::Available) {
                    throw ValidationException::withMessages(['code' => "Le matériel {$item->asset_tag} n’est plus disponible pour la préparation."]);
                }
            }

            $newlyPrepared = $reservationItems->whereNull('prepared_at');

            if ($newlyPrepared->isEmpty()) {
                return $reservation->fresh(['items.equipmentItem.currentLocation', 'items.preparedBy']) ?? $reservation;
            }

            foreach ($newlyPrepared as $reservationItem) {
                $reservationItem->update(['prepared_at' => now(), 'prepared_by_id' => $actor->id]);
            }

            $this->ledger->handle(
                $reservation->station,
                $actor,
                LedgerEventType::ReservationPreparationUpdated,
                "Préparation enregistrée : {$scan['label']}",
                $newlyPrepared->map(fn ($item): array => ['equipment_item_id' => $item->equipment_item_id])->values()->all(),
                ['reservation_id' => $reservation->id, 'payload' => ['code' => $code, 'prepared' => true]],
            );

            return $reservation->fresh(['items.equipmentItem.currentLocation', 'items.preparedBy']) ?? $reservation;
        });
    }
}
