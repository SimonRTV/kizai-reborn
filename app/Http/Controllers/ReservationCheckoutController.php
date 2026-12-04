<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutReservation;
use App\Http\Requests\Checkouts\CheckoutReservationRequest;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

class ReservationCheckoutController extends Controller
{
    public function __invoke(CheckoutReservationRequest $request, Reservation $reservation, CheckoutReservation $checkout): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);

        /** @var User $user */
        $user = $request->user();
        $checkout->handle($reservation, $user, $request->payload());

        return $this->withSuccessToast(back(), 'Sortie du matériel enregistrée.');
    }
}
