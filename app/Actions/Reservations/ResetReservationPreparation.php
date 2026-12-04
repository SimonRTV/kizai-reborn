<?php

namespace App\Actions\Reservations;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clear the packing progress of the still-reserved lines of a reservation (ledgered).
 */
class ResetReservationPreparation
{
    public function __construct(private RecordLedgerEntry $ledger) {}

    public function handle(Reservation $reservation, User $actor): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            $reservation->load('station');
            $preparedItems = $reservation->items()
                ->where('status', ReservationItemStatus::Reserved)
                ->whereNotNull('prepared_at')
                ->lockForUpdate()
                ->get();

            if ($preparedItems->isEmpty()) {
                throw ValidationException::withMessages(['reservation' => 'Aucun élément préparé à réinitialiser.']);
            }

            foreach ($preparedItems as $reservationItem) {
                $reservationItem->update(['prepared_at' => null, 'prepared_by_id' => null]);
            }

            $this->ledger->handle(
                $reservation->station,
                $actor,
                LedgerEventType::ReservationPreparationUpdated,
                "Préparation réinitialisée : {$reservation->title}",
                $preparedItems->map(fn ($item): array => ['equipment_item_id' => $item->equipment_item_id])->all(),
                ['reservation_id' => $reservation->id, 'payload' => ['prepared' => false]],
            );

            return $reservation->fresh(['items.equipmentItem.currentLocation', 'items.preparedBy']) ?? $reservation;
        });
    }
}
