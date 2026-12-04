<?php

namespace App\Actions\Checkouts;

use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;

/**
 * Derive the reservation status from its lines after a return or an inspection.
 *
 * Lines still issued keep the reservation checked out; pending reports keep it waiting for inspection;
 * otherwise it is complete. As soon as nothing is out any more the reservation can no longer be handed over,
 * so the lines that were never picked up are released (not issued, with a reason) instead of staying
 * reserved forever inside a closed reservation.
 */
class RefreshReservationCustodyStatus
{
    public const RELEASE_REASON = 'Non remis : la réservation a été clôturée au retour du matériel sorti.';

    /**
     * Must run inside the caller's transaction, on a locked reservation.
     *
     * @return list<string> ids of the equipment whose reserved lines were released
     */
    public function handle(Reservation $reservation): array
    {
        if ($reservation->items()->where('status', ReservationItemStatus::Issued)->exists()) {
            $reservation->update(['status' => ReservationStatus::CheckedOut]);

            return [];
        }

        $releasedLines = $reservation->items()->where('status', ReservationItemStatus::Reserved)->get();

        foreach ($releasedLines as $line) {
            $line->update([
                'status' => ReservationItemStatus::NotIssued,
                'not_issued_reason' => self::RELEASE_REASON,
            ]);
        }

        if ($reservation->items()->where('status', ReservationItemStatus::ReturnReported)->exists()) {
            $reservation->update(['status' => ReservationStatus::ReturnPending]);
        } else {
            $reservation->update(['status' => ReservationStatus::Completed, 'completed_at' => now()]);
        }

        return array_values($releasedLines->pluck('equipment_item_id')->all());
    }
}
