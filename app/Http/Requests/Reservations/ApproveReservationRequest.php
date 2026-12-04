<?php

namespace App\Http\Requests\Reservations;

use App\Models\Reservation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveReservationRequest extends FormRequest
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
        return ['conflict_override_reason' => ['nullable', 'string', 'max:2000']];
    }

    public function overrideReason(): ?string
    {
        return $this->filled('conflict_override_reason') ? $this->string('conflict_override_reason')->toString() : null;
    }
}
