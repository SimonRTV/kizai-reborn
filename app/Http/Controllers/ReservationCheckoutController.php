<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\CheckoutReservation;
use App\Actions\Vehicles\VehicleLoadoutAvailability;
use App\Http\Requests\Checkouts\CheckoutReservationRequest;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

class ReservationCheckoutController extends Controller
{
    /**
     * Hand reserved lines over. The toast warns when the van left without some of its fitted items, including a
     * line submitted while its item could no longer leave (recorded as not issued).
     */
    public function __invoke(CheckoutReservationRequest $request, Reservation $reservation, CheckoutReservation $checkout, VehicleLoadoutAvailability $loadouts): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);

        /** @var User $user */
        $user = $request->user();
        $handedOver = $checkout->handle($reservation, $user, $request->payload());

        return $this->withReservationToast(back(), 'Sortie du matériel enregistrée.', $loadouts->note($loadouts->forReservation($handedOver), departed: true));
    }
}
