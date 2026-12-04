<?php

namespace App\Actions\Reservations;

use App\Actions\Ledger\RecordLedgerEntry;
use App\Actions\Notifications\ImportantEventNotifier;
use App\Enums\LedgerEventType;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reject a requested reservation with a reason (terminal ledger event + participant notification).
 */
class RejectReservation
{
    public function __construct(
        private RecordLedgerEntry $ledger,
        private ImportantEventNotifier $notifier,
    ) {}

    public function handle(Reservation $reservation, User $actor, string $reason): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $reason): Reservation {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if ($reservation->status !== ReservationStatus::Requested) {
                throw ValidationException::withMessages([
                    'reservation' => 'Seules les réservations demandées peuvent être refusées.',
                ]);
            }

            $reservation->load(['station', 'items']);
            $reservation->update([
                'status' => ReservationStatus::Rejected,
                'rejection_reason' => $reason,
            ]);
            $this->ledger->handle(
                $reservation->station,
                $actor,
                LedgerEventType::ReservationRejected,
                "Réservation refusée : {$reservation->title}",
                $reservation->items->map(fn ($item): array => ['equipment_item_id' => $item->equipment_item_id])->all(),
                ['reservation_id' => $reservation->id, 'payload' => ['reason' => $reason]],
            );
            $this->notifier->reservationStatusChanged($reservation, $actor);

            return $reservation->fresh(['items.equipmentItem', 'responsibleUser']) ?? $reservation;
        });
    }
}
