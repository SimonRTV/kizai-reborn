<?php

namespace App\Http\Requests\Reservations;

use App\Models\Reservation;

class UpdateReservationRequest extends StoreReservationRequest
{
    public function authorize(): bool
    {
        $reservation = $this->route('reservation');

        abort_if($reservation instanceof Reservation && $reservation->station_id !== $this->user()?->current_station_id, 404);

        return $reservation instanceof Reservation && ($this->user()?->can('update', $reservation) ?? false);
    }
}
