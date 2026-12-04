<?php

namespace App\Http\Requests\Reservations;

use App\Models\Reservation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RejectReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reservation = $this->route('reservation');

        abort_if($reservation instanceof Reservation && $reservation->station_id !== $this->user()?->current_station_id, 404);

        return $reservation instanceof Reservation && ($this->user()?->can('approve', $reservation) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:2000']];
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
