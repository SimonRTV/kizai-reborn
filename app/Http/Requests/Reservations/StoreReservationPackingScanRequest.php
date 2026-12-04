<?php

namespace App\Http\Requests\Reservations;

use App\Models\Reservation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreReservationPackingScanRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reservation = $this->route('reservation');

        abort_if($reservation instanceof Reservation && $reservation->station_id !== $this->user()?->current_station_id, 404);

        return $reservation instanceof Reservation && ($this->user()?->can('pack', $reservation) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:2048'],
        ];
    }

    /**
     * The global `code` attribute is the two-factor code; name the scanned value instead.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['code' => 'code scanné'];
    }

    public function code(): string
    {
        return trim($this->string('code')->toString());
    }
}
