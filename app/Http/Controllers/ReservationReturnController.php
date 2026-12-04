<?php

namespace App\Http\Controllers;

use App\Actions\Checkouts\AcceptReturn;
use App\Actions\Checkouts\ReturnReservation;
use App\Http\Requests\Checkouts\AcceptReturnRequest;
use App\Http\Requests\Checkouts\ReturnReservationRequest;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

class ReservationReturnController extends Controller
{
    public function store(ReturnReservationRequest $request, Reservation $reservation, ReturnReservation $returnReservation): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);

        /** @var User $user */
        $user = $request->user();
        $returnReservation->handle($reservation, $user, $request->payload());

        return $this->withSuccessToast(back(), 'Retour du matériel enregistré.');
    }

    public function update(AcceptReturnRequest $request, Reservation $reservation, AcceptReturn $acceptReturn): RedirectResponse
    {
        abort_unless($reservation->station_id === $this->currentStation($request)->id, 404);

        /** @var User $user */
        $user = $request->user();
        $acceptReturn->handle($reservation, $user, $request->payload());

        return $this->withSuccessToast(back(), 'Inspection du retour acceptée.');
    }
}
