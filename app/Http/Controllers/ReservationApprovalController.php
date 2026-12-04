<?php

namespace App\Http\Controllers;

use App\Actions\Reservations\ApproveReservation;
use App\Actions\Reservations\RejectReservation;
use App\Http\Requests\Reservations\ApproveReservationRequest;
use App\Http\Requests\Reservations\RejectReservationRequest;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

class ReservationApprovalController extends Controller
{
    /**
     * Approve a requested reservation; conflicts require an override reason.
     */
    public function approve(ApproveReservationRequest $request, Reservation $reservation, ApproveReservation $approve): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);
        /** @var User $user */
        $user = $request->user();
        $approve->handle($reservation, $user, $request->overrideReason());

        return $this->withSuccessToast(back(), 'Réservation approuvée.');
    }

    public function reject(RejectReservationRequest $request, Reservation $reservation, RejectReservation $reject): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);
        /** @var User $user */
        $user = $request->user();
        $reject->handle($reservation, $user, $request->reason());

        return $this->withSuccessToast(back(), 'Réservation refusée.');
    }
}
