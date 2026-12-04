<?php

namespace App\Http\Controllers;

use App\Actions\Reservations\ExtendReservation;
use App\Http\Requests\Reservations\ExtendReservationRequest;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

class ReservationExtensionController extends Controller
{
    /**
     * Push back the end of an approved or checked-out reservation; conflicts need a manager's override reason.
     */
    public function __invoke(ExtendReservationRequest $request, Reservation $reservation, ExtendReservation $extend): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);
        /** @var User $user */
        $user = $request->user();
        $extend->handle($reservation, $user, $request->endsAt($reservation), $request->reason(), $request->overrideReason());

        return $this->withSuccessToast(back(), 'Réservation prolongée.');
    }
}
