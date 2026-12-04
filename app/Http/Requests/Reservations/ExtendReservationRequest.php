<?php

namespace App\Http\Requests\Reservations;

use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ExtendReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reservation = $this->route('reservation');

        abort_if($reservation instanceof Reservation && $reservation->station_id !== $this->user()?->current_station_id, 404);

        return $reservation instanceof Reservation && ($this->user()?->can('extend', $reservation) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'ends_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:2000'],
            'conflict_override_reason' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'ends_at' => 'nouvelle fin',
            'reason' => 'motif de la prolongation',
            'conflict_override_reason' => 'motif de dérogation',
        ];
    }

    /**
     * The new end typed in station time, in UTC.
     */
    public function endsAt(Reservation $reservation): CarbonImmutable
    {
        $reservation->loadMissing('station');

        return CarbonImmutable::parse($this->string('ends_at')->toString(), $reservation->station->timezone)->utc();
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }

    public function overrideReason(): ?string
    {
        return $this->filled('conflict_override_reason') ? $this->string('conflict_override_reason')->toString() : null;
    }
}
